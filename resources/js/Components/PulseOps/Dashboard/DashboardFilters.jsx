import { Listbox, ListboxButton, ListboxOption, ListboxOptions } from "@headlessui/react";
import { RefreshCw, Clock, FolderKanban, ChevronDown, Check } from "lucide-react";
import { formatUtcTimestamp } from "./dataAdapter";

const TIME_RANGES = [
    { key: "24h", label: "24h" },
    { key: "7d", label: "7d" },
    { key: "30d", label: "30d" },
];

export default function DashboardFilters({
    projects = [],
    projectId = "all",
    range = "24h",
    lastCalculatedAt = null,
    isLoading = false,
    onProjectChange,
    onRangeChange,
    onRefresh,
}) {
    const selectedValue = String(projectId || "all");
    const selectedProject = projects.find((p) => String(p.id) === selectedValue);
    const selectedLabel = selectedProject ? selectedProject.name : "All Projects";

    return (
        <div className="flex flex-col gap-2.5 lg:flex-row lg:items-center lg:justify-between">
            <div className="flex flex-wrap items-center gap-2.5">
                {/* Project Selector */}
                <Listbox
                    value={selectedValue}
                    onChange={(val) => onProjectChange(val)}
                    disabled={isLoading}
                >
                    <div className="relative">
                        <ListboxButton
                            aria-label="Filter dashboard by project"
                            className="inline-flex h-9 min-w-[152px] items-center justify-between gap-2 rounded-xl border border-slate-300 bg-white px-3 text-xs font-semibold text-slate-700 shadow-2xs transition hover:bg-slate-50 focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-100 disabled:cursor-not-allowed disabled:opacity-60 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200 dark:hover:bg-gray-800 dark:focus:ring-blue-950"
                        >
                            <span className="inline-flex items-center gap-2 truncate">
                                <FolderKanban
                                    size={14}
                                    className="shrink-0 text-slate-400 dark:text-gray-500"
                                    aria-hidden="true"
                                />
                                <span className="truncate">{selectedLabel}</span>
                            </span>
                            <ChevronDown
                                size={14}
                                className="shrink-0 text-slate-400 dark:text-gray-500"
                                aria-hidden="true"
                            />
                        </ListboxButton>

                        <ListboxOptions
                            anchor="bottom start"
                            className="z-30 mt-1.5 w-56 rounded-xl border border-slate-200 bg-white p-1 shadow-lg focus:outline-none dark:border-gray-700 dark:bg-gray-800"
                        >
                            <ListboxOption
                                value="all"
                                className="group flex cursor-pointer items-center justify-between rounded-lg px-2.5 py-2 text-xs font-medium text-slate-700 data-[focus]:bg-slate-100 dark:text-gray-200 dark:data-[focus]:bg-gray-700/70"
                            >
                                <span className="truncate">All Projects</span>
                                <Check
                                    size={14}
                                    className="invisible shrink-0 text-blue-600 group-data-[selected]:visible dark:text-blue-400"
                                    aria-hidden="true"
                                />
                            </ListboxOption>
                            {projects.map((project) => (
                                <ListboxOption
                                    key={project.id}
                                    value={String(project.id)}
                                    className="group flex cursor-pointer items-center justify-between rounded-lg px-2.5 py-2 text-xs font-medium text-slate-700 data-[focus]:bg-slate-100 dark:text-gray-200 dark:data-[focus]:bg-gray-700/70"
                                >
                                    <span className="truncate">{project.name}</span>
                                    <Check
                                        size={14}
                                        className="invisible shrink-0 text-blue-600 group-data-[selected]:visible dark:text-blue-400"
                                        aria-hidden="true"
                                    />
                                </ListboxOption>
                            ))}
                        </ListboxOptions>
                    </div>
                </Listbox>

                {/* Time Range Segmented Control */}
                <div
                    role="group"
                    aria-label="Select analytics time range"
                    className="inline-flex h-9 items-center rounded-xl border border-slate-200 bg-slate-100/80 p-1 dark:border-gray-700 dark:bg-gray-900"
                >
                    {TIME_RANGES.map((item) => (
                        <button
                            key={item.key}
                            type="button"
                            disabled={isLoading}
                            onClick={() => onRangeChange(item.key)}
                            aria-pressed={range === item.key}
                            className={`rounded-lg px-3 py-1 text-xs font-semibold transition disabled:opacity-60 ${
                                range === item.key
                                    ? "bg-white text-slate-900 shadow-2xs dark:bg-gray-800 dark:text-gray-100"
                                    : "text-slate-600 hover:text-slate-900 dark:text-gray-400 dark:hover:text-gray-200"
                            }`}
                        >
                            {item.label}
                        </button>
                    ))}
                </div>
            </div>

            {/* Refresh & Last Updated */}
            <div className="flex flex-wrap items-center gap-2.5">
                <span className="inline-flex items-center gap-1.5 text-xs text-slate-500 dark:text-gray-400">
                    <Clock size={13} className="text-slate-400 dark:text-gray-500" aria-hidden="true" />
                    <span>
                        Calculated: {lastCalculatedAt ? formatUtcTimestamp(lastCalculatedAt) : "—"}
                    </span>
                </span>

                <button
                    type="button"
                    onClick={onRefresh}
                    disabled={isLoading}
                    aria-label="Reload dashboard data"
                    title="Reloads dashboard view (analytics are cached up to 45s on the server)"
                    className="inline-flex h-9 items-center gap-1.5 rounded-xl border border-slate-300 bg-white px-3 text-xs font-semibold text-slate-700 shadow-2xs transition hover:bg-slate-50 focus:outline-none focus:ring-2 focus:ring-blue-500 disabled:cursor-not-allowed disabled:opacity-60 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700"
                >
                    <RefreshCw
                        size={14}
                        className={isLoading ? "animate-spin" : ""}
                        aria-hidden="true"
                    />
                    <span>{isLoading ? "Refreshing..." : "Refresh"}</span>
                </button>
            </div>
        </div>
    );
}
