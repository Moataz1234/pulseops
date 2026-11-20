import { FolderPlus, Plus } from "lucide-react";

export default function EmptyProjects({ onCreate }) {
    return (
        <div className="flex min-h-[380px] flex-col items-center justify-center rounded-2xl border-2 border-dashed border-slate-200 bg-white/70 px-6 py-12 text-center shadow-xs backdrop-blur-xs transition dark:border-gray-700 dark:bg-gray-800/80">
            {/* Icon */}
            <div className="mb-5 flex h-16 w-16 items-center justify-center rounded-2xl bg-blue-50 text-blue-600 dark:bg-blue-950/60 dark:text-blue-400">
                <FolderPlus size={32} strokeWidth={1.75} />
            </div>

            {/* Content */}
            <h3 className="text-xl font-semibold text-slate-900 dark:text-gray-100">
                No projects yet
            </h3>

            <p className="mt-2 max-w-md text-sm leading-6 text-slate-500 dark:text-gray-400">
                Create your first project to start tracking application
                errors, monitoring uptime, and managing incidents with PulseOps.
            </p>

            {/* Action */}
            <button
                type="button"
                onClick={onCreate}
                className="mt-6 inline-flex items-center gap-2 rounded-xl bg-blue-600 px-5 py-3 text-sm font-semibold text-white shadow-xs transition hover:bg-blue-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2 active:bg-blue-800 dark:bg-blue-600 dark:hover:bg-blue-500 dark:focus-visible:ring-offset-gray-900"
            >
                <Plus size={18} />
                Create your first project
            </button>
        </div>
    );
}
