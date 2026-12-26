<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ErrorIssue extends Model
{
    use HasFactory, HasUlids;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'error_issues';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'project_id',
        'fingerprint',
        'exception_class',
        'message',
        'file',
        'line',
        'status',
        'occurrences_count',
        'first_seen_at',
        'last_seen_at',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'occurrences_count' => 'integer',
            'line' => 'integer',
        ];
    }

    /**
     * Get the project that owns the issue.
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * Get the events associated with this issue.
     */
    public function events(): HasMany
    {
        return $this->hasMany(ErrorEvent::class);
    }

    /**
     * Get the incident source records for this error issue.
     */
    public function incidentSources(): HasMany
    {
        return $this->hasMany(IncidentSource::class, 'source_id')
            ->where('source_type', IncidentSource::TYPE_ERROR_ISSUE);
    }
}
