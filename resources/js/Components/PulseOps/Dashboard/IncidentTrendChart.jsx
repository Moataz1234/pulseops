import {
    ResponsiveContainer,
    BarChart,
    Bar,
    XAxis,
    YAxis,
    CartesianGrid,
    Tooltip,
    Legend,
} from "recharts";
import { AlertOctagon } from "lucide-react";

function CustomTooltip({ active, payload, label }) {
    if (!active || !payload || payload.length === 0) return null;
    return (
        <div className="rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs shadow-lg dark:border-gray-700 dark:bg-gray-900">
            <p className="font-semibold text-slate-700 dark:text-gray-200">{label}</p>
            <div className="mt-1 space-y-0.5 font-mono">
                {payload.map((entry) => (
                    <p key={entry.dataKey} style={{ color: entry.color }}>
                        {entry.name}: {Number(entry.value || 0).toLocaleString()}
                    </p>
                ))}
            </div>
        </div>
    );
}

export default function IncidentTrendChart({ data = [] }) {
    const hasData = Array.isArray(data) && data.length > 0;

    return (
        <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-2xs dark:border-gray-700 dark:bg-gray-800">
            <div className="mb-4 flex items-start justify-between gap-3">
                <div>
                    <h3 className="text-sm font-bold text-slate-900 dark:text-gray-100">
                        Incidents Opened vs Resolved
                    </h3>
                    <p className="mt-0.5 text-xs text-slate-500 dark:text-gray-400">
                        Grouped comparison of incident lifecycle activity per bucket
                    </p>
                </div>
                <div className="flex h-8 w-8 shrink-0 items-center justify-center rounded-xl bg-amber-50 text-amber-600 dark:bg-amber-950/60 dark:text-amber-400">
                    <AlertOctagon size={16} aria-hidden="true" />
                </div>
            </div>

            {!hasData ? (
                <div className="flex h-60 items-center justify-center rounded-xl border border-dashed border-slate-200 bg-slate-50/60 text-xs text-slate-500 dark:border-gray-700 dark:bg-gray-900/40 dark:text-gray-400">
                    No incident activity recorded for this period.
                </div>
            ) : (
                <div className="h-60 w-full" role="img" aria-label="Grouped bar chart comparing opened and resolved incidents">
                    <ResponsiveContainer width="100%" height="100%">
                        <BarChart data={data} margin={{ top: 8, right: 12, left: -12, bottom: 0 }}>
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
                            <Legend wrapperStyle={{ fontSize: "11px" }} />
                            <Bar
                                dataKey="opened"
                                name="Opened"
                                fill="#e11d48"
                                radius={[4, 4, 0, 0]}
                                isAnimationActive={false}
                            />
                            <Bar
                                dataKey="resolved"
                                name="Resolved"
                                fill="#059669"
                                radius={[4, 4, 0, 0]}
                                isAnimationActive={false}
                            />
                        </BarChart>
                    </ResponsiveContainer>
                </div>
            )}
        </div>
    );
}
