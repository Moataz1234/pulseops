<?php

namespace App\Events\Realtime;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class MonitoringUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public string $occurredAt;

    public function __construct(
        public string $projectId,
        public string $monitorId,
        public string $action,
        public string $status,
        public bool $statusChanged = false,
        ?string $occurredAt = null
    ) {
        $this->occurredAt = $occurredAt ?? now()->utc()->toISOString();
    }

    /**
     * @return list<PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel("project.{$this->projectId}"),
        ];
    }

    public function broadcastAs(): string
    {
        return 'monitors.updated';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'project_id' => $this->projectId,
            'monitor_id' => $this->monitorId,
            'action' => $this->action,
            'status' => $this->status,
            'status_changed' => $this->statusChanged,
            'occurred_at' => $this->occurredAt,
        ];
    }
}
