import { Link } from "@inertiajs/react";
import IncidentStatusBadge from "./IncidentStatusBadge";
import IncidentSeverityBadge from "./IncidentSeverityBadge";
import { formatTimestamp, formatSourceType } from "./dataAdapter";
import { Clock, Layers, Activity, Bug, CheckCircle2, ChevronRight } from "lucide-react";

export default function IncidentCard({ incident, project }) {
    if (!incident) return null;

    const projectId = project?.id || "";
    const incidentId = incident?.id || "";

    const detailUrl =
        typeof route === "function" && route().has?.("projects.incidents.show") && projectId && incidentId
            ? route("projects.incidents.show", { project: projectId, incident: incidentId })
            : `/projects/${projectId}/incidents/${incidentId}`;

    const sourceCount = Number(incident.source_count) || 0;
    const sourceLabel = formatSourceType(incident.source_type);

    const SourceIcon =
        incident.source_type === "monitor"
            ? Activity
            : incident.source_type === "error_issue"
            ? Bug
            : Layers;

    return (
        <div className="group relative rounded-2xl border border-slate-200/90 bg-white p-5 shadow-2xs transition-all duration-150 hover:border-slate-300 hover:shadow-sm dark:border-gray-700 dark:bg-gray-800 dark:hover:border-gray-600">
            <div className="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
                {/* Main Info */}
                <div className="min-w-0 flex-1">
                    <div className="flex flex-wrap items-center gap-2.5">
                        <IncidentSeverityBadge severity={incident.severity} />
                        <IncidentStatusBadge status={incident.status} />

                        {incident.status === "resolved" && incident.resolution_type && (
                            <span className="inline-flex items-center gap-1 rounded-md bg-slate-100 px-2 py-0.5 text-[11px] font-medium capitalize text-slate-600 dark:bg-gray-700 dark:text-gray-300">
                                <CheckCircle2 size={11} className="text-emerald-500" aria-hidden="true" />
                                <span>{incident.resolution_type} resolution</span>
                            </span>
                        )}
                    </div>

                    <h3 className="mt-2.5 text-base font-semibold text-slate-900 break-words group-hover:text-blue-600 dark:text-gray-100 dark:group-hover:text-blue-400">
                        <Link href={detailUrl} className="focus:outline-none focus:underline">
                            {incident.title || "Untitled Incident"}
                        </Link>
                    </h3>

                    {/* Metadata */}
                    <div className="mt-3 flex flex-wrap items-center gap-x-4 gap-y-1.5 text-xs text-slate-500 dark:text-gray-400">
                        <span className="inline-flex items-center gap-1.5">
                            <SourceIcon size={13} className="text-slate-400 dark:text-gray-500" aria-hidden="true" />
                            <span>
                                {sourceLabel} ({sourceCount} source{sourceCount === 1 ? "" : "s"})
                            </span>
                        </span>

                        <span className="inline-flex items-center gap-1.5">
                            <Clock size={13} className="text-slate-400 dark:text-gray-500" aria-hidden="true" />
                            <span>Started: {formatTimestamp(incident.started_at || incident.created_at)}</span>
                        </span>

                        {incident.resolved_at && (
                            <span className="inline-flex items-center gap-1.5 text-emerald-700 dark:text-emerald-400">
                                <span>Resolved: {formatTimestamp(incident.resolved_at)}</span>
                            </span>
                        )}
                    </div>
                </div>

                {/* Right Action */}
                <div className="flex items-center justify-end border-t border-slate-100 pt-3 sm:border-t-0 sm:pt-0 dark:border-gray-700">
                    <Link
                        href={detailUrl}
                        aria-label={`View incident details for ${incident.title || "incident"}`}
                        className="inline-flex items-center gap-1 text-xs font-semibold text-blue-600 hover:text-blue-700 focus:outline-none focus:underline dark:text-blue-400 dark:hover:text-blue-300"
                    >
                        <span>View Incident</span>
                        <ChevronRight size={14} />
                    </Link>
                </div>
            </div>
        </div>
    );
}
