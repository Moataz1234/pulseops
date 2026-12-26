<?php

namespace App\Services\Notifications;

use App\Events\Realtime\NotificationDeliveriesUpdated;
use App\Mail\IncidentAlertMail;
use App\Models\Incident;
use App\Models\NotificationDelivery;
use App\Models\Project;
use App\Models\ProjectNotificationSetting;
use App\Models\User;
use App\Notifications\IncidentAlertNotification;
use App\Services\Realtime\RealtimeBroadcaster;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

class NotificationDeliveryService
{
    /**
     * Retry backoff in seconds after attempt 1 and attempt 2.
     *
     * @var array<int, int>
     */
    protected const RETRY_DELAYS_SECONDS = [
        1 => 60,
        2 => 300,
    ];

    public function __construct(
        protected SecureWebhookSender $webhookSender
    ) {
    }

    /**
     * Atomically claim, validate, deliver (outside DB locks), and finalize a single delivery.
     */
    public function processDelivery(string $deliveryId): void
    {
        $claim = $this->claimDelivery($deliveryId);
        if (! $claim) {
            return;
        }

        /** @var NotificationDelivery $delivery */
        [$delivery, $claimToken] = $claim;

        $project = Project::with('user')->find($delivery->project_id);
        $incident = Incident::find($delivery->incident_id);

        if (! $project || ! $incident) {
            $this->markSkipped($delivery->id, $claimToken, 'Project or incident no longer exists.');
            return;
        }

        $settings = ProjectNotificationSetting::effectiveForProject($project);

        if ($delivery->channel === NotificationDelivery::CHANNEL_IN_APP) {
            if (! $settings->in_app_enabled) {
                $this->markSkipped($delivery->id, $claimToken, 'In-App notifications disabled.');
                return;
            }

            $this->deliverInApp($delivery, $claimToken, $project);
            return;
        }

        if ($delivery->channel === NotificationDelivery::CHANNEL_EMAIL) {
            if (! $settings->email_enabled) {
                $this->markSkipped($delivery->id, $claimToken, 'Email notifications disabled.');
                return;
            }

            $owner = $project->user;
            if (
                ! $owner
                || ! is_string($owner->email)
                || trim($owner->email) === ''
                || ! $owner->hasVerifiedEmail()
                || ($delivery->recipient_snapshot !== null && $owner->email !== $delivery->recipient_snapshot)
            ) {
                $this->markSkipped($delivery->id, $claimToken, 'Owner email is missing, unverified, or changed.');
                return;
            }

            $this->deliverEmail($delivery, $claimToken, $owner);
            return;
        }

        if ($delivery->channel === NotificationDelivery::CHANNEL_WEBHOOK) {
            if (! $settings->webhook_enabled) {
                $this->markSkipped($delivery->id, $claimToken, 'Webhook notifications disabled.');
                return;
            }

            if (
                $delivery->webhook_config_revision !== null
                && (int) $settings->webhook_config_revision !== (int) $delivery->webhook_config_revision
            ) {
                $this->markSkipped($delivery->id, $claimToken, 'Webhook configuration revision changed.');
                return;
            }

            if (
                ! is_string($settings->webhook_url)
                || trim($settings->webhook_url) === ''
                || ! is_string($settings->webhook_secret)
                || trim($settings->webhook_secret) === ''
            ) {
                $this->markSkipped($delivery->id, $claimToken, 'Webhook URL or signing secret is missing.');
                return;
            }

            $this->deliverWebhook($delivery, $claimToken, $settings);
            return;
        }

        $this->markSkipped($delivery->id, $claimToken, "Unsupported channel [{$delivery->channel}].");
    }

    /**
     * Atomically claim an eligible pending or retryable failed delivery.
     *
     * @return array{0: NotificationDelivery, 1: string}|null
     */
    protected function claimDelivery(string $deliveryId): ?array
    {
        return DB::transaction(function () use ($deliveryId) {
            $delivery = NotificationDelivery::where('id', $deliveryId)
                ->lockForUpdate()
                ->first();

            if (! $delivery) {
                return null;
            }

            $now = now();

            $isPending = $delivery->status === NotificationDelivery::STATUS_PENDING;
            $isRetryableFailed = $delivery->status === NotificationDelivery::STATUS_FAILED
                && $delivery->attempts < $delivery->max_attempts
                && $delivery->next_retry_at !== null
                && $delivery->next_retry_at->lessThanOrEqualTo($now);

            if (! $isPending && ! $isRetryableFailed) {
                return null;
            }

            $claimToken = Str::random(48);

            $delivery->update([
                'status' => NotificationDelivery::STATUS_PROCESSING,
                'processing_started_at' => $now,
                'last_attempted_at' => $now,
                'attempts' => $delivery->attempts + 1,
                'claim_token' => $claimToken,
            ]);

            return [$delivery->fresh(), $claimToken];
        });
    }

