<?php

namespace Tests\Feature\Monitoring;

use App\Jobs\CheckMonitorJob;
use App\Models\Monitor;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CheckDueMonitorsCommandTest extends TestCase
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
            'name' => 'Scheduler Project',
            'slug' => 'scheduler-project',
            'api_key_hash' => hash('sha256', 'key'),
            'api_key_prefix' => 'plx_live_',
        ]);
    }

    public function test_dispatches_jobs_for_due_active_monitors(): void
    {
        Queue::fake();

        // Due monitor
        $dueMonitor = Monitor::create([
            'project_id' => $this->project->id,
            'name' => 'Due Monitor',
            'url' => 'https://example.com/due',
            'is_active' => true,
            'next_check_at' => now()->subMinute(),
            'claimed_at' => null,
        ]);

        // Future monitor (not due)
        $futureMonitor = Monitor::create([
            'project_id' => $this->project->id,
            'name' => 'Future Monitor',
            'url' => 'https://example.com/future',
            'is_active' => true,
            'next_check_at' => now()->addMinutes(5),
            'claimed_at' => null,
        ]);

        $this->artisan('monitors:check-due')
            ->expectsOutputToContain('Successfully claimed and dispatched [1] due monitor(s).')
            ->assertSuccessful();

        Queue::assertPushed(CheckMonitorJob::class, function ($job) use ($dueMonitor) {
            return $job->monitorId === $dueMonitor->id;
        });

        Queue::assertNotPushed(CheckMonitorJob::class, function ($job) use ($futureMonitor) {
            return $job->monitorId === $futureMonitor->id;
        });

        $dueMonitor->refresh();
        $this->assertNotNull($dueMonitor->claimed_at);

        $futureMonitor->refresh();
        $this->assertNull($futureMonitor->claimed_at);
    }

    public function test_ignores_inactive_and_paused_monitors(): void
    {
        Queue::fake();

        // Paused monitor with due next_check_at
        Monitor::create([
            'project_id' => $this->project->id,
            'name' => 'Paused Monitor',
            'url' => 'https://example.com/paused',
            'status' => 'paused',
            'is_active' => false,
            'next_check_at' => now()->subMinute(),
            'claimed_at' => null,
        ]);

        $this->artisan('monitors:check-due')
            ->expectsOutputToContain('No due monitors to check.')
            ->assertSuccessful();

        Queue::assertNothingPushed();
    }

    public function test_does_not_claim_already_claimed_monitors_within_stale_threshold(): void
    {
        Queue::fake();

        // Monitor currently being checked (claimed 1 minute ago)
        $inFlightMonitor = Monitor::create([
            'project_id' => $this->project->id,
            'name' => 'In-Flight Monitor',
            'url' => 'https://example.com/inflight',
            'is_active' => true,
            'next_check_at' => now()->subMinute(),
            'claimed_at' => now()->subMinute(), // Active claim
        ]);

        $this->artisan('monitors:check-due')
            ->expectsOutputToContain('No due monitors to check.')
            ->assertSuccessful();

        Queue::assertNothingPushed();
    }

    public function test_reclaims_stale_claims_from_crashed_workers(): void
    {
        Queue::fake();

        // Monitor whose worker crashed 6 minutes ago (claim is > 5 minutes old)
        $staleMonitor = Monitor::create([
            'project_id' => $this->project->id,
            'name' => 'Stale Claim Monitor',
            'url' => 'https://example.com/stale',
            'is_active' => true,
            'next_check_at' => now()->subMinutes(10),
            'claimed_at' => now()->subMinutes(6), // Stale claim
        ]);

        $this->artisan('monitors:check-due')
            ->expectsOutputToContain('Successfully claimed and dispatched [1] due monitor(s).')
            ->assertSuccessful();

        Queue::assertPushed(CheckMonitorJob::class, function ($job) use ($staleMonitor) {
            return $job->monitorId === $staleMonitor->id;
        });

        $staleMonitor->refresh();
        // Claim timestamp was refreshed to current time
        $this->assertTrue($staleMonitor->claimed_at->isAfter(now()->subSeconds(5)));
    }

    public function test_batch_limit_option_restricts_number_of_claimed_monitors(): void
    {
        Queue::fake();

        for ($i = 1; $i <= 5; $i++) {
            Monitor::create([
                'project_id' => $this->project->id,
                'name' => "Due Monitor {$i}",
                'url' => "https://example.com/{$i}",
                'is_active' => true,
                'next_check_at' => now()->subMinute(),
                'claimed_at' => null,
            ]);
        }

        $this->artisan('monitors:check-due', ['--limit' => 2])
            ->expectsOutputToContain('Successfully claimed and dispatched [2] due monitor(s).')
            ->assertSuccessful();

        Queue::assertPushed(CheckMonitorJob::class, 2);
    }
}
