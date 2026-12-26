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
import { CheckCircle2 } from "lucide-react";

function CustomTooltip({ active, payload, label }) {
    if (!active || !payload || payload.length === 0) return null;
    const item = payload[0];
    const row = item?.payload || {};
    return (
        <div className="rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs shadow-lg dark:border-gray-700 dark:bg-gray-900">
            <p className="font-semibold text-slate-700 dark:text-gray-200">{label}</p>
            <p className="mt-1 font-mono text-emerald-600 dark:text-emerald-400">
                {item.value !== null && item.value !== undefined
                    ? `${Number(item.value).toFixed(1)}% (${row.successful_checks ?? 0}/${row.total_checks ?? 0} checks)`
                    : "No checks observed"}
            </p>
        </div>
    );
}

export default function UptimeTrendChart({ data = [] }) {
    const hasData = Array.isArray(data) && data.some((d) => d.rate !== null && d.rate !== undefined);

    return (
        <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-2xs dark:border-gray-700 dark:bg-gray-800">
            <div className="mb-4 flex items-start justify-between gap-3">
                <div>
                    <h3 className="text-sm font-bold text-slate-900 dark:text-gray-100">
                        Observed Check Success Rate
                    </h3>
                    <p className="mt-0.5 text-xs text-slate-500 dark:text-gray-400">
                        Completed HTTP 2xx–3xx checks per bucket (not a time-based SLA; gaps indicate no checks)
                    </p>
                </div>
                <div className="flex h-8 w-8 shrink-0 items-center justify-center rounded-xl bg-emerald-50 text-emerald-600 dark:bg-emerald-950/60 dark:text-emerald-400">
                    <CheckCircle2 size={16} aria-hidden="true" />
                </div>
            </div>

            {!hasData ? (
                <div className="flex h-60 items-center justify-center rounded-xl border border-dashed border-slate-200 bg-slate-50/60 text-xs text-slate-500 dark:border-gray-700 dark:bg-gray-900/40 dark:text-gray-400">
                    No observed monitor checks for this period.
                </div>
            ) : (
                <div className="h-60 w-full" role="img" aria-label="Line chart showing observed monitor check success rate">
                    <ResponsiveContainer width="100%" height="100%">
                        <LineChart data={data} margin={{ top: 8, right: 12, left: -12, bottom: 0 }}>
                            <CartesianGrid strokeDasharray="3 3" stroke="#94a3b8" strokeOpacity={0.2} />
                            <XAxis
                                dataKey="label"
                                tick={{ fontSize: 11, fill: "#64748b" }}
                                tickLine={false}
                                axisLine={false}
                            />
                            <YAxis
                                domain={[0, 100]}
                                unit="%"
                                tick={{ fontSize: 11, fill: "#64748b" }}
                                tickLine={false}
                                axisLine={false}
                            />
                            <Tooltip content={<CustomTooltip />} />
                            <Legend wrapperStyle={{ fontSize: "11px" }} />
                            <Line
                                type="monotone"
                                dataKey="rate"
                                name="Observed Success Rate (%)"
                                stroke="#059669"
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
