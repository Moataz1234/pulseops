import { useState, useEffect, useMemo } from "react";
import { Head, Link, router, usePage } from "@inertiajs/react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import NotificationSettingsForm from "@/Components/PulseOps/Notifications/NotificationSettingsForm";
import DeliveryHistoryFilters from "@/Components/PulseOps/Notifications/DeliveryHistoryFilters";
import DeliveryHistory from "@/Components/PulseOps/Notifications/DeliveryHistory";
import { useRealtimeReload } from "@/Hooks/useRealtimeReload";
import {
    normalizeCollection,
    getPaginationMetadata,
} from "@/Components/PulseOps/Notifications/dataAdapter";
import { ArrowLeft, BellRing, CheckCircle2, X } from "lucide-react";

export default function NotificationSettings({
    auth,
    project,
    settings = {},
    email_recipient = {},
    deliveries = [],
    filters = {},
}) {
    const pageProps = usePage().props;
    const { flash } = pageProps;
    const userId = auth?.user?.id || pageProps.auth?.user?.id || null;

    const [isFilteringDeliveries, setIsFilteringDeliveries] = useState(false);
    const [isSettingsFormProtected, setIsSettingsFormProtected] = useState(false);
    const [isSuccessDismissed, setIsSuccessDismissed] = useState(false);

    const projectId = project?.id || "";
    const projectName = project?.name || "Project";

    useRealtimeReload({
        userId,
        channel: projectId ? `project.${projectId}` : null,
        event: ".deliveries.updated",
        only: ["deliveries"],
        debounceMs: 1200,
        maxWaitMs: 5000,
        pauseReload: isFilteringDeliveries || isSettingsFormProtected,
    });

    const channelFilter = typeof filters?.channel === "string" && filters.channel ? filters.channel : "all";
    const statusFilter = typeof filters?.status === "string" && filters.status ? filters.status : "all";

    const deliveryList = useMemo(() => normalizeCollection(deliveries), [deliveries]);
    const pagination = useMemo(() => getPaginationMetadata(deliveries), [deliveries]);

    useEffect(() => {
        setIsSuccessDismissed(false);
    }, [flash]);

    const bannerSuccess = !isSuccessDismissed && flash?.success ? flash.success : null;

    const projectShowUrl =
        typeof route === "function" && projectId
            ? route("projects.show", projectId)
            : `/projects/${projectId}`;

    const settingsUrl =
        typeof route === "function" && route().has?.("projects.notifications.settings") && projectId
            ? route("projects.notifications.settings", { project: projectId })
            : `/projects/${projectId}/notifications/settings`;

    const navigateDeliveryFilters = (nextChannel, nextStatus) => {
        if (!projectId) return;

        const query = {};
        if (nextChannel && nextChannel !== "all") {
            query.channel = nextChannel;
        }
        if (nextStatus && nextStatus !== "all") {
            query.status = nextStatus;
        }

        // Preserve state so unsaved form inputs (including webhook_secret) are not lost
        router.get(settingsUrl, query, {
            preserveState: true,
            preserveScroll: true,
            onStart: () => setIsFilteringDeliveries(true),
            onFinish: () => setIsFilteringDeliveries(false),
        });
    };

    const isFiltered = channelFilter !== "all" || statusFilter !== "all";
    const totalResults = pagination ? pagination.total : deliveryList.length;

    return (
        <AuthenticatedLayout
            header={
                <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                    <div className="flex items-center gap-4">
                        <Link
                            href={projectShowUrl}
                            className="inline-flex h-9 w-9 items-center justify-center rounded-xl border border-slate-200 bg-white text-slate-500 shadow-2xs transition hover:bg-slate-50 hover:text-slate-800 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-400 dark:hover:bg-gray-700 dark:hover:text-gray-200"
                            aria-label={`Back to ${projectName}`}
                        >
                            <ArrowLeft size={18} />
                        </Link>

                        <div>
                            <nav aria-label="Breadcrumb" className="flex items-center gap-1.5 text-xs text-slate-500 dark:text-gray-400">
                                <Link
                                    href={typeof route === "function" ? route("projects.index") : "/projects"}
                                    className="hover:underline"
                                >
                                    Projects
                                </Link>
                                <span>/</span>
                                <Link href={projectShowUrl} className="hover:underline">
                                    {projectName}
                                </Link>
                                <span>/</span>
                                <span className="font-semibold text-slate-800 dark:text-gray-200">
                                    Notification Settings
                                </span>
                            </nav>

                            <h1 className="mt-1 flex items-center gap-2 text-xl font-bold tracking-tight text-gray-900 dark:text-gray-100">
                                <BellRing size={19} className="text-blue-600 dark:text-blue-400" aria-hidden="true" />
                                <span>Notification Settings</span>
                            </h1>
                        </div>
                    </div>

                    <Link
                        href={projectShowUrl}
                        className="inline-flex items-center gap-1.5 self-start rounded-xl border border-slate-300 bg-white px-3.5 py-2 text-xs font-semibold text-slate-700 shadow-2xs transition hover:bg-slate-50 sm:self-auto dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700"
                    >
                        <ArrowLeft size={14} />
                        <span>Back to Project</span>
                    </Link>
                </div>
            }
        >
            <Head title={`${projectName} — Notification Settings`} />

            <div className="py-8">
                <div className="mx-auto max-w-5xl space-y-8 px-4 sm:px-6 lg:px-8">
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

                    {/* Settings Form */}
                    <NotificationSettingsForm
                        projectId={projectId}
                        settings={settings}
                        emailRecipient={email_recipient}
                        onProtectionChange={setIsSettingsFormProtected}
                    />

                    {/* Delivery History Section */}
                    <section aria-labelledby="delivery-history-heading" className="space-y-4">
                        <div>
                            <h2
                                id="delivery-history-heading"
                                className="text-base font-bold text-slate-900 dark:text-gray-100"
                            >
                                Delivery History
                            </h2>
                            <p className="mt-0.5 text-xs text-slate-500 dark:text-gray-400">
                                Recent alert delivery attempts, retry schedules, and response statuses for this project.
                            </p>
                        </div>

                        <DeliveryHistoryFilters
                            channelValue={channelFilter}
                            statusValue={statusFilter}
                            onChannelChange={(ch) => navigateDeliveryFilters(ch, statusFilter)}
                            onStatusChange={(st) => navigateDeliveryFilters(channelFilter, st)}
                            onClearFilters={() => navigateDeliveryFilters("all", "all")}
                            isFiltered={isFiltered}
                            isLoading={isFilteringDeliveries}
                            totalResults={totalResults}
                            showingCount={deliveryList.length}
                        />

                        <DeliveryHistory
                            deliveries={deliveryList}
                            pagination={pagination}
                            isFiltered={isFiltered}
                            onClearFilters={() => navigateDeliveryFilters("all", "all")}
                        />
                    </section>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
