<?php

namespace Tests\Feature\Monitoring;

use App\Models\Monitor;
use App\Models\MonitorCheck;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class MonitorCheckHistoryInertiaTest extends TestCase
{
    use RefreshDatabase;

    protected User $owner;
    protected User $intruder;
    protected Project $project;
    protected Monitor $monitor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->intruder = User::factory()->create();

        $this->project = Project::create([
            'user_id' => $this->owner->id,
            'name' => 'Inertia History Project',
            'slug' => 'inertia-hist-project',
            'api_key_hash' => hash('sha256', 'hashkey'),
            'api_key_prefix' => 'plx_live_',
        ]);

        $this->monitor = Monitor::create([
            'project_id' => $this->project->id,
            'name' => 'Production API',
            'url' => 'https://api.example.com',
            'status' => 'healthy',
            'is_active' => true,
        ]);
    }

    public function test_show_page_includes_persisted_checks_in_reverse_chronological_order(): void
    {
        // Create 3 checks at different times
        $check1 = MonitorCheck::create([
            'monitor_id' => $this->monitor->id,
            'is_up' => true,
            'status_code' => 200,
            'response_time_ms' => 45,
            'error_message' => null,
            'checked_at' => now()->subMinutes(10),
        ]);

        $check2 = MonitorCheck::create([
            'monitor_id' => $this->monitor->id,
            'is_up' => false,
            'status_code' => 500,
            'response_time_ms' => 210,
            'error_message' => 'HTTP status code 500',
            'checked_at' => now()->subMinutes(5),
        ]);

        $check3 = MonitorCheck::create([
            'monitor_id' => $this->monitor->id,
            'is_up' => true,
            'status_code' => 200,
            'response_time_ms' => 38,
            'error_message' => null,
            'checked_at' => now()->subMinute(),
        ]);

        $response = $this->actingAs($this->owner)
            ->get("/projects/{$this->project->id}/monitors/{$this->monitor->id}");

        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('Monitors/Show', false)
            ->where('project.id', (string) $this->project->id)
            ->where('monitor.id', (string) $this->monitor->id)
            ->has('checks', 3)
            // Latest check first (check3)
            ->where('checks.0.id', (string) $check3->id)
            ->where('checks.0.is_up', true)
            ->where('checks.0.status', 'healthy')
            ->where('checks.0.status_code', 200)
            ->where('checks.0.response_time_ms', 38)
            ->where('checks.0.error_message', null)
            // Middle check (check2)
            ->where('checks.1.id', (string) $check2->id)
            ->where('checks.1.is_up', false)
            ->where('checks.1.status', 'down')
            ->where('checks.1.status_code', 500)
            ->where('checks.1.response_time_ms', 210)
            ->where('checks.1.error_message', 'HTTP status code 500')
            // Oldest check (check1)
            ->where('checks.2.id', (string) $check1->id)
            ->where('checks.2.is_up', true)
            ->where('checks.2.status', 'healthy')
        );
    }

    public function test_show_page_limits_history_to_50_items(): void
    {
        for ($i = 1; $i <= 60; $i++) {
            MonitorCheck::create([
                'monitor_id' => $this->monitor->id,
                'is_up' => true,
                'status_code' => 200,
                'response_time_ms' => 50,
                'checked_at' => now()->subMinutes(60 - $i),
            ]);
        }

        $response = $this->actingAs($this->owner)
            ->get("/projects/{$this->project->id}/monitors/{$this->monitor->id}");

        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('Monitors/Show', false)
            ->has('checks', 50)
        );
    }

    public function test_unauthorized_user_cannot_access_monitor_check_history(): void
    {
        $this->actingAs($this->intruder)
            ->get("/projects/{$this->project->id}/monitors/{$this->monitor->id}")
            ->assertForbidden();
    }
}
