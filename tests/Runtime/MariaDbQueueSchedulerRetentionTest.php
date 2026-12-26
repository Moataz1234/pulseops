<?php

namespace Tests\Runtime;

use App\Jobs\CheckMonitorJob;
use App\Jobs\DeliverNotificationJob;
use App\Jobs\ProcessIngestedErrorJob;
use App\Models\ErrorEvent;
use App\Models\ErrorIssue;
use App\Models\Incident;
use App\Models\IncidentTimelineEvent;
use App\Models\Monitor;
use App\Models\MonitorCheck;
use App\Models\NotificationDelivery;
use App\Models\Project;
use App\Models\ProjectNotificationSetting;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Concurrency\Support\FileBarrier;
use Tests\Runtime\Support\FailingRuntimeTestJob;
use Tests\Support\MariaDbTestSafetyGuard;
use Tests\TestCase;

/**
 * PHASE-7E.4: Real Database Queue Worker, Scheduler & Data Retention Runtime Verification.
 *
 * Executes independent OS PHP processes against isolated `pulseops_testing` with
 * `QUEUE_CONNECTION=database` and `CACHE_STORE=database`. No Queue::fake() or sync driver.
 */
class MariaDbQueueSchedulerRetentionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        MariaDbTestSafetyGuard::assertCliSafe($this->app);

        // Enforce real database queue & database cache in parent process too
        config([
            'queue.default' => 'database',
            'cache.default' => 'database',
            'broadcasting.default' => 'null',
            'mail.default' => 'log',
            'retention.enabled' => false,
        ]);
    }

    /**
     * Scenario A — Asynchronous Error Ingestion via real database queue worker.
     */
    public function test_scenario_a_asynchronous_error_ingestion_via_real_database_queue_worker(): void
    {
        $runId = (string) Str::ulid();
        $user = null;

        try {
            $this->clearTransientRuntimeTables();
            [$user, $project] = $this->createCommittedUserAndProject($runId);

            $exceptionClass = 'App\\Exceptions\\AsyncRuntimeException';
            $file = '/app/Services/BillingEngine.php';
            $line = 77;
            $nowIso = now()->toIso8601String();

            $firstEventId = (string) Str::ulid();
            $eventIds = [$firstEventId];
            for ($i = 0; $i < 9; $i++) {
                $eventIds[] = (string) Str::ulid();
            }
            // Add 1 duplicate of the first event_id (total 11 queued jobs, 10 distinct events)
            $eventIds[] = $firstEventId;

            foreach ($eventIds as $eventId) {
                ProcessIngestedErrorJob::dispatch($project->id, [
                    'event_id' => $eventId,
                    'ingested_at' => $nowIso,
                    'occurred_at' => $nowIso,
                    'environment' => 'production',
                    'exception' => [
                        'class' => $exceptionClass,
                        'message' => 'Payment gateway timeout',
                        'file' => $file,
                        'line' => $line,
                        'stack_trace' => [],
                    ],
                ]);
            }

            // Confirm jobs are genuinely persisted in the database `jobs` table before starting worker
            $this->assertSame(11, DB::table('jobs')->count());

            $worker = $this->runGuardedArtisan('queue:work', [
                'connection' => 'database',
                '--stop-when-empty' => true,
                '--sleep' => 0,
                '--timeout' => 75,
            ]);

            $this->assertSame(0, $worker['exit_code']);
            $this->assertSame('pulseops_testing', $worker['database']);
            $this->assertSame('database', $worker['queue']);

            $this->assertSame(0, DB::table('jobs')->count());
            $this->assertSame(0, DB::table('failed_jobs')->count());

            $issue = ErrorIssue::where('project_id', $project->id)->firstOrFail();
            $this->assertSame(10, (int) $issue->occurrences_count);
            $this->assertSame(10, ErrorEvent::where('error_issue_id', $issue->id)->count());

            // Spike threshold (10 in 60s) opened 1 warning incident and delivered 1 in-app notification
            $incident = Incident::where('project_id', $project->id)->firstOrFail();
            $this->assertSame(Incident::SEVERITY_WARNING, $incident->severity);
            $this->assertSame(Incident::STATUS_OPEN, $incident->status);

            $delivery = NotificationDelivery::where('incident_id', $incident->id)->firstOrFail();
            $this->assertSame(NotificationDelivery::STATUS_SENT, $delivery->status);
            $this->assertSame(1, DatabaseNotification::where('notifiable_id', $user->id)->count());
        } finally {
            $this->cleanupUserAndTransientTables($user);
        }
    }

    /**
     * Scenario B — Scheduled Monitor Execution & full failure/incident/recovery/stale lifecycle.
     */
    public function test_scenario_b_scheduled_monitor_execution_and_lifecycle_via_real_worker(): void
    {
        $runId = (string) Str::ulid();
        $artifactDir = new FileBarrier(storage_path("framework/testing/runtime/sc_b_{$runId}"));
        $user = null;

        try {
            $this->clearTransientRuntimeTables();
            [$user, $project] = $this->createCommittedUserAndProject($runId);

            $dueMonitor = Monitor::create([
                'project_id' => $project->id,
                'name' => 'Due Public API',
                'url' => 'https://api.example.com/health',
                'method' => 'GET',
                'interval_minutes' => 5,
                'timeout_seconds' => 10,
                'status' => 'pending',
                'is_active' => true,
                'next_check_at' => now()->subMinute(),
            ]);

            $futureMonitor = Monitor::create([
                'project_id' => $project->id,
                'name' => 'Not Due API',
                'url' => 'https://future.example.com/health',
                'method' => 'GET',
                'interval_minutes' => 5,
                'timeout_seconds' => 10,
                'status' => 'pending',
                'is_active' => true,
                'next_check_at' => now()->addMinutes(15),
            ]);

            $pausedMonitor = Monitor::create([
                'project_id' => $project->id,
                'name' => 'Paused API',
                'url' => 'https://paused.example.com/health',
                'method' => 'GET',
                'interval_minutes' => 5,
                'timeout_seconds' => 10,
                'status' => 'paused',
                'is_active' => false,
                'next_check_at' => now()->subMinute(),
            ]);

            // 1. Run real monitors:check-due -> claims only dueMonitor; second call does not duplicate
            $sched1 = $this->runGuardedArtisan('monitors:check-due');
            $this->assertSame(0, $sched1['exit_code']);
            $this->assertSame(1, DB::table('jobs')->count());
            $this->assertNotNull($dueMonitor->fresh()->claimed_at);
            $this->assertNull($futureMonitor->fresh()->claimed_at);
            $this->assertNull($pausedMonitor->fresh()->claimed_at);

            $schedDup = $this->runGuardedArtisan('monitors:check-due');
            $this->assertSame(0, $schedDup['exit_code']);
            $this->assertSame(1, DB::table('jobs')->count());

            // 2. First failing check (HTTP 503) -> pending -> degraded (no incident yet)
            $failSpec = $this->writeTransportSpec($artifactDir, [
                'counter_dir' => $artifactDir->directory(),
                'monitor_http' => ['is_up' => false, 'status_code' => 503, 'response_time_ms' => 30, 'error_message' => 'HTTP 503'],
            ]);
            $w1 = $this->runGuardedArtisan('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--sleep' => 0], [], $failSpec);
            $this->assertSame(0, $w1['exit_code']);

            $dueMonitor->refresh();
            $this->assertSame('degraded', $dueMonitor->status);
            $this->assertSame(1, (int) $dueMonitor->consecutive_failures);
            $this->assertNull($dueMonitor->claimed_at);
            $this->assertSame(1, $dueMonitor->checks()->count());
            $this->assertSame(0, Incident::where('project_id', $project->id)->count());

            // 3. Second failing check -> degraded -> down -> opens critical incident + sends in-app alert
            $dueMonitor->update(['next_check_at' => now()->subSecond()]);
            $this->runGuardedArtisan('monitors:check-due');
            $this->assertSame(1, DB::table('jobs')->count());

            $w2 = $this->runGuardedArtisan('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--sleep' => 0], [], $failSpec);
            $this->assertSame(0, $w2['exit_code']);

            $dueMonitor->refresh();
            $this->assertSame('down', $dueMonitor->status);
            $this->assertSame(2, (int) $dueMonitor->consecutive_failures);
            $this->assertSame(2, $dueMonitor->checks()->count());

            $incident = Incident::where('project_id', $project->id)->firstOrFail();
            $this->assertSame(Incident::SEVERITY_CRITICAL, $incident->severity);
            $this->assertSame(Incident::STATUS_OPEN, $incident->status);

            // 4. Recovery check (HTTP 200) -> down -> healthy -> auto-resolves incident
            $okSpec = $this->writeTransportSpec($artifactDir, [
                'counter_dir' => $artifactDir->directory(),
                'monitor_http' => ['is_up' => true, 'status_code' => 200, 'response_time_ms' => 45],
            ]);
            $dueMonitor->update(['next_check_at' => now()->subSecond()]);
            $this->runGuardedArtisan('monitors:check-due');
            $w3 = $this->runGuardedArtisan('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--sleep' => 0], [], $okSpec);
            $this->assertSame(0, $w3['exit_code']);

            $dueMonitor->refresh();
            $this->assertSame('healthy', $dueMonitor->status);
            $this->assertSame(0, (int) $dueMonitor->consecutive_failures);
            $this->assertSame(3, $dueMonitor->checks()->count());

            $incident->refresh();
            $this->assertSame(Incident::STATUS_RESOLVED, $incident->status);
            $this->assertSame(Incident::RESOLUTION_AUTO, $incident->resolution_type);
            $this->assertNull($incident->dedup_key);

            // 5. Stale check protection: last_checked_at in future causes CheckMonitorJob to discard check
            $dueMonitor->update(['last_checked_at' => now()->addMinutes(5)]);
            CheckMonitorJob::dispatch($dueMonitor->id, now()->subMinute()->toIso8601String());
            $w4 = $this->runGuardedArtisan('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--sleep' => 0], [], $okSpec);
            $this->assertSame(0, $w4['exit_code']);
            $this->assertSame(3, $dueMonitor->checks()->count());
            $this->assertSame(0, DB::table('failed_jobs')->count());
        } finally {
            $artifactDir->cleanup();
            $this->cleanupUserAndTransientTables($user);
        }
    }

    /**
     * Scenario C — Notification Queue Lifecycle (in-app idempotency, webhook success, retryable 503, terminal 400).
     */
    public function test_scenario_c_notification_queue_lifecycle_via_real_database_worker(): void
    {
        $runId = (string) Str::ulid();
        $artifactDir = new FileBarrier(storage_path("framework/testing/runtime/sc_c_{$runId}"));
        $user = null;

        try {
            $this->clearTransientRuntimeTables();
            [$user, $project] = $this->createCommittedUserAndProject($runId);

            ProjectNotificationSetting::create([
                'project_id' => $project->id,
                'in_app_enabled' => true,
                'email_enabled' => false,
                'webhook_enabled' => true,
                'webhook_url' => 'https://hooks.example.com/runtime-test',
                'webhook_secret' => 'runtime-test-webhook-secret-123456',
                'min_severity' => 'warning',
                'notify_on_opened' => true,
                'notify_on_reopened' => true,
                'notify_on_resolved' => true,
                'webhook_config_revision' => 1,
            ]);

            $incident = Incident::create([
                'project_id' => $project->id,
                'dedup_key' => null,
                'title' => 'Runtime Notification Incident',
                'severity' => Incident::SEVERITY_CRITICAL,
                'status' => Incident::STATUS_OPEN,
                'started_at' => now(),
            ]);

            // 1. In-App notification queued TWICE (duplicate queued delivery idempotency)
            $inAppDelivery = $this->createPendingDelivery($project, $incident, NotificationDelivery::CHANNEL_IN_APP, "user:{$user->id}", null);
            DeliverNotificationJob::dispatch($inAppDelivery->id);
            DeliverNotificationJob::dispatch($inAppDelivery->id);
            $this->assertSame(2, DB::table('jobs')->count());

            $wInApp = $this->runGuardedArtisan('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--sleep' => 0]);
            $this->assertSame(0, $wInApp['exit_code']);
            $inAppDelivery->refresh();
            $this->assertSame(NotificationDelivery::STATUS_SENT, $inAppDelivery->status);
            $this->assertSame(1, (int) $inAppDelivery->attempts);
            $this->assertNull($inAppDelivery->claim_token);
            $this->assertSame(1, DatabaseNotification::where('notifiable_id', $user->id)->count());

            // 2. Successful webhook delivery (HTTP 200)
            $okWebhook = $this->createPendingDelivery($project, $incident, NotificationDelivery::CHANNEL_WEBHOOK, 'hooks.example.com', 1);
            DeliverNotificationJob::dispatch($okWebhook->id);
            $okSpec = $this->writeTransportSpec($artifactDir, [
                'counter_dir' => $artifactDir->directory(),
                'webhook_http' => ['delivered' => true, 'status_code' => 200],
            ]);
            $wOk = $this->runGuardedArtisan('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--sleep' => 0], [], $okSpec);
            $this->assertSame(0, $wOk['exit_code']);
            $okWebhook->refresh();
            $this->assertSame(NotificationDelivery::STATUS_SENT, $okWebhook->status);
            $this->assertSame(1, (int) $okWebhook->attempts);
            $this->assertSame(200, (int) $okWebhook->response_status);
            $this->assertNull($okWebhook->claim_token);

            // 3. Retryable webhook failure (HTTP 503) -> backoff scheduled -> sweeper respects future next_retry_at -> recovers when due
            $retryWebhook = $this->createPendingDelivery($project, $incident, NotificationDelivery::CHANNEL_WEBHOOK, 'hooks.example.com', 1);
            DeliverNotificationJob::dispatch($retryWebhook->id);
            $fail503Spec = $this->writeTransportSpec($artifactDir, [
                'counter_dir' => $artifactDir->directory(),
                'webhook_http' => ['delivered' => false, 'retryable' => true, 'status_code' => 503, 'error_message' => 'HTTP 503'],
            ]);
            $this->runGuardedArtisan('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--sleep' => 0], [], $fail503Spec);
            $retryWebhook->refresh();
            $this->assertSame(NotificationDelivery::STATUS_FAILED, $retryWebhook->status);
            $this->assertSame(1, (int) $retryWebhook->attempts);
            $this->assertNotNull($retryWebhook->next_retry_at);
            $this->assertNull($retryWebhook->claim_token);

            // Sweeper must NOT dispatch while next_retry_at is in the future
            $this->runGuardedArtisan('notifications:process-pending');
            $this->assertSame(0, DB::table('jobs')->count());

            // Advance next_retry_at to due -> sweeper dispatches -> worker succeeds on attempt 2
            $retryWebhook->update(['next_retry_at' => now()->subSecond()]);
            $this->runGuardedArtisan('notifications:process-pending');
            $this->assertSame(1, DB::table('jobs')->count());
            $this->runGuardedArtisan('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--sleep' => 0], [], $okSpec);
            $retryWebhook->refresh();
            $this->assertSame(NotificationDelivery::STATUS_SENT, $retryWebhook->status);
            $this->assertSame(2, (int) $retryWebhook->attempts);
            $this->assertNull($retryWebhook->claim_token);

            // 4. Terminal non-retryable webhook failure (HTTP 400) -> next_retry_at = null -> sweeper NEVER re-dispatches
            $termWebhook = $this->createPendingDelivery($project, $incident, NotificationDelivery::CHANNEL_WEBHOOK, 'hooks.example.com', 1);
            DeliverNotificationJob::dispatch($termWebhook->id);
            $fail400Spec = $this->writeTransportSpec($artifactDir, [
                'counter_dir' => $artifactDir->directory(),
                'webhook_http' => ['delivered' => false, 'retryable' => false, 'status_code' => 400, 'error_message' => 'HTTP 400'],
            ]);
            $this->runGuardedArtisan('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--sleep' => 0], [], $fail400Spec);
            $termWebhook->refresh();
            $this->assertSame(NotificationDelivery::STATUS_FAILED, $termWebhook->status);
            $this->assertSame(1, (int) $termWebhook->attempts);
            $this->assertSame(400, (int) $termWebhook->response_status);
            $this->assertNull($termWebhook->next_retry_at);
            $this->assertNull($termWebhook->claim_token);

            $this->runGuardedArtisan('notifications:process-pending');
            $this->assertSame(0, DB::table('jobs')->count());
            $this->assertSame(0, DB::table('failed_jobs')->count());
        } finally {
            $artifactDir->cleanup();
            $this->cleanupUserAndTransientTables($user);
        }
    }

    /**
     * Scenario D — Queue-level job failure, retry recovery, and terminal failed_jobs persistence.
     */
    public function test_scenario_d_queue_failure_retry_and_failed_jobs_persistence(): void
    {
        $runId = (string) Str::ulid();
        $artifactDir = new FileBarrier(storage_path("framework/testing/runtime/sc_d_{$runId}"));

        try {
            $this->clearTransientRuntimeTables();

            // 1. Transient failure on attempt 1 -> automatic database queue retry -> succeeds on attempt 2
            FailingRuntimeTestJob::dispatch($artifactDir->directory(), 'recover_on_second');
            $this->assertSame(1, DB::table('jobs')->count());

            $w1 = $this->runGuardedArtisan('queue:work', [
                'connection' => 'database',
                '--stop-when-empty' => true,
                '--sleep' => 0,
            ]);
            $this->assertSame(0, $w1['exit_code']);
            $this->assertSame(0, DB::table('jobs')->count());
            $this->assertSame(0, DB::table('failed_jobs')->count());
            $this->assertSame(2, $artifactDir->readCounter('attempts_recover_on_second'));
            $this->assertSame(1, $artifactDir->readCounter('succeeded_recover_on_second'));

            // 2. Terminal job failure -> exhausts $tries = 2 -> persisted into failed_jobs with UUID
            FailingRuntimeTestJob::dispatch($artifactDir->directory(), 'always_fail');
            $w2 = $this->runGuardedArtisan('queue:work', [
                'connection' => 'database',
                '--stop-when-empty' => true,
                '--sleep' => 0,
            ]);
            $this->assertSame(0, $w2['exit_code']);
            $this->assertSame(0, DB::table('jobs')->count());
            $this->assertSame(1, DB::table('failed_jobs')->count());
            $this->assertSame(2, $artifactDir->readCounter('attempts_always_fail'));
            $this->assertSame(0, $artifactDir->readCounter('succeeded_always_fail'));

            $failed = DB::table('failed_jobs')->first();
            $this->assertNotNull($failed);
            $this->assertTrue(Str::isUuid((string) $failed->uuid));
            $this->assertStringContainsString('Controlled terminal queue failure', (string) $failed->exception);
        } finally {
            $artifactDir->cleanup();
            $this->clearTransientRuntimeTables();
        }
    }

    /**
     * Scenario E — Real Scheduler registration (`schedule:list`) and tick execution (`schedule:run`).
     */
    public function test_scenario_e_real_scheduler_list_and_run_ticks(): void
    {
        $runId = (string) Str::ulid();
        $user = null;

        try {
            $this->clearTransientRuntimeTables();
            [$user, $project] = $this->createCommittedUserAndProject($runId);

            // 1. Inspect real schedule:list
            $list = $this->runGuardedArtisan('schedule:list');
            $this->assertSame(0, $list['exit_code']);
            $this->assertStringContainsString('monitors:check-due', $list['output']);
            $this->assertStringContainsString('notifications:process-pending', $list['output']);
            $this->assertStringContainsString('pulseops:prune --execute', $list['output']);

            // 2. Seed 1 due monitor + 1 pending notification delivery, then run real `schedule:run`
            $dueMonitor = Monitor::create([
                'project_id' => $project->id,
                'name' => 'Scheduled Tick API',
                'url' => 'https://tick.example.com/health',
                'method' => 'GET',
                'interval_minutes' => 5,
                'timeout_seconds' => 10,
                'status' => 'pending',
                'is_active' => true,
                'next_check_at' => now()->subMinute(),
            ]);

            $incident = Incident::create([
                'project_id' => $project->id,
                'title' => 'Scheduled Delivery Incident',
                'severity' => Incident::SEVERITY_WARNING,
                'status' => Incident::STATUS_OPEN,
                'started_at' => now(),
            ]);
            $this->createPendingDelivery($project, $incident, NotificationDelivery::CHANNEL_IN_APP, "user:{$user->id}", null);

            $tick = $this->runGuardedArtisan('schedule:run');
            $this->assertSame(0, $tick['exit_code']);
            $this->assertStringContainsString('monitors:check-due', $tick['output']);
            $this->assertStringContainsString('notifications:process-pending', $tick['output']);
            $this->assertStringNotContainsString('pulseops:prune', $tick['output']);

            // Both every-minute commands dispatched their real database jobs
            $this->assertSame(2, DB::table('jobs')->count());
            $this->assertNotNull($dueMonitor->fresh()->claimed_at);
            // Scheduler withoutOverlapping mutexes released cleanly after command exit
            $this->assertSame(0, DB::table('cache_locks')->count());
        } finally {
            $this->cleanupUserAndTransientTables($user);
        }
    }

    /**
     * Scenario F — Data Retention Runtime Verification (disabled default, dry-run, isolated execute, idempotent re-run).
     */
    public function test_scenario_f_data_retention_dry_run_and_isolated_execute(): void
    {
        $runId = (string) Str::ulid();
        $user = null;

        try {
            $this->clearTransientRuntimeTables();
            [$user, $project] = $this->createCommittedUserAndProject($runId);

            $oldUtc = CarbonImmutable::now('UTC')->subDays(120);
            $freshUtc = CarbonImmutable::now('UTC')->subDays(5);

            // Seed monitor_checks (5 expired, 3 fresh)
            $monitor = Monitor::create([
                'project_id' => $project->id,
                'name' => 'Retention Monitor',
                'url' => 'https://retention.example.com/health',
                'method' => 'GET',
                'interval_minutes' => 5,
                'timeout_seconds' => 10,
                'status' => 'healthy',
                'is_active' => true,
            ]);
            for ($i = 0; $i < 5; $i++) {
                MonitorCheck::create([
                    'monitor_id' => $monitor->id,
                    'status_code' => 200,
                    'response_time_ms' => 50,
                    'is_up' => true,
                    'checked_at' => $oldUtc,
                ]);
            }
            for ($i = 0; $i < 3; $i++) {
                MonitorCheck::create([
                    'monitor_id' => $monitor->id,
                    'status_code' => 200,
                    'response_time_ms' => 40,
                    'is_up' => true,
                    'checked_at' => $freshUtc,
                ]);
            }

            // Seed notifications (4 old read, 2 fresh read, 3 old UNREAD)
            for ($i = 0; $i < 4; $i++) {
                $this->insertNotification($user, $oldUtc, $oldUtc);
            }
            for ($i = 0; $i < 2; $i++) {
                $this->insertNotification($user, $freshUtc, $freshUtc);
            }
            for ($i = 0; $i < 3; $i++) {
                $this->insertNotification($user, $oldUtc, null);
            }

            // Seed database cache (4 expired, 2 active) + 1 cache_locks row
            $expiredTs = CarbonImmutable::now('UTC')->subHours(2)->getTimestamp();
            $activeTs = CarbonImmutable::now('UTC')->addHour()->getTimestamp();
            for ($i = 0; $i < 4; $i++) {
                DB::table('cache')->insert(['key' => "ret_exp_{$runId}_{$i}", 'value' => serialize('old'), 'expiration' => $expiredTs]);
            }
            for ($i = 0; $i < 2; $i++) {
                DB::table('cache')->insert(['key' => "ret_act_{$runId}_{$i}", 'value' => serialize('new'), 'expiration' => $activeTs]);
            }
            DB::table('cache_locks')->insert(['key' => "ret_lock_{$runId}", 'owner' => 'test', 'expiration' => $expiredTs]);

            // Seed deferred/permanent records (old error_events, old notification_deliveries, incident)
            $issue = ErrorIssue::create([
                'project_id' => $project->id,
                'fingerprint' => hash('sha256', "ret_fp_{$runId}"),
                'exception_class' => 'RuntimeException',
                'message' => 'Old error',
                'status' => 'unresolved',
                'occurrences_count' => 2,
                'first_seen_at' => $oldUtc,
                'last_seen_at' => $oldUtc,
            ]);
            for ($i = 0; $i < 2; $i++) {
                ErrorEvent::create([
                    'id' => (string) Str::ulid(),
                    'error_issue_id' => $issue->id,
                    'stack_trace' => [],
                    'environment' => 'production',
                    'occurred_at' => $oldUtc,
                    'ingested_at' => $oldUtc,
                ]);
            }
            $incident = Incident::create([
                'project_id' => $project->id,
                'title' => 'Old Historical Incident',
                'severity' => Incident::SEVERITY_WARNING,
                'status' => Incident::STATUS_RESOLVED,
                'resolution_type' => Incident::RESOLUTION_MANUAL,
                'started_at' => $oldUtc,
                'resolved_at' => $oldUtc,
            ]);
            $oldDelivery = $this->createPendingDelivery($project, $incident, NotificationDelivery::CHANNEL_IN_APP, "user:{$user->id}", null);
            DB::table('notification_deliveries')->where('id', $oldDelivery->id)->update(['created_at' => $oldUtc->toDateTimeString()]);

            // 1. Default RETENTION_ENABLED=false rejects --execute
            $disabledRun = $this->runGuardedArtisan('pulseops:prune', ['--execute' => true]);
            $this->assertSame(1, $disabledRun['exit_code']);
            $this->assertFalse($disabledRun['retention_enabled']);
            $this->assertSame(8, MonitorCheck::where('monitor_id', $monitor->id)->count());

            // 2. Dry-run succeeds read-only with 0 deletions
            $dryRun = $this->runGuardedArtisan('pulseops:prune', ['--dry-run' => true]);
            $this->assertSame(0, $dryRun['exit_code']);
            $this->assertStringContainsString('DRY-RUN', $dryRun['output']);
            $this->assertSame(8, MonitorCheck::where('monitor_id', $monitor->id)->count());
            $this->assertSame(9, DatabaseNotification::where('notifiable_id', $user->id)->count());

            // 3. Process-scoped RETENTION_ENABLED=true executes bounded pruning on pulseops_testing ONLY
            $execRun = $this->runGuardedArtisan(
                'pulseops:prune',
                ['--execute' => true, '--batch-size' => 50],
                ['RETENTION_ENABLED' => 'true']
            );
            $this->assertSame(0, $execRun['exit_code']);
            $this->assertTrue($execRun['retention_enabled']);
            $this->assertStringContainsString('EXECUTE', $execRun['output']);

            // Verify exact deletions & preservations
            $this->assertSame(3, MonitorCheck::where('monitor_id', $monitor->id)->count());
            $this->assertSame(5, DatabaseNotification::where('notifiable_id', $user->id)->count()); // 2 fresh read + 3 old unread
            $this->assertSame(3, DatabaseNotification::where('notifiable_id', $user->id)->whereNull('read_at')->count());
            $this->assertSame(0, DB::table('cache')->where('key', 'like', "ret_exp_{$runId}_%")->count());
            $this->assertSame(2, DB::table('cache')->where('key', 'like', "ret_act_{$runId}_%")->count());
            $this->assertSame(1, DB::table('cache_locks')->where('key', "ret_lock_{$runId}")->count());

            // Deferred & permanent tables untouched
            $this->assertSame(2, ErrorEvent::where('error_issue_id', $issue->id)->count());
            $this->assertSame(1, NotificationDelivery::where('id', $oldDelivery->id)->count());
            $this->assertSame(1, Incident::where('id', $incident->id)->count());

            // 4. Safe repeated execution deletes 0 additional rows
            $repeatRun = $this->runGuardedArtisan(
                'pulseops:prune',
                ['--execute' => true, '--batch-size' => 50],
                ['RETENTION_ENABLED' => 'true']
            );
            $this->assertSame(0, $repeatRun['exit_code']);
            $this->assertStringContainsString('Deleted: 0', $repeatRun['output']);

            // 5. Confirm default effective retention remains disabled when process override is absent
            $verifyDisabled = $this->runGuardedArtisan('pulseops:prune', ['--execute' => true]);
            $this->assertSame(1, $verifyDisabled['exit_code']);
            $this->assertFalse($verifyDisabled['retention_enabled']);
        } finally {
            DB::table('cache')->where('key', 'like', "ret_%_{$runId}_%")->delete();
            DB::table('cache_locks')->where('key', "ret_lock_{$runId}")->delete();
            $this->cleanupUserAndTransientTables($user);
        }
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, string>  $extraEnv
     * @return array<string, mixed>
     */
    private function runGuardedArtisan(
        string $command,
        array $params = [],
        array $extraEnv = [],
        ?string $transportSpecPath = null
    ): array {
        $script = base_path('tests/Runtime/Support/guarded_worker.php');
        $env = array_merge($_ENV, [
            'APP_ENV' => 'testing',
            'PULSEOPS_MARIADB_TESTING' => '1',
            'DB_CONNECTION' => 'mysql',
            'DB_HOST' => '127.0.0.1',
            'DB_PORT' => '3306',
            'DB_DATABASE' => 'pulseops_testing',
            'DB_SOCKET' => '',
            'DB_URL' => '',
            'QUEUE_CONNECTION' => 'database',
            'CACHE_STORE' => 'database',
            'SESSION_DRIVER' => 'database',
            'BROADCAST_CONNECTION' => 'null',
            'MAIL_MAILER' => 'log',
            'RETENTION_ENABLED' => 'false',
        ], $extraEnv);

        if ($transportSpecPath !== null) {
            $env['PULSEOPS_RUNTIME_TRANSPORT_SPEC'] = $transportSpecPath;
        } else {
            $env['PULSEOPS_RUNTIME_TRANSPORT_SPEC'] = '';
        }

        $args = [PHP_BINARY, $script, $command, json_encode($params, JSON_UNESCAPED_SLASHES)];
        $process = new Process($args, base_path(), $env, null, 30.0);
        $process->run();

        $stdout = trim($process->getOutput());
        $stderr = trim($process->getErrorOutput());
        $lines = array_values(array_filter(preg_split('/\r\n|\r|\n/', $stdout) ?: []));
        $lastLine = end($lines) ?: '';
        $decoded = json_decode($lastLine, true);

        $this->assertIsArray(
            $decoded,
            "Guarded worker [{$command}] returned non-JSON output (exit {$process->getExitCode()}): stdout=[{$stdout}] stderr=[{$stderr}]"
        );

        return $decoded;
    }

    /**
     * @param  array<string, mixed>  $spec
     */
    private function writeTransportSpec(FileBarrier $dir, array $spec): string
    {
        $path = $dir->directory() . DIRECTORY_SEPARATOR . 'transport_' . Str::random(8) . '.json';
        file_put_contents($path, json_encode($spec, JSON_UNESCAPED_SLASHES));

        return $path;
    }

    /**
     * @return array{0: User, 1: Project}
     */
    private function createCommittedUserAndProject(string $runId): array
    {
        $suffix = strtolower(substr($runId, -10));
        $user = User::create([
            'name' => "Runtime Owner {$suffix}",
            'email' => "runtime-{$suffix}@pulseops.test",
            'password' => Hash::make('test-only-password'),
            'email_verified_at' => now(),
        ]);

        $project = Project::create([
            'user_id' => $user->id,
            'name' => "Runtime Project {$suffix}",
            'slug' => "runtime-{$suffix}",
            'api_key_hash' => hash('sha256', "runtime-key-{$runId}"),
            'api_key_prefix' => 'plx_live_',
        ]);

        return [$user, $project];
    }

    private function createPendingDelivery(
        Project $project,
        Incident $incident,
        string $channel,
        string $recipient,
        ?int $webhookRevision
    ): NotificationDelivery {
        $timeline = $incident->timelineEvents()->create([
            'type' => IncidentTimelineEvent::TYPE_INCIDENT_CREATED,
            'description' => 'Runtime test transition.',
            'idempotency_key' => 'rt_' . Str::ulid(),
            'created_at' => now(),
        ]);

        return NotificationDelivery::create([
            'project_id' => $project->id,
            'incident_id' => $incident->id,
            'timeline_event_id' => $timeline->id,
            'event_type' => NotificationDelivery::EVENT_OPENED,
            'channel' => $channel,
            'status' => NotificationDelivery::STATUS_PENDING,
            'attempts' => 0,
            'max_attempts' => 3,
            'payload_snapshot' => [
                'event_id' => (string) $timeline->id,
                'event_type' => NotificationDelivery::EVENT_OPENED,
                'project_id' => (string) $project->id,
                'project_name' => $project->name,
                'incident_id' => (string) $incident->id,
                'incident_title' => $incident->title,
                'severity' => $incident->severity,
                'status' => $incident->status,
                'occurred_at' => now()->toISOString(),
            ],
            'recipient_snapshot' => $recipient,
            'webhook_config_revision' => $webhookRevision,
        ]);
    }

    private function insertNotification(User $user, CarbonImmutable $createdAt, ?CarbonImmutable $readAt): void
    {
        DB::table('notifications')->insert([
            'id' => (string) Str::uuid(),
            'type' => 'App\\Notifications\\IncidentAlertNotification',
            'notifiable_type' => User::class,
            'notifiable_id' => $user->id,
            'data' => json_encode(['incident_title' => 'Retention Test']),
            'read_at' => $readAt?->toDateTimeString(),
            'created_at' => $createdAt->toDateTimeString(),
            'updated_at' => $createdAt->toDateTimeString(),
        ]);
    }

    private function clearTransientRuntimeTables(): void
    {
        DB::table('jobs')->delete();
        DB::table('failed_jobs')->delete();
        DB::table('cache_locks')->delete();
    }

    private function cleanupUserAndTransientTables(?User $user): void
    {
        if ($user) {
            DatabaseNotification::where('notifiable_id', $user->id)->delete();
            User::where('id', $user->id)->delete();
        }

        $this->clearTransientRuntimeTables();
    }
}
