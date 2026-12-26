<?php

namespace App\Services\Notifications;

use App\Jobs\DeliverNotificationJob;
use App\Models\Incident;
use App\Models\IncidentTimelineEvent;
use App\Models\NotificationDelivery;
use App\Models\Project;
use App\Models\ProjectNotificationSetting;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Throwable;

class NotificationDispatcherService
{
    /**
     * Enqueue durable notification outbox records inside the caller's active transaction.
     * Dispatches queue jobs strictly after commit; dispatch failures are recovered by the sweeper.
     */
    public function enqueueForTransition(
        Project $project,
        Incident $incident,
        IncidentTimelineEvent $timelineEvent,
        string $eventType
    ): void {
        $settings = ProjectNotificationSetting::effectiveForProject($project);

        if (! $settings->meetsSeverityThreshold($incident->severity)) {
            return;
        }

        if (! $settings->allowsEventType($eventType)) {
            return;
        }

        $payloadSnapshot = $this->buildSanitizedPayload($project, $incident, $timelineEvent, $eventType);
        $deliveryIdsToDispatch = [];

        if ($settings->in_app_enabled) {
            $delivery = $this->createOutboxRow(
                project: $project,
                incident: $incident,
                timelineEvent: $timelineEvent,
                eventType: $eventType,
                channel: NotificationDelivery::CHANNEL_IN_APP,
                payloadSnapshot: $payloadSnapshot,
                recipientSnapshot: $project->user_id ? "user:{$project->user_id}" : null,
                webhookConfigRevision: null
            );

            if ($delivery) {
                $deliveryIdsToDispatch[] = $delivery->id;
            }
        }

        if ($settings->email_enabled) {
            $owner = $project->user;
            if ($owner && is_string($owner->email) && trim($owner->email) !== '' && $owner->hasVerifiedEmail()) {
                $delivery = $this->createOutboxRow(
                    project: $project,
                    incident: $incident,
                    timelineEvent: $timelineEvent,
                    eventType: $eventType,
                    channel: NotificationDelivery::CHANNEL_EMAIL,
                    payloadSnapshot: $payloadSnapshot,
                    recipientSnapshot: $owner->email,
                    webhookConfigRevision: null
                );

                if ($delivery) {
                    $deliveryIdsToDispatch[] = $delivery->id;
                }
            }
        }

        if (
            $settings->webhook_enabled
            && is_string($settings->webhook_url)
            && trim($settings->webhook_url) !== ''
            && is_string($settings->webhook_secret)
            && trim($settings->webhook_secret) !== ''
        ) {
            $delivery = $this->createOutboxRow(
                project: $project,
                incident: $incident,
                timelineEvent: $timelineEvent,
                eventType: $eventType,
                channel: NotificationDelivery::CHANNEL_WEBHOOK,
                payloadSnapshot: $payloadSnapshot,
                recipientSnapshot: (string) (parse_url($settings->webhook_url, PHP_URL_HOST) ?? 'webhook'),
                webhookConfigRevision: $settings->webhook_config_revision
            );

            if ($delivery) {
                $deliveryIdsToDispatch[] = $delivery->id;
            }
        }

        if (empty($deliveryIdsToDispatch)) {
            return;
        }

        DB::afterCommit(function () use ($deliveryIdsToDispatch) {
            foreach ($deliveryIdsToDispatch as $deliveryId) {
                try {
                    DeliverNotificationJob::dispatch($deliveryId);
                } catch (Throwable) {
                    // Scheduled outbox sweeper (notifications:process-pending) will recover any missed dispatches.
                }
            }
        });
    }

    /**
     * Insert a single outbox row guarded by UNIQUE(timeline_event_id, channel).
     *
     * @param  array<string, mixed>  $payloadSnapshot
     */
    protected function createOutboxRow(
        Project $project,
        Incident $incident,
        IncidentTimelineEvent $timelineEvent,
        string $eventType,
        string $channel,
        array $payloadSnapshot,
        ?string $recipientSnapshot,
        ?int $webhookConfigRevision
    ): ?NotificationDelivery {
        try {
            return NotificationDelivery::create([
                'project_id' => $project->id,
                'incident_id' => $incident->id,
                'timeline_event_id' => $timelineEvent->id,
                'event_type' => $eventType,
                'channel' => $channel,
                'status' => NotificationDelivery::STATUS_PENDING,
                'attempts' => 0,
                'max_attempts' => 3,
                'payload_snapshot' => $payloadSnapshot,
                'recipient_snapshot' => $recipientSnapshot,
                'webhook_config_revision' => $webhookConfigRevision,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Database-enforced deduplication for (timeline_event_id, channel)
            return null;
        }
    }

    /**
     * Build an immutable, sanitized snapshot of the incident at transition time.
     *
     * @return array<string, mixed>
     */
    protected function buildSanitizedPayload(
        Project $project,
        Incident $incident,
        IncidentTimelineEvent $timelineEvent,
        string $eventType
    ): array {
        return [
            'event_id' => (string) $timelineEvent->id,
            'event_type' => $eventType,
            'project_id' => (string) $project->id,
            'project_name' => $project->name,
            'incident_id' => (string) $incident->id,
            'incident_title' => $incident->title,
            'severity' => $incident->severity,
            'status' => $incident->status,
            'occurred_at' => ($timelineEvent->created_at ?? now())->toISOString(),
        ];
    }
}
