<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class IncidentTimelineEvent extends Model
{
    use HasFactory;

    public const TYPE_INCIDENT_CREATED = 'incident_created';
    public const TYPE_MONITOR_DOWN = 'monitor_down';
    public const TYPE_MONITOR_RECOVERED = 'monitor_recovered';
    public const TYPE_EXCEPTION_SPIKE = 'exception_spike';
    public const TYPE_ACKNOWLEDGED = 'acknowledged';
    public const TYPE_RESOLVED = 'resolved';
    public const TYPE_REOPENED = 'reopened';
    public const TYPE_MANUAL_NOTE = 'manual_note';

    public const CREATED_AT = 'created_at';
    public const UPDATED_AT = null;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'incident_timeline_events';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'incident_id',
        'actor_user_id',
        'type',
        'description',
        'metadata',
        'idempotency_key',
        'created_at',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /**
     * Get the parent incident.
     */
    public function incident(): BelongsTo
    {
        return $this->belongsTo(Incident::class);
    }

    /**
     * Get the user who performed the manual action, if any.
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    /**
     * Scope to order events chronologically.
     */
    public function scopeChronological(Builder $query): Builder
    {
        return $query->orderBy('created_at')->orderBy('id');
    }
}
