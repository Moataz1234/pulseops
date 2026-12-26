import { useEffect, useState } from "react";
import { getRealtimeStatus, subscribeConnectionStatus } from "@/lib/realtime";

const STATUS_META = {
    connected: {
        dotClass: "bg-emerald-500",
        label: "Live",
        title: "Realtime updates connected and subscribed",
    },
    connecting: {
        dotClass: "bg-amber-400 animate-pulse",
        label: "Connecting",
        title: "Connecting and authorizing realtime channels...",
    },
    reconnecting: {
        dotClass: "bg-rose-500 animate-pulse",
        label: "Reconnecting",
        title: "Realtime connection interrupted; retrying automatically",
    },
    auth_error: {
        dotClass: "bg-rose-600",
        label: "Auth Error",
        title: "Private realtime channel authorization failed",
    },
    disconnected: {
        dotClass: "bg-slate-400",
        label: "Offline",
        title: "Realtime updates disconnected",
    },
};

export default function RealtimeStatusDot({ className = "" }) {
    const [status, setStatus] = useState(() => getRealtimeStatus());

    useEffect(() => {
        setStatus(getRealtimeStatus());
        return subscribeConnectionStatus((nextStatus) => {
            setStatus(nextStatus);
        });
    }, []);

    if (status === "disabled") {
        return null;
    }

    const meta = STATUS_META[status] || STATUS_META.disconnected;

    return (
        <span
            role="status"
            title={meta.title}
            aria-label={meta.title}
            className={`inline-flex items-center gap-1.5 rounded-full border border-slate-200 bg-slate-50/90 px-2 py-0.5 text-[11px] font-medium text-slate-600 dark:border-gray-700 dark:bg-gray-900/70 dark:text-gray-300 ${className}`}
        >
            <span className={`h-2 w-2 rounded-full ${meta.dotClass}`} aria-hidden="true" />
            <span className="hidden md:inline">{meta.label}</span>
        </span>
    );
}
