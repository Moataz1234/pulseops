import { useState, useEffect, useMemo, useRef } from "react";
import { Head, router, usePage } from "@inertiajs/react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import DashboardFilters from "@/Components/PulseOps/Dashboard/DashboardFilters";
import CurrentStateOverview from "@/Components/PulseOps/Dashboard/CurrentStateOverview";
import PeriodMetrics from "@/Components/PulseOps/Dashboard/PeriodMetrics";
import ErrorTrendChart from "@/Components/PulseOps/Dashboard/ErrorTrendChart";
import UptimeTrendChart from "@/Components/PulseOps/Dashboard/UptimeTrendChart";
import ResponseTimeChart from "@/Components/PulseOps/Dashboard/ResponseTimeChart";
import IncidentTrendChart from "@/Components/PulseOps/Dashboard/IncidentTrendChart";
import NotificationBreakdownChart from "@/Components/PulseOps/Dashboard/NotificationBreakdownChart";
import ProjectHealthTable from "@/Components/PulseOps/Dashboard/ProjectHealthTable";
import RecentActivity from "@/Components/PulseOps/Dashboard/RecentActivity";
import DashboardEmptyState from "@/Components/PulseOps/Dashboard/DashboardEmptyState";
import { useRealtimeReload } from "@/Hooks/useRealtimeReload";
import {
    normalizeProjects,
    normalizeFilters,
    normalizePeriod,
    normalizeMetricDefinitions,
    normalizeCurrentState,
    normalizePeriodMetrics,
    normalizeCharts,
    normalizeProjectHealth,
    normalizeRecentActivity,
    formatUtcTimestamp,
    formatGranularityLabel,
} from "@/Components/PulseOps/Dashboard/dataAdapter";
import { Calendar } from "lucide-react";

