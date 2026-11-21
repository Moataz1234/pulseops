import { Activity, SearchX, Plus } from "lucide-react";

export default function MonitorEmptyState({ isFiltered = false, onAdd, onClearFilters }) {
    if (isFiltered) {
        return (
            <div className="flex min-h-[300px] flex-col items-center justify-center rounded-2xl border border-dashed border-slate-300 bg-white/70 px-6 py-10 text-center shadow-2xs backdrop-blur-xs dark:border-gray-700 dark:bg-gray-800/80">
                <div className="mb-4 flex h-14 w-14 items-center justify-center rounded-2xl bg-slate-100 text-slate-500 dark:bg-gray-700 dark:text-gray-300">
                    <SearchX size={26} strokeWidth={1.75} />
                </div>
                <h3 className="text-base font-semibold text-slate-900 dark:text-gray-100">
                    No matching monitors found
                </h3>
                <p className="mt-1.5 max-w-sm text-xs leading-5 text-slate-500 dark:text-gray-400">
                    No uptime monitors matched your search query or status filter.
                </p>
                {onClearFilters && (
                    <button
                        type="button"
                        onClick={onClearFilters}
                        className="mt-4 rounded-xl border border-slate-300 bg-white px-4 py-2 text-xs font-semibold text-slate-700 shadow-2xs transition hover:bg-slate-50 focus:outline-none focus:ring-2 focus:ring-slate-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-200 dark:hover:bg-gray-600"
                    >
                        Clear search & filters
                    </button>
                )}
            </div>
        );
    }

    return (
        <div className="flex min-h-[360px] flex-col items-center justify-center rounded-2xl border-2 border-dashed border-slate-200 bg-white/70 px-6 py-12 text-center shadow-xs backdrop-blur-xs dark:border-gray-700 dark:bg-gray-800/80">
            <div className="mb-4 flex h-16 w-16 items-center justify-center rounded-2xl bg-blue-50 text-blue-600 dark:bg-blue-950/60 dark:text-blue-400">
                <Activity size={32} strokeWidth={1.75} />
            </div>
            <h3 className="text-lg font-bold text-slate-900 dark:text-gray-100">
                No uptime monitors configured
            </h3>
            <p className="mt-2 max-w-md text-sm leading-6 text-slate-500 dark:text-gray-400">
                PulseOps checks your endpoints continuously and alerts you when your services experience downtime, latency degradation, or SSL certificate expiration.
            </p>
            {onAdd && (
                <button
                    type="button"
                    onClick={onAdd}
                    className="mt-6 inline-flex items-center gap-2 rounded-xl bg-blue-600 px-5 py-2.5 text-sm font-semibold text-white shadow-xs transition hover:bg-blue-700 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:ring-offset-2 active:bg-blue-800 dark:bg-blue-600 dark:hover:bg-blue-500 dark:focus:ring-offset-gray-900"
                >
                    <Plus size={18} />
                    <span>Add your first monitor</span>
                </button>
            )}
        </div>
    );
}
