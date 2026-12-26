import { useState, useEffect } from "react";
import { Head, Link, usePage, router } from "@inertiajs/react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import ApiKeyRevealModal from "@/Components/PulseOps/ApiKeyRevealModal";
import RotateKeyModal from "@/Components/PulseOps/RotateKeyModal";
import {
    ArrowLeft,
    ArrowRight,
    Key,
    Shield,
    Copy,
    Check,
    Calendar,
    Hash,
    RefreshCw,
    Bug,
    Activity,
    AlertOctagon,
    BellRing,
    Clock,
    Terminal,
} from "lucide-react";

export default function Show({ auth, project }) {
    const { flash } = usePage().props;

    const [isRotateModalOpen, setIsRotateModalOpen] = useState(false);
    const [isRevealModalOpen, setIsRevealModalOpen] = useState(false);
    const [revealedApiKey, setRevealedApiKey] = useState(null);
    const [idCopied, setIdCopied] = useState(false);

    // Watch for flash newApiKey from project creation or key rotation
    useEffect(() => {
        if (
            flash?.newApiKey &&
            String(flash.newApiKey.project_id) === String(project?.id) &&
            flash.newApiKey.key
        ) {
            // Keep strictly in component memory for the modal
            setRevealedApiKey(flash.newApiKey.key);
            setIsRevealModalOpen(true);

            // Immediately clear flash prop from client-side Inertia state
            // and history to prevent exposure in browser back/forward cache
            if (typeof router?.replaceProp === "function") {
                router.replaceProp("flash.newApiKey", null);
            }

            // Sanitize unencrypted window.history.state if present
            try {
                if (window.history.state?.page?.props?.flash?.newApiKey) {
                    const state = { ...window.history.state };
                    state.page = {
                        ...state.page,
                        props: {
                            ...state.page.props,
                            flash: {
                                ...state.page.props.flash,
                                newApiKey: null,
                            },
                        },
                    };
                    window.history.replaceState(state, "");
                }
            } catch {
                // Ignore any browser history restrictions
            }
        }
    }, [flash, project?.id]);

    const formattedDate = project?.created_at
        ? new Date(project.created_at).toLocaleString("en-US", {
              year: "numeric",
              month: "long",
              day: "numeric",
              hour: "2-digit",
              minute: "2-digit",
          })
        : "Unknown";

    const handleCopyProjectId = async () => {
        if (!project?.id) return;
        try {
            if (navigator?.clipboard?.writeText) {
                await navigator.clipboard.writeText(project.id);
            } else {
                const textArea = document.createElement("textarea");
                textArea.value = project.id;
                document.body.appendChild(textArea);
                textArea.select();
                document.execCommand("copy");
                document.body.removeChild(textArea);
            }
            setIdCopied(true);
            setTimeout(() => setIdCopied(false), 2500);
        } catch {
            // Do not log sensitive details
        }
    };

    const projectsIndexUrl =
        typeof route === "function" ? route("projects.index") : "/projects";

    const errorsIndexUrl =
        typeof route === "function" && project?.id
            ? route("projects.errors.index", project.id)
            : `/projects/${project?.id || ""}/errors`;

    const monitorsIndexUrl =
        typeof route === "function" && project?.id
            ? route("projects.monitors.index", project.id)
            : `/projects/${project?.id || ""}/monitors`;

    const incidentsIndexUrl =
        typeof route === "function" && route().has?.("projects.incidents.index") && project?.id
            ? route("projects.incidents.index", project.id)
            : `/projects/${project?.id || ""}/incidents`;

    const notificationSettingsUrl =
        typeof route === "function" && route().has?.("projects.notifications.settings") && project?.id
            ? route("projects.notifications.settings", project.id)
            : `/projects/${project?.id || ""}/notifications/settings`;

    return (
        <AuthenticatedLayout
            header={
                <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                    <div className="flex items-center gap-4">
                        <Link
                            href={projectsIndexUrl}
                            className="inline-flex h-9 w-9 items-center justify-center rounded-xl border border-slate-200 bg-white text-slate-500 shadow-2xs transition hover:bg-slate-50 hover:text-slate-800 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-400 dark:hover:bg-gray-700 dark:hover:text-gray-200"
                            aria-label="Back to projects"
                        >
                            <ArrowLeft size={18} />
                        </Link>
                        <div>
                            <div className="flex items-center gap-3">
                                <h1 className="text-xl font-bold tracking-tight text-gray-900 dark:text-gray-100">
                                    {project.name}
                                </h1>
                                <span className="inline-flex items-center rounded-full bg-emerald-50 px-2.5 py-0.5 text-xs font-semibold text-emerald-700 dark:bg-emerald-950/60 dark:text-emerald-400">
                                    Active
                                </span>
                            </div>
                            <p className="mt-0.5 font-mono text-xs text-gray-500 dark:text-gray-400">
                                slug: {project.slug}
                            </p>
                        </div>
                    </div>

                    <div className="flex flex-wrap items-center gap-3">
                        <Link
                            href={errorsIndexUrl}
                            className="inline-flex items-center gap-1.5 rounded-xl border border-slate-300 bg-white px-3.5 py-2 text-xs font-semibold text-slate-700 shadow-2xs transition hover:bg-slate-50 focus:outline-none focus:ring-2 focus:ring-slate-300 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700"
                        >
                            <Bug size={14} className="text-rose-500" />
                            <span>View Errors</span>
                        </Link>

                        <Link
                            href={monitorsIndexUrl}
                            className="inline-flex items-center gap-1.5 rounded-xl border border-slate-300 bg-white px-3.5 py-2 text-xs font-semibold text-slate-700 shadow-2xs transition hover:bg-slate-50 focus:outline-none focus:ring-2 focus:ring-slate-300 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700"
                        >
                            <Activity size={14} className="text-blue-500" />
                            <span>View Monitors</span>
                        </Link>

                        <Link
                            href={incidentsIndexUrl}
                            className="inline-flex items-center gap-1.5 rounded-xl border border-slate-300 bg-white px-3.5 py-2 text-xs font-semibold text-slate-700 shadow-2xs transition hover:bg-slate-50 focus:outline-none focus:ring-2 focus:ring-slate-300 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700"
                        >
                            <AlertOctagon size={14} className="text-amber-500" />
                            <span>View Incidents</span>
                        </Link>

                        <Link
                            href={notificationSettingsUrl}
                            className="inline-flex items-center gap-1.5 rounded-xl border border-slate-300 bg-white px-3.5 py-2 text-xs font-semibold text-slate-700 shadow-2xs transition hover:bg-slate-50 focus:outline-none focus:ring-2 focus:ring-slate-300 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700"
                        >
                            <BellRing size={14} className="text-indigo-500" />
                            <span>Alert Settings</span>
                        </Link>

                        <button
                            type="button"
                            onClick={() => setIsRotateModalOpen(true)}
                            className="inline-flex items-center gap-2 rounded-xl border border-slate-300 bg-white px-4 py-2 text-xs font-semibold text-slate-700 shadow-2xs transition hover:bg-slate-50 focus:outline-none focus:ring-2 focus:ring-slate-300 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700"
                        >
                            <RefreshCw size={14} />
                            <span>Rotate API Key</span>
                        </button>
                    </div>
                </div>
            }
        >
            <Head title={`${project.name} - Project Details`} />

            <div className="py-10">
                <div className="mx-auto max-w-7xl space-y-8 px-4 sm:px-6 lg:px-8">
                    {/* Project Overview Cards */}
                    <div className="grid grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-3">
                        {/* Project ID */}
                        <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-2xs dark:border-gray-700 dark:bg-gray-800">
                            <div className="flex items-center justify-between text-xs text-slate-500 dark:text-gray-400">
                                <span className="flex items-center gap-1.5 font-medium">
                                    <Hash size={14} className="text-slate-400 dark:text-gray-500" />
                                    Project ID
                                </span>
                                <button
                                    type="button"
                                    onClick={handleCopyProjectId}
                                    className="inline-flex items-center gap-1 rounded-md px-2 py-0.5 text-xs text-slate-600 transition hover:bg-slate-100 dark:text-gray-300 dark:hover:bg-gray-700"
                                    aria-label="Copy project ID"
                                >
                                    {idCopied ? (
                                        <>
                                            <Check size={12} className="text-emerald-600" />
                                            <span className="text-emerald-600">Copied</span>
                                        </>
                                    ) : (
                                        <>
                                            <Copy size={12} />
                                            <span>Copy</span>
                                        </>
                                    )}
                                </button>
                            </div>
                            <p className="mt-3 font-mono text-sm font-semibold text-slate-900 break-all dark:text-gray-100">
                                {project.id}
                            </p>
                        </div>

                        {/* Created At */}
                        <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-2xs dark:border-gray-700 dark:bg-gray-800">
                            <div className="flex items-center gap-1.5 text-xs font-medium text-slate-500 dark:text-gray-400">
                                <Calendar size={14} className="text-slate-400 dark:text-gray-500" />
                                Created Date
                            </div>
                            <p className="mt-3 text-sm font-semibold text-slate-900 dark:text-gray-100">
                                {formattedDate}
                            </p>
                        </div>

                        {/* Status / Ingestion */}
                        <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-2xs dark:border-gray-700 dark:bg-gray-800">
                            <div className="flex items-center gap-1.5 text-xs font-medium text-slate-500 dark:text-gray-400">
                                <Shield size={14} className="text-slate-400 dark:text-gray-500" />
                                Ingestion Status
                            </div>
                            <div className="mt-3 flex items-center gap-2">
                                <span className="h-2.5 w-2.5 rounded-full bg-emerald-500" />
                                <span className="text-sm font-semibold text-slate-900 dark:text-gray-100">
                                    Ready for Telemetry
                                </span>
                            </div>
                        </div>
                    </div>

                    {/* API Key Management Section */}
                    <div className="rounded-2xl border border-slate-200 bg-white p-6 shadow-2xs sm:p-8 dark:border-gray-700 dark:bg-gray-800">
                        <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                            <div className="flex items-start gap-3.5">
                                <div className="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-blue-50 text-blue-600 dark:bg-blue-950/60 dark:text-blue-400">
                                    <Key size={22} />
                                </div>
                                <div>
                                    <h2 className="text-lg font-bold text-slate-900 dark:text-gray-100">
                                        API Key Management
                                    </h2>
                                    <p className="mt-0.5 text-sm text-slate-500 dark:text-gray-400">
                                        Authenticate SDK requests and ingest events for this project.
                                    </p>
                                </div>
                            </div>

                            <button
                                type="button"
                                onClick={() => setIsRotateModalOpen(true)}
                                className="inline-flex items-center justify-center gap-2 rounded-xl bg-amber-600 px-4 py-2.5 text-xs font-semibold text-white shadow-2xs transition hover:bg-amber-700 focus:outline-none focus:ring-2 focus:ring-amber-500 focus:ring-offset-2 dark:bg-amber-600 dark:hover:bg-amber-500 dark:focus:ring-offset-gray-800"
                            >
                                <RefreshCw size={14} />
                                <span>Rotate API Key</span>
                            </button>
                        </div>

                        <div className="mt-6 rounded-xl border border-slate-100 bg-slate-50 p-4 dark:border-gray-700/60 dark:bg-gray-900/60">
                            <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                                <div>
                                    <span className="text-xs font-medium uppercase tracking-wider text-slate-500 dark:text-gray-400">
                                        Active API Key
                                    </span>
                                    <div className="mt-1 font-mono text-sm tracking-widest text-slate-700 select-none dark:text-gray-300">
                                        ••••••••••••••••••••••••••••••••••••••••••••••••
                                    </div>
                                </div>
                                <span className="inline-flex items-center gap-1.5 self-start rounded-full bg-slate-200/80 px-3 py-1 font-mono text-xs font-medium text-slate-700 sm:self-auto dark:bg-gray-700 dark:text-gray-300">
                                    <Shield size={12} className="text-emerald-500" />
                                    SHA-256 Hashed
                                </span>
                            </div>
                        </div>

                        <p className="mt-4 text-xs leading-5 text-slate-500 dark:text-gray-400">
                            <strong className="text-slate-700 dark:text-gray-300">Security notice:</strong> For your security, PulseOps hashes all API keys before storing them. Plaintext keys are never stored in our database and cannot be retrieved after initial creation. If your API key is compromised or lost, you can rotate it above.
                        </p>
                    </div>

                    {/* Quick SDK Setup Snippet */}
                    <div className="rounded-2xl border border-slate-200 bg-white p-6 shadow-2xs sm:p-8 dark:border-gray-700 dark:bg-gray-800">
                        <div className="flex items-center gap-3">
                            <div className="flex h-9 w-9 items-center justify-center rounded-lg bg-slate-100 text-slate-700 dark:bg-gray-700 dark:text-gray-300">
                                <Terminal size={18} />
                            </div>
                            <h3 className="text-base font-bold text-slate-900 dark:text-gray-100">
                                Quick Integration Guide
                            </h3>
                        </div>

                        <div className="mt-4 space-y-4">
                            <div>
                                <p className="text-xs font-semibold uppercase tracking-wider text-slate-500 dark:text-gray-400">
                                    1. Add environment configuration (.env)
                                </p>
                                <pre className="mt-2 overflow-x-auto rounded-xl bg-slate-900 p-4 font-mono text-xs text-slate-200">
                                    {`PULSEOPS_PROJECT_ID="${project.id}"\nPULSEOPS_API_KEY="your-api-key-here"`}
                                </pre>
                            </div>
                        </div>
                    </div>

                    {/* Future Sections (Clear "Not Implemented Yet" Placeholders - No Fake Stats) */}
                    <div>
                        <div className="mb-4">
                            <h3 className="text-base font-bold text-slate-900 dark:text-gray-100">
                                Project Modules
                            </h3>
                            <p className="text-xs text-slate-500 dark:text-gray-400">
                                Upcoming monitoring features currently in development for Phase 2 and Phase 3.
                            </p>
                        </div>

                        <div className="grid grid-cols-1 gap-6 md:grid-cols-2 lg:grid-cols-4">
                            {/* Error Tracking Module */}
                            <div className="relative flex flex-col justify-between rounded-2xl border border-slate-200 bg-white p-6 shadow-2xs transition-all hover:border-slate-300 dark:border-gray-700 dark:bg-gray-800">
                                <div>
                                    <div className="flex items-center justify-between">
                                        <div className="flex h-10 w-10 items-center justify-center rounded-xl bg-rose-50 text-rose-600 dark:bg-rose-950/60 dark:text-rose-400">
                                            <Bug size={20} />
                                        </div>
                                        <span className="inline-flex items-center gap-1 rounded-full bg-emerald-50 px-2.5 py-0.5 text-xs font-semibold text-emerald-700 dark:bg-emerald-950/60 dark:text-emerald-400">
                                            Active
                                        </span>
                                    </div>

                                    <h4 className="mt-4 text-base font-semibold text-slate-900 dark:text-gray-100">
                                        Error Tracking
                                    </h4>

                                    <p className="mt-2 text-xs leading-5 text-slate-500 dark:text-gray-400">
                                        Capture unhandled exceptions, stack traces, and request context. Manage grouped issues and review occurrences.
                                    </p>
                                </div>

                                <div className="mt-6 border-t border-slate-100 pt-4 dark:border-gray-700">
                                    <Link
                                        href={errorsIndexUrl}
                                        className="inline-flex w-full items-center justify-center gap-2 rounded-xl bg-slate-900 px-4 py-2.5 text-xs font-semibold text-white shadow-2xs transition hover:bg-slate-800 focus:outline-none focus:ring-2 focus:ring-blue-500 dark:bg-slate-700 dark:hover:bg-slate-600"
                                    >
                                        <span>View Errors</span>
                                        <ArrowRight size={14} />
                                    </Link>
                                </div>
                            </div>

                            {/* Uptime Monitoring Module */}
                            <div className="relative flex flex-col justify-between rounded-2xl border border-slate-200 bg-white p-6 shadow-2xs transition-all hover:border-slate-300 dark:border-gray-700 dark:bg-gray-800">
                                <div>
                                    <div className="flex items-center justify-between">
                                        <div className="flex h-10 w-10 items-center justify-center rounded-xl bg-indigo-50 text-indigo-600 dark:bg-indigo-950/60 dark:text-indigo-400">
                                            <Activity size={20} />
                                        </div>
                                        <span className="inline-flex items-center gap-1 rounded-full bg-emerald-50 px-2.5 py-0.5 text-xs font-semibold text-emerald-700 dark:bg-emerald-950/60 dark:text-emerald-400">
                                            Active
                                        </span>
                                    </div>

                                    <h4 className="mt-4 text-base font-semibold text-slate-900 dark:text-gray-100">
                                        Uptime Monitoring
                                    </h4>

                                    <p className="mt-2 text-xs leading-5 text-slate-500 dark:text-gray-400">
                                        Automated HTTP and endpoint uptime monitoring with latency tracking and status verification.
                                    </p>
                                </div>

                                <div className="mt-6 border-t border-slate-100 pt-4 dark:border-gray-700">
                                    <Link
                                        href={monitorsIndexUrl}
                                        className="inline-flex w-full items-center justify-center gap-2 rounded-xl bg-slate-900 px-4 py-2.5 text-xs font-semibold text-white shadow-2xs transition hover:bg-slate-800 focus:outline-none focus:ring-2 focus:ring-blue-500 dark:bg-slate-700 dark:hover:bg-slate-600"
                                    >
                                        <span>View Monitors</span>
                                        <ArrowRight size={14} />
                                    </Link>
                                </div>
                            </div>

                            {/* Incident Management Module */}
                            <div className="relative flex flex-col justify-between rounded-2xl border border-slate-200 bg-white p-6 shadow-2xs transition-all hover:border-slate-300 dark:border-gray-700 dark:bg-gray-800">
                                <div>
                                    <div className="flex items-center justify-between">
                                        <div className="flex h-10 w-10 items-center justify-center rounded-xl bg-amber-50 text-amber-600 dark:bg-amber-950/60 dark:text-amber-400">
                                            <AlertOctagon size={20} />
                                        </div>
                                        <span className="inline-flex items-center gap-1 rounded-full bg-emerald-50 px-2.5 py-0.5 text-xs font-semibold text-emerald-700 dark:bg-emerald-950/60 dark:text-emerald-400">
                                            Active
                                        </span>
                                    </div>

                                    <h4 className="mt-4 text-base font-semibold text-slate-900 dark:text-gray-100">
                                        Incident Management
                                    </h4>

                                    <p className="mt-2 text-xs leading-5 text-slate-500 dark:text-gray-400">
                                        Correlate monitor outages and exception spikes, acknowledge and resolve incidents, and track chronological timelines.
                                    </p>
                                </div>

                                <div className="mt-6 border-t border-slate-100 pt-4 dark:border-gray-700">
                                    <Link
                                        href={incidentsIndexUrl}
                                        className="inline-flex w-full items-center justify-center gap-2 rounded-xl bg-slate-900 px-4 py-2.5 text-xs font-semibold text-white shadow-2xs transition hover:bg-slate-800 focus:outline-none focus:ring-2 focus:ring-blue-500 dark:bg-slate-700 dark:hover:bg-slate-600"
                                    >
                                        <span>View Incidents</span>
                                        <ArrowRight size={14} />
                                    </Link>
                                </div>
                            </div>

                            {/* Notifications & Alerting Module */}
                            <div className="relative flex flex-col justify-between rounded-2xl border border-slate-200 bg-white p-6 shadow-2xs transition-all hover:border-slate-300 dark:border-gray-700 dark:bg-gray-800">
                                <div>
                                    <div className="flex items-center justify-between">
                                        <div className="flex h-10 w-10 items-center justify-center rounded-xl bg-blue-50 text-blue-600 dark:bg-blue-950/60 dark:text-blue-400">
                                            <BellRing size={20} />
                                        </div>
                                        <span className="inline-flex items-center gap-1 rounded-full bg-emerald-50 px-2.5 py-0.5 text-xs font-semibold text-emerald-700 dark:bg-emerald-950/60 dark:text-emerald-400">
                                            Active
                                        </span>
                                    </div>

                                    <h4 className="mt-4 text-base font-semibold text-slate-900 dark:text-gray-100">
                                        Alerting &amp; Notifications
                                    </h4>

                                    <p className="mt-2 text-xs leading-5 text-slate-500 dark:text-gray-400">
                                        Configure In-App, Email, and signed HTTPS Webhook alert channels and inspect delivery history.
                                    </p>
                                </div>

                                <div className="mt-6 border-t border-slate-100 pt-4 dark:border-gray-700">
                                    <Link
                                        href={notificationSettingsUrl}
                                        className="inline-flex w-full items-center justify-center gap-2 rounded-xl bg-slate-900 px-4 py-2.5 text-xs font-semibold text-white shadow-2xs transition hover:bg-slate-800 focus:outline-none focus:ring-2 focus:ring-blue-500 dark:bg-slate-700 dark:hover:bg-slate-600"
                                    >
                                        <span>Notification Settings</span>
                                        <ArrowRight size={14} />
                                    </Link>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            {/* API Key Reveal Modal (shows after project creation or rotation) */}
            <ApiKeyRevealModal
                open={isRevealModalOpen}
                apiKey={revealedApiKey}
                projectId={project.id}
                onClose={() => {
                    setIsRevealModalOpen(false);
                    setRevealedApiKey(null);
                }}
            />

            {/* Rotate API Key Confirmation Modal */}
            <RotateKeyModal
                open={isRotateModalOpen}
                projectId={project.id}
                onClose={() => setIsRotateModalOpen(false)}
            />
        </AuthenticatedLayout>
    );
}
