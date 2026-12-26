import { useState } from "react";
import { Link, router } from "@inertiajs/react";
import NotificationEventBadge from "./NotificationEventBadge";
import IncidentSeverityBadge from "@/Components/PulseOps/Incidents/IncidentSeverityBadge";
import IncidentStatusBadge from "@/Components/PulseOps/Incidents/IncidentStatusBadge";
import { formatTimestamp } from "./dataAdapter";
import { Check, FolderKanban, Clock, ArrowUpRight, Loader2 } from "lucide-react";

export default function NotificationCard({ notification }) {
    const [processing, setProcessing] = useState(false);

    if (!notification) return null;

    const isRead = Boolean(notification.is_read);
    const hasValidUrl = Boolean(notification.url);

    const handleMarkAsRead = () => {
        if (processing || isRead || !notification.id) return;

        const endpoint =
            typeof route === "function" && route().has?.("notifications.read")
                ? route("notifications.read", { notification: notification.id })
                : `/notifications/${notification.id}/read`;

        router.post(
            endpoint,
            {},
            {
                preserveScroll: true,
                onStart: () => setProcessing(true),
                onFinish: () => setProcessing(false),
            }
        );
    };

    return (
        <div
            className={`relative rounded-2xl border p-5 shadow-2xs transition-all ${
                isRead
                    ? "border-slate-200/90 bg-white dark:border-gray-700 dark:bg-gray-800"
                    : "border-blue-200 bg-blue-50/30 dark:border-blue-800/70 dark:bg-blue-950/20"
            }`}
        >
            <div className="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
                <div className="min-w-0 flex-1">
                    {/* Badges Row */}
                    <div className="flex flex-wrap items-center gap-2">
                        {!isRead ? (
                            <span
                                className="inline-flex items-center gap-1.5 rounded-full bg-blue-600 px-2 py-0.5 text-[11px] font-bold text-white"
                            >
                                <span className="h-1.5 w-1.5 rounded-full bg-white" aria-hidden="true" />
                                <span>Unread</span>
                            </span>
                        ) : (
                            <span className="inline-flex items-center gap-1 rounded-full bg-slate-100 px-2 py-0.5 text-[11px] font-medium text-slate-500 dark:bg-gray-700 dark:text-gray-400">
                                <span>Read</span>
                            </span>
                        )}

                        <NotificationEventBadge eventType={notification.event_type} />
                        {notification.severity && (
                            <IncidentSeverityBadge severity={notification.severity} />
                        )}
                        {notification.status && (
                            <IncidentStatusBadge status={notification.status} />
                        )}
                    </div>

                    {/* Incident Title */}
                    <h3 className="mt-2.5 text-base font-semibold text-slate-900 break-words dark:text-gray-100">
                        {hasValidUrl ? (
                            <Link
                                href={notification.url}
                                className="hover:text-blue-600 focus:outline-none focus:underline dark:hover:text-blue-400"
                            >
                                {notification.incident_title || "Incident Alert"}
                            </Link>
                        ) : (
                            <span>{notification.incident_title || "Incident Alert"}</span>
                        )}
                    </h3>

                    {/* Metadata */}
                    <div className="mt-2.5 flex flex-wrap items-center gap-x-4 gap-y-1.5 text-xs text-slate-500 dark:text-gray-400">
                        {notification.project_name && (
                            <span className="inline-flex items-center gap-1.5">
                                <FolderKanban size={13} className="text-slate-400 dark:text-gray-500" aria-hidden="true" />
                                <span>{notification.project_name}</span>
                            </span>
                        )}

                        <span className="inline-flex items-center gap-1.5">
                            <Clock size={13} className="text-slate-400 dark:text-gray-500" aria-hidden="true" />
                            <span>
                                {formatTimestamp(notification.occurred_at || notification.created_at)}
                            </span>
                        </span>

                        {!hasValidUrl && (
                            <span className="text-[11px] italic text-slate-400 dark:text-gray-500">
                                Incident or project unavailable
                            </span>
                        )}
                    </div>
                </div>

                {/* Actions */}
                <div className="flex flex-wrap items-center gap-2.5 border-t border-slate-100 pt-3 sm:shrink-0 sm:border-t-0 sm:pt-0 dark:border-gray-700">
                    {!isRead && (
                        <button
                            type="button"
                            onClick={handleMarkAsRead}
                            disabled={processing}
                            className="inline-flex items-center gap-1.5 rounded-xl border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 shadow-2xs transition hover:bg-slate-50 focus:outline-none focus:ring-2 focus:ring-blue-500 disabled:opacity-50 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-200 dark:hover:bg-gray-600"
                        >
                            {processing ? (
                                <>
                                    <Loader2 size={13} className="animate-spin" />
                                    <span>Marking...</span>
                                </>
                            ) : (
                                <>
                                    <Check size={13} aria-hidden="true" />
                                    <span>Mark as read</span>
                                </>
                            )}
                        </button>
                    )}

                    {hasValidUrl && (
                        <Link
                            href={notification.url}
                            className="inline-flex items-center gap-1 rounded-xl bg-slate-900 px-3 py-1.5 text-xs font-semibold text-white shadow-2xs transition hover:bg-slate-800 focus:outline-none focus:ring-2 focus:ring-blue-500 dark:bg-slate-700 dark:hover:bg-slate-600"
                        >
                            <span>View Incident</span>
                            <ArrowUpRight size={13} aria-hidden="true" />
                        </Link>
                    )}
                </div>
            </div>
        </div>
    );
}
