<?php

namespace App\Services\Retention;

use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

class DataRetentionPruner
{
    public const LOCK_KEY = 'pulseops:prune:lock';

    public function __construct(
        protected RetentionConfigValidator $validator
    ) {
    }

    /**
     * Validate configuration and compute the lock TTL exceeding the bounded execution window.
     *
     * @return array<string, mixed>
     */
    public function validatedConfig(): array
    {
        return $this->validator->validate((array) config('retention', []));
    }

    /**
     * Lock TTL strictly exceeds max_runtime_seconds so a live run never outlives its lock.
     *
     * @param  array<string, mixed>  $validatedConfig
     */
    public function lockTtlSeconds(array $validatedConfig): int
    {
        return ((int) $validatedConfig['max_runtime_seconds']) + 120;
    }

    /**
     * Execute dry-run inspection or bounded live pruning across approved V1 categories.
     *
     * @param  list<string>  $requestedCategories
     * @return array{
     *     mode: string,
     *     started_at: string,
     *     finished_at: string,
     *     batch_size: int,
     *     global_budget: int,
     *     remaining_budget: int,
     *     total_eligible: int,
     *     total_deleted: int,
     *     has_failures: bool,
     *     results: list<array<string, mixed>>
     * }
     */
    public function run(
        bool $execute,
        array $requestedCategories = [],
        mixed $batchSizeOverride = null,
        mixed $maxRowsOverride = null,
        ?CarbonImmutable $now = null,
        ?callable $afterBatchHook = null
    ): array {
        $config = $this->validatedConfig();

        if ($execute && ! $config['enabled']) {
            throw new InvalidArgumentException(
                'Data retention execution is disabled (retention.enabled is false). Use --dry-run to inspect eligible records.'
            );
        }

        $categories = $this->validator->resolveCategories($requestedCategories, $execute, $config);
        $limits = $this->validator->resolveExecutionLimits($batchSizeOverride, $maxRowsOverride, $config);

        $batchSize = $limits['batch_size'];
        $globalBudget = $limits['max_rows_per_run'];
        $remainingBudget = $globalBudget;
        $maxRuntimeSeconds = (int) $config['max_runtime_seconds'];

        $nowUtc = ($now ?? CarbonImmutable::now('UTC'))->utc();
        $startedWall = microtime(true);

        $results = [];
        $totalEligible = 0;
        $totalDeleted = 0;
        $hasFailures = false;

        foreach ($categories as $category) {
            $categoryStart = microtime(true);
            $categoryConfig = $config['categories'][$category];

            if (! $categoryConfig['enabled']) {
                $results[] = [
                    'category' => $category,
                    'cutoff_utc' => $this->formatCutoff($category, $categoryConfig, $nowUtc),
                    'eligible' => 0,
                    'deleted' => 0,
                    'status' => 'disabled',
                    'duration_ms' => 0,
                    'note' => 'Category disabled in configuration.',
                ];

                continue;
            }

            if ($execute && $remainingBudget <= 0) {
                $results[] = [
                    'category' => $category,
                    'cutoff_utc' => $this->formatCutoff($category, $categoryConfig, $nowUtc),
                    'eligible' => 0,
                    'deleted' => 0,
                    'status' => 'budget_exhausted',
                    'duration_ms' => 0,
                    'note' => 'Global max_rows_per_run budget exhausted.',
                ];

                continue;
            }

            if ($execute && (microtime(true) - $startedWall) >= $maxRuntimeSeconds) {
                $results[] = [
                    'category' => $category,
                    'cutoff_utc' => $this->formatCutoff($category, $categoryConfig, $nowUtc),
                    'eligible' => 0,
                    'deleted' => 0,
                    'status' => 'time_limit_reached',
                    'duration_ms' => 0,
                    'note' => 'Bounded max_runtime_seconds ceiling reached.',
                ];

                continue;
            }

            try {
                $outcome = $this->processCategory(
                    category: $category,
                    categoryConfig: $categoryConfig,
                    nowUtc: $nowUtc,
                    execute: $execute,
                    batchSize: $batchSize,
                    remainingBudget: $remainingBudget,
                    startedWall: $startedWall,
                    maxRuntimeSeconds: $maxRuntimeSeconds,
                    afterBatchHook: $afterBatchHook
                );

                $remainingBudget = max(0, $remainingBudget - $outcome['deleted']);
                $totalEligible += $outcome['eligible'];
                $totalDeleted += $outcome['deleted'];

                $results[] = [
                    'category' => $category,
                    'cutoff_utc' => $outcome['cutoff_utc'],
                    'eligible' => $outcome['eligible'],
                    'deleted' => $outcome['deleted'],
                    'status' => $outcome['status'],
                    'duration_ms' => (int) round((microtime(true) - $categoryStart) * 1000),
                    'note' => $outcome['note'] ?? null,
                ];
            } catch (Throwable $e) {
                $hasFailures = true;

                $results[] = [
                    'category' => $category,
                    'cutoff_utc' => $this->formatCutoff($category, $categoryConfig, $nowUtc),
                    'eligible' => 0,
                    'deleted' => 0,
                    'status' => 'failed',
                    'duration_ms' => (int) round((microtime(true) - $categoryStart) * 1000),
                    'note' => 'Error: ' . $e->getMessage(),
                ];
            }
        }

        return [
            'mode' => $execute ? 'execute' : 'dry-run',
            'started_at' => $nowUtc->toISOString(),
            'finished_at' => CarbonImmutable::now('UTC')->toISOString(),
            'batch_size' => $batchSize,
            'global_budget' => $globalBudget,
            'remaining_budget' => $remainingBudget,
            'total_eligible' => $totalEligible,
            'total_deleted' => $totalDeleted,
            'has_failures' => $hasFailures,
            'results' => $results,
        ];
    }

