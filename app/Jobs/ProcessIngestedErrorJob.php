<?php

namespace App\Jobs;

use App\Models\ErrorEvent;
use App\Models\ErrorIssue;
use App\Models\Project;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ProcessIngestedErrorJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * The number of times the job may be attempted.
     */
    public int $tries = 3;

    /**
     * The number of seconds to wait before retrying the job.
     *
     * @var array<int, int>
     */
    public array $backoff = [5, 15, 60];

    /**
     * Create a new job instance.
     *
     * @param  string  $projectId
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public string $projectId,
        public array $payload
    ) {}

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $project = Project::find($this->projectId);
        if (! $project) {
            return;
        }

        $eventId = (string) ($this->payload['event_id'] ?? Str::ulid());

        // Idempotency check: if this event was already persisted in a previous attempt, do not duplicate
        if (ErrorEvent::where('id', $eventId)->exists()) {
            return;
        }

        $exception = $this->payload['exception'] ?? [];
        $exceptionClass = (string) ($exception['class'] ?? 'Exception');
        $message = (string) ($exception['message'] ?? 'Unknown error');
        $file = isset($exception['file']) ? (string) $exception['file'] : null;
        $line = isset($exception['line']) ? (int) $exception['line'] : null;
        $stackTrace = (array) ($exception['stack_trace'] ?? []);

        $requestData = $this->payload['request'] ?? null;
        $userContext = $this->payload['user'] ?? null;
        $environment = (string) ($this->payload['environment'] ?? 'production');

        $occurredAt = isset($this->payload['occurred_at'])
            ? Carbon::parse($this->payload['occurred_at'])
            : now();

        // Deterministic fingerprint
        $fingerprint = hash('sha256', $this->projectId . '|' . $exceptionClass . '|' . ($file ?? '') . '|' . ($line ?? 0));

        DB::transaction(function () use (
            $project,
            $fingerprint,
            $exceptionClass,
            $message,
            $file,
            $line,
            $occurredAt,
            $eventId,
            $stackTrace,
            $requestData,
            $userContext,
            $environment
        ) {
            $issue = $this->findOrUpsertIssue(
                $project->id,
                $fingerprint,
                $exceptionClass,
                $message,
                $file,
                $line,
                $occurredAt
            );

            ErrorEvent::create([
                'id' => $eventId,
                'error_issue_id' => $issue->id,
                'stack_trace' => $stackTrace,
                'request_data' => $requestData,
                'user_context' => $userContext,
                'environment' => $environment,
                'occurred_at' => $occurredAt,
            ]);
        });
    }

    /**
     * Atomically find or upsert the ErrorIssue, handling concurrency races safely.
     */
    protected function findOrUpsertIssue(
        string $projectId,
        string $fingerprint,
        string $exceptionClass,
        string $message,
        ?string $file,
        ?int $line,
        Carbon $occurredAt
    ): ErrorIssue {
        try {
            // First attempt to find existing issue with a shared/update lock
            $issue = ErrorIssue::where('project_id', $projectId)
                ->where('fingerprint', $fingerprint)
                ->lockForUpdate()
                ->first();

            if ($issue) {
                $issue->occurrences_count += 1;
                $issue->last_seen_at = $occurredAt;

                // Reopen resolved issues on recurrence, preserve ignored
                if ($issue->status === 'resolved') {
                    $issue->status = 'unresolved';
                }

                $issue->save();

                return $issue;
            }

            // Create new issue if not found
            return ErrorIssue::create([
                'project_id' => $projectId,
                'fingerprint' => $fingerprint,
                'exception_class' => $exceptionClass,
                'message' => $message,
                'file' => $file,
                'line' => $line,
                'status' => 'unresolved',
                'occurrences_count' => 1,
                'first_seen_at' => $occurredAt,
                'last_seen_at' => $occurredAt,
            ]);
        } catch (UniqueConstraintViolationException) {
            // In case of concurrent race condition, recover gracefully by querying the winning record
            $issue = ErrorIssue::where('project_id', $projectId)
                ->where('fingerprint', $fingerprint)
                ->lockForUpdate()
                ->firstOrFail();

            $issue->occurrences_count += 1;
            $issue->last_seen_at = $occurredAt;

            if ($issue->status === 'resolved') {
                $issue->status = 'unresolved';
            }

            $issue->save();

            return $issue;
        }
    }
}
