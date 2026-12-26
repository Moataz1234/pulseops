<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProjectNotificationSetting extends Model
{
    use HasFactory, HasUlids;

    public const SEVERITY_WARNING = 'warning';
    public const SEVERITY_CRITICAL = 'critical';

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'project_notification_settings';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'project_id',
        'in_app_enabled',
        'email_enabled',
        'webhook_enabled',
        'webhook_url',
        'webhook_secret',
        'min_severity',
        'notify_on_opened',
        'notify_on_reopened',
        'notify_on_resolved',
        'webhook_config_revision',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'webhook_secret',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'in_app_enabled' => 'boolean',
            'email_enabled' => 'boolean',
            'webhook_enabled' => 'boolean',
            'webhook_secret' => 'encrypted',
            'notify_on_opened' => 'boolean',
            'notify_on_reopened' => 'boolean',
            'notify_on_resolved' => 'boolean',
            'webhook_config_revision' => 'integer',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /**
     * Approved V1 default settings.
     *
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return [
            'in_app_enabled' => true,
            'email_enabled' => false,
            'webhook_enabled' => false,
            'webhook_url' => null,
            'webhook_secret' => null,
            'min_severity' => self::SEVERITY_WARNING,
            'notify_on_opened' => true,
            'notify_on_reopened' => true,
            'notify_on_resolved' => true,
            'webhook_config_revision' => 1,
        ];
    }

    /**
     * Return the persisted settings for a project or an unsaved instance with defaults.
     * Never writes to the database on read.
     */
    public static function effectiveForProject(Project $project): self
    {
        $existing = self::where('project_id', $project->id)->first();
        if ($existing) {
            return $existing;
        }

        $instance = new self(self::defaults());
        $instance->project_id = (string) $project->id;

        return $instance;
    }

    /**
     * Determine whether an incident severity meets this setting's threshold.
     */
    public function meetsSeverityThreshold(string $severity): bool
    {
        if ($this->min_severity === self::SEVERITY_CRITICAL) {
            return $severity === Incident::SEVERITY_CRITICAL;
        }

        return in_array($severity, [Incident::SEVERITY_WARNING, Incident::SEVERITY_CRITICAL], true);
    }

    /**
     * Determine whether a notification event type is enabled.
     */
    public function allowsEventType(string $eventType): bool
    {
        return match ($eventType) {
            NotificationDelivery::EVENT_OPENED => (bool) $this->notify_on_opened,
            NotificationDelivery::EVENT_REOPENED => (bool) $this->notify_on_reopened,
            NotificationDelivery::EVENT_RESOLVED => (bool) $this->notify_on_resolved,
            default => false,
        };
    }

    /**
     * Get the owning project.
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
