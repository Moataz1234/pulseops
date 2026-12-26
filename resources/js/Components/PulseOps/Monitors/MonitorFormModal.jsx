import { useEffect, useRef } from "react";
import { useForm } from "@inertiajs/react";
import { useFormProtection } from "@/Hooks/useRealtimeReload";
import { X, Activity, Loader2 } from "lucide-react";

export default function MonitorFormModal({
    open,
    onClose,
    projectId,
    monitor = null, // null for create mode, or existing monitor object for edit mode
}) {
    const resolvedProjectId =
        typeof projectId === "object" && projectId !== null
            ? projectId.id
            : projectId;

    const monitorId = monitor?.id || null;
    const isEdit = Boolean(monitor && monitorId);

    const { data, setData, post, put, processing, errors, isDirty, reset, clearErrors } =
        useForm({
            name: monitor?.name || "",
            url: monitor?.url || "",
            method: monitor?.method || "GET",
            interval_minutes: monitor?.interval_minutes || 5,
            timeout_seconds: monitor?.timeout_seconds || 10,
        });

    useFormProtection(Boolean(open || isDirty || processing));

    const dialogRef = useRef(null);
    const nameInputRef = useRef(null);
    const previouslyFocusedElementRef = useRef(null);

    // Sync form data when monitor prop changes (switching create/edit mode)
    useEffect(() => {
        if (monitor && monitorId) {
            setData({
                name: monitor.name || "",
                url: monitor.url || "",
                method: monitor.method || "GET",
                interval_minutes: monitor.interval_minutes || 5,
                timeout_seconds: monitor.timeout_seconds || 10,
            });
        } else {
            setData({
                name: "",
                url: "",
                method: "GET",
                interval_minutes: 5,
                timeout_seconds: 10,
            });
        }
    }, [monitor, monitorId, open]);

    // Focus management on open/close
    useEffect(() => {
        if (open) {
            previouslyFocusedElementRef.current = document.activeElement;
            const timer = setTimeout(() => {
                nameInputRef.current?.focus();
            }, 50);
            return () => clearTimeout(timer);
        } else if (previouslyFocusedElementRef.current) {
            previouslyFocusedElementRef.current.focus?.();
            previouslyFocusedElementRef.current = null;
        }
    }, [open]);

    // Handle Escape and keyboard focus trap
    useEffect(() => {
        if (!open) return;

        const handleKeyDown = (event) => {
            if (event.key === "Escape") {
                if (!processing) {
                    event.preventDefault();
                    handleClose();
                }
                return;
            }

            if (event.key === "Tab" && dialogRef.current) {
                const focusableElements = dialogRef.current.querySelectorAll(
                    'button:not([disabled]), input:not([disabled]), select:not([disabled]), [tabindex]:not([tabindex="-1"])'
                );

                if (focusableElements.length === 0) return;

                const firstElement = focusableElements[0];
                const lastElement = focusableElements[focusableElements.length - 1];

                if (event.shiftKey) {
                    if (document.activeElement === firstElement) {
                        event.preventDefault();
                        lastElement.focus();
                    }
                } else {
                    if (document.activeElement === lastElement) {
                        event.preventDefault();
                        firstElement.focus();
                    }
                }
            }
        };

        window.addEventListener("keydown", handleKeyDown);
        return () => window.removeEventListener("keydown", handleKeyDown);
    }, [open, processing]);

    const handleClose = () => {
        if (processing) return;

        reset();
        clearErrors();
        onClose();
    };

    const handleSubmit = (event) => {
        event.preventDefault();
        if (processing || !resolvedProjectId) return;

        if (isEdit && monitorId) {
            // Edit Mode: only evaluated when monitorId is present
            const updateEndpoint =
                typeof route === "function" && route().has?.("projects.monitors.update")
                    ? route("projects.monitors.update", {
                          project: resolvedProjectId,
                          monitor: monitorId,
                      })
                    : `/projects/${resolvedProjectId}/monitors/${monitorId}`;

            put(updateEndpoint, {
                preserveScroll: true,
                onSuccess: () => {
                    reset();
                    clearErrors();
                    onClose();
                },
            });
        } else {
            // Create Mode: only requires project parameter
            const createEndpoint =
                typeof route === "function" && route().has?.("projects.monitors.store")
                    ? route("projects.monitors.store", resolvedProjectId)
                    : `/projects/${resolvedProjectId}/monitors`;

            post(createEndpoint, {
                preserveScroll: true,
                onSuccess: () => {
                    reset();
                    clearErrors();
                    onClose();
                },
            });
        }
    };

    if (!open) return null;

    return (
        <div
            className="fixed inset-0 z-50 flex items-center justify-center p-4 sm:p-6"
            role="presentation"
        >
            {/* Backdrop */}
            <div
                className="fixed inset-0 bg-slate-950/60 backdrop-blur-xs transition-opacity"
                onClick={handleClose}
                aria-hidden="true"
            />

            {/* Modal Dialog */}
            <div
                ref={dialogRef}
                role="dialog"
                aria-modal="true"
                aria-labelledby="monitor-modal-title"
                aria-describedby="monitor-modal-description"
                className="relative z-10 w-full max-w-lg rounded-2xl border border-slate-200 bg-white p-6 shadow-2xl transition-all sm:p-8 dark:border-gray-700 dark:bg-gray-800"
            >
                <div className="flex items-start justify-between">
                    <div>
                        <div className="mb-3 flex h-11 w-11 items-center justify-center rounded-xl bg-blue-50 text-blue-600 dark:bg-blue-950/60 dark:text-blue-400">
                            <Activity size={22} />
                        </div>

                        <h2
                            id="monitor-modal-title"
                            className="text-xl font-bold tracking-tight text-slate-900 dark:text-gray-100"
                        >
                            {isEdit ? "Edit Uptime Monitor" : "Add Uptime Monitor"}
                        </h2>

                        <p
                            id="monitor-modal-description"
                            className="mt-1 text-sm text-slate-500 dark:text-gray-400"
                        >
                            {isEdit
                                ? "Update endpoint target, frequency, and timeout parameters."
                                : "Configure an HTTP endpoint to monitor availability and response times."}
                        </p>
                    </div>

                    <button
                        type="button"
                        onClick={handleClose}
                        disabled={processing}
                        aria-label="Close dialog"
                        className="rounded-lg p-2 text-slate-400 transition hover:bg-slate-100 hover:text-slate-700 disabled:opacity-50 dark:text-gray-400 dark:hover:bg-gray-700 dark:hover:text-gray-200"
                    >
                        <X size={20} />
                    </button>
                </div>

                <form onSubmit={handleSubmit} className="mt-6" noValidate>
                    <div className="space-y-4">
                        {/* Monitor Name */}
                        <div>
                            <label
                                htmlFor="monitor-name"
                                className="mb-1.5 block text-xs font-semibold uppercase tracking-wider text-slate-700 dark:text-gray-300"
                            >
                                Friendly Name <span className="text-red-500">*</span>
                            </label>

                            <input
                                ref={nameInputRef}
                                id="monitor-name"
                                type="text"
                                value={data.name}
                                onChange={(e) => setData("name", e.target.value)}
                                placeholder="e.g. Production API Health, Main Website"
                                maxLength={255}
                                required
                                disabled={processing}
                                aria-required="true"
                                aria-invalid={Boolean(errors.name)}
                                aria-describedby={errors.name ? "monitor-name-error" : undefined}
                                className={`w-full rounded-xl border px-4 py-2.5 text-sm outline-none transition focus:ring-2 disabled:bg-slate-100 dark:bg-gray-900 dark:text-gray-100 dark:disabled:bg-gray-800 ${
                                    errors.name
                                        ? "border-red-500 focus:border-red-500 focus:ring-red-200 dark:border-red-500 dark:focus:ring-red-950"
                                        : "border-slate-300 focus:border-blue-500 focus:ring-blue-100 dark:border-gray-600 dark:focus:border-blue-500 dark:focus:ring-blue-950"
                                }`}
                            />

                            {errors.name && (
                                <p id="monitor-name-error" role="alert" className="mt-1.5 text-xs font-medium text-red-600 dark:text-red-400">
                                    {errors.name}
                                </p>
                            )}
                        </div>

                        {/* Monitor URL */}
                        <div>
                            <label
                                htmlFor="monitor-url"
                                className="mb-1.5 block text-xs font-semibold uppercase tracking-wider text-slate-700 dark:text-gray-300"
                            >
                                Endpoint URL <span className="text-red-500">*</span>
                            </label>

                            <input
                                id="monitor-url"
                                type="url"
                                value={data.url}
                                onChange={(e) => setData("url", e.target.value)}
                                placeholder="https://api.example.com/health"
                                required
                                disabled={processing}
                                aria-required="true"
                                aria-invalid={Boolean(errors.url)}
                                aria-describedby={errors.url ? "monitor-url-error" : undefined}
                                className={`w-full rounded-xl border px-4 py-2.5 font-mono text-sm outline-none transition focus:ring-2 disabled:bg-slate-100 dark:bg-gray-900 dark:text-gray-100 dark:disabled:bg-gray-800 ${
                                    errors.url
                                        ? "border-red-500 focus:border-red-500 focus:ring-red-200 dark:border-red-500 dark:focus:ring-red-950"
                                        : "border-slate-300 focus:border-blue-500 focus:ring-blue-100 dark:border-gray-600 dark:focus:border-blue-500 dark:focus:ring-blue-950"
                                }`}
                            />

                            {errors.url && (
                                <p id="monitor-url-error" role="alert" className="mt-1.5 text-xs font-medium text-red-600 dark:text-red-400">
                                    {errors.url}
                                </p>
                            )}
                        </div>

                        {/* HTTP Method, Interval & Timeout Grid */}
                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
                            {/* HTTP Method */}
                            <div>
                                <label
                                    htmlFor="monitor-method"
                                    className="mb-1.5 block text-xs font-semibold uppercase tracking-wider text-slate-700 dark:text-gray-300"
                                >
                                    HTTP Method
                                </label>

                                <select
                                    id="monitor-method"
                                    value={data.method}
                                    onChange={(e) => setData("method", e.target.value)}
                                    disabled={processing}
                                    className="w-full rounded-xl border border-slate-300 bg-white py-2.5 px-3 text-sm font-semibold text-slate-800 outline-none transition focus:border-blue-500 focus:ring-2 focus:ring-blue-100 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200 dark:focus:ring-blue-950"
                                >
                                    <option value="GET">GET</option>
                                    <option value="HEAD">HEAD</option>
                                </select>

                                {errors.method && (
                                    <p className="mt-1.5 text-xs text-red-600 dark:text-red-400">
                                        {errors.method}
                                    </p>
                                )}
                            </div>

                            {/* Interval (Minutes) */}
                            <div>
                                <label
                                    htmlFor="monitor-interval"
                                    className="mb-1.5 block text-xs font-semibold uppercase tracking-wider text-slate-700 dark:text-gray-300"
                                >
                                    Check Interval
                                </label>

                                <select
                                    id="monitor-interval"
                                    value={data.interval_minutes}
                                    onChange={(e) => setData("interval_minutes", Number(e.target.value))}
                                    disabled={processing}
                                    className="w-full rounded-xl border border-slate-300 bg-white py-2.5 px-3 text-sm font-semibold text-slate-800 outline-none transition focus:border-blue-500 focus:ring-2 focus:ring-blue-100 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200 dark:focus:ring-blue-950"
                                >
                                    <option value={1}>Every 1 min</option>
                                    <option value={5}>Every 5 mins</option>
                                    <option value={10}>Every 10 mins</option>
                                    <option value={15}>Every 15 mins</option>
                                    <option value={30}>Every 30 mins</option>
                                    <option value={60}>Every 60 mins</option>
                                </select>

                                {errors.interval_minutes && (
                                    <p className="mt-1.5 text-xs text-red-600 dark:text-red-400">
                                        {errors.interval_minutes}
                                    </p>
                                )}
                            </div>

                            {/* Timeout (Seconds) */}
                            <div>
                                <label
                                    htmlFor="monitor-timeout"
                                    className="mb-1.5 block text-xs font-semibold uppercase tracking-wider text-slate-700 dark:text-gray-300"
                                >
                                    Timeout
                                </label>

                                <select
                                    id="monitor-timeout"
                                    value={data.timeout_seconds}
                                    onChange={(e) => setData("timeout_seconds", Number(e.target.value))}
                                    disabled={processing}
                                    className="w-full rounded-xl border border-slate-300 bg-white py-2.5 px-3 text-sm font-semibold text-slate-800 outline-none transition focus:border-blue-500 focus:ring-2 focus:ring-blue-100 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200 dark:focus:ring-blue-950"
                                >
                                    <option value={5}>5 seconds</option>
                                    <option value={10}>10 seconds</option>
                                    <option value={15}>15 seconds</option>
                                    <option value={30}>30 seconds</option>
                                </select>

                                {errors.timeout_seconds && (
                                    <p className="mt-1.5 text-xs text-red-600 dark:text-red-400">
                                        {errors.timeout_seconds}
                                    </p>
                                )}
                            </div>
                        </div>
                    </div>

                    <div className="mt-8 flex items-center justify-end gap-3 border-t border-slate-100 pt-5 dark:border-gray-700">
                        <button
                            type="button"
                            onClick={handleClose}
                            disabled={processing}
                            className="rounded-xl border border-slate-300 bg-white px-5 py-2.5 text-sm font-medium text-slate-700 shadow-2xs transition hover:bg-slate-50 focus:outline-none focus:ring-2 focus:ring-slate-300 disabled:opacity-50 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-200 dark:hover:bg-gray-600"
                        >
                            Cancel
                        </button>

                        <button
                            type="submit"
                            disabled={processing}
                            className="inline-flex items-center gap-2 rounded-xl bg-blue-600 px-5 py-2.5 text-sm font-semibold text-white shadow-xs transition hover:bg-blue-700 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:ring-offset-2 disabled:opacity-60 dark:bg-blue-600 dark:hover:bg-blue-500 dark:focus:ring-offset-gray-800"
                        >
                            {processing ? (
                                <>
                                    <Loader2 size={16} className="animate-spin" />
                                    <span>{isEdit ? "Saving..." : "Creating..."}</span>
                                </>
                            ) : (
                                <span>{isEdit ? "Update Monitor" : "Add Monitor"}</span>
                            )}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    );
}
