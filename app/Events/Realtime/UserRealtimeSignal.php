<?php

namespace App\Events\Realtime;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use InvalidArgumentException;

class UserRealtimeSignal implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public const SCOPE_NOTIFICATIONS = 'notifications';
    public const SCOPE_DASHBOARD_URGENT = 'dashboard_urgent';
    public const SCOPE_DASHBOARD_TELEMETRY = 'dashboard_telemetry';

    public const ALLOWED_SCOPES = [
        self::SCOPE_NOTIFICATIONS,
        self::SCOPE_DASHBOARD_URGENT,
        self::SCOPE_DASHBOARD_TELEMETRY,
    ];

    public string $occurredAt;

    public function __construct(
        public int $userId,
        public string $scope,
        public ?string $projectId = null,
        ?string $occurredAt = null
    ) {
        if (! in_array($scope, self::ALLOWED_SCOPES, true)) {
            throw new InvalidArgumentException("Unsupported user realtime scope [{$scope}].");
        }

        $this->occurredAt = $occurredAt ?? now()->utc()->toISOString();
    }

    /**
     * @return list<PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel("user.{$this->userId}"),
        ];
    }

    public function broadcastAs(): string
    {
        return 'user.updated';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'scope' => $this->scope,
            'project_id' => $this->projectId,
            'occurred_at' => $this->occurredAt,
        ];
    }
}
