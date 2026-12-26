<?php

namespace Tests\Feature\Incidents;

use App\Jobs\CheckMonitorJob;
use App\Models\Incident;
use App\Models\IncidentSource;
use App\Models\IncidentTimelineEvent;
use App\Models\Monitor;
use App\Models\Project;
use App\Models\User;
use App\Services\Incidents\IncidentLifecycleService;
use App\Services\Monitoring\MonitorExecutionResult;
use App\Services\Monitoring\SecureHttpMonitorExecutor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MonitorJobIncidentIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;
    protected Project $project;
    protected Monitor $monitor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->project = Project::create([
            'user_id' => $this->user->id,
            'name' => 'Monitor Integration Project',
            'slug' => 'monitor-int-project',
            'api_key_hash' => hash('sha256', 'key-mon'),
            'api_key_prefix' => 'plx_live_',
        ]);

        $this->monitor = Monitor::create([
            'project_id' => $this->project->id,
            'name' => 'Public API',
            'url' => 'https://api.example.com/health',
            'method' => 'GET',
            'interval_minutes' => 5,
            'timeout_seconds' => 10,
            'status' => 'pending',
            'is_active' => true,
        ]);
    }

    public function test_first_failure_creates_no_incident_and_second_failure_creates_critical_incident(): void
    {
        // 1st failure -> degraded, no incident
        $this->runCheck(MonitorExecutionResult::failure(500, 100, 'HTTP 500'));
        $this->assertEquals('degraded', $this->monitor->fresh()->status);
        $this->assertDatabaseCount('incidents', 0);

        // 2nd failure -> down, 1 critical incident
        $this->runCheck(MonitorExecutionResult::failure(500, 120, 'HTTP 500'));
        $this->assertEquals('down', $this->monitor->fresh()->status);
        $this->assertDatabaseCount('incidents', 1);

        $incident = Incident::firstOrFail();
        $this->assertEquals(Incident::SEVERITY_CRITICAL, $incident->severity);
        $this->assertEquals(Incident::STATUS_OPEN, $incident->status);

        // Repeated down check -> no duplicate incident and no extra monitor_down timeline noise
        $timelineCountBefore = $incident->timelineEvents()->count();
        $this->runCheck(MonitorExecutionResult::failure(503, 130, 'HTTP 503'));
        $this->assertDatabaseCount('incidents', 1);
        $this->assertEquals($timelineCountBefore, $incident->fresh()->timelineEvents()->count());
    }

    public function test_successful_recovery_auto_resolves_incident(): void
    {
        $this->runCheck(MonitorExecutionResult::failure(500, 100, 'HTTP 500'));
        $this->runCheck(MonitorExecutionResult::failure(500, 100, 'HTTP 500'));

        $incident = Incident::firstOrFail();
        $this->assertEquals(Incident::STATUS_OPEN, $incident->status);

        // Recovery
        $this->runCheck(MonitorExecutionResult::success(200, 40));

        $this->assertEquals('healthy', $this->monitor->fresh()->status);
        $incident->refresh();
        $this->assertEquals(Incident::STATUS_RESOLVED, $incident->status);
        $this->assertEquals(Incident::RESOLUTION_AUTO, $incident->resolution_type);
    }

    public function test_flapping_within_cooldown_reopens_and_after_cooldown_creates_new_incident(): void
    {
        $this->runCheck(MonitorExecutionResult::failure(500, 100, 'HTTP 500'));
        $this->runCheck(MonitorExecutionResult::failure(500, 100, 'HTTP 500'));
        $this->runCheck(MonitorExecutionResult::success(200, 40));

        $first = Incident::firstOrFail();
        $this->assertEquals(Incident::STATUS_RESOLVED, $first->status);

        // Fail twice within 5 minutes -> reopens $first
        $this->travel(2)->minutes();
        $this->runCheck(MonitorExecutionResult::failure(502, 100, 'HTTP 502'));
        $this->runCheck(MonitorExecutionResult::failure(502, 100, 'HTTP 502'));

        $this->assertDatabaseCount('incidents', 1);
        $this->assertEquals(Incident::STATUS_OPEN, $first->fresh()->status);

        // Recover again, travel past 5-minute cooldown, fail twice -> creates 2nd incident
        $this->runCheck(MonitorExecutionResult::success(200, 35));
        $this->travel(6)->minutes();
        $this->runCheck(MonitorExecutionResult::failure(500, 100, 'HTTP 500'));
        $this->runCheck(MonitorExecutionResult::failure(500, 100, 'HTTP 500'));

        $this->assertDatabaseCount('incidents', 2);
    }

    public function test_manual_resolution_is_respected_even_when_monitor_stays_down(): void
    {
        $this->runCheck(MonitorExecutionResult::failure(500, 100, 'HTTP 500'));
        $this->runCheck(MonitorExecutionResult::failure(500, 100, 'HTTP 500'));

        $incident = Incident::firstOrFail();
        (new IncidentLifecycleService())->resolve($incident, $this->user, 'Acknowledged outage');

        // Repeated down check while monitor remains continuously down -> must NOT recreate incident
        $this->runCheck(MonitorExecutionResult::failure(500, 100, 'HTTP 500'));
        $this->assertDatabaseCount('incidents', 1);
        $this->assertEquals(Incident::STATUS_RESOLVED, $incident->fresh()->status);
    }

    public function test_paused_and_stale_jobs_do_not_affect_incidents(): void
    {
        // Paused monitor
        $this->monitor->update(['status' => 'paused', 'is_active' => false]);
        $mockExecutor = $this->createMock(SecureHttpMonitorExecutor::class);
        $mockExecutor->expects($this->never())->method('execute');
        (new CheckMonitorJob($this->monitor->id))->handle($mockExecutor);
        $this->assertDatabaseCount('incidents', 0);

        // Stale job while healthy
        $this->monitor->update([
            'status' => 'healthy',
            'is_active' => true,
            'consecutive_failures' => 1,
            'last_checked_at' => now(),
        ]);

        $staleExecutor = $this->createMock(SecureHttpMonitorExecutor::class);
        $staleExecutor->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function () {
                $this->monitor->update(['last_checked_at' => now()->addMinute()]);
                return MonitorExecutionResult::failure(500, 100, 'Stale failure');
            });

        (new CheckMonitorJob($this->monitor->id))->handle($staleExecutor);
        $this->assertDatabaseCount('incidents', 0);
    }

    public function test_pause_and_resume_still_allows_active_incident_recovery_on_healthy_check(): void
    {
        $this->runCheck(MonitorExecutionResult::failure(500, 100, 'HTTP 500'));
        $this->runCheck(MonitorExecutionResult::failure(500, 100, 'HTTP 500'));

        $incident = Incident::firstOrFail();
        $this->assertEquals(Incident::STATUS_OPEN, $incident->status);

        // Simulate user pausing and then resuming monitor (which resets monitor status to 'pending')
        $this->actingAs($this->user)
            ->post("/projects/{$this->project->id}/monitors/{$this->monitor->id}/pause")
            ->assertRedirect();

        // Pausing must NOT resolve the incident
        $this->assertEquals(Incident::STATUS_OPEN, $incident->fresh()->status);

        $this->actingAs($this->user)
            ->post("/projects/{$this->project->id}/monitors/{$this->monitor->id}/resume")
            ->assertRedirect();

        $this->assertEquals('pending', $this->monitor->fresh()->status);

        // Next check succeeds -> monitor transitions pending -> healthy and incident auto-resolves!
        $this->runCheck(MonitorExecutionResult::success(200, 45));

        $this->assertEquals('healthy', $this->monitor->fresh()->status);
        $this->assertEquals(Incident::STATUS_RESOLVED, $incident->fresh()->status);
        $this->assertEquals(Incident::RESOLUTION_AUTO, $incident->fresh()->resolution_type);
    }

    public function test_deleted_monitor_preserves_historical_incident_records(): void
    {
        $this->runCheck(MonitorExecutionResult::failure(500, 100, 'HTTP 500'));
        $this->runCheck(MonitorExecutionResult::failure(500, 100, 'HTTP 500'));

        $incident = Incident::firstOrFail();
        $this->monitor->delete();

        $this->assertDatabaseHas('incidents', ['id' => $incident->id]);
        $this->assertDatabaseHas('incident_sources', [
            'incident_id' => $incident->id,
            'source_type' => IncidentSource::TYPE_MONITOR,
            'source_id' => $this->monitor->id,
        ]);
    }

    public function test_pause_and_resume_does_not_reopen_manually_resolved_incident(): void
    {
        $this->runCheck(MonitorExecutionResult::failure(500, 100, 'HTTP 500'));
        $this->runCheck(MonitorExecutionResult::failure(500, 100, 'HTTP 500'));

        $manualResolved = Incident::firstOrFail();
        (new IncidentLifecycleService())->resolve($manualResolved, $this->user, 'Silenced');

        // Pause and resume monitor (resets status to pending)
        $this->actingAs($this->user)
            ->post("/projects/{$this->project->id}/monitors/{$this->monitor->id}/pause")
            ->assertRedirect();

        $this->actingAs($this->user)
            ->post("/projects/{$this->project->id}/monitors/{$this->monitor->id}/resume")
            ->assertRedirect();

        // Still down after resume -> 2 failures -> must NOT reopen $manualResolved
        $this->runCheck(MonitorExecutionResult::failure(500, 100, 'HTTP 500'));
        $this->runCheck(MonitorExecutionResult::failure(500, 100, 'HTTP 500'));

        $manualResolved->refresh();
        $this->assertEquals(Incident::STATUS_RESOLVED, $manualResolved->status);
        $this->assertEquals(Incident::RESOLUTION_MANUAL, $manualResolved->resolution_type);
        $this->assertDatabaseCount('incidents', 2);
    }

    protected function runCheck(MonitorExecutionResult $result): void
    {
        $mockExecutor = $this->createMock(SecureHttpMonitorExecutor::class);
        $mockExecutor->expects($this->once())
            ->method('execute')
            ->willReturn($result);

        (new CheckMonitorJob($this->monitor->id))->handle($mockExecutor);
    }
}
