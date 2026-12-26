import { Bell, Mail, Webhook, AlertTriangle, CheckCircle2 } from "lucide-react";

function ChannelToggle({
    id,
    label,
    description,
    icon: Icon,
    checked,
    onChange,
    disabled,
    error,
    children,
}) {
    return (
        <div className="rounded-xl border border-slate-200 bg-slate-50/50 p-4 dark:border-gray-700 dark:bg-gray-900/40">
            <div className="flex items-start justify-between gap-4">
                <div className="flex items-start gap-3">
                    <div className="mt-0.5 flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-white text-slate-700 shadow-2xs ring-1 ring-slate-200/80 dark:bg-gray-800 dark:text-gray-300 dark:ring-gray-700">
                        <Icon size={18} aria-hidden="true" />
                    </div>
                    <div>
                        <label
                            htmlFor={id}
                            className="cursor-pointer text-sm font-semibold text-slate-900 dark:text-gray-100"
                        >
                            {label}
                        </label>
                        <p className="mt-0.5 text-xs leading-5 text-slate-500 dark:text-gray-400">
                            {description}
                        </p>
                    </div>
                </div>

                <input
                    id={id}
                    type="checkbox"
                    checked={Boolean(checked)}
                    onChange={(e) => onChange(e.target.checked)}
                    disabled={disabled}
                    className="mt-1 h-4 w-4 rounded border-slate-300 text-blue-600 focus:ring-blue-500 disabled:opacity-50 dark:border-gray-600 dark:bg-gray-800"
                />
            </div>

            {error && (
                <p role="alert" className="mt-2 text-xs font-medium text-red-600 dark:text-red-400">
                    {error}
                </p>
            )}

            {children && <div className="mt-3 border-t border-slate-200/80 pt-3 dark:border-gray-700">{children}</div>}
        </div>
    );
}

export default function NotificationChannelSettings({
    data,
    setData,
    errors,
    processing,
    emailRecipient,
}) {
    const ownerEmail = emailRecipient?.email;
    const isVerified = Boolean(emailRecipient?.is_verified);

    return (
        <div className="space-y-4">
            <div>
                <h3 className="text-sm font-bold text-slate-900 dark:text-gray-100">
                    Delivery Channels
                </h3>
                <p className="mt-0.5 text-xs text-slate-500 dark:text-gray-400">
                    Choose how incident alerts are delivered for this project.
                </p>
            </div>

            <div className="space-y-3">
                {/* In-App Notifications */}
                <ChannelToggle
                    id="channel-in-app"
                    label="In-App Notifications"
                    description="Deliver alerts directly to your PulseOps Notification Center and header bell."
                    icon={Bell}
                    checked={data.in_app_enabled}
                    onChange={(val) => setData("in_app_enabled", val)}
                    disabled={processing}
                    error={errors.in_app_enabled}
                />

                {/* Email Notifications */}
                <ChannelToggle
                    id="channel-email"
                    label="Email Notifications"
                    description="Send incident alert emails to the project owner's verified email address."
                    icon={Mail}
                    checked={data.email_enabled}
                    onChange={(val) => setData("email_enabled", val)}
                    disabled={processing}
                    error={errors.email_enabled}
                >
                    <div className="flex flex-col gap-2 text-xs">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <span className="text-slate-500 dark:text-gray-400">
                                Recipient (read-only in V1):{" "}
                                <strong className="font-mono text-slate-800 dark:text-gray-200">
                                    {ownerEmail || "No email on file"}
                                </strong>
                            </span>

                            {ownerEmail && isVerified ? (
                                <span className="inline-flex items-center gap-1 rounded-full bg-emerald-50 px-2 py-0.5 text-[11px] font-semibold text-emerald-700 dark:bg-emerald-950/60 dark:text-emerald-400">
                                    <CheckCircle2 size={11} aria-hidden="true" />
                                    <span>Verified</span>
                                </span>
                            ) : (
                                <span className="inline-flex items-center gap-1 rounded-full bg-amber-50 px-2 py-0.5 text-[11px] font-semibold text-amber-800 dark:bg-amber-950/60 dark:text-amber-300">
                                    <AlertTriangle size={11} aria-hidden="true" />
                                    <span>Unverified</span>
                                </span>
                            )}
                        </div>

                        {(!ownerEmail || !isVerified) && (
                            <div className="flex items-start gap-2 rounded-lg border border-amber-200 bg-amber-50/80 p-2.5 text-[11px] leading-4 text-amber-800 dark:border-amber-800/50 dark:bg-amber-950/30 dark:text-amber-300">
                                <AlertTriangle size={14} className="mt-0.5 shrink-0" aria-hidden="true" />
                                <span>
                                    Email delivery requires an eligible, verified email address on the project owner&apos;s account. Unverified recipients will be skipped during delivery.
                                </span>
                            </div>
                        )}
                    </div>
                </ChannelToggle>

                {/* Webhook Notifications */}
                <ChannelToggle
                    id="channel-webhook"
                    label="Webhook Notifications"
                    description="Send signed JSON payloads over HTTPS to your external incident automation or chat bridge."
                    icon={Webhook}
                    checked={data.webhook_enabled}
                    onChange={(val) => setData("webhook_enabled", val)}
                    disabled={processing}
                    error={errors.webhook_enabled}
                />
            </div>
        </div>
    );
}
