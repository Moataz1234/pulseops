<?php

namespace Tests\Feature\Dashboard;

use App\Models\ErrorEvent;
use App\Models\ErrorIssue;
use App\Models\Incident;
use App\Models\IncidentTimelineEvent;
use App\Models\Monitor;
use App\Models\MonitorCheck;
use App\Models\NotificationDelivery;
use App\Models\Project;
use App\Models\User;
use App\Services\Dashboard\DashboardAnalyticsService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DashboardAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    protected User $owner;
    protected User $otherUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create(['email_verified_at' => now()]);
        $this->otherUser = User::factory()->create(['email_verified_at' => now()]);
    }

    public function test_guest_is_redirected_and_authenticated_user_with_no_projects_gets_zero_null_payload(): void
    {
        $this->get('/dashboard')->assertRedirect('/login');

        $this->actingAs($this->owner)
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard')
                ->where('filters.project_id', 'all')
                ->where('filters.range', '24h')
                ->where('period.granularity', 'hour')
                ->where('period.current_bucket_is_partial', true)
                ->where('current_state.projects.total', 0)
                ->where('period_metrics.uptime.observed_success_rate', null)
                ->where('period_metrics.uptime.avg_response_time_ms', null)
                ->where('period_metrics.incidents.mttr_seconds', null)
                ->where('period_metrics.notifications.delivery_success_rate', null)
                ->has('charts.error_trend', 24)
                ->has('charts.uptime_trend', 24)
                ->has('charts.response_time_trend', 24)
                ->has('charts.incident_trend', 24)
                ->where('charts.uptime_trend.0.success_rate', null)
                ->where('charts.response_time_trend.0.avg_ms', null)
                ->has('project_health', 0)
                ->has('recent_activity', 0)
            );
    }

    public function test_user_data_isolation_and_consistent_404_for_unauthorized_or_missing_project_id(): void
    {
        $ownerProject = $this->createProject($this->owner, 'Owner App', 'owner-app');
        $otherProject = $this->createProject($this->otherUser, 'Secret Other App', 'secret-other-app');

        // Another user's project_id -> 404 (same as non-existent)
        $this->actingAs($this->owner)
            ->get("/dashboard?project_id={$otherProject->id}")
            ->assertNotFound();

        // Non-existent project_id -> 404
        $this->actingAs($this->owner)
            ->get('/dashboard?project_id=01NONEXISTENTPROJECTID0000')
            ->assertNotFound();

        // Invalid range -> validation error
        $this->actingAs($this->owner)
            ->get('/dashboard?range=999d')
            ->assertSessionHasErrors(['range']);

        // Owner dashboard only shows own projects
        $this->actingAs($this->owner)
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard')
                ->has('projects', 1)
                ->where('projects.0.id', $ownerProject->id)
            );
    }

    public function test_current_state_is_independent_of_date_range_and_project_health_respects_paused_and_pending(): void
    {
        $healthyProj = $this->createProject($this->owner, 'Healthy App', 'healthy-app');
        $pausedProj = $this->createProject($this->owner, 'Paused App', 'paused-app');
        $criticalProj = $this->createProject($this->owner, 'Critical App', 'critical-app');

        Monitor::create([
            'project_id' => $healthyProj->id,
            'name' => 'Web',
            'url' => 'https://healthy.example.com',
            'status' => 'healthy',
            'is_active' => true,
        ]);

        // Paused monitor + historical error issue must NOT make project healthy OR critical -> unknown
        Monitor::create([
            'project_id' => $pausedProj->id,
            'name' => 'Paused Mon',
            'url' => 'https://paused.example.com',
            'status' => 'paused',
            'is_active' => false,
        ]);
        ErrorIssue::create([
            'project_id' => $pausedProj->id,
            'fingerprint' => hash('sha256', 'hist'),
            'exception_class' => 'RuntimeException',
            'message' => 'Old error',
            'status' => 'unresolved',
            'occurrences_count' => 1,
            'first_seen_at' => now()->subDays(10),
            'last_seen_at' => now()->subDays(10),
        ]);

        // Active critical incident opened 10 days ago
        Incident::create([
            'project_id' => $criticalProj->id,
            'title' => 'Old Critical Outage',
            'severity' => Incident::SEVERITY_CRITICAL,
            'status' => Incident::STATUS_OPEN,
            'started_at' => now()->utc()->subDays(10),
        ]);

        // Range = 24h: active incident still in current_state, but period opened = 0
        $this->actingAs($this->owner)
            ->get('/dashboard?range=24h')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('current_state.projects.total', 3)
                ->where('current_state.projects.healthy', 1)
                ->where('current_state.projects.unknown', 1)
                ->where('current_state.projects.critical', 1)
                ->where('current_state.projects.with_active_incidents', 1)
                ->where('current_state.incidents.active', 1)
                ->where('current_state.incidents.active_critical', 1)
                ->where('current_state.monitors.paused', 1)
                ->where('period_metrics.incidents.opened', 0)
            );

        // Range = 30d: current_state identical, period opened = 1, 30 daily buckets
        $this->actingAs($this->owner)
            ->get('/dashboard?range=30d')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('current_state.incidents.active', 1)
                ->where('period_metrics.incidents.opened', 1)
                ->has('charts.incident_trend', 30)
            );
    }

    public function test_uptime_excludes_failed_checks_from_latency_and_errors_exclude_null_ingested_at(): void
    {
        $project = $this->createProject($this->owner, 'Telemetry App', 'telemetry-app');
        $monitor = Monitor::create([
            'project_id' => $project->id,
            'name' => 'API',
            'url' => 'https://api.example.com',
            'status' => 'healthy',
            'is_active' => true,
        ]);

        $now = now()->utc();

        // 2 successful checks (100ms, 200ms) -> avg = 150ms
        MonitorCheck::create([
            'monitor_id' => $monitor->id,
            'status_code' => 200,
            'response_time_ms' => 100,
            'is_up' => true,
            'checked_at' => $now->copy()->subMinutes(10),
        ]);
        MonitorCheck::create([
            'monitor_id' => $monitor->id,
            'status_code' => 200,
            'response_time_ms' => 200,
            'is_up' => true,
            'checked_at' => $now->copy()->subMinutes(5),
        ]);

        // 1 failed check with huge 9000ms timeout -> must NOT distort avg_response_time_ms!
        MonitorCheck::create([
            'monitor_id' => $monitor->id,
            'status_code' => null,
            'response_time_ms' => 9000,
            'is_up' => false,
            'error_message' => 'Timeout',
            'checked_at' => $now->copy()->subMinutes(2),
        ]);

        $issue = ErrorIssue::create([
            'project_id' => $project->id,
            'fingerprint' => hash('sha256', 'err1'),
            'exception_class' => 'LogicException',
            'message' => 'Test',
            'status' => 'unresolved',
            'occurrences_count' => 3,
            'first_seen_at' => $now,
            'last_seen_at' => $now,
        ]);

        // 2 valid ingested events + 1 legacy event with NULL ingested_at
        ErrorEvent::create([
            'id' => (string) Str::ulid(),
            'error_issue_id' => $issue->id,
            'stack_trace' => [],
            'environment' => 'production',
            'occurred_at' => $now->copy()->subMinutes(5),
            'ingested_at' => $now->copy()->subMinutes(5),
        ]);
        ErrorEvent::create([
            'id' => (string) Str::ulid(),
            'error_issue_id' => $issue->id,
            'stack_trace' => [],
            'environment' => 'production',
            'occurred_at' => $now->copy()->subMinutes(3),
            'ingested_at' => $now->copy()->subMinutes(3),
        ]);
        ErrorEvent::create([
            'id' => (string) Str::ulid(),
            'error_issue_id' => $issue->id,
            'stack_trace' => [],
            'environment' => 'production',
            'occurred_at' => $now->copy()->subMinute(),
            'ingested_at' => null,
        ]);

        $this->actingAs($this->owner)
            ->get("/dashboard?project_id={$project->id}&range=24h")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('period_metrics.uptime.total_checks', 3)
                ->where('period_metrics.uptime.successful_checks', 2)
                ->where('period_metrics.uptime.observed_success_rate', 66.67)
                ->where('period_metrics.uptime.avg_response_time_ms', 150)
                ->where('period_metrics.errors.error_events_count', 2)
            );
    }

    public function test_cycle_based_mttr_handles_reopened_incidents_accurately(): void
    {
        $project = $this->createProject($this->owner, 'MTTR App', 'mttr-app');
        $base = now()->utc()->subHours(2);

        $incident = Incident::create([
            'project_id' => $project->id,
            'title' => 'Flappy Service',
            'severity' => Incident::SEVERITY_CRITICAL,
            'status' => Incident::STATUS_RESOLVED,
            'resolution_type' => Incident::RESOLUTION_AUTO,
            'started_at' => $base,
            'resolved_at' => $base->copy()->addSeconds(2100),
        ]);

        // Cycle 1: 600 seconds
        IncidentTimelineEvent::create([
            'incident_id' => $incident->id,
            'type' => IncidentTimelineEvent::TYPE_INCIDENT_CREATED,
            'description' => 'Opened',
            'created_at' => $base,
        ]);
        IncidentTimelineEvent::create([
            'incident_id' => $incident->id,
            'type' => IncidentTimelineEvent::TYPE_RESOLVED,
            'description' => 'Resolved cycle 1',
            'created_at' => $base->copy()->addSeconds(600),
        ]);

        // Reopened after 20 min healthy gap -> Cycle 2: 300 seconds
        IncidentTimelineEvent::create([
            'incident_id' => $incident->id,
            'type' => IncidentTimelineEvent::TYPE_REOPENED,
            'description' => 'Reopened',
            'created_at' => $base->copy()->addSeconds(1800),
        ]);
        IncidentTimelineEvent::create([
            'incident_id' => $incident->id,
            'type' => IncidentTimelineEvent::TYPE_RESOLVED,
            'description' => 'Resolved cycle 2',
            'created_at' => $base->copy()->addSeconds(2100),
        ]);

        // Expected cycle MTTR = (600 + 300) / 2 = 450 seconds (NOT 2100s!)
        $this->actingAs($this->owner)
            ->get("/dashboard?project_id={$project->id}&range=24h")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('period_metrics.incidents.mttr_seconds', 450)
                ->where('period_metrics.incidents.mttr_cycle_count', 2)
            );
    }

    public function test_notification_retry_terminal_failure_skipped_classification_and_recent_activity(): void
    {
        $project = $this->createProject($this->owner, 'Notify App', 'notify-app');
        $incident = Incident::create([
            'project_id' => $project->id,
            'title' => 'Gateway Down',
            'severity' => Incident::SEVERITY_CRITICAL,
            'status' => Incident::STATUS_OPEN,
            'started_at' => now()->utc()->subMinutes(10),
        ]);

        $events = [];
        for ($i = 1; $i <= 5; $i++) {
            $events[$i] = IncidentTimelineEvent::create([
                'incident_id' => $incident->id,
                'type' => IncidentTimelineEvent::TYPE_INCIDENT_CREATED,
                'description' => "Created #{$i}",
                'created_at' => now()->utc()->subMinutes(10 - $i),
            ]);
        }

        // 1 sent
        NotificationDelivery::create([
            'project_id' => $project->id,
            'incident_id' => $incident->id,
            'timeline_event_id' => $events[1]->id,
            'event_type' => NotificationDelivery::EVENT_OPENED,
            'channel' => NotificationDelivery::CHANNEL_IN_APP,
            'status' => NotificationDelivery::STATUS_SENT,
            'attempts' => 1,
            'max_attempts' => 3,
            'sent_at' => now()->utc()->subMinutes(4),
        ]);

        // 1 failed but awaiting retry -> pending_or_retrying
        NotificationDelivery::create([
            'project_id' => $project->id,
            'incident_id' => $incident->id,
            'timeline_event_id' => $events[2]->id,
            'event_type' => NotificationDelivery::EVENT_OPENED,
            'channel' => NotificationDelivery::CHANNEL_WEBHOOK,
            'status' => NotificationDelivery::STATUS_FAILED,
            'attempts' => 1,
            'max_attempts' => 3,
            'next_retry_at' => now()->utc()->addMinute(),
        ]);

        // 1 terminal failed (attempts == max_attempts) -> terminal_failed
        NotificationDelivery::create([
            'project_id' => $project->id,
            'incident_id' => $incident->id,
            'timeline_event_id' => $events[3]->id,
            'event_type' => NotificationDelivery::EVENT_OPENED,
            'channel' => NotificationDelivery::CHANNEL_EMAIL,
            'status' => NotificationDelivery::STATUS_FAILED,
            'attempts' => 3,
            'max_attempts' => 3,
            'next_retry_at' => null,
            'last_attempted_at' => now()->utc()->subMinute(),
        ]);

        // 1 skipped
        NotificationDelivery::create([
            'project_id' => $project->id,
            'incident_id' => $incident->id,
            'timeline_event_id' => $events[4]->id,
            'event_type' => NotificationDelivery::EVENT_OPENED,
            'channel' => NotificationDelivery::CHANNEL_WEBHOOK,
            'status' => NotificationDelivery::STATUS_SKIPPED,
            'attempts' => 1,
            'max_attempts' => 3,
        ]);

        // Delivery success rate = sent / (sent + terminal_failed) = 1 / (1 + 1) = 50.0%
        $this->actingAs($this->owner)
            ->get("/dashboard?project_id={$project->id}&range=7d")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('charts.error_trend', 7)
                ->where('period_metrics.notifications.total', 4)
                ->where('period_metrics.notifications.sent', 1)
                ->where('period_metrics.notifications.pending_or_retrying', 1)
                ->where('period_metrics.notifications.terminal_failed', 1)
                ->where('period_metrics.notifications.skipped', 1)
                ->where('period_metrics.notifications.delivery_success_rate', 50)
                // Recent activity newest first: terminal failed delivery (-1m) before sent (-4m)
                ->where('recent_activity.0.type', 'notification_failed')
            );
    }

    public function test_cache_isolation_between_users_and_bounded_query_count(): void
    {
        $p1 = $this->createProject($this->owner, 'User1 App', 'u1-app');
        $p2 = $this->createProject($this->otherUser, 'User2 App', 'u2-app');

        $service = app(DashboardAnalyticsService::class);
        $this->assertNotEquals(
            $service->buildCacheKey($this->owner->id, 'all', '24h'),
            $service->buildCacheKey($this->otherUser->id, 'all', '24h')
        );

        // Prime cache for owner
        $this->actingAs($this->owner)->get('/dashboard')->assertOk();

        // Other user must see only their own project, never owner's cached payload
        $this->actingAs($this->otherUser)
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('projects.0.id', $p2->id)
                ->where('projects.0.name', 'User2 App')
            );

        // Second request for owner hits cache (very low query count)
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->actingAs($this->owner)->get('/dashboard')->assertOk();
        $cachedQueries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(4, $cachedQueries);
    }

    protected function createProject(User $user, string $name, string $slug): Project
    {
        return Project::create([
            'user_id' => $user->id,
            'name' => $name,
            'slug' => $slug,
            'api_key_hash' => hash('sha256', Str::random(32)),
            'api_key_prefix' => 'plx_live_',
        ]);
    }
}
