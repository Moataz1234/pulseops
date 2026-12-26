import { Link } from "@inertiajs/react";
import {
    AlertOctagon,
    RotateCcw,
    CheckCircle2,
    Send,
    XCircle,
    Clock,
    FolderKanban,
    ArrowUpRight,
} from "lucide-react";
import { formatUtcTimestamp } from "./dataAdapter";

function getActivityMeta(type) {
    switch (String(type || "").toLowerCase()) {
        case "incident_opened":
            return {
                label: "Incident Opened",
                icon: AlertOctagon,
                badgeClass: "bg-rose-50 text-rose-600 dark:bg-rose-950/60 dark:text-rose-400",
            };
        case "incident_reopened":
            return {
                label: "Incident Reopened",
                icon: RotateCcw,
                badgeClass: "bg-amber-50 text-amber-600 dark:bg-amber-950/60 dark:text-amber-400",
            };
        case "incident_resolved":
            return {
                label: "Incident Resolved",
                icon: CheckCircle2,
                badgeClass: "bg-emerald-50 text-emerald-600 dark:bg-emerald-950/60 dark:text-emerald-400",
            };
        case "notification_delivered":
        case "notification_sent":
            return {
                label: "Notification Sent",
                icon: Send,
                badgeClass: "bg-blue-50 text-blue-600 dark:bg-blue-950/60 dark:text-blue-400",
            };
        case "notification_failed":
        case "notification_delivery_failed":
            return {
                label: "Notification Failed",
                icon: XCircle,
                badgeClass: "bg-rose-50 text-rose-600 dark:bg-rose-950/60 dark:text-rose-400",
            };
        default: {
            const readable = String(type || "activity")
                .replace(/_/g, " ")
                .replace(/\b\w/g, (c) => c.toUpperCase());
            return {
                label: readable,
                icon: Clock,
                badgeClass: "bg-slate-100 text-slate-600 dark:bg-gray-700 dark:text-gray-300",
            };
        }
    }
}

function getStatusPillClass(val) {
    switch (String(val || "").toLowerCase()) {
        case "critical":
        case "failed":
            return "bg-rose-50 text-rose-700 border-rose-200 dark:bg-rose-950/40 dark:text-rose-400 dark:border-rose-800/60";
        case "warning":
            return "bg-amber-50 text-amber-700 border-amber-200 dark:bg-amber-950/40 dark:text-amber-300 dark:border-amber-800/60";
        case "resolved":
        case "sent":
            return "bg-emerald-50 text-emerald-700 border-emerald-200 dark:bg-emerald-950/40 dark:text-emerald-400 dark:border-emerald-800/60";
        default:
            return "bg-slate-100 text-slate-600 border-slate-200 dark:bg-gray-700 dark:text-gray-300 dark:border-gray-600";
    }
}

export default function RecentActivity({ activities = [] }) {
    const items = Array.isArray(activities) ? activities : [];

    return (
        <div className="rounded-2xl border border-slate-200 bg-white shadow-2xs dark:border-gray-700 dark:bg-gray-800">
            <div className="border-b border-slate-100 px-5 py-4 dark:border-gray-700">
                <h2 className="text-sm font-bold text-slate-900 dark:text-gray-100">
                    Recent Activity
                </h2>
                <p className="mt-0.5 text-xs text-slate-500 dark:text-gray-400">
                    Latest incident transitions and finalized alert delivery outcomes
                </p>
            </div>

            {items.length === 0 ? (
                <div className="p-8 text-center text-xs text-slate-500 dark:text-gray-400">
                    No recent activity recorded yet.
                </div>
            ) : (
                <ul className="divide-y divide-slate-100 dark:divide-gray-700">
                    {items.map((item, idx) => {
                        const meta = getActivityMeta(item.type);
                        const Icon = meta.icon;
                        const description = item.description || meta.label;

                        return (
                            <li
                                key={item.id || idx}
                                className="flex flex-col gap-2 px-5 py-3.5 sm:flex-row sm:items-center sm:justify-between"
                            >
                                <div className="flex items-start gap-3 min-w-0">
                                    <div
                                        className={`mt-0.5 flex h-8 w-8 shrink-0 items-center justify-center rounded-xl ${meta.badgeClass}`}
                                    >
                                        <Icon size={15} aria-hidden="true" />
                                    </div>
                                    <div className="min-w-0">
                                        <div className="flex flex-wrap items-center gap-2">
                                            <p className="text-xs font-semibold text-slate-900 break-words dark:text-gray-100">
                                                {description}
                                            </p>
                                            {item.severity_or_status && (
                                                <span
                                                    className={`inline-flex items-center rounded-full border px-2 py-0.5 text-[10px] font-semibold uppercase ${getStatusPillClass(
                                                        item.severity_or_status
                                                    )}`}
                                                >
                                                    {item.severity_or_status}
                                                </span>
                                            )}
                                        </div>
                                        <div className="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-[11px] text-slate-500 dark:text-gray-400">
                                            <span>{meta.label}</span>
                                            {item.project_name && (
                                                <span className="inline-flex items-center gap-1">
                                                    <FolderKanban size={11} aria-hidden="true" />
                                                    <span>{item.project_name}</span>
                                                </span>
                                            )}
                                            <span className="inline-flex items-center gap-1">
                                                <Clock size={11} aria-hidden="true" />
                                                <span>{formatUtcTimestamp(item.occurred_at)}</span>
                                            </span>
                                        </div>
                                    </div>
                                </div>

                                {item.url && (
                                    <Link
                                        href={item.url}
                                        className="inline-flex shrink-0 items-center gap-1 self-start text-xs font-semibold text-blue-600 hover:text-blue-700 focus:outline-none focus:underline sm:self-center dark:text-blue-400 dark:hover:text-blue-300"
                                    >
                                        <span>View</span>
                                        <ArrowUpRight size={13} aria-hidden="true" />
                                    </Link>
                                )}
                            </li>
                        );
                    })}
                </ul>
            )}
        </div>
    );
}
