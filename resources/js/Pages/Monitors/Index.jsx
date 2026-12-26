import { useState, useMemo } from "react";
import { Head, Link, usePage } from "@inertiajs/react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import MonitorCard from "@/Components/PulseOps/Monitors/MonitorCard";
import MonitorEmptyState from "@/Components/PulseOps/Monitors/MonitorEmptyState";
import MonitorFormModal from "@/Components/PulseOps/Monitors/MonitorFormModal";
import { useRealtimeReload } from "@/Hooks/useRealtimeReload";
import { normalizeMonitors, isPaginated, getPaginationMetadata } from "@/Components/PulseOps/Monitors/dataAdapter";
import { ArrowLeft, Plus, Search, Activity, CheckCircle2, AlertTriangle, XCircle, PauseCircle, Clock, X } from "lucide-react";

export default function Index({ auth, project, monitors = [] }) {
    const userId = auth?.user?.id || usePage().props.auth?.user?.id || null;
    const [isCreateModalOpen, setIsCreateModalOpen] = useState(false);
    const [searchQuery, setSearchQuery] = useState("");
    const [statusFilter, setStatusFilter] = useState("all");

    const projectId = project?.id || "";

    useRealtimeReload({
        userId,
        channel: projectId ? `project.${projectId}` : null,
        event: ".monitors.updated",
        only: ["monitors"],
        debounceMs: 1000,
        maxWaitMs: 4500,
        pauseReload: isCreateModalOpen,
    });

    const normalizedMonitorsList = useMemo(() => normalizeMonitors(monitors), [monitors]);
    const paginated = useMemo(() => isPaginated(monitors), [monitors]);
    const pagination = useMemo(() => getPaginationMetadata(monitors), [monitors]);

    // Live filtering for currently loaded monitors
    const filteredMonitors = useMemo(() => {
        let result = [...normalizedMonitorsList];

        if (statusFilter !== "all") {
            result = result.filter(
                (m) => String(m.status || "pending").toLowerCase() === statusFilter.toLowerCase()
            );
        }

        if (searchQuery.trim()) {
            const query = searchQuery.toLowerCase();
            result = result.filter((m) => {
                const name = (m.name || "").toLowerCase();
                const url = (m.url || "").toLowerCase();
                return name.includes(query) || url.includes(query);
            });
        }

        return result;
    }, [normalizedMonitorsList, statusFilter, searchQuery]);

    // Counts derived strictly from actual provided data (no fabricated percentages)
    const counts = useMemo(() => {
        const total = normalizedMonitorsList.length;
        const healthy = normalizedMonitorsList.filter((m) => m.status === "healthy").length;
        const degraded = normalizedMonitorsList.filter((m) => m.status === "degraded").length;
        const down = normalizedMonitorsList.filter((m) => m.status === "down").length;
        const paused = normalizedMonitorsList.filter((m) => m.status === "paused").length;
        const pending = normalizedMonitorsList.filter((m) => !m.status || m.status === "pending").length;

        return { total, healthy, degraded, down, paused, pending };
    }, [normalizedMonitorsList]);

    const isFiltered = Boolean(searchQuery.trim() || statusFilter !== "all");

    const handleClearFilters = () => {
        setSearchQuery("");
        setStatusFilter("all");
    };

    const projectName = project?.name || "Project";

    const projectShowUrl =
        typeof route === "function" && projectId
            ? route("projects.show", projectId)
            : `/projects/${projectId}`;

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
                            {/* Breadcrumbs */}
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
                                    Uptime Monitoring
                                </span>
                            </nav>

                            <h1 className="mt-1 text-xl font-bold tracking-tight text-gray-900 dark:text-gray-100">
                                Uptime Monitoring
                            </h1>
                        </div>
                    </div>

                    <div className="flex items-center gap-3">
                        <button
                            type="button"
                            onClick={() => setIsCreateModalOpen(true)}
                            className="inline-flex items-center gap-2 rounded-xl bg-blue-600 px-4 py-2 text-xs font-semibold text-white shadow-xs transition hover:bg-blue-700 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:ring-offset-2 dark:bg-blue-600 dark:hover:bg-blue-500"
                        >
                            <Plus size={16} />
                            <span>Add Monitor</span>
                        </button>
                    </div>
                </div>
            }
        >
            <Head title={`${projectName} — Uptime Monitoring`} />

            <div className="py-8">
                <div className="mx-auto max-w-7xl space-y-6 px-4 sm:px-6 lg:px-8">
                    {/* Description Callout */}
                    <div className="rounded-2xl border border-slate-200 bg-white p-4 shadow-2xs text-xs leading-5 text-slate-600 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-300">
                        <div className="flex items-start gap-3">
                            <Activity size={18} className="shrink-0 text-blue-600 dark:text-blue-400 mt-0.5" />
                            <div>
                                <strong className="font-semibold text-slate-900 dark:text-gray-100">Automated Endpoint Checks:</strong> PulseOps checks the health and latency of your registered HTTP/HTTPS endpoints. A newly configured or resumed monitor remains in <span className="font-semibold text-sky-600 dark:text-sky-400">Not checked yet</span> state until the background scheduler completes an actual probe.
                            </div>
                        </div>
                    </div>

                    {/* Summary Metric Cards Derived Directly from Actual Data */}
                    <div className="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-6">
                        <div className="rounded-2xl border border-slate-200 bg-white p-4 shadow-2xs dark:border-gray-700 dark:bg-gray-800">
                            <span className="text-xs font-medium text-slate-500 dark:text-gray-400">Total</span>
                            <p className="mt-1 text-xl font-bold text-slate-900 dark:text-gray-100">{counts.total}</p>
                        </div>

                        <div className="rounded-2xl border border-slate-200 bg-white p-4 shadow-2xs dark:border-gray-700 dark:bg-gray-800">
                            <div className="flex items-center gap-1.5 text-xs font-medium text-emerald-600 dark:text-emerald-400">
                                <CheckCircle2 size={13} />
                                <span>Healthy</span>
                            </div>
                            <p className="mt-1 text-xl font-bold text-emerald-600 dark:text-emerald-400">{counts.healthy}</p>
                        </div>

                        <div className="rounded-2xl border border-slate-200 bg-white p-4 shadow-2xs dark:border-gray-700 dark:bg-gray-800">
                            <div className="flex items-center gap-1.5 text-xs font-medium text-amber-600 dark:text-amber-400">
                                <AlertTriangle size={13} />
                                <span>Degraded</span>
                            </div>
                            <p className="mt-1 text-xl font-bold text-amber-600 dark:text-amber-400">{counts.degraded}</p>
                        </div>

                        <div className="rounded-2xl border border-slate-200 bg-white p-4 shadow-2xs dark:border-gray-700 dark:bg-gray-800">
                            <div className="flex items-center gap-1.5 text-xs font-medium text-rose-600 dark:text-rose-400">
                                <XCircle size={13} />
                                <span>Down</span>
                            </div>
                            <p className="mt-1 text-xl font-bold text-rose-600 dark:text-rose-400">{counts.down}</p>
                        </div>

                        <div className="rounded-2xl border border-slate-200 bg-white p-4 shadow-2xs dark:border-gray-700 dark:bg-gray-800">
                            <div className="flex items-center gap-1.5 text-xs font-medium text-slate-500 dark:text-gray-400">
                                <PauseCircle size={13} />
                                <span>Paused</span>
                            </div>
                            <p className="mt-1 text-xl font-bold text-slate-700 dark:text-gray-300">{counts.paused}</p>
                        </div>

                        <div className="rounded-2xl border border-slate-200 bg-white p-4 shadow-2xs dark:border-gray-700 dark:bg-gray-800">
                            <div className="flex items-center gap-1.5 text-xs font-medium text-sky-600 dark:text-sky-400">
                                <Clock size={13} />
                                <span>Pending</span>
                            </div>
                            <p className="mt-1 text-xl font-bold text-sky-600 dark:text-sky-400">{counts.pending}</p>
                        </div>
                    </div>

                    {/* Search & Filter Toolbar */}
                    <div className="rounded-2xl border border-slate-200 bg-white p-4 shadow-2xs dark:border-gray-700 dark:bg-gray-800">
                        <div className="flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
                            {/* Search Input */}
                            <div className="relative flex-1">
                                <div className="pointer-events-none absolute inset-y-0 left-0 flex items-center pl-3 text-slate-400 dark:text-gray-500">
                                    <Search size={16} />
                                </div>
                                <input
                                    type="text"
                                    value={searchQuery}
                                    onChange={(e) => setSearchQuery(e.target.value)}
                                    placeholder="Search by monitor name or URL..."
                                    aria-label="Search monitors"
                                    className="w-full rounded-xl border border-slate-300 bg-white py-2 pl-9 pr-8 text-sm text-slate-800 placeholder-slate-400 transition focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-100 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200 dark:placeholder-gray-500 dark:focus:ring-blue-950"
                                />
                                {searchQuery && (
                                    <button
                                        type="button"
                                        onClick={() => setSearchQuery("")}
                                        className="absolute inset-y-0 right-0 flex items-center pr-2.5 text-slate-400 hover:text-slate-600 dark:text-gray-400 dark:hover:text-gray-200"
                                        aria-label="Clear search"
                                    >
                                        <X size={15} />
                                    </button>
                                )}
                            </div>

                            {/* Status Filter Buttons */}
                            <div className="flex flex-wrap items-center gap-2">
                                <div className="inline-flex rounded-xl border border-slate-200 bg-slate-50 p-1 dark:border-gray-700 dark:bg-gray-900">
                                    {["all", "healthy", "degraded", "down", "paused", "pending"].map((status) => (
                                        <button
                                            key={status}
                                            type="button"
                                            onClick={() => setStatusFilter(status)}
                                            className={`rounded-lg px-2.5 py-1 text-xs font-semibold capitalize transition ${
                                                statusFilter === status
                                                    ? "bg-white text-slate-900 shadow-2xs dark:bg-gray-800 dark:text-gray-100"
                                                    : "text-slate-600 hover:text-slate-900 dark:text-gray-400 dark:hover:text-gray-200"
                                            }`}
                                        >
                                            {status}
                                        </button>
                                    ))}
                                </div>

                                {isFiltered && (
                                    <button
                                        type="button"
                                        onClick={handleClearFilters}
                                        className="text-xs font-medium text-blue-600 hover:underline dark:text-blue-400"
                                    >
                                        Reset
                                    </button>
                                )}
                            </div>
                        </div>

                        {/* Results Count Line */}
                        <div className="mt-3 flex flex-wrap items-center justify-between gap-2 border-t border-slate-100 pt-3 text-xs text-slate-500 dark:border-gray-700 dark:text-gray-400">
                            <span>
                                {paginated && pagination ? (
                                    <>
                                        Showing <strong className="font-semibold text-slate-800 dark:text-gray-200">{filteredMonitors.length}</strong> of {normalizedMonitorsList.length} monitors on this page (Page {pagination.currentPage} of {pagination.lastPage}, {pagination.total} total in database)
                                    </>
                                ) : (
                                    <>
                                        Showing <strong className="font-semibold text-slate-800 dark:text-gray-200">{filteredMonitors.length}</strong> of {normalizedMonitorsList.length} monitor{normalizedMonitorsList.length === 1 ? "" : "s"}
                                    </>
                                )}
                            </span>
                            {isFiltered && (
                                <span className="font-medium text-amber-600 dark:text-amber-400">
                                    {paginated ? "Filter applies to current page" : "Filtered view"}
                                </span>
                            )}
                        </div>
                    </div>

                    {/* Monitors Cards List or Empty States */}
                    {normalizedMonitorsList.length === 0 ? (
                        <MonitorEmptyState
                            isFiltered={false}
                            onAdd={() => setIsCreateModalOpen(true)}
                        />
                    ) : filteredMonitors.length === 0 ? (
                        <MonitorEmptyState
                            isFiltered={true}
                            onClearFilters={handleClearFilters}
                        />
                    ) : (
                        <div className="space-y-3">
                            {filteredMonitors.map((monitor) => (
                                <MonitorCard
                                    key={monitor.id}
                                    monitor={monitor}
                                    project={project}
                                />
                            ))}
                        </div>
                    )}
                </div>
            </div>

            {/* Create Monitor Modal */}
            <MonitorFormModal
                open={isCreateModalOpen}
                onClose={() => setIsCreateModalOpen(false)}
                projectId={projectId}
                monitor={null}
            />
        </AuthenticatedLayout>
    );
}
