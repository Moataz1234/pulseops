import { useState, useEffect, useMemo } from "react";
import { Head, router, usePage } from "@inertiajs/react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import NotificationCard from "@/Components/PulseOps/Notifications/NotificationCard";
import NotificationFilters from "@/Components/PulseOps/Notifications/NotificationFilters";
import NotificationEmptyState from "@/Components/PulseOps/Notifications/NotificationEmptyState";
import NotificationPagination from "@/Components/PulseOps/Notifications/NotificationPagination";
import {
    normalizeCollection,
    getPaginationMetadata,
    resolveUnreadCount,
} from "@/Components/PulseOps/Notifications/dataAdapter";
import { Bell, CheckCheck, CheckCircle2, Loader2, X } from "lucide-react";

export default function Index({
    auth,
    notifications = [],
    unread_count = 0,
    filters = {},
}) {
    const pageProps = usePage().props;
    const { flash } = pageProps;

    const [isFiltering, setIsFiltering] = useState(false);
    const [isMarkingAll, setIsMarkingAll] = useState(false);
    const [isSuccessDismissed, setIsSuccessDismissed] = useState(false);

    const statusFilter = typeof filters?.status === "string" && filters.status ? filters.status : "all";
    const resolvedUnreadCount = resolveUnreadCount({ notifications, unread_count });
    const notificationList = useMemo(() => normalizeCollection(notifications), [notifications]);
    const pagination = useMemo(() => getPaginationMetadata(notifications), [notifications]);

    useEffect(() => {
        setIsSuccessDismissed(false);
    }, [flash]);

    const bannerSuccess = !isSuccessDismissed && flash?.success ? flash.success : null;

    const indexUrl =
        typeof route === "function" && route().has?.("notifications.index")
            ? route("notifications.index")
            : "/notifications";

    const handleStatusChange = (nextStatus) => {
        const query = nextStatus && nextStatus !== "all" ? { status: nextStatus } : {};

        router.get(indexUrl, query, {
            preserveState: true,
            preserveScroll: true,
            onStart: () => setIsFiltering(true),
            onFinish: () => setIsFiltering(false),
        });
    };

    const handleMarkAllAsRead = () => {
        if (isMarkingAll || resolvedUnreadCount === 0) return;

        const endpoint =
            typeof route === "function" && route().has?.("notifications.read-all")
                ? route("notifications.read-all")
                : "/notifications/read-all";

        router.post(
            endpoint,
            {},
            {
                preserveScroll: true,
                onStart: () => setIsMarkingAll(true),
                onFinish: () => setIsMarkingAll(false),
            }
        );
    };

    const totalResults = pagination ? pagination.total : notificationList.length;

    return (
        <AuthenticatedLayout
            header={
                <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                    <div className="flex items-center gap-3.5">
                        <div className="flex h-10 w-10 items-center justify-center rounded-xl bg-blue-50 text-blue-600 dark:bg-blue-950/60 dark:text-blue-400">
                            <Bell size={20} aria-hidden="true" />
                        </div>
                        <div>
                            <div className="flex items-center gap-2.5">
                                <h1 className="text-xl font-bold tracking-tight text-gray-900 dark:text-gray-100">
                                    Notifications
                                </h1>
                                <span className="inline-flex items-center rounded-full bg-slate-100 px-2.5 py-0.5 text-xs font-semibold text-slate-700 dark:bg-gray-700 dark:text-gray-200">
                                    {resolvedUnreadCount} unread
                                </span>
                            </div>
                            <p className="mt-0.5 text-xs text-gray-500 dark:text-gray-400">
                                In-app incident alerts across your PulseOps projects.
                            </p>
                        </div>
                    </div>

                    <button
                        type="button"
                        onClick={handleMarkAllAsRead}
                        disabled={isMarkingAll || resolvedUnreadCount === 0}
                        className="inline-flex items-center justify-center gap-2 rounded-xl border border-slate-300 bg-white px-4 py-2 text-xs font-semibold text-slate-700 shadow-2xs transition hover:bg-slate-50 focus:outline-none focus:ring-2 focus:ring-blue-500 disabled:cursor-not-allowed disabled:opacity-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700"
                    >
                        {isMarkingAll ? (
                            <>
                                <Loader2 size={14} className="animate-spin" />
                                <span>Marking all...</span>
                            </>
                        ) : (
                            <>
                                <CheckCheck size={14} aria-hidden="true" />
                                <span>Mark all as read</span>
                            </>
                        )}
                    </button>
                </div>
            }
        >
            <Head title="Notifications" />

            <div className="py-8">
                <div className="mx-auto max-w-5xl space-y-6 px-4 sm:px-6 lg:px-8">
                    {bannerSuccess && (
                        <div
                            role="status"
                            className="flex items-center justify-between gap-3 rounded-2xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-xs font-medium text-emerald-800 dark:border-emerald-800/60 dark:bg-emerald-950/50 dark:text-emerald-300"
                        >
                            <div className="flex items-center gap-2">
                                <CheckCircle2 size={16} className="shrink-0 text-emerald-600 dark:text-emerald-400" aria-hidden="true" />
                                <span>{bannerSuccess}</span>
                            </div>
                            <button
                                type="button"
                                onClick={() => setIsSuccessDismissed(true)}
                                className="rounded-lg p-1 text-emerald-600 transition hover:bg-emerald-100 dark:text-emerald-400 dark:hover:bg-emerald-900/60"
                                aria-label="Dismiss notification"
                            >
                                <X size={14} />
                            </button>
                        </div>
                    )}

                    <NotificationFilters
                        statusValue={statusFilter}
                        onStatusChange={handleStatusChange}
                        isLoading={isFiltering}
                        totalResults={totalResults}
                        showingCount={notificationList.length}
                    />

                    {notificationList.length === 0 ? (
                        <NotificationEmptyState
                            statusFilter={statusFilter}
                            onResetFilter={
                                statusFilter !== "all" ? () => handleStatusChange("all") : null
                            }
                        />
                    ) : (
                        <div className="space-y-4">
                            <div className="space-y-3">
                                {notificationList.map((notification) => (
                                    <NotificationCard
                                        key={notification.id}
                                        notification={notification}
                                    />
                                ))}
                            </div>

                            {pagination && (
                                <NotificationPagination
                                    pagination={pagination}
                                    itemLabel="notifications"
                                    ariaLabel="Notifications Pagination"
                                />
                            )}
                        </div>
                    )}
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
