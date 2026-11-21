<?php

namespace Tests\Feature\Monitoring;

use App\Models\Monitor;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class MonitorCrudTest extends TestCase
{
    use RefreshDatabase;

    protected User $owner;
    protected User $intruder;
    protected Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        // Ensure no external HTTP requests are ever made during monitor CRUD
        Http::preventStrayRequests();

        $this->owner = User::factory()->create();
        $this->intruder = User::factory()->create();

        $this->project = Project::create([
            'user_id' => $this->owner->id,
            'name' => 'Uptime Project',
            'slug' => 'uptime-project',
            'api_key_hash' => hash('sha256', 'dummykey'),
            'api_key_prefix' => 'plx_live_',
        ]);
    }

    public function test_guest_cannot_access_monitor_endpoints(): void
    {
        $monitor = Monitor::create([
            'project_id' => $this->project->id,
            'name' => 'API Health',
            'url' => 'https://api.example.com/health',
        ]);

        $this->get("/projects/{$this->project->id}/monitors")
            ->assertRedirect('/login');

        $this->post("/projects/{$this->project->id}/monitors", [
            'name' => 'API',
            'url' => 'https://api.example.com',
        ])->assertRedirect('/login');

        $this->get("/projects/{$this->project->id}/monitors/{$monitor->id}")
            ->assertRedirect('/login');

        $this->put("/projects/{$this->project->id}/monitors/{$monitor->id}", [
            'name' => 'Updated',
        ])->assertRedirect('/login');

        $this->post("/projects/{$this->project->id}/monitors/{$monitor->id}/pause")
            ->assertRedirect('/login');

        $this->post("/projects/{$this->project->id}/monitors/{$monitor->id}/resume")
            ->assertRedirect('/login');
    }

    public function test_owner_can_list_monitors(): void
    {
        Monitor::create([
            'project_id' => $this->project->id,
            'name' => 'Web App',
            'url' => 'https://example.com',
            'method' => 'GET',
            'interval_minutes' => 5,
            'timeout_seconds' => 10,
            'status' => 'pending',
            'is_active' => true,
        ]);

        $response = $this->actingAs($this->owner)
            ->get("/projects/{$this->project->id}/monitors");

        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('Monitors/Index', false)
            ->where('project.id', (string) $this->project->id)
            ->has('monitors', 1)
            ->where('monitors.0.name', 'Web App')
            ->where('monitors.0.status', 'pending')
            ->where('monitors.0.is_active', true)
        );
    }

    public function test_owner_can_create_monitor(): void
    {
        $response = $this->actingAs($this->owner)
            ->post("/projects/{$this->project->id}/monitors", [
                'name' => 'Landing Page',
                'url' => 'https://example.com/status',
                'method' => 'HEAD',
                'interval_minutes' => 10,
                'timeout_seconds' => 15,
            ]);

        $this->assertDatabaseCount('monitors', 1);

        $monitor = Monitor::firstOrFail();
        $this->assertEquals('Landing Page', $monitor->name);
        $this->assertEquals('https://example.com/status', $monitor->url);
        $this->assertEquals('HEAD', $monitor->method);
        $this->assertEquals(10, $monitor->interval_minutes);
        $this->assertEquals(15, $monitor->timeout_seconds);
        // Important: New monitors start as pending, not healthy!
        $this->assertEquals('pending', $monitor->status);
        $this->assertTrue($monitor->is_active);
        $this->assertEquals(0, $monitor->consecutive_failures);
        $this->assertEquals(0, $monitor->consecutive_successes);
        $this->assertNull($monitor->last_checked_at);
        $this->assertNotNull($monitor->next_check_at);

        $response->assertRedirect("/projects/{$this->project->id}/monitors/{$monitor->id}");
    }

    public function test_owner_can_view_monitor_details(): void
    {
        $monitor = Monitor::create([
            'project_id' => $this->project->id,
            'name' => 'Checkout Service',
            'url' => 'https://checkout.example.com',
            'method' => 'GET',
            'interval_minutes' => 2,
            'timeout_seconds' => 5,
            'status' => 'pending',
            'is_active' => true,
        ]);

        $response = $this->actingAs($this->owner)
            ->get("/projects/{$this->project->id}/monitors/{$monitor->id}");

        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('Monitors/Show', false)
            ->where('project.id', (string) $this->project->id)
            ->where('monitor.id', (string) $monitor->id)
            ->where('monitor.name', 'Checkout Service')
            ->where('monitor.status', 'pending')
            ->where('monitor.consecutive_failures', 0)
            ->has('checks', 0)
        );
    }

    public function test_owner_can_update_monitor(): void
    {
        $monitor = Monitor::create([
            'project_id' => $this->project->id,
            'name' => 'Old Name',
            'url' => 'https://old.example.com',
            'method' => 'GET',
            'interval_minutes' => 5,
            'timeout_seconds' => 10,
        ]);

        $response = $this->actingAs($this->owner)
            ->put("/projects/{$this->project->id}/monitors/{$monitor->id}", [
                'name' => 'New Name',
                'url' => 'https://new.example.com',
                'method' => 'HEAD',
                'interval_minutes' => 15,
                'timeout_seconds' => 20,
            ]);

        $monitor->refresh();
        $this->assertEquals('New Name', $monitor->name);
        $this->assertEquals('https://new.example.com/', $monitor->url);
        $this->assertEquals('HEAD', $monitor->method);
        $this->assertEquals(15, $monitor->interval_minutes);
        $this->assertEquals(20, $monitor->timeout_seconds);

        $response->assertRedirect("/projects/{$this->project->id}/monitors/{$monitor->id}");
    }

    public function test_owner_can_pause_and_resume_monitor(): void
    {
        $monitor = Monitor::create([
            'project_id' => $this->project->id,
            'name' => 'Auth Service',
            'url' => 'https://auth.example.com',
            'status' => 'healthy',
            'is_active' => true,
            'next_check_at' => now(),
        ]);

        // Pause
        $this->actingAs($this->owner)
            ->post("/projects/{$this->project->id}/monitors/{$monitor->id}/pause")
            ->assertRedirect("/projects/{$this->project->id}/monitors/{$monitor->id}");

        $monitor->refresh();
        $this->assertEquals('paused', $monitor->status);
        $this->assertFalse($monitor->is_active);
        $this->assertNull($monitor->next_check_at);

        // Resume
        $this->actingAs($this->owner)
            ->post("/projects/{$this->project->id}/monitors/{$monitor->id}/resume")
            ->assertRedirect("/projects/{$this->project->id}/monitors/{$monitor->id}");

        $monitor->refresh();
        // Important: Resume transitions status to pending until a real check confirms availability
        $this->assertEquals('pending', $monitor->status);
        $this->assertTrue($monitor->is_active);
        $this->assertNotNull($monitor->next_check_at);
    }

    public function test_unauthorized_user_cannot_access_or_mutate_monitors(): void
    {
        $monitor = Monitor::create([
            'project_id' => $this->project->id,
            'name' => 'Private Monitor',
            'url' => 'https://private.example.com',
        ]);

        $this->actingAs($this->intruder)
            ->get("/projects/{$this->project->id}/monitors")
            ->assertForbidden();

        $this->actingAs($this->intruder)
            ->post("/projects/{$this->project->id}/monitors", [
                'name' => 'Hacked',
                'url' => 'https://hacked.com',
            ])->assertForbidden();

        $this->actingAs($this->intruder)
            ->get("/projects/{$this->project->id}/monitors/{$monitor->id}")
            ->assertForbidden();

        $this->actingAs($this->intruder)
            ->put("/projects/{$this->project->id}/monitors/{$monitor->id}", [
                'name' => 'Hacked',
            ])->assertForbidden();

        $this->actingAs($this->intruder)
            ->post("/projects/{$this->project->id}/monitors/{$monitor->id}/pause")
            ->assertForbidden();

        $this->actingAs($this->intruder)
            ->post("/projects/{$this->project->id}/monitors/{$monitor->id}/resume")
            ->assertForbidden();
    }

    public function test_cross_project_monitor_access_is_rejected_with_404(): void
    {
        $secondProject = Project::create([
            'user_id' => $this->owner->id,
            'name' => 'Second Project',
            'slug' => 'second-project',
            'api_key_hash' => hash('sha256', 'key2'),
            'api_key_prefix' => 'plx_live_',
        ]);

        $monitorInFirstProject = Monitor::create([
            'project_id' => $this->project->id,
            'name' => 'Project 1 Monitor',
            'url' => 'https://proj1.example.com',
        ]);

        // Attempting to access Monitor 1 via Project 2 URL route
        $this->actingAs($this->owner)
            ->get("/projects/{$secondProject->id}/monitors/{$monitorInFirstProject->id}")
            ->assertNotFound();

        $this->actingAs($this->owner)
            ->put("/projects/{$secondProject->id}/monitors/{$monitorInFirstProject->id}", [
                'name' => 'New Name',
            ])->assertNotFound();

        $this->actingAs($this->owner)
            ->post("/projects/{$secondProject->id}/monitors/{$monitorInFirstProject->id}/pause")
            ->assertNotFound();
    }

    public function test_server_controlled_fields_cannot_be_overwritten_by_user_input(): void
    {
        $response = $this->actingAs($this->owner)
            ->post("/projects/{$this->project->id}/monitors", [
                'name' => 'Attempt Injection',
                'url' => 'https://secure.example.com',
                'status' => 'healthy', // Attempt to spoof healthy
                'consecutive_failures' => 999,
                'consecutive_successes' => 888,
                'last_checked_at' => '2020-01-01 00:00:00',
                'last_response_time_ms' => 12,
                'last_status_code' => 200,
            ]);

        $monitor = Monitor::firstOrFail();
        $this->assertEquals('pending', $monitor->status);
        $this->assertEquals(0, $monitor->consecutive_failures);
        $this->assertEquals(0, $monitor->consecutive_successes);
        $this->assertNull($monitor->last_checked_at);
        $this->assertNull($monitor->last_response_time_ms);
        $this->assertNull($monitor->last_status_code);
    }
}
