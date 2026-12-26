import { Clock, Info } from "lucide-react";
import IncidentTimelineItem from "./IncidentTimelineItem";

const TIMELINE_SERVER_LIMIT = 100;

export default function IncidentTimeline({ timeline = [] }) {
    const events = Array.isArray(timeline) ? timeline : [];
    const reachedLimit = events.length >= TIMELINE_SERVER_LIMIT;

    return (
        <div className="rounded-2xl border border-slate-200 bg-white p-6 shadow-2xs dark:border-gray-700 dark:bg-gray-800">
            <div className="mb-5 flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h2 className="text-base font-bold text-slate-900 dark:text-gray-100">
                        Incident Timeline
                    </h2>
                    <p className="mt-0.5 text-xs text-slate-500 dark:text-gray-400">
                        Chronological log of automated correlation events, lifecycle transitions, and team notes.
                    </p>
                </div>

                <span className="inline-flex items-center gap-1.5 rounded-lg bg-slate-100 px-2.5 py-1 text-xs font-medium text-slate-700 dark:bg-gray-700 dark:text-gray-300">
                    <Clock size={12} aria-hidden="true" />
                    <span>
                        {events.length} event{events.length === 1 ? "" : "s"}
                    </span>
                </span>
            </div>

            {reachedLimit && (
                <div className="mb-5 flex items-start gap-2.5 rounded-xl border border-amber-200 bg-amber-50/70 p-3 text-xs text-amber-800 dark:border-amber-800/50 dark:bg-amber-950/30 dark:text-amber-300">
                    <Info size={15} className="mt-0.5 shrink-0" aria-hidden="true" />
                    <span>
                        Timeline displays up to the latest {TIMELINE_SERVER_LIMIT} events in chronological order. Earlier events beyond this limit are not displayed here.
                    </span>
                </div>
            )}

            {events.length === 0 ? (
                <div className="rounded-xl border border-dashed border-slate-200 bg-slate-50/60 p-8 text-center text-xs text-slate-500 dark:border-gray-700 dark:bg-gray-900/40 dark:text-gray-400">
                    No timeline events recorded for this incident yet.
                </div>
            ) : (
                <ol className="space-y-0" aria-label="Incident chronological timeline">
                    {events.map((event, index) => (
                        <IncidentTimelineItem
                            key={event.id || index}
                            event={event}
                            isLast={index === events.length - 1}
                        />
                    ))}
                </ol>
            )}
        </div>
    );
}
