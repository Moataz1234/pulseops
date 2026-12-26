import { Bell, Mail, Webhook, Clock, SearchX, Send } from "lucide-react";
import DeliveryStatusBadge from "./DeliveryStatusBadge";
import NotificationEventBadge from "./NotificationEventBadge";
import NotificationPagination from "./NotificationPagination";
import { formatTimestamp, formatChannelLabel } from "./dataAdapter";

function ChannelIcon({ channel }) {
    switch (String(channel || "").toLowerCase()) {
        case "email":
            return <Mail size={15} className="text-indigo-500" aria-hidden="true" />;
        case "webhook":
            return <Webhook size={15} className="text-amber-500" aria-hidden="true" />;
        case "in_app":
        default:
            return <Bell size={15} className="text-blue-500" aria-hidden="true" />;
    }
}

export default function DeliveryHistory({
    deliveries = [],
    pagination = null,
    isFiltered = false,
    onClearFilters,
}) {
    if (deliveries.length === 0) {
        if (isFiltered) {
            return (
                <div className="flex min-h-[240px] flex-col items-center justify-center rounded-2xl border border-dashed border-slate-300 bg-white/70 px-6 py-10 text-center shadow-2xs dark:border-gray-700 dark:bg-gray-800/80">
                    <div className="mb-3 flex h-12 w-12 items-center justify-center rounded-2xl bg-slate-100 text-slate-500 dark:bg-gray-700 dark:text-gray-300">
                        <SearchX size={22} aria-hidden="true" />
                    </div>
                    <h4 className="text-sm font-semibold text-slate-900 dark:text-gray-100">
                        No matching deliveries
                    </h4>
                    <p className="mt-1 max-w-sm text-xs text-slate-500 dark:text-gray-400">
                        No notification deliveries matched the selected channel or status filter.
                    </p>
                    {onClearFilters && (
                        <button
                            type="button"
                            onClick={onClearFilters}
                            className="mt-4 rounded-xl border border-slate-300 bg-white px-3.5 py-1.5 text-xs font-semibold text-slate-700 shadow-2xs transition hover:bg-slate-50 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-200 dark:hover:bg-gray-600"
                        >
                            Clear filters
                        </button>
                    )}
                </div>
            );
        }

        return (
            <div className="flex min-h-[240px] flex-col items-center justify-center rounded-2xl border-2 border-dashed border-slate-200 bg-white/70 px-6 py-10 text-center shadow-2xs dark:border-gray-700 dark:bg-gray-800/80">
                <div className="mb-3 flex h-12 w-12 items-center justify-center rounded-2xl bg-slate-100 text-slate-500 dark:bg-gray-700 dark:text-gray-300">
                    <Send size={22} aria-hidden="true" />
                </div>
                <h4 className="text-sm font-semibold text-slate-900 dark:text-gray-100">
                    No notification deliveries yet
                </h4>
                <p className="mt-1 max-w-md text-xs leading-5 text-slate-500 dark:text-gray-400">
                    Delivery attempts across In-App, Email, and Webhook channels will be logged here when incidents trigger alerts for this project.
                </p>
            </div>
        );
    }

    return (
        <div className="space-y-4">
            <div className="space-y-3">
                {deliveries.map((delivery) => {
                    const attempts = Number(delivery.attempts) || 0;
                    const maxAttempts = Number(delivery.max_attempts) || 0;

                    return (
                        <div
                            key={delivery.id}
                            className="rounded-2xl border border-slate-200 bg-white p-4 sm:p-5 shadow-2xs dark:border-gray-700 dark:bg-gray-800"
                        >
                            <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                                <div className="flex flex-wrap items-center gap-2.5">
                                    <span className="inline-flex items-center gap-1.5 rounded-lg bg-slate-100 px-2.5 py-1 text-xs font-semibold text-slate-700 dark:bg-gray-700 dark:text-gray-200">
                                        <ChannelIcon channel={delivery.channel} />
                                        <span>{formatChannelLabel(delivery.channel)}</span>
                                    </span>

                                    <NotificationEventBadge eventType={delivery.event_type} />

                                    <DeliveryStatusBadge
                                        status={delivery.status}
                                        nextRetryAt={delivery.next_retry_at}
                                        attempts={attempts}
                                        maxAttempts={maxAttempts}
                                    />
                                </div>

                                <div className="flex flex-wrap items-center gap-3 text-xs text-slate-500 dark:text-gray-400">
                                    <span className="font-mono">
                                        Attempts: <strong className="text-slate-800 dark:text-gray-200">{attempts}</strong>
                                        {maxAttempts > 0 ? `/${maxAttempts}` : ""}
                                    </span>

                                    {delivery.response_status !== null && delivery.response_status !== undefined && (
                                        <span className="rounded bg-slate-100 px-2 py-0.5 font-mono text-[11px] font-semibold text-slate-700 dark:bg-gray-700 dark:text-gray-200">
                                            HTTP {delivery.response_status}
                                        </span>
                                    )}
                                </div>
                            </div>

                            {/* Timestamps */}
                            <div className="mt-3 flex flex-wrap items-center gap-x-5 gap-y-1.5 text-xs text-slate-500 dark:text-gray-400">
                                <span className="inline-flex items-center gap-1">
                                    <Clock size={12} className="text-slate-400" aria-hidden="true" />
                                    <span>Created: {formatTimestamp(delivery.created_at)}</span>
                                </span>

                                {delivery.last_attempted_at && (
                                    <span>Last attempt: {formatTimestamp(delivery.last_attempted_at)}</span>
                                )}

                                {delivery.next_retry_at && delivery.status === "failed" && (
                                    <span className="font-medium text-amber-700 dark:text-amber-400">
                                        Next retry: {formatTimestamp(delivery.next_retry_at)}
                                    </span>
                                )}

                                {delivery.sent_at && (
                                    <span className="font-medium text-emerald-700 dark:text-emerald-400">
                                        Sent: {formatTimestamp(delivery.sent_at)}
                                    </span>
                                )}
                            </div>

                            {/* Safe Backend Error Message */}
                            {delivery.error_message && (
                                <div className="mt-3 rounded-xl border border-rose-200/80 bg-rose-50/70 p-3 font-mono text-xs text-rose-700 break-words dark:border-rose-800/50 dark:bg-rose-950/30 dark:text-rose-300">
                                    {delivery.error_message}
                                </div>
                            )}
                        </div>
                    );
                })}
            </div>

            {pagination && (
                <NotificationPagination
                    pagination={pagination}
                    itemLabel="deliveries"
                    ariaLabel="Delivery History Pagination"
                />
            )}
        </div>
    );
}
