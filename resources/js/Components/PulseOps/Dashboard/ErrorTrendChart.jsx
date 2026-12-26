import {
    ResponsiveContainer,
    AreaChart,
    Area,
    XAxis,
    YAxis,
    CartesianGrid,
    Tooltip,
} from "recharts";
import { AlertTriangle } from "lucide-react";

function CustomTooltip({ active, payload, label }) {
    if (!active || !payload || payload.length === 0) return null;
    const item = payload[0];
    return (
        <div className="rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs shadow-lg dark:border-gray-700 dark:bg-gray-900">
            <p className="font-semibold text-slate-700 dark:text-gray-200">{label}</p>
            <p className="mt-1 font-mono text-rose-600 dark:text-rose-400">
                {item.value !== null && item.value !== undefined
                    ? `${Number(item.value).toLocaleString()} error event${Number(item.value) === 1 ? "" : "s"}`
                    : "No data"}
            </p>
        </div>
    );
}

export default function ErrorTrendChart({ data = [] }) {
    const hasData = Array.isArray(data) && data.length > 0;

    return (
        <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-2xs dark:border-gray-700 dark:bg-gray-800">
            <div className="mb-4 flex items-start justify-between gap-3">
                <div>
                    <h3 className="text-sm font-bold text-slate-900 dark:text-gray-100">
                        Error Events Trend
                    </h3>
                    <p className="mt-0.5 text-xs text-slate-500 dark:text-gray-400">
                        Volume of ingested exception events per time bucket
                    </p>
                </div>
                <div className="flex h-8 w-8 shrink-0 items-center justify-center rounded-xl bg-rose-50 text-rose-600 dark:bg-rose-950/60 dark:text-rose-400">
                    <AlertTriangle size={16} aria-hidden="true" />
                </div>
            </div>

            {!hasData ? (
                <div className="flex h-60 items-center justify-center rounded-xl border border-dashed border-slate-200 bg-slate-50/60 text-xs text-slate-500 dark:border-gray-700 dark:bg-gray-900/40 dark:text-gray-400">
                    No error trend buckets available for this period.
                </div>
            ) : (
                <div className="h-60 w-full" role="img" aria-label="Area chart showing error events over time">
                    <ResponsiveContainer width="100%" height="100%">
                        <AreaChart data={data} margin={{ top: 8, right: 12, left: -12, bottom: 0 }}>
                            <CartesianGrid strokeDasharray="3 3" stroke="#94a3b8" strokeOpacity={0.2} />
                            <XAxis
                                dataKey="label"
                                tick={{ fontSize: 11, fill: "#64748b" }}
                                tickLine={false}
                                axisLine={false}
                            />
                            <YAxis
                                allowDecimals={false}
                                tick={{ fontSize: 11, fill: "#64748b" }}
                                tickLine={false}
                                axisLine={false}
                            />
                            <Tooltip content={<CustomTooltip />} />
                            <Area
                                type="monotone"
                                dataKey="count"
                                name="Error Events"
                                stroke="#e11d48"
                                strokeWidth={2}
                                fill="#e11d48"
                                fillOpacity={0.12}
                                isAnimationActive={false}
                                connectNulls={false}
                            />
                        </AreaChart>
                    </ResponsiveContainer>
                </div>
            )}
        </div>
    );
}
