<?php

namespace App\Services\Incidents;

use App\Events\Realtime\IncidentUpdated;
use App\Models\Incident;
use App\Models\IncidentSource;
use App\Models\IncidentTimelineEvent;
use App\Models\NotificationDelivery;
use App\Models\User;
use App\Services\Notifications\NotificationDispatcherService;
use App\Services\Realtime\RealtimeBroadcaster;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class IncidentLifecycleService
{
    /**
     * Acknowledge an open incident.
     *
     * Idempotent when already acknowledged (prevents duplicate timeline entries).
     * Rejects acknowledgement of resolved incidents.
     *
     * @throws InvalidIncidentTransitionException
     */
    public function acknowledge(Incident $incident, User $actor): Incident
    {
        return DB::transaction(function () use ($incident, $actor) {
            $locked = Incident::where('id', $incident->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status === Incident::STATUS_RESOLVED) {
                throw new InvalidIncidentTransitionException('Cannot acknowledge an already resolved incident.');
            }

            if ($locked->status === Incident::STATUS_ACKNOWLEDGED) {
                return $locked;
            }

            if ($locked->status !== Incident::STATUS_OPEN) {
                throw new InvalidIncidentTransitionException("Cannot acknowledge incident from status [{$locked->status}].");
            }

            $now = now();

            $locked->update([
                'status' => Incident::STATUS_ACKNOWLEDGED,
                'acknowledged_at' => $now,
                'acknowledged_by_user_id' => $actor->id,
            ]);

            $locked->timelineEvents()->create([
                'actor_user_id' => $actor->id,
                'type' => IncidentTimelineEvent::TYPE_ACKNOWLEDGED,
                'description' => "Incident acknowledged by {$actor->name}.",
                'metadata' => [
                    'actor_id' => $actor->id,
                ],
                'created_at' => $now,
            ]);

            if ($locked->project) {
                app(RealtimeBroadcaster::class)->broadcastProjectChange(
                    ownerUserId: (int) $locked->project->user_id,
                    projectId: (string) $locked->project_id,
                    isUrgentDashboardChange: true,
                    projectEvent: new IncidentUpdated(
                        projectId: (string) $locked->project_id,
                        incidentId: (string) $locked->id,
                        action: 'acknowledged',
                        status: Incident::STATUS_ACKNOWLEDGED,
                        severity: (string) $locked->severity,
                    )
                );
            }

            return $locked->fresh();
        }, 3);
    }

    /**
     * Manually resolve an open or acknowledged incident.
     *
     * Clears dedup_key and marks active sources as dismissed (not recovered).
     *
     * @throws InvalidIncidentTransitionException
     */
    public function resolve(Incident $incident, User $actor, ?string $note = null): Incident
    {
        return DB::transaction(function () use ($incident, $actor, $note) {
            $locked = Incident::where('id', $incident->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status === Incident::STATUS_RESOLVED) {
                throw new InvalidIncidentTransitionException('Incident is already resolved.');
            }

            if (! in_array($locked->status, [Incident::STATUS_OPEN, Incident::STATUS_ACKNOWLEDGED], true)) {
                throw new InvalidIncidentTransitionException("Cannot resolve incident from status [{$locked->status}].");
            }

            $now = now();

            // Lock active sources in deterministic order and mark them dismissed
            $activeSources = IncidentSource::where('incident_id', $locked->id)
                ->where('status', IncidentSource::STATUS_ACTIVE)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($activeSources as $source) {
                $source->update([
                    'status' => IncidentSource::STATUS_DISMISSED,
                ]);
            }

            $locked->update([
                'status' => Incident::STATUS_RESOLVED,
                'resolution_type' => Incident::RESOLUTION_MANUAL,
                'resolved_at' => $now,
                'resolved_by_user_id' => $actor->id,
                'dedup_key' => null,
            ]);

            $cleanNote = $note !== null ? trim($note) : null;

            $resolvedEvent = $locked->timelineEvents()->create([
                'actor_user_id' => $actor->id,
                'type' => IncidentTimelineEvent::TYPE_RESOLVED,
                'description' => $cleanNote
                    ? "Incident manually resolved by {$actor->name}: {$cleanNote}"
                    : "Incident manually resolved by {$actor->name}.",
                'metadata' => array_filter([
                    'resolution_type' => Incident::RESOLUTION_MANUAL,
                    'actor_id' => $actor->id,
                    'note' => $cleanNote ?: null,
                ], fn ($v) => $v !== null),
                'created_at' => $now,
            ]);

            if ($locked->project) {
                app(NotificationDispatcherService::class)->enqueueForTransition(
                    $locked->project,
                    $locked,
                    $resolvedEvent,
                    NotificationDelivery::EVENT_RESOLVED
                );

                app(RealtimeBroadcaster::class)->broadcastProjectChange(
                    ownerUserId: (int) $locked->project->user_id,
                    projectId: (string) $locked->project_id,
                    isUrgentDashboardChange: true,
                    projectEvent: new IncidentUpdated(
                        projectId: (string) $locked->project_id,
                        incidentId: (string) $locked->id,
                        action: 'manually_resolved',
                        status: Incident::STATUS_RESOLVED,
                        severity: (string) $locked->severity,
                    )
                );
            }

            return $locked->fresh();
        }, 3);
    }

    /**
     * Add a manual note to an incident's timeline.
     *
     * @throws InvalidArgumentException
     */
    public function addNote(Incident $incident, User $actor, string $note): IncidentTimelineEvent
    {
        $cleanNote = trim($note);

        if ($cleanNote === '') {
            throw new InvalidArgumentException('Timeline note cannot be empty.');
        }

        return DB::transaction(function () use ($incident, $actor, $cleanNote) {
            $locked = Incident::where('id', $incident->id)
                ->lockForUpdate()
                ->firstOrFail();

            $timelineEvent = $locked->timelineEvents()->create([
                'actor_user_id' => $actor->id,
                'type' => IncidentTimelineEvent::TYPE_MANUAL_NOTE,
                'description' => $cleanNote,
                'metadata' => [
                    'actor_id' => $actor->id,
                ],
                'created_at' => now(),
            ]);

            app(RealtimeBroadcaster::class)->dispatchAfterCommit(new IncidentUpdated(
                projectId: (string) $locked->project_id,
                incidentId: (string) $locked->id,
                action: 'note_added',
                status: (string) $locked->status,
                severity: (string) $locked->severity,
            ));

            return $timelineEvent;
        }, 3);
    }
}
