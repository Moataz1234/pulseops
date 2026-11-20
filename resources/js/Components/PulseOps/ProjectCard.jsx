import { Link } from "@inertiajs/react";
import { FolderKanban, ArrowUpRight, Calendar, Key } from "lucide-react";

export default function ProjectCard({ project }) {
    const formattedDate = project.created_at
        ? new Date(project.created_at).toLocaleDateString("en-US", {
              year: "numeric",
              month: "short",
              day: "numeric",
          })
        : null;

    const projectUrl = route ? route("projects.show", project.id) : `/projects/${project.id}`;

    return (
        <div className="group relative flex flex-col justify-between rounded-2xl border border-slate-200/90 bg-white p-6 shadow-xs transition-all duration-200 hover:-translate-y-0.5 hover:border-slate-300 hover:shadow-md dark:border-gray-700 dark:bg-gray-800">
            <div>
                <div className="flex items-start justify-between">
                    <div className="flex h-12 w-12 items-center justify-center rounded-xl bg-blue-50 text-blue-600 transition-colors group-hover:bg-blue-100 group-hover:text-blue-700 dark:bg-blue-950/60 dark:text-blue-400">
                        <FolderKanban size={24} />
                    </div>

                    <Link
                        href={projectUrl}
                        className="inline-flex h-9 w-9 items-center justify-center rounded-lg text-slate-400 transition-colors hover:bg-slate-100 hover:text-blue-600 focus:outline-none focus:ring-2 focus:ring-blue-500 dark:text-gray-400 dark:hover:bg-gray-700 dark:hover:text-blue-400"
                        aria-label={`View details for ${project.name}`}
                    >
                        <ArrowUpRight size={20} />
                    </Link>
                </div>

                <div className="mt-5">
                    <h3 className="text-lg font-semibold text-slate-900 group-hover:text-blue-600 dark:text-gray-100 dark:group-hover:text-blue-400">
                        <Link href={projectUrl} className="focus:outline-none focus:underline">
                            {project.name}
                        </Link>
                    </h3>

                    <div className="mt-2 flex flex-wrap items-center gap-2">
                        <span className="inline-flex items-center rounded-md bg-slate-100 px-2 py-0.5 font-mono text-xs text-slate-600 dark:bg-gray-700 dark:text-gray-300">
                            {project.slug}
                        </span>
                    </div>
                </div>
            </div>

            <div className="mt-6 flex items-center justify-between border-t border-slate-100 pt-4 text-xs text-slate-500 dark:border-gray-700 dark:text-gray-400">
                {formattedDate && (
                    <span className="inline-flex items-center gap-1.5">
                        <Calendar size={13} className="text-slate-400 dark:text-gray-500" />
                        <span>{formattedDate}</span>
                    </span>
                )}
                <span className="inline-flex items-center gap-1 text-slate-500 dark:text-gray-400">
                    <Key size={13} className="text-slate-400 dark:text-gray-500" />
                    <span>Protected</span>
                </span>
            </div>
        </div>
    );
}
