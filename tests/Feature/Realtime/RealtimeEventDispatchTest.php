<?php

namespace Tests\Feature\Realtime;

use App\Events\Realtime\ErrorTrackingUpdated;
use App\Events\Realtime\IncidentUpdated;
use App\Events\Realtime\MonitoringUpdated;
use App\Events\Realtime\NotificationDeliveriesUpdated;
use App\Events\Realtime\UserRealtimeSignal;
use App\Jobs\CheckMonitorJob;
use App\Jobs\ProcessIngestedErrorJob;
use App\Models\Incident;
use App\Models\IncidentSource;
use App\Models\IncidentTimelineEvent;
use App\Models\Monitor;
use App\Models\NotificationDelivery;
use App\Models\Project;
use App\Models\User;
use App\Services\Dashboard\DashboardAnalyticsService;
use App\Services\Incidents\IncidentCorrelationService;
use App\Services\Incidents\IncidentLifecycleService;
use App\Services\Monitoring\MonitorExecutionResult;
use App\Services\Monitoring\SecureHttpMonitorExecutor;
use App\Services\Notifications\NotificationDeliveryService;
use App\Services\Realtime\RealtimeBroadcaster;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class RealtimeEventDispatchTest extends TestCase
{
    use RefreshDatabase;

    private function createProjectFor(User $user): Project
    {
        return Project::create([
            'user_id' => $user->id,
            'name' => 'Realtime Project',
            'slug' => 'realtime-project-'.Str::lower(Str::random(6)),
            'api_key_hash' => hash('sha256', Str::random(40)),
            'api_key_prefix' => 'po_live_rt',
        ]);
    }

    private function createMonitorFor(Project $project, array $overrides = []): Monitor
    {
        return Monitor::create(array_merge([
            'project_id' => $project->id,
            'name' => 'API Health',
            'url' => 'https://example.com/health',
            'method' => 'GET',
            'interval_minutes' => 5,
            'timeout_seconds' => 10,
            'status' => 'healthy',
            'is_active' => true,
            'consecutive_failures' => 0,
            'consecutive_successes' => 1,
        ], $overrides));
    }

    public function test_all_five_events_emit_minimal_non_sensitive_payload_contracts(): void
    {
        $projectId = (string) Str::ulid();
        $issueId = (string) Str::ulid();
        $monitorId = (string) Str::ulid();
        $incidentId = (string) Str::ulid();
        $deliveryId = (string) Str::ulid();

        $errorEvent = new ErrorTrackingUpdated($projectId, $issueId, 'event_ingested');
        $this->assertEquals([new PrivateChannel("project.{$projectId}")], $errorEvent->broadcastOn());
        $this->assertSame('errors.updated', $errorEvent->broadcastAs());
        $this->assertSame(['project_id', 'issue_id', 'action', 'occurred_at'], array_keys($errorEvent->broadcastWith()));

        $monitorEvent = new MonitoringUpdated($projectId, $monitorId, 'check_completed', 'down', true);
        $this->assertEquals([new PrivateChannel("project.{$projectId}")], $monitorEvent->broadcastOn());
        $this->assertSame('monitors.updated', $monitorEvent->broadcastAs());
        $this->assertSame(['project_id', 'monitor_id', 'action', 'status', 'status_changed', 'occurred_at'], array_keys($monitorEvent->broadcastWith()));

        $incidentEvent = new IncidentUpdated($projectId, $incidentId, 'opened', 'open', 'critical');
        $this->assertEquals([new PrivateChannel("project.{$projectId}")], $incidentEvent->broadcastOn());
        $this->assertSame('incidents.updated', $incidentEvent->broadcastAs());
        $this->assertSame(['project_id', 'incident_id', 'action', 'status', 'severity', 'occurred_at'], array_keys($incidentEvent->broadcastWith()));

        $deliveryEvent = new NotificationDeliveriesUpdated($projectId, $deliveryId, 'in_app', 'sent');
        $this->assertEquals([new PrivateChannel("project.{$projectId}")], $deliveryEvent->broadcastOn());
        $this->assertSame('deliveries.updated', $deliveryEvent->broadcastAs());
        $this->assertSame(['project_id', 'delivery_id', 'channel', 'status', 'occurred_at'], array_keys($deliveryEvent->broadcastWith()));

        $userSignal = new UserRealtimeSignal(42, UserRealtimeSignal::SCOPE_DASHBOARD_URGENT, $projectId);
        $this->assertEquals([new PrivateChannel('user.42')], $userSignal->broadcastOn());
        $this->assertSame('user.updated', $userSignal->broadcastAs());
        $this->assertSame(['scope', 'project_id', 'occurred_at'], array_keys($userSignal->broadcastWith()));

        $this->expectException(InvalidArgumentException::class);
        new UserRealtimeSignal(42, 'invalid_scope');
    }

    public function test_broadcaster_respects_commit_nested_transactions_and_rollback(): void
    {
        Event::fake([IncidentUpdated::class]);

        $broadcaster = app(RealtimeBroadcaster::class);
        $projectId = (string) Str::ulid();
        $incidentId = (string) Str::ulid();

        // 1. Rolled-back transaction emits zero events
        try {
            DB::transaction(function () use ($broadcaster, $projectId, $incidentId): void {
                $broadcaster->dispatchAfterCommit(
                    new IncidentUpdated($projectId, $incidentId, 'opened', 'open', 'critical')
                );
                throw new RuntimeException('Simulated rollback');
            });
        } catch (RuntimeException) {
            // expected
        }

        Event::assertNotDispatched(IncidentUpdated::class);

        // 2. Nested transaction only emits after outermost commit
        DB::transaction(function () use ($broadcaster, $projectId, $incidentId): void {
            DB::transaction(function () use ($broadcaster, $projectId, $incidentId): void {
                $broadcaster->dispatchAfterCommit(
                    new IncidentUpdated($projectId, $incidentId, 'opened', 'open', 'critical')
                );
            });

            // Still inside outer transaction: nothing dispatched yet
            Event::assertNotDispatched(IncidentUpdated::class);
        });

        Event::assertDispatchedTimes(IncidentUpdated::class, 1);
    }

    public function test_broadcasting_failure_is_isolated_and_trips_circuit_breaker(): void
    {
        $now = 1_700_000_000;
        $broadcaster = new RealtimeBroadcaster(
            app(DashboardAnalyticsService::class),
            static function () use (&$now): int {
                return $now;
            }
        );

        $this->app->instance(RealtimeBroadcaster::class, $broadcaster);

        // Simulate Reverb HTTP push throwing an exception
        $attempts = 0;
        Event::listen(IncidentUpdated::class, function () use (&$attempts): void {
            $attempts++;
            throw new RuntimeException('Reverb server unreachable');
        });

        $owner = User::factory()->create();
        $project = $this->createProjectFor($owner);

        $incident = Incident::create([
            'project_id' => $project->id,
            'title' => 'Monitor Down',
            'severity' => Incident::SEVERITY_CRITICAL,
            'status' => Incident::STATUS_OPEN,
            'started_at' => now(),
        ]);

        // Core mutation must succeed and persist even when broadcasting throws
        $resolved = app(IncidentLifecycleService::class)->resolve($incident, $owner, 'Fixed');

        $this->assertSame(Incident::STATUS_RESOLVED, $resolved->fresh()->status);
        $this->assertTrue($broadcaster->isCircuitOpen());
        $this->assertSame(1, $attempts);

        // Subsequent sendNow while circuit is open short-circuits immediately without attempting dispatch
        $secondAttempt = $broadcaster->sendNow(
            new IncidentUpdated($project->id, $incident->id, 'note_added', 'resolved', 'critical')
        );
        $this->assertFalse($secondAttempt);
        $this->assertSame(1, $attempts);

        // After 30-second cooldown expires, circuit closes again
        $now += RealtimeBroadcaster::FAILURE_COOLDOWN_SECONDS;
        $this->assertFalse($broadcaster->isCircuitOpen());
    }

    public function test_urgent_mutation_invalidates_only_affected_owner_dashboard_cache_keys(): void
    {
        Event::fake([IncidentUpdated::class, UserRealtimeSignal::class]);

        $owner = User::factory()->create();
        $otherUser = User::factory()->create();

        $projectA = $this->createProjectFor($owner);
        $projectB = $this->createProjectFor($owner);
        $otherProject = $this->createProjectFor($otherUser);

        $analytics = app(DashboardAnalyticsService::class);

        // Populate cache keys for owner (projectA, projectB, all) and otherUser
        foreach (['24h', '7d', '30d'] as $range) {
            Cache::put($analytics->buildCacheKey($owner->id, 'all', $range), ['cached' => true], 45);
            Cache::put($analytics->buildCacheKey($owner->id, $projectA->id, $range), ['cached' => true], 45);
            Cache::put($analytics->buildCacheKey($owner->id, $projectB->id, $range), ['cached' => true], 45);
            Cache::put($analytics->buildCacheKey($otherUser->id, 'all', $range), ['cached' => true], 45);
            Cache::put($analytics->buildCacheKey($otherUser->id, $otherProject->id, $range), ['cached' => true], 45);
        }

        $monitor = $this->createMonitorFor($projectA, ['status' => 'down']);

        // Urgent mutation: incident opened on projectA
        app(IncidentCorrelationService::class)->handleMonitorDown($projectA, $monitor);

        // Owner's 'all' and projectA keys across all 3 ranges MUST be invalidated
        foreach (['24h', '7d', '30d'] as $range) {
            $this->assertNull(Cache::get($analytics->buildCacheKey($owner->id, 'all', $range)));
            $this->assertNull(Cache::get($analytics->buildCacheKey($owner->id, $projectA->id, $range)));

            // Unrelated projectB and otherUser keys MUST remain cached
            $this->assertNotNull(Cache::get($analytics->buildCacheKey($owner->id, $projectB->id, $range)));
            $this->assertNotNull(Cache::get($analytics->buildCacheKey($otherUser->id, 'all', $range)));
            $this->assertNotNull(Cache::get($analytics->buildCacheKey($otherUser->id, $otherProject->id, $range)));
        }

        Event::assertDispatched(IncidentUpdated::class, fn (IncidentUpdated $e) => $e->projectId === $projectA->id && $e->action === 'opened');
        Event::assertDispatched(UserRealtimeSignal::class, fn (UserRealtimeSignal $e) => $e->userId === $owner->id && $e->scope === UserRealtimeSignal::SCOPE_DASHBOARD_URGENT);
    }

    public function test_routine_telemetry_preserves_dashboard_cache_and_emits_telemetry_scope(): void
    {
        Event::fake([MonitoringUpdated::class, ErrorTrackingUpdated::class, UserRealtimeSignal::class]);

        $owner = User::factory()->create();
        $project = $this->createProjectFor($owner);
        $monitor = $this->createMonitorFor($project, ['status' => 'healthy']);

        $analytics = app(DashboardAnalyticsService::class);
        $cacheKey = $analytics->buildCacheKey($owner->id, $project->id, '24h');
        Cache::put($cacheKey, ['cached' => 'preserved'], 45);

        // 1. Healthy -> Healthy monitor check is routine telemetry
        $executor = Mockery::mock(SecureHttpMonitorExecutor::class);
        $executor->shouldReceive('execute')->once()->andReturn(MonitorExecutionResult::success(200, 42));

        (new CheckMonitorJob($monitor->id))->handle($executor);

        $this->assertSame(['cached' => 'preserved'], Cache::get($cacheKey));
        Event::assertDispatched(MonitoringUpdated::class, fn (MonitoringUpdated $e) => $e->monitorId === $monitor->id && $e->action === 'check_completed');
        Event::assertDispatched(UserRealtimeSignal::class, fn (UserRealtimeSignal $e) => $e->scope === UserRealtimeSignal::SCOPE_DASHBOARD_TELEMETRY);
        Event::assertNotDispatched(UserRealtimeSignal::class, fn (UserRealtimeSignal $e) => $e->scope === UserRealtimeSignal::SCOPE_DASHBOARD_URGENT);

        // 2. First error creates issue (urgent -> invalidates cache); second occurrence of same issue is routine telemetry
        $basePayload = [
            'exception' => [
                'class' => 'RuntimeException',
                'message' => 'Boom',
                'file' => '/app/Service.php',
                'line' => 99,
            ],
            'environment' => 'production',
            'occurred_at' => now()->toIso8601String(),
            'ingested_at' => now()->toIso8601String(),
        ];

        (new ProcessIngestedErrorJob($project->id, array_merge($basePayload, ['event_id' => (string) Str::ulid()])))->handle();
        $this->assertNull(Cache::get($cacheKey));

        // Re-prime cache and ingest a second occurrence for the same issue
        Cache::put($cacheKey, ['cached' => 'still-here'], 45);
        Event::fake([ErrorTrackingUpdated::class, UserRealtimeSignal::class]);

        (new ProcessIngestedErrorJob($project->id, array_merge($basePayload, ['event_id' => (string) Str::ulid()])))->handle();

        $this->assertSame(['cached' => 'still-here'], Cache::get($cacheKey));
        Event::assertDispatched(ErrorTrackingUpdated::class, 1);
        Event::assertDispatched(UserRealtimeSignal::class, fn (UserRealtimeSignal $e) => $e->scope === UserRealtimeSignal::SCOPE_DASHBOARD_TELEMETRY);
        Event::assertNotDispatched(UserRealtimeSignal::class, fn (UserRealtimeSignal $e) => $e->scope === UserRealtimeSignal::SCOPE_DASHBOARD_URGENT);
    }

    public function test_idempotent_mutations_do_not_emit_duplicate_broadcasts(): void
    {
        Event::fake([IncidentUpdated::class, MonitoringUpdated::class, UserRealtimeSignal::class]);

        $owner = User::factory()->create();
        $project = $this->createProjectFor($owner);
        $monitor = $this->createMonitorFor($project, ['status' => 'down']);

        $correlation = app(IncidentCorrelationService::class);
        $lifecycle = app(IncidentLifecycleService::class);

        $incident = $correlation->handleMonitorDown($project, $monitor);
        $this->assertNotNull($incident);

        // Reset fake after initial open
        Event::fake([IncidentUpdated::class, MonitoringUpdated::class, UserRealtimeSignal::class]);

        // Repeated still-down check must NOT broadcast
        $correlation->handleMonitorStillDown($project, $monitor);
        Event::assertNotDispatched(IncidentUpdated::class);

        // First acknowledge broadcasts once; second idempotent acknowledge broadcasts zero times
        $lifecycle->acknowledge($incident, $owner);
        Event::assertDispatchedTimes(IncidentUpdated::class, 1);

        Event::fake([IncidentUpdated::class, UserRealtimeSignal::class]);
        $lifecycle->acknowledge($incident->fresh(), $owner);
        Event::assertNotDispatched(IncidentUpdated::class);
        Event::assertNotDispatched(UserRealtimeSignal::class);

        // Duplicate pause on already-paused monitor emits zero broadcasts
        $pausedMonitor = $this->createMonitorFor($project, ['status' => 'paused', 'is_active' => false]);
        Event::fake([MonitoringUpdated::class, UserRealtimeSignal::class]);

        $this->actingAs($owner)
            ->post(route('projects.monitors.pause', [$project, $pausedMonitor]))
            ->assertRedirect();

        Event::assertNotDispatched(MonitoringUpdated::class);
        Event::assertNotDispatched(UserRealtimeSignal::class);
    }

    public function test_notification_delivery_and_read_actions_emit_notifications_scope_and_respect_idempotency(): void
    {
        Event::fake([NotificationDeliveriesUpdated::class, UserRealtimeSignal::class]);

        $owner = User::factory()->create();
        $project = $this->createProjectFor($owner);

        $incident = Incident::create([
            'project_id' => $project->id,
            'title' => 'Checkout API Down',
            'severity' => Incident::SEVERITY_CRITICAL,
            'status' => Incident::STATUS_OPEN,
            'started_at' => now(),
        ]);

        $timelineEvent = IncidentTimelineEvent::create([
            'incident_id' => $incident->id,
            'type' => IncidentTimelineEvent::TYPE_INCIDENT_CREATED,
            'description' => 'Incident opened.',
        ]);

        $delivery = NotificationDelivery::create([
            'project_id' => $project->id,
            'incident_id' => $incident->id,
            'timeline_event_id' => $timelineEvent->id,
            'event_type' => NotificationDelivery::EVENT_OPENED,
            'channel' => NotificationDelivery::CHANNEL_IN_APP,
            'status' => NotificationDelivery::STATUS_PENDING,
            'attempts' => 0,
            'max_attempts' => 3,
            'payload_snapshot' => [
                'incident_id' => $incident->id,
                'project_id' => $project->id,
                'project_name' => $project->name,
                'title' => $incident->title,
                'severity' => $incident->severity,
                'status' => $incident->status,
                'event_type' => NotificationDelivery::EVENT_OPENED,
            ],
        ]);

        // 1. In-app delivery emits deliveries.updated + user.updated (notifications) + user.updated (dashboard_telemetry)
        app(NotificationDeliveryService::class)->processDelivery($delivery->id);

        Event::assertDispatched(NotificationDeliveriesUpdated::class, fn (NotificationDeliveriesUpdated $e) => $e->deliveryId === $delivery->id && $e->status === 'sent');
        Event::assertDispatched(UserRealtimeSignal::class, fn (UserRealtimeSignal $e) => $e->userId === $owner->id && $e->scope === UserRealtimeSignal::SCOPE_NOTIFICATIONS);
        Event::assertDispatched(UserRealtimeSignal::class, fn (UserRealtimeSignal $e) => $e->userId === $owner->id && $e->scope === UserRealtimeSignal::SCOPE_DASHBOARD_TELEMETRY);

        // 2. Mark single notification as read emits once; repeating markAsRead emits zero times
        $notification = DatabaseNotification::where('notifiable_id', $owner->id)->firstOrFail();

        Event::fake([UserRealtimeSignal::class]);
        $this->actingAs($owner)
            ->post(route('notifications.read', $notification->id))
            ->assertRedirect();

        Event::assertDispatchedTimes(UserRealtimeSignal::class, 1);
        Event::assertDispatched(UserRealtimeSignal::class, fn (UserRealtimeSignal $e) => $e->scope === UserRealtimeSignal::SCOPE_NOTIFICATIONS);

        Event::fake([UserRealtimeSignal::class]);
        $this->actingAs($owner)
            ->post(route('notifications.read', $notification->id))
            ->assertRedirect();

        Event::assertNotDispatched(UserRealtimeSignal::class);

        // 3. Mark all as read with 0 unread emits zero times
        $this->actingAs($owner)
            ->post(route('notifications.read-all'))
            ->assertRedirect();

        Event::assertNotDispatched(UserRealtimeSignal::class);
    }

    public function test_inner_transaction_commit_followed_by_outer_transaction_rollback_emits_no_events_or_cache_invalidation(): void
    {
        Event::fake([IncidentUpdated::class, UserRealtimeSignal::class]);

        $owner = User::factory()->create();
        $project = $this->createProjectFor($owner);

        $analytics = app(DashboardAnalyticsService::class);
        $cacheKey = $analytics->buildCacheKey($owner->id, $project->id, '24h');
        Cache::put($cacheKey, ['cached' => 'intact'], 45);

        $broadcaster = app(RealtimeBroadcaster::class);

        try {
            DB::transaction(function () use ($broadcaster, $owner, $project): void {
                // Inner savepoint commits successfully, staging the afterCommit callback
                DB::transaction(function () use ($broadcaster, $owner, $project): void {
                    $broadcaster->broadcastProjectChange(
                        ownerUserId: (int) $owner->id,
                        projectId: (string) $project->id,
                        isUrgentDashboardChange: true,
                        projectEvent: new IncidentUpdated(
                            projectId: (string) $project->id,
                            incidentId: (string) Str::ulid(),
                            action: 'opened',
                            status: Incident::STATUS_OPEN,
                            severity: Incident::SEVERITY_CRITICAL,
                        )
                    );
                });

                // Outer transaction fails and rolls back
                throw new RuntimeException('Outer rollback after inner commit');
            });
        } catch (RuntimeException) {
            // expected
        }

        Event::assertNotDispatched(IncidentUpdated::class);
        Event::assertNotDispatched(UserRealtimeSignal::class);
        $this->assertSame(['cached' => 'intact'], Cache::get($cacheKey));
    }

    public function test_dashboard_cache_invalidation_succeeds_when_broadcasting_fails_and_while_circuit_breaker_is_open(): void
    {
        $now = 1_700_000_000;
        $analytics = app(DashboardAnalyticsService::class);
        $broadcaster = new RealtimeBroadcaster(
            $analytics,
            static function () use (&$now): int {
                return $now;
            }
        );

        $this->app->instance(RealtimeBroadcaster::class, $broadcaster);

        $broadcastAttempts = 0;
        Event::listen(IncidentUpdated::class, function () use (&$broadcastAttempts): void {
            $broadcastAttempts++;
            throw new RuntimeException('Reverb offline');
        });

        $owner = User::factory()->create();
        $project = $this->createProjectFor($owner);
        $allKey = $analytics->buildCacheKey($owner->id, 'all', '24h');
        $projectKey = $analytics->buildCacheKey($owner->id, $project->id, '24h');

        // 1. Broadcasting throws on first urgent mutation, yet Dashboard cache keys MUST be invalidated
        Cache::put($allKey, ['stale' => 1], 45);
        Cache::put($projectKey, ['stale' => 1], 45);

        $broadcaster->broadcastProjectChange(
            ownerUserId: (int) $owner->id,
            projectId: (string) $project->id,
            isUrgentDashboardChange: true,
            projectEvent: new IncidentUpdated(
                projectId: (string) $project->id,
                incidentId: (string) Str::ulid(),
                action: 'opened',
                status: Incident::STATUS_OPEN,
                severity: Incident::SEVERITY_CRITICAL,
            )
        );

        $this->assertTrue($broadcaster->isCircuitOpen());
        $this->assertSame(1, $broadcastAttempts);
        $this->assertNull(Cache::get($allKey));
        $this->assertNull(Cache::get($projectKey));

        // 2. While circuit breaker is already open, subsequent urgent mutations MUST still invalidate cache
        //    without attempting any new broadcast push
        Cache::put($allKey, ['stale' => 2], 45);
        Cache::put($projectKey, ['stale' => 2], 45);

        $broadcaster->broadcastProjectChange(
            ownerUserId: (int) $owner->id,
            projectId: (string) $project->id,
            isUrgentDashboardChange: true,
            projectEvent: new IncidentUpdated(
                projectId: (string) $project->id,
                incidentId: (string) Str::ulid(),
                action: 'manually_resolved',
                status: Incident::STATUS_RESOLVED,
                severity: Incident::SEVERITY_CRITICAL,
            )
        );

        $this->assertTrue($broadcaster->isCircuitOpen());
        $this->assertSame(1, $broadcastAttempts);
        $this->assertNull(Cache::get($allKey));
        $this->assertNull(Cache::get($projectKey));
    }

    public function test_duplicate_ingestion_job_emits_no_additional_realtime_signals(): void
    {
        Event::fake([ErrorTrackingUpdated::class, UserRealtimeSignal::class]);

        $owner = User::factory()->create();
        $project = $this->createProjectFor($owner);
        $eventId = (string) Str::ulid();

        $payload = [
            'event_id' => $eventId,
            'exception' => [
                'class' => 'RuntimeException',
                'message' => 'Duplicate delivery test',
                'file' => '/app/Handler.php',
                'line' => 42,
            ],
            'environment' => 'production',
            'occurred_at' => now()->toIso8601String(),
            'ingested_at' => now()->toIso8601String(),
        ];

        // First execution persists and broadcasts once
        (new ProcessIngestedErrorJob($project->id, $payload))->handle();
        Event::assertDispatchedTimes(ErrorTrackingUpdated::class, 1);
        Event::assertDispatchedTimes(UserRealtimeSignal::class, 1);

        // Duplicate replay of same event_id emits zero additional signals
        Event::fake([ErrorTrackingUpdated::class, UserRealtimeSignal::class]);
        (new ProcessIngestedErrorJob($project->id, $payload))->handle();

        Event::assertNotDispatched(ErrorTrackingUpdated::class);
        Event::assertNotDispatched(UserRealtimeSignal::class);
    }

    public function test_stale_monitor_job_emits_no_misleading_realtime_signals(): void
    {
        Event::fake([MonitoringUpdated::class, IncidentUpdated::class, UserRealtimeSignal::class]);

        $owner = User::factory()->create();
        $project = $this->createProjectFor($owner);

        // Monitor already has a newer check recorded in the future relative to this job's startedAt
        $monitor = $this->createMonitorFor($project, [
            'status' => 'healthy',
            'last_checked_at' => now()->addSeconds(30),
        ]);

        $executor = Mockery::mock(SecureHttpMonitorExecutor::class);
        $executor->shouldReceive('execute')->once()->andReturn(
            MonitorExecutionResult::failure(500, 120, 'Stale failure')
        );

        (new CheckMonitorJob($monitor->id))->handle($executor);

        $this->assertSame('healthy', $monitor->fresh()->status);
        Event::assertNotDispatched(MonitoringUpdated::class);
        Event::assertNotDispatched(IncidentUpdated::class);
        Event::assertNotDispatched(UserRealtimeSignal::class);
    }
}
