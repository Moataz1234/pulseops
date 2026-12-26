<?php

namespace App\Events\Realtime;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class NotificationDeliveriesUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public string $occurredAt;

    public function __construct(
        public string $projectId,
        public string $deliveryId,
        public string $channel,
        public string $status,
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
        return 'deliveries.updated';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'project_id' => $this->projectId,
            'delivery_id' => $this->deliveryId,
            'channel' => $this->channel,
            'status' => $this->status,
            'occurred_at' => $this->occurredAt,
        ];
    }
}
