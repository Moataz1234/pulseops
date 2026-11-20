<?php

namespace Tests\Feature\Ingestion;

use App\Jobs\ProcessIngestedErrorJob;
use App\Models\ErrorEvent;
use App\Models\ErrorIssue;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProcessIngestedErrorJobTest extends TestCase
{
    use RefreshDatabase;

    protected Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $this->project = Project::create([
            'user_id' => $user->id,
            'name' => 'Worker Test Project',
            'slug' => 'worker-test-project',
            'api_key_hash' => hash('sha256', 'plx_live_dummykey'),
            'api_key_prefix' => 'plx_live_',
        ]);
    }

    public function test_job_creates_error_issue_and_error_event(): void
    {
        $eventId = (string) Str::ulid();

        $payload = [
            'event_id' => $eventId,
            'exception' => [
                'class' => 'DivisionByZeroError',
                'message' => 'Division by zero occurred',
                'file' => '/var/www/app/Calculator.php',
                'line' => 105,
                'stack_trace' => [
                    ['file' => '/var/www/app/Index.php', 'line' => 12],
                ],
            ],
            'environment' => 'staging',
            'occurred_at' => now()->toIso8601String(),
        ];

        (new ProcessIngestedErrorJob((string) $this->project->id, $payload))->handle();

        $this->assertDatabaseCount('error_issues', 1);
        $this->assertDatabaseCount('error_events', 1);

        $issue = ErrorIssue::firstOrFail();
        $this->assertEquals((string) $this->project->id, (string) $issue->project_id);
        $this->assertEquals('DivisionByZeroError', $issue->exception_class);
        $this->assertEquals('Division by zero occurred', $issue->message);
        $this->assertEquals('/var/www/app/Calculator.php', $issue->file);
        $this->assertEquals(105, $issue->line);
        $this->assertEquals('unresolved', $issue->status);
        $this->assertEquals(1, $issue->occurrences_count);

        $event = ErrorEvent::firstOrFail();
        $this->assertEquals($eventId, (string) $event->id);
        $this->assertEquals((string) $issue->id, (string) $event->error_issue_id);
        $this->assertEquals('staging', $event->environment);
    }

    public function test_duplicate_error_groups_into_same_issue_and_increments_count(): void
    {
        $errorPayload = [
            'exception' => [
                'class' => 'InvalidArgumentException',
                'message' => 'Invalid ID passed',
                'file' => '/app/Services/OrderService.php',
                'line' => 50,
            ],
            'environment' => 'production',
        ];

        // First occurrence
        $payload1 = array_merge($errorPayload, ['event_id' => (string) Str::ulid()]);
        (new ProcessIngestedErrorJob((string) $this->project->id, $payload1))->handle();

        // Second occurrence
        $payload2 = array_merge($errorPayload, ['event_id' => (string) Str::ulid()]);
        (new ProcessIngestedErrorJob((string) $this->project->id, $payload2))->handle();

        // Third occurrence
        $payload3 = array_merge($errorPayload, ['event_id' => (string) Str::ulid()]);
        (new ProcessIngestedErrorJob((string) $this->project->id, $payload3))->handle();

        // Must group into 1 issue with 3 occurrences, and 3 events
        $this->assertDatabaseCount('error_issues', 1);
        $this->assertDatabaseCount('error_events', 3);

        $issue = ErrorIssue::firstOrFail();
        $this->assertEquals(3, $issue->occurrences_count);
    }

    public function test_resolved_issue_is_reopened_to_unresolved_on_recurrence(): void
    {
        $errorPayload = [
            'exception' => [
                'class' => 'QueryException',
                'message' => 'Connection timeout',
                'file' => '/app/DB.php',
                'line' => 22,
            ],
        ];

        // 1. Initial occurrence
        $payload1 = array_merge($errorPayload, ['event_id' => (string) Str::ulid()]);
        (new ProcessIngestedErrorJob((string) $this->project->id, $payload1))->handle();

        $issue = ErrorIssue::firstOrFail();
        $this->assertEquals('unresolved', $issue->status);

        // 2. Mark as resolved
        $issue->update(['status' => 'resolved']);
        $this->assertEquals('resolved', $issue->fresh()->status);

        // 3. New occurrence arrives
        $payload2 = array_merge($errorPayload, ['event_id' => (string) Str::ulid()]);
        (new ProcessIngestedErrorJob((string) $this->project->id, $payload2))->handle();

        // Status must automatically transition back to 'unresolved'
        $this->assertEquals('unresolved', $issue->fresh()->status);
        $this->assertEquals(2, $issue->fresh()->occurrences_count);
    }

    public function test_ignored_issue_status_is_preserved_on_recurrence(): void
    {
        $errorPayload = [
            'exception' => [
                'class' => 'Notice',
                'message' => 'Undefined array key',
                'file' => '/app/Views.php',
                'line' => 14,
            ],
        ];

        // 1. Initial occurrence
        $payload1 = array_merge($errorPayload, ['event_id' => (string) Str::ulid()]);
        (new ProcessIngestedErrorJob((string) $this->project->id, $payload1))->handle();

        $issue = ErrorIssue::firstOrFail();
        $issue->update(['status' => 'ignored']);

        // 2. Recurrence
        $payload2 = array_merge($errorPayload, ['event_id' => (string) Str::ulid()]);
        (new ProcessIngestedErrorJob((string) $this->project->id, $payload2))->handle();

        // Status must remain 'ignored'
        $this->assertEquals('ignored', $issue->fresh()->status);
        $this->assertEquals(2, $issue->fresh()->occurrences_count);
    }

    public function test_job_is_idempotent_on_retry_with_same_event_id(): void
    {
        $eventId = (string) Str::ulid();

        $payload = [
            'event_id' => $eventId,
            'exception' => [
                'class' => 'RetryException',
                'message' => 'Idempotency verification',
                'file' => '/app/Retry.php',
                'line' => 77,
            ],
            'environment' => 'production',
        ];

        $job = new ProcessIngestedErrorJob((string) $this->project->id, $payload);

        // First attempt succeeds
        $job->handle();

        $this->assertDatabaseCount('error_issues', 1);
        $this->assertDatabaseCount('error_events', 1);
        $this->assertEquals(1, ErrorIssue::first()->occurrences_count);

        // Simulated job retry with the exact same payload
        $job->handle();

        // Must not duplicate event or re-increment occurrences count
        $this->assertDatabaseCount('error_issues', 1);
        $this->assertDatabaseCount('error_events', 1);
        $this->assertEquals(1, ErrorIssue::first()->occurrences_count);
    }

    public function test_cross_project_isolation_creates_distinct_issues(): void
    {
        $user = User::factory()->create();
        $otherProject = Project::create([
            'user_id' => $user->id,
            'name' => 'Second Project',
            'slug' => 'second-project',
            'api_key_hash' => hash('sha256', 'key2'),
            'api_key_prefix' => 'plx_live_',
        ]);

        $identicalError = [
            'exception' => [
                'class' => 'CommonException',
                'message' => 'Shared code error',
                'file' => '/shared/lib.php',
                'line' => 99,
            ],
        ];

        // Ingest into Project 1
        $payload1 = array_merge($identicalError, ['event_id' => (string) Str::ulid()]);
        (new ProcessIngestedErrorJob((string) $this->project->id, $payload1))->handle();

        // Ingest into Project 2
        $payload2 = array_merge($identicalError, ['event_id' => (string) Str::ulid()]);
        (new ProcessIngestedErrorJob((string) $otherProject->id, $payload2))->handle();

        // Must create 2 distinct ErrorIssue records (one per project)
        $this->assertDatabaseCount('error_issues', 2);
        $this->assertEquals(1, ErrorIssue::where('project_id', $this->project->id)->count());
        $this->assertEquals(1, ErrorIssue::where('project_id', $otherProject->id)->count());
    }
}
