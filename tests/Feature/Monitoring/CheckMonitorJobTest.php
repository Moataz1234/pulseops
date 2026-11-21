<?php

namespace Tests\Feature\Monitoring;

use App\Jobs\CheckMonitorJob;
use App\Models\Monitor;
use App\Models\Project;
use App\Models\User;
use App\Services\Monitoring\MonitorExecutionResult;
use App\Services\Monitoring\SecureHttpMonitorExecutor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CheckMonitorJobTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;
    protected Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->project = Project::create([
            'user_id' => $this->user->id,
            'name' => 'Job Test Project',
            'slug' => 'job-test-project',
            'api_key_hash' => hash('sha256', 'dummykey'),
            'api_key_prefix' => 'plx_live_',
        ]);
    }

    public function test_first_failure_transitions_pending_to_degraded(): void
    {
        $monitor = Monitor::create([
            'project_id' => $this->project->id,
            'name' => 'API',
            'url' => 'https://example.com/api',
            'status' => 'pending',
            'consecutive_failures' => 0,
            'consecutive_successes' => 0,
            'is_active' => true,
            'interval_minutes' => 5,
        ]);

        $mockExecutor = $this->createMock(SecureHttpMonitorExecutor::class);
        $mockExecutor->expects($this->once())
            ->method('execute')
            ->willReturn(MonitorExecutionResult::failure(500, 110, 'HTTP status code 500'));

        $job = new CheckMonitorJob($monitor->id);
        $job->handle($mockExecutor);

        $monitor->refresh();
        $this->assertEquals('degraded', $monitor->status);
        $this->assertEquals(1, $monitor->consecutive_failures);
        $this->assertEquals(0, $monitor->consecutive_successes);
        $this->assertEquals(500, $monitor->last_status_code);
        $this->assertEquals(110, $monitor->last_response_time_ms);
        $this->assertNotNull($monitor->last_checked_at);
        $this->assertNotNull($monitor->next_check_at);
        $this->assertNull($monitor->claimed_at);

        $this->assertDatabaseCount('monitor_checks', 1);
        $check = $monitor->checks()->first();
        $this->assertFalse($check->is_up);
        $this->assertEquals(500, $check->status_code);
        $this->assertEquals(110, $check->response_time_ms);
        $this->assertEquals('HTTP status code 500', $check->error_message);
    }

    public function test_second_consecutive_failure_transitions_degraded_to_down(): void
    {
        $monitor = Monitor::create([
            'project_id' => $this->project->id,
            'name' => 'API',
            'url' => 'https://example.com/api',
            'status' => 'degraded',
            'consecutive_failures' => 1,
            'consecutive_successes' => 0,
            'is_active' => true,
        ]);

        $mockExecutor = $this->createMock(SecureHttpMonitorExecutor::class);
        $mockExecutor->expects($this->once())
            ->method('execute')
            ->willReturn(MonitorExecutionResult::failure(null, null, 'Connection timed out after 10s.'));

        $job = new CheckMonitorJob($monitor->id);
        $job->handle($mockExecutor);

        $monitor->refresh();
        $this->assertEquals('down', $monitor->status);
        $this->assertEquals(2, $monitor->consecutive_failures);
        $this->assertEquals(0, $monitor->consecutive_successes);
        $this->assertNull($monitor->last_status_code);
    }

    public function test_successful_check_transitions_monitor_to_healthy_and_resets_failures(): void
    {
        $monitor = Monitor::create([
            'project_id' => $this->project->id,
            'name' => 'API',
            'url' => 'https://example.com/api',
            'status' => 'down',
            'consecutive_failures' => 3,
            'consecutive_successes' => 0,
            'is_active' => true,
        ]);

        $mockExecutor = $this->createMock(SecureHttpMonitorExecutor::class);
        $mockExecutor->expects($this->once())
            ->method('execute')
            ->willReturn(MonitorExecutionResult::success(200, 42));

        $job = new CheckMonitorJob($monitor->id);
        $job->handle($mockExecutor);

        $monitor->refresh();
        $this->assertEquals('healthy', $monitor->status);
        $this->assertEquals(0, $monitor->consecutive_failures);
        $this->assertEquals(1, $monitor->consecutive_successes);
        $this->assertEquals(200, $monitor->last_status_code);
        $this->assertEquals(42, $monitor->last_response_time_ms);

        $check = $monitor->checks()->latest('id')->first();
        $this->assertTrue($check->is_up);
        $this->assertEquals(200, $check->status_code);
        $this->assertEquals(42, $check->response_time_ms);
        $this->assertNull($check->error_message);
    }

    public function test_paused_monitor_is_never_mutated_or_resurrected(): void
    {
        $monitor = Monitor::create([
            'project_id' => $this->project->id,
            'name' => 'Paused Monitor',
            'url' => 'https://example.com',
            'status' => 'paused',
            'is_active' => false,
            'next_check_at' => null,
            'claimed_at' => null,
        ]);

        $mockExecutor = $this->createMock(SecureHttpMonitorExecutor::class);
        $mockExecutor->expects($this->never())->method('execute');

        $job = new CheckMonitorJob($monitor->id);
        $job->handle($mockExecutor);

        $monitor->refresh();
        $this->assertEquals('paused', $monitor->status);
        $this->assertFalse($monitor->is_active);
        $this->assertNull($monitor->next_check_at);
        $this->assertDatabaseCount('monitor_checks', 0);
    }

    public function test_monitor_paused_during_in_flight_check_is_not_resurrected(): void
    {
        $monitor = Monitor::create([
            'project_id' => $this->project->id,
            'name' => 'In-Flight Pause',
            'url' => 'https://example.com',
            'status' => 'pending',
            'is_active' => true,
            'next_check_at' => now(),
        ]);

        $mockExecutor = $this->createMock(SecureHttpMonitorExecutor::class);
        $mockExecutor->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function () use ($monitor) {
                // Simulate user pausing monitor while the HTTP check is in flight!
                $monitor->update([
                    'status' => 'paused',
                    'is_active' => false,
                    'next_check_at' => null,
                    'claimed_at' => null,
                ]);

                return MonitorExecutionResult::success(200, 50);
            });

        $job = new CheckMonitorJob($monitor->id);
        $job->handle($mockExecutor);

        $monitor->refresh();
        // The monitor MUST remain paused and inactive!
        $this->assertEquals('paused', $monitor->status);
        $this->assertFalse($monitor->is_active);
        $this->assertNull($monitor->next_check_at);
        // And no check was written to corrupt the paused state
        $this->assertDatabaseCount('monitor_checks', 0);
    }

    public function test_stale_job_does_not_overwrite_newer_check_result(): void
    {
        $monitor = Monitor::create([
            'project_id' => $this->project->id,
            'name' => 'Stale Job Monitor',
            'url' => 'https://example.com',
            'status' => 'healthy',
            'is_active' => true,
            'last_checked_at' => now(),
            'last_status_code' => 200,
        ]);

        $mockExecutor = $this->createMock(SecureHttpMonitorExecutor::class);
        $mockExecutor->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function () use ($monitor) {
                // Simulate a newer job finishing and updating last_checked_at to a future time
                $monitor->update([
                    'last_checked_at' => now()->addMinutes(2),
                    'last_status_code' => 200,
                    'status' => 'healthy',
                ]);

                return MonitorExecutionResult::failure(503, 300, 'HTTP status code 503');
            });

        $job = new CheckMonitorJob($monitor->id);
        $job->handle($mockExecutor);

        $monitor->refresh();
        // The stale job's failure did NOT overwrite the healthy status or status code
        $this->assertEquals('healthy', $monitor->status);
        $this->assertEquals(200, $monitor->last_status_code);
    }
}
