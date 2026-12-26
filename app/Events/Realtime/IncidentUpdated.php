<?php

namespace App\Events\Realtime;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class IncidentUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public string $occurredAt;

    public function __construct(
        public string $projectId,
        public string $incidentId,
        public string $action,
        public string $status,
        public string $severity,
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
        return 'incidents.updated';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'project_id' => $this->projectId,
            'incident_id' => $this->incidentId,
            'action' => $this->action,
            'status' => $this->status,
            'severity' => $this->severity,
            'occurred_at' => $this->occurredAt,
        ];
    }
}
