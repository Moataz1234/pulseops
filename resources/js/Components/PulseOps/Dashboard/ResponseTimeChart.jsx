import {
    ResponsiveContainer,
    LineChart,
    Line,
    XAxis,
    YAxis,
    CartesianGrid,
    Tooltip,
    Legend,
} from "recharts";
import { Zap } from "lucide-react";

function CustomTooltip({ active, payload, label }) {
    if (!active || !payload || payload.length === 0) return null;
    const item = payload[0];
    return (
        <div className="rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs shadow-lg dark:border-gray-700 dark:bg-gray-900">
            <p className="font-semibold text-slate-700 dark:text-gray-200">{label}</p>
            <p className="mt-1 font-mono text-amber-600 dark:text-amber-400">
                {item.value !== null && item.value !== undefined
                    ? `${Math.round(Number(item.value)).toLocaleString()} ms`
                    : "No checks observed"}
            </p>
        </div>
    );
}

export default function ResponseTimeChart({ data = [] }) {
    const hasData = Array.isArray(data) && data.some((d) => d.avg_ms !== null && d.avg_ms !== undefined);

    return (
        <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-2xs dark:border-gray-700 dark:bg-gray-800">
            <div className="mb-4 flex items-start justify-between gap-3">
                <div>
                    <h3 className="text-sm font-bold text-slate-900 dark:text-gray-100">
                        Average Response Time
                    </h3>
                    <p className="mt-0.5 text-xs text-slate-500 dark:text-gray-400">
                        Mean endpoint latency in milliseconds (gaps indicate no observed checks)
                    </p>
                </div>
                <div className="flex h-8 w-8 shrink-0 items-center justify-center rounded-xl bg-amber-50 text-amber-600 dark:bg-amber-950/60 dark:text-amber-400">
                    <Zap size={16} aria-hidden="true" />
                </div>
            </div>

            {!hasData ? (
                <div className="flex h-60 items-center justify-center rounded-xl border border-dashed border-slate-200 bg-slate-50/60 text-xs text-slate-500 dark:border-gray-700 dark:bg-gray-900/40 dark:text-gray-400">
                    No latency measurements available for this period.
                </div>
            ) : (
                <div className="h-60 w-full" role="img" aria-label="Line chart showing average response time in milliseconds">
                    <ResponsiveContainer width="100%" height="100%">
                        <LineChart data={data} margin={{ top: 8, right: 12, left: -6, bottom: 0 }}>
                            <CartesianGrid strokeDasharray="3 3" stroke="#94a3b8" strokeOpacity={0.2} />
                            <XAxis
                                dataKey="label"
                                tick={{ fontSize: 11, fill: "#64748b" }}
                                tickLine={false}
                                axisLine={false}
                            />
                            <YAxis
                                unit=" ms"
                                tick={{ fontSize: 11, fill: "#64748b" }}
                                tickLine={false}
                                axisLine={false}
                            />
                            <Tooltip content={<CustomTooltip />} />
                            <Legend wrapperStyle={{ fontSize: "11px" }} />
                            <Line
                                type="monotone"
                                dataKey="avg_ms"
                                name="Avg Latency (ms)"
                                stroke="#d97706"
                                strokeWidth={2}
                                dot={{ r: 2.5 }}
                                activeDot={{ r: 4 }}
                                connectNulls={false}
                                isAnimationActive={false}
                            />
                        </LineChart>
                    </ResponsiveContainer>
                </div>
            )}
        </div>
    );
}
