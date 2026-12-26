<?php

namespace App\Jobs;

use App\Services\Notifications\NotificationDeliveryService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class DeliverNotificationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Outbox manages retries explicitly via next_retry_at; keep queue tries = 1.
     *
     * @var int
     */
    public $tries = 1;

    /**
     * Worker job timeout (safely below database queue retry_after = 90s).
     *
     * @var int
     */
    public $timeout = 30;

    /**
     * Create a new job instance.
     */
    public function __construct(
        public string $deliveryId
    ) {
    }

    /**
     * Execute the job.
     */
    public function handle(?NotificationDeliveryService $deliveryService = null): void
    {
        $deliveryService ??= app(NotificationDeliveryService::class);
        $deliveryService->processDelivery($this->deliveryId);
    }
}
