import { AlertTriangle, CheckCircle2, Zap, Clock, Send } from "lucide-react";
import MetricCard from "./MetricCard";
import { formatDuration, formatMilliseconds, formatPercentage } from "./dataAdapter";

export default function PeriodMetrics({ periodMetrics, metricDefinitions, range = "24h" }) {
    const rangeLabel =
        range === "24h" ? "last 24 hours" : range === "30d" ? "last 30 days" : "last 7 days";

    const errors = periodMetrics?.errors || {};
    const uptime = periodMetrics?.uptime || {};
    const incidents = periodMetrics?.incidents || {};
    const notifications = periodMetrics?.notifications || {};
    const defs = metricDefinitions || {};

    return (
        <section aria-labelledby="period-metrics-heading" className="space-y-3">
            <div className="flex flex-wrap items-baseline justify-between gap-2">
                <h2
                    id="period-metrics-heading"
                    className="text-sm font-bold uppercase tracking-wider text-slate-700 dark:text-gray-200"
                >
                    Selected Period Metrics
                </h2>
                <span className="text-xs text-slate-500 dark:text-gray-400">
                    Aggregated over the {rangeLabel} (UTC)
                </span>
            </div>

            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-5">
                <MetricCard
                    label="Error Events"
                    value={
                        errors.error_events_count !== null && errors.error_events_count !== undefined
                            ? errors.error_events_count.toLocaleString()
                            : "N/A"
                    }
                    icon={AlertTriangle}
                    iconClass="bg-rose-50 text-rose-600 dark:bg-rose-950/60 dark:text-rose-400"
                    description="Ingested exception events in period"
                />

                <MetricCard
                    label="Observed Check Success"
                    value={formatPercentage(uptime.observed_success_rate)}
                    icon={CheckCircle2}
                    iconClass="bg-emerald-50 text-emerald-600 dark:bg-emerald-950/60 dark:text-emerald-400"
                    description={defs.observed_success_rate}
                    breakdowns={[
                        { label: "passed", value: uptime.successful_checks },
                        { label: "total checks", value: uptime.total_checks },
                    ]}
                />

                <MetricCard
                    label="Avg Response Time"
                    value={formatMilliseconds(uptime.avg_response_time_ms)}
                    icon={Zap}
                    iconClass="bg-amber-50 text-amber-600 dark:bg-amber-950/60 dark:text-amber-400"
                    description={defs.avg_response_time_ms}
                />

                <MetricCard
                    label="Incident Resolution (MTTR)"
                    value={formatDuration(incidents.mttr_seconds)}
                    icon={Clock}
                    iconClass="bg-blue-50 text-blue-600 dark:bg-blue-950/60 dark:text-blue-400"
                    description={defs.mttr_seconds}
                    breakdowns={[
                        { label: "cycles", value: incidents.mttr_cycle_count },
                        { label: "opened", value: incidents.opened },
                        { label: "resolved", value: incidents.resolved },
                    ]}
                />

                <MetricCard
                    label="Delivery Success Rate"
                    value={formatPercentage(notifications.delivery_success_rate)}
                    icon={Send}
                    iconClass="bg-indigo-50 text-indigo-600 dark:bg-indigo-950/60 dark:text-indigo-400"
                    description={defs.delivery_success_rate}
                    breakdowns={[
                        { label: "sent", value: notifications.sent },
                        { label: "failed", value: notifications.terminal_failed },
                        { label: "total", value: notifications.total },
                    ]}
                />
            </div>
        </section>
    );
}
