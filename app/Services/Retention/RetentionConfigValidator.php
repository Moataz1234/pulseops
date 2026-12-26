<?php

namespace App\Services\Retention;

use InvalidArgumentException;

class RetentionConfigValidator
{
    public const MIN_BATCH_SIZE = 50;
    public const MAX_BATCH_SIZE = 5000;
    public const MAX_ROWS_PER_RUN_CAP = 250000;
    public const MIN_RUNTIME_SECONDS = 5;
    public const MAX_RUNTIME_SECONDS = 1800;

    public const MIN_MONITOR_CHECKS_DAYS = 35;
    public const MIN_READ_NOTIFICATIONS_DAYS = 7;
    public const MAX_RETENTION_DAYS = 3650;

    public const MIN_EXPIRED_CACHE_GRACE_SECONDS = 60;
    public const MAX_EXPIRED_CACHE_GRACE_SECONDS = 86400;

    public const CATEGORY_MONITOR_CHECKS = 'monitor_checks';
    public const CATEGORY_READ_NOTIFICATIONS = 'read_notifications';
    public const CATEGORY_EXPIRED_CACHE = 'expired_cache';

    /**
     * Fixed allowlist of supported V1 retention categories.
     *
     * @var list<string>
     */
    public const SUPPORTED_CATEGORIES = [
        self::CATEGORY_MONITOR_CHECKS,
        self::CATEGORY_READ_NOTIFICATIONS,
        self::CATEGORY_EXPIRED_CACHE,
    ];

    /**
     * Deferred categories intentionally excluded in V1.
     *
     * @var list<string>
     */
    public const DEFERRED_CATEGORIES = [
        'error_events',
        'notification_deliveries',
        'failed_jobs',
    ];

    /**
     * Validate the full retention configuration array and return normalized scalars.
     *
     * @param  array<string, mixed>  $raw
     * @return array{
     *     enabled: bool,
     *     batch_size: int,
     *     max_rows_per_run: int,
     *     max_runtime_seconds: int,
     *     categories: array{
     *         monitor_checks: array{enabled: bool, days: int},
     *         read_notifications: array{enabled: bool, days: int},
     *         expired_cache: array{enabled: bool, grace_seconds: int}
     *     }
     * }
     */
    public function validate(array $raw): array
    {
        $enabled = $this->requireBool($raw['enabled'] ?? null, 'retention.enabled');
        $batchSize = $this->requireIntInRange(
            $raw['batch_size'] ?? null,
            self::MIN_BATCH_SIZE,
            self::MAX_BATCH_SIZE,
            'retention.batch_size'
        );
        $maxRowsPerRun = $this->requireIntInRange(
            $raw['max_rows_per_run'] ?? null,
            $batchSize,
            self::MAX_ROWS_PER_RUN_CAP,
            'retention.max_rows_per_run'
        );
        $maxRuntimeSeconds = $this->requireIntInRange(
            $raw['max_runtime_seconds'] ?? null,
            self::MIN_RUNTIME_SECONDS,
            self::MAX_RUNTIME_SECONDS,
            'retention.max_runtime_seconds'
        );

        $categories = $raw['categories'] ?? null;
        if (! is_array($categories)) {
            throw new InvalidArgumentException('retention.categories must be an array.');
        }

        $monitorChecks = $categories[self::CATEGORY_MONITOR_CHECKS] ?? null;
        if (! is_array($monitorChecks)) {
            throw new InvalidArgumentException('retention.categories.monitor_checks must be an array.');
        }

        $readNotifications = $categories[self::CATEGORY_READ_NOTIFICATIONS] ?? null;
        if (! is_array($readNotifications)) {
            throw new InvalidArgumentException('retention.categories.read_notifications must be an array.');
        }

        $expiredCache = $categories[self::CATEGORY_EXPIRED_CACHE] ?? null;
        if (! is_array($expiredCache)) {
            throw new InvalidArgumentException('retention.categories.expired_cache must be an array.');
        }

        return [
            'enabled' => $enabled,
            'batch_size' => $batchSize,
            'max_rows_per_run' => $maxRowsPerRun,
            'max_runtime_seconds' => $maxRuntimeSeconds,
            'categories' => [
                self::CATEGORY_MONITOR_CHECKS => [
                    'enabled' => $this->requireBool(
                        $monitorChecks['enabled'] ?? null,
                        'retention.categories.monitor_checks.enabled'
                    ),
                    'days' => $this->requireIntInRange(
                        $monitorChecks['days'] ?? null,
                        self::MIN_MONITOR_CHECKS_DAYS,
                        self::MAX_RETENTION_DAYS,
                        'retention.categories.monitor_checks.days'
                    ),
                ],
                self::CATEGORY_READ_NOTIFICATIONS => [
                    'enabled' => $this->requireBool(
                        $readNotifications['enabled'] ?? null,
                        'retention.categories.read_notifications.enabled'
                    ),
                    'days' => $this->requireIntInRange(
                        $readNotifications['days'] ?? null,
                        self::MIN_READ_NOTIFICATIONS_DAYS,
                        self::MAX_RETENTION_DAYS,
                        'retention.categories.read_notifications.days'
                    ),
                ],
                self::CATEGORY_EXPIRED_CACHE => [
                    'enabled' => $this->requireBool(
                        $expiredCache['enabled'] ?? null,
                        'retention.categories.expired_cache.enabled'
                    ),
                    'grace_seconds' => $this->requireIntInRange(
                        $expiredCache['grace_seconds'] ?? null,
                        self::MIN_EXPIRED_CACHE_GRACE_SECONDS,
                        self::MAX_EXPIRED_CACHE_GRACE_SECONDS,
                        'retention.categories.expired_cache.grace_seconds'
                    ),
                ],
            ],
        ];
    }

