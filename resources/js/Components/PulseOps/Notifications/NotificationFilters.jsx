export default function NotificationFilters({
    statusValue = "all",
    onStatusChange,
    isLoading = false,
    totalResults = 0,
    showingCount = 0,
}) {
    return (
        <div className="flex flex-col gap-3 rounded-2xl border border-slate-200 bg-white p-4 shadow-2xs sm:flex-row sm:items-center sm:justify-between dark:border-gray-700 dark:bg-gray-800">
            <div
                role="group"
                aria-label="Filter notifications by read status"
                className="inline-flex rounded-xl border border-slate-200 bg-slate-50 p-1 dark:border-gray-700 dark:bg-gray-900"
            >
                {[
                    { key: "all", label: "All" },
                    { key: "unread", label: "Unread" },
                    { key: "read", label: "Read" },
                ].map((tab) => (
                    <button
                        key={tab.key}
                        type="button"
                        onClick={() => onStatusChange(tab.key)}
                        aria-pressed={statusValue === tab.key}
                        className={`rounded-lg px-3.5 py-1.5 text-xs font-semibold transition ${
                            statusValue === tab.key
                                ? "bg-white text-slate-900 shadow-2xs dark:bg-gray-800 dark:text-gray-100"
                                : "text-slate-600 hover:text-slate-900 dark:text-gray-400 dark:hover:text-gray-200"
                        }`}
                    >
                        {tab.label}
                    </button>
                ))}
            </div>

            <div className="flex items-center gap-3 text-xs text-slate-500 dark:text-gray-400">
                <span>
                    Showing <strong className="font-semibold text-slate-800 dark:text-gray-200">{showingCount}</strong> of{" "}
                    <strong className="font-semibold text-slate-800 dark:text-gray-200">{totalResults}</strong> notification{totalResults === 1 ? "" : "s"}
                </span>
                {isLoading && (
                    <span className="font-medium text-blue-600 dark:text-blue-400">
                        Updating...
                    </span>
                )}
            </div>
        </div>
    );
}
