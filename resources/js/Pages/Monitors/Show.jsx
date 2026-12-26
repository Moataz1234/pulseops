import { useState } from "react";
import { Head, Link, router, usePage } from "@inertiajs/react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import MonitorStatusBadge from "@/Components/PulseOps/Monitors/MonitorStatusBadge";
import MonitorCheckHistory from "@/Components/PulseOps/Monitors/MonitorCheckHistory";
import MonitorFormModal from "@/Components/PulseOps/Monitors/MonitorFormModal";
import { useRealtimeReload } from "@/Hooks/useRealtimeReload";
import {
    ArrowLeft,
    Globe,
    Edit,
    Pause,
    Play,
    Clock,
    Zap,
    Shield,
    Timer,
    CheckCircle2,
    XCircle,
    Activity,
    Loader2,
} from "lucide-react";

export default function Show({ auth, project, monitor, checks = [] }) {
    const userId = auth?.user?.id || usePage().props.auth?.user?.id || null;
    const [isEditModalOpen, setIsEditModalOpen] = useState(false);
    const [isActionProcessing, setIsActionProcessing] = useState(false);

    const projectId = project?.id || "";
    const monitorId = monitor?.id || "";
    const projectName = project?.name || "Project";

    useRealtimeReload({
        userId,
        channel: projectId ? `project.${projectId}` : null,
        event: ".monitors.updated",
        only: ["monitor", "checks"],
        shouldReload: (payload) => !payload?.monitor_id || String(payload.monitor_id) === String(monitorId),
        debounceMs: 1000,
        maxWaitMs: 4500,
        pauseReload: isEditModalOpen || isActionProcessing,
    });

    const monitorsIndexUrl =
        typeof route === "function" && route().has?.("projects.monitors.index") && projectId
            ? route("projects.monitors.index", projectId)
            : `/projects/${projectId}/monitors`;

    const projectShowUrl =
        typeof route === "function" && projectId
            ? route("projects.show", projectId)
            : `/projects/${projectId}`;

    const isPaused = monitor?.status === "paused" || monitor?.is_active === false;

    const handleTogglePause = () => {
        if (isActionProcessing || !projectId || !monitorId) return;

        const endpoint = isPaused
            ? (typeof route === "function" && route().has?.("projects.monitors.resume")
                ? route("projects.monitors.resume", { project: projectId, monitor: monitorId })
                : `/projects/${projectId}/monitors/${monitorId}/resume`)
            : (typeof route === "function" && route().has?.("projects.monitors.pause")
                ? route("projects.monitors.pause", { project: projectId, monitor: monitorId })
                : `/projects/${projectId}/monitors/${monitorId}/pause`);

        router.post(
            endpoint,
            {},
            {
                preserveScroll: true,
                onStart: () => setIsActionProcessing(true),
                onFinish: () => setIsActionProcessing(false),
            }
        );
    };

    const formattedLastChecked = monitor?.last_checked_at
        ? new Date(monitor.last_checked_at).toLocaleString("en-US", {
              year: "numeric",
              month: "short",
              day: "numeric",
              hour: "2-digit",
              minute: "2-digit",
              second: "2-digit",
          })
        : "Not checked yet";

    const formattedSslExpires = monitor?.ssl_expires_at
        ? new Date(monitor.ssl_expires_at).toLocaleDateString("en-US", {
              year: "numeric",
              month: "short",
              day: "numeric",
          })
        : "—";

    const responseTime =
        monitor?.last_response_time_ms !== null && monitor?.last_response_time_ms !== undefined
            ? `${Number(monitor.last_response_time_ms)} ms`
            : "—";

    const lastStatusCode = monitor?.last_status_code ? `HTTP ${monitor.last_status_code}` : "—";
    const method = String(monitor?.method || "GET").toUpperCase();
    const intervalMinutes = Number(monitor?.interval_minutes) || 5;
    const timeoutSeconds = Number(monitor?.timeout_seconds) || 10;
    const consecutiveFailures = Number(monitor?.consecutive_failures) || 0;
    const consecutiveSuccesses = Number(monitor?.consecutive_successes) || 0;

    return (
        <AuthenticatedLayout
            header={
                <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                    <div className="flex items-center gap-4">
                        <Link
                            href={monitorsIndexUrl}
                            className="inline-flex h-9 w-9 items-center justify-center rounded-xl border border-slate-200 bg-white text-slate-500 shadow-2xs transition hover:bg-slate-50 hover:text-slate-800 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-400 dark:hover:bg-gray-700 dark:hover:text-gray-200"
                            aria-label="Back to monitors list"
                        >
                            <ArrowLeft size={18} />
                        </Link>

                        <div>
                            {/* Breadcrumbs */}
                            <nav aria-label="Breadcrumb" className="flex items-center gap-1.5 text-xs text-slate-500 dark:text-gray-400">
                                <Link
                                    href={typeof route === "function" ? route("projects.index") : "/projects"}
                                    className="hover:underline"
                                >
                                    Projects
                                </Link>
                                <span>/</span>
                                <Link href={projectShowUrl} className="hover:underline">
                                    {projectName}
                                </Link>
                                <span>/</span>
                                <Link href={monitorsIndexUrl} className="hover:underline">
                                    Monitors
                                </Link>
                                <span>/</span>
                                <span className="font-semibold text-slate-800 dark:text-gray-200">
                                    {monitor?.name || "Monitor"}
                                </span>
                            </nav>

                            <div className="mt-1 flex flex-wrap items-center gap-3">
                                <h1 className="text-xl font-bold tracking-tight text-gray-900 dark:text-gray-100">
                                    {monitor?.name || "Monitor Details"}
                                </h1>
                                <span className="rounded bg-slate-100 px-2 py-0.5 font-mono text-xs font-bold text-slate-700 dark:bg-gray-700 dark:text-gray-300">
                                    {method}
                                </span>
                                <MonitorStatusBadge status={monitor?.status} />
                            </div>
                        </div>
                    </div>

                    {/* Actions: Pause/Resume and Edit */}
                    <div className="flex items-center gap-3">
                        <button
                            type="button"
                            onClick={handleTogglePause}
                            disabled={isActionProcessing}
                            className={`inline-flex items-center gap-1.5 rounded-xl border px-3.5 py-2 text-xs font-semibold shadow-2xs transition disabled:opacity-50 ${
                                isPaused
                                    ? "border-emerald-300 bg-emerald-50 text-emerald-700 hover:bg-emerald-100 dark:border-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300"
                                    : "border-slate-300 bg-white text-slate-700 hover:bg-slate-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700"
                            }`}
                        >
                            {isActionProcessing ? (
                                <>
                                    <Loader2 size={14} className="animate-spin" />
                                    <span>Processing...</span>
                                </>
                            ) : isPaused ? (
                                <>
                                    <Play size={14} />
                                    <span>Resume Monitor</span>
                                </>
                            ) : (
                                <>
                                    <Pause size={14} />
                                    <span>Pause Monitor</span>
                                </>
                            )}
                        </button>

                        <button
                            type="button"
                            onClick={() => setIsEditModalOpen(true)}
                            className="inline-flex items-center gap-1.5 rounded-xl bg-blue-600 px-3.5 py-2 text-xs font-semibold text-white shadow-xs transition hover:bg-blue-700 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:ring-offset-2 dark:bg-blue-600 dark:hover:bg-blue-500"
                        >
                            <Edit size={14} />
                            <span>Edit</span>
                        </button>
                    </div>
                </div>
            }
        >
            <Head title={`${monitor?.name || "Monitor"} — Uptime Monitoring`} />

            <div className="py-8">
                <div className="mx-auto max-w-7xl space-y-6 px-4 sm:px-6 lg:px-8">
                    {/* Target URL Banner */}
                    <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-2xs dark:border-gray-700 dark:bg-gray-800">
                        <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                            <div>
                                <span className="text-xs font-medium uppercase tracking-wider text-slate-400 dark:text-gray-500">
                                    Target Endpoint
                                </span>
                                <div className="mt-1 flex items-center gap-2">
                                    <Globe size={16} className="text-blue-500 shrink-0" />
                                    <span className="font-mono text-sm font-semibold text-slate-800 break-all select-all dark:text-gray-100">
                                        {monitor?.url}
                                    </span>
                                </div>
                            </div>

                            <a
                                href={monitor?.url}
                                target="_blank"
                                rel="noreferrer noopener"
                                className="inline-flex items-center gap-1 text-xs font-medium text-blue-600 hover:underline dark:text-blue-400"
                            >
                                <span>Open URL</span>
                                <span>↗</span>
                            </a>
                        </div>
                    </div>

                    {/* Operational Overview Grid */}
                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        {/* Current Status */}
                        <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-2xs dark:border-gray-700 dark:bg-gray-800">
                            <span className="text-xs font-medium text-slate-500 dark:text-gray-400">Status</span>
                            <div className="mt-2 flex items-center gap-2">
                                <MonitorStatusBadge status={monitor?.status} />
                            </div>
                        </div>

                        {/* Last Response Time */}
                        <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-2xs dark:border-gray-700 dark:bg-gray-800">
                            <div className="flex items-center gap-1.5 text-xs font-medium text-slate-500 dark:text-gray-400">
                                <Zap size={14} className="text-amber-500" />
                                <span>Last Response Time</span>
                            </div>
                            <p className="mt-2 font-mono text-xl font-bold text-slate-900 dark:text-gray-100">
                                {responseTime}
                            </p>
                        </div>

                        {/* Last HTTP Status */}
                        <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-2xs dark:border-gray-700 dark:bg-gray-800">
                            <div className="flex items-center gap-1.5 text-xs font-medium text-slate-500 dark:text-gray-400">
                                <Activity size={14} className="text-slate-400" />
                                <span>Last HTTP Status</span>
                            </div>
                            <p className="mt-2 font-mono text-xl font-bold text-slate-900 dark:text-gray-100">
                                {lastStatusCode}
                            </p>
                        </div>

                        {/* Last Check Timestamp */}
                        <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-2xs dark:border-gray-700 dark:bg-gray-800">
                            <div className="flex items-center gap-1.5 text-xs font-medium text-slate-500 dark:text-gray-400">
                                <Clock size={14} className="text-slate-400" />
                                <span>Last Checked</span>
                            </div>
                            <p className="mt-2 text-xs font-semibold text-slate-800 dark:text-gray-200">
                                {formattedLastChecked}
                            </p>
                        </div>
                    </div>

                    {/* Secondary Metrics / Configuration Grid */}
                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        {/* Check Interval */}
                        <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-2xs dark:border-gray-700 dark:bg-gray-800">
                            <div className="flex items-center gap-1.5 text-xs font-medium text-slate-500 dark:text-gray-400">
                                <Timer size={14} className="text-slate-400" />
                                <span>Check Interval</span>
                            </div>
                            <p className="mt-2 text-sm font-semibold text-slate-900 dark:text-gray-100">
                                Every {intervalMinutes} minutes
                            </p>
                        </div>

                        {/* Timeout */}
                        <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-2xs dark:border-gray-700 dark:bg-gray-800">
                            <div className="flex items-center gap-1.5 text-xs font-medium text-slate-500 dark:text-gray-400">
                                <Clock size={14} className="text-slate-400" />
                                <span>Request Timeout</span>
                            </div>
                            <p className="mt-2 text-sm font-semibold text-slate-900 dark:text-gray-100">
                                {timeoutSeconds} seconds
                            </p>
                        </div>

                        {/* SSL Expiration */}
                        <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-2xs dark:border-gray-700 dark:bg-gray-800">
                            <div className="flex items-center gap-1.5 text-xs font-medium text-slate-500 dark:text-gray-400">
                                <Shield size={14} className="text-slate-400" />
                                <span>SSL Certificate</span>
                            </div>
                            <p className="mt-2 text-sm font-semibold text-slate-900 dark:text-gray-100">
                                {formattedSslExpires}
                            </p>
                        </div>

                        {/* Consecutive Status */}
                        <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-2xs dark:border-gray-700 dark:bg-gray-800">
                            <div className="flex items-center gap-1.5 text-xs font-medium text-slate-500 dark:text-gray-400">
                                <CheckCircle2 size={14} className="text-slate-400" />
                                <span>Streak</span>
                            </div>
                            <div className="mt-2 text-xs font-semibold text-slate-800 dark:text-gray-200">
                                {consecutiveFailures > 0 ? (
                                    <span className="text-rose-600 dark:text-rose-400 font-bold">
                                        {consecutiveFailures} consecutive failure{consecutiveFailures === 1 ? "" : "s"}
                                    </span>
                                ) : (
                                    <span className="text-emerald-600 dark:text-emerald-400">
                                        {consecutiveSuccesses} consecutive check{consecutiveSuccesses === 1 ? "" : "s"}
                                    </span>
                                )}
                            </div>
                        </div>
                    </div>

                    {/* Recent Check History Section */}
                    <div>
                        <div className="mb-4">
                            <h2 className="text-base font-bold text-slate-900 dark:text-gray-100">
                                Execution History
                            </h2>
                            <p className="text-xs text-slate-500 dark:text-gray-400">
                                Individual HTTP check results recorded by the uptime monitor.
                            </p>
                        </div>

                        <MonitorCheckHistory checks={checks} />
                    </div>
                </div>
            </div>

            {/* Edit Monitor Modal */}
            <MonitorFormModal
                open={isEditModalOpen}
                onClose={() => setIsEditModalOpen(false)}
                projectId={projectId}
                monitor={monitor}
            />
        </AuthenticatedLayout>
    );
}
