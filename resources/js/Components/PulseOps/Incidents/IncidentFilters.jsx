import { Search, X } from "lucide-react";

export default function IncidentFilters({
    searchValue,
    statusValue,
    severityValue,
    sourceTypeValue,
    onSearchChange,
    onStatusChange,
    onSeverityChange,
    onSourceTypeChange,
    onClearFilters,
    isFiltered = false,
    isLoading = false,
    totalResults = 0,
    showingCount = 0,
}) {
    return (
        <div className="rounded-2xl border border-slate-200 bg-white p-4 shadow-2xs dark:border-gray-700 dark:bg-gray-800">
            <div className="flex flex-col gap-4 xl:flex-row xl:items-center xl:justify-between">
                {/* Search Input (max 120 chars) */}
                <div className="relative flex-1">
                    <div className="pointer-events-none absolute inset-y-0 left-0 flex items-center pl-3 text-slate-400 dark:text-gray-500">
                        <Search size={16} aria-hidden="true" />
                    </div>
                    <input
                        type="text"
                        value={searchValue}
                        maxLength={120}
                        onChange={(e) => onSearchChange(e.target.value)}
                        placeholder="Search incidents by title or summary..."
                        aria-label="Search incidents"
                        className="w-full rounded-xl border border-slate-300 bg-white py-2 pl-9 pr-8 text-sm text-slate-800 placeholder-slate-400 transition focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-100 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200 dark:placeholder-gray-500 dark:focus:ring-blue-950"
                    />
                    {searchValue && (
                        <button
                            type="button"
                            onClick={() => onSearchChange("")}
                            className="absolute inset-y-0 right-0 flex items-center pr-2.5 text-slate-400 hover:text-slate-600 dark:text-gray-400 dark:hover:text-gray-200"
                            aria-label="Clear search query"
                        >
                            <X size={15} />
                        </button>
                    )}
                </div>

                {/* Filter Controls */}
                <div className="flex flex-wrap items-center gap-3">
                    {/* Status Segmented Control */}
                    <div
                        role="group"
                        aria-label="Filter by status"
                        className="inline-flex flex-wrap rounded-xl border border-slate-200 bg-slate-50 p-1 dark:border-gray-700 dark:bg-gray-900"
                    >
                        {["all", "open", "acknowledged", "resolved"].map((status) => (
                            <button
                                key={status}
                                type="button"
                                onClick={() => onStatusChange(status)}
                                aria-pressed={statusValue === status}
                                className={`rounded-lg px-2.5 py-1 text-xs font-semibold capitalize transition ${
                                    statusValue === status
                                        ? "bg-white text-slate-900 shadow-2xs dark:bg-gray-800 dark:text-gray-100"
                                        : "text-slate-600 hover:text-slate-900 dark:text-gray-400 dark:hover:text-gray-200"
                                }`}
                            >
                                {status}
                            </button>
                        ))}
                    </div>

                    {/* Severity Select */}
                    <select
                        value={severityValue}
                        onChange={(e) => onSeverityChange(e.target.value)}
                        aria-label="Filter by severity"
                        className="rounded-xl border border-slate-300 bg-white py-1.5 pl-3 pr-8 text-xs font-semibold text-slate-700 shadow-2xs transition focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-100 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200 dark:focus:ring-blue-950"
                    >
                        <option value="all">All severities</option>
                        <option value="critical">Critical</option>
                        <option value="warning">Warning</option>
                    </select>

                    {/* Source Type Select */}
                    <select
                        value={sourceTypeValue}
                        onChange={(e) => onSourceTypeChange(e.target.value)}
                        aria-label="Filter by source type"
                        className="rounded-xl border border-slate-300 bg-white py-1.5 pl-3 pr-8 text-xs font-semibold text-slate-700 shadow-2xs transition focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-100 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200 dark:focus:ring-blue-950"
                    >
                        <option value="all">All sources</option>
                        <option value="monitor">Uptime Monitor</option>
                        <option value="error_issue">Error Issue</option>
                    </select>

                    {isFiltered && (
                        <button
                            type="button"
                            onClick={onClearFilters}
                            className="text-xs font-medium text-blue-600 hover:underline focus:outline-none focus:underline dark:text-blue-400"
                        >
                            Clear filters
                        </button>
                    )}
                </div>
            </div>

            {/* Footer Metadata */}
            <div className="mt-3 flex flex-wrap items-center justify-between gap-2 border-t border-slate-100 pt-3 text-xs text-slate-500 dark:border-gray-700 dark:text-gray-400">
                <span>
                    Showing <strong className="font-semibold text-slate-800 dark:text-gray-200">{showingCount}</strong> of{" "}
                    <strong className="font-semibold text-slate-800 dark:text-gray-200">{totalResults}</strong> matching incident{totalResults === 1 ? "" : "s"}
                </span>

                <div className="flex items-center gap-3">
                    {isLoading && (
                        <span className="font-medium text-blue-600 dark:text-blue-400">
                            Updating results...
                        </span>
                    )}
                    {isFiltered && !isLoading && (
                        <span className="font-medium text-amber-600 dark:text-amber-400">
                            Server-filtered view
                        </span>
                    )}
                </div>
            </div>
        </div>
    );
}
