import { Link } from "@inertiajs/react";
import MonitorStatusBadge from "./MonitorStatusBadge";
import { Globe, Clock, Zap, ChevronRight, Timer } from "lucide-react";

export default function MonitorCard({ monitor, project }) {
    if (!monitor) return null;

    const projectId = project?.id || "";
    const monitorId = monitor?.id || "";

    const detailUrl =
        typeof route === "function" && route().has?.("projects.monitors.show")
            ? route("projects.monitors.show", { project: projectId, monitor: monitorId })
            : `/projects/${projectId}/monitors/${monitorId}`;

    const formattedLastChecked = monitor.last_checked_at
        ? new Date(monitor.last_checked_at).toLocaleString("en-US", {
              month: "short",
              day: "numeric",
              hour: "2-digit",
              minute: "2-digit",
          })
        : "Not checked yet";

    const responseTime =
        monitor.last_response_time_ms !== null && monitor.last_response_time_ms !== undefined
            ? `${Number(monitor.last_response_time_ms)} ms`
            : "—";

    const method = String(monitor.method || "GET").toUpperCase();
    const intervalMinutes = Number(monitor.interval_minutes) || 5;

    return (
        <div className="group relative rounded-2xl border border-slate-200/90 bg-white p-5 shadow-2xs transition-all duration-150 hover:border-slate-300 hover:shadow-sm dark:border-gray-700 dark:bg-gray-800 dark:hover:border-gray-600">
            <div className="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
                {/* Main Monitor Info */}
                <div className="min-w-0 flex-1">
                    <div className="flex flex-wrap items-center gap-2.5">
                        <h3 className="font-semibold text-slate-900 group-hover:text-blue-600 dark:text-gray-100 dark:group-hover:text-blue-400">
                            <Link href={detailUrl} className="focus:outline-none focus:underline">
                                {monitor.name || "Untitled Monitor"}
                            </Link>
                        </h3>

                        <span className="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-[10px] font-bold text-slate-600 dark:bg-gray-700 dark:text-gray-300">
                            {method}
                        </span>

                        <MonitorStatusBadge status={monitor.status} />
                    </div>

                    {/* Target URL */}
                    <div className="mt-1.5 flex items-center gap-1.5 text-xs text-slate-500 dark:text-gray-400">
                        <Globe size={13} className="shrink-0 text-slate-400 dark:text-gray-500" />
                        <span className="font-mono truncate select-all">{monitor.url}</span>
                    </div>

                    {/* Interval & Last Checked metadata */}
                    <div className="mt-3.5 flex flex-wrap items-center gap-x-4 gap-y-1.5 text-xs text-slate-400 dark:text-gray-500">
                        <span className="inline-flex items-center gap-1">
                            <Timer size={13} className="text-slate-400" />
                            <span>Interval: every {intervalMinutes}m</span>
                        </span>

                        <span className="inline-flex items-center gap-1">
                            <Clock size={13} className="text-slate-400" />
                            <span>Checked: {formattedLastChecked}</span>
                        </span>
                    </div>
                </div>

                {/* Response Time & Link */}
                <div className="flex items-center justify-between gap-4 border-t border-slate-100 pt-3 sm:flex-col sm:items-end sm:border-t-0 sm:pt-0 dark:border-gray-700">
                    <div className="inline-flex items-center gap-1.5 rounded-lg bg-slate-100 px-2.5 py-1 text-xs font-semibold text-slate-700 dark:bg-gray-700 dark:text-gray-300">
                        <Zap size={13} className="text-amber-500" />
                        <span>Latency: {responseTime}</span>
                    </div>

                    <Link
                        href={detailUrl}
                        aria-label={`View monitor details for ${monitor.name}`}
                        className="inline-flex items-center gap-1 text-xs font-medium text-blue-600 hover:text-blue-700 focus:outline-none focus:underline dark:text-blue-400 dark:hover:text-blue-300"
                    >
                        <span>Details</span>
                        <ChevronRight size={14} />
                    </Link>
                </div>
            </div>
        </div>
    );
}
