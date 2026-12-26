import { useState, useMemo } from "react";
import { Head, Link, usePage } from "@inertiajs/react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import ErrorStatusBadge from "@/Components/PulseOps/Errors/ErrorStatusBadge";
import ErrorEventCard from "@/Components/PulseOps/Errors/ErrorEventCard";
import { useRealtimeReload } from "@/Hooks/useRealtimeReload";
import { normalizeEvents } from "@/Components/PulseOps/Errors/dataAdapter";
import {
    ArrowLeft,
    Copy,
    Check,
    Calendar,
    Clock,
    Activity,
    FileCode,
    Layers,
    AlertCircle,
} from "lucide-react";

export default function Show({ auth, project, issue, events = [] }) {
    const userId = auth?.user?.id || usePage().props.auth?.user?.id || null;
    const projectId = project?.id || "";
    const issueId = issue?.id || "";

    useRealtimeReload({
        userId,
        channel: projectId ? `project.${projectId}` : null,
        event: ".errors.updated",
        only: ["issue", "events"],
        shouldReload: (payload) => !payload?.issue_id || String(payload.issue_id) === String(issueId),
        debounceMs: 1200,
        maxWaitMs: 5000,
    });

    const [copiedClass, setCopiedClass] = useState(false);
    const [copiedFile, setCopiedFile] = useState(false);

    const normalizedEventsList = useMemo(() => normalizeEvents(events), [events]);

    const projectName = project?.name || "Project";

    const errorsIndexUrl =
        typeof route === "function" && projectId
            ? route("projects.errors.index", projectId)
            : `/projects/${projectId}/errors`;

    const projectShowUrl =
        typeof route === "function" && projectId
            ? route("projects.show", projectId)
            : `/projects/${projectId}`;

    const formattedFirstSeen = issue?.first_seen_at
        ? new Date(issue.first_seen_at).toLocaleString("en-US", {
              year: "numeric",
              month: "short",
              day: "numeric",
              hour: "2-digit",
              minute: "2-digit",
          })
        : "Unknown";

    const formattedLastSeen = issue?.last_seen_at
        ? new Date(issue.last_seen_at).toLocaleString("en-US", {
              year: "numeric",
              month: "short",
              day: "numeric",
              hour: "2-digit",
              minute: "2-digit",
          })
        : "Unknown";

    const handleCopyClass = async () => {
        if (!issue?.exception_class) return;
        try {
            if (navigator?.clipboard?.writeText) {
                await navigator.clipboard.writeText(issue.exception_class);
            } else {
                const textArea = document.createElement("textarea");
                textArea.value = issue.exception_class;
                document.body.appendChild(textArea);
                textArea.select();
                document.execCommand("copy");
                document.body.removeChild(textArea);
            }
            setCopiedClass(true);
            setTimeout(() => setCopiedClass(false), 2000);
        } catch {
            // Silently fallback without logging
        }
    };

    const handleCopyFile = async () => {
        const fileString = `${issue?.file || ""}${issue?.line ? `:${issue.line}` : ""}`;
        if (!fileString) return;
        try {
            if (navigator?.clipboard?.writeText) {
                await navigator.clipboard.writeText(fileString);
            } else {
                const textArea = document.createElement("textarea");
                textArea.value = fileString;
                document.body.appendChild(textArea);
                textArea.select();
                document.execCommand("copy");
                document.body.removeChild(textArea);
            }
            setCopiedFile(true);
            setTimeout(() => setCopiedFile(false), 2000);
        } catch {
            // Silently fallback without logging
        }
    };

    const occurrences = Number(issue?.occurrences_count) || 1;

    return (
        <AuthenticatedLayout
            header={
                <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                    <div className="flex items-center gap-4">
                        <Link
                            href={errorsIndexUrl}
                            className="inline-flex h-9 w-9 items-center justify-center rounded-xl border border-slate-200 bg-white text-slate-500 shadow-2xs transition hover:bg-slate-50 hover:text-slate-800 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-400 dark:hover:bg-gray-700 dark:hover:text-gray-200"
                            aria-label="Back to errors list"
                        >
                            <ArrowLeft size={18} />
                        </Link>

                        <div>
                            {/* Breadcrumbs */}
                            <nav aria-label="Breadcrumb" className="flex items-center gap-1.5 text-xs text-slate-500 dark:text-gray-400">
                                <Link
                                    href={typeof route === "function" ? route("projects.index") : "/projects"}
                                    className="hover:underline"
                                >
                                    Projects
                                </Link>
                                <span>/</span>
                                <Link href={projectShowUrl} className="hover:underline">
                                    {projectName}
                                </Link>
                                <span>/</span>
                                <Link href={errorsIndexUrl} className="hover:underline">
                                    Errors
                                </Link>
                                <span>/</span>
                                <span className="font-semibold text-slate-800 dark:text-gray-200">
                                    Issue Detail
                                </span>
                            </nav>

                            <h1 className="mt-1 text-xl font-bold tracking-tight text-gray-900 dark:text-gray-100">
                                Issue Details
                            </h1>
                        </div>
                    </div>

                    <Link
                        href={errorsIndexUrl}
                        className="inline-flex items-center gap-1.5 rounded-xl border border-slate-300 bg-white px-3.5 py-2 text-xs font-semibold text-slate-700 shadow-2xs transition hover:bg-slate-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700"
                    >
                        <ArrowLeft size={14} />
                        <span>All Issues</span>
                    </Link>
                </div>
            }
        >
            <Head title={`${issue?.exception_class || "Error"} — PulseOps`} />

            <div className="py-8">
                <div className="mx-auto max-w-7xl space-y-6 px-4 sm:px-6 lg:px-8">
                    {/* Header Card: Exception Class, Status, and Message */}
                    <div className="rounded-2xl border border-slate-200 bg-white p-6 shadow-2xs sm:p-7 dark:border-gray-700 dark:bg-gray-800">
                        <div className="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
                            <div className="min-w-0 flex-1">
                                <div className="flex flex-wrap items-center gap-3">
                                    <h2 className="font-mono text-lg font-bold text-slate-900 break-all sm:text-xl dark:text-gray-100">
                                        {issue?.exception_class || "UnhandledException"}
                                    </h2>

                                    <button
                                        type="button"
                                        onClick={handleCopyClass}
                                        className="inline-flex items-center gap-1 rounded-md px-2 py-0.5 text-xs text-slate-500 transition hover:bg-slate-100 dark:text-gray-400 dark:hover:bg-gray-700"
                                        aria-label="Copy exception class name"
                                    >
                                        {copiedClass ? (
                                            <>
                                                <Check size={13} className="text-emerald-500" />
                                                <span className="text-emerald-500">Copied</span>
                                            </>
                                        ) : (
                                            <>
                                                <Copy size={13} />
                                                <span>Copy</span>
                                            </>
                                        )}
                                    </button>

                                    <ErrorStatusBadge status={issue?.status} />
                                </div>

                                <div className="mt-3 rounded-xl bg-slate-50 p-4 font-mono text-xs leading-6 text-slate-800 break-words dark:bg-gray-900/60 dark:text-gray-200">
                                    {issue?.message || "No exception message was provided."}
                                </div>
                            </div>
                        </div>

                        {/* File Location if available */}
                        {issue?.file && (
                            <div className="mt-4 flex flex-wrap items-center justify-between gap-2 rounded-xl border border-slate-100 bg-slate-50/70 px-4 py-2.5 text-xs dark:border-gray-700 dark:bg-gray-900/40">
                                <div className="flex items-center gap-2 text-slate-600 dark:text-gray-300">
                                    <FileCode size={14} className="text-slate-400 dark:text-gray-500" />
                                    <span className="font-mono break-all">
                                        {issue.file}
                                        {issue.line !== null && issue.line !== undefined && (
                                            <span className="font-bold text-amber-600 dark:text-amber-400">
                                                :{issue.line}
                                            </span>
                                        )}
                                    </span>
                                </div>

                                <button
                                    type="button"
                                    onClick={handleCopyFile}
                                    className="inline-flex items-center gap-1 text-slate-500 hover:text-slate-700 dark:text-gray-400 dark:hover:text-gray-200"
                                    aria-label="Copy file location"
                                >
                                    {copiedFile ? (
                                        <>
                                            <Check size={12} className="text-emerald-500" />
                                            <span className="text-emerald-500">Copied</span>
                                        </>
                                    ) : (
                                        <>
                                            <Copy size={12} />
                                            <span>Copy path</span>
                                        </>
                                    )}
                                </button>
                            </div>
                        )}
                    </div>

                    {/* Issue Overview Metrics */}
                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
                        {/* Total Events */}
                        <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-2xs dark:border-gray-700 dark:bg-gray-800">
                            <div className="flex items-center gap-1.5 text-xs font-medium text-slate-500 dark:text-gray-400">
                                <Activity size={14} className="text-slate-400 dark:text-gray-500" />
                                <span>Total Events</span>
                            </div>
                            <p className="mt-2 text-2xl font-bold tracking-tight text-slate-900 dark:text-gray-100">
                                {occurrences.toLocaleString()}
                            </p>
                        </div>

                        {/* First Seen */}
                        <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-2xs dark:border-gray-700 dark:bg-gray-800">
                            <div className="flex items-center gap-1.5 text-xs font-medium text-slate-500 dark:text-gray-400">
                                <Calendar size={14} className="text-slate-400 dark:text-gray-500" />
                                <span>First Seen</span>
                            </div>
                            <p className="mt-2 text-sm font-semibold text-slate-900 dark:text-gray-100">
                                {formattedFirstSeen}
                            </p>
                        </div>

                        {/* Last Seen */}
                        <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-2xs dark:border-gray-700 dark:bg-gray-800">
                            <div className="flex items-center gap-1.5 text-xs font-medium text-slate-500 dark:text-gray-400">
                                <Clock size={14} className="text-slate-400 dark:text-gray-500" />
                                <span>Last Seen</span>
                            </div>
                            <p className="mt-2 text-sm font-semibold text-slate-900 dark:text-gray-100">
                                {formattedLastSeen}
                            </p>
                        </div>
                    </div>

                    {/* Recent Events / Occurrences Section */}
                    <div>
                        <div className="mb-4 flex items-center justify-between">
                            <div>
                                <h3 className="text-base font-bold text-slate-900 dark:text-gray-100">
                                    Recent Occurrences
                                </h3>
                                <p className="mt-0.5 text-xs text-slate-500 dark:text-gray-400">
                                    Showing up to {normalizedEventsList.length} recorded occurrence{normalizedEventsList.length === 1 ? "" : "s"} with stack traces and context.
                                </p>
                            </div>

                            <span className="inline-flex items-center gap-1.5 rounded-lg bg-slate-100 px-2.5 py-1 text-xs font-medium text-slate-700 dark:bg-gray-700 dark:text-gray-300">
                                <Layers size={13} />
                                <span>{normalizedEventsList.length} loaded</span>
                            </span>
                        </div>

                        {normalizedEventsList.length === 0 ? (
                            <div className="rounded-2xl border border-dashed border-slate-200 bg-white p-8 text-center text-xs text-slate-500 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-400">
                                <AlertCircle size={24} className="mx-auto mb-2 text-slate-400" />
                                No individual event occurrences are currently retained for this issue.
                            </div>
                        ) : (
                            <div className="space-y-4">
                                {normalizedEventsList.map((event, index) => (
                                    <ErrorEventCard
                                        key={event.id || index}
                                        event={event}
                                        defaultExpanded={index === 0}
                                    />
                                ))}
                            </div>
                        )}
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
