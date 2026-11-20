import { AlertCircle, CheckCircle2, Ban } from "lucide-react";

export default function ErrorStatusBadge({ status = "unresolved", className = "" }) {
    const normalizedStatus = String(status || "unresolved").toLowerCase();

    switch (normalizedStatus) {
        case "resolved":
            return (
                <span
                    role="status"
                    className={`inline-flex items-center gap-1.5 rounded-full border border-emerald-200 bg-emerald-50 px-2.5 py-0.5 text-xs font-semibold text-emerald-700 dark:border-emerald-800/60 dark:bg-emerald-950/40 dark:text-emerald-400 ${className}`}
                >
                    <CheckCircle2 size={13} className="shrink-0 text-emerald-600 dark:text-emerald-400" />
                    <span>Resolved</span>
                </span>
            );

        case "ignored":
            return (
                <span
                    role="status"
                    className={`inline-flex items-center gap-1.5 rounded-full border border-slate-200 bg-slate-100 px-2.5 py-0.5 text-xs font-semibold text-slate-600 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-400 ${className}`}
                >
                    <Ban size={13} className="shrink-0 text-slate-500 dark:text-gray-400" />
                    <span>Ignored</span>
                </span>
            );

        case "unresolved":
        default:
            return (
                <span
                    role="status"
                    className={`inline-flex items-center gap-1.5 rounded-full border border-rose-200 bg-rose-50 px-2.5 py-0.5 text-xs font-semibold text-rose-700 dark:border-rose-800/60 dark:bg-rose-950/40 dark:text-rose-400 ${className}`}
                >
                    <AlertCircle size={13} className="shrink-0 text-rose-600 dark:text-rose-400" />
                    <span>Unresolved</span>
                </span>
            );
    }
}
