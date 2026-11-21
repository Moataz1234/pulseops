<?php

namespace App\Console\Commands;

use App\Jobs\CheckMonitorJob;
use App\Models\Monitor;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class CheckDueMonitorsCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'monitors:check-due {--limit=100 : Maximum monitors to claim per batch}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Dispatch background health checks for active monitors that are due.';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $now = now();
        // Claims older than 5 minutes are considered stale (e.g. crashed worker) and eligible for reclaim
        $staleClaimThreshold = $now->copy()->subMinutes(5);
        $batchLimit = (int) $this->option('limit');

        $claimed = DB::transaction(function () use ($now, $staleClaimThreshold, $batchLimit) {
            $dueMonitors = Monitor::where('is_active', true)
                ->where('next_check_at', '<=', $now)
                ->where(function ($query) use ($staleClaimThreshold) {
                    $query->whereNull('claimed_at')
                        ->orWhere('claimed_at', '<=', $staleClaimThreshold);
                })
                ->lockForUpdate()
                ->limit($batchLimit)
                ->get();

            if ($dueMonitors->isNotEmpty()) {
                Monitor::whereIn('id', $dueMonitors->pluck('id'))
                    ->update(['claimed_at' => $now]);
            }

            return $dueMonitors;
        });

        if ($claimed->isEmpty()) {
            $this->line('No due monitors to check.');
            return self::SUCCESS;
        }

        $count = 0;
        foreach ($claimed as $monitor) {
            CheckMonitorJob::dispatch($monitor->id, $now->toIso8601String());
            $count++;
        }

        $this->info("Successfully claimed and dispatched [{$count}] due monitor(s).");

        return self::SUCCESS;
    }
}
