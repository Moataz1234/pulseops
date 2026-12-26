export default function DeliveryHistoryFilters({
    channelValue = "all",
    statusValue = "all",
    onChannelChange,
    onStatusChange,
    onClearFilters,
    isFiltered = false,
    isLoading = false,
    totalResults = 0,
    showingCount = 0,
}) {
    return (
        <div className="rounded-2xl border border-slate-200 bg-white p-4 shadow-2xs dark:border-gray-700 dark:bg-gray-800">
            <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div className="flex flex-wrap items-center gap-3">
                    {/* Channel Select */}
                    <select
                        value={channelValue}
                        onChange={(e) => onChannelChange(e.target.value)}
                        aria-label="Filter deliveries by channel"
                        className="rounded-xl border border-slate-300 bg-white py-1.5 pl-3 pr-8 text-xs font-semibold text-slate-700 shadow-2xs transition focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-100 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200 dark:focus:ring-blue-950"
                    >
                        <option value="all">All channels</option>
                        <option value="in_app">In-App</option>
                        <option value="email">Email</option>
                        <option value="webhook">Webhook</option>
                    </select>

                    {/* Status Select */}
                    <select
                        value={statusValue}
                        onChange={(e) => onStatusChange(e.target.value)}
                        aria-label="Filter deliveries by status"
                        className="rounded-xl border border-slate-300 bg-white py-1.5 pl-3 pr-8 text-xs font-semibold text-slate-700 shadow-2xs transition focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-100 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200 dark:focus:ring-blue-950"
                    >
                        <option value="all">All statuses</option>
                        <option value="pending">Pending</option>
                        <option value="processing">Processing</option>
                        <option value="sent">Sent</option>
                        <option value="failed">Failed</option>
                        <option value="skipped">Skipped</option>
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

                <div className="flex items-center gap-3 text-xs text-slate-500 dark:text-gray-400">
                    <span>
                        Showing <strong className="font-semibold text-slate-800 dark:text-gray-200">{showingCount}</strong> of{" "}
                        <strong className="font-semibold text-slate-800 dark:text-gray-200">{totalResults}</strong> deliver{totalResults === 1 ? "y" : "ies"}
                    </span>
                    {isLoading && (
                        <span className="font-medium text-blue-600 dark:text-blue-400">
                            Updating...
                        </span>
                    )}
                </div>
            </div>
        </div>
    );
}
