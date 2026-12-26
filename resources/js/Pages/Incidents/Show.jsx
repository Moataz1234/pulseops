import { useState, useEffect, useMemo } from "react";
import { Head, Link, usePage } from "@inertiajs/react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import IncidentStatusBadge from "@/Components/PulseOps/Incidents/IncidentStatusBadge";
import IncidentSeverityBadge from "@/Components/PulseOps/Incidents/IncidentSeverityBadge";
import IncidentSourceCard from "@/Components/PulseOps/Incidents/IncidentSourceCard";
import IncidentTimeline from "@/Components/PulseOps/Incidents/IncidentTimeline";
import IncidentActions from "@/Components/PulseOps/Incidents/IncidentActions";
import AcknowledgeIncidentModal from "@/Components/PulseOps/Incidents/AcknowledgeIncidentModal";
import ResolveIncidentModal from "@/Components/PulseOps/Incidents/ResolveIncidentModal";
import IncidentNoteForm from "@/Components/PulseOps/Incidents/IncidentNoteForm";
import { useRealtimeReload } from "@/Hooks/useRealtimeReload";
import { formatTimestamp, normalizeActions } from "@/Components/PulseOps/Incidents/dataAdapter";
import {
    ArrowLeft,
    Clock,
    Eye,
    CheckCircle2,
    User,
    Layers,
    X,
} from "lucide-react";

