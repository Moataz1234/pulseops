import { FolderKanban, Bug, AlertOctagon, XCircle } from "lucide-react";
import MetricCard from "./MetricCard";

export default function CurrentStateOverview({ currentState }) {
    const formatCount = (value) => (value === null || value === undefined ? "N/A" : value.toLocaleString());

    const projects = currentState?.projects || {};
    const errors = currentState?.errors || {};
    const monitors = currentState?.monitors || {};
    const incidents = currentState?.incidents || {};

    return (
        <section aria-labelledby="current-state-heading" className="space-y-3">
            <div className="flex flex-wrap items-baseline justify-between gap-2">
                <h2
                    id="current-state-heading"
                    className="text-sm font-bold uppercase tracking-wider text-slate-700 dark:text-gray-200"
                >
                    Current State
                </h2>
                <span className="text-xs text-slate-500 dark:text-gray-400">
                    Live snapshot independent of selected time range
                </span>
            </div>

            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <MetricCard
                    label="Total Projects"
                    value={formatCount(projects.total)}
                    icon={FolderKanban}
                    iconClass="bg-blue-50 text-blue-600 dark:bg-blue-950/60 dark:text-blue-400"
                    breakdowns={[
                        { label: "healthy", value: projects.healthy },
                        { label: "degraded", value: projects.degraded },
                        { label: "critical", value: projects.critical },
                        { label: "unknown", value: projects.unknown },
                    ]}
                />

                <MetricCard
                    label="Unresolved Issues"
                    value={formatCount(errors.unresolved_issues)}
                    icon={Bug}
                    iconClass="bg-rose-50 text-rose-600 dark:bg-rose-950/60 dark:text-rose-400"
                    valueClass={
                        errors.unresolved_issues > 0
                            ? "text-rose-600 dark:text-rose-400"
                            : "text-slate-900 dark:text-gray-100"
                    }
                    description="Currently open grouped exception issues"
                />

                <MetricCard
                    label="Active Incidents"
                    value={formatCount(incidents.active)}
                    icon={AlertOctagon}
                    iconClass="bg-amber-50 text-amber-600 dark:bg-amber-950/60 dark:text-amber-400"
                    valueClass={
                        incidents.active > 0
                            ? "text-amber-600 dark:text-amber-400"
                            : "text-slate-900 dark:text-gray-100"
                    }
                    breakdowns={[
                        { label: "open", value: incidents.open },
                        { label: "ack", value: incidents.acknowledged },
                        { label: "critical", value: incidents.active_critical },
                        { label: "warning", value: incidents.active_warning },
                    ]}
                />

                <MetricCard
                    label="Down Monitors"
                    value={formatCount(monitors.down)}
                    icon={XCircle}
                    iconClass="bg-rose-50 text-rose-600 dark:bg-rose-950/60 dark:text-rose-400"
                    valueClass={
                        monitors.down > 0
                            ? "text-rose-600 dark:text-rose-400"
                            : "text-slate-900 dark:text-gray-100"
                    }
                    breakdowns={[
                        { label: "total", value: monitors.total },
                        { label: "healthy", value: monitors.healthy },
                        { label: "degraded", value: monitors.degraded },
                        { label: "paused", value: monitors.paused },
                        { label: "pending", value: monitors.pending },
                    ]}
                />
            </div>
        </section>
    );
}