export default function Dashboard({
    projects,
    filters,
    period,
    metric_definitions,
    current_state,
    period_metrics,
    charts,
    project_health,
    recent_activity,
    last_calculated_at = null,
}) {
    const userId = usePage().props.auth?.user?.id || null;
    const [isLoading, setIsLoading] = useState(false);
    const lastUrgentEventMsRef = useRef(0);

    const projectList = useMemo(() => normalizeProjects(projects), [projects]);
    const normalizedFilters = useMemo(() => normalizeFilters(filters), [filters]);
    const normalizedPeriod = useMemo(() => normalizePeriod(period), [period]);
    const normalizedDefs = useMemo(() => normalizeMetricDefinitions(metric_definitions), [metric_definitions]);
    const normalizedCurrentState = useMemo(() => normalizeCurrentState(current_state), [current_state]);
    const normalizedPeriodMetrics = useMemo(() => normalizePeriodMetrics(period_metrics), [period_metrics]);
    const normalizedCharts = useMemo(() => normalizeCharts(charts), [charts]);
    const healthRows = useMemo(() => normalizeProjectHealth(project_health), [project_health]);
    const activityList = useMemo(() => normalizeRecentActivity(recent_activity), [recent_activity]);

    const dashboardReloadProps = [
        "current_state",
        "period_metrics",
        "charts",
        "project_health",
        "recent_activity",
        "last_calculated_at",
        "period",
    ];

    const matchesSelectedProject = (payload) => {
        if (!payload?.project_id || normalizedFilters.project_id === "all") {
            return true;
        }
        return String(payload.project_id) === String(normalizedFilters.project_id);
    };

    // Urgent state transitions (backend invalidates the 45s cache immediately)
    const { scheduleFollowUp, cancelFollowUp } = useRealtimeReload({
        userId,
        channel: userId ? `user.${userId}` : null,
        event: ".user.updated",
        only: dashboardReloadProps,
        shouldReload: (payload) =>
            payload?.scope === "dashboard_urgent" && matchesSelectedProject(payload),
        debounceMs: 1500,
        maxWaitMs: 4000,
        pauseReload: isLoading,
        onReloadScheduled: (payload) => {
            const eventMs = payload?.occurred_at ? new Date(payload.occurred_at).getTime() : Date.now();
            lastUrgentEventMsRef.current = Number.isNaN(eventMs) ? Date.now() : eventMs;
        },
        onAfterReload: (page) => {
            const nextCalculatedAt = page?.props?.last_calculated_at;
            if (!nextCalculatedAt || !lastUrgentEventMsRef.current) return;
            const calcMs = new Date(nextCalculatedAt).getTime();
            const eventMs = lastUrgentEventMsRef.current;
            lastUrgentEventMsRef.current = 0;

            // If a concurrent cache refill returned a snapshot older than the urgent event, schedule one bounded follow-up
            if (!Number.isNaN(calcMs) && calcMs + 1000 < eventMs) {
                scheduleBoundedFollowUp(nextCalculatedAt);
            }
        },
    });

    const scheduleBoundedFollowUp = (calculatedAtIso) => {
        if (!calculatedAtIso) return;
        const calculatedMs = new Date(calculatedAtIso).getTime();
        if (Number.isNaN(calculatedMs)) return;

        const ageMs = Date.now() - calculatedMs;
        if (ageMs >= 0 && ageMs < 45000) {
            const waitMs = Math.max(5000, 46000 - ageMs);
            scheduleFollowUp(dashboardReloadProps, waitMs);
        }
    };

    // High-frequency telemetry (respects 45s cache TTL with 30s throttle + single post-TTL reconciliation)
    useRealtimeReload({
        userId,
        channel: userId ? `user.${userId}` : null,
        event: ".user.updated",
        only: dashboardReloadProps,
        shouldReload: (payload) =>
            payload?.scope === "dashboard_telemetry" && matchesSelectedProject(payload),
        debounceMs: 2000,
        maxWaitMs: 30000,
        throttleMs: 30000,
        pauseReload: isLoading,
        reconcileOnReconnect: false,
        onReloadScheduled: () => {
            scheduleBoundedFollowUp(last_calculated_at);
        },
    });

    useEffect(() => {
        lastUrgentEventMsRef.current = 0;
        cancelFollowUp();
        return () => {
            cancelFollowUp();
        };
    }, [normalizedFilters.project_id, normalizedFilters.range, cancelFollowUp]);

    const dashboardUrl =
        typeof route === "function" && route().has?.("dashboard")
            ? route("dashboard")
            : "/dashboard";

    const navigateDashboard = (nextProjectId, nextRange) => {
        if (isLoading) return;

        cancelFollowUp();

        const query = {};
        if (nextProjectId && nextProjectId !== "all") {
            query.project_id = nextProjectId;
        }
        if (nextRange) {
            query.range = nextRange;
        }

        router.get(dashboardUrl, query, {
            preserveState: true,
            preserveScroll: true,
            onStart: () => setIsLoading(true),
            onFinish: () => setIsLoading(false),
        });
    };

    const handleRefresh = () => {
        if (isLoading) return;
        cancelFollowUp();
        router.reload({
            preserveScroll: true,
            onStart: () => setIsLoading(true),
            onFinish: () => setIsLoading(false),
        });
    };

    const hasNoProjects =
        projectList.length === 0 && normalizedCurrentState.projects.total === 0;

    return (
        <AuthenticatedLayout
            header={
                <div className="space-y-3">
                    <div className="flex flex-wrap items-baseline justify-between gap-2">
                        <div>
                            <h1 className="text-xl font-bold tracking-tight text-gray-900 dark:text-gray-100">
                                Overview
                            </h1>
                            <p className="mt-0.5 text-xs text-gray-500 dark:text-gray-400">
                                Operational snapshot, reliability trends, and project health across PulseOps.
                            </p>
                        </div>
                    </div>

                    <DashboardFilters
                        projects={projectList}
                        projectId={normalizedFilters.project_id}
                        range={normalizedFilters.range}
                        lastCalculatedAt={last_calculated_at}
                        isLoading={isLoading}
                        onProjectChange={(nextProject) =>
                            navigateDashboard(nextProject, normalizedFilters.range)
                        }
                        onRangeChange={(nextRange) =>
                            navigateDashboard(normalizedFilters.project_id, nextRange)
                        }
                        onRefresh={handleRefresh}
                    />
                </div>
            }
        >
            <Head title="Dashboard Overview" />

            <div className="py-6">
                <div className="mx-auto max-w-7xl space-y-6 px-4 sm:px-6 lg:px-8">
                    {hasNoProjects ? (
                        <DashboardEmptyState
                            title="No projects registered yet"
                            description="Create your first project to begin tracking errors, monitoring uptime endpoints, correlating incidents, and viewing analytics."
                            showProjectsLink
                        />
                    ) : (
                        <>
                            {/* Current State Snapshot */}
                            <CurrentStateOverview currentState={normalizedCurrentState} />

                            {/* Selected Period Context Bar */}
                            {normalizedPeriod.start && normalizedPeriod.end && (
                                <div className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-slate-200/80 bg-white px-4 py-2.5 text-xs text-slate-600 shadow-2xs dark:border-gray-700 dark:bg-gray-800 dark:text-gray-300">
                                    <span className="inline-flex items-center gap-1.5">
                                        <Calendar size={13} className="text-slate-400" aria-hidden="true" />
                                        <span>
                                            Window:{" "}
                                            <strong className="font-mono text-slate-800 dark:text-gray-100">
                                                {formatUtcTimestamp(normalizedPeriod.start)}
                                            </strong>{" "}
                                            to{" "}
                                            <strong className="font-mono text-slate-800 dark:text-gray-100">
                                                {formatUtcTimestamp(normalizedPeriod.end)}
                                            </strong>
                                        </span>
                                    </span>

                                    <div className="flex flex-wrap items-center gap-3 text-[11px] text-slate-500 dark:text-gray-400">
                                        {normalizedPeriod.granularity && (
                                            <span>
                                                Granularity: {formatGranularityLabel(normalizedPeriod.granularity)} ({normalizedPeriod.timezone})
                                            </span>
                                        )}
                                        {normalizedPeriod.current_bucket_is_partial && (
                                            <span className="rounded-md bg-slate-100 px-2 py-0.5 font-medium text-slate-600 dark:bg-gray-700 dark:text-gray-300">
                                                Current bucket in progress
                                            </span>
                                        )}
                                    </div>
                                </div>
                            )}

                            {/* Selected Period Metrics */}
                            <PeriodMetrics
                                periodMetrics={normalizedPeriodMetrics}
                                metricDefinitions={normalizedDefs}
                                range={normalizedFilters.range}
                            />

                            {/* Analytics Charts Grid */}
                            <section aria-labelledby="analytics-charts-heading" className="space-y-3">
                                <div>
                                    <h2
                                        id="analytics-charts-heading"
                                        className="text-sm font-bold uppercase tracking-wider text-slate-700 dark:text-gray-200"
                                    >
                                        Analytics Trends
                                    </h2>
                                </div>

                                <div className="grid grid-cols-1 gap-4 lg:grid-cols-2">
                                    <ErrorTrendChart data={normalizedCharts.error_trend} />
                                    <IncidentTrendChart data={normalizedCharts.incident_trend} />
                                    <UptimeTrendChart data={normalizedCharts.uptime_trend} />
                                    <ResponseTimeChart data={normalizedCharts.response_time_trend} />
                                </div>

                                <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
                                    <div className="lg:col-span-1">
                                        <NotificationBreakdownChart data={normalizedCharts.notification_breakdown} />
                                    </div>
                                    <div className="lg:col-span-2">
                                        <RecentActivity activities={activityList} />
                                    </div>
                                </div>
                            </section>

                            {/* Project Health Table */}
                            <ProjectHealthTable projects={healthRows} />
                        </>
                    )}
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
