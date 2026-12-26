import { AlertCircle, Eye, CheckCircle2 } from "lucide-react";

export default function IncidentStatusBadge({ status = "open", className = "" }) {
    const normalized = String(status || "open").toLowerCase();

    switch (normalized) {
        case "acknowledged":
            return (
                <span
                    role="status"
                    className={`inline-flex items-center gap-1.5 rounded-full border border-amber-200 bg-amber-50 px-2.5 py-0.5 text-xs font-semibold text-amber-700 dark:border-amber-800/60 dark:bg-amber-950/40 dark:text-amber-300 ${className}`}
                >
                    <Eye size={13} className="shrink-0 text-amber-600 dark:text-amber-400" aria-hidden="true" />
                    <span>Acknowledged</span>
                </span>
            );

        case "resolved":
            return (
                <span
                    role="status"
                    className={`inline-flex items-center gap-1.5 rounded-full border border-emerald-200 bg-emerald-50 px-2.5 py-0.5 text-xs font-semibold text-emerald-700 dark:border-emerald-800/60 dark:bg-emerald-950/40 dark:text-emerald-400 ${className}`}
                >
                    <CheckCircle2 size={13} className="shrink-0 text-emerald-600 dark:text-emerald-400" aria-hidden="true" />
                    <span>Resolved</span>
                </span>
            );

        case "open":
        default:
            return (
                <span
                    role="status"
                    className={`inline-flex items-center gap-1.5 rounded-full border border-rose-200 bg-rose-50 px-2.5 py-0.5 text-xs font-semibold text-rose-700 dark:border-rose-800/60 dark:bg-rose-950/40 dark:text-rose-400 ${className}`}
                >
                    <AlertCircle size={13} className="shrink-0 text-rose-600 dark:text-rose-400" aria-hidden="true" />
                    <span>Open</span>
                </span>
            );
    }
}
