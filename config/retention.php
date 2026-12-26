<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Global Data Retention Kill Switch
    |--------------------------------------------------------------------------
    |
    | Automatic retention pruning is disabled by default. Set RETENTION_ENABLED=true
    | in .env only after reviewing dry-run output and applying the retention index
    | migration. Live execution (--execute) is rejected when enabled is false.
    |
    */

    'enabled' => env('RETENTION_ENABLED', false),

    /*
    |--------------------------------------------------------------------------
    | Bounded Execution Guardrails
    |--------------------------------------------------------------------------
    |
    | batch_size:          Rows deleted per independent transaction (50..5000).
    | max_rows_per_run:    Global deletion budget across all categories per run.
    | max_runtime_seconds: Soft wall-clock ceiling for live execution runs.
    |
    */

    'batch_size' => env('RETENTION_BATCH_SIZE', 500),

    'max_rows_per_run' => env('RETENTION_MAX_ROWS_PER_RUN', 25000),

    'max_runtime_seconds' => env('RETENTION_MAX_RUNTIME_SECONDS', 60),

    /*
    |--------------------------------------------------------------------------
    | Approved V1 Retention Categories
    |--------------------------------------------------------------------------
    |
    | Deferred categories (error_events, notification_deliveries, failed_jobs)
    | are intentionally excluded in V1 to preserve idempotency and recovery.
    |
    */

    'categories' => [

        'monitor_checks' => [
            'enabled' => env('RETENTION_MONITOR_CHECKS_ENABLED', true),
            'days' => env('RETENTION_MONITOR_CHECKS_DAYS', 90),
        ],

        'read_notifications' => [
            'enabled' => env('RETENTION_READ_NOTIFICATIONS_ENABLED', true),
            'days' => env('RETENTION_READ_NOTIFICATIONS_DAYS', 90),
        ],

        'expired_cache' => [
            'enabled' => env('RETENTION_EXPIRED_CACHE_ENABLED', true),
            'grace_seconds' => env('RETENTION_EXPIRED_CACHE_GRACE_SECONDS', 300),
        ],

    ],

];
