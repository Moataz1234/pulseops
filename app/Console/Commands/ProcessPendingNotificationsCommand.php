<?php

namespace App\Console\Commands;

use App\Jobs\DeliverNotificationJob;
use App\Models\NotificationDelivery;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ProcessPendingNotificationsCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'notifications:process-pending {--limit=50 : Maximum deliveries to dispatch per run}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Recover stale notification processing claims and dispatch pending/retryable deliveries.';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $now = now();
        $staleThreshold = $now->copy()->subMinutes(5);
        $batchLimit = max(1, (int) $this->option('limit'));

        // 1. Recover expired processing claims
        $staleRecovered = DB::transaction(function () use ($staleThreshold, $now) {
            $staleDeliveries = NotificationDelivery::where('status', NotificationDelivery::STATUS_PROCESSING)
                ->where('processing_started_at', '<=', $staleThreshold)
                ->lockForUpdate()
                ->get();

            $count = 0;
            foreach ($staleDeliveries as $delivery) {
                $exhausted = $delivery->attempts >= $delivery->max_attempts;
                $delivery->update([
                    'status' => NotificationDelivery::STATUS_FAILED,
                    'next_retry_at' => $exhausted ? null : $now,
                    'error_message' => $exhausted
                        ? 'Processing claim expired after maximum attempts.'
                        : 'Recovered from stale processing claim.',
                    'claim_token' => null,
                ]);
                $count++;
            }

            return $count;
        });

        // 2. Dispatch bounded batch of pending and retryable failed deliveries
        $dueDeliveries = NotificationDelivery::where(function ($query) use ($now) {
            $query->where('status', NotificationDelivery::STATUS_PENDING)
                ->orWhere(function ($q) use ($now) {
                    $q->where('status', NotificationDelivery::STATUS_FAILED)
                        ->whereColumn('attempts', '<', 'max_attempts')
                        ->whereNotNull('next_retry_at')
                        ->where('next_retry_at', '<=', $now);
                });
        })
            ->orderBy('created_at')
            ->limit($batchLimit)
            ->get(['id']);

        foreach ($dueDeliveries as $delivery) {
            DeliverNotificationJob::dispatch($delivery->id);
        }

        $this->info("Recovered [{$staleRecovered}] stale claim(s); dispatched [{$dueDeliveries->count()}] delivery job(s).");

        return self::SUCCESS;
    }
}
