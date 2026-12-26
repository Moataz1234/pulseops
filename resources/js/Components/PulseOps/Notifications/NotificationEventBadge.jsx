import { AlertOctagon, RotateCcw, CheckCircle2, Bell } from "lucide-react";

export default function NotificationEventBadge({ eventType, className = "" }) {
    const normalized = String(eventType || "").toLowerCase();

    switch (normalized) {
        case "incident_opened":
            return (
                <span
                    className={`inline-flex items-center gap-1.5 rounded-full border border-rose-200 bg-rose-50 px-2.5 py-0.5 text-xs font-semibold text-rose-700 dark:border-rose-800/60 dark:bg-rose-950/40 dark:text-rose-400 ${className}`}
                >
                    <AlertOctagon size={12} className="shrink-0" aria-hidden="true" />
                    <span>Incident Opened</span>
                </span>
            );

        case "incident_reopened":
            return (
                <span
                    className={`inline-flex items-center gap-1.5 rounded-full border border-amber-200 bg-amber-50 px-2.5 py-0.5 text-xs font-semibold text-amber-700 dark:border-amber-800/60 dark:bg-amber-950/40 dark:text-amber-300 ${className}`}
                >
                    <RotateCcw size={12} className="shrink-0" aria-hidden="true" />
                    <span>Incident Reopened</span>
                </span>
            );

        case "incident_resolved":
            return (
                <span
                    className={`inline-flex items-center gap-1.5 rounded-full border border-emerald-200 bg-emerald-50 px-2.5 py-0.5 text-xs font-semibold text-emerald-700 dark:border-emerald-800/60 dark:bg-emerald-950/40 dark:text-emerald-400 ${className}`}
                >
                    <CheckCircle2 size={12} className="shrink-0" aria-hidden="true" />
                    <span>Incident Resolved</span>
                </span>
            );

        default: {
            const label = normalized
                ? normalized.replace(/_/g, " ").replace(/\b\w/g, (c) => c.toUpperCase())
                : "Alert";

            return (
                <span
                    className={`inline-flex items-center gap-1.5 rounded-full border border-slate-200 bg-slate-100 px-2.5 py-0.5 text-xs font-semibold text-slate-600 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-300 ${className}`}
                >
                    <Bell size={12} className="shrink-0" aria-hidden="true" />
                    <span>{label}</span>
                </span>
            );
        }
    }
}
