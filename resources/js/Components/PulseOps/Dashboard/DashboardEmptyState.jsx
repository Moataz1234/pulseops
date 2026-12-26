import { Link } from "@inertiajs/react";
import { BarChart3, FolderPlus } from "lucide-react";

export default function DashboardEmptyState({
    title = "No analytics data available",
    description = "Connect a project or wait for backend telemetry data to populate your dashboard metrics.",
    showProjectsLink = false,
}) {
    const projectsUrl =
        typeof route === "function" && route().has?.("projects.index")
            ? route("projects.index")
            : "/projects";

    return (
        <div className="flex min-h-[260px] flex-col items-center justify-center rounded-2xl border-2 border-dashed border-slate-200 bg-white/70 px-6 py-10 text-center shadow-2xs dark:border-gray-700 dark:bg-gray-800/80">
            <div className="mb-3 flex h-12 w-12 items-center justify-center rounded-2xl bg-slate-100 text-slate-500 dark:bg-gray-700 dark:text-gray-300">
                {showProjectsLink ? (
                    <FolderPlus size={24} aria-hidden="true" />
                ) : (
                    <BarChart3 size={24} aria-hidden="true" />
                )}
            </div>
            <h3 className="text-sm font-semibold text-slate-900 dark:text-gray-100">
                {title}
            </h3>
            <p className="mt-1.5 max-w-md text-xs leading-5 text-slate-500 dark:text-gray-400">
                {description}
            </p>
            {showProjectsLink && (
                <Link
                    href={projectsUrl}
                    className="mt-5 inline-flex items-center gap-2 rounded-xl bg-blue-600 px-4 py-2 text-xs font-semibold text-white shadow-xs transition hover:bg-blue-700 focus:outline-none focus:ring-2 focus:ring-blue-500 dark:bg-blue-600 dark:hover:bg-blue-500"
                >
                    <FolderPlus size={14} aria-hidden="true" />
                    <span>Go to Projects</span>
                </Link>
            )}
        </div>
    );
}
