<?php

namespace Tests\Feature\Incidents;

use App\Models\Incident;
use App\Models\IncidentSource;
use App\Models\IncidentTimelineEvent;
use App\Models\Monitor;
use App\Models\Project;
use App\Models\User;
use App\Services\Incidents\IncidentCorrelationService;
use App\Services\Incidents\IncidentLifecycleService;
use App\Services\Incidents\InvalidIncidentTransitionException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class IncidentLifecycleServiceTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;
    protected Project $project;
    protected Monitor $monitor;
    protected IncidentCorrelationService $correlation;
    protected IncidentLifecycleService $lifecycle;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['name' => 'Alice Engineer']);
        $this->project = Project::create([
            'user_id' => $this->user->id,
            'name' => 'Lifecycle Project',
            'slug' => 'lifecycle-project',
            'api_key_hash' => hash('sha256', 'key-life'),
            'api_key_prefix' => 'plx_live_',
        ]);

        $this->monitor = Monitor::create([
            'project_id' => $this->project->id,
            'name' => 'Core API',
            'url' => 'https://api.example.com',
            'status' => 'down',
            'is_active' => true,
        ]);

        $this->correlation = new IncidentCorrelationService();
        $this->lifecycle = new IncidentLifecycleService();
    }

    public function test_manual_acknowledgement_updates_state_keeps_dedup_key_and_prevents_duplicates(): void
    {
        $incident = $this->correlation->handleMonitorDown($this->project, $this->monitor, 'chk_1');
        $dedupKey = $incident->dedup_key;

        $ack1 = $this->lifecycle->acknowledge($incident, $this->user);

        $this->assertEquals(Incident::STATUS_ACKNOWLEDGED, $ack1->status);
        $this->assertNotNull($ack1->acknowledged_at);
        $this->assertEquals($this->user->id, $ack1->acknowledged_by_user_id);
        $this->assertEquals($dedupKey, $ack1->dedup_key);

        // Second acknowledgement is idempotent and does not add duplicate timeline entry
        $ack2 = $this->lifecycle->acknowledge($ack1, $this->user);
        $this->assertEquals(Incident::STATUS_ACKNOWLEDGED, $ack2->status);
        $this->assertEquals(
            1,
            $ack2->timelineEvents()->where('type', IncidentTimelineEvent::TYPE_ACKNOWLEDGED)->count()
        );
    }

    public function test_manual_resolution_dismisses_active_sources_and_clears_dedup_key(): void
    {
        $incident = $this->correlation->handleMonitorDown($this->project, $this->monitor, 'chk_1');

        $resolved = $this->lifecycle->resolve($incident, $this->user, 'Mitigated via failover');

        $this->assertEquals(Incident::STATUS_RESOLVED, $resolved->status);
        $this->assertEquals(Incident::RESOLUTION_MANUAL, $resolved->resolution_type);
        $this->assertNotNull($resolved->resolved_at);
        $this->assertEquals($this->user->id, $resolved->resolved_by_user_id);
        $this->assertNull($resolved->dedup_key);

        // Manual resolution marks active sources as DISMISSED, not RECOVERED
        $source = $resolved->sources()->first();
        $this->assertEquals(IncidentSource::STATUS_DISMISSED, $source->status);
        $this->assertNull($source->recovered_at);

        // Underlying monitor status is untouched
        $this->assertEquals('down', $this->monitor->fresh()->status);

        $resolvedEvent = $resolved->timelineEvents()->where('type', IncidentTimelineEvent::TYPE_RESOLVED)->first();
        $this->assertNotNull($resolvedEvent);
        $this->assertEquals($this->user->id, $resolvedEvent->actor_user_id);
        $this->assertStringContainsString('Mitigated via failover', $resolvedEvent->description);
    }

    public function test_cannot_acknowledge_or_resolve_already_resolved_incident(): void
    {
        $incident = $this->correlation->handleMonitorDown($this->project, $this->monitor, 'chk_1');
        $resolved = $this->lifecycle->resolve($incident, $this->user);

        try {
            $this->lifecycle->acknowledge($resolved, $this->user);
            $this->fail('Expected InvalidIncidentTransitionException when acknowledging resolved incident');
        } catch (InvalidIncidentTransitionException $e) {
            $this->assertStringContainsString('resolved', $e->getMessage());
        }

        $this->expectException(InvalidIncidentTransitionException::class);
        $this->lifecycle->resolve($resolved, $this->user);
    }

    public function test_can_add_manual_note_and_rejects_empty_note(): void
    {
        $incident = $this->correlation->handleMonitorDown($this->project, $this->monitor, 'chk_1');

        $event = $this->lifecycle->addNote($incident, $this->user, 'Investigating upstream DNS latency.');

        $this->assertEquals(IncidentTimelineEvent::TYPE_MANUAL_NOTE, $event->type);
        $this->assertEquals($this->user->id, $event->actor_user_id);
        $this->assertEquals('Investigating upstream DNS latency.', $event->description);

        $this->expectException(InvalidArgumentException::class);
        $this->lifecycle->addNote($incident, $this->user, '   ');
    }
}