export default function Show({
    auth,
    project,
    incident,
    sources = [],
    timeline = [],
    actions = {},
}) {
    const pageProps = usePage().props;
    const { flash } = pageProps;
    const userId = auth?.user?.id || pageProps.auth?.user?.id || null;

    const [isAcknowledgeModalOpen, setIsAcknowledgeModalOpen] = useState(false);
    const [isResolveModalOpen, setIsResolveModalOpen] = useState(false);
    const [isNoteFormProtected, setIsNoteFormProtected] = useState(false);
    const [isSuccessDismissed, setIsSuccessDismissed] = useState(false);

    const normalizedActions = useMemo(() => normalizeActions(actions), [actions]);
    const sourceList = Array.isArray(sources) ? sources : [];

    const projectId = project?.id || "";
    const projectName = project?.name || "Project";
    const incidentId = incident?.id || "";

    useRealtimeReload({
        userId,
        channel: projectId ? `project.${projectId}` : null,
        event: ".incidents.updated",
        only: ["incident", "sources", "timeline", "actions"],
        shouldReload: (payload) => !payload?.incident_id || String(payload.incident_id) === String(incidentId),
        debounceMs: 800,
        maxWaitMs: 4000,
        pauseReload: isAcknowledgeModalOpen || isResolveModalOpen || isNoteFormProtected,
    });

    const projectShowUrl =
        typeof route === "function" && projectId
            ? route("projects.show", projectId)
            : `/projects/${projectId}`;

    const incidentsIndexUrl =
        typeof route === "function" && route().has?.("projects.incidents.index") && projectId
            ? route("projects.incidents.index", projectId)
            : `/projects/${projectId}/incidents`;

    // Reset dismissal whenever a fresh Inertia flash payload arrives
    useEffect(() => {
        setIsSuccessDismissed(false);
    }, [flash]);

    const bannerSuccess = !isSuccessDismissed && flash?.success ? flash.success : null;

    const resolutionLabel =
        incident?.resolution_type === "automatic"
            ? "Automatic (Telemetry Recovered)"
            : incident?.resolution_type === "manual"
            ? "Manual"
            : "—";

    return (
        <AuthenticatedLayout
            header={
                <div className="flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
                    <div className="flex items-start gap-4 min-w-0">
                        <Link
                            href={incidentsIndexUrl}
                            className="mt-0.5 inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-xl border border-slate-200 bg-white text-slate-500 shadow-2xs transition hover:bg-slate-50 hover:text-slate-800 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-400 dark:hover:bg-gray-700 dark:hover:text-gray-200"
                            aria-label="Back to incidents list"
                        >
                            <ArrowLeft size={18} />
                        </Link>

                        <div className="min-w-0">
                            <nav aria-label="Breadcrumb" className="flex flex-wrap items-center gap-1.5 text-xs text-slate-500 dark:text-gray-400">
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
                                <Link href={incidentsIndexUrl} className="hover:underline">
                                    Incidents
                                </Link>
                                <span>/</span>
                                <span className="font-semibold text-slate-800 dark:text-gray-200">
                                    Incident Detail
                                </span>
                            </nav>

                            <div className="mt-1.5 flex flex-wrap items-center gap-2.5">
                                <h1 className="text-xl font-bold tracking-tight text-gray-900 break-words dark:text-gray-100">
                                    {incident?.title || "Incident Details"}
                                </h1>
                                <IncidentSeverityBadge severity={incident?.severity} />
                                <IncidentStatusBadge status={incident?.status} />
                            </div>
                        </div>
                    </div>

                    {/* Lifecycle Action Buttons */}
                    <div className="flex flex-wrap items-center gap-3 shrink-0">
                        <IncidentActions
                            actions={normalizedActions}
                            onAcknowledgeClick={() => setIsAcknowledgeModalOpen(true)}
                            onResolveClick={() => setIsResolveModalOpen(true)}
                        />

                        <Link
                            href={incidentsIndexUrl}
                            className="inline-flex items-center gap-1.5 rounded-xl border border-slate-300 bg-white px-3.5 py-2 text-xs font-semibold text-slate-700 shadow-2xs transition hover:bg-slate-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700"
                        >
                            <ArrowLeft size={14} />
                            <span>Back to Incidents</span>
                        </Link>
                    </div>
                </div>
            }
        >
            <Head title={`${incident?.title || "Incident"} — ${projectName}`} />

            <div className="py-8">
                <div className="mx-auto max-w-7xl space-y-6 px-4 sm:px-6 lg:px-8">
                    {/* Single Success Notification Banner */}
                    {bannerSuccess && (
                        <div
                            role="status"
                            className="flex items-center justify-between gap-3 rounded-2xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-xs font-medium text-emerald-800 dark:border-emerald-800/60 dark:bg-emerald-950/50 dark:text-emerald-300"
                        >
                            <div className="flex items-center gap-2">
                                <CheckCircle2 size={16} className="shrink-0 text-emerald-600 dark:text-emerald-400" aria-hidden="true" />
                                <span>{bannerSuccess}</span>
                            </div>
                            <button
                                type="button"
                                onClick={() => setIsSuccessDismissed(true)}
                                className="rounded-lg p-1 text-emerald-600 transition hover:bg-emerald-100 dark:text-emerald-400 dark:hover:bg-emerald-900/60"
                                aria-label="Dismiss notification"
                            >
                                <X size={14} />
                            </button>
                        </div>
                    )}

                    {/* Incident Summary */}
                    {incident?.summary && (
                        <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-2xs dark:border-gray-700 dark:bg-gray-800">
                            <span className="text-xs font-semibold uppercase tracking-wider text-slate-400 dark:text-gray-500">
                                Incident Summary
                            </span>
                            <p className="mt-2 text-sm leading-6 text-slate-700 whitespace-pre-wrap break-words dark:text-gray-300">
                                {incident.summary}
                            </p>
                        </div>
                    )}

                    {/* Incident Lifecycle Information Grid */}
                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-2xs dark:border-gray-700 dark:bg-gray-800">
                            <div className="flex items-center gap-1.5 text-xs font-medium text-slate-500 dark:text-gray-400">
                                <Clock size={14} className="text-slate-400" aria-hidden="true" />
                                <span>Started At</span>
                            </div>
                            <p className="mt-2 text-sm font-semibold text-slate-900 dark:text-gray-100">
                                {formatTimestamp(incident?.started_at || incident?.created_at)}
                            </p>
                        </div>

                        <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-2xs dark:border-gray-700 dark:bg-gray-800">
                            <div className="flex items-center gap-1.5 text-xs font-medium text-slate-500 dark:text-gray-400">
                                <Eye size={14} className="text-amber-500" aria-hidden="true" />
                                <span>Acknowledged</span>
                            </div>
                            <p className="mt-2 text-sm font-semibold text-slate-900 dark:text-gray-100">
                                {formatTimestamp(incident?.acknowledged_at)}
                            </p>
                            {incident?.acknowledged_by?.name && (
                                <p className="mt-1 inline-flex items-center gap-1 text-xs text-slate-500 dark:text-gray-400">
                                    <User size={11} aria-hidden="true" />
                                    <span>by {incident.acknowledged_by.name}</span>
                                </p>
                            )}
                        </div>

                        <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-2xs dark:border-gray-700 dark:bg-gray-800">
                            <div className="flex items-center gap-1.5 text-xs font-medium text-slate-500 dark:text-gray-400">
                                <CheckCircle2 size={14} className="text-emerald-500" aria-hidden="true" />
                                <span>Resolved</span>
                            </div>
                            <p className="mt-2 text-sm font-semibold text-slate-900 dark:text-gray-100">
                                {formatTimestamp(incident?.resolved_at)}
                            </p>
                            {incident?.resolved_by?.name && (
                                <p className="mt-1 inline-flex items-center gap-1 text-xs text-slate-500 dark:text-gray-400">
                                    <User size={11} aria-hidden="true" />
                                    <span>by {incident.resolved_by.name}</span>
                                </p>
                            )}
                        </div>

                        <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-2xs dark:border-gray-700 dark:bg-gray-800">
                            <div className="flex items-center gap-1.5 text-xs font-medium text-slate-500 dark:text-gray-400">
                                <Layers size={14} className="text-slate-400" aria-hidden="true" />
                                <span>Resolution Type</span>
                            </div>
                            <p className="mt-2 text-sm font-semibold text-slate-900 dark:text-gray-100">
                                {resolutionLabel}
                            </p>
                        </div>
                    </div>

                    {/* Affected Sources Section */}
                    <div>
                        <div className="mb-3 flex items-center justify-between">
                            <div>
                                <h2 className="text-base font-bold text-slate-900 dark:text-gray-100">
                                    Affected Sources
                                </h2>
                                <p className="text-xs text-slate-500 dark:text-gray-400">
                                    Monitors and error issues correlated with this incident.
                                </p>
                            </div>
                            <span className="inline-flex items-center gap-1.5 rounded-lg bg-slate-100 px-2.5 py-1 text-xs font-medium text-slate-700 dark:bg-gray-700 dark:text-gray-300">
                                <Layers size={12} aria-hidden="true" />
                                <span>
                                    {sourceList.length} source{sourceList.length === 1 ? "" : "s"}
                                </span>
                            </span>
                        </div>

                        {sourceList.length === 0 ? (
                            <div className="rounded-2xl border border-dashed border-slate-200 bg-white p-8 text-center text-xs text-slate-500 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-400">
                                No affected sources are attached to this incident.
                            </div>
                        ) : (
                            <div className="grid grid-cols-1 gap-4 md:grid-cols-2 lg:grid-cols-3">
                                {sourceList.map((source) => (
                                    <IncidentSourceCard key={source.id} source={source} />
                                ))}
                            </div>
                        )}
                    </div>

                    {/* Add Timeline Note Form */}
                    <IncidentNoteForm
                        projectId={projectId}
                        incidentId={incidentId}
                        canAddNote={normalizedActions.can_add_note}
                        onProtectionChange={setIsNoteFormProtected}
                    />

                    {/* Chronological Timeline */}
                    <IncidentTimeline timeline={timeline} />
                </div>
            </div>

            {/* Lifecycle Modals */}
            <AcknowledgeIncidentModal
                open={isAcknowledgeModalOpen}
                onClose={() => setIsAcknowledgeModalOpen(false)}
                projectId={projectId}
                incident={incident}
            />

            <ResolveIncidentModal
                open={isResolveModalOpen}
                onClose={() => setIsResolveModalOpen(false)}
                projectId={projectId}
                incident={incident}
            />
        </AuthenticatedLayout>
    );
}
