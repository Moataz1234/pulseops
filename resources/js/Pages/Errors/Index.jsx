import { useState, useMemo } from "react";
import { Head, Link, usePage } from "@inertiajs/react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import ErrorSummaryCards from "@/Components/PulseOps/Errors/ErrorSummaryCards";
import ErrorIssueCard from "@/Components/PulseOps/Errors/ErrorIssueCard";
import ErrorEmptyState from "@/Components/PulseOps/Errors/ErrorEmptyState";
import ErrorPagination from "@/Components/PulseOps/Errors/ErrorPagination";
import { useRealtimeReload } from "@/Hooks/useRealtimeReload";
import { normalizeIssues, isPaginated, getPaginationMetadata } from "@/Components/PulseOps/Errors/dataAdapter";
import { ArrowLeft, Search, SlidersHorizontal, ArrowUpDown, X } from "lucide-react";

export default function Index({ auth, project, issues = [] }) {
    const userId = auth?.user?.id || usePage().props.auth?.user?.id || null;
    const projectId = project?.id || "";

    useRealtimeReload({
        userId,
        channel: projectId ? `project.${projectId}` : null,
        event: ".errors.updated",
        only: ["issues"],
        debounceMs: 1200,
        maxWaitMs: 5000,
    });

    const [searchQuery, setSearchQuery] = useState("");
    const [statusFilter, setStatusFilter] = useState("all");
    const [sortBy, setSortBy] = useState("last_seen"); // 'last_seen' | 'occurrences' | 'first_seen'

    const normalizedIssuesList = useMemo(() => normalizeIssues(issues), [issues]);
    const paginated = useMemo(() => isPaginated(issues), [issues]);
    const pagination = useMemo(() => getPaginationMetadata(issues), [issues]);

    // Client-side filtering & sorting for loaded results
    const filteredIssues = useMemo(() => {
        let result = [...normalizedIssuesList];

        // Status Filter
        if (statusFilter !== "all") {
            result = result.filter(
                (issue) => (issue.status || "unresolved").toLowerCase() === statusFilter.toLowerCase()
            );
        }

        // Search Filter
        if (searchQuery.trim()) {
            const query = searchQuery.toLowerCase();
            result = result.filter((issue) => {
                const exceptionClass = (issue.exception_class || "").toLowerCase();
                const message = (issue.message || "").toLowerCase();
                return exceptionClass.includes(query) || message.includes(query);
            });
        }

        // Sorting
        result.sort((a, b) => {
            if (sortBy === "occurrences") {
                return (Number(b.occurrences_count) || 0) - (Number(a.occurrences_count) || 0);
            }
            if (sortBy === "first_seen") {
                const dateA = a.first_seen_at ? new Date(a.first_seen_at).getTime() : 0;
                const dateB = b.first_seen_at ? new Date(b.first_seen_at).getTime() : 0;
                return dateA - dateB;
            }
            // Default: last_seen descending
            const dateA = a.last_seen_at ? new Date(a.last_seen_at).getTime() : 0;
            const dateB = b.last_seen_at ? new Date(b.last_seen_at).getTime() : 0;
            return dateB - dateA;
        });

        return result;
    }, [normalizedIssuesList, statusFilter, searchQuery, sortBy]);

    const isFiltered = Boolean(searchQuery.trim() || statusFilter !== "all");

    const handleClearFilters = () => {
        setSearchQuery("");
        setStatusFilter("all");
        setSortBy("last_seen");
    };

    const projectShowUrl =
        typeof route === "function" && project?.id
            ? route("projects.show", project.id)
            : `/projects/${project?.id || ""}`;

    const projectName = project?.name || "Project";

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
                                    Errors
                                </span>
                            </nav>

                            <h1 className="mt-1 text-xl font-bold tracking-tight text-gray-900 dark:text-gray-100">
                                Error Tracking
                            </h1>
                        </div>
                    </div>

                    <Link
                        href={projectShowUrl}
                        className="inline-flex items-center gap-1.5 rounded-xl border border-slate-300 bg-white px-3.5 py-2 text-xs font-semibold text-slate-700 shadow-2xs transition hover:bg-slate-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700"
                    >
                        <ArrowLeft size={14} />
                        <span>Project Overview</span>
                    </Link>
                </div>
            }
        >
            <Head title={`${projectName} — Error Tracking`} />

            <div className="py-8">
                <div className="mx-auto max-w-7xl space-y-6 px-4 sm:px-6 lg:px-8">
                    {/* Subtitle Explaining Grouping */}
                    <div className="rounded-2xl border border-blue-100 bg-blue-50/50 p-4 text-xs leading-5 text-blue-900 dark:border-blue-900/40 dark:bg-blue-950/20 dark:text-blue-300">
                        <strong className="font-semibold">Automatic Error Grouping:</strong> Incoming exceptions are fingerprinted by stack trace and grouped into issues to eliminate alert fatigue. Individual occurrences are recorded under each issue.
                    </div>

                    {/* Summary Metrics Derived Exclusively from Data */}
                    <ErrorSummaryCards
                        issues={normalizedIssuesList}
                        isPaginated={paginated}
                    />

                    {/* Filters & Search Toolbar */}
                    <div className="rounded-2xl border border-slate-200 bg-white p-4 shadow-2xs dark:border-gray-700 dark:bg-gray-800">
                        <div className="flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
                            {/* Search Query Input */}
                            <div className="relative flex-1">
                                <div className="pointer-events-none absolute inset-y-0 left-0 flex items-center pl-3 text-slate-400 dark:text-gray-500">
                                    <Search size={16} />
                                </div>
                                <input
                                    type="text"
                                    value={searchQuery}
                                    onChange={(e) => setSearchQuery(e.target.value)}
                                    placeholder="Search by exception class or message..."
                                    aria-label="Search error issues"
                                    className="w-full rounded-xl border border-slate-300 bg-white py-2 pl-9 pr-8 text-sm text-slate-800 placeholder-slate-400 transition focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-100 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200 dark:placeholder-gray-500 dark:focus:ring-blue-950"
                                />
                                {searchQuery && (
                                    <button
                                        type="button"
                                        onClick={() => setSearchQuery("")}
                                        className="absolute inset-y-0 right-0 flex items-center pr-2.5 text-slate-400 hover:text-slate-600 dark:text-gray-400 dark:hover:text-gray-200"
                                        aria-label="Clear search query"
                                    >
                                        <X size={15} />
                                    </button>
                                )}
                            </div>

                            {/* Status Filter & Sort Options */}
                            <div className="flex flex-wrap items-center gap-3">
                                {/* Status Filter Buttons */}
                                <div className="inline-flex rounded-xl border border-slate-200 bg-slate-50 p-1 dark:border-gray-700 dark:bg-gray-900">
                                    {["all", "unresolved", "resolved", "ignored"].map((status) => (
                                        <button
                                            key={status}
                                            type="button"
                                            onClick={() => setStatusFilter(status)}
                                            className={`rounded-lg px-3 py-1 text-xs font-semibold capitalize transition ${
                                                statusFilter === status
                                                    ? "bg-white text-slate-900 shadow-2xs dark:bg-gray-800 dark:text-gray-100"
                                                    : "text-slate-600 hover:text-slate-900 dark:text-gray-400 dark:hover:text-gray-200"
                                            }`}
                                        >
                                            {status}
                                        </button>
                                    ))}
                                </div>

                                {/* Sort Dropdown */}
                                <div className="flex items-center gap-1.5">
                                    <div className="relative">
                                        <select
                                            value={sortBy}
                                            onChange={(e) => setSortBy(e.target.value)}
                                            aria-label="Sort issues by"
                                            className="rounded-xl border border-slate-300 bg-white py-1.5 pl-3 pr-8 text-xs font-semibold text-slate-700 shadow-2xs transition focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-100 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200 dark:focus:ring-blue-950"
                                        >
                                            <option value="last_seen">Last seen (newest)</option>
                                            <option value="occurrences">Occurrences (highest)</option>
                                            <option value="first_seen">First seen (oldest)</option>
                                        </select>
                                    </div>
                                </div>

                                {/* Clear Filters button */}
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

                        {/* Results Count Summary */}
                        <div className="mt-3 flex flex-wrap items-center justify-between gap-2 border-t border-slate-100 pt-3 text-xs text-slate-500 dark:border-gray-700 dark:text-gray-400">
                            <span>
                                {paginated && pagination ? (
                                    <>
                                        Showing <strong className="font-semibold text-slate-800 dark:text-gray-200">{filteredIssues.length}</strong> of {normalizedIssuesList.length} issues on this page (Page {pagination.currentPage} of {pagination.lastPage}, {pagination.total} total in database)
                                    </>
                                ) : (
                                    <>
                                        Showing <strong className="font-semibold text-slate-800 dark:text-gray-200">{filteredIssues.length}</strong> of {normalizedIssuesList.length} loaded issue{normalizedIssuesList.length === 1 ? "" : "s"}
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

                    {/* Issues List or Empty States */}
                    {normalizedIssuesList.length === 0 ? (
                        <ErrorEmptyState isFiltered={false} />
                    ) : filteredIssues.length === 0 ? (
                        <ErrorEmptyState isFiltered={true} onClearFilters={handleClearFilters} />
                    ) : (
                        <div className="space-y-4">
                            <div className="space-y-3">
                                {filteredIssues.map((issue) => (
                                    <ErrorIssueCard
                                        key={issue.id}
                                        issue={issue}
                                        project={project}
                                    />
                                ))}
                            </div>

                            {/* Server-Side Pagination Links if backend provides paginator */}
                            {paginated && pagination && (
                                <ErrorPagination pagination={pagination} />
                            )}
                        </div>
                    )}
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
