<?php

namespace Tests\Feature\Incidents;

use App\Models\Incident;
use App\Models\IncidentSource;
use App\Models\IncidentTimelineEvent;
use App\Models\Monitor;
use App\Models\Project;
use App\Models\User;
use App\Services\Incidents\IncidentCorrelationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class IncidentControllerTest extends TestCase
{
    use RefreshDatabase;

    protected User $owner;
    protected User $intruder;
    protected Project $project;
    protected Project $secondProject;
    protected Monitor $monitor;
    protected IncidentCorrelationService $correlation;

    protected function setUp(): void
    {
        parent::setUp();

        // Frontend pages for Incidents/Index and Incidents/Show are created in PHASE-4D
        $this->withoutVite();

        $this->owner = User::factory()->create(['name' => 'Owner User']);
        $this->intruder = User::factory()->create(['name' => 'Intruder User']);

        $this->project = Project::create([
            'user_id' => $this->owner->id,
            'name' => 'Alpha Project',
            'slug' => 'alpha-project',
            'api_key_hash' => hash('sha256', 'alpha-key'),
            'api_key_prefix' => 'plx_live_',
        ]);

        $this->secondProject = Project::create([
            'user_id' => $this->owner->id,
            'name' => 'Beta Project',
            'slug' => 'beta-project',
            'api_key_hash' => hash('sha256', 'beta-key'),
            'api_key_prefix' => 'plx_live_',
        ]);

        $this->monitor = Monitor::create([
            'project_id' => $this->project->id,
            'name' => 'Main API',
            'url' => 'https://api.example.com',
            'status' => 'down',
            'is_active' => true,
        ]);

        $this->correlation = new IncidentCorrelationService();
    }

    public function test_guest_cannot_access_incident_endpoints(): void
    {
        $incident = $this->correlation->handleMonitorDown($this->project, $this->monitor, 'chk_1');

        $this->get("/projects/{$this->project->id}/incidents")->assertRedirect('/login');
        $this->get("/projects/{$this->project->id}/incidents/{$incident->id}")->assertRedirect('/login');
        $this->post("/projects/{$this->project->id}/incidents/{$incident->id}/acknowledge")->assertRedirect('/login');
        $this->post("/projects/{$this->project->id}/incidents/{$incident->id}/resolve")->assertRedirect('/login');
        $this->post("/projects/{$this->project->id}/incidents/{$incident->id}/notes", ['note' => 'hi'])->assertRedirect('/login');
    }

    public function test_owner_can_view_incidents_index_with_summary_and_filters(): void
    {
        $inc1 = $this->correlation->handleMonitorDown($this->project, $this->monitor, 'chk_1');

        $monitor2 = Monitor::create([
            'project_id' => $this->project->id,
            'name' => 'Worker Health',
            'url' => 'https://worker.example.com',
            'status' => 'down',
            'is_active' => true,
        ]);
        $inc2 = $this->correlation->handleMonitorDown($this->project, $monitor2, 'chk_2');

        $response = $this->actingAs($this->owner)
            ->get("/projects/{$this->project->id}/incidents?search=Worker&status=open&severity=critical&source_type=monitor");

        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('Incidents/Index', false)
            ->where('project.id', (string) $this->project->id)
            ->where('summary.open', 2)
            ->where('summary.active_critical', 2)
            ->where('filters.search', 'Worker')
            ->where('filters.status', 'open')
            ->where('filters.severity', 'critical')
            ->where('filters.source_type', 'monitor')
            ->has('incidents.data', 1)
            ->where('incidents.data.0.id', $inc2->id)
            ->where('incidents.data.0.source_type', 'monitor')
            ->where('incidents.data.0.source_count', 1)
        );
    }

    public function test_index_pagination_and_ordering(): void
    {
        for ($i = 1; $i <= 18; $i++) {
            Incident::create([
                'project_id' => $this->project->id,
                'title' => "Incident #{$i}",
                'severity' => Incident::SEVERITY_WARNING,
                'status' => Incident::STATUS_OPEN,
                'started_at' => now()->subMinutes(20 - $i),
            ]);
        }

        $this->actingAs($this->owner)
            ->get("/projects/{$this->project->id}/incidents")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Incidents/Index', false)
                ->has('incidents.data', 15)
                ->where('incidents.total', 18)
                ->where('incidents.data.0.title', 'Incident #18')
            );
    }

    public function test_owner_can_view_incident_show_and_handles_deleted_source_gracefully(): void
    {
        $incident = $this->correlation->handleMonitorDown($this->project, $this->monitor, 'chk_1');

        // Available source
        $this->actingAs($this->owner)
            ->get("/projects/{$this->project->id}/incidents/{$incident->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Incidents/Show', false)
                ->where('incident.id', $incident->id)
                ->where('sources.0.display_name', 'Main API')
                ->where('sources.0.is_available', true)
                ->where('actions.can_acknowledge', true)
                ->where('actions.can_resolve', true)
                ->has('timeline', 2)
            );

        // Delete monitor and confirm Show still renders gracefully
        $this->monitor->delete();

        $this->actingAs($this->owner)
            ->get("/projects/{$this->project->id}/incidents/{$incident->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Incidents/Show', false)
                ->where('sources.0.display_name', 'Deleted Monitor')
                ->where('sources.0.is_available', false)
                ->where('sources.0.url', null)
            );
    }

    public function test_cross_project_and_unauthorized_access_are_rejected(): void
    {
        $incident = $this->correlation->handleMonitorDown($this->project, $this->monitor, 'chk_1');

        // Cross-project -> 404
        $this->actingAs($this->owner)
            ->get("/projects/{$this->secondProject->id}/incidents/{$incident->id}")
            ->assertNotFound();

        $this->actingAs($this->owner)
            ->post("/projects/{$this->secondProject->id}/incidents/{$incident->id}/acknowledge")
            ->assertNotFound();

        // Intruder -> 403
        $this->actingAs($this->intruder)
            ->get("/projects/{$this->project->id}/incidents")
            ->assertForbidden();

        $this->actingAs($this->intruder)
            ->get("/projects/{$this->project->id}/incidents/{$incident->id}")
            ->assertForbidden();

        $this->actingAs($this->intruder)
            ->post("/projects/{$this->project->id}/incidents/{$incident->id}/acknowledge")
            ->assertForbidden();

        $this->actingAs($this->intruder)
            ->post("/projects/{$this->project->id}/incidents/{$incident->id}/resolve")
            ->assertForbidden();

        $this->actingAs($this->intruder)
            ->post("/projects/{$this->project->id}/incidents/{$incident->id}/notes", ['note' => 'Intruder'])
            ->assertForbidden();
    }

    public function test_lifecycle_actions_via_controller_endpoints(): void
    {
        $incident = $this->correlation->handleMonitorDown($this->project, $this->monitor, 'chk_1');

        // Acknowledge
        $this->actingAs($this->owner)
            ->post("/projects/{$this->project->id}/incidents/{$incident->id}/acknowledge")
            ->assertRedirect("/projects/{$this->project->id}/incidents/{$incident->id}");

        $incident->refresh();
        $this->assertEquals(Incident::STATUS_ACKNOWLEDGED, $incident->status);
        $this->assertEquals($this->owner->id, $incident->acknowledged_by_user_id);

        // Duplicate acknowledge is safe
        $this->actingAs($this->owner)
            ->post("/projects/{$this->project->id}/incidents/{$incident->id}/acknowledge")
            ->assertRedirect("/projects/{$this->project->id}/incidents/{$incident->id}");
        $this->assertEquals(1, $incident->timelineEvents()->where('type', IncidentTimelineEvent::TYPE_ACKNOWLEDGED)->count());

        // Add note
        $this->actingAs($this->owner)
            ->post("/projects/{$this->project->id}/incidents/{$incident->id}/notes", [
                'note' => 'Checking upstream gateway.',
            ])
            ->assertRedirect("/projects/{$this->project->id}/incidents/{$incident->id}");

        // Invalid empty note
        $this->actingAs($this->owner)
            ->post("/projects/{$this->project->id}/incidents/{$incident->id}/notes", ['note' => ''])
            ->assertSessionHasErrors(['note']);

        // Resolve
        $this->actingAs($this->owner)
            ->post("/projects/{$this->project->id}/incidents/{$incident->id}/resolve", [
                'note' => 'Switched traffic.',
            ])
            ->assertRedirect("/projects/{$this->project->id}/incidents/{$incident->id}");

        $incident->refresh();
        $this->assertEquals(Incident::STATUS_RESOLVED, $incident->status);
        $this->assertEquals(Incident::RESOLUTION_MANUAL, $incident->resolution_type);
        $this->assertEquals($this->owner->id, $incident->resolved_by_user_id);
        $this->assertEquals(IncidentSource::STATUS_DISMISSED, $incident->sources()->first()->status);

        // Invalid transition: acknowledging or resolving already resolved incident
        $this->actingAs($this->owner)
            ->post("/projects/{$this->project->id}/incidents/{$incident->id}/acknowledge")
            ->assertSessionHasErrors(['incident']);

        $this->actingAs($this->owner)
            ->post("/projects/{$this->project->id}/incidents/{$incident->id}/resolve")
            ->assertSessionHasErrors(['incident']);
    }

    public function test_flash_success_is_shared_in_inertia_props_after_incident_actions(): void
    {
        $incident = $this->correlation->handleMonitorDown($this->project, $this->monitor, 'chk_1');

        $response = $this->actingAs($this->owner)
            ->followingRedirects()
            ->post("/projects/{$this->project->id}/incidents/{$incident->id}/acknowledge");

        $response->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Incidents/Show', false)
                ->where('flash.success', 'Incident acknowledged.')
                ->where('flash.newApiKey', null)
            );
    }

    public function test_show_returns_latest_100_timeline_events_in_chronological_order(): void
    {
        $incident = Incident::create([
            'project_id' => $this->project->id,
            'title' => 'High-volume timeline',
            'severity' => Incident::SEVERITY_CRITICAL,
            'status' => Incident::STATUS_OPEN,
            'started_at' => now()->subHours(3),
        ]);

        // Create 118 older events
        for ($i = 1; $i <= 118; $i++) {
            IncidentTimelineEvent::create([
                'incident_id' => $incident->id,
                'type' => IncidentTimelineEvent::TYPE_MONITOR_DOWN,
                'description' => "Event #{$i}",
                'created_at' => now()->subMinutes(130 - $i),
            ]);
        }

        // Latest 2 lifecycle events (#119 and #120)
        $this->actingAs($this->owner)
            ->post("/projects/{$this->project->id}/incidents/{$incident->id}/notes", [
                'note' => 'Latest investigation note #119',
            ]);

        $this->actingAs($this->owner)
            ->post("/projects/{$this->project->id}/incidents/{$incident->id}/resolve", [
                'note' => 'Latest resolution #120',
            ]);

        $this->assertEquals(120, $incident->timelineEvents()->count());

        $this->actingAs($this->owner)
            ->get("/projects/{$this->project->id}/incidents/{$incident->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Incidents/Show', false)
                ->has('timeline', 100)
                // Oldest 20 events (#1..#20) are omitted; window starts at #21
                ->where('timeline.0.description', 'Event #21')
                // Latest events remain visible at the end in chronological order
                ->where('timeline.98.type', IncidentTimelineEvent::TYPE_MANUAL_NOTE)
                ->where('timeline.98.description', 'Latest investigation note #119')
                ->where('timeline.99.type', IncidentTimelineEvent::TYPE_RESOLVED)
            );
    }
}
