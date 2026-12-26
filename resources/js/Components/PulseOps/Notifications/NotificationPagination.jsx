import { Link } from "@inertiajs/react";

function cleanLabel(label) {
    if (!label) return "";
    return String(label)
        .replace(/&laquo;/g, "«")
        .replace(/&raquo;/g, "»")
        .replace(/&amp;/g, "&");
}

export default function NotificationPagination({
    pagination,
    itemLabel = "items",
    ariaLabel = "Pagination",
}) {
    if (!pagination || pagination.lastPage <= 1 || !Array.isArray(pagination.links) || pagination.links.length <= 1) {
        return null;
    }

    return (
        <nav
            role="navigation"
            aria-label={ariaLabel}
            className="flex flex-col items-center justify-between gap-3 rounded-2xl border border-slate-200 bg-white p-4 text-xs shadow-2xs sm:flex-row dark:border-gray-700 dark:bg-gray-800"
        >
            <div className="text-slate-500 dark:text-gray-400">
                Showing <span className="font-semibold text-slate-800 dark:text-gray-200">{pagination.from}</span> to{" "}
                <span className="font-semibold text-slate-800 dark:text-gray-200">{pagination.to}</span> of{" "}
                <span className="font-semibold text-slate-800 dark:text-gray-200">{pagination.total}</span> {itemLabel}
            </div>

            <div className="flex flex-wrap items-center gap-1">
                {pagination.links.map((link, index) => {
                    const label = cleanLabel(link.label);

                    if (!link.url) {
                        return (
                            <span
                                key={index}
                                aria-disabled="true"
                                className="inline-flex min-h-[34px] min-w-[34px] items-center justify-center rounded-xl border border-slate-200 bg-slate-50 px-3 py-1 font-medium text-slate-400 select-none dark:border-gray-700 dark:bg-gray-800/50 dark:text-gray-500"
                            >
                                {label}
                            </span>
                        );
                    }

                    if (link.active) {
                        return (
                            <span
                                key={index}
                                aria-current="page"
                                className="inline-flex min-h-[34px] min-w-[34px] items-center justify-center rounded-xl border border-blue-600 bg-blue-600 px-3 py-1 font-semibold text-white shadow-2xs dark:border-blue-500 dark:bg-blue-600"
                            >
                                {label}
                            </span>
                        );
                    }

                    return (
                        <Link
                            key={index}
                            href={link.url}
                            preserveState
                            preserveScroll
                            className="inline-flex min-h-[34px] min-w-[34px] items-center justify-center rounded-xl border border-slate-200 bg-white px-3 py-1 font-medium text-slate-700 shadow-2xs transition hover:bg-slate-50 hover:text-blue-600 focus:outline-none focus:ring-2 focus:ring-blue-500 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-300 dark:hover:bg-gray-700 dark:hover:text-blue-400"
                        >
                            {label}
                        </Link>
                    );
                })}
            </div>
        </nav>
    );
}