    /**
     * @param  array<string, mixed>  $categoryConfig
     * @return array{cutoff_utc: string, eligible: int, deleted: int, status: string, note?: string}
     */
    protected function processCategory(
        string $category,
        array $categoryConfig,
        CarbonImmutable $nowUtc,
        bool $execute,
        int $batchSize,
        int $remainingBudget,
        float $startedWall,
        int $maxRuntimeSeconds,
        ?callable $afterBatchHook
    ): array {
        return match ($category) {
            RetentionConfigValidator::CATEGORY_MONITOR_CHECKS => $this->pruneMonitorChecks(
                days: (int) $categoryConfig['days'],
                nowUtc: $nowUtc,
                execute: $execute,
                batchSize: $batchSize,
                remainingBudget: $remainingBudget,
                startedWall: $startedWall,
                maxRuntimeSeconds: $maxRuntimeSeconds,
                afterBatchHook: $afterBatchHook
            ),
            RetentionConfigValidator::CATEGORY_READ_NOTIFICATIONS => $this->pruneReadNotifications(
                days: (int) $categoryConfig['days'],
                nowUtc: $nowUtc,
                execute: $execute,
                batchSize: $batchSize,
                remainingBudget: $remainingBudget,
                startedWall: $startedWall,
                maxRuntimeSeconds: $maxRuntimeSeconds,
                afterBatchHook: $afterBatchHook
            ),
            RetentionConfigValidator::CATEGORY_EXPIRED_CACHE => $this->pruneExpiredCache(
                graceSeconds: (int) $categoryConfig['grace_seconds'],
                nowUtc: $nowUtc,
                execute: $execute,
                batchSize: $batchSize,
                remainingBudget: $remainingBudget,
                startedWall: $startedWall,
                maxRuntimeSeconds: $maxRuntimeSeconds,
                afterBatchHook: $afterBatchHook
            ),
            default => throw new InvalidArgumentException("Unsupported retention category [{$category}]."),
        };
    }

