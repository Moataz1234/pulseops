import { Bug, AlertCircle, Activity } from "lucide-react";

export default function ErrorSummaryCards({ issues = [], isPaginated = false }) {
    const issueList = Array.isArray(issues) ? issues : [];

    const totalIssues = issueList.length;
    const unresolvedIssues = issueList.filter(
        (issue) => !issue.status || issue.status === "unresolved"
    ).length;
    const totalOccurrences = issueList.reduce(
        (sum, issue) => sum + (Number(issue.occurrences_count) || 0),
        0
    );

    const scopeLabel = isPaginated
        ? "Showing on this page"
        : "Current dataset";

    return (
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
            {/* Total Issues */}
            <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-2xs dark:border-gray-700 dark:bg-gray-800">
                <div className="flex items-center justify-between text-xs text-slate-500 dark:text-gray-400">
                    <span className="font-medium text-slate-600 dark:text-gray-300">Total Issues</span>
                    <div className="flex h-8 w-8 items-center justify-center rounded-lg bg-blue-50 text-blue-600 dark:bg-blue-950/60 dark:text-blue-400">
                        <Bug size={16} />
                    </div>
                </div>
                <div className="mt-2 flex items-baseline gap-2">
                    <span className="text-2xl font-bold tracking-tight text-slate-900 dark:text-gray-100">
                        {totalIssues.toLocaleString()}
                    </span>
                    <span className="text-xs text-slate-400 dark:text-gray-500">
                        {scopeLabel}
                    </span>
                </div>
            </div>

            {/* Unresolved Issues */}
            <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-2xs dark:border-gray-700 dark:bg-gray-800">
                <div className="flex items-center justify-between text-xs text-slate-500 dark:text-gray-400">
                    <span className="font-medium text-slate-600 dark:text-gray-300">Unresolved Issues</span>
                    <div className="flex h-8 w-8 items-center justify-center rounded-2xl bg-rose-50 text-rose-600 dark:bg-rose-950/60 dark:text-rose-400">
                        <AlertCircle size={16} />
                    </div>
                </div>
                <div className="mt-2 flex items-baseline gap-2">
                    <span className="text-2xl font-bold tracking-tight text-rose-600 dark:text-rose-400">
                        {unresolvedIssues.toLocaleString()}
                    </span>
                    <span className="text-xs text-slate-400 dark:text-gray-500">
                        need attention
                    </span>
                </div>
            </div>

            {/* Total Occurrences */}
            <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-2xs dark:border-gray-700 dark:bg-gray-800">
                <div className="flex items-center justify-between text-xs text-slate-500 dark:text-gray-400">
                    <span className="font-medium text-slate-600 dark:text-gray-300">Total Occurrences</span>
                    <div className="flex h-8 w-8 items-center justify-center rounded-lg bg-amber-50 text-amber-600 dark:bg-amber-950/60 dark:text-amber-400">
                        <Activity size={16} />
                    </div>
                </div>
                <div className="mt-2 flex items-baseline gap-2">
                    <span className="text-2xl font-bold tracking-tight text-slate-900 dark:text-gray-100">
                        {totalOccurrences.toLocaleString()}
                    </span>
                    <span className="text-xs text-slate-400 dark:text-gray-500">
                        events recorded
                    </span>
                </div>
            </div>
        </div>
    );
}
