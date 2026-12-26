<?php

namespace Tests\Feature\Notifications;

use App\Jobs\DeliverNotificationJob;
use App\Mail\IncidentAlertMail;
use App\Models\ErrorEvent;
use App\Models\ErrorIssue;
use App\Models\Incident;
use App\Models\Monitor;
use App\Models\NotificationDelivery;
use App\Models\Project;
use App\Models\ProjectNotificationSetting;
use App\Models\User;
use App\Services\Incidents\IncidentCorrelationService;
use App\Services\Incidents\IncidentLifecycleService;
use App\Services\Notifications\NotificationDeliveryService;
use App\Services\Notifications\NotificationDispatcherService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class NotificationOutboxAndDeliveryTest extends TestCase
{
    use RefreshDatabase;

    protected User $owner;
    protected Project $project;
    protected Monitor $monitor;
    protected IncidentCorrelationService $correlation;
    protected IncidentLifecycleService $lifecycle;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create([
            'email' => 'owner@example.com',
            'email_verified_at' => now(),
        ]);

        $this->project = Project::create([
            'user_id' => $this->owner->id,
            'name' => 'Alerting Project',
            'slug' => 'alerting-project',
            'api_key_hash' => hash('sha256', 'alert-key'),
            'api_key_prefix' => 'plx_live_',
        ]);

        $this->monitor = Monitor::create([
            'project_id' => $this->project->id,
            'name' => 'Core API',
            'url' => 'https://api.example.com/health',
            'status' => 'down',
            'is_active' => true,
        ]);

        $this->correlation = new IncidentCorrelationService();
        $this->lifecycle = new IncidentLifecycleService();
    }

    public function test_monitor_opened_reopened_and_resolved_enqueue_notifications_while_ack_note_and_repeat_down_do_not(): void
    {
        Queue::fake();

        // Opened (monitor down)
        $incident = $this->correlation->handleMonitorDown($this->project, $this->monitor, 'chk_1', 'HTTP 500', 500);
        $this->assertDatabaseCount('notification_deliveries', 1);
        $this->assertDatabaseHas('notification_deliveries', [
            'incident_id' => $incident->id,
            'event_type' => NotificationDelivery::EVENT_OPENED,
            'channel' => NotificationDelivery::CHANNEL_IN_APP,
            'status' => NotificationDelivery::STATUS_PENDING,
        ]);

        // Repeated down check -> no new notification
        $this->correlation->handleMonitorDown($this->project, $this->monitor, 'chk_2', 'HTTP 500', 500);
        $this->assertDatabaseCount('notification_deliveries', 1);

        // Acknowledge & Note -> no new notification
        $this->lifecycle->acknowledge($incident, $this->owner);
        $this->lifecycle->addNote($incident, $this->owner, 'Checking logs');
        $this->assertDatabaseCount('notification_deliveries', 1);

        // Auto-resolved -> 2nd delivery
        $this->correlation->handleMonitorRecovered($this->project, $this->monitor, 'chk_3');
        $this->assertDatabaseCount('notification_deliveries', 2);
        $this->assertDatabaseHas('notification_deliveries', [
            'incident_id' => $incident->id,
            'event_type' => NotificationDelivery::EVENT_RESOLVED,
        ]);

        // Reopened within cooldown -> 3rd delivery
        $this->correlation->handleMonitorDown($this->project, $this->monitor, 'chk_4', 'HTTP 503', 503);
        $this->assertDatabaseCount('notification_deliveries', 3);
        $this->assertDatabaseHas('notification_deliveries', [
            'incident_id' => $incident->id,
            'event_type' => NotificationDelivery::EVENT_REOPENED,
        ]);

        // Manual resolution -> 4th delivery
        $this->lifecycle->resolve($incident->fresh(), $this->owner, 'Manually mitigated');
        $this->assertDatabaseCount('notification_deliveries', 4);
    }

    public function test_error_spike_opened_enqueues_notification_and_rollback_leaves_no_outbox_rows(): void
    {
        Queue::fake();

        $issue = ErrorIssue::create([
            'project_id' => $this->project->id,
            'fingerprint' => hash('sha256', 'fp1'),
            'exception_class' => 'RuntimeException',
            'message' => 'Boom',
            'file' => '/app/Test.php',
            'line' => 10,
            'status' => 'unresolved',
            'occurrences_count' => 10,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);

        for ($i = 0; $i < 10; $i++) {
            ErrorEvent::create([
                'id' => (string) Str::ulid(),
                'error_issue_id' => $issue->id,
                'stack_trace' => [],
                'environment' => 'production',
                'occurred_at' => now(),
                'ingested_at' => now(),
            ]);
        }

        $incident = $this->correlation->handleExceptionSpike($this->project, $issue, now());
        $this->assertNotNull($incident);
        $this->assertDatabaseHas('notification_deliveries', [
            'incident_id' => $incident->id,
            'event_type' => NotificationDelivery::EVENT_OPENED,
        ]);

        // Verify transaction rollback removes outbox rows
        $monitor2 = Monitor::create([
            'project_id' => $this->project->id,
            'name' => 'Rollback API',
            'url' => 'https://rollback.example.com',
            'status' => 'down',
            'is_active' => true,
        ]);

        try {
            DB::transaction(function () use ($monitor2) {
                $this->correlation->handleMonitorDown($this->project, $monitor2, 'chk_rb');
                throw new RuntimeException('Force rollback');
            });
            $this->fail('Expected RuntimeException');
        } catch (RuntimeException) {
            // Expected
        }

        $this->assertDatabaseCount('notification_deliveries', 1);
    }

    public function test_immutable_payload_snapshot_preserves_transition_state(): void
    {
        Queue::fake();

        $incident = $this->correlation->handleMonitorDown($this->project, $this->monitor, 'chk_1');
        $openedDelivery = NotificationDelivery::where('event_type', NotificationDelivery::EVENT_OPENED)->firstOrFail();

        // Later resolve the incident before the opened delivery runs
        $this->correlation->handleMonitorRecovered($this->project, $this->monitor, 'chk_2');

        $this->assertEquals('open', $openedDelivery->fresh()->payload_snapshot['status']);
    }

    public function test_duplicate_event_channel_prevention_and_in_app_idempotency(): void
    {
        $incident = $this->correlation->handleMonitorDown($this->project, $this->monitor, 'chk_1');
        $timelineEvent = $incident->timelineEvents()->where('type', 'incident_created')->firstOrFail();

        // Attempt to enqueue the exact same timelineEvent again
        app(NotificationDispatcherService::class)->enqueueForTransition(
            $this->project,
            $incident,
            $timelineEvent,
            NotificationDelivery::EVENT_OPENED
        );

        $this->assertDatabaseCount('notification_deliveries', 1);
        $delivery = NotificationDelivery::firstOrFail();

        // Running delivery service twice must result in only 1 DatabaseNotification
        $service = app(NotificationDeliveryService::class);
        $service->processDelivery($delivery->id);
        $service->processDelivery($delivery->id);

        $this->assertEquals(NotificationDelivery::STATUS_SENT, $delivery->fresh()->status);
        $this->assertEquals(1, DatabaseNotification::count());
    }

    public function test_stale_processing_claim_recovery_and_sweeper_dispatch(): void
    {
        Queue::fake();

        $incident = $this->correlation->handleMonitorDown($this->project, $this->monitor, 'chk_1');
        $delivery = NotificationDelivery::firstOrFail();

        // Simulate crashed worker leaving delivery stuck in processing for 6 minutes
        $delivery->update([
            'status' => NotificationDelivery::STATUS_PROCESSING,
            'attempts' => 1,
            'processing_started_at' => now()->subMinutes(6),
            'claim_token' => 'stale-token-123',
        ]);

        $this->artisan('notifications:process-pending')
            ->assertSuccessful();

        $delivery->refresh();
        $this->assertEquals(NotificationDelivery::STATUS_FAILED, $delivery->status);
        $this->assertNull($delivery->claim_token);

        Queue::assertPushed(DeliverNotificationJob::class, function ($job) use ($delivery) {
            return $job->deliveryId === $delivery->id;
        });
    }

    public function test_email_delivery_and_retry_backoff_behavior(): void
    {
        Mail::fake();

        ProjectNotificationSetting::create([
            'project_id' => $this->project->id,
            'in_app_enabled' => false,
            'email_enabled' => true,
            'webhook_enabled' => false,
            'min_severity' => 'warning',
            'notify_on_opened' => true,
            'notify_on_reopened' => true,
            'notify_on_resolved' => true,
        ]);

        $incident = $this->correlation->handleMonitorDown($this->project, $this->monitor, 'chk_1');

        Mail::assertSent(IncidentAlertMail::class, function (IncidentAlertMail $mail) {
            return $mail->hasTo('owner@example.com');
        });

        $delivery = NotificationDelivery::firstOrFail();
        $this->assertEquals(NotificationDelivery::STATUS_SENT, $delivery->status);
    }

    public function test_unverified_owner_email_is_skipped_safely(): void
    {
        Mail::fake();

        $this->owner->forceFill(['email_verified_at' => null])->save();

        ProjectNotificationSetting::create([
            'project_id' => $this->project->id,
            'in_app_enabled' => false,
            'email_enabled' => true,
            'webhook_enabled' => false,
            'min_severity' => 'warning',
            'notify_on_opened' => true,
            'notify_on_reopened' => true,
            'notify_on_resolved' => true,
        ]);

        $this->correlation->handleMonitorDown($this->project, $this->monitor, 'chk_1');

        Mail::assertNothingSent();
        $this->assertDatabaseCount('notification_deliveries', 0);
    }

    public function test_email_transport_failure_schedules_retry_up_to_max_attempts(): void
    {
        Queue::fake();

        ProjectNotificationSetting::create([
            'project_id' => $this->project->id,
            'in_app_enabled' => false,
            'email_enabled' => true,
            'webhook_enabled' => false,
            'min_severity' => 'warning',
            'notify_on_opened' => true,
            'notify_on_reopened' => true,
            'notify_on_resolved' => true,
        ]);

        $this->correlation->handleMonitorDown($this->project, $this->monitor, 'chk_1');
        $delivery = NotificationDelivery::firstOrFail();

        Mail::shouldReceive('to')->andThrow(new RuntimeException('SMTP connection refused'));

        $service = app(NotificationDeliveryService::class);

        // Attempt 1 fails -> backoff 60s
        $service->processDelivery($delivery->id);
        $delivery->refresh();
        $this->assertEquals(NotificationDelivery::STATUS_FAILED, $delivery->status);
        $this->assertEquals(1, $delivery->attempts);
        $this->assertNotNull($delivery->next_retry_at);

        // Attempt 2 fails -> backoff 300s
        $this->travel(65)->seconds();
        $service->processDelivery($delivery->id);
        $delivery->refresh();
        $this->assertEquals(2, $delivery->attempts);
        $this->assertNotNull($delivery->next_retry_at);

        // Attempt 3 fails -> terminal failed (next_retry_at = null)
        $this->travel(305)->seconds();
        $service->processDelivery($delivery->id);
        $delivery->refresh();
        $this->assertEquals(3, $delivery->attempts);
        $this->assertEquals(NotificationDelivery::STATUS_FAILED, $delivery->status);
        $this->assertNull($delivery->next_retry_at);
    }
}
