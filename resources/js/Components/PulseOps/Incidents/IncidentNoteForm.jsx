import { useEffect } from "react";
import { useForm } from "@inertiajs/react";
import { useFormProtection } from "@/Hooks/useRealtimeReload";
import { MessageSquarePlus, Loader2, AlertCircle } from "lucide-react";

const MAX_NOTE_LENGTH = 2000;

export default function IncidentNoteForm({
    projectId,
    incidentId,
    canAddNote = false,
    onProtectionChange,
}) {
    const { data, setData, post, processing, errors, isDirty, reset, clearErrors } = useForm({
        note: "",
    });

    const isProtected = Boolean(isDirty || processing || data.note.length > 0);
    useFormProtection(isProtected);

    useEffect(() => {
        onProtectionChange?.(isProtected);
        return () => onProtectionChange?.(false);
    }, [isProtected, onProtectionChange]);

    if (!canAddNote) return null;

    const handleSubmit = (event) => {
        event.preventDefault();
        if (processing || !projectId || !incidentId) return;

        const endpoint =
            typeof route === "function" && route().has?.("projects.incidents.notes.store")
                ? route("projects.incidents.notes.store", {
                      project: projectId,
                      incident: incidentId,
                  })
                : `/projects/${projectId}/incidents/${incidentId}/notes`;

        post(endpoint, {
            preserveScroll: true,
            onSuccess: () => {
                reset();
                clearErrors();
            },
        });
    };

    const remaining = MAX_NOTE_LENGTH - data.note.length;

    return (
        <div className="rounded-2xl border border-slate-200 bg-white p-6 shadow-2xs dark:border-gray-700 dark:bg-gray-800">
            <div className="mb-4 flex items-center justify-between gap-2">
                <div>
                    <h2 className="text-base font-bold text-slate-900 dark:text-gray-100">
                        Add Timeline Note
                    </h2>
                    <p className="mt-0.5 text-xs text-slate-500 dark:text-gray-400">
                        Document investigation findings, mitigation steps, or handoff notes.
                    </p>
                </div>

                <span
                    className={`font-mono text-xs ${
                        remaining < 100
                            ? "font-semibold text-amber-600 dark:text-amber-400"
                            : "text-slate-400 dark:text-gray-500"
                    }`}
                >
                    {data.note.length} / {MAX_NOTE_LENGTH}
                </span>
            </div>

            <form onSubmit={handleSubmit} noValidate>
                {errors.incident && (
                    <div
                        role="alert"
                        className="mb-3 flex items-start gap-2 rounded-xl border border-rose-200 bg-rose-50 p-3 text-xs font-medium text-rose-700 dark:border-rose-800/60 dark:bg-rose-950/40 dark:text-rose-300"
                    >
                        <AlertCircle size={15} className="mt-0.5 shrink-0" aria-hidden="true" />
                        <span>{errors.incident}</span>
                    </div>
                )}

                <div>
                    <label htmlFor="incident-timeline-note" className="sr-only">
                        Timeline note
                    </label>
                    <textarea
                        id="incident-timeline-note"
                        rows={3}
                        required
                        maxLength={MAX_NOTE_LENGTH}
                        value={data.note}
                        onChange={(e) => setData("note", e.target.value)}
                        disabled={processing}
                        placeholder="Write a note for the incident timeline..."
                        aria-required="true"
                        aria-invalid={Boolean(errors.note)}
                        aria-describedby={errors.note ? "incident-note-error" : undefined}
                        className={`w-full rounded-xl border px-4 py-3 text-sm outline-none transition focus:ring-2 disabled:bg-slate-100 dark:bg-gray-900 dark:text-gray-100 dark:disabled:bg-gray-800 ${
                            errors.note
                                ? "border-red-500 focus:border-red-500 focus:ring-red-200 dark:border-red-500 dark:focus:ring-red-950"
                                : "border-slate-300 focus:border-blue-500 focus:ring-blue-100 dark:border-gray-600 dark:focus:border-blue-500 dark:focus:ring-blue-950"
                        }`}
                    />

                    {errors.note && (
                        <p id="incident-note-error" role="alert" className="mt-1.5 text-xs font-medium text-red-600 dark:text-red-400">
                            {errors.note}
                        </p>
                    )}
                </div>

                <div className="mt-4 flex justify-end">
                    <button
                        type="submit"
                        disabled={processing}
                        className="inline-flex items-center gap-2 rounded-xl bg-blue-600 px-4 py-2 text-xs font-semibold text-white shadow-xs transition hover:bg-blue-700 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:ring-offset-2 disabled:opacity-60 dark:bg-blue-600 dark:hover:bg-blue-500 dark:focus:ring-offset-gray-800"
                    >
                        {processing ? (
                            <>
                                <Loader2 size={14} className="animate-spin" />
                                <span>Posting Note...</span>
                            </>
                        ) : (
                            <>
                                <MessageSquarePlus size={14} />
                                <span>Add Note</span>
                            </>
                        )}
                    </button>
                </div>
            </form>
        </div>
    );
}