    /**
     * Validate and resolve requested category list against the fixed allowlist.
     *
     * @param  list<string>  $requestedCategories
     * @param  array<string, mixed>  $validatedConfig
     * @return list<string>
     */
    public function resolveCategories(array $requestedCategories, bool $execute, array $validatedConfig): array
    {
        if (empty($requestedCategories)) {
            return self::SUPPORTED_CATEGORIES;
        }

        $resolved = [];

        foreach ($requestedCategories as $rawCategory) {
            if (! is_string($rawCategory) || trim($rawCategory) === '') {
                throw new InvalidArgumentException('Category filter cannot be empty.');
            }

            $category = trim($rawCategory);

            if (in_array($category, self::DEFERRED_CATEGORIES, true)) {
                throw new InvalidArgumentException(
                    "Retention category [{$category}] is intentionally deferred in V1 and cannot be pruned."
                );
            }

            if (! in_array($category, self::SUPPORTED_CATEGORIES, true)) {
                throw new InvalidArgumentException(
                    "Unsupported retention category [{$category}]. Allowed: " . implode(', ', self::SUPPORTED_CATEGORIES) . '.'
                );
            }

            if ($execute && ! ($validatedConfig['categories'][$category]['enabled'] ?? false)) {
                throw new InvalidArgumentException(
                    "Retention category [{$category}] is disabled in configuration and cannot be executed via CLI override."
                );
            }

            $resolved[] = $category;
        }

        return array_values(array_unique($resolved));
    }

    /**
     * Validate optional CLI batch-size and max-rows overrides.
     *
     * @return array{batch_size: int, max_rows_per_run: int}
     */
    public function resolveExecutionLimits(mixed $batchSizeOverride, mixed $maxRowsOverride, array $validatedConfig): array
    {
        $batchSize = $batchSizeOverride !== null
            ? $this->requireIntInRange($batchSizeOverride, self::MIN_BATCH_SIZE, self::MAX_BATCH_SIZE, '--batch-size')
            : $validatedConfig['batch_size'];

        $maxRows = $maxRowsOverride !== null
            ? $this->requireIntInRange($maxRowsOverride, $batchSize, self::MAX_ROWS_PER_RUN_CAP, '--max-rows')
            : $validatedConfig['max_rows_per_run'];

        if ($maxRows < $batchSize) {
            throw new InvalidArgumentException(
                "Global max rows [{$maxRows}] must be greater than or equal to batch size [{$batchSize}]."
            );
        }

        return [
            'batch_size' => $batchSize,
            'max_rows_per_run' => $maxRows,
        ];
    }

    protected function requireBool(mixed $value, string $label): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_string($value)) {
            $normalized = strtolower(trim($value));
            if ($normalized === 'true') {
                return true;
            }
            if ($normalized === 'false') {
                return false;
            }
        }

        throw new InvalidArgumentException("Configuration [{$label}] must be a strict boolean.");
    }

    protected function requireIntInRange(mixed $value, int $min, int $max, string $label): int
    {
        if (is_int($value)) {
            $parsed = $value;
        } elseif (is_string($value) && preg_match('/^\d+$/', trim($value)) === 1) {
            $parsed = (int) trim($value);
        } else {
            throw new InvalidArgumentException("Configuration [{$label}] must be a positive integer.");
        }

        if ($parsed < $min || $parsed > $max) {
            throw new InvalidArgumentException(
                "Configuration [{$label}] value [{$parsed}] must be between {$min} and {$max}."
            );
        }

        return $parsed;
    }
}
