import { Link } from "@inertiajs/react";
import ErrorStatusBadge from "./ErrorStatusBadge";
import { Clock, Activity, ChevronRight } from "lucide-react";

export default function ErrorIssueCard({ issue, project }) {
    if (!issue) return null;

    const projectId = project?.id || "";
    const issueId = issue?.id || "";

    const detailUrl =
        typeof route === "function" && projectId && issueId
            ? route("projects.errors.show", { project: projectId, issue: issueId })
            : `/projects/${projectId}/errors/${issueId}`;

    const formattedLastSeen = issue.last_seen_at
        ? new Date(issue.last_seen_at).toLocaleString("en-US", {
              month: "short",
              day: "numeric",
              hour: "2-digit",
              minute: "2-digit",
          })
        : "Unknown";

    const formattedFirstSeen = issue.first_seen_at
        ? new Date(issue.first_seen_at).toLocaleDateString("en-US", {
              month: "short",
              day: "numeric",
              year: "numeric",
          })
        : null;

    const occurrences = Number(issue.occurrences_count) || 1;

    return (
        <div className="group relative rounded-2xl border border-slate-200/90 bg-white p-5 shadow-2xs transition-all duration-150 hover:border-slate-300 hover:shadow-sm dark:border-gray-700 dark:bg-gray-800 dark:hover:border-gray-600">
            <div className="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
                {/* Exception info & message */}
                <div className="min-w-0 flex-1">
                    <div className="flex flex-wrap items-center gap-2.5">
                        <span className="font-mono text-sm font-bold text-slate-900 group-hover:text-blue-600 dark:text-gray-100 dark:group-hover:text-blue-400">
                            <Link href={detailUrl} className="focus:outline-none focus:underline">
                                {issue.exception_class || "UnhandledException"}
                            </Link>
                        </span>
                        <ErrorStatusBadge status={issue.status} />
                    </div>

                    <p className="mt-2 line-clamp-2 text-xs leading-5 text-slate-600 break-words dark:text-gray-300">
                        {issue.message || "No error message provided."}
                    </p>

                    {/* Metadata line */}
                    <div className="mt-3 flex flex-wrap items-center gap-x-4 gap-y-1.5 text-xs text-slate-400 dark:text-gray-500">
                        <span className="inline-flex items-center gap-1.5">
                            <Clock size={13} className="text-slate-400 dark:text-gray-500" />
                            <span>Last seen: {formattedLastSeen}</span>
                        </span>
                        {formattedFirstSeen && (
                            <span className="inline-flex items-center gap-1.5">
                                <span>First seen: {formattedFirstSeen}</span>
                            </span>
                        )}
                    </div>
                </div>

                {/* Occurrence counter and Action link */}
                <div className="flex items-center justify-between gap-4 border-t border-slate-100 pt-3 sm:flex-col sm:items-end sm:border-t-0 sm:pt-0 dark:border-gray-700">
                    <div className="inline-flex items-center gap-1.5 rounded-lg bg-slate-100 px-2.5 py-1 text-xs font-semibold text-slate-700 dark:bg-gray-700 dark:text-gray-300">
                        <Activity size={13} className="text-amber-500" />
                        <span>
                            {occurrences.toLocaleString()} event{occurrences === 1 ? "" : "s"}
                        </span>
                    </div>

                    <Link
                        href={detailUrl}
                        aria-label={`View issue details for ${issue.exception_class}`}
                        className="inline-flex items-center gap-1 text-xs font-medium text-blue-600 hover:text-blue-700 focus:outline-none focus:underline dark:text-blue-400 dark:hover:text-blue-300"
                    >
                        <span>Details</span>
                        <ChevronRight size={14} />
                    </Link>
                </div>
            </div>
        </div>
    );
}
