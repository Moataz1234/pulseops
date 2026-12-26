<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NotificationDelivery extends Model
{
    use HasFactory, HasUlids;

    public const EVENT_OPENED = 'incident_opened';
    public const EVENT_REOPENED = 'incident_reopened';
    public const EVENT_RESOLVED = 'incident_resolved';

    public const CHANNEL_IN_APP = 'in_app';
    public const CHANNEL_EMAIL = 'email';
    public const CHANNEL_WEBHOOK = 'webhook';

    public const CHANNELS = [
        self::CHANNEL_IN_APP,
        self::CHANNEL_EMAIL,
        self::CHANNEL_WEBHOOK,
    ];

    public const STATUS_PENDING = 'pending';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_SENT = 'sent';
    public const STATUS_FAILED = 'failed';
    public const STATUS_SKIPPED = 'skipped';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_PROCESSING,
        self::STATUS_SENT,
        self::STATUS_FAILED,
        self::STATUS_SKIPPED,
    ];

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'notification_deliveries';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'project_id',
        'incident_id',
        'timeline_event_id',
        'event_type',
        'channel',
        'status',
        'attempts',
        'max_attempts',
        'next_retry_at',
        'processing_started_at',
        'last_attempted_at',
        'sent_at',
        'response_status',
        'error_message',
        'payload_snapshot',
        'recipient_snapshot',
        'webhook_config_revision',
        'claim_token',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'claim_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'max_attempts' => 'integer',
            'response_status' => 'integer',
            'webhook_config_revision' => 'integer',
            'payload_snapshot' => 'array',
            'next_retry_at' => 'datetime',
            'processing_started_at' => 'datetime',
            'last_attempted_at' => 'datetime',
            'sent_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /**
     * Get the project associated with this delivery.
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * Get the incident associated with this delivery.
     */
    public function incident(): BelongsTo
    {
        return $this->belongsTo(Incident::class);
    }

    /**
     * Get the timeline event that triggered this delivery.
     */
    public function timelineEvent(): BelongsTo
    {
        return $this->belongsTo(IncidentTimelineEvent::class, 'timeline_event_id');
    }
}
