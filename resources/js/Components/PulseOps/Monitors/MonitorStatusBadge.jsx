import { CheckCircle2, AlertTriangle, XCircle, PauseCircle, Clock } from "lucide-react";

export default function MonitorStatusBadge({ status = "pending", className = "" }) {
    const normalizedStatus = String(status || "pending").toLowerCase();

    switch (normalizedStatus) {
        case "healthy":
            return (
                <span
                    role="status"
                    className={`inline-flex items-center gap-1.5 rounded-full border border-emerald-200 bg-emerald-50 px-2.5 py-0.5 text-xs font-semibold text-emerald-700 dark:border-emerald-800/60 dark:bg-emerald-950/40 dark:text-emerald-400 ${className}`}
                >
                    <CheckCircle2 size={13} className="shrink-0 text-emerald-600 dark:text-emerald-400" />
                    <span>Healthy</span>
                </span>
            );

        case "degraded":
            return (
                <span
                    role="status"
                    className={`inline-flex items-center gap-1.5 rounded-full border border-amber-200 bg-amber-50 px-2.5 py-0.5 text-xs font-semibold text-amber-700 dark:border-amber-800/60 dark:bg-amber-950/40 dark:text-amber-400 ${className}`}
                >
                    <AlertTriangle size={13} className="shrink-0 text-amber-600 dark:text-amber-400" />
                    <span>Degraded</span>
                </span>
            );

        case "down":
            return (
                <span
                    role="status"
                    className={`inline-flex items-center gap-1.5 rounded-full border border-rose-200 bg-rose-50 px-2.5 py-0.5 text-xs font-semibold text-rose-700 dark:border-rose-800/60 dark:bg-rose-950/40 dark:text-rose-400 ${className}`}
                >
                    <XCircle size={13} className="shrink-0 text-rose-600 dark:text-rose-400" />
                    <span>Down</span>
                </span>
            );

        case "paused":
            return (
                <span
                    role="status"
                    className={`inline-flex items-center gap-1.5 rounded-full border border-slate-200 bg-slate-100 px-2.5 py-0.5 text-xs font-semibold text-slate-600 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-400 ${className}`}
                >
                    <PauseCircle size={13} className="shrink-0 text-slate-500 dark:text-gray-400" />
                    <span>Paused</span>
                </span>
            );

        case "pending":
        default:
            return (
                <span
                    role="status"
                    className={`inline-flex items-center gap-1.5 rounded-full border border-sky-200 bg-sky-50 px-2.5 py-0.5 text-xs font-semibold text-sky-700 dark:border-sky-800/60 dark:bg-sky-950/40 dark:text-sky-400 ${className}`}
                >
                    <Clock size={13} className="shrink-0 text-sky-600 dark:text-sky-400" />
                    <span>Not checked yet</span>
                </span>
            );
    }
}
