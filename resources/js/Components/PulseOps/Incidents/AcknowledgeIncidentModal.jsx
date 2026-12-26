import { useEffect, useRef } from "react";
import { useForm } from "@inertiajs/react";
import { useFormProtection } from "@/Hooks/useRealtimeReload";
import { Eye, X, Loader2, AlertCircle } from "lucide-react";

export default function AcknowledgeIncidentModal({
    open,
    onClose,
    projectId,
    incident,
}) {
    const incidentId = incident?.id || null;
    const { post, processing, errors, clearErrors } = useForm({});

    useFormProtection(Boolean(open));

    const dialogRef = useRef(null);
    const cancelButtonRef = useRef(null);
    const previouslyFocusedRef = useRef(null);

    useEffect(() => {
        if (open) {
            clearErrors();
            previouslyFocusedRef.current = document.activeElement;
            const timer = setTimeout(() => {
                cancelButtonRef.current?.focus();
            }, 50);
            return () => clearTimeout(timer);
        } else if (previouslyFocusedRef.current) {
            previouslyFocusedRef.current.focus?.();
            previouslyFocusedRef.current = null;
        }
    }, [open]);

    useEffect(() => {
        if (!open) return;

        const handleKeyDown = (event) => {
            if (event.key === "Escape") {
                if (!processing) {
                    event.preventDefault();
                    onClose();
                }
                return;
            }

            if (event.key === "Tab" && dialogRef.current) {
                const focusable = dialogRef.current.querySelectorAll(
                    'button:not([disabled]), [tabindex]:not([tabindex="-1"])'
                );
                if (focusable.length === 0) return;

                const first = focusable[0];
                const last = focusable[focusable.length - 1];

                if (event.shiftKey && document.activeElement === first) {
                    event.preventDefault();
                    last.focus();
                } else if (!event.shiftKey && document.activeElement === last) {
                    event.preventDefault();
                    first.focus();
                }
            }
        };

        window.addEventListener("keydown", handleKeyDown);
        return () => window.removeEventListener("keydown", handleKeyDown);
    }, [open, processing, onClose]);

    const handleConfirm = () => {
        if (processing || !projectId || !incidentId) return;

        const endpoint =
            typeof route === "function" && route().has?.("projects.incidents.acknowledge")
                ? route("projects.incidents.acknowledge", {
                      project: projectId,
                      incident: incidentId,
                  })
                : `/projects/${projectId}/incidents/${incidentId}/acknowledge`;

        post(endpoint, {
            preserveScroll: true,
            onSuccess: () => {
                clearErrors();
                onClose();
            },
        });
    };

    if (!open || !incidentId) return null;

    return (
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4 sm:p-6" role="presentation">
            <div
                className="fixed inset-0 bg-slate-950/60 backdrop-blur-xs transition-opacity"
                onClick={() => !processing && onClose()}
                aria-hidden="true"
            />

            <div
                ref={dialogRef}
                role="dialog"
                aria-modal="true"
                aria-labelledby="acknowledge-incident-title"
                aria-describedby="acknowledge-incident-description"
                className="relative z-10 w-full max-w-md rounded-2xl border border-slate-200 bg-white p-6 shadow-2xl sm:p-7 dark:border-gray-700 dark:bg-gray-800"
            >
                <div className="flex items-start justify-between">
                    <div className="flex h-11 w-11 items-center justify-center rounded-xl bg-amber-50 text-amber-600 dark:bg-amber-950/60 dark:text-amber-400">
                        <Eye size={22} aria-hidden="true" />
                    </div>

                    <button
                        type="button"
                        onClick={onClose}
                        disabled={processing}
                        aria-label="Close dialog"
                        className="rounded-lg p-2 text-slate-400 transition hover:bg-slate-100 hover:text-slate-700 disabled:opacity-50 dark:text-gray-400 dark:hover:bg-gray-700 dark:hover:text-gray-200"
                    >
                        <X size={20} />
                    </button>
                </div>

                <div className="mt-4">
                    <h2
                        id="acknowledge-incident-title"
                        className="text-lg font-bold tracking-tight text-slate-900 dark:text-gray-100"
                    >
                        Acknowledge Incident?
                    </h2>

                    <p
                        id="acknowledge-incident-description"
                        className="mt-2 text-sm leading-6 text-slate-600 dark:text-gray-300"
                    >
                        Acknowledging marks <strong className="font-semibold text-slate-900 dark:text-gray-100">{incident.title}</strong> as under active investigation and records your name in the incident timeline.
                    </p>

                    {errors.incident && (
                        <div
                            role="alert"
                            className="mt-4 flex items-start gap-2 rounded-xl border border-rose-200 bg-rose-50 p-3 text-xs font-medium text-rose-700 dark:border-rose-800/60 dark:bg-rose-950/40 dark:text-rose-300"
                        >
                            <AlertCircle size={15} className="mt-0.5 shrink-0" aria-hidden="true" />
                            <span>{errors.incident}</span>
                        </div>
                    )}
                </div>

                <div className="mt-6 flex items-center justify-end gap-3 border-t border-slate-100 pt-5 dark:border-gray-700">
                    <button
                        ref={cancelButtonRef}
                        type="button"
                        onClick={onClose}
                        disabled={processing}
                        className="rounded-xl border border-slate-300 bg-white px-4 py-2.5 text-sm font-medium text-slate-700 shadow-2xs transition hover:bg-slate-50 focus:outline-none focus:ring-2 focus:ring-slate-300 disabled:opacity-50 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-200 dark:hover:bg-gray-600"
                    >
                        Cancel
                    </button>

                    <button
                        type="button"
                        onClick={handleConfirm}
                        disabled={processing}
                        className="inline-flex items-center gap-2 rounded-xl bg-amber-600 px-4 py-2.5 text-sm font-semibold text-white shadow-xs transition hover:bg-amber-700 focus:outline-none focus:ring-2 focus:ring-amber-500 focus:ring-offset-2 disabled:opacity-60 dark:bg-amber-600 dark:hover:bg-amber-500 dark:focus:ring-offset-gray-800"
                    >
                        {processing ? (
                            <>
                                <Loader2 size={16} className="animate-spin" />
                                <span>Acknowledging...</span>
                            </>
                        ) : (
                            <>
                                <Eye size={16} />
                                <span>Acknowledge</span>
                            </>
                        )}
                    </button>
                </div>
            </div>
        </div>
    );
}
