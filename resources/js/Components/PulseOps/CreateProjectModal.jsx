import { useEffect, useRef } from "react";
import { useForm } from "@inertiajs/react";
import { useFormProtection } from "@/Hooks/useRealtimeReload";
import { X, FolderPlus, Loader2 } from "lucide-react";

export default function CreateProjectModal({ open, onClose }) {
    const { data, setData, post, processing, errors, isDirty, reset, clearErrors } =
        useForm({
            name: "",
            slug: "",
        });

    useFormProtection(Boolean(open || isDirty || processing));

    const dialogRef = useRef(null);
    const nameInputRef = useRef(null);
    const previouslyFocusedElementRef = useRef(null);

    // Save previous active element and restore on close
    useEffect(() => {
        if (open) {
            previouslyFocusedElementRef.current = document.activeElement;
            // Delay focus slightly to ensure DOM is mounted
            const timer = setTimeout(() => {
                nameInputRef.current?.focus();
            }, 50);
            return () => clearTimeout(timer);
        } else if (previouslyFocusedElementRef.current) {
            previouslyFocusedElementRef.current.focus?.();
            previouslyFocusedElementRef.current = null;
        }
    }, [open]);

    // Handle Escape key and focus trap inside modal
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
                    'button:not([disabled]), input:not([disabled]), [tabindex]:not([tabindex="-1"])'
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
        if (processing) return;

        const endpoint = typeof route === "function" ? route("projects.store") : "/projects";

        post(endpoint, {
            preserveScroll: true,
            onSuccess: () => {
                reset();
                clearErrors();
                onClose();
            },
        });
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
                aria-labelledby="create-project-title"
                aria-describedby="create-project-description"
                className="relative z-10 w-full max-w-lg rounded-2xl border border-slate-200 bg-white p-6 shadow-2xl transition-all sm:p-8 dark:border-gray-700 dark:bg-gray-800"
            >
                <div className="flex items-start justify-between">
                    <div>
                        <div className="mb-3 flex h-11 w-11 items-center justify-center rounded-xl bg-blue-50 text-blue-600 dark:bg-blue-950/60 dark:text-blue-400">
                            <FolderPlus size={22} />
                        </div>

                        <h2
                            id="create-project-title"
                            className="text-xl font-bold tracking-tight text-slate-900 dark:text-gray-100"
                        >
                            Create Project
                        </h2>

                        <p
                            id="create-project-description"
                            className="mt-1 text-sm text-slate-500 dark:text-gray-400"
                        >
                            Add a new application to start monitoring reliability and events.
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
                    <div className="space-y-5">
                        {/* Project Name */}
                        <div>
                            <label
                                htmlFor="project-name"
                                className="mb-2 block text-sm font-medium text-slate-700 dark:text-gray-300"
                            >
                                Project Name <span className="text-red-500">*</span>
                            </label>

                            <input
                                ref={nameInputRef}
                                id="project-name"
                                type="text"
                                value={data.name}
                                onChange={(e) => setData("name", e.target.value)}
                                placeholder="e.g. Production API, Web App"
                                maxLength={255}
                                required
                                disabled={processing}
                                aria-required="true"
                                aria-invalid={Boolean(errors.name)}
                                aria-describedby={errors.name ? "project-name-error" : undefined}
                                className={`w-full rounded-xl border px-4 py-2.5 text-sm outline-none transition focus:ring-2 disabled:bg-slate-100 disabled:text-slate-500 dark:bg-gray-900 dark:text-gray-100 dark:disabled:bg-gray-800 ${
                                    errors.name
                                        ? "border-red-500 focus:border-red-500 focus:ring-red-200 dark:border-red-500 dark:focus:ring-red-950"
                                        : "border-slate-300 focus:border-blue-500 focus:ring-blue-100 dark:border-gray-600 dark:focus:border-blue-500 dark:focus:ring-blue-950"
                                }`}
                            />

                            {errors.name && (
                                <p
                                    id="project-name-error"
                                    role="alert"
                                    className="mt-2 text-xs font-medium text-red-600 dark:text-red-400"
                                >
                                    {errors.name}
                                </p>
                            )}
                        </div>

                        {/* Project Slug */}
                        <div>
                            <label
                                htmlFor="project-slug"
                                className="mb-2 block text-sm font-medium text-slate-700 dark:text-gray-300"
                            >
                                Project Slug
                                <span className="ml-2 font-normal text-slate-400 dark:text-gray-500">
                                    (Optional — auto-generated if left empty)
                                </span>
                            </label>

                            <input
                                id="project-slug"
                                type="text"
                                value={data.slug}
                                onChange={(e) => setData("slug", e.target.value)}
                                placeholder="e.g. production-api"
                                maxLength={255}
                                disabled={processing}
                                aria-invalid={Boolean(errors.slug)}
                                aria-describedby={errors.slug ? "project-slug-error" : undefined}
                                className={`w-full rounded-xl border px-4 py-2.5 text-sm outline-none transition focus:ring-2 disabled:bg-slate-100 disabled:text-slate-500 dark:bg-gray-900 dark:text-gray-100 dark:disabled:bg-gray-800 ${
                                    errors.slug
                                        ? "border-red-500 focus:border-red-500 focus:ring-red-200 dark:border-red-500 dark:focus:ring-red-950"
                                        : "border-slate-300 focus:border-blue-500 focus:ring-blue-100 dark:border-gray-600 dark:focus:border-blue-500 dark:focus:ring-blue-950"
                                }`}
                            />

                            {errors.slug && (
                                <p
                                    id="project-slug-error"
                                    role="alert"
                                    className="mt-2 text-xs font-medium text-red-600 dark:text-red-400"
                                >
                                    {errors.slug}
                                </p>
                            )}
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
                                    <span>Creating...</span>
                                </>
                            ) : (
                                "Create Project"
                            )}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    );
}
