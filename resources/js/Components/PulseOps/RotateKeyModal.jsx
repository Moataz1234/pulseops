import { useState, useEffect, useRef } from "react";
import { router } from "@inertiajs/react";
import { useFormProtection } from "@/Hooks/useRealtimeReload";
import { RefreshCw, AlertTriangle, X, Loader2 } from "lucide-react";

export default function RotateKeyModal({ projectId, open, onClose }) {
    const [processing, setProcessing] = useState(false);

    useFormProtection(Boolean(open || processing));
    const dialogRef = useRef(null);
    const cancelButtonRef = useRef(null);
    const previouslyFocusedElementRef = useRef(null);

    // Save previous focus and focus cancel button on open
    useEffect(() => {
        if (open) {
            previouslyFocusedElementRef.current = document.activeElement;
            const timer = setTimeout(() => {
                cancelButtonRef.current?.focus();
            }, 50);
            return () => clearTimeout(timer);
        } else if (previouslyFocusedElementRef.current) {
            previouslyFocusedElementRef.current.focus?.();
            previouslyFocusedElementRef.current = null;
        }
    }, [open]);

    // Handle Escape and focus trap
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
    }, [open, processing, onClose]);

    const handleConfirm = () => {
        if (processing || !projectId) return;

        const endpoint =
            typeof route === "function"
                ? route("projects.rotate-key", projectId)
                : `/projects/${projectId}/rotate-key`;

        router.post(
            endpoint,
            {},
            {
                preserveScroll: true,
                replace: true,
                onStart: () => setProcessing(true),
                onFinish: () => setProcessing(false),
                onSuccess: () => {
                    onClose();
                },
            }
        );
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
                onClick={() => !processing && onClose()}
                aria-hidden="true"
            />

            {/* Modal Dialog */}
            <div
                ref={dialogRef}
                role="dialog"
                aria-modal="true"
                aria-labelledby="rotate-key-title"
                aria-describedby="rotate-key-description"
                className="relative z-10 w-full max-w-md rounded-2xl border border-slate-200 bg-white p-6 shadow-2xl transition-all sm:p-7 dark:border-gray-700 dark:bg-gray-800"
            >
                <div className="flex items-start justify-between">
                    <div className="flex h-12 w-12 items-center justify-center rounded-2xl bg-amber-50 text-amber-600 dark:bg-amber-950/60 dark:text-amber-400">
                        <AlertTriangle size={24} strokeWidth={2} />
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
                        id="rotate-key-title"
                        className="text-lg font-bold tracking-tight text-slate-900 dark:text-gray-100"
                    >
                        Rotate API Key?
                    </h2>

                    <p
                        id="rotate-key-description"
                        className="mt-2 text-sm leading-6 text-slate-600 dark:text-gray-300"
                    >
                        Are you sure you want to rotate this project's API key? The current key will be <strong>permanently invalidated immediately</strong>.
                    </p>

                    <div className="mt-4 rounded-xl border border-amber-200 bg-amber-50/70 p-3.5 text-xs leading-5 text-amber-800 dark:border-amber-800/50 dark:bg-amber-950/30 dark:text-amber-300">
                        Any applications, daemons, or CI services sending data with the current key will fail to authenticate until you update them with the newly generated key.
                    </div>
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
                                <span>Rotating...</span>
                            </>
                        ) : (
                            <>
                                <RefreshCw size={16} />
                                <span>Rotate Key</span>
                            </>
                        )}
                    </button>
                </div>
            </div>
        </div>
    );
}
