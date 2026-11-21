import { Activity, CheckCircle2, AlertTriangle, XCircle, Clock, Zap } from "lucide-react";
import { normalizeChecks } from "./dataAdapter";

export default function MonitorCheckHistory({ checks = [] }) {
    const checkList = normalizeChecks(checks);

    if (checkList.length === 0) {
        return (
            <div className="rounded-2xl border border-dashed border-slate-200 bg-white p-8 text-center text-xs text-slate-500 shadow-2xs dark:border-gray-700 dark:bg-gray-800 dark:text-gray-400">
                <Activity size={28} className="mx-auto mb-2.5 text-slate-400 dark:text-gray-500" />
                <p className="font-semibold text-slate-700 dark:text-gray-300">
                    No check history recorded yet
                </p>
                <p className="mt-1 text-slate-400 dark:text-gray-500">
                    Checks will appear here once the background scheduler executes a health probe on this endpoint.
                </p>
            </div>
        );
    }

    return (
        <div className="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-2xs dark:border-gray-700 dark:bg-gray-800">
            <div className="border-b border-slate-100 bg-slate-50/70 px-5 py-3 text-xs font-semibold text-slate-700 dark:border-gray-700 dark:bg-gray-900/60 dark:text-gray-300">
                <span>Execution History ({checkList.length} recorded)</span>
            </div>

            <div className="divide-y divide-slate-100 text-xs dark:divide-gray-700">
                {checkList.map((check, index) => {
                    const statusType = check.statusType || (check.isUp ? "up" : "down");
                    const statusCode = check.statusCode ? `HTTP ${check.statusCode}` : "No response";
                    const responseTime =
                        check.responseTimeMs !== null && check.responseTimeMs !== undefined
                            ? `${check.responseTimeMs} ms`
                            : "—";

                    const formattedTime = check.checkedAt
                        ? new Date(check.checkedAt).toLocaleString("en-US", {
                              month: "short",
                              day: "numeric",
                              hour: "2-digit",
                              minute: "2-digit",
                              second: "2-digit",
                          })
                        : "Unknown";

                    return (
                        <div
                            key={check.id || index}
                            className="flex flex-col gap-2.5 p-4 sm:flex-row sm:items-center sm:justify-between transition-colors hover:bg-slate-50/80 dark:hover:bg-gray-750"
                        >
                            <div className="flex items-start gap-3">
                                {statusType === "up" ? (
                                    <div className="flex h-8 w-8 shrink-0 items-center justify-center rounded-xl bg-emerald-50 text-emerald-600 dark:bg-emerald-950/60 dark:text-emerald-400">
                                        <CheckCircle2 size={16} />
                                    </div>
                                ) : statusType === "degraded" ? (
                                    <div className="flex h-8 w-8 shrink-0 items-center justify-center rounded-xl bg-amber-50 text-amber-600 dark:bg-amber-950/60 dark:text-amber-400">
                                        <AlertTriangle size={16} />
                                    </div>
                                ) : (
                                    <div className="flex h-8 w-8 shrink-0 items-center justify-center rounded-xl bg-rose-50 text-rose-600 dark:bg-rose-950/60 dark:text-rose-400">
                                        <XCircle size={16} />
                                    </div>
                                )}

                                <div>
                                    <div className="flex flex-wrap items-center gap-2">
                                        <span
                                            className={`font-mono text-xs font-bold ${
                                                statusType === "up"
                                                    ? "text-emerald-700 dark:text-emerald-400"
                                                    : statusType === "degraded"
                                                    ? "text-amber-700 dark:text-amber-400"
                                                    : "text-rose-700 dark:text-rose-400"
                                            }`}
                                        >
                                            {statusCode}
                                        </span>
                                        <span className="text-slate-400 dark:text-gray-500">•</span>
                                        <span className="text-slate-600 dark:text-gray-300 font-medium">
                                            {statusType === "up"
                                                ? "Response OK"
                                                : statusType === "degraded"
                                                ? "Degraded Latency"
                                                : "Check Failed"}
                                        </span>
                                    </div>

                                    {check.errorMessage && (
                                        <p className="mt-1 font-mono text-[11px] text-rose-600 break-words dark:text-rose-400">
                                            {check.errorMessage}
                                        </p>
                                    )}
                                </div>
                            </div>

                            <div className="flex items-center gap-4 text-xs text-slate-500 dark:text-gray-400">
                                <span className="inline-flex items-center gap-1 font-mono">
                                    <Zap size={13} className="text-amber-500" />
                                    <span>{responseTime}</span>
                                </span>

                                <span className="inline-flex items-center gap-1 text-slate-400">
                                    <Clock size={13} />
                                    <span>{formattedTime}</span>
                                </span>
                            </div>
                        </div>
                    );
                })}
            </div>
        </div>
    );
}
