import { Bell, CheckCircle2, MailOpen } from "lucide-react";

export default function NotificationEmptyState({ statusFilter = "all", onResetFilter }) {
    if (statusFilter === "unread") {
        return (
            <div className="flex min-h-[300px] flex-col items-center justify-center rounded-2xl border border-dashed border-slate-300 bg-white/70 px-6 py-10 text-center shadow-2xs dark:border-gray-700 dark:bg-gray-800/80">
                <div className="mb-4 flex h-14 w-14 items-center justify-center rounded-2xl bg-emerald-50 text-emerald-600 dark:bg-emerald-950/60 dark:text-emerald-400">
                    <CheckCircle2 size={28} strokeWidth={1.75} aria-hidden="true" />
                </div>
                <h3 className="text-base font-semibold text-slate-900 dark:text-gray-100">
                    You&apos;re all caught up
                </h3>
                <p className="mt-1.5 max-w-sm text-xs leading-5 text-slate-500 dark:text-gray-400">
                    There are no unread notifications at the moment.
                </p>
                {onResetFilter && (
                    <button
                        type="button"
                        onClick={onResetFilter}
                        className="mt-4 rounded-xl border border-slate-300 bg-white px-4 py-2 text-xs font-semibold text-slate-700 shadow-2xs transition hover:bg-slate-50 focus:outline-none focus:ring-2 focus:ring-slate-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-200 dark:hover:bg-gray-600"
                    >
                        View all notifications
                    </button>
                )}
            </div>
        );
    }

    if (statusFilter === "read") {
        return (
            <div className="flex min-h-[300px] flex-col items-center justify-center rounded-2xl border border-dashed border-slate-300 bg-white/70 px-6 py-10 text-center shadow-2xs dark:border-gray-700 dark:bg-gray-800/80">
                <div className="mb-4 flex h-14 w-14 items-center justify-center rounded-2xl bg-slate-100 text-slate-500 dark:bg-gray-700 dark:text-gray-300">
                    <MailOpen size={26} strokeWidth={1.75} aria-hidden="true" />
                </div>
                <h3 className="text-base font-semibold text-slate-900 dark:text-gray-100">
                    No read notifications
                </h3>
                <p className="mt-1.5 max-w-sm text-xs leading-5 text-slate-500 dark:text-gray-400">
                    Notifications you mark as read will appear here.
                </p>
                {onResetFilter && (
                    <button
                        type="button"
                        onClick={onResetFilter}
                        className="mt-4 rounded-xl border border-slate-300 bg-white px-4 py-2 text-xs font-semibold text-slate-700 shadow-2xs transition hover:bg-slate-50 focus:outline-none focus:ring-2 focus:ring-slate-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-200 dark:hover:bg-gray-600"
                    >
                        View all notifications
                    </button>
                )}
            </div>
        );
    }

    return (
        <div className="flex min-h-[340px] flex-col items-center justify-center rounded-2xl border-2 border-dashed border-slate-200 bg-white/70 px-6 py-12 text-center shadow-xs dark:border-gray-700 dark:bg-gray-800/80">
            <div className="mb-4 flex h-16 w-16 items-center justify-center rounded-2xl bg-blue-50 text-blue-600 dark:bg-blue-950/60 dark:text-blue-400">
                <Bell size={32} strokeWidth={1.75} aria-hidden="true" />
            </div>
            <h3 className="text-lg font-bold text-slate-900 dark:text-gray-100">
                No notifications yet
            </h3>
            <p className="mt-2 max-w-md text-sm leading-6 text-slate-500 dark:text-gray-400">
                In-app alerts for opened, reopened, and resolved incidents across your projects will appear here.
            </p>
        </div>
    );
}
