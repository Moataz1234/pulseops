<?php

namespace App\Console\Commands;

use App\Services\Retention\DataRetentionPruner;
use App\Services\Retention\RetentionConfigValidator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

class PruneTelemetryCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'pulseops:prune
                            {--dry-run : Report eligible record counts without deleting any database rows (default)}
                            {--execute : Perform bounded deletion (requires retention.enabled=true)}
                            {--category=* : Restrict run to specific V1 categories (monitor_checks, read_notifications, expired_cache)}
                            {--batch-size= : Override configured batch size (50..5000)}
                            {--max-rows= : Override global maximum rows to delete in this run}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Inspect or safely prune old PulseOps telemetry, read notifications, and expired database cache rows.';

    /**
     * Execute the console command.
     */
    public function handle(DataRetentionPruner $pruner, RetentionConfigValidator $validator): int
    {
        $dryRunFlag = (bool) $this->option('dry-run');
        $executeFlag = (bool) $this->option('execute');

        if ($dryRunFlag && $executeFlag) {
            $this->error('Conflicting options: --dry-run and --execute cannot be used together.');

            return self::FAILURE;
        }

        $execute = $executeFlag;
        $categories = array_values(array_filter((array) $this->option('category'), static fn ($v) => $v !== null));
        $batchSizeOverride = $this->option('batch-size');
        $maxRowsOverride = $this->option('max-rows');

        try {
            $config = $pruner->validatedConfig();

            if ($execute && ! $config['enabled']) {
                throw new InvalidArgumentException(
                    'Retention pruning is disabled (retention.enabled is false). Refusing --execute.'
                );
            }

            $validator->resolveCategories($categories, $execute, $config);
            $validator->resolveExecutionLimits($batchSizeOverride, $maxRowsOverride, $config);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        // Dry-run is strictly read-only and never acquires a database-backed lock
        if (! $execute) {
            $report = $pruner->run(
                execute: false,
                requestedCategories: $categories,
                batchSizeOverride: $batchSizeOverride,
                maxRowsOverride: $maxRowsOverride
            );

            $this->renderSummary($report);

            return $report['has_failures'] ? self::FAILURE : self::SUCCESS;
        }

        // Live execution: acquire atomic overlap lock exceeding bounded execution window
        $lockTtl = $pruner->lockTtlSeconds($config);
        $lock = Cache::lock(DataRetentionPruner::LOCK_KEY, $lockTtl);

        if (! $lock->get()) {
            $this->error('Another retention pruning execution is already running.');

            return self::FAILURE;
        }

        try {
            $report = $pruner->run(
                execute: true,
                requestedCategories: $categories,
                batchSizeOverride: $batchSizeOverride,
                maxRowsOverride: $maxRowsOverride
            );
        } finally {
            $lock->release();
        }

        $this->renderSummary($report);

        return $report['has_failures'] ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Render a sanitized aggregate-only summary table.
     *
     * @param  array<string, mixed>  $report
     */
    protected function renderSummary(array $report): void
    {
        $modeLabel = $report['mode'] === 'execute' ? 'EXECUTE' : 'DRY-RUN (read-only)';
        $this->info("PulseOps Retention [{$modeLabel}] — Batch Size: {$report['batch_size']} | Global Budget: {$report['global_budget']}");

        $rows = array_map(static fn (array $item): array => [
            $item['category'],
            $item['cutoff_utc'],
            (string) $item['eligible'],
            (string) $item['deleted'],
            $item['status'] . ($item['note'] ? " ({$item['note']})" : ''),
            "{$item['duration_ms']} ms",
        ], $report['results']);

        $this->table(
            ['Category', 'Cutoff (UTC)', 'Eligible', 'Deleted', 'Status', 'Duration'],
            $rows
        );

        $this->line(sprintf(
            'Totals — Eligible: %d | Deleted: %d | Remaining Budget: %d',
            $report['total_eligible'],
            $report['total_deleted'],
            $report['remaining_budget']
        ));
    }
}