    /**
     * Deliver persistent In-App notification atomically with delivery finalization.
     */
    protected function deliverInApp(NotificationDelivery $delivery, string $claimToken, Project $project): void
    {
        $owner = $project->user;
        if (! $owner) {
            $this->markSkipped($delivery->id, $claimToken, 'Project owner not found.');
            return;
        }

        $snapshot = (array) ($delivery->payload_snapshot ?? []);
        $incidentUrl = route('projects.incidents.show', [$project->id, $delivery->incident_id]);
        $notificationData = array_merge($snapshot, ['url' => $incidentUrl]);
        $deterministicUuid = $this->deterministicNotificationUuid((string) $delivery->id);

        try {
            DB::transaction(function () use ($delivery, $claimToken, $owner, $notificationData, $deterministicUuid) {
                $locked = NotificationDelivery::where('id', $delivery->id)
                    ->where('claim_token', $claimToken)
                    ->lockForUpdate()
                    ->first();

                if (! $locked) {
                    return;
                }

                try {
                    DatabaseNotification::create([
                        'id' => $deterministicUuid,
                        'type' => IncidentAlertNotification::class,
                        'notifiable_type' => User::class,
                        'notifiable_id' => $owner->id,
                        'data' => $notificationData,
                        'read_at' => null,
                    ]);
                } catch (UniqueConstraintViolationException) {
                    // Database-enforced idempotency if retried after ambiguous commit
                }

                $locked->update([
                    'status' => NotificationDelivery::STATUS_SENT,
                    'sent_at' => now(),
                    'next_retry_at' => null,
                    'error_message' => null,
                    'claim_token' => null,
                ]);

                $broadcaster = app(RealtimeBroadcaster::class);
                $broadcaster->notifyUserNotificationsChanged((int) $owner->id, (string) $locked->project_id);
                $broadcaster->broadcastProjectChange(
                    ownerUserId: (int) $owner->id,
                    projectId: (string) $locked->project_id,
                    isUrgentDashboardChange: false,
                    projectEvent: new NotificationDeliveriesUpdated(
                        projectId: (string) $locked->project_id,
                        deliveryId: (string) $locked->id,
                        channel: (string) $locked->channel,
                        status: NotificationDelivery::STATUS_SENT,
                    )
                );
            });
        } catch (Throwable $e) {
            $this->markFailed($delivery, $claimToken, true, null, $this->sanitizeError($e->getMessage()));
        }
    }

    /**
     * Deliver Email notification outside database transactions.
     */
    protected function deliverEmail(NotificationDelivery $delivery, string $claimToken, User $owner): void
    {
        $snapshot = (array) ($delivery->payload_snapshot ?? []);
        $incidentUrl = route('projects.incidents.show', [$delivery->project_id, $delivery->incident_id]);

        try {
            Mail::to($owner->email)->send(new IncidentAlertMail($snapshot, $incidentUrl));
            $this->markSent($delivery->id, $claimToken, null);
        } catch (Throwable $e) {
            $this->markFailed($delivery, $claimToken, true, null, $this->sanitizeError($e->getMessage()));
        }
    }

    /**
     * Deliver signed HTTPS Webhook notification outside database transactions.
     */
    protected function deliverWebhook(
        NotificationDelivery $delivery,
        string $claimToken,
        ProjectNotificationSetting $settings
    ): void {
        $snapshot = (array) ($delivery->payload_snapshot ?? []);
        $payload = [
            'event_id' => (string) ($snapshot['event_id'] ?? $delivery->timeline_event_id),
            'delivery_id' => (string) $delivery->id,
            'event_type' => (string) ($snapshot['event_type'] ?? $delivery->event_type),
            'project_id' => (string) ($snapshot['project_id'] ?? $delivery->project_id),
            'project_name' => (string) ($snapshot['project_name'] ?? ''),
            'incident_id' => (string) ($snapshot['incident_id'] ?? $delivery->incident_id),
            'incident_title' => (string) ($snapshot['incident_title'] ?? ''),
            'severity' => (string) ($snapshot['severity'] ?? ''),
            'status' => (string) ($snapshot['status'] ?? ''),
            'occurred_at' => (string) ($snapshot['occurred_at'] ?? ''),
        ];

        $result = $this->webhookSender->send(
            webhookUrl: (string) $settings->webhook_url,
            secret: (string) $settings->webhook_secret,
            deliveryId: (string) $delivery->id,
            eventId: (string) $payload['event_id'],
            payload: $payload,
            timeoutSeconds: 10
        );

        if ($result->delivered) {
            $this->markSent($delivery->id, $claimToken, $result->statusCode);
            return;
        }

        $this->markFailed(
            $delivery,
            $claimToken,
            $result->retryable,
            $result->statusCode,
            $this->sanitizeError((string) ($result->errorMessage ?? 'Webhook delivery failed.'))
        );
    }

