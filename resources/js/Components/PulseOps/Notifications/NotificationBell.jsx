import { Link, usePage } from "@inertiajs/react";
import { Bell } from "lucide-react";
import { resolveUnreadCount } from "./dataAdapter";

export default function NotificationBell({ className = "" }) {
    const pageProps = usePage().props;
    const unreadCount = resolveUnreadCount(pageProps);

    const notificationsUrl =
        typeof route === "function" && route().has?.("notifications.index")
            ? route("notifications.index")
            : "/notifications";

    const isActive =
        typeof route === "function" ? route().current("notifications.*") : false;

    const badgeText = unreadCount > 99 ? "99+" : String(unreadCount);

    const accessibleLabel =
        unreadCount > 0
            ? `Notifications (${unreadCount} unread)`
            : "Notifications";

    return (
        <Link
            href={notificationsUrl}
            aria-label={accessibleLabel}
            className={`relative inline-flex items-center justify-center rounded-xl p-2 transition focus:outline-none focus:ring-2 focus:ring-blue-500 ${
                isActive
                    ? "bg-blue-50 text-blue-600 dark:bg-blue-950/60 dark:text-blue-400"
                    : "text-gray-500 hover:bg-gray-100 hover:text-gray-700 dark:text-gray-400 dark:hover:bg-gray-700 dark:hover:text-gray-200"
            } ${className}`}
        >
            <Bell size={19} aria-hidden="true" />
            {unreadCount > 0 && (
                <span
                    aria-hidden="true"
                    className="absolute -right-0.5 -top-0.5 inline-flex min-w-[18px] items-center justify-center rounded-full bg-rose-600 px-1 py-0.5 text-[10px] font-bold leading-none text-white ring-2 ring-white dark:ring-gray-800"
                >
                    {badgeText}
                </span>
            )}
        </Link>
    );
}
