<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class IncidentSource extends Model
{
    use HasFactory;

    public const TYPE_MONITOR = 'monitor';
    public const TYPE_ERROR_ISSUE = 'error_issue';

    public const ALLOWED_TYPES = [
        self::TYPE_MONITOR,
        self::TYPE_ERROR_ISSUE,
    ];

    public const STATUS_ACTIVE = 'active';
    public const STATUS_RECOVERED = 'recovered';
    public const STATUS_DISMISSED = 'dismissed';

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'incident_sources';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'incident_id',
        'source_type',
        'source_id',
        'status',
        'triggered_at',
        'recovered_at',
        'last_event_at',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'triggered_at' => 'datetime',
            'recovered_at' => 'datetime',
            'last_event_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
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
     * Scope to active sources.
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    /**
     * Scope to a specific source type and ID.
     */
    public function scopeForSource(Builder $query, string $sourceType, string $sourceId): Builder
    {
        return $query->where('source_type', $sourceType)
            ->where('source_id', $sourceId);
    }
}
