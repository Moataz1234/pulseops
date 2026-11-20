import { useState, useMemo } from "react";
import { Head } from "@inertiajs/react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import ProjectCard from "@/Components/PulseOps/ProjectCard";
import EmptyProjects from "@/Components/PulseOps/EmptyProjects";
import CreateProjectModal from "@/Components/PulseOps/CreateProjectModal";
import { Plus, Search, Layers } from "lucide-react";

export default function Index({ auth, projects = [] }) {
    const [isCreateModalOpen, setIsCreateModalOpen] = useState(false);
    const [searchQuery, setSearchQuery] = useState("");

    // Filter projects client-side if user types in search
    const filteredProjects = useMemo(() => {
        if (!searchQuery.trim()) return projects;
        const query = searchQuery.toLowerCase();
        return projects.filter(
            (project) =>
                project.name?.toLowerCase().includes(query) ||
                project.slug?.toLowerCase().includes(query)
        );
    }, [projects, searchQuery]);

    return (
        <AuthenticatedLayout
            header={
                <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <h1 className="text-xl font-bold tracking-tight text-gray-900 dark:text-gray-100">
                            Projects
                        </h1>
                        <p className="mt-1 text-sm text-gray-500 dark:text-gray-400">
                            Manage and monitor your registered applications.
                        </p>
                    </div>

                    {projects.length > 0 && (
                        <button
                            type="button"
                            onClick={() => setIsCreateModalOpen(true)}
                            className="inline-flex items-center justify-center gap-2 rounded-xl bg-blue-600 px-4 py-2.5 text-sm font-semibold text-white shadow-xs transition hover:bg-blue-700 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:ring-offset-2 active:bg-blue-800 dark:bg-blue-600 dark:hover:bg-blue-500 dark:focus:ring-offset-gray-900"
                        >
                            <Plus size={18} />
                            <span>Create Project</span>
                        </button>
                    )}
                </div>
            }
        >
            <Head title="Projects" />

            <div className="py-10">
                <div className="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
                    {projects.length === 0 ? (
                        <EmptyProjects onCreate={() => setIsCreateModalOpen(true)} />
                    ) : (
                        <div className="space-y-6">
                            {/* Toolbar with count and search */}
                            <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                                <div className="flex items-center gap-2 text-sm text-slate-600 dark:text-gray-400">
                                    <Layers size={18} className="text-slate-400 dark:text-gray-500" />
                                    <span>
                                        Showing <strong className="font-semibold text-slate-900 dark:text-gray-200">{filteredProjects.length}</strong> of {projects.length} project{projects.length === 1 ? "" : "s"}
                                    </span>
                                </div>

                                {projects.length > 3 && (
                                    <div className="relative w-full sm:w-72">
                                        <div className="pointer-events-none absolute inset-y-0 left-0 flex items-center pl-3 text-slate-400 dark:text-gray-500">
                                            <Search size={16} />
                                        </div>
                                        <input
                                            type="text"
                                            value={searchQuery}
                                            onChange={(e) => setSearchQuery(e.target.value)}
                                            placeholder="Filter projects..."
                                            className="w-full rounded-xl border border-slate-300 bg-white py-2 pl-9 pr-4 text-sm text-slate-800 placeholder-slate-400 transition focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-100 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-200 dark:placeholder-gray-500 dark:focus:ring-blue-950"
                                        />
                                    </div>
                                )}
                            </div>

                            {/* Projects Grid or Filter Empty State */}
                            {filteredProjects.length > 0 ? (
                                <div className="grid grid-cols-1 gap-6 sm:grid-cols-2 lg:grid-cols-3">
                                    {filteredProjects.map((project) => (
                                        <ProjectCard key={project.id} project={project} />
                                    ))}
                                </div>
                            ) : (
                                <div className="rounded-2xl border border-slate-200 bg-white p-12 text-center shadow-2xs dark:border-gray-700 dark:bg-gray-800">
                                    <p className="text-sm text-slate-500 dark:text-gray-400">
                                        No projects match your filter "{searchQuery}".
                                    </p>
                                    <button
                                        type="button"
                                        onClick={() => setSearchQuery("")}
                                        className="mt-3 text-sm font-semibold text-blue-600 hover:underline dark:text-blue-400"
                                    >
                                        Clear filter
                                    </button>
                                </div>
                            )}
                        </div>
                    )}
                </div>
            </div>

            {/* Create Project Modal */}
            <CreateProjectModal
                open={isCreateModalOpen}
                onClose={() => setIsCreateModalOpen(false)}
            />
        </AuthenticatedLayout>
    );
}
