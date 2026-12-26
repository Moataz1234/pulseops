export default function MetricCard({
    label,
    value,
    icon: Icon,
    iconClass = "bg-blue-50 text-blue-600 dark:bg-blue-950/60 dark:text-blue-400",
    valueClass = "text-slate-900 dark:text-gray-100",
    description,
    breakdowns = [],
}) {
    const visibleBreakdowns = Array.isArray(breakdowns)
        ? breakdowns.filter((b) => b && b.value !== null && b.value !== undefined)
        : [];

    return (
        <div className="flex h-full flex-col justify-between rounded-2xl border border-slate-200 bg-white p-4 shadow-2xs dark:border-gray-700 dark:bg-gray-800">
            <div>
                <div className="flex items-start justify-between gap-2.5">
                    <span className="text-[11px] font-semibold uppercase tracking-wider text-slate-500 dark:text-gray-400">
                        {label}
                    </span>
                    {Icon && (
                        <div className={`flex h-7 w-7 shrink-0 items-center justify-center rounded-lg ${iconClass}`}>
                            <Icon size={15} aria-hidden="true" />
                        </div>
                    )}
                </div>

                <p className={`mt-2 text-2xl font-bold leading-none tracking-tight ${valueClass}`}>
                    {value}
                </p>

                {description && (
                    <p className="mt-1.5 text-xs leading-4 text-slate-500 dark:text-gray-400">
                        {description}
                    </p>
                )}
            </div>

            {visibleBreakdowns.length > 0 && (
                <div className="mt-3 flex flex-wrap gap-x-3 gap-y-1 border-t border-slate-100 pt-2 text-[11px] text-slate-500 dark:border-gray-700 dark:text-gray-400">
                    {visibleBreakdowns.map((item) => (
                        <span key={item.label} className="inline-flex items-center gap-1">
                            <span className="font-semibold text-slate-700 dark:text-gray-200">
                                {item.value}
                            </span>
                            <span>{item.label}</span>
                        </span>
                    ))}
                </div>
            )}
        </div>
    );
}