    /**
     * Prune monitor_checks strictly by checked_at < cutoffUtc.
     *
     * @return array{cutoff_utc: string, eligible: int, deleted: int, status: string, note?: string}
     */
    protected function pruneMonitorChecks(
        int $days,
        CarbonImmutable $nowUtc,
        bool $execute,
        int $batchSize,
        int $remainingBudget,
        float $startedWall,
        int $maxRuntimeSeconds,
        ?callable $afterBatchHook
    ): array {
        $cutoff = $nowUtc->subDays($days);
        $cutoffStr = $cutoff->toDateTimeString();
        $connection = DB::connection();

        $applyPredicates = static fn (Builder $query): Builder => $query
            ->whereNotNull('checked_at')
            ->where('checked_at', '<', $cutoffStr);

        return $this->runTwoPhasePrune(
            connection: $connection,
            table: 'monitor_checks',
            primaryKey: 'id',
            applyPredicates: $applyPredicates,
            cutoffUtc: $cutoff->toISOString(),
            execute: $execute,
            batchSize: $batchSize,
            remainingBudget: $remainingBudget,
            startedWall: $startedWall,
            maxRuntimeSeconds: $maxRuntimeSeconds,
            category: RetentionConfigValidator::CATEGORY_MONITOR_CHECKS,
            afterBatchHook: $afterBatchHook
        );
    }

    /**
     * Prune read notifications strictly by read_at IS NOT NULL AND read_at < cutoffUtc.
     *
     * @return array{cutoff_utc: string, eligible: int, deleted: int, status: string, note?: string}
     */
    protected function pruneReadNotifications(
        int $days,
        CarbonImmutable $nowUtc,
        bool $execute,
        int $batchSize,
        int $remainingBudget,
        float $startedWall,
        int $maxRuntimeSeconds,
        ?callable $afterBatchHook
    ): array {
        $cutoff = $nowUtc->subDays($days);
        $cutoffStr = $cutoff->toDateTimeString();
        $connection = DB::connection();

        $applyPredicates = static fn (Builder $query): Builder => $query
            ->whereNotNull('read_at')
            ->where('read_at', '<', $cutoffStr);

        return $this->runTwoPhasePrune(
            connection: $connection,
            table: 'notifications',
            primaryKey: 'id',
            applyPredicates: $applyPredicates,
            cutoffUtc: $cutoff->toISOString(),
            execute: $execute,
            batchSize: $batchSize,
            remainingBudget: $remainingBudget,
            startedWall: $startedWall,
            maxRuntimeSeconds: $maxRuntimeSeconds,
            category: RetentionConfigValidator::CATEGORY_READ_NOTIFICATIONS,
            afterBatchHook: $afterBatchHook
        );
    }

    /**
     * Prune expired database cache entries strictly by expiration <= unixNow - graceSeconds.
     * Never deletes cache_locks and never flushes the cache store.
     *
     * @return array{cutoff_utc: string, eligible: int, deleted: int, status: string, note?: string}
     */
    protected function pruneExpiredCache(
        int $graceSeconds,
        CarbonImmutable $nowUtc,
        bool $execute,
        int $batchSize,
        int $remainingBudget,
        float $startedWall,
        int $maxRuntimeSeconds,
        ?callable $afterBatchHook
    ): array {
        $cutoff = $nowUtc->subSeconds($graceSeconds);
        $cutoffUnix = $cutoff->getTimestamp();

        $defaultStore = (string) config('cache.default', 'database');
        $storeConfig = config("cache.stores.{$defaultStore}");

        if (! is_array($storeConfig) || ($storeConfig['driver'] ?? null) !== 'database') {
            $driver = is_array($storeConfig) ? (string) ($storeConfig['driver'] ?? 'unknown') : 'unconfigured';

            return [
                'cutoff_utc' => $cutoff->toISOString(),
                'eligible' => 0,
                'deleted' => 0,
                'status' => 'skipped',
                'note' => "Configured cache store [{$defaultStore}] uses driver [{$driver}], not database.",
            ];
        }

        $connectionName = isset($storeConfig['connection']) && is_string($storeConfig['connection']) && $storeConfig['connection'] !== ''
            ? $storeConfig['connection']
            : null;
        $table = isset($storeConfig['table']) && is_string($storeConfig['table']) && $storeConfig['table'] !== ''
            ? $storeConfig['table']
            : 'cache';

        $connection = DB::connection($connectionName);

        $applyPredicates = static fn (Builder $query): Builder => $query
            ->where('expiration', '<=', $cutoffUnix);

        return $this->runTwoPhasePrune(
            connection: $connection,
            table: $table,
            primaryKey: 'key',
            applyPredicates: $applyPredicates,
            cutoffUtc: $cutoff->toISOString(),
            execute: $execute,
            batchSize: $batchSize,
            remainingBudget: $remainingBudget,
            startedWall: $startedWall,
            maxRuntimeSeconds: $maxRuntimeSeconds,
            category: RetentionConfigValidator::CATEGORY_EXPIRED_CACHE,
            afterBatchHook: $afterBatchHook
        );
    }

