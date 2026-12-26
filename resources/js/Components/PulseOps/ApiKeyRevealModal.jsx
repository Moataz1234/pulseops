import { useState, useEffect, useRef } from "react";
import { router } from "@inertiajs/react";
import { useFormProtection } from "@/Hooks/useRealtimeReload";
import { KeyRound, Copy, Check, AlertTriangle, ShieldCheck } from "lucide-react";

export default function ApiKeyRevealModal({ apiKey, projectId, open, onClose }) {
    const [copied, setCopied] = useState(false);
    const [acknowledged, setAcknowledged] = useState(false);
    const [consuming, setConsuming] = useState(false);

    useFormProtection(Boolean((open && apiKey) || consuming));

    const dialogRef = useRef(null);
    const copyButtonRef = useRef(null);
    const previouslyFocusedElementRef = useRef(null);

    // Reset state and manage focus on open/close
    useEffect(() => {
        if (open) {
            setAcknowledged(false);
            setCopied(false);
            setConsuming(false);
            previouslyFocusedElementRef.current = document.activeElement;

            const timer = setTimeout(() => {
                copyButtonRef.current?.focus();
            }, 50);
            return () => clearTimeout(timer);
        } else if (previouslyFocusedElementRef.current) {
            previouslyFocusedElementRef.current.focus?.();
            previouslyFocusedElementRef.current = null;
        }
    }, [open]);

    // Handle Escape and focus trap inside the modal
    useEffect(() => {
        if (!open) return;

        const handleKeyDown = (event) => {
            if (event.key === "Escape") {
                // If not yet acknowledged, protect user from accidentally losing the key
                if (acknowledged && !consuming) {
                    event.preventDefault();
                    handleDismiss();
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
    }, [open, acknowledged, consuming]);

    const handleCopy = async () => {
        if (!apiKey) return;

        try {
            if (navigator?.clipboard?.writeText) {
                await navigator.clipboard.writeText(apiKey);
            } else {
                // Fallback for non-secure contexts
                const textArea = document.createElement("textarea");
                textArea.value = apiKey;
                textArea.style.position = "fixed";
                textArea.style.left = "-9999px";
                document.body.appendChild(textArea);
                textArea.focus();
                textArea.select();
                document.execCommand("copy");
                document.body.removeChild(textArea);
            }
            setCopied(true);
            setTimeout(() => setCopied(false), 3000);
        } catch {
            // Silently handle without logging sensitive values
        }
    };

    const handleDismiss = () => {
        if (!acknowledged || consuming) return;

        setConsuming(true);

        // Explicitly trigger consume-key endpoint to clear session on backend
        // Never send plaintext key in payload
        if (projectId) {
            const endpoint =
                typeof route === "function"
                    ? route("projects.consume-key", projectId)
                    : `/projects/${projectId}/consume-key`;

            router.post(
                endpoint,
                {},
                {
                    preserveScroll: true,
                    replace: true,
                    preserveState: false,
                    onFinish: () => {
                        setConsuming(false);
                        onClose();
                    },
                }
            );
        } else {
            setConsuming(false);
            onClose();
        }
    };

    if (!open || !apiKey) return null;

    return (
        <div
            className="fixed inset-0 z-50 flex items-center justify-center p-4 sm:p-6"
            role="presentation"
        >
            {/* Backdrop */}
            <div
                className="fixed inset-0 bg-slate-950/70 backdrop-blur-xs transition-opacity"
                aria-hidden="true"
            />

            {/* Modal Dialog */}
            <div
                ref={dialogRef}
                role="dialog"
                aria-modal="true"
                aria-labelledby="api-key-reveal-title"
                aria-describedby="api-key-reveal-description"
                className="relative z-10 w-full max-w-lg rounded-2xl border border-slate-200 bg-white p-6 shadow-2xl transition-all sm:p-8 dark:border-gray-700 dark:bg-gray-800"
            >
                {/* Header Icon & Title */}
                <div className="flex items-start gap-4">
                    <div className="flex h-12 w-12 shrink-0 items-center justify-center rounded-2xl bg-amber-50 text-amber-600 dark:bg-amber-950/60 dark:text-amber-400">
                        <KeyRound size={26} strokeWidth={2} />
                    </div>

                    <div>
                        <h2
                            id="api-key-reveal-title"
                            className="text-xl font-bold tracking-tight text-slate-900 dark:text-gray-100"
                        >
                            Your New API Key
                        </h2>
                        <p
                            id="api-key-reveal-description"
                            className="mt-1 text-sm text-slate-500 dark:text-gray-400"
                        >
                            Copy and store this secret key in a secure location.
                        </p>
                    </div>
                </div>

                {/* Important Security Alert */}
                <div className="mt-5 rounded-xl border border-amber-200 bg-amber-50/80 p-4 text-xs leading-5 text-amber-800 dark:border-amber-800/60 dark:bg-amber-950/40 dark:text-amber-300">
                    <div className="flex items-start gap-2.5">
                        <AlertTriangle size={18} className="shrink-0 text-amber-600 dark:text-amber-400" />
                        <div>
                            <span className="font-semibold">One-time reveal:</span> For your security, this key will <strong>never be shown again</strong>. PulseOps only stores cryptographic hashes and cannot recover this secret key.
                        </div>
                    </div>
                </div>

                {/* Key Display with Copy Button */}
                <div className="mt-5">
                    <label
                        htmlFor="revealed-api-key"
                        className="mb-2 block text-xs font-semibold uppercase tracking-wider text-slate-600 dark:text-gray-400"
                    >
                        API Secret Key
                    </label>

                    <div className="relative flex items-center">
                        <input
                            id="revealed-api-key"
                            type="text"
                            readOnly
                            value={apiKey}
                            aria-label="New API Key"
                            className="w-full rounded-xl border border-slate-300 bg-slate-50 py-3 pl-4 pr-24 font-mono text-sm font-medium text-slate-900 select-all dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100"
                        />

                        <div className="absolute right-2">
                            <button
                                ref={copyButtonRef}
                                type="button"
                                onClick={handleCopy}
                                className={`inline-flex items-center gap-1.5 rounded-lg px-3 py-1.5 text-xs font-semibold shadow-2xs transition ${
                                    copied
                                        ? "bg-emerald-600 text-white"
                                        : "bg-white text-slate-700 hover:bg-slate-100 dark:bg-gray-700 dark:text-gray-200 dark:hover:bg-gray-600"
                                }`}
                                aria-label="Copy API Key to clipboard"
                            >
                                {copied ? (
                                    <>
                                        <Check size={14} className="text-white" />
                                        <span>Copied!</span>
                                    </>
                                ) : (
                                    <>
                                        <Copy size={14} />
                                        <span>Copy</span>
                                    </>
                                )}
                            </button>
                        </div>
                    </div>
                </div>

                {/* Quick SDK / Environment Hint */}
                <div className="mt-4 rounded-xl bg-slate-50 p-3.5 dark:bg-gray-900/60">
                    <div className="flex items-center justify-between text-xs text-slate-500 dark:text-gray-400">
                        <span className="font-medium text-slate-700 dark:text-gray-300">Environment variable</span>
                        <span className="flex items-center gap-1 text-emerald-600 dark:text-emerald-400">
                            <ShieldCheck size={13} />
                            Ready for SDK
                        </span>
                    </div>
                    <code className="mt-1.5 block font-mono text-xs text-slate-700 break-all dark:text-gray-300">
                        PULSEOPS_API_KEY={apiKey}
                    </code>
                </div>

                {/* Mandatory Acknowledgement Checkbox */}
                <div className="mt-5 rounded-xl border border-slate-200 bg-slate-50/70 p-4 dark:border-gray-700 dark:bg-gray-900/40">
                    <label className="flex cursor-pointer items-start gap-3">
                        <input
                            type="checkbox"
                            id="acknowledge-key-saved"
                            checked={acknowledged}
                            onChange={(e) => setAcknowledged(e.target.checked)}
                            className="mt-0.5 h-4 w-4 rounded border-slate-300 text-blue-600 focus:ring-blue-500 dark:border-gray-600 dark:bg-gray-800"
                        />
                        <span className="text-xs font-medium text-slate-700 dark:text-gray-300">
                            I have copied and securely saved this API key. I understand it cannot be displayed or recovered again.
                        </span>
                    </label>
                </div>

                {/* Action Buttons */}
                <div className="mt-7 flex items-center justify-end border-t border-slate-100 pt-5 dark:border-gray-700">
                    <button
                        type="button"
                        onClick={handleDismiss}
                        disabled={!acknowledged || consuming}
                        className="w-full rounded-xl bg-blue-600 px-5 py-2.5 text-center text-sm font-semibold text-white shadow-xs transition hover:bg-blue-700 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50 sm:w-auto dark:bg-blue-600 dark:hover:bg-blue-500 dark:focus:ring-offset-gray-800"
                    >
                        {consuming ? "Saving & Closing..." : "I have saved my key — Close"}
                    </button>
                </div>
            </div>
        </div>
    );
}
