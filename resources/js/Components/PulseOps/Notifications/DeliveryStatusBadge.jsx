import { Clock, Loader2, CheckCircle2, XCircle, Slash, RotateCw } from "lucide-react";

export default function DeliveryStatusBadge({
    status = "pending",
    nextRetryAt = null,
    attempts = 0,
    maxAttempts = 0,
    className = "",
}) {
    const normalized = String(status || "pending").toLowerCase();

    switch (normalized) {
        case "sent":
            return (
                <span
                    role="status"
                    className={`inline-flex items-center gap-1.5 rounded-full border border-emerald-200 bg-emerald-50 px-2.5 py-0.5 text-xs font-semibold text-emerald-700 dark:border-emerald-800/60 dark:bg-emerald-950/40 dark:text-emerald-400 ${className}`}
                >
                    <CheckCircle2 size={12} className="shrink-0" aria-hidden="true" />
                    <span>Sent</span>
                </span>
            );

        case "processing":
            return (
                <span
                    role="status"
                    className={`inline-flex items-center gap-1.5 rounded-full border border-blue-200 bg-blue-50 px-2.5 py-0.5 text-xs font-semibold text-blue-700 dark:border-blue-800/60 dark:bg-blue-950/40 dark:text-blue-300 ${className}`}
                >
                    <Loader2 size={12} className="shrink-0 animate-spin" aria-hidden="true" />
                    <span>Processing</span>
                </span>
            );

        case "failed": {
            const awaitingRetry = Boolean(nextRetryAt) && (maxAttempts === 0 || attempts < maxAttempts);

            return (
                <span
                    role="status"
                    className={`inline-flex items-center gap-1.5 rounded-full border px-2.5 py-0.5 text-xs font-semibold ${
                        awaitingRetry
                            ? "border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800/60 dark:bg-amber-950/40 dark:text-amber-300"
                            : "border-rose-200 bg-rose-50 text-rose-700 dark:border-rose-800/60 dark:bg-rose-950/40 dark:text-rose-400"
                    } ${className}`}
                >
                    {awaitingRetry ? (
                        <>
                            <RotateCw size={12} className="shrink-0" aria-hidden="true" />
                            <span>Failed (Retry Scheduled)</span>
                        </>
                    ) : (
                        <>
                            <XCircle size={12} className="shrink-0" aria-hidden="true" />
                            <span>Failed (Terminal)</span>
                        </>
                    )}
                </span>
            );
        }

        case "skipped":
            return (
                <span
                    role="status"
                    className={`inline-flex items-center gap-1.5 rounded-full border border-slate-200 bg-slate-100 px-2.5 py-0.5 text-xs font-semibold text-slate-600 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-400 ${className}`}
                >
                    <Slash size={12} className="shrink-0" aria-hidden="true" />
                    <span>Skipped</span>
                </span>
            );

        case "pending":
        default:
            return (
                <span
                    role="status"
                    className={`inline-flex items-center gap-1.5 rounded-full border border-sky-200 bg-sky-50 px-2.5 py-0.5 text-xs font-semibold text-sky-700 dark:border-sky-800/60 dark:bg-sky-950/40 dark:text-sky-400 ${className}`}
                >
                    <Clock size={12} className="shrink-0" aria-hidden="true" />
                    <span>Pending</span>
                </span>
            );
    }
}
