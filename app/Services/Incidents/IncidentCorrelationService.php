<?php

namespace App\Services\Incidents;

use App\Events\Realtime\IncidentUpdated;
use App\Models\ErrorEvent;
use App\Models\ErrorIssue;
use App\Models\Incident;
use App\Models\IncidentSource;
use App\Models\IncidentTimelineEvent;
use App\Models\Monitor;
use App\Models\NotificationDelivery;
use App\Models\Project;
use App\Services\Notifications\NotificationDispatcherService;
use App\Services\Realtime\RealtimeBroadcaster;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class IncidentCorrelationService
{
    public const MONITOR_REOPEN_COOLDOWN_MINUTES = 5;
    public const ERROR_SPIKE_THRESHOLD = 10;
    public const ERROR_SPIKE_WINDOW_SECONDS = 60;

    /**
     * Handle a monitor transitioning into or reporting a down state.
     *
     * Deterministic lock order: Monitor -> Incident -> IncidentSource.
     */
    public function handleMonitorDown(
        Project $project,
        Monitor $monitor,
        ?string $checkIdentifier = null,
        ?string $errorMessage = null,
        ?int $statusCode = null,
        ?Carbon $occurredAt = null
    ): Incident {
        if ((string) $monitor->project_id !== (string) $project->id) {
            throw new InvalidArgumentException('Cross-project monitor rejected.');
        }

        $occurredAt = $occurredAt ? $occurredAt->copy() : now();
        $dedupKey = $this->buildDedupKey(IncidentSource::TYPE_MONITOR, (string) $monitor->id);

        return DB::transaction(function () use (
            $project,
            $monitor,
            $checkIdentifier,
            $errorMessage,
            $statusCode,
            $occurredAt,
            $dedupKey
        ) {
            // 1. Lock source row first
            $lockedMonitor = Monitor::where('id', $monitor->id)
                ->lockForUpdate()
                ->firstOrFail();

            // 2. Check for an active incident via PK lock to avoid secondary-index lock inversion
            $active = $this->lockActiveIncidentByDedupKey($dedupKey, (string) $project->id);

            if ($active) {
                $this->touchActiveSource($active, IncidentSource::TYPE_MONITOR, (string) $lockedMonitor->id, $occurredAt);

                if ($checkIdentifier !== null) {
                    $this->appendIdempotentTimelineEvent(
                        $active,
                        IncidentTimelineEvent::TYPE_MONITOR_DOWN,
                        $this->formatMonitorDownDescription($lockedMonitor, $statusCode, $errorMessage),
                        "monitor_down:{$lockedMonitor->id}:{$checkIdentifier}",
                        [
                            'monitor_id' => (string) $lockedMonitor->id,
                            'status_code' => $statusCode,
                            'error_message' => $errorMessage,
                        ],
                        $occurredAt
                    );
                }

                return $active->fresh();
            }

            // 3. Check 5-minute cooldown for reopening an auto-resolved monitor incident
            $latestResolved = Incident::where('project_id', $project->id)
                ->where('status', Incident::STATUS_RESOLVED)
                ->whereHas('sources', function ($query) use ($lockedMonitor) {
                    $query->where('source_type', IncidentSource::TYPE_MONITOR)
                        ->where('source_id', (string) $lockedMonitor->id);
                })
                ->orderByDesc('resolved_at')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            $cooldownCutoff = $occurredAt->copy()->subMinutes(self::MONITOR_REOPEN_COOLDOWN_MINUTES);

            if (
                $latestResolved
                && $latestResolved->resolution_type === Incident::RESOLUTION_AUTO
                && $latestResolved->resolved_at !== null
                && $latestResolved->resolved_at->greaterThanOrEqualTo($cooldownCutoff)
            ) {
                return $this->reopenMonitorIncident(
                    $latestResolved,
                    $lockedMonitor,
                    $dedupKey,
                    $checkIdentifier,
                    $statusCode,
                    $errorMessage,
                    $occurredAt
                );
            }

            // 4. Create new critical incident (protected by unique dedup_key)
            return $this->createMonitorIncidentWithDedupFallback(
                $project,
                $lockedMonitor,
                $dedupKey,
                $checkIdentifier,
                $statusCode,
                $errorMessage,
                $occurredAt
            );
        }, 3);
    }

    /**
     * Update an already-active monitor incident when a monitor remains continuously down,
     * without creating a new incident if the previous one was manually resolved.
     */
    public function handleMonitorStillDown(
        Project $project,
        Monitor $monitor,
        ?Carbon $occurredAt = null
    ): ?Incident {
        if ((string) $monitor->project_id !== (string) $project->id) {
            throw new InvalidArgumentException('Cross-project monitor rejected.');
        }

        $occurredAt = $occurredAt ? $occurredAt->copy() : now();
        $dedupKey = $this->buildDedupKey(IncidentSource::TYPE_MONITOR, (string) $monitor->id);

        return DB::transaction(function () use ($project, $monitor, $occurredAt, $dedupKey) {
            $lockedMonitor = Monitor::where('id', $monitor->id)
                ->lockForUpdate()
                ->firstOrFail();

            $active = $this->lockActiveIncidentByDedupKey($dedupKey, (string) $project->id);

            if (! $active) {
                return null;
            }

            $this->touchActiveSource($active, IncidentSource::TYPE_MONITOR, (string) $lockedMonitor->id, $occurredAt);

            return $active->fresh();
        }, 3);
    }

    /**
     * Handle a monitor recovering to healthy.
     *
     * Marks the monitor source recovered and auto-resolves the incident only
     * when no active sources remain.
     */
    public function handleMonitorRecovered(
        Project $project,
        Monitor $monitor,
        ?string $checkIdentifier = null,
        ?Carbon $occurredAt = null
    ): ?Incident {
        if ((string) $monitor->project_id !== (string) $project->id) {
            throw new InvalidArgumentException('Cross-project monitor rejected.');
        }

        $occurredAt = $occurredAt ? $occurredAt->copy() : now();

        return DB::transaction(function () use ($project, $monitor, $checkIdentifier, $occurredAt) {
            $lockedMonitor = Monitor::where('id', $monitor->id)
                ->lockForUpdate()
                ->firstOrFail();

            $activeSource = IncidentSource::where('source_type', IncidentSource::TYPE_MONITOR)
                ->where('source_id', (string) $lockedMonitor->id)
                ->where('status', IncidentSource::STATUS_ACTIVE)
                ->lockForUpdate()
                ->first();

            if (! $activeSource) {
                return null;
            }

            $incident = Incident::where('id', $activeSource->incident_id)
                ->where('project_id', $project->id)
                ->lockForUpdate()
                ->first();

            if (! $incident || ! $incident->isActive()) {
                return null;
            }

            $activeSource->update([
                'status' => IncidentSource::STATUS_RECOVERED,
                'recovered_at' => $occurredAt,
                'last_event_at' => $occurredAt,
            ]);

            $this->appendIdempotentTimelineEvent(
                $incident,
                IncidentTimelineEvent::TYPE_MONITOR_RECOVERED,
                "Monitor [{$lockedMonitor->name}] recovered and is responding normally.",
                $checkIdentifier ? "monitor_recovered:{$lockedMonitor->id}:{$checkIdentifier}" : null,
                [
                    'monitor_id' => (string) $lockedMonitor->id,
                ],
                $occurredAt
            );

            $remainingActive = IncidentSource::where('incident_id', $incident->id)
                ->where('status', IncidentSource::STATUS_ACTIVE)
                ->exists();

            if (! $remainingActive) {
                $incident->update([
                    'status' => Incident::STATUS_RESOLVED,
                    'resolution_type' => Incident::RESOLUTION_AUTO,
                    'resolved_at' => $occurredAt,
                    'dedup_key' => null,
                ]);

                $resolvedEvent = $this->appendIdempotentTimelineEvent(
                    $incident,
                    IncidentTimelineEvent::TYPE_RESOLVED,
                    'Incident automatically resolved after all affected sources recovered.',
                    $checkIdentifier ? "auto_resolved:{$incident->id}:{$checkIdentifier}" : null,
                    [
                        'resolution_type' => Incident::RESOLUTION_AUTO,
                    ],
                    $occurredAt
                );

                if ($resolvedEvent) {
                    app(NotificationDispatcherService::class)->enqueueForTransition(
                        $project,
                        $incident,
                        $resolvedEvent,
                        NotificationDelivery::EVENT_RESOLVED
                    );
                }

                app(RealtimeBroadcaster::class)->broadcastProjectChange(
                    ownerUserId: (int) $project->user_id,
                    projectId: (string) $project->id,
                    isUrgentDashboardChange: true,
                    projectEvent: new IncidentUpdated(
                        projectId: (string) $project->id,
                        incidentId: (string) $incident->id,
                        action: 'auto_resolved',
                        status: Incident::STATUS_RESOLVED,
                        severity: (string) $incident->severity,
                    )
                );
            } else {
                app(RealtimeBroadcaster::class)->dispatchAfterCommit(new IncidentUpdated(
                    projectId: (string) $project->id,
                    incidentId: (string) $incident->id,
                    action: 'source_recovered',
                    status: (string) $incident->status,
                    severity: (string) $incident->severity,
                ));
            }

            return $incident->fresh();
        }, 3);
    }

    /**
     * Evaluate and handle an error spike for a given ErrorIssue.
     *
     * Uses strictly server-side ingested_at timestamps within the rolling window.
     */
    public function handleExceptionSpike(
        Project $project,
        ErrorIssue $issue,
        ?Carbon $referenceTime = null,
        int $threshold = self::ERROR_SPIKE_THRESHOLD,
        int $windowSeconds = self::ERROR_SPIKE_WINDOW_SECONDS
    ): ?Incident {
        if ((string) $issue->project_id !== (string) $project->id) {
            throw new InvalidArgumentException('Cross-project error issue rejected.');
        }

        $referenceTime = $referenceTime ? $referenceTime->copy() : now();
        $dedupKey = $this->buildDedupKey(IncidentSource::TYPE_ERROR_ISSUE, (string) $issue->id);

        return DB::transaction(function () use (
            $project,
            $issue,
            $referenceTime,
            $threshold,
            $windowSeconds,
            $dedupKey
        ) {
            // 1. Lock ErrorIssue row first
            $lockedIssue = ErrorIssue::where('id', $issue->id)
                ->lockForUpdate()
                ->firstOrFail();

            // 2. If an active incident already exists, acquire PK lock and revalidate state
            $active = $this->lockActiveIncidentByDedupKey($dedupKey, (string) $project->id);

            if ($active) {
                $this->touchActiveSource($active, IncidentSource::TYPE_ERROR_ISSUE, (string) $lockedIssue->id, $referenceTime);
                return $active->fresh();
            }

            // 3. Exclude events prior to the most recent manual resolution (current read avoids stale REPEATABLE READ snapshot)
            $lastManualResolution = Incident::where('project_id', $project->id)
                ->where('status', Incident::STATUS_RESOLVED)
                ->where('resolution_type', Incident::RESOLUTION_MANUAL)
                ->whereHas('sources', function ($query) use ($lockedIssue) {
                    $query->where('source_type', IncidentSource::TYPE_ERROR_ISSUE)
                        ->where('source_id', (string) $lockedIssue->id);
                })
                ->orderByDesc('resolved_at')
                ->orderByDesc('id')
                ->sharedLock()
                ->first();

            $windowStart = $referenceTime->copy()->subSeconds($windowSeconds);

            $countQuery = ErrorEvent::where('error_issue_id', $lockedIssue->id)
                ->whereNotNull('ingested_at')
                ->where('ingested_at', '>=', $windowStart)
                ->where('ingested_at', '<=', $referenceTime);

            if ($lastManualResolution?->resolved_at !== null) {
                $countQuery->where('ingested_at', '>', $lastManualResolution->resolved_at);
            }

            // Current read ensures concurrent committed ErrorEvents for this issue are visible under InnoDB REPEATABLE READ
            $eligibleCount = (int) $countQuery->sharedLock()->distinct('id')->count('id');

            if ($eligibleCount < $threshold) {
                return null;
            }

            return $this->createExceptionSpikeIncidentWithDedupFallback(
                $project,
                $lockedIssue,
                $dedupKey,
                $eligibleCount,
                $windowSeconds,
                $referenceTime
            );
        }, 3);
    }

    /**
     * Resolve an active incident ID without locking the secondary dedup_key index,
     * then lock by PRIMARY KEY (matching IncidentLifecycleService lock order) and
     * revalidate identity, project scope, dedup_key, and active lifecycle status.
     */
    protected function lockActiveIncidentByDedupKey(string $dedupKey, string $projectId): ?Incident
    {
        $activeId = Incident::where('dedup_key', $dedupKey)->value('id');

        if ($activeId === null) {
            return null;
        }

        $locked = Incident::where('id', $activeId)
            ->where('project_id', $projectId)
            ->lockForUpdate()
            ->first();

        if (! $locked || $locked->dedup_key !== $dedupKey || ! $locked->isActive()) {
            return null;
        }

        return $locked;
    }

    /**
     * Build a deterministic source-scoped deduplication key.
     */
    public function buildDedupKey(string $sourceType, string $sourceId): string
    {
        if (! in_array($sourceType, IncidentSource::ALLOWED_TYPES, true)) {
            throw new InvalidArgumentException("Unsupported incident source type [{$sourceType}].");
        }

        return "{$sourceType}:{$sourceId}";
    }

    /**
     * Reopen an eligible auto-resolved monitor incident within cooldown.
     */
    protected function reopenMonitorIncident(
        Incident $incident,
        Monitor $monitor,
        string $dedupKey,
        ?string $checkIdentifier,
        ?int $statusCode,
        ?string $errorMessage,
        Carbon $occurredAt
    ): Incident {
        try {
            $incident->update([
                'status' => Incident::STATUS_OPEN,
                'dedup_key' => $dedupKey,
                'resolution_type' => null,
                'acknowledged_at' => null,
                'acknowledged_by_user_id' => null,
                'resolved_at' => null,
                'resolved_by_user_id' => null,
            ]);
        } catch (UniqueConstraintViolationException) {
            $winner = Incident::where('dedup_key', $dedupKey)
                ->lockForUpdate()
                ->firstOrFail();

            $this->touchActiveSource($winner, IncidentSource::TYPE_MONITOR, (string) $monitor->id, $occurredAt);
            return $winner;
        }

        $source = IncidentSource::where('incident_id', $incident->id)
            ->where('source_type', IncidentSource::TYPE_MONITOR)
            ->where('source_id', (string) $monitor->id)
            ->lockForUpdate()
            ->first();

        if ($source) {
            $source->update([
                'status' => IncidentSource::STATUS_ACTIVE,
                'recovered_at' => null,
                'last_event_at' => $occurredAt,
            ]);
        } else {
            IncidentSource::create([
                'incident_id' => $incident->id,
                'source_type' => IncidentSource::TYPE_MONITOR,
                'source_id' => (string) $monitor->id,
                'status' => IncidentSource::STATUS_ACTIVE,
                'triggered_at' => $occurredAt,
                'last_event_at' => $occurredAt,
            ]);
        }

        $reopenedEvent = $this->appendIdempotentTimelineEvent(
            $incident,
            IncidentTimelineEvent::TYPE_REOPENED,
            "Incident reopened: Monitor [{$monitor->name}] failed again within cooldown window.",
            $checkIdentifier ? "reopened:{$monitor->id}:{$checkIdentifier}" : null,
            [
                'monitor_id' => (string) $monitor->id,
                'status_code' => $statusCode,
                'error_message' => $errorMessage,
            ],
            $occurredAt
        );

        if ($reopenedEvent && $incident->project) {
            app(NotificationDispatcherService::class)->enqueueForTransition(
                $incident->project,
                $incident,
                $reopenedEvent,
                NotificationDelivery::EVENT_REOPENED
            );

            app(RealtimeBroadcaster::class)->broadcastProjectChange(
                ownerUserId: (int) $incident->project->user_id,
                projectId: (string) $incident->project_id,
                isUrgentDashboardChange: true,
                projectEvent: new IncidentUpdated(
                    projectId: (string) $incident->project_id,
                    incidentId: (string) $incident->id,
                    action: 'reopened',
                    status: Incident::STATUS_OPEN,
                    severity: (string) $incident->severity,
                )
            );
        }

        return $incident->fresh();
    }

    /**
     * Create a critical monitor incident with unique-constraint conflict fallback.
     */
    protected function createMonitorIncidentWithDedupFallback(
        Project $project,
        Monitor $monitor,
        string $dedupKey,
        ?string $checkIdentifier,
        ?int $statusCode,
        ?string $errorMessage,
        Carbon $occurredAt
    ): Incident {
        try {
            $incident = Incident::create([
                'project_id' => $project->id,
                'dedup_key' => $dedupKey,
                'title' => "Monitor Down: {$monitor->name}",
                'severity' => Incident::SEVERITY_CRITICAL,
                'status' => Incident::STATUS_OPEN,
                'summary' => $this->formatMonitorDownDescription($monitor, $statusCode, $errorMessage),
                'started_at' => $occurredAt,
            ]);

            IncidentSource::create([
                'incident_id' => $incident->id,
                'source_type' => IncidentSource::TYPE_MONITOR,
                'source_id' => (string) $monitor->id,
                'status' => IncidentSource::STATUS_ACTIVE,
                'triggered_at' => $occurredAt,
                'last_event_at' => $occurredAt,
            ]);

            $createdEvent = $this->appendIdempotentTimelineEvent(
                $incident,
                IncidentTimelineEvent::TYPE_INCIDENT_CREATED,
                "Critical incident opened for monitor [{$monitor->name}].",
                "incident_created:{$incident->id}",
                [
                    'monitor_id' => (string) $monitor->id,
                ],
                $occurredAt
            );

            if ($createdEvent) {
                app(NotificationDispatcherService::class)->enqueueForTransition(
                    $project,
                    $incident,
                    $createdEvent,
                    NotificationDelivery::EVENT_OPENED
                );

                app(RealtimeBroadcaster::class)->broadcastProjectChange(
                    ownerUserId: (int) $project->user_id,
                    projectId: (string) $project->id,
                    isUrgentDashboardChange: true,
                    projectEvent: new IncidentUpdated(
                        projectId: (string) $project->id,
                        incidentId: (string) $incident->id,
                        action: 'opened',
                        status: Incident::STATUS_OPEN,
                        severity: (string) $incident->severity,
                    )
                );
            }

            $this->appendIdempotentTimelineEvent(
                $incident,
                IncidentTimelineEvent::TYPE_MONITOR_DOWN,
                $this->formatMonitorDownDescription($monitor, $statusCode, $errorMessage),
                $checkIdentifier ? "monitor_down:{$monitor->id}:{$checkIdentifier}" : null,
                [
                    'monitor_id' => (string) $monitor->id,
                    'status_code' => $statusCode,
                    'error_message' => $errorMessage,
                ],
                $occurredAt
            );

            return $incident->fresh();
        } catch (UniqueConstraintViolationException) {
            $winner = Incident::where('dedup_key', $dedupKey)
                ->lockForUpdate()
                ->firstOrFail();

            $this->touchActiveSource($winner, IncidentSource::TYPE_MONITOR, (string) $monitor->id, $occurredAt);
            return $winner;
        }
    }

    /**
     * Create a warning exception-spike incident with unique-constraint conflict fallback.
     */
    protected function createExceptionSpikeIncidentWithDedupFallback(
        Project $project,
        ErrorIssue $issue,
        string $dedupKey,
        int $eligibleCount,
        int $windowSeconds,
        Carbon $referenceTime
    ): Incident {
        try {
            $incident = Incident::create([
                'project_id' => $project->id,
                'dedup_key' => $dedupKey,
                'title' => "Exception Spike: {$issue->exception_class}",
                'severity' => Incident::SEVERITY_WARNING,
                'status' => Incident::STATUS_OPEN,
                'summary' => "Detected {$eligibleCount} occurrences of [{$issue->exception_class}] within {$windowSeconds} seconds.",
                'started_at' => $referenceTime,
            ]);

            IncidentSource::create([
                'incident_id' => $incident->id,
                'source_type' => IncidentSource::TYPE_ERROR_ISSUE,
                'source_id' => (string) $issue->id,
                'status' => IncidentSource::STATUS_ACTIVE,
                'triggered_at' => $referenceTime,
                'last_event_at' => $referenceTime,
            ]);

            $createdEvent = $this->appendIdempotentTimelineEvent(
                $incident,
                IncidentTimelineEvent::TYPE_INCIDENT_CREATED,
                "Warning incident opened for error spike on [{$issue->exception_class}].",
                "incident_created:{$incident->id}",
                [
                    'error_issue_id' => (string) $issue->id,
                ],
                $referenceTime
            );

            if ($createdEvent) {
                app(NotificationDispatcherService::class)->enqueueForTransition(
                    $project,
                    $incident,
                    $createdEvent,
                    NotificationDelivery::EVENT_OPENED
                );

                app(RealtimeBroadcaster::class)->broadcastProjectChange(
                    ownerUserId: (int) $project->user_id,
                    projectId: (string) $project->id,
                    isUrgentDashboardChange: true,
                    projectEvent: new IncidentUpdated(
                        projectId: (string) $project->id,
                        incidentId: (string) $incident->id,
                        action: 'opened',
                        status: Incident::STATUS_OPEN,
                        severity: (string) $incident->severity,
                    )
                );
            }

            $this->appendIdempotentTimelineEvent(
                $incident,
                IncidentTimelineEvent::TYPE_EXCEPTION_SPIKE,
                "Detected {$eligibleCount} error events within {$windowSeconds} seconds.",
                "exception_spike:{$issue->id}:{$incident->id}",
                [
                    'error_issue_id' => (string) $issue->id,
                    'occurrences_in_window' => $eligibleCount,
                    'window_seconds' => $windowSeconds,
                ],
                $referenceTime
            );

            return $incident->fresh();
        } catch (UniqueConstraintViolationException) {
            $winner = Incident::where('dedup_key', $dedupKey)
                ->lockForUpdate()
                ->firstOrFail();

            $this->touchActiveSource($winner, IncidentSource::TYPE_ERROR_ISSUE, (string) $issue->id, $referenceTime);
            return $winner;
        }
    }

    /**
     * Update last_event_at on an existing active source (or attach if missing).
     */
    protected function touchActiveSource(Incident $incident, string $sourceType, string $sourceId, Carbon $timestamp): void
    {
        $source = IncidentSource::where('incident_id', $incident->id)
            ->where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->lockForUpdate()
            ->first();

        if ($source) {
            $source->update(['last_event_at' => $timestamp]);
        } else {
            IncidentSource::create([
                'incident_id' => $incident->id,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'status' => IncidentSource::STATUS_ACTIVE,
                'triggered_at' => $timestamp,
                'last_event_at' => $timestamp,
            ]);
        }
    }

    /**
     * Append a timeline event, ignoring duplicate idempotency keys.
     */
    protected function appendIdempotentTimelineEvent(
        Incident $incident,
        string $type,
        string $description,
        ?string $idempotencyKey,
        array $metadata,
        Carbon $createdAt
    ): ?IncidentTimelineEvent {
        if ($idempotencyKey !== null) {
            $exists = IncidentTimelineEvent::where('incident_id', $incident->id)
                ->where('idempotency_key', $idempotencyKey)
                ->exists();

            if ($exists) {
                return null;
            }
        }

        try {
            return $incident->timelineEvents()->create([
                'type' => $type,
                'description' => $description,
                'metadata' => $metadata,
                'idempotency_key' => $idempotencyKey,
                'created_at' => $createdAt,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Idempotent no-op if concurrent insert won
            return null;
        }
    }

    /**
     * Build a human-readable description for a monitor down event.
     */
    protected function formatMonitorDownDescription(Monitor $monitor, ?int $statusCode, ?string $errorMessage): string
    {
        $detail = $errorMessage ?: ($statusCode !== null ? "HTTP {$statusCode}" : 'Endpoint unreachable');
        return "Monitor [{$monitor->name}] is down ({$detail}).";
    }
}
