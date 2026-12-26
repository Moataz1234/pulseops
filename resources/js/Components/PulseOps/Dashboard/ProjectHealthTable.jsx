import { Link } from "@inertiajs/react";
import { CheckCircle2, AlertTriangle, XCircle, HelpCircle, ArrowUpRight } from "lucide-react";

function HealthBadge({ status = "unknown" }) {
    const normalized = String(status || "unknown").toLowerCase();

    switch (normalized) {
        case "healthy":
            return (
                <span className="inline-flex items-center gap-1.5 rounded-full border border-emerald-200 bg-emerald-50 px-2.5 py-0.5 text-xs font-semibold text-emerald-700 dark:border-emerald-800/60 dark:bg-emerald-950/40 dark:text-emerald-400">
                    <CheckCircle2 size={12} aria-hidden="true" />
                    <span>Healthy</span>
                </span>
            );
        case "degraded":
            return (
                <span className="inline-flex items-center gap-1.5 rounded-full border border-amber-200 bg-amber-50 px-2.5 py-0.5 text-xs font-semibold text-amber-700 dark:border-amber-800/60 dark:bg-amber-950/40 dark:text-amber-300">
                    <AlertTriangle size={12} aria-hidden="true" />
                    <span>Degraded</span>
                </span>
            );
        case "critical":
            return (
                <span className="inline-flex items-center gap-1.5 rounded-full border border-rose-200 bg-rose-50 px-2.5 py-0.5 text-xs font-semibold text-rose-700 dark:border-rose-800/60 dark:bg-rose-950/40 dark:text-rose-400">
                    <XCircle size={12} aria-hidden="true" />
                    <span>Critical</span>
                </span>
            );
        case "unknown":
        default:
            return (
                <span className="inline-flex items-center gap-1.5 rounded-full border border-slate-200 bg-slate-100 px-2.5 py-0.5 text-xs font-semibold text-slate-600 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-400">
                    <HelpCircle size={12} aria-hidden="true" />
                    <span>Unknown</span>
                </span>
            );
    }
}

export default function ProjectHealthTable({ projects = [] }) {
    const rows = Array.isArray(projects) ? projects : [];

    const getProjectUrl = (item) => {
        if (item.url) return item.url;
        if (typeof route === "function" && route().has?.("projects.show")) {
            return route("projects.show", item.id);
        }
        return `/projects/${item.id}`;
    };

    const formatNum = (val) => (val === null || val === undefined ? "—" : val.toLocaleString());

    return (
        <div className="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-2xs dark:border-gray-700 dark:bg-gray-800">
            <div className="border-b border-slate-100 px-5 py-4 dark:border-gray-700">
                <h2 className="text-sm font-bold text-slate-900 dark:text-gray-100">
                    Project Health
                </h2>
                <p className="mt-0.5 text-xs text-slate-500 dark:text-gray-400">
                    Current operational status across projects in scope
                </p>
            </div>

            {rows.length === 0 ? (
                <div className="p-8 text-center text-xs text-slate-500 dark:text-gray-400">
                    No project health records available yet.
                </div>
            ) : (
                <div className="overflow-x-auto">
                    <table className="min-w-full divide-y divide-slate-100 text-left text-xs dark:divide-gray-700">
                        <thead className="bg-slate-50/70 text-[11px] font-semibold uppercase tracking-wider text-slate-500 dark:bg-gray-900/50 dark:text-gray-400">
                            <tr>
                                <th className="px-5 py-3">Project</th>
                                <th className="px-5 py-3">Health</th>
                                <th className="px-5 py-3 text-right">Unresolved Issues</th>
                                <th className="px-5 py-3 text-right">Active Incidents</th>
                                <th className="px-5 py-3 text-right">Monitors</th>
                                <th className="px-5 py-3 text-right">Down Monitors</th>
                                <th className="px-5 py-3 text-right">Action</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100 dark:divide-gray-700">
                            {rows.map((item) => (
                                <tr
                                    key={item.id}
                                    className="transition hover:bg-slate-50/70 dark:hover:bg-gray-700/40"
                                >
                                    <td className="px-5 py-3.5 font-semibold text-slate-900 dark:text-gray-100">
                                        {item.name}
                                    </td>
                                    <td className="px-5 py-3.5">
                                        <HealthBadge status={item.status} />
                                    </td>
                                    <td className="px-5 py-3.5 text-right font-mono text-slate-700 dark:text-gray-300">
                                        {formatNum(item.unresolved_issues)}
                                    </td>
                                    <td className="px-5 py-3.5 text-right font-mono text-slate-700 dark:text-gray-300">
                                        {formatNum(item.active_incidents)}
                                    </td>
                                    <td className="px-5 py-3.5 text-right font-mono text-slate-700 dark:text-gray-300">
                                        {formatNum(item.monitors_count)}
                                    </td>
                                    <td className="px-5 py-3.5 text-right font-mono">
                                        <span
                                            className={
                                                item.down_monitors_count > 0
                                                    ? "font-bold text-rose-600 dark:text-rose-400"
                                                    : "text-slate-700 dark:text-gray-300"
                                            }
                                        >
                                            {formatNum(item.down_monitors_count)}
                                        </span>
                                    </td>
                                    <td className="px-5 py-3.5 text-right">
                                        <Link
                                            href={getProjectUrl(item)}
                                            className="inline-flex items-center gap-1 font-semibold text-blue-600 hover:text-blue-700 focus:outline-none focus:underline dark:text-blue-400 dark:hover:text-blue-300"
                                        >
                                            <span>Details</span>
                                            <ArrowUpRight size={13} aria-hidden="true" />
                                        </Link>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </div>
    );
}
