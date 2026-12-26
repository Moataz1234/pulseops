<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ErrorEvent extends Model
{
    use HasFactory, HasUlids;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'error_events';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'id',
        'error_issue_id',
        'stack_trace',
        'request_data',
        'user_context',
        'environment',
        'occurred_at',
        'ingested_at',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'stack_trace' => 'array',
            'request_data' => 'array',
            'user_context' => 'array',
            'occurred_at' => 'datetime',
            'ingested_at' => 'datetime',
        ];
    }

    /**
     * Get the issue that owns the event.
     */
    public function issue(): BelongsTo
    {
        return $this->belongsTo(ErrorIssue::class, 'error_issue_id');
    }
}
