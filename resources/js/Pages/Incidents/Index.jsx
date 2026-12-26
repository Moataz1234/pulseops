import { useState, useEffect, useMemo, useRef } from "react";
import { Head, Link, router, usePage } from "@inertiajs/react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import IncidentSummaryCards from "@/Components/PulseOps/Incidents/IncidentSummaryCards";
import IncidentFilters from "@/Components/PulseOps/Incidents/IncidentFilters";
import IncidentCard from "@/Components/PulseOps/Incidents/IncidentCard";
import IncidentEmptyState from "@/Components/PulseOps/Incidents/IncidentEmptyState";
import IncidentPagination from "@/Components/PulseOps/Incidents/IncidentPagination";
import { useRealtimeReload } from "@/Hooks/useRealtimeReload";
import {
    normalizeIncidents,
    isPaginated,
    getPaginationMetadata,
    normalizeFilters,
    normalizeSummary,
} from "@/Components/PulseOps/Incidents/dataAdapter";
import { ArrowLeft, AlertOctagon } from "lucide-react";

export default function Index({
    auth,
    project,
    incidents = [],
    summary = {},
    filters = {},
}) {
    const userId = auth?.user?.id || usePage().props.auth?.user?.id || null;
    const backendFilters = useMemo(() => normalizeFilters(filters), [filters]);
    const normalizedSummary = useMemo(() => normalizeSummary(summary), [summary]);
    const incidentList = useMemo(() => normalizeIncidents(incidents), [incidents]);
    const paginated = useMemo(() => isPaginated(incidents), [incidents]);
    const pagination = useMemo(() => getPaginationMetadata(incidents), [incidents]);

    const [searchInput, setSearchInput] = useState(backendFilters.search);
    const [isLoading, setIsLoading] = useState(false);
    const lastSyncedSearchRef = useRef(backendFilters.search);

    const projectId = project?.id || "";
    const projectName = project?.name || "Project";

    useRealtimeReload({
        userId,
        channel: projectId ? `project.${projectId}` : null,
        event: ".incidents.updated",
        only: ["incidents", "summary"],
        debounceMs: 800,
        maxWaitMs: 4000,
        pauseReload: isLoading || searchInput !== lastSyncedSearchRef.current,
    });

    const projectShowUrl =
        typeof route === "function" && projectId
            ? route("projects.show", projectId)
            : `/projects/${projectId}`;

    const incidentsIndexUrl =
        typeof route === "function" && route().has?.("projects.incidents.index") && projectId
            ? route("projects.incidents.index", projectId)
            : `/projects/${projectId}/incidents`;

    // Synchronize local search input when backend props change (e.g. browser back/forward or Clear Filters)
    useEffect(() => {
        lastSyncedSearchRef.current = backendFilters.search;
        setSearchInput(backendFilters.search);
    }, [backendFilters.search]);

    const navigateWithFilters = (nextFilters) => {
        if (!projectId) return;

        lastSyncedSearchRef.current = nextFilters.search ?? "";

        const query = {};
        const trimmedSearch = (nextFilters.search ?? "").trim();
        if (trimmedSearch !== "") {
            query.search = trimmedSearch;
        }
        if (nextFilters.status && nextFilters.status !== "all") {
            query.status = nextFilters.status;
        }
        if (nextFilters.severity && nextFilters.severity !== "all") {
            query.severity = nextFilters.severity;
        }
        if (nextFilters.source_type && nextFilters.source_type !== "all") {
            query.source_type = nextFilters.source_type;
        }

        // Omitting `page` intentionally resets pagination to page 1 when filters change
        router.get(incidentsIndexUrl, query, {
            preserveState: true,
            preserveScroll: true,
            onStart: () => setIsLoading(true),
            onFinish: () => setIsLoading(false),
        });
    };

    // Debounce search input before triggering server-side Inertia GET
    useEffect(() => {
        if (searchInput === lastSyncedSearchRef.current) {
            return;
        }

        const timer = setTimeout(() => {
            lastSyncedSearchRef.current = searchInput;
            navigateWithFilters({
                ...backendFilters,
                search: searchInput,
            });
        }, 300);

        return () => clearTimeout(timer);
    }, [searchInput]);

    const handleStatusChange = (status) => {
        navigateWithFilters({
            ...backendFilters,
            search: searchInput,
            status,
        });
    };

    const handleSeverityChange = (severity) => {
        navigateWithFilters({
            ...backendFilters,
            search: searchInput,
            severity,
        });
    };

    const handleSourceTypeChange = (sourceType) => {
        navigateWithFilters({
            ...backendFilters,
            search: searchInput,
            source_type: sourceType,
        });
    };

    const handleClearFilters = () => {
        lastSyncedSearchRef.current = "";
        setSearchInput("");
        navigateWithFilters({
            search: "",
            status: "all",
            severity: "all",
            source_type: "all",
        });
    };

    const isFiltered = Boolean(
        backendFilters.search ||
        backendFilters.status !== "all" ||
        backendFilters.severity !== "all" ||
        backendFilters.source_type !== "all"
    );

    const totalResults = pagination ? pagination.total : incidentList.length;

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
                                    Incidents
                                </span>
                            </nav>

                            <h1 className="mt-1 text-xl font-bold tracking-tight text-gray-900 dark:text-gray-100">
                                Incidents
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
            <Head title={`${projectName} — Incidents`} />

            <div className="py-8">
                <div className="mx-auto max-w-7xl space-y-6 px-4 sm:px-6 lg:px-8">
                    {/* Operational Context Banner */}
                    <div className="rounded-2xl border border-slate-200 bg-white p-4 text-xs leading-5 text-slate-600 shadow-2xs dark:border-gray-700 dark:bg-gray-800 dark:text-gray-300">
                        <div className="flex items-start gap-3">
                            <AlertOctagon size={18} className="mt-0.5 shrink-0 text-amber-600 dark:text-amber-400" aria-hidden="true" />
                            <div>
                                <strong className="font-semibold text-slate-900 dark:text-gray-100">Correlated Incident Management:</strong> Incidents are automatically created and updated when PulseOps correlates uptime monitor outages and exception spikes. Summary counts below reflect the entire project.
                            </div>
                        </div>
                    </div>

                    {/* Project-Wide Summary Cards */}
                    <IncidentSummaryCards summary={normalizedSummary} />

                    {/* Server-Side Search & Filters */}
                    <IncidentFilters
                        searchValue={searchInput}
                        statusValue={backendFilters.status}
                        severityValue={backendFilters.severity}
                        sourceTypeValue={backendFilters.source_type}
                        onSearchChange={setSearchInput}
                        onStatusChange={handleStatusChange}
                        onSeverityChange={handleSeverityChange}
                        onSourceTypeChange={handleSourceTypeChange}
                        onClearFilters={handleClearFilters}
                        isFiltered={isFiltered}
                        isLoading={isLoading}
                        totalResults={totalResults}
                        showingCount={incidentList.length}
                    />

                    {/* Incidents List or Empty States */}
                    {incidentList.length === 0 ? (
                        <IncidentEmptyState
                            isFiltered={isFiltered}
                            onClearFilters={handleClearFilters}
                        />
                    ) : (
                        <div className="space-y-4">
                            <div className="space-y-3">
                                {incidentList.map((incident) => (
                                    <IncidentCard
                                        key={incident.id}
                                        incident={incident}
                                        project={project}
                                    />
                                ))}
                            </div>

                            {paginated && pagination && (
                                <IncidentPagination pagination={pagination} />
                            )}
                        </div>
                    )}
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
