import { useState } from "react";
import StackTraceViewer from "./StackTraceViewer";
import { Clock, Globe, Server, ChevronDown, ChevronUp, Hash, Terminal } from "lucide-react";

export default function ErrorEventCard({ event, defaultExpanded = false }) {
    const [isExpanded, setIsExpanded] = useState(defaultExpanded);

    if (!event) return null;

    const formattedTime = event.occurred_at
        ? new Date(event.occurred_at).toLocaleString("en-US", {
              year: "numeric",
              month: "short",
              day: "numeric",
              hour: "2-digit",
              minute: "2-digit",
              second: "2-digit",
          })
        : "Unknown time";

    const environment = event.environment || "production";
    const requestData = event.request_data;

    return (
        <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-2xs transition-all dark:border-gray-700 dark:bg-gray-800">
            {/* Summary Bar */}
            <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div className="flex flex-wrap items-center gap-3">
                    {/* Environment Badge */}
                    <span
                        className={`inline-flex items-center gap-1 rounded-md px-2.5 py-1 text-xs font-semibold uppercase tracking-wider ${
                            environment === "production"
                                ? "bg-rose-50 text-rose-700 dark:bg-rose-950/60 dark:text-rose-400"
                                : "bg-blue-50 text-blue-700 dark:bg-blue-950/60 dark:text-blue-400"
                        }`}
                    >
                        <Server size={12} />
                        <span>{environment}</span>
                    </span>

                    {/* Occurred At */}
                    <span className="inline-flex items-center gap-1.5 text-xs text-slate-500 dark:text-gray-400">
                        <Clock size={13} className="text-slate-400 dark:text-gray-500" />
                        <span>{formattedTime}</span>
                    </span>

                    {/* Event ID */}
                    {event.id && (
                        <span className="inline-flex items-center gap-1 font-mono text-xs text-slate-400 dark:text-gray-500">
                            <Hash size={12} />
                            <span>{String(event.id).slice(0, 10)}...</span>
                        </span>
                    )}
                </div>

                {/* Toggle Details */}
                <button
                    type="button"
                    onClick={() => setIsExpanded(!isExpanded)}
                    aria-expanded={isExpanded}
                    className="inline-flex items-center gap-1.5 self-start text-xs font-semibold text-blue-600 hover:text-blue-700 focus:outline-none focus:underline sm:self-auto dark:text-blue-400 dark:hover:text-blue-300"
                >
                    <span>{isExpanded ? "Hide Details" : "View Details"}</span>
                    {isExpanded ? <ChevronUp size={14} /> : <ChevronDown size={14} />}
                </button>
            </div>

            {/* Expandable Details: Stack Trace & Request Data */}
            {isExpanded && (
                <div className="mt-5 space-y-5 border-t border-slate-100 pt-5 dark:border-gray-700">
                    {/* Request Metadata if available */}
                    {requestData && typeof requestData === "object" && (
                        <div className="rounded-xl border border-slate-200 bg-slate-50 p-4 dark:border-gray-700 dark:bg-gray-900/60">
                            <div className="flex items-center gap-2 text-xs font-bold text-slate-800 dark:text-gray-200">
                                <Globe size={14} className="text-blue-500" />
                                <span>HTTP Request Context</span>
                            </div>

                            <div className="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2 text-xs">
                                {requestData.method && requestData.url && (
                                    <div className="sm:col-span-2">
                                        <span className="text-slate-500 dark:text-gray-400">Request: </span>
                                        <span className="font-mono font-bold text-blue-600 dark:text-blue-400">
                                            {String(requestData.method).toUpperCase()}
                                        </span>{" "}
                                        <span className="font-mono text-slate-800 break-all dark:text-gray-200">
                                            {String(requestData.url)}
                                        </span>
                                    </div>
                                )}

                                {requestData.ip && (
                                    <div>
                                        <span className="text-slate-500 dark:text-gray-400">Client IP: </span>
                                        <span className="font-mono text-slate-800 dark:text-gray-200">
                                            {String(requestData.ip)}
                                        </span>
                                    </div>
                                )}

                                {requestData.user_agent && (
                                    <div className="sm:col-span-2">
                                        <span className="text-slate-500 dark:text-gray-400">User Agent: </span>
                                        <span className="font-mono text-slate-700 break-all dark:text-gray-300">
                                            {String(requestData.user_agent)}
                                        </span>
                                    </div>
                                )}

                                {requestData.headers && typeof requestData.headers === "object" && (
                                    <div className="sm:col-span-2 mt-2">
                                        <span className="font-semibold text-slate-700 dark:text-gray-300">Headers:</span>
                                        <pre className="mt-1 overflow-x-auto rounded-lg bg-slate-900 p-3 font-mono text-[11px] text-slate-200">
                                            {JSON.stringify(requestData.headers, null, 2)}
                                        </pre>
                                    </div>
                                )}
                            </div>
                        </div>
                    )}

                    {/* Stack Trace */}
                    <div>
                        <StackTraceViewer stackTrace={event.stack_trace} />
                    </div>
                </div>
            )}
        </div>
    );
}
