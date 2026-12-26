export default function AlertPreferences({ data, setData, errors, processing }) {
    return (
        <div className="space-y-4">
            <div>
                <h3 className="text-sm font-bold text-slate-900 dark:text-gray-100">
                    Alert Preferences
                </h3>
                <p className="mt-0.5 text-xs text-slate-500 dark:text-gray-400">
                    Control which incident severities and lifecycle events trigger notifications.
                </p>
            </div>

            {/* Minimum Severity */}
            <div className="rounded-xl border border-slate-200 bg-slate-50/50 p-4 dark:border-gray-700 dark:bg-gray-900/40">
                <label
                    htmlFor="min-severity"
                    className="mb-1.5 block text-xs font-semibold uppercase tracking-wider text-slate-700 dark:text-gray-300"
                >
                    Minimum Severity Threshold
                </label>
                <select
                    id="min-severity"
                    value={data.min_severity}
                    onChange={(e) => setData("min_severity", e.target.value)}
                    disabled={processing}
                    className="w-full rounded-xl border border-slate-300 bg-white px-3.5 py-2.5 text-sm font-medium text-slate-800 outline-none transition focus:border-blue-500 focus:ring-2 focus:ring-blue-100 sm:max-w-xs dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200 dark:focus:ring-blue-950"
                >
                    <option value="warning">Warning and Critical</option>
                    <option value="critical">Critical only</option>
                </select>
                {errors.min_severity && (
                    <p role="alert" className="mt-1.5 text-xs font-medium text-red-600 dark:text-red-400">
                        {errors.min_severity}
                    </p>
                )}
            </div>

            {/* Lifecycle Event Toggles */}
            <div className="space-y-2.5 rounded-xl border border-slate-200 bg-slate-50/50 p-4 dark:border-gray-700 dark:bg-gray-900/40">
                <span className="block text-xs font-semibold uppercase tracking-wider text-slate-700 dark:text-gray-300">
                    Trigger Events
                </span>

                {[
                    {
                        id: "notify-opened",
                        field: "notify_on_opened",
                        label: "Notify on incident opened",
                        description: "Alert when a new incident is created from correlated telemetry.",
                    },
                    {
                        id: "notify-reopened",
                        field: "notify_on_reopened",
                        label: "Notify on incident reopened",
                        description: "Alert if a previously resolved incident recurs and reopens.",
                    },
                    {
                        id: "notify-resolved",
                        field: "notify_on_resolved",
                        label: "Notify on incident resolved",
                        description: "Alert when an active incident is resolved (automatically or manually).",
                    },
                ].map((item) => (
                    <label
                        key={item.id}
                        htmlFor={item.id}
                        className="flex cursor-pointer items-start justify-between gap-4 rounded-lg p-2 transition hover:bg-white dark:hover:bg-gray-800/70"
                    >
                        <div>
                            <span className="block text-sm font-medium text-slate-900 dark:text-gray-100">
                                {item.label}
                            </span>
                            <span className="block text-xs text-slate-500 dark:text-gray-400">
                                {item.description}
                            </span>
                        </div>
                        <input
                            id={item.id}
                            type="checkbox"
                            checked={Boolean(data[item.field])}
                            onChange={(e) => setData(item.field, e.target.checked)}
                            disabled={processing}
                            className="mt-1 h-4 w-4 rounded border-slate-300 text-blue-600 focus:ring-blue-500 disabled:opacity-50 dark:border-gray-600 dark:bg-gray-800"
                        />
                    </label>
                ))}
            </div>
        </div>
    );
}
