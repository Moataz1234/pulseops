import { Eye, CheckCircle2 } from "lucide-react";

export default function IncidentActions({
    actions,
    onAcknowledgeClick,
    onResolveClick,
}) {
    const canAcknowledge = Boolean(actions?.can_acknowledge);
    const canResolve = Boolean(actions?.can_resolve);

    if (!canAcknowledge && !canResolve) {
        return null;
    }

    return (
        <div className="flex flex-wrap items-center gap-3">
            {canAcknowledge && (
                <button
                    type="button"
                    onClick={onAcknowledgeClick}
                    className="inline-flex items-center gap-1.5 rounded-xl border border-amber-300 bg-amber-50 px-3.5 py-2 text-xs font-semibold text-amber-800 shadow-2xs transition hover:bg-amber-100 focus:outline-none focus:ring-2 focus:ring-amber-500 dark:border-amber-800 dark:bg-amber-950/60 dark:text-amber-300 dark:hover:bg-amber-900/60"
                >
                    <Eye size={14} aria-hidden="true" />
                    <span>Acknowledge</span>
                </button>
            )}

            {canResolve && (
                <button
                    type="button"
                    onClick={onResolveClick}
                    className="inline-flex items-center gap-1.5 rounded-xl bg-emerald-600 px-3.5 py-2 text-xs font-semibold text-white shadow-xs transition hover:bg-emerald-700 focus:outline-none focus:ring-2 focus:ring-emerald-500 focus:ring-offset-2 dark:bg-emerald-600 dark:hover:bg-emerald-500 dark:focus:ring-offset-gray-900"
                >
                    <CheckCircle2 size={14} aria-hidden="true" />
                    <span>Resolve Incident</span>
                </button>
            )}
        </div>
    );
}
