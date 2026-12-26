import { Link } from "@inertiajs/react";
import { Activity, Bug, Clock, CheckCircle2, AlertCircle, Trash2, ArrowUpRight } from "lucide-react";
import { formatTimestamp } from "./dataAdapter";

function SourceStatusBadge({ status }) {
    const normalized = String(status || "active").toLowerCase();

    if (normalized === "recovered") {
        return (
            <span className="inline-flex items-center gap-1 rounded-full border border-emerald-200 bg-emerald-50 px-2 py-0.5 text-[11px] font-semibold text-emerald-700 dark:border-emerald-800/60 dark:bg-emerald-950/40 dark:text-emerald-400">
                <CheckCircle2 size={11} aria-hidden="true" />
                <span>Recovered</span>
            </span>
        );
    }

    if (normalized === "dismissed") {
        return (
            <span className="inline-flex items-center gap-1 rounded-full border border-slate-200 bg-slate-100 px-2 py-0.5 text-[11px] font-semibold text-slate-600 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-400">
                <span>Dismissed</span>
            </span>
        );
    }

    return (
        <span className="inline-flex items-center gap-1 rounded-full border border-rose-200 bg-rose-50 px-2 py-0.5 text-[11px] font-semibold text-rose-700 dark:border-rose-800/60 dark:bg-rose-950/40 dark:text-rose-400">
            <AlertCircle size={11} aria-hidden="true" />
            <span>Active</span>
        </span>
    );
}

export default function IncidentSourceCard({ source }) {
    if (!source) return null;

    const isMonitor = source.source_type === "monitor";
    const isAvailable = Boolean(source.is_available && source.url);

    return (
        <div className="flex flex-col justify-between rounded-2xl border border-slate-200 bg-white p-5 shadow-2xs dark:border-gray-700 dark:bg-gray-800">
            <div>
                <div className="flex items-start justify-between gap-3">
                    <div className="flex items-center gap-3 min-w-0">
                        <div
                            className={`flex h-9 w-9 shrink-0 items-center justify-center rounded-xl ${
                                isMonitor
                                    ? "bg-indigo-50 text-indigo-600 dark:bg-indigo-950/60 dark:text-indigo-400"
                                    : "bg-rose-50 text-rose-600 dark:bg-rose-950/60 dark:text-rose-400"
                            }`}
                        >
                            {isMonitor ? (
                                <Activity size={18} aria-hidden="true" />
                            ) : (
                                <Bug size={18} aria-hidden="true" />
                            )}
                        </div>

                        <div className="min-w-0">
                            <span className="text-[11px] font-semibold uppercase tracking-wider text-slate-400 dark:text-gray-500">
                                {isMonitor ? "Uptime Monitor" : "Error Issue"}
                            </span>
                            <h4 className="truncate text-sm font-semibold text-slate-900 dark:text-gray-100">
                                {source.display_name || "Unknown Source"}
                            </h4>
                        </div>
                    </div>

                    <SourceStatusBadge status={source.status} />
                </div>

                {/* Source Timestamps */}
                <div className="mt-4 space-y-1.5 text-xs text-slate-500 dark:text-gray-400">
                    <div className="flex items-center gap-1.5">
                        <Clock size={12} className="shrink-0 text-slate-400" aria-hidden="true" />
                        <span>Triggered: {formatTimestamp(source.triggered_at)}</span>
                    </div>

                    {source.last_event_at && (
                        <div className="flex items-center gap-1.5">
                            <Clock size={12} className="shrink-0 text-slate-400" aria-hidden="true" />
                            <span>Last event: {formatTimestamp(source.last_event_at)}</span>
                        </div>
                    )}

                    {source.recovered_at && (
                        <div className="flex items-center gap-1.5 text-emerald-700 dark:text-emerald-400">
                            <CheckCircle2 size={12} className="shrink-0" aria-hidden="true" />
                            <span>Recovered: {formatTimestamp(source.recovered_at)}</span>
                        </div>
                    )}
                </div>
            </div>

            {/* Source Link or Deleted/Unavailable Notice */}
            <div className="mt-4 border-t border-slate-100 pt-3 dark:border-gray-700">
                {isAvailable ? (
                    <Link
                        href={source.url}
                        className="inline-flex items-center gap-1.5 text-xs font-semibold text-blue-600 hover:text-blue-700 focus:outline-none focus:underline dark:text-blue-400 dark:hover:text-blue-300"
                    >
                        <span>Inspect {isMonitor ? "Monitor" : "Error Issue"}</span>
                        <ArrowUpRight size={14} aria-hidden="true" />
                    </Link>
                ) : (
                    <div className="inline-flex items-center gap-1.5 text-xs text-slate-400 dark:text-gray-500">
                        <Trash2 size={13} aria-hidden="true" />
                        <span>Source deleted or unavailable</span>
                    </div>
                )}
            </div>
        </div>
    );
}
