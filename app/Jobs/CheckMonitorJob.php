<?php

namespace App\Jobs;

use App\Events\Realtime\MonitoringUpdated;
use App\Models\Monitor;
use App\Services\Incidents\IncidentCorrelationService;
use App\Services\Monitoring\SecureHttpMonitorExecutor;
use App\Services\Realtime\RealtimeBroadcaster;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Throwable;

class CheckMonitorJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Number of times the job may be attempted.
     * Set to 1 so duplicate retries do not distort consecutive counts or timestamps.
     *
     * @var int
     */
    public $tries = 1;

    /**
     * Timeout for worker in seconds (must be higher than max HTTP timeout).
     *
     * @var int
     */
    public $timeout = 65;

    /**
     * Create a new job instance.
     */
    public function __construct(
        public string $monitorId,
        public ?string $dispatchedAt = null
    ) {
    }

    /**
     * Execute the job.
     */
    public function handle(
        SecureHttpMonitorExecutor $executor,
        ?IncidentCorrelationService $correlationService = null
    ): void {
        $correlationService ??= app(IncidentCorrelationService::class);

        // 1. Preflight check: Verify monitor exists and is still active
        $monitor = Monitor::find($this->monitorId);
        if (! $monitor || ! $monitor->is_active || $monitor->status === 'paused') {
            // Monitor was paused, deactivated, or deleted. Release claim and exit without check.
            if ($monitor) {
                $monitor->update(['claimed_at' => null]);
            }
            return;
        }

        $startedAt = now();

        // 2. Perform network check OUTSIDE of any database transaction or row lock
        $result = $executor->execute(
            url: $monitor->url,
            method: $monitor->method,
            timeoutSeconds: $monitor->timeout_seconds
        );

        // 3. Persist check and update monitor state machine atomically
        DB::transaction(function () use ($monitor, $result, $startedAt, $correlationService) {
            $fresh = Monitor::lockForUpdate()->find($monitor->id);

            // Re-verify monitor was not paused, deactivated, or deleted while check was in-flight
            if (! $fresh || ! $fresh->is_active || $fresh->status === 'paused') {
                return;
            }

            // Stale check protection: If a newer check completed while this one ran, discard
            if ($fresh->last_checked_at && $fresh->last_checked_at->isAfter($startedAt)) {
                $fresh->update(['claimed_at' => null]);
                return;
            }

            $previousStatus = $fresh->status;

            // Record check record in monitor_checks
            $check = $fresh->checks()->create([
                'status_code' => $result->statusCode,
                'response_time_ms' => $result->responseTimeMs,
                'is_up' => $result->isUp,
                'error_message' => $result->errorMessage,
                'checked_at' => $startedAt,
            ]);

            // State machine transitions:
            // - Failure 1: degraded
            // - Failure 2+: down
            // - Success: healthy (single success recovery)
            if ($result->isUp) {
                $newConsecutiveSuccesses = $fresh->consecutive_successes + 1;
                $newConsecutiveFailures = 0;
                $newStatus = 'healthy';
            } else {
                $newConsecutiveFailures = $fresh->consecutive_failures + 1;
                $newConsecutiveSuccesses = 0;
                $newStatus = ($newConsecutiveFailures >= 2) ? 'down' : 'degraded';
            }

            $updateData = [
                'status' => $newStatus,
                'consecutive_failures' => $newConsecutiveFailures,
                'consecutive_successes' => $newConsecutiveSuccesses,
                'last_checked_at' => $startedAt,
                'last_response_time_ms' => $result->responseTimeMs,
                'last_status_code' => $result->statusCode,
                'next_check_at' => now()->addMinutes($fresh->interval_minutes),
                'claimed_at' => null, // Clear scheduler claim
            ];

            if ($result->sslExpiresAt !== null) {
                $updateData['ssl_expires_at'] = $result->sslExpiresAt;
            }

            $fresh->update($updateData);

            // 4. Incident correlation inside the same transaction (Monitor -> Incident -> IncidentSource)
            $project = $fresh->project;
            if (! $project) {
                return;
            }

            if ($result->isUp) {
                $correlationService->handleMonitorRecovered(
                    $project,
                    $fresh,
                    (string) $check->id,
                    $startedAt
                );
            } elseif ($newStatus === 'down') {
                if ($previousStatus !== 'down') {
                    $correlationService->handleMonitorDown(
                        $project,
                        $fresh,
                        (string) $check->id,
                        $result->errorMessage,
                        $result->statusCode,
                        $startedAt
                    );
                } else {
                    $correlationService->handleMonitorStillDown(
                        $project,
                        $fresh,
                        $startedAt
                    );
                }
            }

            // 5. After-commit realtime broadcast (urgent only when monitor status transitions)
            $statusChanged = $previousStatus !== $newStatus;
            app(RealtimeBroadcaster::class)->broadcastProjectChange(
                ownerUserId: (int) $project->user_id,
                projectId: (string) $project->id,
                isUrgentDashboardChange: $statusChanged,
                projectEvent: new MonitoringUpdated(
                    projectId: (string) $project->id,
                    monitorId: (string) $fresh->id,
                    action: 'check_completed',
                    status: $newStatus,
                    statusChanged: $statusChanged,
                )
            );
        }, 3);
    }

    /**
     * Handle job failure.
     */
    public function failed(?Throwable $exception): void
    {
        // Release claim if worker crashed or failed unexpectedly
        Monitor::where('id', $this->monitorId)->update(['claimed_at' => null]);
    }
}
