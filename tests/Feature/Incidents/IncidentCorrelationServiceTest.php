<?php

namespace Tests\Feature\Incidents;

use App\Models\ErrorEvent;
use App\Models\ErrorIssue;
use App\Models\Incident;
use App\Models\IncidentSource;
use App\Models\IncidentTimelineEvent;
use App\Models\Monitor;
use App\Models\Project;
use App\Models\User;
use App\Services\Incidents\IncidentCorrelationService;
use App\Services\Incidents\IncidentLifecycleService;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

class IncidentCorrelationServiceTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;
    protected Project $project;
    protected Project $otherProject;
    protected IncidentCorrelationService $correlation;
    protected IncidentLifecycleService $lifecycle;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->project = Project::create([
            'user_id' => $this->user->id,
            'name' => 'Primary Project',
            'slug' => 'primary-project',
            'api_key_hash' => hash('sha256', 'key-1'),
            'api_key_prefix' => 'plx_live_',
        ]);

        $this->otherProject = Project::create([
            'user_id' => $this->user->id,
            'name' => 'Other Project',
            'slug' => 'other-project',
            'api_key_hash' => hash('sha256', 'key-2'),
            'api_key_prefix' => 'plx_live_',
        ]);

        $this->correlation = new IncidentCorrelationService();
        $this->lifecycle = new IncidentLifecycleService();
    }

    public function test_incident_model_relationships(): void
    {
        $monitor = $this->createMonitor($this->project, 'Web');
        $issue = $this->createErrorIssue($this->project);

        $incident = $this->correlation->handleMonitorDown($this->project, $monitor, 'chk_1', 'Timeout', null);

        $this->assertTrue($incident->project->is($this->project));
        $this->assertCount(1, $this->project->incidents);
        $this->assertCount(1, $incident->sources);
        $this->assertCount(1, $monitor->incidentSources);
        $this->assertCount(0, $issue->incidentSources);
        $this->assertGreaterThanOrEqual(2, $incident->timelineEvents->count());
        $this->assertTrue($incident->timelineEvents->first()->incident->is($incident));
    }

    public function test_monitor_down_creates_critical_incident(): void
    {
        $monitor = $this->createMonitor($this->project, 'Checkout API');

        $incident = $this->correlation->handleMonitorDown($this->project, $monitor, 'chk_1', 'HTTP 502', 502);

        $this->assertEquals(Incident::SEVERITY_CRITICAL, $incident->severity);
        $this->assertEquals(Incident::STATUS_OPEN, $incident->status);
        $this->assertEquals("monitor:{$monitor->id}", $incident->dedup_key);
        $this->assertStringContainsString('Checkout API', $incident->title);
        $this->assertNotNull($incident->started_at);

        $source = $incident->sources()->first();
        $this->assertEquals(IncidentSource::TYPE_MONITOR, $source->source_type);
        $this->assertEquals((string) $monitor->id, $source->source_id);
        $this->assertEquals(IncidentSource::STATUS_ACTIVE, $source->status);

        $types = $incident->timelineEvents()->pluck('type')->all();
        $this->assertContains(IncidentTimelineEvent::TYPE_INCIDENT_CREATED, $types);
        $this->assertContains(IncidentTimelineEvent::TYPE_MONITOR_DOWN, $types);
    }

    public function test_error_spike_creates_warning_incident(): void
    {
        $issue = $this->createErrorIssue($this->project);
        $now = now();

        for ($i = 0; $i < 10; $i++) {
            $this->createErrorEvent($issue, $now->copy()->subSeconds($i * 4));
        }

        $incident = $this->correlation->handleExceptionSpike($this->project, $issue, $now);

        $this->assertNotNull($incident);
        $this->assertEquals(Incident::SEVERITY_WARNING, $incident->severity);
        $this->assertEquals(Incident::STATUS_OPEN, $incident->status);
        $this->assertEquals("error_issue:{$issue->id}", $incident->dedup_key);

        $source = $incident->sources()->first();
        $this->assertEquals(IncidentSource::TYPE_ERROR_ISSUE, $source->source_type);
        $this->assertEquals(IncidentSource::STATUS_ACTIVE, $source->status);

        $types = $incident->timelineEvents()->pluck('type')->all();
        $this->assertContains(IncidentTimelineEvent::TYPE_INCIDENT_CREATED, $types);
        $this->assertContains(IncidentTimelineEvent::TYPE_EXCEPTION_SPIKE, $types);
    }

    public function test_below_threshold_spike_does_not_create_incident(): void
    {
        $issue = $this->createErrorIssue($this->project);
        $now = now();

        for ($i = 0; $i < 9; $i++) {
            $this->createErrorEvent($issue, $now->copy()->subSeconds($i * 3));
        }

        $incident = $this->correlation->handleExceptionSpike($this->project, $issue, $now);

        $this->assertNull($incident);
        $this->assertDatabaseCount('incidents', 0);
    }

    public function test_duplicate_active_incident_prevention(): void
    {
        $monitor = $this->createMonitor($this->project, 'Auth API');

        $first = $this->correlation->handleMonitorDown($this->project, $monitor, 'chk_1', 'HTTP 500', 500);
        $second = $this->correlation->handleMonitorDown($this->project, $monitor, 'chk_2', 'HTTP 500', 500);

        $this->assertEquals($first->id, $second->id);
        $this->assertDatabaseCount('incidents', 1);
        $this->assertDatabaseCount('incident_sources', 1);
    }

    public function test_duplicate_telemetry_processing_and_duplicate_timeline_prevention(): void
    {
        $monitor = $this->createMonitor($this->project, 'Billing');

        $first = $this->correlation->handleMonitorDown($this->project, $monitor, 'chk_same', 'Timeout', null);
        $initialCount = $first->timelineEvents()->count();

        // Re-processing exact same checkIdentifier
        $second = $this->correlation->handleMonitorDown($this->project, $monitor, 'chk_same', 'Timeout', null);

        $this->assertEquals($first->id, $second->id);
        $this->assertEquals($initialCount, $second->timelineEvents()->count());

        // Same for error spike: repeated calls during active incident must not spam exception_spike entries
        $issue = $this->createErrorIssue($this->project);
        $now = now();
        for ($i = 0; $i < 12; $i++) {
            $this->createErrorEvent($issue, $now->copy()->subSeconds($i));
        }

        $spikeIncident = $this->correlation->handleExceptionSpike($this->project, $issue, $now);
        $spikeCount = $spikeIncident->timelineEvents()->where('type', IncidentTimelineEvent::TYPE_EXCEPTION_SPIKE)->count();
        $this->assertEquals(1, $spikeCount);

        $this->correlation->handleExceptionSpike($this->project, $issue, $now->copy()->addSeconds(5));
        $this->assertEquals(1, $spikeIncident->timelineEvents()->where('type', IncidentTimelineEvent::TYPE_EXCEPTION_SPIKE)->count());
    }

    public function test_monitor_recovery_and_automatic_resolution(): void
    {
        $monitor = $this->createMonitor($this->project, 'Gateway');

        $incident = $this->correlation->handleMonitorDown($this->project, $monitor, 'chk_1', 'Down', 503);
        $resolved = $this->correlation->handleMonitorRecovered($this->project, $monitor, 'chk_2');

        $this->assertNotNull($resolved);
        $this->assertEquals($incident->id, $resolved->id);
        $this->assertEquals(Incident::STATUS_RESOLVED, $resolved->status);
        $this->assertEquals(Incident::RESOLUTION_AUTO, $resolved->resolution_type);
        $this->assertNotNull($resolved->resolved_at);
        $this->assertNull($resolved->dedup_key);

        $source = $resolved->sources()->first();
        $this->assertEquals(IncidentSource::STATUS_RECOVERED, $source->status);
        $this->assertNotNull($source->recovered_at);

        $types = $resolved->timelineEvents()->pluck('type')->all();
        $this->assertContains(IncidentTimelineEvent::TYPE_MONITOR_RECOVERED, $types);
        $this->assertContains(IncidentTimelineEvent::TYPE_RESOLVED, $types);
    }

    public function test_multi_source_partial_recovery_keeps_incident_open_until_final_source_recovers(): void
    {
        $monitorA = $this->createMonitor($this->project, 'API A');
        $monitorB = $this->createMonitor($this->project, 'API B');

        $incident = Incident::create([
            'project_id' => $this->project->id,
            'title' => 'Multi-source outage',
            'severity' => Incident::SEVERITY_CRITICAL,
            'status' => Incident::STATUS_OPEN,
            'started_at' => now()->subMinutes(5),
        ]);

        $sourceA = IncidentSource::create([
            'incident_id' => $incident->id,
            'source_type' => IncidentSource::TYPE_MONITOR,
            'source_id' => $monitorA->id,
            'status' => IncidentSource::STATUS_ACTIVE,
            'triggered_at' => now()->subMinutes(5),
        ]);

        $sourceB = IncidentSource::create([
            'incident_id' => $incident->id,
            'source_type' => IncidentSource::TYPE_MONITOR,
            'source_id' => $monitorB->id,
            'status' => IncidentSource::STATUS_ACTIVE,
            'triggered_at' => now()->subMinutes(5),
        ]);

        // Recover source A only
        $afterPartial = $this->correlation->handleMonitorRecovered($this->project, $monitorA, 'chk_a');
        $this->assertEquals(Incident::STATUS_OPEN, $afterPartial->status);
        $this->assertNull($afterPartial->resolved_at);
        $this->assertEquals(IncidentSource::STATUS_RECOVERED, $sourceA->fresh()->status);
        $this->assertEquals(IncidentSource::STATUS_ACTIVE, $sourceB->fresh()->status);

        // Recover final source B -> auto-resolves
        $afterFinal = $this->correlation->handleMonitorRecovered($this->project, $monitorB, 'chk_b');
        $this->assertEquals(Incident::STATUS_RESOLVED, $afterFinal->status);
        $this->assertEquals(Incident::RESOLUTION_AUTO, $afterFinal->resolution_type);
        $this->assertEquals(IncidentSource::STATUS_RECOVERED, $sourceB->fresh()->status);
    }

    public function test_cross_project_source_is_rejected(): void
    {
        $foreignMonitor = $this->createMonitor($this->otherProject, 'Foreign');
        $foreignIssue = $this->createErrorIssue($this->otherProject);

        $this->expectException(InvalidArgumentException::class);
        $this->correlation->handleMonitorDown($this->project, $foreignMonitor);
    }

    public function test_cross_project_error_issue_is_rejected(): void
    {
        $foreignIssue = $this->createErrorIssue($this->otherProject);

        $this->expectException(InvalidArgumentException::class);
        $this->correlation->handleExceptionSpike($this->project, $foreignIssue);
    }

    public function test_reopening_within_five_minute_cooldown_preserves_history_and_resets_ack(): void
    {
        $monitor = $this->createMonitor($this->project, 'Flappy Service');
        $t0 = now()->subMinutes(4);

        $incident = $this->correlation->handleMonitorDown($this->project, $monitor, 'chk_1', 'Down', 500, $t0);
        $this->lifecycle->acknowledge($incident, $this->user);

        // Auto-recover 3 minutes ago
        $tRecover = now()->subMinutes(3);
        $this->correlation->handleMonitorRecovered($this->project, $monitor, 'chk_2', $tRecover);

        // Fails again 1 minute ago (within 5-minute cooldown)
        $tFailAgain = now()->subMinute();
        $reopened = $this->correlation->handleMonitorDown($this->project, $monitor, 'chk_3', 'Down again', 503, $tFailAgain);

        $this->assertEquals($incident->id, $reopened->id);
        $this->assertEquals(Incident::STATUS_OPEN, $reopened->status);
        $this->assertEquals("monitor:{$monitor->id}", $reopened->dedup_key);
        $this->assertNull($reopened->resolution_type);
        $this->assertNull($reopened->acknowledged_at);
        $this->assertNull($reopened->acknowledged_by_user_id);
        $this->assertNull($reopened->resolved_at);

        $source = $reopened->sources()->first();
        $this->assertEquals(IncidentSource::STATUS_ACTIVE, $source->status);
        $this->assertNull($source->recovered_at);

        $types = $reopened->timelineEvents()->pluck('type')->all();
        $this->assertContains(IncidentTimelineEvent::TYPE_REOPENED, $types);
        $this->assertContains(IncidentTimelineEvent::TYPE_MONITOR_RECOVERED, $types);
        $this->assertDatabaseCount('incidents', 1);
    }

    public function test_new_incident_created_after_five_minute_cooldown(): void
    {
        $monitor = $this->createMonitor($this->project, 'Stable Then Down');
        $t0 = now()->subMinutes(15);

        $first = $this->correlation->handleMonitorDown($this->project, $monitor, 'chk_1', 'Down', 500, $t0);
        $this->correlation->handleMonitorRecovered($this->project, $monitor, 'chk_2', $t0->copy()->addMinute());

        // Fails 10 minutes later (> 5-minute cooldown)
        $second = $this->correlation->handleMonitorDown($this->project, $monitor, 'chk_3', 'Down again', 500, now());

        $this->assertNotEquals($first->id, $second->id);
        $this->assertDatabaseCount('incidents', 2);
    }

    public function test_no_automatic_reopening_after_manual_resolution(): void
    {
        $monitor = $this->createMonitor($this->project, 'Manual Resolve Test');
        $t0 = now()->subMinutes(2);

        $first = $this->correlation->handleMonitorDown($this->project, $monitor, 'chk_1', 'Down', 500, $t0);
        $this->lifecycle->resolve($first, $this->user, 'Silenced by operator');

        // Fails again 1 minute later (even within 5 minutes, manual resolution must NOT reopen)
        $second = $this->correlation->handleMonitorDown($this->project, $monitor, 'chk_2', 'Still down', 500, now());

        $this->assertNotEquals($first->id, $second->id);
        $this->assertDatabaseCount('incidents', 2);
    }

    public function test_historical_events_without_ingested_at_or_old_ingested_at_are_excluded(): void
    {
        $issue = $this->createErrorIssue($this->project);
        $now = now();

        // 10 legacy events without ingested_at (even if occurred_at is now)
        for ($i = 0; $i < 10; $i++) {
            ErrorEvent::create([
                'id' => (string) Str::ulid(),
                'error_issue_id' => $issue->id,
                'stack_trace' => [],
                'environment' => 'production',
                'occurred_at' => $now,
                'ingested_at' => null,
            ]);
        }

        $this->assertNull($this->correlation->handleExceptionSpike($this->project, $issue, $now));

        // 10 historical events with ingested_at 5 minutes ago (backlog)
        for ($i = 0; $i < 10; $i++) {
            $this->createErrorEvent($issue, $now->copy()->subMinutes(5)->subSeconds($i));
        }

        $this->assertNull($this->correlation->handleExceptionSpike($this->project, $issue, $now));
        $this->assertDatabaseCount('incidents', 0);
    }

    public function test_fresh_events_required_after_manual_resolution(): void
    {
        $issue = $this->createErrorIssue($this->project);
        $t0 = now()->subSeconds(30);

        for ($i = 0; $i < 10; $i++) {
            $this->createErrorEvent($issue, $t0->copy()->subSeconds($i));
        }

        $first = $this->correlation->handleExceptionSpike($this->project, $issue, $t0);
        $this->assertNotNull($first);

        // Manually resolve at $tResolve
        $this->lifecycle->resolve($first, $this->user);
        $tResolve = $first->fresh()->resolved_at;

        // Add only 5 new events after resolution (total in 60s window is 15, but only 5 are post-resolution)
        for ($i = 1; $i <= 5; $i++) {
            $this->createErrorEvent($issue, $tResolve->copy()->addSeconds($i));
        }

        $this->assertNull($this->correlation->handleExceptionSpike($this->project, $issue, $tResolve->copy()->addSeconds(10)));

        // Add 5 more new events after resolution -> 10 fresh events -> new incident
        for ($i = 6; $i <= 10; $i++) {
            $this->createErrorEvent($issue, $tResolve->copy()->addSeconds($i));
        }

        $second = $this->correlation->handleExceptionSpike($this->project, $issue, $tResolve->copy()->addSeconds(15));
        $this->assertNotNull($second);
        $this->assertNotEquals($first->id, $second->id);
        $this->assertDatabaseCount('incidents', 2);
    }

    public function test_delayed_and_out_of_order_events_within_window_are_counted_accurately(): void
    {
        $issue = $this->createErrorIssue($this->project);
        $now = now();

        // Insert out-of-order ingested_at timestamps within the 60s rolling window
        $offsets = [50, 5, 45, 10, 40, 15, 35, 20, 30, 25];
        foreach ($offsets as $offset) {
            $this->createErrorEvent($issue, $now->copy()->subSeconds($offset));
        }

        $incident = $this->correlation->handleExceptionSpike($this->project, $issue, $now);
        $this->assertNotNull($incident);
        $this->assertDatabaseCount('incidents', 1);
    }

    public function test_transaction_rollback_consistency_on_failure(): void
    {
        $monitor = $this->createMonitor($this->project, 'Rollback Test');

        try {
            DB::transaction(function () use ($monitor) {
                $this->correlation->handleMonitorDown($this->project, $monitor, 'chk_1');
                throw new RuntimeException('Simulated downstream failure');
            });
            $this->fail('Expected RuntimeException');
        } catch (RuntimeException) {
            // Expected
        }

        $this->assertDatabaseCount('incidents', 0);
        $this->assertDatabaseCount('incident_sources', 0);
        $this->assertDatabaseCount('incident_timeline_events', 0);
    }

    public function test_unique_constraint_conflict_handling_recovers_winning_incident(): void
    {
        $monitor = $this->createMonitor($this->project, 'Race Condition Monitor');
        $dedupKey = "monitor:{$monitor->id}";

        // Pre-insert an active incident with the same dedup_key to simulate a concurrent winner
        $winningIncident = Incident::create([
            'project_id' => $this->project->id,
            'dedup_key' => $dedupKey,
            'title' => 'Concurrent Winner',
            'severity' => Incident::SEVERITY_CRITICAL,
            'status' => Incident::STATUS_OPEN,
            'started_at' => now(),
        ]);

        // Directly invoke protected fallback path via reflection to deterministically test the catch(UniqueConstraintViolationException) branch
        $reflection = new \ReflectionClass($this->correlation);
        $method = $reflection->getMethod('createMonitorIncidentWithDedupFallback');
        $method->setAccessible(true);

        $returned = $method->invoke(
            $this->correlation,
            $this->project,
            $monitor,
            $dedupKey,
            'chk_race',
            500,
            'HTTP 500',
            now()
        );

        $this->assertEquals($winningIncident->id, $returned->id);
        $this->assertDatabaseCount('incidents', 1);
    }

    protected function createMonitor(Project $project, string $name): Monitor
    {
        return Monitor::create([
            'project_id' => $project->id,
            'name' => $name,
            'url' => 'https://example.com/health',
            'method' => 'GET',
            'interval_minutes' => 5,
            'timeout_seconds' => 10,
            'status' => 'down',
            'is_active' => true,
        ]);
    }

    protected function createErrorIssue(Project $project): ErrorIssue
    {
        return ErrorIssue::create([
            'project_id' => $project->id,
            'fingerprint' => hash('sha256', Str::uuid()),
            'exception_class' => 'RuntimeException',
            'message' => 'Something broke',
            'file' => '/app/Service.php',
            'line' => 42,
            'status' => 'unresolved',
            'occurrences_count' => 1,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);
    }

    protected function createErrorEvent(ErrorIssue $issue, Carbon $ingestedAt): ErrorEvent
    {
        return ErrorEvent::create([
            'id' => (string) Str::ulid(),
            'error_issue_id' => $issue->id,
            'stack_trace' => [],
            'environment' => 'production',
            'occurred_at' => $ingestedAt,
            'ingested_at' => $ingestedAt,
        ]);
    }
}
