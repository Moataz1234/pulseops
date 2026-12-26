<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Project extends Model
{
    use HasFactory, HasUlids;

    /**
     * Transient plaintext key for one-time delivery immediately after creation or rotation.
     * Never persisted or serialized into attributes.
     *
     * @var string|null
     */
    public ?string $plain_api_key = null;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'name',
        'slug',
        'api_key_hash',
        'api_key_prefix',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'api_key_hash',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /**
     * Get the user that owns the project.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the error issues belonging to the project.
     */
    public function errorIssues(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(ErrorIssue::class);
    }

    /**
     * Get the uptime monitors belonging to the project.
     */
    public function monitors(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(Monitor::class);
    }

    /**
     * Get the incidents belonging to the project.
     */
    public function incidents(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(Incident::class);
    }

    /**
     * Get the notification settings for the project.
     */
    public function notificationSetting(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(ProjectNotificationSetting::class);
    }

    /**
     * Get the notification deliveries for the project.
     */
    public function notificationDeliveries(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(NotificationDelivery::class);
    }

    /**
     * Retrieve the model for a bound value (supports both ULID and slug).
     *
     * @param  mixed  $value
     * @param  string|null  $field
     * @return \Illuminate\Database\Eloquent\Model|null
     */
    public function resolveRouteBinding($value, $field = null)
    {
        return $this->where($field ?? 'id', $value)
            ->orWhere('slug', $value)
            ->firstOrFail();
    }
}
