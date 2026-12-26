import {
    ResponsiveContainer,
    PieChart,
    Pie,
    Cell,
    Tooltip,
    Legend,
} from "recharts";
import { Send } from "lucide-react";

const STATUS_COLORS = {
    sent: "#059669",
    pending_or_retrying: "#0284c7",
    terminal_failed: "#e11d48",
    skipped: "#64748b",
};

const STATUS_LABELS = {
    sent: "Sent",
    pending_or_retrying: "Pending / Retrying",
    terminal_failed: "Terminal Failed",
    skipped: "Skipped",
};

const CHANNEL_LABELS = {
    in_app: "In-App",
    email: "Email",
    webhook: "Webhook",
};

function CustomTooltip({ active, payload }) {
    if (!active || !payload || payload.length === 0) return null;
    const item = payload[0];
    return (
        <div className="rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs shadow-lg dark:border-gray-700 dark:bg-gray-900">
            <p className="font-semibold text-slate-800 dark:text-gray-100">{item.name}</p>
            <p className="mt-0.5 font-mono text-slate-600 dark:text-gray-300">
                {Number(item.value || 0).toLocaleString()} deliver{Number(item.value) === 1 ? "y" : "ies"}
            </p>
        </div>
    );
}

export default function NotificationBreakdownChart({ data }) {
    const byStatus = Array.isArray(data?.by_status) ? data.by_status : [];
    const byChannel = Array.isArray(data?.by_channel) ? data.by_channel : [];

    const chartData = byStatus
        .filter((d) => d && d.count > 0)
        .map((d) => ({
            status: d.status,
            name: STATUS_LABELS[d.status] || String(d.status),
            value: d.count,
            color: STATUS_COLORS[d.status] || "#94a3b8",
        }));

    const hasData = chartData.length > 0;
    const hasChannelTotals = byChannel.some((ch) => ch.total > 0);

    return (
        <div className="flex h-full flex-col justify-between rounded-2xl border border-slate-200 bg-white p-5 shadow-2xs dark:border-gray-700 dark:bg-gray-800">
            <div>
                <div className="mb-4 flex items-start justify-between gap-3">
                    <div>
                        <h3 className="text-sm font-bold text-slate-900 dark:text-gray-100">
                            Notification Delivery Breakdown
                        </h3>
                        <p className="mt-0.5 text-xs text-slate-500 dark:text-gray-400">
                            Status &amp; channel distribution in the selected period
                        </p>
                    </div>
                    <div className="flex h-8 w-8 shrink-0 items-center justify-center rounded-xl bg-indigo-50 text-indigo-600 dark:bg-indigo-950/60 dark:text-indigo-400">
                        <Send size={16} aria-hidden="true" />
                    </div>
                </div>

                {!hasData ? (
                    <div className="flex h-60 items-center justify-center rounded-xl border border-dashed border-slate-200 bg-slate-50/60 text-xs text-slate-500 dark:border-gray-700 dark:bg-gray-900/40 dark:text-gray-400">
                        No notification deliveries recorded for this period.
                    </div>
                ) : (
                    <div className="h-60 w-full" role="img" aria-label="Donut chart showing notification delivery status breakdown">
                        <ResponsiveContainer width="100%" height="100%">
                            <PieChart>
                                <Pie
                                    data={chartData}
                                    dataKey="value"
                                    nameKey="name"
                                    cx="50%"
                                    cy="50%"
                                    innerRadius={52}
                                    outerRadius={78}
                                    paddingAngle={2}
                                    isAnimationActive={false}
                                >
                                    {chartData.map((entry) => (
                                        <Cell key={entry.status} fill={entry.color} />
                                    ))}
                                </Pie>
                                <Tooltip content={<CustomTooltip />} />
                                <Legend wrapperStyle={{ fontSize: "11px" }} />
                            </PieChart>
                        </ResponsiveContainer>
                    </div>
                )}
            </div>

            {hasChannelTotals && (
                <div className="mt-4 grid grid-cols-3 gap-2 border-t border-slate-100 pt-3 text-center text-[11px] dark:border-gray-700">
                    {byChannel.map((ch) => (
                        <div key={ch.channel} className="rounded-lg bg-slate-50 p-2 dark:bg-gray-900/50">
                            <span className="block font-semibold text-slate-700 dark:text-gray-200">
                                {CHANNEL_LABELS[ch.channel] || ch.channel}
                            </span>
                            <span className="mt-0.5 block font-mono text-slate-500 dark:text-gray-400">
                                {ch.sent}/{ch.total} sent
                            </span>
                        </div>
                    ))}
                </div>
            )}
        </div>
    );
}
