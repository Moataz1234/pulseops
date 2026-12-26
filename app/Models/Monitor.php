<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Monitor extends Model
{
    use HasFactory, HasUlids;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'monitors';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'project_id',
        'name',
        'url',
        'method',
        'interval_minutes',
        'timeout_seconds',
        'status',
        'is_active',
        'consecutive_failures',
        'consecutive_successes',
        'last_checked_at',
        'last_response_time_ms',
        'last_status_code',
        'next_check_at',
        'claimed_at',
        'ssl_expires_at',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'interval_minutes' => 'integer',
            'timeout_seconds' => 'integer',
            'consecutive_failures' => 'integer',
            'consecutive_successes' => 'integer',
            'last_response_time_ms' => 'integer',
            'last_status_code' => 'integer',
            'last_checked_at' => 'datetime',
            'next_check_at' => 'datetime',
            'claimed_at' => 'datetime',
            'ssl_expires_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /**
     * Get the project that owns the monitor.
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * Get the checks recorded for this monitor.
     */
    public function checks(): HasMany
    {
        return $this->hasMany(MonitorCheck::class);
    }

    /**
     * Get the incident source records for this monitor.
     */
    public function incidentSources(): HasMany
    {
        return $this->hasMany(IncidentSource::class, 'source_id')
            ->where('source_type', IncidentSource::TYPE_MONITOR);
    }
}