    /**
     * Execute two-phase deterministic PK batch selection and guarded deletion.
     *
     * @param  callable(Builder): Builder  $applyPredicates
     * @return array{cutoff_utc: string, eligible: int, deleted: int, status: string, note?: string}
     */
    protected function runTwoPhasePrune(
        ConnectionInterface $connection,
        string $table,
        string $primaryKey,
        callable $applyPredicates,
        string $cutoffUtc,
        bool $execute,
        int $batchSize,
        int $remainingBudget,
        float $startedWall,
        int $maxRuntimeSeconds,
        string $category,
        ?callable $afterBatchHook
    ): array {
        $eligibleCount = (int) $applyPredicates($connection->table($table))->count();

        if (! $execute) {
            return [
                'cutoff_utc' => $cutoffUtc,
                'eligible' => $eligibleCount,
                'deleted' => 0,
                'status' => 'dry-run',
            ];
        }

        if ($eligibleCount === 0) {
            return [
                'cutoff_utc' => $cutoffUtc,
                'eligible' => 0,
                'deleted' => 0,
                'status' => 'completed',
            ];
        }

        $deletedTotal = 0;
        $budgetLeft = $remainingBudget;
        $status = 'completed';
        $note = null;

        while ($budgetLeft > 0) {
            if ((microtime(true) - $startedWall) >= $maxRuntimeSeconds) {
                $status = 'time_limit_reached';
                $note = 'Bounded max_runtime_seconds ceiling reached.';
                break;
            }

            $limit = min($batchSize, $budgetLeft);

            // Phase 1: Deterministic primary-key selection (no payloads loaded)
            $keys = $applyPredicates($connection->table($table))
                ->orderBy($primaryKey)
                ->limit($limit)
                ->pluck($primaryKey)
                ->all();

            if (empty($keys)) {
                break;
            }

            if ($afterBatchHook !== null) {
                $afterBatchHook('before_delete', $category, $keys);
            }

            // Phase 2: Independent batch commit repeating complete safety predicates
            $deletedThisBatch = (int) $connection->transaction(function () use ($connection, $table, $primaryKey, $keys, $applyPredicates): int {
                $deleteQuery = $connection->table($table)->whereIn($primaryKey, $keys);
                $applyPredicates($deleteQuery);

                return $deleteQuery->delete();
            });

            // Guard against infinite loop if all selected rows became ineligible concurrently
            if ($deletedThisBatch === 0) {
                $status = 'stopped_ineligible';
                $note = 'Selected rows became ineligible before deletion.';
                break;
            }

            $deletedTotal += $deletedThisBatch;
            $budgetLeft -= $deletedThisBatch;

            if ($afterBatchHook !== null) {
                $afterBatchHook('after_delete', $category, $keys);
            }
        }

        if ($status === 'completed' && $budgetLeft === 0 && $eligibleCount > $deletedTotal) {
            $status = 'budget_reached';
            $note = 'Global max_rows_per_run budget reached; remaining rows deferred to next run.';
        }

        return [
            'cutoff_utc' => $cutoffUtc,
            'eligible' => $eligibleCount,
            'deleted' => $deletedTotal,
            'status' => $status,
            'note' => $note,
        ];
    }

    /**
     * @param  array<string, mixed>  $categoryConfig
     */
    protected function formatCutoff(string $category, array $categoryConfig, CarbonImmutable $nowUtc): string
    {
        if ($category === RetentionConfigValidator::CATEGORY_EXPIRED_CACHE) {
            return $nowUtc->subSeconds((int) $categoryConfig['grace_seconds'])->toISOString();
        }

        return $nowUtc->subDays((int) $categoryConfig['days'])->toISOString();
    }
}
