import { useEffect, useRef } from "react";
import { useForm } from "@inertiajs/react";
import { useFormProtection } from "@/Hooks/useRealtimeReload";
import { CheckCircle2, X, Loader2, AlertCircle, Info } from "lucide-react";

const MAX_NOTE_LENGTH = 1000;

export default function ResolveIncidentModal({
    open,
    onClose,
    projectId,
    incident,
}) {
    const incidentId = incident?.id || null;
    const { data, setData, post, processing, errors, reset, clearErrors } = useForm({
        note: "",
    });

    useFormProtection(Boolean(open));

    const dialogRef = useRef(null);
    const noteInputRef = useRef(null);
    const previouslyFocusedRef = useRef(null);

    useEffect(() => {
        if (open) {
            clearErrors();
            previouslyFocusedRef.current = document.activeElement;
            const timer = setTimeout(() => {
                noteInputRef.current?.focus();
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
                    handleClose();
                }
                return;
            }

            if (event.key === "Tab" && dialogRef.current) {
                const focusable = dialogRef.current.querySelectorAll(
                    'button:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'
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
    }, [open, processing]);

    const handleClose = () => {
        if (processing) return;
        reset();
        clearErrors();
        onClose();
    };

    const handleSubmit = (event) => {
        event.preventDefault();
        if (processing || !projectId || !incidentId) return;

        const endpoint =
            typeof route === "function" && route().has?.("projects.incidents.resolve")
                ? route("projects.incidents.resolve", {
                      project: projectId,
                      incident: incidentId,
                  })
                : `/projects/${projectId}/incidents/${incidentId}/resolve`;

        post(endpoint, {
            preserveScroll: true,
            onSuccess: () => {
                reset();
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
                onClick={handleClose}
                aria-hidden="true"
            />

            <div
                ref={dialogRef}
                role="dialog"
                aria-modal="true"
                aria-labelledby="resolve-incident-title"
                aria-describedby="resolve-incident-description"
                className="relative z-10 w-full max-w-lg rounded-2xl border border-slate-200 bg-white p-6 shadow-2xl sm:p-7 dark:border-gray-700 dark:bg-gray-800"
            >
                <div className="flex items-start justify-between">
                    <div className="flex h-11 w-11 items-center justify-center rounded-xl bg-emerald-50 text-emerald-600 dark:bg-emerald-950/60 dark:text-emerald-400">
                        <CheckCircle2 size={22} aria-hidden="true" />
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

                <div className="mt-4">
                    <h2
                        id="resolve-incident-title"
                        className="text-lg font-bold tracking-tight text-slate-900 dark:text-gray-100"
                    >
                        Resolve Incident
                    </h2>

                    <p
                        id="resolve-incident-description"
                        className="mt-1.5 text-sm leading-6 text-slate-600 dark:text-gray-300"
                    >
                        Mark <strong className="font-semibold text-slate-900 dark:text-gray-100">{incident.title}</strong> as manually resolved.
                    </p>

                    <div className="mt-4 flex items-start gap-2.5 rounded-xl border border-blue-200 bg-blue-50/70 p-3.5 text-xs leading-5 text-blue-900 dark:border-blue-800/50 dark:bg-blue-950/30 dark:text-blue-300">
                        <Info size={16} className="mt-0.5 shrink-0 text-blue-600 dark:text-blue-400" aria-hidden="true" />
                        <span>
                            Resolving this incident closes the incident record, but does not automatically fix or clear the underlying monitor outage or error issue. New failures may reopen or create a new incident.
                        </span>
                    </div>
                </div>

                <form onSubmit={handleSubmit} className="mt-5" noValidate>
                    {errors.incident && (
                        <div
                            role="alert"
                            className="mb-4 flex items-start gap-2 rounded-xl border border-rose-200 bg-rose-50 p-3 text-xs font-medium text-rose-700 dark:border-rose-800/60 dark:bg-rose-950/40 dark:text-rose-300"
                        >
                            <AlertCircle size={15} className="mt-0.5 shrink-0" aria-hidden="true" />
                            <span>{errors.incident}</span>
                        </div>
                    )}

                    <div>
                        <div className="mb-1.5 flex items-center justify-between">
                            <label
                                htmlFor="resolve-incident-note"
                                className="block text-xs font-semibold uppercase tracking-wider text-slate-700 dark:text-gray-300"
                            >
                                Resolution Note <span className="font-normal text-slate-400">(Optional)</span>
                            </label>
                            <span className="text-[11px] text-slate-400 dark:text-gray-500">
                                {data.note.length} / {MAX_NOTE_LENGTH}
                            </span>
                        </div>

                        <textarea
                            ref={noteInputRef}
                            id="resolve-incident-note"
                            rows={3}
                            maxLength={MAX_NOTE_LENGTH}
                            value={data.note}
                            onChange={(e) => setData("note", e.target.value)}
                            disabled={processing}
                            placeholder="Optional summary of root cause or fix applied..."
                            aria-invalid={Boolean(errors.note)}
                            aria-describedby={errors.note ? "resolve-note-error" : undefined}
                            className={`w-full rounded-xl border px-3.5 py-2.5 text-sm outline-none transition focus:ring-2 disabled:bg-slate-100 dark:bg-gray-900 dark:text-gray-100 dark:disabled:bg-gray-800 ${
                                errors.note
                                    ? "border-red-500 focus:border-red-500 focus:ring-red-200 dark:border-red-500 dark:focus:ring-red-950"
                                    : "border-slate-300 focus:border-blue-500 focus:ring-blue-100 dark:border-gray-600 dark:focus:border-blue-500 dark:focus:ring-blue-950"
                            }`}
                        />

                        {errors.note && (
                            <p id="resolve-note-error" role="alert" className="mt-1.5 text-xs font-medium text-red-600 dark:text-red-400">
                                {errors.note}
                            </p>
                        )}
                    </div>

                    <div className="mt-6 flex items-center justify-end gap-3 border-t border-slate-100 pt-5 dark:border-gray-700">
                        <button
                            type="button"
                            onClick={handleClose}
                            disabled={processing}
                            className="rounded-xl border border-slate-300 bg-white px-4 py-2.5 text-sm font-medium text-slate-700 shadow-2xs transition hover:bg-slate-50 focus:outline-none focus:ring-2 focus:ring-slate-300 disabled:opacity-50 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-200 dark:hover:bg-gray-600"
                        >
                            Cancel
                        </button>

                        <button
                            type="submit"
                            disabled={processing}
                            className="inline-flex items-center gap-2 rounded-xl bg-emerald-600 px-4 py-2.5 text-sm font-semibold text-white shadow-xs transition hover:bg-emerald-700 focus:outline-none focus:ring-2 focus:ring-emerald-500 focus:ring-offset-2 disabled:opacity-60 dark:bg-emerald-600 dark:hover:bg-emerald-500 dark:focus:ring-offset-gray-800"
                        >
                            {processing ? (
                                <>
                                    <Loader2 size={16} className="animate-spin" />
                                    <span>Resolving...</span>
                                </>
                            ) : (
                                <>
                                    <CheckCircle2 size={16} />
                                    <span>Confirm Resolve</span>
                                </>
                            )}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    );
}
