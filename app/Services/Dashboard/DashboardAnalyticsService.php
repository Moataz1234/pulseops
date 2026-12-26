<?php

namespace App\Services\Dashboard;

use App\Models\ErrorIssue;
use App\Models\Incident;
use App\Models\IncidentTimelineEvent;
use App\Models\Monitor;
use App\Models\NotificationDelivery;
use App\Models\Project;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class DashboardAnalyticsService
{
    public const CACHE_TTL_SECONDS = 45;

    /**
     * Build (or return cached) owner-scoped dashboard analytics.
     *
     * Callers MUST verify project ownership before invoking this method.
     *
     * @param  Collection<int, Project>  $ownedProjects
     * @return array<string, mixed>
     */
    public function getAnalytics(
        User $user,
        Collection $ownedProjects,
        string $projectFilter,
        string $range,
        ?Carbon $now = null
    ): array {
        $cacheKey = $this->buildCacheKey($user->id, $projectFilter, $range);

        // 1. Read cache separately so cache failures never mask or abort analytics queries
        if ($now === null) {
            try {
                $cached = Cache::get($cacheKey);
                if (is_array($cached)) {
                    return $cached;
                }
            } catch (Throwable) {
                // Fall through to live calculation if cache store is temporarily unavailable
            }
        }

        // 2. Compute analytics (let genuine database/query exceptions propagate)
        $computed = $this->computeAnalytics($ownedProjects, $projectFilter, $range, $now ?? now()->utc());

        // 3. Persist in cache separately
        if ($now === null) {
            try {
                Cache::put($cacheKey, $computed, self::CACHE_TTL_SECONDS);
            } catch (Throwable) {
                // Ignore transient cache write failure
            }
        }

        return $computed;
    }

    /**
     * Deterministic user-isolated cache key.
     */
    public function buildCacheKey(int|string $userId, string $projectFilter, string $range): string
    {
        return "dashboard:v1:user:{$userId}:project:{$projectFilter}:range:{$range}";
    }

    /**
     * Targeted cache invalidation for a specific owner/project across the 6 deterministic keys
     * (all + projectId x 24h|7d|30d). Never flushes the global cache and never throws.
     */
    public function invalidateForProject(int|string $userId, string $projectId): void
    {
        $scopes = ['all', (string) $projectId];
        $ranges = ['24h', '7d', '30d'];

        foreach ($scopes as $scope) {
            foreach ($ranges as $range) {
                try {
                    Cache::forget($this->buildCacheKey($userId, $scope, $range));
                } catch (Throwable) {
                    // Cache invalidation failures must never break core mutations
                }
            }
        }
    }

    /**
     * Compute all dashboard metrics, charts, project health, and recent activity.
     *
     * @param  Collection<int, Project>  $ownedProjects
     * @return array<string, mixed>
     */
    protected function computeAnalytics(
        Collection $ownedProjects,
        string $projectFilter,
        string $range,
        Carbon $now
    ): array {
        $nowUtc = $now->copy()->utc();
        [$periodStart, $periodEnd, $granularity, $buckets] = $this->buildPeriodWindow($range, $nowUtc);

        $scopedProjects = $projectFilter === 'all'
            ? $ownedProjects
            : $ownedProjects->filter(fn (Project $p) => (string) $p->id === $projectFilter)->values();

        $scopedProjectIds = $scopedProjects->pluck('id')->map(fn ($id) => (string) $id)->values()->all();
        $projectNamesById = $ownedProjects->mapWithKeys(fn (Project $p) => [(string) $p->id => $p->name])->all();

        $projectsList = $ownedProjects->map(fn (Project $p) => [
            'id' => (string) $p->id,
            'name' => $p->name,
            'slug' => $p->slug,
        ])->values()->all();

        if (empty($scopedProjectIds)) {
            return $this->emptyPayload(
                $projectsList,
                $projectFilter,
                $range,
                $periodStart,
                $periodEnd,
                $granularity,
                $buckets,
                $nowUtc
            );
        }

        [$currentState, $projectHealth] = $this->computeCurrentStateAndProjectHealth($scopedProjects, $scopedProjectIds);
        [$errorCount, $errorTrend] = $this->computeErrorMetricsAndTrend($scopedProjectIds, $periodStart, $periodEnd, $granularity, $buckets);
        [$uptimeMetrics, $uptimeTrend, $responseTimeTrend] = $this->computeUptimeMetricsAndTrends($scopedProjectIds, $periodStart, $periodEnd, $granularity, $buckets);
        [$incidentMetrics, $incidentTrend] = $this->computeIncidentMetricsAndTrend($scopedProjectIds, $periodStart, $periodEnd, $granularity, $buckets);
        [$notificationMetrics, $notificationBreakdown] = $this->computeNotificationMetricsAndBreakdown($scopedProjectIds, $periodStart, $periodEnd);
        $recentActivity = $this->computeRecentActivity($scopedProjectIds, $projectNamesById);

        return [
            'projects' => $projectsList,
            'filters' => [
                'project_id' => $projectFilter,
                'range' => $range,
            ],
            'period' => [
                'start' => $periodStart->toISOString(),
                'end' => $periodEnd->toISOString(),
                'range' => $range,
                'granularity' => $granularity,
                'timezone' => 'UTC',
                'current_bucket_is_partial' => true,
            ],
            'metric_definitions' => [
                'observed_success_rate' => 'Percentage of completed monitor checks returning HTTP 2xx-3xx in the selected period; not a guaranteed time-based SLA.',
                'avg_response_time_ms' => 'Mean response time in milliseconds across successful monitor checks only (is_up = true).',
                'mttr_seconds' => 'Mean Time to Resolve in seconds across individual resolution cycles closed in the selected period (with initial-to-final fallback when lifecycle timeline events are absent).',
                'delivery_success_rate' => 'Percentage of finalized notification deliveries that succeeded: sent / (sent + terminal_failed). Excludes pending, retrying, and skipped deliveries.',
            ],
            'current_state' => $currentState,
            'period_metrics' => [
                'errors' => [
                    'error_events_count' => $errorCount,
                ],
                'uptime' => $uptimeMetrics,
                'incidents' => $incidentMetrics,
                'notifications' => $notificationMetrics,
            ],
            'charts' => [
                'error_trend' => $errorTrend,
                'uptime_trend' => $uptimeTrend,
                'response_time_trend' => $responseTimeTrend,
                'incident_trend' => $incidentTrend,
                'notification_breakdown' => $notificationBreakdown,
            ],
            'project_health' => $projectHealth,
            'recent_activity' => $recentActivity,
            'last_calculated_at' => $nowUtc->toISOString(),
        ];
    }

    /**
     * Compute calendar-aligned UTC period window and contiguous bucket descriptors.
     *
     * @return array{0: Carbon, 1: Carbon, 2: string, 3: list<array{sql_key: string, bucket: string, label: string}>}
     */
    protected function buildPeriodWindow(string $range, Carbon $nowUtc): array
    {
        $buckets = [];

        if ($range === '24h') {
            $granularity = 'hour';
            $start = $nowUtc->copy()->startOfHour()->subHours(23);
            for ($i = 0; $i < 24; $i++) {
                $b = $start->copy()->addHours($i);
                $buckets[] = [
                    'sql_key' => $b->format('Y-m-d H:00:00'),
                    'bucket' => $b->toIso8601ZuluString(),
                    'label' => $b->format('H:00'),
                ];
            }

            return [$start, $nowUtc->copy(), $granularity, $buckets];
        }

        $days = $range === '30d' ? 30 : 7;
        $granularity = 'day';
        $start = $nowUtc->copy()->startOfDay()->subDays($days - 1);

        for ($i = 0; $i < $days; $i++) {
            $b = $start->copy()->addDays($i);
            $buckets[] = [
                'sql_key' => $b->format('Y-m-d'),
                'bucket' => $b->toIso8601ZuluString(),
                'label' => $b->format('M j'),
            ];
        }

        return [$start, $nowUtc->copy(), $granularity, $buckets];
    }

    /**
     * Compute current-state KPIs (independent of historical range) and deterministic project health.
     *
     * @param  Collection<int, Project>  $scopedProjects
     * @param  list<string>  $projectIds
     * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>}
     */
    protected function computeCurrentStateAndProjectHealth(Collection $scopedProjects, array $projectIds): array
    {
        // 1. Monitor counts grouped by project, status, and is_active
        $monitorRows = DB::table('monitors')
            ->selectRaw('project_id, status, is_active, COUNT(*) as aggregate')
            ->whereIn('project_id', $projectIds)
            ->groupBy('project_id', 'status', 'is_active')
            ->get();

        $globalMonitors = [
            'total' => 0,
            'healthy' => 0,
            'degraded' => 0,
            'down' => 0,
            'paused' => 0,
            'pending' => 0,
        ];

        $perProjectMonitors = [];
        foreach ($monitorRows as $row) {
            $pid = (string) $row->project_id;
            $count = (int) $row->aggregate;
            $status = (string) $row->status;
            $isActive = (bool) $row->is_active;

            $globalMonitors['total'] += $count;
            if (array_key_exists($status, $globalMonitors)) {
                $globalMonitors[$status] += $count;
            }

            $perProjectMonitors[$pid] ??= [
                'total' => 0,
                'active_down' => 0,
                'active_degraded' => 0,
                'active_healthy' => 0,
                'paused' => 0,
                'pending' => 0,
            ];

            $perProjectMonitors[$pid]['total'] += $count;
            if ($status === 'paused' || ! $isActive) {
                $perProjectMonitors[$pid]['paused'] += $count;
            } elseif ($status === 'down') {
                $perProjectMonitors[$pid]['active_down'] += $count;
            } elseif ($status === 'degraded') {
                $perProjectMonitors[$pid]['active_degraded'] += $count;
            } elseif ($status === 'healthy') {
                $perProjectMonitors[$pid]['active_healthy'] += $count;
            } elseif ($status === 'pending') {
                $perProjectMonitors[$pid]['pending'] += $count;
            }
        }

        // 2. Active incidents grouped by project, status, and severity
        $incidentRows = DB::table('incidents')
            ->selectRaw('project_id, status, severity, COUNT(*) as aggregate')
            ->whereIn('project_id', $projectIds)
            ->whereIn('status', [Incident::STATUS_OPEN, Incident::STATUS_ACKNOWLEDGED])
            ->groupBy('project_id', 'status', 'severity')
            ->get();

        $globalIncidents = [
            'active' => 0,
            'open' => 0,
            'acknowledged' => 0,
            'active_critical' => 0,
            'active_warning' => 0,
        ];

        $perProjectIncidents = [];
        foreach ($incidentRows as $row) {
            $pid = (string) $row->project_id;
            $count = (int) $row->aggregate;
            $status = (string) $row->status;
            $severity = (string) $row->severity;

            $globalIncidents['active'] += $count;
            if ($status === Incident::STATUS_OPEN) {
                $globalIncidents['open'] += $count;
            } elseif ($status === Incident::STATUS_ACKNOWLEDGED) {
                $globalIncidents['acknowledged'] += $count;
            }

            if ($severity === Incident::SEVERITY_CRITICAL) {
                $globalIncidents['active_critical'] += $count;
            } elseif ($severity === Incident::SEVERITY_WARNING) {
                $globalIncidents['active_warning'] += $count;
            }

            $perProjectIncidents[$pid] ??= ['active' => 0, 'critical' => 0, 'warning' => 0];
            $perProjectIncidents[$pid]['active'] += $count;
            if ($severity === Incident::SEVERITY_CRITICAL) {
                $perProjectIncidents[$pid]['critical'] += $count;
            } elseif ($severity === Incident::SEVERITY_WARNING) {
                $perProjectIncidents[$pid]['warning'] += $count;
            }
        }

        // 3. Current unresolved error issues grouped by project
        $issueRows = DB::table('error_issues')
            ->selectRaw('project_id, COUNT(*) as aggregate')
            ->whereIn('project_id', $projectIds)
            ->where('status', 'unresolved')
            ->groupBy('project_id')
            ->get();

        $globalUnresolvedIssues = 0;
        $perProjectUnresolvedIssues = [];
        foreach ($issueRows as $row) {
            $count = (int) $row->aggregate;
            $globalUnresolvedIssues += $count;
            $perProjectUnresolvedIssues[(string) $row->project_id] = $count;
        }

        // 4. Classify each project's deterministic health
        $projectCounts = [
            'total' => $scopedProjects->count(),
            'healthy' => 0,
            'degraded' => 0,
            'critical' => 0,
            'unknown' => 0,
            'with_active_incidents' => 0,
        ];

        $projectHealth = [];
        foreach ($scopedProjects as $project) {
            $pid = (string) $project->id;
            $mon = $perProjectMonitors[$pid] ?? ['total' => 0, 'active_down' => 0, 'active_degraded' => 0, 'active_healthy' => 0, 'paused' => 0, 'pending' => 0];
            $inc = $perProjectIncidents[$pid] ?? ['active' => 0, 'critical' => 0, 'warning' => 0];
            $unresolvedCount = $perProjectUnresolvedIssues[$pid] ?? 0;

            if ($inc['active'] > 0) {
                $projectCounts['with_active_incidents']++;
            }

            // Precedence: critical > degraded > healthy (requires active healthy monitor) > unknown
            if ($inc['critical'] > 0 || $mon['active_down'] > 0) {
                $health = 'critical';
            } elseif ($inc['warning'] > 0 || $mon['active_degraded'] > 0) {
                $health = 'degraded';
            } elseif ($mon['active_healthy'] > 0) {
                $health = 'healthy';
            } else {
                $health = 'unknown';
            }

            $projectCounts[$health]++;

            $projectHealth[] = [
                'id' => $pid,
                'name' => $project->name,
                'slug' => $project->slug,
                'health' => $health,
                'active_incidents_count' => $inc['active'],
                'unresolved_issues_count' => $unresolvedCount,
                'monitors_total' => $mon['total'],
                'monitors_down' => $mon['active_down'],
                'url' => route('projects.show', $project),
            ];
        }

        $currentState = [
            'projects' => $projectCounts,
            'errors' => [
                'unresolved_issues' => $globalUnresolvedIssues,
            ],
            'monitors' => $globalMonitors,
            'incidents' => $globalIncidents,
        ];

        return [$currentState, $projectHealth];
    }

    /**
     * Compute period error event count and trend (strictly non-null ingested_at).
     *
     * @param  list<string>  $projectIds
     * @param  list<array{sql_key: string, bucket: string, label: string}>  $buckets
     * @return array{0: int, 1: list<array{bucket: string, label: string, count: int}>}
     */
    protected function computeErrorMetricsAndTrend(
        array $projectIds,
        Carbon $start,
        Carbon $end,
        string $granularity,
        array $buckets
    ): array {
        $bucketExpr = $this->bucketSqlExpression('error_events.ingested_at', $granularity);

        $rows = DB::table('error_events')
            ->join('error_issues', 'error_issues.id', '=', 'error_events.error_issue_id')
            ->selectRaw("{$bucketExpr} as bucket_key, COUNT(*) as aggregate")
            ->whereIn('error_issues.project_id', $projectIds)
            ->whereNotNull('error_events.ingested_at')
            ->whereBetween('error_events.ingested_at', [$start->toDateTimeString(), $end->toDateTimeString()])
            ->groupBy('bucket_key')
            ->get()
            ->keyBy('bucket_key');

        $total = 0;
        $trend = [];
        foreach ($buckets as $b) {
            $count = isset($rows[$b['sql_key']]) ? (int) $rows[$b['sql_key']]->aggregate : 0;
            $total += $count;
            $trend[] = [
                'bucket' => $b['bucket'],
                'label' => $b['label'],
                'count' => $count,
            ];
        }

        return [$total, $trend];
    }

    /**
     * Compute period uptime metrics, check success trend, and successful-only response-time trend.
     *
     * @param  list<string>  $projectIds
     * @param  list<array{sql_key: string, bucket: string, label: string}>  $buckets
     * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>, 2: list<array<string, mixed>>}
     */
    protected function computeUptimeMetricsAndTrends(
        array $projectIds,
        Carbon $start,
        Carbon $end,
        string $granularity,
        array $buckets
    ): array {
        $bucketExpr = $this->bucketSqlExpression('monitor_checks.checked_at', $granularity);

        $rows = DB::table('monitor_checks')
            ->join('monitors', 'monitors.id', '=', 'monitor_checks.monitor_id')
            ->selectRaw("
                {$bucketExpr} as bucket_key,
                COUNT(*) as total_checks,
                SUM(CASE WHEN monitor_checks.is_up = 1 THEN 1 ELSE 0 END) as successful_checks,
                SUM(CASE WHEN monitor_checks.is_up = 1 AND monitor_checks.response_time_ms IS NOT NULL THEN monitor_checks.response_time_ms ELSE 0 END) as success_latency_sum,
                SUM(CASE WHEN monitor_checks.is_up = 1 AND monitor_checks.response_time_ms IS NOT NULL THEN 1 ELSE 0 END) as success_latency_count
            ")
            ->whereIn('monitors.project_id', $projectIds)
            ->whereBetween('monitor_checks.checked_at', [$start->toDateTimeString(), $end->toDateTimeString()])
            ->groupBy('bucket_key')
            ->get()
            ->keyBy('bucket_key');

        $totalChecks = 0;
        $successfulChecks = 0;
        $totalLatencySum = 0;
        $totalLatencyCount = 0;

        $uptimeTrend = [];
        $responseTimeTrend = [];

        foreach ($buckets as $b) {
            $row = $rows[$b['sql_key']] ?? null;
            $bTotal = $row ? (int) $row->total_checks : 0;
            $bSuccess = $row ? (int) $row->successful_checks : 0;
            $bLatSum = $row ? (int) $row->success_latency_sum : 0;
            $bLatCount = $row ? (int) $row->success_latency_count : 0;

            $totalChecks += $bTotal;
            $successfulChecks += $bSuccess;
            $totalLatencySum += $bLatSum;
            $totalLatencyCount += $bLatCount;

            $uptimeTrend[] = [
                'bucket' => $b['bucket'],
                'label' => $b['label'],
                'total_checks' => $bTotal,
                'successful_checks' => $bSuccess,
                'success_rate' => $bTotal > 0 ? round(($bSuccess / $bTotal) * 100, 2) : null,
            ];

            $responseTimeTrend[] = [
                'bucket' => $b['bucket'],
                'label' => $b['label'],
                'avg_ms' => $bLatCount > 0 ? (int) round($bLatSum / $bLatCount) : null,
            ];
        }

        $uptimeMetrics = [
            'total_checks' => $totalChecks,
            'successful_checks' => $successfulChecks,
            'observed_success_rate' => $totalChecks > 0 ? round(($successfulChecks / $totalChecks) * 100, 2) : null,
            'avg_response_time_ms' => $totalLatencyCount > 0 ? (int) round($totalLatencySum / $totalLatencyCount) : null,
        ];

        return [$uptimeMetrics, $uptimeTrend, $responseTimeTrend];
    }

    /**
     * Compute period incident counts, cycle-based MTTR, and opened/resolved trend.
     *
     * @param  list<string>  $projectIds
     * @param  list<array{sql_key: string, bucket: string, label: string}>  $buckets
     * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>}
     */
    protected function computeIncidentMetricsAndTrend(
        array $projectIds,
        Carbon $start,
        Carbon $end,
        string $granularity,
        array $buckets
    ): array {
        $startStr = $start->toDateTimeString();
        $endStr = $end->toDateTimeString();

        $openedExpr = $this->bucketSqlExpression('started_at', $granularity);
        $openedRows = DB::table('incidents')
            ->selectRaw("{$openedExpr} as bucket_key, COUNT(*) as aggregate")
            ->whereIn('project_id', $projectIds)
            ->whereNotNull('started_at')
            ->whereBetween('started_at', [$startStr, $endStr])
            ->groupBy('bucket_key')
            ->get()
            ->keyBy('bucket_key');

        $resolvedExpr = $this->bucketSqlExpression('resolved_at', $granularity);
        $resolvedRows = DB::table('incidents')
            ->selectRaw("{$resolvedExpr} as bucket_key, COUNT(*) as aggregate")
            ->whereIn('project_id', $projectIds)
            ->where('status', Incident::STATUS_RESOLVED)
            ->whereNotNull('resolved_at')
            ->whereBetween('resolved_at', [$startStr, $endStr])
            ->groupBy('bucket_key')
            ->get()
            ->keyBy('bucket_key');

        $totalOpened = 0;
        $totalResolved = 0;
        $trend = [];

        foreach ($buckets as $b) {
            $bOpened = isset($openedRows[$b['sql_key']]) ? (int) $openedRows[$b['sql_key']]->aggregate : 0;
            $bResolved = isset($resolvedRows[$b['sql_key']]) ? (int) $resolvedRows[$b['sql_key']]->aggregate : 0;
            $totalOpened += $bOpened;
            $totalResolved += $bResolved;

            $trend[] = [
                'bucket' => $b['bucket'],
                'label' => $b['label'],
                'opened' => $bOpened,
                'resolved' => $bResolved,
            ];
        }

        // Cycle-based MTTR from verified lifecycle timeline events (with initial-to-final fallback)
        [$mttrSeconds, $mttrCycleCount] = $this->computeCycleMttr($projectIds, $start, $end);

        return [
            [
                'opened' => $totalOpened,
                'resolved' => $totalResolved,
                'mttr_seconds' => $mttrSeconds,
                'mttr_cycle_count' => $mttrCycleCount,
            ],
            $trend,
        ];
    }

    /**
     * Compute Mean Time to Resolve (seconds) over individual resolution cycles closed in [$start, $end].
     *
     * @param  list<string>  $projectIds
     * @return array{0: int|null, 1: int}
     */
    protected function computeCycleMttr(array $projectIds, Carbon $start, Carbon $end): array
    {
        $startStr = $start->toDateTimeString();
        $endStr = $end->toDateTimeString();

        // Incidents with a resolved timeline event in the period
        $timelineResolvedIds = DB::table('incident_timeline_events')
            ->join('incidents', 'incidents.id', '=', 'incident_timeline_events.incident_id')
            ->whereIn('incidents.project_id', $projectIds)
            ->where('incident_timeline_events.type', IncidentTimelineEvent::TYPE_RESOLVED)
            ->whereBetween('incident_timeline_events.created_at', [$startStr, $endStr])
            ->distinct()
            ->pluck('incidents.id')
            ->map(fn ($id) => (string) $id)
            ->all();

        // Incidents with resolved_at in the period (covers fallback if timeline events were not created)
        $resolvedIncidents = DB::table('incidents')
            ->whereIn('project_id', $projectIds)
            ->where('status', Incident::STATUS_RESOLVED)
            ->whereNotNull('resolved_at')
            ->whereBetween('resolved_at', [$startStr, $endStr])
            ->get(['id', 'started_at', 'resolved_at'])
            ->keyBy('id');

        $candidateIds = array_values(array_unique(array_merge(
            $timelineResolvedIds,
            $resolvedIncidents->keys()->map(fn ($id) => (string) $id)->all()
        )));

        if (empty($candidateIds)) {
            return [null, 0];
        }

        $lifecycleEventsByIncident = DB::table('incident_timeline_events')
            ->whereIn('incident_id', $candidateIds)
            ->whereIn('type', [
                IncidentTimelineEvent::TYPE_INCIDENT_CREATED,
                IncidentTimelineEvent::TYPE_REOPENED,
                IncidentTimelineEvent::TYPE_RESOLVED,
            ])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(['incident_id', 'type', 'created_at'])
            ->groupBy('incident_id');

        $durations = [];

        foreach ($candidateIds as $incidentId) {
            $events = $lifecycleEventsByIncident->get($incidentId);
            $incidentRow = $resolvedIncidents->get($incidentId);

            if ($events && $events->contains('type', IncidentTimelineEvent::TYPE_RESOLVED)) {
                $cycleStart = $incidentRow && $incidentRow->started_at
                    ? Carbon::parse($incidentRow->started_at, 'UTC')
                    : null;

                foreach ($events as $event) {
                    $eventTime = $event->created_at ? Carbon::parse($event->created_at, 'UTC') : null;
                    if (! $eventTime) {
                        continue;
                    }

                    if ($event->type === IncidentTimelineEvent::TYPE_INCIDENT_CREATED || $event->type === IncidentTimelineEvent::TYPE_REOPENED) {
                        $cycleStart = $eventTime;
                    } elseif ($event->type === IncidentTimelineEvent::TYPE_RESOLVED) {
                        if ($cycleStart !== null && $eventTime->betweenIncluded($start, $end)) {
                            $durations[] = max(0, $eventTime->getTimestamp() - $cycleStart->getTimestamp());
                        }
                        $cycleStart = null;
                    }
                }
            } elseif ($incidentRow && $incidentRow->started_at && $incidentRow->resolved_at) {
                // Honest fallback when lifecycle timeline events are absent
                $startedAt = Carbon::parse($incidentRow->started_at, 'UTC');
                $resolvedAt = Carbon::parse($incidentRow->resolved_at, 'UTC');
                $durations[] = max(0, $resolvedAt->getTimestamp() - $startedAt->getTimestamp());
            }
        }

        if (empty($durations)) {
            return [null, 0];
        }

        return [(int) round(array_sum($durations) / count($durations)), count($durations)];
    }

    /**
     * Compute period notification delivery metrics and channel/status breakdown in one SQL query.
     *
     * @param  list<string>  $projectIds
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    protected function computeNotificationMetricsAndBreakdown(
        array $projectIds,
        Carbon $start,
        Carbon $end
    ): array {
        $rows = DB::table('notification_deliveries')
            ->selectRaw("
                channel,
                status,
                CASE
                    WHEN status = 'failed' AND attempts < max_attempts AND next_retry_at IS NOT NULL THEN 1
                    ELSE 0
                END as is_retrying,
                COUNT(*) as aggregate
            ")
            ->whereIn('project_id', $projectIds)
            ->whereBetween('created_at', [$start->toDateTimeString(), $end->toDateTimeString()])
            ->groupBy('channel', 'status', 'is_retrying')
            ->get();

        $total = 0;
        $sent = 0;
        $pendingOrRetrying = 0;
        $terminalFailed = 0;
        $skipped = 0;

        $byChannel = [
            NotificationDelivery::CHANNEL_IN_APP => ['total' => 0, 'sent' => 0, 'failed' => 0],
            NotificationDelivery::CHANNEL_EMAIL => ['total' => 0, 'sent' => 0, 'failed' => 0],
            NotificationDelivery::CHANNEL_WEBHOOK => ['total' => 0, 'sent' => 0, 'failed' => 0],
        ];

        foreach ($rows as $row) {
            $count = (int) $row->aggregate;
            $channel = (string) $row->channel;
            $status = (string) $row->status;
            $isRetrying = (int) $row->is_retrying === 1;

            $total += $count;

            if (isset($byChannel[$channel])) {
                $byChannel[$channel]['total'] += $count;
            }

            if ($status === NotificationDelivery::STATUS_SENT) {
                $sent += $count;
                if (isset($byChannel[$channel])) {
                    $byChannel[$channel]['sent'] += $count;
                }
            } elseif ($status === NotificationDelivery::STATUS_SKIPPED) {
                $skipped += $count;
            } elseif (
                in_array($status, [NotificationDelivery::STATUS_PENDING, NotificationDelivery::STATUS_PROCESSING], true)
                || $isRetrying
            ) {
                $pendingOrRetrying += $count;
            } elseif ($status === NotificationDelivery::STATUS_FAILED) {
                $terminalFailed += $count;
                if (isset($byChannel[$channel])) {
                    $byChannel[$channel]['failed'] += $count;
                }
            }
        }

        $finalizedDenominator = $sent + $terminalFailed;
        $deliverySuccessRate = $finalizedDenominator > 0
            ? round(($sent / $finalizedDenominator) * 100, 2)
            : null;

        return [
            [
                'total' => $total,
                'sent' => $sent,
                'pending_or_retrying' => $pendingOrRetrying,
                'terminal_failed' => $terminalFailed,
                'skipped' => $skipped,
                'delivery_success_rate' => $deliverySuccessRate,
            ],
            [
                'by_status' => [
                    'sent' => $sent,
                    'pending_or_retrying' => $pendingOrRetrying,
                    'terminal_failed' => $terminalFailed,
                    'skipped' => $skipped,
                ],
                'by_channel' => $byChannel,
            ],
        ];
    }

    /**
     * Build bounded unified recent activity feed (max 15 items, newest first).
     *
     * @param  list<string>  $projectIds
     * @param  array<string, string>  $projectNamesById
     * @return list<array<string, mixed>>
     */
    protected function computeRecentActivity(array $projectIds, array $projectNamesById): array
    {
        $timelineItems = DB::table('incident_timeline_events')
            ->join('incidents', 'incidents.id', '=', 'incident_timeline_events.incident_id')
            ->whereIn('incidents.project_id', $projectIds)
            ->whereIn('incident_timeline_events.type', [
                IncidentTimelineEvent::TYPE_INCIDENT_CREATED,
                IncidentTimelineEvent::TYPE_REOPENED,
                IncidentTimelineEvent::TYPE_RESOLVED,
            ])
            ->orderByDesc('incident_timeline_events.created_at')
            ->orderByDesc('incident_timeline_events.id')
            ->limit(15)
            ->get([
                'incident_timeline_events.id',
                'incident_timeline_events.type',
                'incident_timeline_events.description',
                'incident_timeline_events.created_at',
                'incidents.id as incident_id',
                'incidents.project_id',
                'incidents.severity',
            ])
            ->map(function ($row) use ($projectNamesById) {
                $projectId = (string) $row->project_id;
                $type = match ($row->type) {
                    IncidentTimelineEvent::TYPE_INCIDENT_CREATED => 'incident_opened',
                    IncidentTimelineEvent::TYPE_REOPENED => 'incident_reopened',
                    IncidentTimelineEvent::TYPE_RESOLVED => 'incident_resolved',
                    default => (string) $row->type,
                };
                $timestamp = $row->created_at ? Carbon::parse($row->created_at, 'UTC') : now()->utc();

                return [
                    'id' => "timeline:{$row->id}",
                    'type' => $type,
                    'description' => (string) $row->description,
                    'severity_or_status' => $type === 'incident_resolved' ? 'resolved' : (string) $row->severity,
                    'project_id' => $projectId,
                    'project_name' => $projectNamesById[$projectId] ?? 'Unknown Project',
                    'url' => route('projects.incidents.show', [$projectId, (string) $row->incident_id]),
                    'occurred_at' => $timestamp->toISOString(),
                    '_sort_ts' => $timestamp->getTimestamp(),
                ];
            });

        $deliveryItems = DB::table('notification_deliveries')
            ->whereIn('project_id', $projectIds)
            ->where(function ($q) {
                $q->where('status', NotificationDelivery::STATUS_SENT)
                    ->orWhere(function ($f) {
                        $f->where('status', NotificationDelivery::STATUS_FAILED)
                            ->where(function ($t) {
                                $t->whereColumn('attempts', '>=', 'max_attempts')
                                    ->orWhereNull('next_retry_at');
                            });
                    });
            })
            ->orderByDesc(DB::raw('COALESCE(sent_at, last_attempted_at, created_at)'))
            ->orderByDesc('id')
            ->limit(15)
            ->get([
                'id',
                'project_id',
                'incident_id',
                'channel',
                'event_type',
                'status',
                'sent_at',
                'last_attempted_at',
                'created_at',
            ])
            ->map(function ($row) use ($projectNamesById) {
                $projectId = (string) $row->project_id;
                $isSent = $row->status === NotificationDelivery::STATUS_SENT;
                $channelLabel = strtoupper(str_replace('_', '-', (string) $row->channel));
                $rawTime = $row->sent_at ?? $row->last_attempted_at ?? $row->created_at;
                $timestamp = $rawTime ? Carbon::parse($rawTime, 'UTC') : now()->utc();

                return [
                    'id' => "delivery:{$row->id}",
                    'type' => $isSent ? 'notification_sent' : 'notification_failed',
                    'description' => $isSent
                        ? "{$channelLabel} alert delivered for {$row->event_type}."
                        : "{$channelLabel} alert permanently failed for {$row->event_type}.",
                    'severity_or_status' => $isSent ? 'sent' : 'failed',
                    'project_id' => $projectId,
                    'project_name' => $projectNamesById[$projectId] ?? 'Unknown Project',
                    'url' => route('projects.notifications.settings', [$projectId]),
                    'occurred_at' => $timestamp->toISOString(),
                    '_sort_ts' => $timestamp->getTimestamp(),
                ];
            });

        return $timelineItems
            ->concat($deliveryItems)
            ->sort(function (array $a, array $b) {
                if ($a['_sort_ts'] !== $b['_sort_ts']) {
                    return $b['_sort_ts'] <=> $a['_sort_ts'];
                }

                return strcmp($b['id'], $a['id']);
            })
            ->take(15)
            ->map(function (array $item) {
                unset($item['_sort_ts']);

                return $item;
            })
            ->values()
            ->all();
    }

    /**
     * Driver-portable SQL bucket expression (MariaDB/MySQL and SQLite).
     */
    protected function bucketSqlExpression(string $column, string $granularity): string
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            return $granularity === 'hour'
                ? "strftime('%Y-%m-%d %H:00:00', {$column})"
                : "strftime('%Y-%m-%d', {$column})";
        }

        return $granularity === 'hour'
            ? "DATE_FORMAT({$column}, '%Y-%m-%d %H:00:00')"
            : "DATE_FORMAT({$column}, '%Y-%m-%d')";
    }

    /**
     * Return zeroed/null payload when the user has no projects in scope.
     *
     * @param  list<array<string, string>>  $projectsList
     * @param  list<array{sql_key: string, bucket: string, label: string}>  $buckets
     * @return array<string, mixed>
     */
    protected function emptyPayload(
        array $projectsList,
        string $projectFilter,
        string $range,
        Carbon $periodStart,
        Carbon $periodEnd,
        string $granularity,
        array $buckets,
        Carbon $nowUtc
    ): array {
        return [
            'projects' => $projectsList,
            'filters' => [
                'project_id' => $projectFilter,
                'range' => $range,
            ],
            'period' => [
                'start' => $periodStart->toISOString(),
                'end' => $periodEnd->toISOString(),
                'range' => $range,
                'granularity' => $granularity,
                'timezone' => 'UTC',
                'current_bucket_is_partial' => true,
            ],
            'metric_definitions' => [
                'observed_success_rate' => 'Percentage of completed monitor checks returning HTTP 2xx-3xx in the selected period; not a guaranteed time-based SLA.',
                'avg_response_time_ms' => 'Mean response time in milliseconds across successful monitor checks only (is_up = true).',
                'mttr_seconds' => 'Mean Time to Resolve in seconds across individual resolution cycles closed in the selected period (with initial-to-final fallback when lifecycle timeline events are absent).',
                'delivery_success_rate' => 'Percentage of finalized notification deliveries that succeeded: sent / (sent + terminal_failed). Excludes pending, retrying, and skipped deliveries.',
            ],
            'current_state' => [
                'projects' => [
                    'total' => 0,
                    'healthy' => 0,
                    'degraded' => 0,
                    'critical' => 0,
                    'unknown' => 0,
                    'with_active_incidents' => 0,
                ],
                'errors' => ['unresolved_issues' => 0],
                'monitors' => ['total' => 0, 'healthy' => 0, 'degraded' => 0, 'down' => 0, 'paused' => 0, 'pending' => 0],
                'incidents' => ['active' => 0, 'open' => 0, 'acknowledged' => 0, 'active_critical' => 0, 'active_warning' => 0],
            ],
            'period_metrics' => [
                'errors' => ['error_events_count' => 0],
                'uptime' => [
                    'total_checks' => 0,
                    'successful_checks' => 0,
                    'observed_success_rate' => null,
                    'avg_response_time_ms' => null,
                ],
                'incidents' => [
                    'opened' => 0,
                    'resolved' => 0,
                    'mttr_seconds' => null,
                    'mttr_cycle_count' => 0,
                ],
                'notifications' => [
                    'total' => 0,
                    'sent' => 0,
                    'pending_or_retrying' => 0,
                    'terminal_failed' => 0,
                    'skipped' => 0,
                    'delivery_success_rate' => null,
                ],
            ],
            'charts' => [
                'error_trend' => array_map(fn ($b) => ['bucket' => $b['bucket'], 'label' => $b['label'], 'count' => 0], $buckets),
                'uptime_trend' => array_map(fn ($b) => ['bucket' => $b['bucket'], 'label' => $b['label'], 'total_checks' => 0, 'successful_checks' => 0, 'success_rate' => null], $buckets),
                'response_time_trend' => array_map(fn ($b) => ['bucket' => $b['bucket'], 'label' => $b['label'], 'avg_ms' => null], $buckets),
                'incident_trend' => array_map(fn ($b) => ['bucket' => $b['bucket'], 'label' => $b['label'], 'opened' => 0, 'resolved' => 0], $buckets),
                'notification_breakdown' => [
                    'by_status' => ['sent' => 0, 'pending_or_retrying' => 0, 'terminal_failed' => 0, 'skipped' => 0],
                    'by_channel' => [
                        NotificationDelivery::CHANNEL_IN_APP => ['total' => 0, 'sent' => 0, 'failed' => 0],
                        NotificationDelivery::CHANNEL_EMAIL => ['total' => 0, 'sent' => 0, 'failed' => 0],
                        NotificationDelivery::CHANNEL_WEBHOOK => ['total' => 0, 'sent' => 0, 'failed' => 0],
                    ],
                ],
            ],
            'project_health' => [],
            'recent_activity' => [],
            'last_calculated_at' => $nowUtc->toISOString(),
        ];
    }
}
