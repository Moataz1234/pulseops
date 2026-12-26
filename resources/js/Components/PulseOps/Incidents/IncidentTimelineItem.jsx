import {
    AlertOctagon,
    Activity,
    CheckCircle2,
    Bug,
    Eye,
    RotateCcw,
    MessageSquare,
    Clock,
    User,
    Cpu,
} from "lucide-react";
import { formatTimestamp } from "./dataAdapter";

function getEventConfig(type) {
    switch (type) {
        case "incident_created":
            return {
                title: "Incident Created",
                icon: AlertOctagon,
                badgeClass: "bg-rose-50 text-rose-600 border-rose-200 dark:bg-rose-950/60 dark:text-rose-400 dark:border-rose-800/60",
            };
        case "monitor_down":
            return {
                title: "Monitor Down",
                icon: Activity,
                badgeClass: "bg-rose-50 text-rose-600 border-rose-200 dark:bg-rose-950/60 dark:text-rose-400 dark:border-rose-800/60",
            };
        case "monitor_recovered":
            return {
                title: "Monitor Recovered",
                icon: CheckCircle2,
                badgeClass: "bg-emerald-50 text-emerald-600 border-emerald-200 dark:bg-emerald-950/60 dark:text-emerald-400 dark:border-emerald-800/60",
            };
        case "exception_spike":
            return {
                title: "Exception Spike",
                icon: Bug,
                badgeClass: "bg-amber-50 text-amber-600 border-amber-200 dark:bg-amber-950/60 dark:text-amber-400 dark:border-amber-800/60",
            };
        case "acknowledged":
            return {
                title: "Incident Acknowledged",
                icon: Eye,
                badgeClass: "bg-amber-50 text-amber-600 border-amber-200 dark:bg-amber-950/60 dark:text-amber-400 dark:border-amber-800/60",
            };
        case "resolved":
            return {
                title: "Incident Resolved",
                icon: CheckCircle2,
                badgeClass: "bg-emerald-50 text-emerald-600 border-emerald-200 dark:bg-emerald-950/60 dark:text-emerald-400 dark:border-emerald-800/60",
            };
        case "reopened":
            return {
                title: "Incident Reopened",
                icon: RotateCcw,
                badgeClass: "bg-rose-50 text-rose-600 border-rose-200 dark:bg-rose-950/60 dark:text-rose-400 dark:border-rose-800/60",
            };
        case "manual_note":
            return {
                title: "Manual Note",
                icon: MessageSquare,
                badgeClass: "bg-blue-50 text-blue-600 border-blue-200 dark:bg-blue-950/60 dark:text-blue-400 dark:border-blue-800/60",
            };
        default: {
            const readable = String(type || "event")
                .replace(/_/g, " ")
                .replace(/\b\w/g, (c) => c.toUpperCase());
            return {
                title: readable,
                icon: Clock,
                badgeClass: "bg-slate-100 text-slate-600 border-slate-200 dark:bg-gray-700 dark:text-gray-300 dark:border-gray-600",
            };
        }
    }
}

function getSafeMetadataItems(metadata) {
    if (!metadata || typeof metadata !== "object" || Array.isArray(metadata)) {
        return [];
    }

    const items = [];

    if (metadata.status_code !== undefined && metadata.status_code !== null) {
        items.push({ label: "HTTP Status", value: String(metadata.status_code) });
    }
    if (metadata.response_time_ms !== undefined && metadata.response_time_ms !== null) {
        items.push({ label: "Response Time", value: `${Number(metadata.response_time_ms)} ms` });
    }
    if (metadata.occurrences_count !== undefined && metadata.occurrences_count !== null) {
        items.push({ label: "Occurrences", value: String(metadata.occurrences_count) });
    }
    if (typeof metadata.resolution_type === "string" && metadata.resolution_type) {
        items.push({ label: "Resolution", value: metadata.resolution_type });
    }
    if (typeof metadata.severity === "string" && metadata.severity) {
        items.push({ label: "Severity", value: metadata.severity });
    }
    if (typeof metadata.error_message === "string" && metadata.error_message) {
        items.push({ label: "Error", value: metadata.error_message });
    }

    return items;
}

export default function IncidentTimelineItem({ event, isLast = false }) {
    if (!event) return null;

    const config = getEventConfig(event.type);
    const Icon = config.icon;
    const metadataItems = getSafeMetadataItems(event.metadata);
    const actorName = event.actor?.name || "System";
    const isSystem = !event.actor?.name;

    return (
        <li className="relative flex gap-4 pb-6 last:pb-0">
            {/* Vertical connector line */}
            {!isLast && (
                <span
                    className="absolute left-4 top-9 -bottom-1 w-px bg-slate-200 dark:bg-gray-700"
                    aria-hidden="true"
                />
            )}

            {/* Icon */}
            <div
                className={`relative z-10 flex h-8 w-8 shrink-0 items-center justify-center rounded-xl border ${config.badgeClass}`}
            >
                <Icon size={15} aria-hidden="true" />
            </div>

            {/* Content */}
            <div className="min-w-0 flex-1 rounded-xl border border-slate-100 bg-slate-50/70 p-3.5 dark:border-gray-700/70 dark:bg-gray-900/40">
                <div className="flex flex-col gap-1 sm:flex-row sm:items-center sm:justify-between">
                    <span className="text-xs font-semibold text-slate-900 dark:text-gray-100">
                        {config.title}
                    </span>

                    <div className="flex flex-wrap items-center gap-3 text-[11px] text-slate-500 dark:text-gray-400">
                        <span className="inline-flex items-center gap-1">
                            {isSystem ? (
                                <Cpu size={11} className="text-slate-400" aria-hidden="true" />
                            ) : (
                                <User size={11} className="text-blue-500" aria-hidden="true" />
                            )}
                            <span>{actorName}</span>
                        </span>

                        <span className="inline-flex items-center gap-1">
                            <Clock size={11} className="text-slate-400" aria-hidden="true" />
                            <span>{formatTimestamp(event.created_at)}</span>
                        </span>
                    </div>
                </div>

                {event.description && (
                    <p className="mt-1.5 text-xs leading-5 text-slate-700 whitespace-pre-wrap break-words dark:text-gray-300">
                        {event.description}
                    </p>
                )}

                {metadataItems.length > 0 && (
                    <div className="mt-2.5 flex flex-wrap gap-2">
                        {metadataItems.map((item) => (
                            <span
                                key={item.label}
                                className="inline-flex items-center gap-1 rounded-md border border-slate-200 bg-white px-2 py-0.5 text-[11px] text-slate-600 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-300"
                            >
                                <span className="font-medium text-slate-400 dark:text-gray-500">
                                    {item.label}:
                                </span>
                                <span className="font-mono break-all">{item.value}</span>
                            </span>
                        ))}
                    </div>
                )}
            </div>
        </li>
    );
}
