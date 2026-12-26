import { AlertOctagon, AlertTriangle } from "lucide-react";

export default function IncidentSeverityBadge({ severity = "warning", className = "" }) {
    const normalized = String(severity || "warning").toLowerCase();

    if (normalized === "critical") {
        return (
            <span
                className={`inline-flex items-center gap-1.5 rounded-full border border-rose-300 bg-rose-100/80 px-2.5 py-0.5 text-xs font-bold uppercase tracking-wide text-rose-800 dark:border-rose-800/70 dark:bg-rose-950/70 dark:text-rose-300 ${className}`}
            >
                <AlertOctagon size={13} className="shrink-0 text-rose-600 dark:text-rose-400" aria-hidden="true" />
                <span>Critical</span>
            </span>
        );
    }

    return (
        <span
            className={`inline-flex items-center gap-1.5 rounded-full border border-amber-300 bg-amber-100/70 px-2.5 py-0.5 text-xs font-bold uppercase tracking-wide text-amber-800 dark:border-amber-800/70 dark:bg-amber-950/70 dark:text-amber-300 ${className}`}
        >
            <AlertTriangle size={13} className="shrink-0 text-amber-600 dark:text-amber-400" aria-hidden="true" />
            <span>Warning</span>
        </span>
    );
}
