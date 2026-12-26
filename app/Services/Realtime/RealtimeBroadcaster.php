<?php

namespace App\Services\Realtime;

use App\Events\Realtime\UserRealtimeSignal;
use App\Services\Dashboard\DashboardAnalyticsService;
use Closure;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Throwable;

class RealtimeBroadcaster
{
    /**
     * Process-local cooldown after a broadcast transport failure to prevent
     * cumulative timeout amplification across multiple events in the same request/worker.
     */
    public const FAILURE_COOLDOWN_SECONDS = 30;

    private int $disabledUntilTimestamp = 0;

    /**
     * @var Closure(): int
     */
    private Closure $clock;

    /**
     * @param  (Closure(): int)|null  $clock
     */
    public function __construct(
        private readonly DashboardAnalyticsService $dashboardAnalytics,
        ?Closure $clock = null
    ) {
        $this->clock = $clock ?? static fn (): int => time();
    }

    /**
     * Schedule a best-effort realtime event strictly after the outermost database transaction commits.
     * Rolled-back transactions (including nested transactions) will never emit the event.
     */
    public function dispatchAfterCommit(ShouldBroadcastNow $event): void
    {
        DB::afterCommit(function () use ($event): void {
            $this->sendNow($event);
        });
    }

    /**
     * Invalidate targeted Dashboard cache keys (on urgent transitions only) and
     * broadcast both the project-scoped event and the user-scoped Dashboard signal after commit.
     */
    public function broadcastProjectChange(
        int $ownerUserId,
        string $projectId,
        bool $isUrgentDashboardChange,
        ?ShouldBroadcastNow $projectEvent = null
    ): void {
        DB::afterCommit(function () use ($ownerUserId, $projectId, $isUrgentDashboardChange, $projectEvent): void {
            if ($isUrgentDashboardChange) {
                $this->dashboardAnalytics->invalidateForProject($ownerUserId, $projectId);
            }

            if ($projectEvent !== null) {
                $this->sendNow($projectEvent);
            }

            $this->sendNow(new UserRealtimeSignal(
                userId: $ownerUserId,
                scope: $isUrgentDashboardChange
                    ? UserRealtimeSignal::SCOPE_DASHBOARD_URGENT
                    : UserRealtimeSignal::SCOPE_DASHBOARD_TELEMETRY,
                projectId: $projectId,
            ));
        });
    }

    /**
     * Broadcast a user-scoped notification unread-state signal after commit.
     */
    public function notifyUserNotificationsChanged(int $userId, ?string $projectId = null): void
    {
        $this->dispatchAfterCommit(new UserRealtimeSignal(
            userId: $userId,
            scope: UserRealtimeSignal::SCOPE_NOTIFICATIONS,
            projectId: $projectId,
        ));
    }

    /**
     * Emit an event synchronously with process-local circuit-breaker protection.
     * Never throws or logs via Laravel's Log facade (prevents recursive reporting).
     */
    public function sendNow(ShouldBroadcastNow $event): bool
    {
        $now = ($this->clock)();

        if ($this->disabledUntilTimestamp > $now) {
            return false;
        }

        try {
            Event::dispatch($event);

            return true;
        } catch (Throwable) {
            $this->disabledUntilTimestamp = $now + self::FAILURE_COOLDOWN_SECONDS;

            return false;
        }
    }

    /**
     * Determine whether the process-local circuit breaker is currently tripped.
     */
    public function isCircuitOpen(): bool
    {
        return $this->disabledUntilTimestamp > ($this->clock)();
    }

    /**
     * Reset the process-local circuit breaker (useful in tests).
     */
    public function resetCircuitBreaker(): void
    {
        $this->disabledUntilTimestamp = 0;
    }
}
