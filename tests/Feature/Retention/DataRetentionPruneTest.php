<?php

namespace Tests\Feature\Retention;

use App\Events\Realtime\ErrorTrackingUpdated;
use App\Events\Realtime\IncidentUpdated;
use App\Events\Realtime\MonitoringUpdated;
use App\Events\Realtime\NotificationDeliveriesUpdated;
use App\Events\Realtime\UserRealtimeSignal;
use App\Models\ErrorEvent;
use App\Models\ErrorIssue;
use App\Models\Incident;
use App\Models\IncidentSource;
use App\Models\IncidentTimelineEvent;
use App\Models\Monitor;
use App\Models\MonitorCheck;
use App\Models\NotificationDelivery;
use App\Models\Project;
use App\Models\User;
use App\Services\Dashboard\DashboardAnalyticsService;
use App\Services\Retention\DataRetentionPruner;
use App\Services\Retention\RetentionConfigValidator;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

class DataRetentionPruneTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cache.default' => 'database',
            'cache.stores.database.connection' => null,
            'cache.stores.database.table' => 'cache',
        ]);
    }

    private function createProjectGraph(): array
    {
        $user = User::factory()->create();
        $project = Project::create([
            'user_id' => $user->id,
            'name' => 'Retention Project',
            'slug' => 'retention-proj-' . Str::lower(Str::random(6)),
            'api_key_hash' => hash('sha256', Str::random(40)),
            'api_key_prefix' => 'po_live_ret',
        ]);

        $monitor = Monitor::create([
            'project_id' => $project->id,
            'name' => 'Primary API',
            'url' => 'https://example.com/health',
            'method' => 'GET',
            'interval_minutes' => 5,
            'timeout_seconds' => 10,
            'status' => 'healthy',
            'is_active' => true,
            'consecutive_failures' => 0,
            'consecutive_successes' => 5,
            'last_checked_at' => now()->utc(),
            'next_check_at' => now()->utc()->addMinutes(5),
        ]);

        return [$user, $project, $monitor];
    }

    private function insertMonitorCheck(Monitor $monitor, CarbonImmutable $checkedAt, bool $isUp = true, int $latency = 45): int
    {
        return (int) DB::table('monitor_checks')->insertGetId([
            'monitor_id' => $monitor->id,
            'status_code' => $isUp ? 200 : 500,
            'response_time_ms' => $latency,
            'is_up' => $isUp,
            'error_message' => $isUp ? null : 'Timeout',
            'checked_at' => $checkedAt->toDateTimeString(),
            'created_at' => $checkedAt->toDateTimeString(),
            'updated_at' => $checkedAt->toDateTimeString(),
        ]);
    }

    private function insertNotification(User $user, CarbonImmutable $createdAt, ?CarbonImmutable $readAt = null): string
    {
        $id = (string) Str::uuid();
        DB::table('notifications')->insert([
            'id' => $id,
            'type' => 'App\\Notifications\\IncidentAlertNotification',
            'notifiable_type' => User::class,
            'notifiable_id' => $user->id,
            'data' => json_encode(['incident_title' => 'Alert']),
            'read_at' => $readAt?->toDateTimeString(),
            'created_at' => $createdAt->toDateTimeString(),
            'updated_at' => $createdAt->toDateTimeString(),
        ]);

        return $id;
    }

    private function insertCacheRow(string $key, int $expiration): void
    {
        DB::table('cache')->insert([
            'key' => $key,
            'value' => serialize('v'),
            'expiration' => $expiration,
        ]);
    }

    public function test_retention_is_disabled_by_default_and_default_command_is_read_only(): void
    {
        $this->assertFalse(config('retention.enabled'));

        [$user, $project, $monitor] = $this->createProjectGraph();
        $oldTime = CarbonImmutable::now('UTC')->subDays(120);
        $this->insertMonitorCheck($monitor, $oldTime);
        $this->insertNotification($user, $oldTime, $oldTime);
        $this->insertCacheRow('old-key', CarbonImmutable::now('UTC')->subHours(2)->getTimestamp());

        // Default command (no --execute) runs dry-run
        $this->artisan('pulseops:prune')
            ->assertExitCode(0);

        $this->assertDatabaseCount('monitor_checks', 1);
        $this->assertDatabaseCount('notifications', 1);
        $this->assertDatabaseCount('cache', 1);

        // Explicit --dry-run also performs zero deletions
        $this->artisan('pulseops:prune', ['--dry-run' => true])
            ->assertExitCode(0);

        $this->assertDatabaseCount('monitor_checks', 1);
        $this->assertDatabaseCount('notifications', 1);
        $this->assertDatabaseCount('cache', 1);
    }

    public function test_execute_is_rejected_when_retention_disabled_and_conflicting_flags_are_rejected(): void
    {
        [$user, $project, $monitor] = $this->createProjectGraph();
        $this->insertMonitorCheck($monitor, CarbonImmutable::now('UTC')->subDays(120));

        // --execute rejected while retention.enabled = false
        $this->artisan('pulseops:prune', ['--execute' => true])
            ->assertExitCode(1);
        $this->assertDatabaseCount('monitor_checks', 1);

        // Conflicting --dry-run and --execute rejected even when enabled
        config(['retention.enabled' => true]);
        $this->artisan('pulseops:prune', ['--dry-run' => true, '--execute' => true])
            ->assertExitCode(1);
        $this->assertDatabaseCount('monitor_checks', 1);
    }

    public function test_unsupported_deferred_and_disabled_categories_and_invalid_config_are_rejected(): void
    {
        config(['retention.enabled' => true]);

        foreach (['error_events', 'notification_deliveries', 'failed_jobs', 'users', 'unknown_table'] as $badCategory) {
            $this->artisan('pulseops:prune', ['--dry-run' => true, '--category' => [$badCategory]])
                ->assertExitCode(1);
        }

        // Disabled category cannot be executed via CLI override
        config(['retention.categories.monitor_checks.enabled' => false]);
        $this->artisan('pulseops:prune', ['--execute' => true, '--category' => ['monitor_checks']])
            ->assertExitCode(1);
        config(['retention.categories.monitor_checks.enabled' => true]);

        // Validator rejects invalid periods, batch sizes, and budgets
        $validator = app(RetentionConfigValidator::class);
        $base = config('retention');
        $base['enabled'] = true;

        $invalidCases = [
            ['categories' => ['monitor_checks' => ['enabled' => true, 'days' => 30]]], // < 35d analytics floor
            ['categories' => ['read_notifications' => ['enabled' => true, 'days' => 3]]], // < 7d floor
            ['categories' => ['expired_cache' => ['enabled' => true, 'grace_seconds' => 10]]], // < 60s floor
            ['batch_size' => 10], // < 50
            ['batch_size' => 10000], // > 5000
            ['batch_size' => 500, 'max_rows_per_run' => 100], // < batch_size
            ['batch_size' => 500, 'max_rows_per_run' => -5],
        ];

        foreach ($invalidCases as $override) {
            $candidate = array_replace_recursive($base, $override);
            try {
                $validator->validate($candidate);
                $this->fail('Expected InvalidArgumentException for invalid config: ' . json_encode($override));
            } catch (InvalidArgumentException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_monitor_checks_retention_respects_utc_boundary_and_preserves_monitor_and_incident_state(): void
    {
        config(['retention.enabled' => true]);

        [$user, $project, $monitor] = $this->createProjectGraph();

        $incident = Incident::create([
            'project_id' => $project->id,
            'dedup_key' => "monitor:{$monitor->id}",
            'title' => 'Monitor Down',
            'severity' => Incident::SEVERITY_CRITICAL,
            'status' => Incident::STATUS_OPEN,
            'started_at' => now()->utc()->subHours(2),
        ]);
        IncidentSource::create([
            'incident_id' => $incident->id,
            'source_type' => IncidentSource::TYPE_MONITOR,
            'source_id' => $monitor->id,
            'status' => IncidentSource::STATUS_ACTIVE,
            'triggered_at' => now()->utc()->subHours(2),
        ]);
        IncidentTimelineEvent::create([
            'incident_id' => $incident->id,
            'type' => IncidentTimelineEvent::TYPE_INCIDENT_CREATED,
            'description' => 'Opened',
            'created_at' => now()->utc()->subHours(2),
        ]);

        $nowUtc = CarbonImmutable::parse('2026-12-24 12:00:00', 'UTC');
        $cutoff = $nowUtc->subDays(90);

        $oldCheckId = $this->insertMonitorCheck($monitor, $cutoff->subSecond());
        $exactBoundaryId = $this->insertMonitorCheck($monitor, $cutoff);
        $recentCheckId = $this->insertMonitorCheck($monitor, $cutoff->addSecond());

        $report = app(DataRetentionPruner::class)->run(
            execute: true,
            requestedCategories: ['monitor_checks'],
            now: $nowUtc
        );

        $this->assertSame(1, $report['total_deleted']);
        $this->assertDatabaseMissing('monitor_checks', ['id' => $oldCheckId]);
        $this->assertDatabaseHas('monitor_checks', ['id' => $exactBoundaryId]);
        $this->assertDatabaseHas('monitor_checks', ['id' => $recentCheckId]);

        // Monitor operational state and incident tables remain untouched
        $freshMonitor = $monitor->fresh();
        $this->assertSame('healthy', $freshMonitor->status);
        $this->assertSame(5, $freshMonitor->consecutive_successes);
        $this->assertDatabaseCount('incidents', 1);
        $this->assertDatabaseCount('incident_sources', 1);
        $this->assertDatabaseCount('incident_timeline_events', 1);
    }

    public function test_read_notifications_retention_protects_unread_and_recently_read_alerts(): void
    {
        config(['retention.enabled' => true]);

        [$user, $project, $monitor] = $this->createProjectGraph();
        $nowUtc = CarbonImmutable::parse('2026-12-24 12:00:00', 'UTC');

        $oldReadId = $this->insertNotification($user, $nowUtc->subDays(200), $nowUtc->subDays(91));
        $unreadOldId = $this->insertNotification($user, $nowUtc->subDays(200), null);
        $oldCreatedRecentlyReadId = $this->insertNotification($user, $nowUtc->subDays(200), $nowUtc->subDay());

        $report = app(DataRetentionPruner::class)->run(
            execute: true,
            requestedCategories: ['read_notifications'],
            now: $nowUtc
        );

        $this->assertSame(1, $report['total_deleted']);
        $this->assertDatabaseMissing('notifications', ['id' => $oldReadId]);
        $this->assertDatabaseHas('notifications', ['id' => $unreadOldId]);
        $this->assertDatabaseHas('notifications', ['id' => $oldCreatedRecentlyReadId]);
    }

    public function test_expired_cache_retention_respects_grace_period_renewal_guard_and_cache_locks(): void
    {
        config(['retention.enabled' => true]);

        $nowUtc = CarbonImmutable::parse('2026-12-24 12:00:00', 'UTC');
        $nowUnix = $nowUtc->getTimestamp();

        $this->insertCacheRow('expired-old', $nowUnix - 301);
        $this->insertCacheRow('expired-renewed-midrun', $nowUnix - 400);
        $this->insertCacheRow('expired-grace', $nowUnix - 120);
        $this->insertCacheRow('unexpired', $nowUnix + 600);

        DB::table('cache_locks')->insert([
            'key' => 'some-lock',
            'owner' => 'worker-1',
            'expiration' => $nowUnix - 1000,
        ]);

        // Simulate concurrent cache renewal right before DELETE phase
        $pruner = app(DataRetentionPruner::class);
        $report = $pruner->run(
            execute: true,
            requestedCategories: ['expired_cache'],
            now: $nowUtc,
            afterBatchHook: function (string $phase, string $category) use ($nowUnix): void {
                if ($phase === 'before_delete' && $category === 'expired_cache') {
                    DB::table('cache')
                        ->where('key', 'expired-renewed-midrun')
                        ->update(['expiration' => $nowUnix + 300]);
                }
            }
        );

        $this->assertSame(1, $report['total_deleted']);
        $this->assertDatabaseMissing('cache', ['key' => 'expired-old']);
        $this->assertDatabaseHas('cache', ['key' => 'expired-renewed-midrun']);
        $this->assertDatabaseHas('cache', ['key' => 'expired-grace']);
        $this->assertDatabaseHas('cache', ['key' => 'unexpired']);
        $this->assertDatabaseHas('cache_locks', ['key' => 'some-lock']);

        // Non-database cache driver skips safely
        config(['cache.default' => 'array']);
        $skippedReport = $pruner->run(execute: true, requestedCategories: ['expired_cache'], now: $nowUtc);
        $this->assertSame('skipped', $skippedReport['results'][0]['status']);
    }

    public function test_batching_global_budget_category_isolation_and_ineligible_loop_guard(): void
    {
        config(['retention.enabled' => true]);

        [$user, $project, $monitor] = $this->createProjectGraph();
        $nowUtc = CarbonImmutable::parse('2026-12-24 12:00:00', 'UTC');
        $old = $nowUtc->subDays(120);

        for ($i = 0; $i < 80; $i++) {
            $this->insertMonitorCheck($monitor, $old->subMinutes($i));
        }
        for ($i = 0; $i < 40; $i++) {
            $this->insertNotification($user, $old, $old->subMinutes($i));
        }

        // 1. Category isolation (--category=monitor_checks leaves notifications untouched)
        //    with batch_size=50, max_rows=60 -> deletes exactly 60 monitor_checks
        $this->artisan('pulseops:prune', [
            '--execute' => true,
            '--category' => ['monitor_checks'],
            '--batch-size' => 50,
            '--max-rows' => 60,
        ])->assertExitCode(0);

        $this->assertDatabaseCount('monitor_checks', 20);
        $this->assertDatabaseCount('notifications', 40);

        // 2. Global budget across categories: remaining 20 monitor_checks + 40 notifications = 60,
        //    capped at max_rows=50 leaves 30 notifications for the next run.
        $this->artisan('pulseops:prune', [
            '--execute' => true,
            '--batch-size' => 50,
            '--max-rows' => 50,
        ])->assertExitCode(0);

        $this->assertDatabaseCount('monitor_checks', 0);
        $this->assertDatabaseCount('notifications', 10);

        // 3. Repeated execution drains remainder and is then idempotent
        $this->artisan('pulseops:prune', ['--execute' => true])->assertExitCode(0);
        $this->assertDatabaseCount('notifications', 0);

        $repeat = app(DataRetentionPruner::class)->run(execute: true, now: $nowUtc);
        $this->assertSame(0, $repeat['total_deleted']);

        // 4. Infinite-loop guard: all selected rows become ineligible between SELECT and DELETE
        $this->insertCacheRow('all-renewed', $nowUtc->getTimestamp() - 500);
        $loopGuardReport = app(DataRetentionPruner::class)->run(
            execute: true,
            requestedCategories: ['expired_cache'],
            now: $nowUtc,
            afterBatchHook: function (string $phase) use ($nowUtc): void {
                if ($phase === 'before_delete') {
                    DB::table('cache')->where('key', 'all-renewed')->update(['expiration' => $nowUtc->getTimestamp() + 500]);
                }
            }
        );
        $this->assertSame('stopped_ineligible', $loopGuardReport['results'][0]['status']);
        $this->assertSame(0, $loopGuardReport['total_deleted']);
    }

    public function test_overlap_lock_prevents_concurrent_live_run_and_releases_on_failure(): void
    {
        config(['retention.enabled' => true]);

        [$user, $project, $monitor] = $this->createProjectGraph();
        $this->insertMonitorCheck($monitor, CarbonImmutable::now('UTC')->subDays(120));

        // 1. Held lock prevents live execution with zero deletions
        $heldLock = Cache::lock(DataRetentionPruner::LOCK_KEY, 180);
        $this->assertTrue($heldLock->get());

        $this->artisan('pulseops:prune', ['--execute' => true])
            ->assertExitCode(1);
        $this->assertDatabaseCount('monitor_checks', 1);

        $heldLock->release();

        // 2. If execution fails mid-run (e.g. bad DB query / exception), lock is still released in finally
        $failingPruner = new class(app(RetentionConfigValidator::class)) extends DataRetentionPruner {
            public function run(
                bool $execute,
                array $requestedCategories = [],
                mixed $batchSizeOverride = null,
                mixed $maxRowsOverride = null,
                ?CarbonImmutable $now = null,
                ?callable $afterBatchHook = null
            ): array {
                throw new RuntimeException('Simulated pruner crash');
            }
        };
        $this->app->instance(DataRetentionPruner::class, $failingPruner);

        try {
            $this->artisan('pulseops:prune', ['--execute' => true]);
            $this->fail('Expected RuntimeException');
        } catch (RuntimeException) {
            // expected
        }

        // Lock must be free immediately after failure
        $reacquired = Cache::lock(DataRetentionPruner::LOCK_KEY, 60);
        $this->assertTrue($reacquired->get());
        $reacquired->release();
    }

    public function test_permanent_deferred_records_dashboard_analytics_mttr_and_realtime_are_preserved(): void
    {
        config(['retention.enabled' => true]);

        [$user, $project, $monitor] = $this->createProjectGraph();
        $nowUtc = CarbonImmutable::now('UTC');

        // Permanent + deferred records older than 90 days
        $issue = ErrorIssue::create([
            'project_id' => $project->id,
            'fingerprint' => hash('sha256', 'old-issue'),
            'exception_class' => 'RuntimeException',
            'message' => 'Old error',
            'status' => 'unresolved',
            'occurrences_count' => 1,
            'first_seen_at' => $nowUtc->subDays(120),
            'last_seen_at' => $nowUtc->subDays(120),
        ]);
        ErrorEvent::create([
            'error_issue_id' => $issue->id,
            'stack_trace' => [['file' => 'App.php', 'line' => 1]],
            'environment' => 'production',
            'occurred_at' => $nowUtc->subDays(120),
            'ingested_at' => $nowUtc->subDays(120),
        ]);

        $incident = Incident::create([
            'project_id' => $project->id,
            'title' => 'Long Incident',
            'severity' => Incident::SEVERITY_CRITICAL,
            'status' => Incident::STATUS_RESOLVED,
            'resolution_type' => Incident::RESOLUTION_MANUAL,
            'started_at' => $nowUtc->subDays(100),
            'resolved_at' => $nowUtc->subDays(2),
        ]);
        $timelineEvent = IncidentTimelineEvent::create([
            'incident_id' => $incident->id,
            'type' => IncidentTimelineEvent::TYPE_INCIDENT_CREATED,
            'description' => 'Opened 100d ago',
            'created_at' => $nowUtc->subDays(100),
        ]);
        IncidentTimelineEvent::create([
            'incident_id' => $incident->id,
            'type' => IncidentTimelineEvent::TYPE_RESOLVED,
            'description' => 'Resolved 2d ago',
            'created_at' => $nowUtc->subDays(2),
        ]);
        NotificationDelivery::create([
            'project_id' => $project->id,
            'incident_id' => $incident->id,
            'timeline_event_id' => $timelineEvent->id,
            'event_type' => NotificationDelivery::EVENT_OPENED,
            'channel' => NotificationDelivery::CHANNEL_IN_APP,
            'status' => NotificationDelivery::STATUS_SENT,
            'attempts' => 1,
            'max_attempts' => 3,
            'sent_at' => $nowUtc->subDays(100),
        ]);

        // Monitor checks: 2 old (> 90d) eligible for deletion + 2 recent (within 7d) for 24h/7d/30d analytics
        $this->insertMonitorCheck($monitor, $nowUtc->subDays(120), false, 999);
        $this->insertMonitorCheck($monitor, $nowUtc->subDays(100), true, 120);
        $this->insertMonitorCheck($monitor, $nowUtc->subHours(2), true, 40);
        $this->insertMonitorCheck($monitor, $nowUtc->subDays(5), true, 60);

        $analytics = app(DashboardAnalyticsService::class);
        $projects = Project::where('user_id', $user->id)->get();
        $nowMutable = $nowUtc->toMutable();

        $before30d = $analytics->getAnalytics($user, $projects, 'all', '30d', $nowMutable);
        $before7d = $analytics->getAnalytics($user, $projects, 'all', '7d', $nowMutable);
        $before24h = $analytics->getAnalytics($user, $projects, 'all', '24h', $nowMutable);

        Event::fake([
            ErrorTrackingUpdated::class,
            MonitoringUpdated::class,
            IncidentUpdated::class,
            NotificationDeliveriesUpdated::class,
            UserRealtimeSignal::class,
        ]);

        $this->artisan('pulseops:prune', ['--execute' => true])
            ->assertExitCode(0);

        // Deferred and permanent tables completely untouched
        $this->assertDatabaseCount('error_issues', 1);
        $this->assertDatabaseCount('error_events', 1);
        $this->assertDatabaseCount('incidents', 1);
        $this->assertDatabaseCount('incident_timeline_events', 2);
        $this->assertDatabaseCount('notification_deliveries', 1);
        $this->assertDatabaseCount('monitor_checks', 2);

        // Dashboard analytics (all ranges + cycle MTTR) identical after pruning
        $after30d = $analytics->getAnalytics($user, $projects, 'all', '30d', $nowMutable);
        $after7d = $analytics->getAnalytics($user, $projects, 'all', '7d', $nowMutable);
        $after24h = $analytics->getAnalytics($user, $projects, 'all', '24h', $nowMutable);

        $this->assertSame($before30d, $after30d);
        $this->assertSame($before7d, $after7d);
        $this->assertSame($before24h, $after24h);
        $this->assertNotNull($after30d['period_metrics']['incidents']['mttr_seconds']);

        // Zero realtime events dispatched
        Event::assertNothingDispatched();
    }
}
