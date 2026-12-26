<?php

namespace App\Jobs;

use App\Events\Realtime\ErrorTrackingUpdated;
use App\Models\ErrorEvent;
use App\Models\ErrorIssue;
use App\Models\Project;
use App\Services\Incidents\IncidentCorrelationService;
use App\Services\Realtime\RealtimeBroadcaster;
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
    public function handle(?IncidentCorrelationService $correlationService = null): void
    {
        $correlationService ??= app(IncidentCorrelationService::class);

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

        // Trusted server-side ingestion timestamp (null for legacy queued jobs)
        $ingestedAt = isset($this->payload['ingested_at']) && is_string($this->payload['ingested_at'])
            ? Carbon::parse($this->payload['ingested_at'])
            : null;

        // Deterministic fingerprint
        $fingerprint = hash('sha256', $this->projectId . '|' . $exceptionClass . '|' . ($file ?? '') . '|' . ($line ?? 0));

        try {
            DB::transaction(function () use (
                $project,
                $correlationService,
                $fingerprint,
                $exceptionClass,
                $message,
                $file,
                $line,
                $occurredAt,
                $ingestedAt,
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
                    'ingested_at' => $ingestedAt,
                ]);

                // Evaluate rolling 60-second spike window only when trusted server ingested_at is present
                if ($ingestedAt !== null) {
                    $correlationService->handleExceptionSpike($project, $issue, now());
                }

                // After-commit realtime invalidation (urgent only for new/reopened issues; routine preserves 45s cache)
                $isUrgent = $issue->wasRecentlyCreated || $issue->wasChanged('status');
                app(RealtimeBroadcaster::class)->broadcastProjectChange(
                    ownerUserId: (int) $project->user_id,
                    projectId: (string) $project->id,
                    isUrgentDashboardChange: $isUrgent,
                    projectEvent: new ErrorTrackingUpdated(
                        projectId: (string) $project->id,
                        issueId: (string) $issue->id,
                        action: 'event_ingested',
                    )
                );
            }, 3);
        } catch (UniqueConstraintViolationException $e) {
            // Transaction rolled back cleanly; if this event_id was persisted by a concurrent worker, exit idempotently
            if (ErrorEvent::where('id', $eventId)->exists()) {
                return;
            }

            throw $e;
        }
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
        // Non-locking lookup avoids InnoDB missing-row gap locks on (project_id, fingerprint)
        // that cause insert-intention deadlocks when multiple workers create the same issue.
        $existingId = ErrorIssue::where('project_id', $projectId)
            ->where('fingerprint', $fingerprint)
            ->value('id');

        if ($existingId !== null) {
            $issue = ErrorIssue::where('id', $existingId)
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
        }

        try {
            // Insert directly without a prior missing-row FOR UPDATE gap lock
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
            // Another concurrent worker won the insert race; lock the existing winning row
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
