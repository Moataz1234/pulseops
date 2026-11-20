import { useState, useMemo } from "react";
import { Copy, Check, ChevronDown, ChevronUp, Terminal, FileCode } from "lucide-react";

export default function StackTraceViewer({ stackTrace }) {
    const [copied, setCopied] = useState(false);
    const [expanded, setExpanded] = useState(false);

    // Normalize stack trace into an array of frame objects
    const normalizedFrames = useMemo(() => {
        if (!stackTrace) return [];

        if (typeof stackTrace === "string") {
            return stackTrace
                .split("\n")
                .map((line) => line.trim())
                .filter(Boolean)
                .map((line, index) => ({
                    index,
                    raw: line,
                    file: line,
                    line: null,
                    call: "",
                    isVendor: line.includes("/vendor/") || line.includes("\\vendor\\") || line.includes("node_modules"),
                }));
        }

        if (Array.isArray(stackTrace)) {
            return stackTrace.map((frame, index) => {
                if (typeof frame === "string") {
                    return {
                        index,
                        raw: frame,
                        file: frame,
                        line: null,
                        call: "",
                        isVendor: frame.includes("/vendor/") || frame.includes("\\vendor\\") || frame.includes("node_modules"),
                    };
                }

                if (typeof frame === "object" && frame !== null) {
                    const file = frame.file || frame.filename || "unknown";
                    const line = frame.line || null;
                    const call = frame.class
                        ? `${frame.class}${frame.type || "->"}${frame.function || ""}()`
                        : frame.function
                        ? `${frame.function}()`
                        : "";

                    const isVendor =
                        file.includes("/vendor/") ||
                        file.includes("\\vendor\\") ||
                        file.includes("node_modules");

                    return {
                        index,
                        raw: `${file}${line ? `:${line}` : ""} ${call}`.trim(),
                        file,
                        line,
                        call,
                        isVendor,
                    };
                }

                return {
                    index,
                    raw: String(frame),
                    file: String(frame),
                    line: null,
                    call: "",
                    isVendor: false,
                };
            });
        }

        return [];
    }, [stackTrace]);

    const handleCopy = async () => {
        if (normalizedFrames.length === 0) return;

        const text = normalizedFrames.map((f, i) => `#${i} ${f.raw}`).join("\n");

        try {
            if (navigator?.clipboard?.writeText) {
                await navigator.clipboard.writeText(text);
            } else {
                const textArea = document.createElement("textarea");
                textArea.value = text;
                document.body.appendChild(textArea);
                textArea.select();
                document.execCommand("copy");
                document.body.removeChild(textArea);
            }
            setCopied(true);
            setTimeout(() => setCopied(false), 2500);
        } catch {
            // Silently fallback without crashing
        }
    };

    if (normalizedFrames.length === 0) {
        return (
            <div className="rounded-xl border border-dashed border-slate-200 bg-slate-50/60 p-4 text-center text-xs text-slate-500 dark:border-gray-700 dark:bg-gray-900/40 dark:text-gray-400">
                No stack trace available for this event.
            </div>
        );
    }

    const defaultLimit = 10;
    const visibleFrames = expanded ? normalizedFrames : normalizedFrames.slice(0, defaultLimit);
    const hasMore = normalizedFrames.length > defaultLimit;

    return (
        <div className="overflow-hidden rounded-xl border border-slate-200 bg-slate-900 text-slate-100 shadow-2xs dark:border-gray-700">
            {/* Header / Copy Bar */}
            <div className="flex items-center justify-between border-b border-slate-800 bg-slate-950/60 px-4 py-2.5 text-xs">
                <div className="flex items-center gap-2 text-slate-400">
                    <Terminal size={14} className="text-slate-400" />
                    <span className="font-mono font-medium">
                        Stack Trace ({normalizedFrames.length} frame{normalizedFrames.length === 1 ? "" : "s"})
                    </span>
                </div>

                <button
                    type="button"
                    onClick={handleCopy}
                    className="inline-flex items-center gap-1.5 rounded-md px-2.5 py-1 font-mono text-xs text-slate-300 transition hover:bg-slate-800 hover:text-white focus:outline-none focus:ring-1 focus:ring-blue-400"
                    aria-label="Copy stack trace to clipboard"
                >
                    {copied ? (
                        <>
                            <Check size={13} className="text-emerald-400" />
                            <span className="text-emerald-400">Copied</span>
                        </>
                    ) : (
                        <>
                            <Copy size={13} />
                            <span>Copy trace</span>
                        </>
                    )}
                </button>
            </div>

            {/* Frame List */}
            <div className="divide-y divide-slate-800/80 font-mono text-xs">
                {visibleFrames.map((frame) => (
                    <div
                        key={frame.index}
                        className={`p-3 transition-colors ${
                            frame.isVendor
                                ? "bg-slate-900/60 text-slate-400 hover:bg-slate-850"
                                : "bg-slate-900 text-slate-200 hover:bg-slate-850"
                        }`}
                    >
                        <div className="flex items-start justify-between gap-3">
                            <div className="min-w-0 flex-1 break-all">
                                <div className="flex flex-wrap items-center gap-2">
                                    <span className="shrink-0 text-slate-500">#{frame.index}</span>
                                    {frame.call && (
                                        <span className="font-semibold text-blue-300">
                                            {frame.call}
                                        </span>
                                    )}
                                    {frame.isVendor ? (
                                        <span className="rounded bg-slate-800 px-1.5 py-0.5 text-[10px] text-slate-400">
                                            vendor
                                        </span>
                                    ) : (
                                        <span className="rounded bg-blue-950 px-1.5 py-0.5 text-[10px] text-blue-300">
                                            app
                                        </span>
                                    )}
                                </div>

                                <div className="mt-1 flex items-center gap-1.5 text-slate-400">
                                    <FileCode size={12} className="shrink-0 text-slate-500" />
                                    <span>
                                        {frame.file}
                                        {frame.line !== null && (
                                            <span className="text-amber-400">:{frame.line}</span>
                                        )}
                                    </span>
                                </div>
                            </div>
                        </div>
                    </div>
                ))}
            </div>

            {/* Expand / Collapse Footer */}
            {hasMore && (
                <div className="border-t border-slate-800 bg-slate-950/60 p-2 text-center">
                    <button
                        type="button"
                        onClick={() => setExpanded(!expanded)}
                        className="inline-flex items-center gap-1.5 rounded-md px-3 py-1 font-mono text-xs text-blue-400 transition hover:bg-slate-800 hover:text-blue-300 focus:outline-none focus:ring-1 focus:ring-blue-400"
                    >
                        {expanded ? (
                            <>
                                <ChevronUp size={14} />
                                <span>Show fewer frames</span>
                            </>
                        ) : (
                            <>
                                <ChevronDown size={14} />
                                <span>
                                    Expand full trace ({normalizedFrames.length - defaultLimit} more frames)
                                </span>
                            </>
                        )}
                    </button>
                </div>
            )}
        </div>
    );
}