    /**
     * Fenced mark-sent update (only current claim owner can finalize).
     */
    protected function markSent(string $deliveryId, string $claimToken, ?int $statusCode): void
    {
        $updated = NotificationDelivery::where('id', $deliveryId)
            ->where('claim_token', $claimToken)
            ->update([
                'status' => NotificationDelivery::STATUS_SENT,
                'sent_at' => now(),
                'response_status' => $statusCode,
                'next_retry_at' => null,
                'error_message' => null,
                'claim_token' => null,
            ]);

        if ($updated > 0) {
            $this->broadcastDeliveryStatusChange($deliveryId, NotificationDelivery::STATUS_SENT);
        }
    }

    /**
     * Fenced mark-skipped update.
     */
    protected function markSkipped(string $deliveryId, string $claimToken, string $reason): void
    {
        $updated = NotificationDelivery::where('id', $deliveryId)
            ->where('claim_token', $claimToken)
            ->update([
                'status' => NotificationDelivery::STATUS_SKIPPED,
                'next_retry_at' => null,
                'error_message' => $this->sanitizeError($reason),
                'claim_token' => null,
            ]);

        if ($updated > 0) {
            $this->broadcastDeliveryStatusChange($deliveryId, NotificationDelivery::STATUS_SKIPPED);
        }
    }

    /**
     * Fenced mark-failed update with retry scheduling.
     */
    protected function markFailed(
        NotificationDelivery $delivery,
        string $claimToken,
        bool $retryable,
        ?int $statusCode,
        string $errorMessage
    ): void {
        $delaySeconds = $retryable && $delivery->attempts < $delivery->max_attempts
            ? (self::RETRY_DELAYS_SECONDS[$delivery->attempts] ?? 300)
            : null;

        $updated = NotificationDelivery::where('id', $delivery->id)
            ->where('claim_token', $claimToken)
            ->update([
                'status' => NotificationDelivery::STATUS_FAILED,
                'response_status' => $statusCode,
                'next_retry_at' => $delaySeconds !== null ? now()->addSeconds($delaySeconds) : null,
                'error_message' => $errorMessage,
                'claim_token' => null,
            ]);

        if ($updated > 0) {
            $this->broadcastDeliveryStatusChange((string) $delivery->id, NotificationDelivery::STATUS_FAILED);
        }
    }

    /**
     * Emit project-scoped delivery update and user-scoped telemetry signal after commit.
     */
    protected function broadcastDeliveryStatusChange(string $deliveryId, string $status): void
    {
        $delivery = NotificationDelivery::with('project:id,user_id')->find($deliveryId);
        if (! $delivery || ! $delivery->project) {
            return;
        }

        app(RealtimeBroadcaster::class)->broadcastProjectChange(
            ownerUserId: (int) $delivery->project->user_id,
            projectId: (string) $delivery->project_id,
            isUrgentDashboardChange: false,
            projectEvent: new NotificationDeliveriesUpdated(
                projectId: (string) $delivery->project_id,
                deliveryId: (string) $delivery->id,
                channel: (string) $delivery->channel,
                status: $status,
            )
        );
    }

    /**
     * Generate a deterministic RFC-4122 UUID from the delivery ULID.
     */
    public function deterministicNotificationUuid(string $deliveryId): string
    {
        $hash = hash('sha256', "pulseops-in-app-delivery:{$deliveryId}");

        return sprintf(
            '%s-%s-5%s-%s%s-%s',
            substr($hash, 0, 8),
            substr($hash, 8, 4),
            substr($hash, 13, 3),
            dechex(8 + (hexdec($hash[16]) & 3)),
            substr($hash, 17, 3),
            substr($hash, 20, 12)
        );
    }

    /**
     * Sanitize error message length and strip any embedded URL credentials.
     */
    protected function sanitizeError(string $message): string
    {
        $redacted = preg_replace('#https?://[^:@\s]+:[^@\s]+@#i', 'https://[REDACTED]@', $message) ?? $message;

        return Str::limit(trim($redacted), 500);
    }
}
