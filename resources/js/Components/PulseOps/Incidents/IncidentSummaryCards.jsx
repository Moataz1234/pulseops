import { AlertCircle, Eye, CheckCircle2, AlertOctagon, AlertTriangle } from "lucide-react";
import { normalizeSummary } from "./dataAdapter";

export default function IncidentSummaryCards({ summary }) {
    const counts = normalizeSummary(summary);

    const cards = [
        {
            label: "Open",
            value: counts.open,
            icon: AlertCircle,
            iconClass: "bg-rose-50 text-rose-600 dark:bg-rose-950/60 dark:text-rose-400",
            valueClass: counts.open > 0 ? "text-rose-600 dark:text-rose-400" : "text-slate-900 dark:text-gray-100",
            subtext: "awaiting triage",
        },
        {
            label: "Acknowledged",
            value: counts.acknowledged,
            icon: Eye,
            iconClass: "bg-amber-50 text-amber-600 dark:bg-amber-950/60 dark:text-amber-400",
            valueClass: "text-amber-600 dark:text-amber-400",
            subtext: "in progress",
        },
        {
            label: "Resolved",
            value: counts.resolved,
            icon: CheckCircle2,
            iconClass: "bg-emerald-50 text-emerald-600 dark:bg-emerald-950/60 dark:text-emerald-400",
            valueClass: "text-emerald-600 dark:text-emerald-400",
            subtext: "closed",
        },
        {
            label: "Active Critical",
            value: counts.active_critical,
            icon: AlertOctagon,
            iconClass: "bg-rose-100 text-rose-700 dark:bg-rose-950/80 dark:text-rose-300",
            valueClass: counts.active_critical > 0 ? "text-rose-700 dark:text-rose-300" : "text-slate-900 dark:text-gray-100",
            subtext: "open or acked",
        },
        {
            label: "Active Warning",
            value: counts.active_warning,
            icon: AlertTriangle,
            iconClass: "bg-amber-100 text-amber-700 dark:bg-amber-950/80 dark:text-amber-300",
            valueClass: counts.active_warning > 0 ? "text-amber-700 dark:text-amber-300" : "text-slate-900 dark:text-gray-100",
            subtext: "open or acked",
        },
    ];

    return (
        <div className="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-5">
            {cards.map((card) => {
                const Icon = card.icon;
                return (
                    <div
                        key={card.label}
                        className="rounded-2xl border border-slate-200 bg-white p-4 shadow-2xs dark:border-gray-700 dark:bg-gray-800"
                    >
                        <div className="flex items-center justify-between gap-2">
                            <span className="text-xs font-medium text-slate-600 dark:text-gray-300">
                                {card.label}
                            </span>
                            <div className={`flex h-7 w-7 shrink-0 items-center justify-center rounded-lg ${card.iconClass}`}>
                                <Icon size={15} aria-hidden="true" />
                            </div>
                        </div>
                        <div className="mt-2 flex items-baseline gap-2">
                            <span className={`text-2xl font-bold tracking-tight ${card.valueClass}`}>
                                {card.value.toLocaleString()}
                            </span>
                            <span className="text-[11px] text-slate-400 dark:text-gray-500">
                                {card.subtext}
                            </span>
                        </div>
                    </div>
                );
            })}
        </div>
    );
}
