<?php

namespace Tests\Feature\Incidents;

use App\Jobs\ProcessIngestedErrorJob;
use App\Models\ErrorEvent;
use App\Models\ErrorIssue;
use App\Models\Incident;
use App\Models\Project;
use App\Models\User;
use App\Services\Incidents\IncidentCorrelationService;
use App\Services\Incidents\IncidentLifecycleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\TestCase;

class ErrorIngestionIncidentIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;
    protected Project $project;
    protected string $plainKey = 'plx_live_integration_test_key_123456';

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->project = Project::create([
            'user_id' => $this->user->id,
            'name' => 'Ingestion Integration Project',
            'slug' => 'ingest-int-project',
            'api_key_hash' => hash('sha256', $this->plainKey),
            'api_key_prefix' => 'plx_live_',
        ]);
    }

    public function test_ingest_captures_trusted_server_timestamp_cannot_be_overridden_and_preserves_json_contract(): void
    {
        Queue::fake();

        $clientSkewedTime = '2020-01-01T00:00:00Z';

        $response = $this->postJson('/api/v1/ingest', [
            'exception' => [
                'class' => 'RuntimeException',
                'message' => 'Test error',
                'file' => '/app/Test.php',
                'line' => 10,
            ],
            'occurred_at' => $clientSkewedTime,
            'ingested_at' => $clientSkewedTime, // Attempt to spoof server ingested_at
        ], [
            'X-PulseOps-Key' => $this->plainKey,
        ]);

        $response->assertStatus(202)
            ->assertJsonStructure(['status', 'message', 'event_id'])
            ->assertJson([
                'status' => 'accepted',
                'message' => 'Error payload accepted for processing.',
            ]);

        Queue::assertPushed(ProcessIngestedErrorJob::class, function (ProcessIngestedErrorJob $job) {
            $this->assertArrayHasKey('ingested_at', $job->payload);
            $this->assertNotEquals('2020-01-01T00:00:00Z', $job->payload['ingested_at']);

            $job->handle();
            return true;
        });

        $event = ErrorEvent::firstOrFail();
        $this->assertNotNull($event->ingested_at);
        $this->assertTrue($event->ingested_at->isAfter(now()->subMinute()));
    }

    public function test_legacy_queued_jobs_without_ingested_at_remain_compatible_and_do_not_trigger_spikes(): void
    {
        for ($i = 0; $i < 12; $i++) {
            $job = new ProcessIngestedErrorJob($this->project->id, [
                'event_id' => (string) Str::ulid(),
                'exception' => [
                    'class' => 'LegacyException',
                    'message' => 'Legacy job',
                    'file' => '/app/Legacy.php',
                    'line' => 5,
                ],
                'occurred_at' => now()->toIso8601String(),
                // No ingested_at
            ]);
            $job->handle();
        }

        $this->assertDatabaseCount('error_events', 12);
        $this->assertEquals(0, ErrorEvent::whereNotNull('ingested_at')->count());
        $this->assertDatabaseCount('incidents', 0);
        $this->assertEquals(12, ErrorIssue::firstOrFail()->occurrences_count);
    }

    public function test_nine_events_create_no_incident_and_ten_events_create_one_warning_incident(): void
    {
        for ($i = 1; $i <= 9; $i++) {
            $this->dispatchAndProcessError('SpikeException', '/app/Spike.php', 42, now());
        }

        $this->assertDatabaseCount('incidents', 0);
        $this->assertEquals(9, ErrorIssue::firstOrFail()->occurrences_count);

        // 10th event crosses threshold
        $this->dispatchAndProcessError('SpikeException', '/app/Spike.php', 42, now());

        $this->assertDatabaseCount('incidents', 1);
        $incident = Incident::firstOrFail();
        $this->assertEquals(Incident::SEVERITY_WARNING, $incident->severity);
        $this->assertEquals(Incident::STATUS_OPEN, $incident->status);
        $this->assertEquals(10, ErrorIssue::firstOrFail()->occurrences_count);
    }

    public function test_duplicate_jobs_and_out_of_order_events_are_handled_correctly(): void
    {
        $now = now();
        $sharedEventId = (string) Str::ulid();

        // Process same event_id twice
        $this->dispatchAndProcessError('OrderException', '/app/Order.php', 10, $now->copy()->subSeconds(30), $sharedEventId);
        $this->dispatchAndProcessError('OrderException', '/app/Order.php', 10, $now->copy()->subSeconds(30), $sharedEventId);

        $this->assertDatabaseCount('error_events', 1);
        $this->assertEquals(1, ErrorIssue::firstOrFail()->occurrences_count);

        // Out-of-order ingestion timestamps within 60s window
        $offsets = [45, 5, 40, 10, 35, 15, 25, 20, 2];
        foreach ($offsets as $offset) {
            $this->dispatchAndProcessError('OrderException', '/app/Order.php', 10, $now->copy()->subSeconds($offset));
        }

        $this->assertDatabaseCount('error_events', 10);
        $this->assertDatabaseCount('incidents', 1);
    }

    public function test_historical_backlog_does_not_create_false_current_spike(): void
    {
        $oldIngestedAt = now()->subMinutes(5);

        for ($i = 0; $i < 12; $i++) {
            $this->dispatchAndProcessError('BacklogException', '/app/Backlog.php', 99, $oldIngestedAt->copy()->addSeconds($i));
        }

        $this->assertDatabaseCount('error_events', 12);
        $this->assertDatabaseCount('incidents', 0);
    }

    public function test_manual_resolution_requires_ten_new_eligible_events_after_cutoff(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->dispatchAndProcessError('ResolveSpikeException', '/app/Resolve.php', 12, now());
        }

        $incident = Incident::firstOrFail();
        (new IncidentLifecycleService())->resolve($incident, $this->user);

        $this->travel(1)->seconds();

        // 9 fresh events after resolution -> no new incident
        for ($i = 0; $i < 9; $i++) {
            $this->dispatchAndProcessError('ResolveSpikeException', '/app/Resolve.php', 12, now());
        }
        $this->assertDatabaseCount('incidents', 1);

        // 10th fresh event -> opens 2nd incident
        $this->dispatchAndProcessError('ResolveSpikeException', '/app/Resolve.php', 12, now());
        $this->assertDatabaseCount('incidents', 2);
    }

    public function test_existing_error_event_serialization_remains_compatible(): void
    {
        $this->dispatchAndProcessError('ViewException', '/app/View.php', 7, now());
        $issue = ErrorIssue::firstOrFail();

        $this->actingAs($this->user)
            ->get("/projects/{$this->project->id}/errors/{$issue->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Errors/Show', false)
                ->has('events', 1)
                ->missing('events.0.ingested_at')
            );
    }

    public function test_transaction_rolls_back_if_correlation_service_throws(): void
    {
        $failingCorrelation = $this->createMock(IncidentCorrelationService::class);
        $failingCorrelation->expects($this->once())
            ->method('handleExceptionSpike')
            ->willThrowException(new RuntimeException('Correlation failure'));

        $job = new ProcessIngestedErrorJob($this->project->id, [
            'event_id' => (string) Str::ulid(),
            'exception' => [
                'class' => 'RollbackException',
                'message' => 'Boom',
                'file' => '/app/Boom.php',
                'line' => 1,
            ],
            'ingested_at' => now()->toIso8601String(),
        ]);

        try {
            $job->handle($failingCorrelation);
            $this->fail('Expected RuntimeException');
        } catch (RuntimeException) {
            // Expected
        }

        $this->assertDatabaseCount('error_issues', 0);
        $this->assertDatabaseCount('error_events', 0);
        $this->assertDatabaseCount('incidents', 0);
    }

    public function test_rolling_window_boundary_and_client_occurred_at_independence(): void
    {
        $now = now();

        // 9 events inside 60s window + 1 event at 61s ago (outside window)
        // Even with client occurred_at set to 2020-01-01, server ingested_at governs spike detection
        $this->dispatchAndProcessErrorWithOccurredAt('BoundaryException', '/app/B.php', 1, $now->copy()->subSeconds(61), $now);
        for ($i = 0; $i < 9; $i++) {
            $this->dispatchAndProcessErrorWithOccurredAt(
                'BoundaryException',
                '/app/B.php',
                1,
                $now->copy()->subSeconds($i * 5),
                \Carbon\Carbon::parse('2020-01-01T00:00:00Z')
            );
        }

        // Wait: ProcessIngestedErrorJob uses now() as referenceTime when called via handle(),
        // so let's verify exact 60s boundary against now()
        $this->assertDatabaseCount('incidents', 0);

        // 10th event inside window -> crosses threshold
        $this->dispatchAndProcessErrorWithOccurredAt('BoundaryException', '/app/B.php', 1, $now->copy()->subSeconds(59), \Carbon\Carbon::parse('2020-01-01T00:00:00Z'));
        $this->assertDatabaseCount('incidents', 1);
    }

    public function test_concurrent_duplicate_event_id_conflict_exits_idempotently_without_double_counting(): void
    {
        $eventId = (string) Str::ulid();
        $this->dispatchAndProcessError('ConcurrentException', '/app/C.php', 5, now(), $eventId);

        $issue = ErrorIssue::firstOrFail();
        $this->assertEquals(1, $issue->occurrences_count);

        // Simulate a concurrent worker that bypassed the pre-transaction exists() check
        // and hits UniqueConstraintViolationException inside DB::transaction()
        $mockCorrelation = $this->createMock(IncidentCorrelationService::class);
        $mockCorrelation->expects($this->once())
            ->method('handleExceptionSpike')
            ->willThrowException(new \Illuminate\Database\UniqueConstraintViolationException(
                'sqlite',
                'insert into error_events',
                [],
                new \Exception('UNIQUE constraint failed')
            ));

        $job = new ProcessIngestedErrorJob($this->project->id, [
            'event_id' => (string) Str::ulid(), // Different event_id -> NOT already persisted!
            'exception' => [
                'class' => 'ConcurrentException',
                'message' => 'Error message',
                'file' => '/app/C.php',
                'line' => 5,
            ],
            'ingested_at' => now()->toIso8601String(),
        ]);

        // Unrelated UniqueConstraintViolationException when event_id is NOT persisted MUST NOT be swallowed
        try {
            $job->handle($mockCorrelation);
            $this->fail('Expected UniqueConstraintViolationException to be rethrown');
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            // Expected: transaction rolled back, occurrences_count still 1
        }

        $this->assertEquals(1, $issue->fresh()->occurrences_count);
    }

    protected function dispatchAndProcessErrorWithOccurredAt(
        string $class,
        string $file,
        int $line,
        \Carbon\Carbon $ingestedAt,
        \Carbon\Carbon $occurredAt,
        ?string $eventId = null
    ): void {
        $job = new ProcessIngestedErrorJob($this->project->id, [
            'event_id' => $eventId ?? (string) Str::ulid(),
            'exception' => [
                'class' => $class,
                'message' => 'Error message',
                'file' => $file,
                'line' => $line,
            ],
            'occurred_at' => $occurredAt->toIso8601String(),
            'ingested_at' => $ingestedAt->toIso8601String(),
        ]);
        $job->handle();
    }

    protected function dispatchAndProcessError(
        string $class,
        string $file,
        int $line,
        \Carbon\Carbon $ingestedAt,
        ?string $eventId = null
    ): void {
        $job = new ProcessIngestedErrorJob($this->project->id, [
            'event_id' => $eventId ?? (string) Str::ulid(),
            'exception' => [
                'class' => $class,
                'message' => 'Error message',
                'file' => $file,
                'line' => $line,
            ],
            'ingested_at' => $ingestedAt->toIso8601String(),
        ]);
        $job->handle();
    }
}
