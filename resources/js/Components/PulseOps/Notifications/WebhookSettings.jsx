import { ShieldCheck, Info, Lock } from "lucide-react";

export default function WebhookSettings({
    data,
    setData,
    errors,
    processing,
    hasWebhookSecret,
    webhookConfigRevision,
}) {
    return (
        <div className="space-y-4 rounded-xl border border-slate-200 bg-slate-50/50 p-4 sm:p-5 dark:border-gray-700 dark:bg-gray-900/40">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h4 className="text-sm font-bold text-slate-900 dark:text-gray-100">
                        Webhook Endpoint &amp; Signing Secret
                    </h4>
                    <p className="mt-0.5 text-xs text-slate-500 dark:text-gray-400">
                        Configure an HTTPS endpoint and HMAC signing secret.
                    </p>
                </div>

                {hasWebhookSecret ? (
                    <span className="inline-flex items-center gap-1.5 rounded-full border border-emerald-200 bg-emerald-50 px-2.5 py-0.5 text-xs font-semibold text-emerald-700 dark:border-emerald-800/60 dark:bg-emerald-950/40 dark:text-emerald-400">
                        <ShieldCheck size={13} aria-hidden="true" />
                        <span>Secret Configured</span>
                    </span>
                ) : (
                    <span className="inline-flex items-center gap-1.5 rounded-full border border-slate-200 bg-slate-100 px-2.5 py-0.5 text-xs font-medium text-slate-600 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-400">
                        <Lock size={12} aria-hidden="true" />
                        <span>No Secret Configured</span>
                    </span>
                )}
            </div>

            <div className="space-y-4">
                {/* Webhook URL */}
                <div>
                    <label
                        htmlFor="webhook-url"
                        className="mb-1.5 block text-xs font-semibold uppercase tracking-wider text-slate-700 dark:text-gray-300"
                    >
                        Webhook URL {data.webhook_enabled && <span className="text-red-500">*</span>}
                    </label>
                    <input
                        id="webhook-url"
                        type="url"
                        maxLength={2048}
                        value={data.webhook_url}
                        onChange={(e) => setData("webhook_url", e.target.value)}
                        disabled={processing}
                        placeholder="https://hooks.example.com/pulseops"
                        aria-invalid={Boolean(errors.webhook_url)}
                        aria-describedby={errors.webhook_url ? "webhook-url-error" : undefined}
                        className={`w-full rounded-xl border px-3.5 py-2.5 font-mono text-sm outline-none transition focus:ring-2 disabled:bg-slate-100 dark:bg-gray-900 dark:text-gray-100 dark:disabled:bg-gray-800 ${
                            errors.webhook_url
                                ? "border-red-500 focus:border-red-500 focus:ring-red-200 dark:border-red-500 dark:focus:ring-red-950"
                                : "border-slate-300 focus:border-blue-500 focus:ring-blue-100 dark:border-gray-600 dark:focus:border-blue-500 dark:focus:ring-blue-950"
                        }`}
                    />
                    {errors.webhook_url && (
                        <p id="webhook-url-error" role="alert" className="mt-1.5 text-xs font-medium text-red-600 dark:text-red-400">
                            {errors.webhook_url}
                        </p>
                    )}
                </div>

                {/* Webhook Secret */}
                <div>
                    <label
                        htmlFor="webhook-secret"
                        className="mb-1.5 block text-xs font-semibold uppercase tracking-wider text-slate-700 dark:text-gray-300"
                    >
                        Webhook Signing Secret{" "}
                        {data.webhook_enabled && !hasWebhookSecret && <span className="text-red-500">*</span>}
                    </label>
                    <input
                        id="webhook-secret"
                        type="password"
                        autoComplete="new-password"
                        maxLength={255}
                        value={data.webhook_secret}
                        onChange={(e) => setData("webhook_secret", e.target.value)}
                        disabled={processing}
                        placeholder={
                            hasWebhookSecret
                                ? "Leave blank to keep existing secret, or enter a new secret (min 16 chars)"
                                : "Enter a signing secret (minimum 16 characters)"
                        }
                        aria-invalid={Boolean(errors.webhook_secret)}
                        aria-describedby={errors.webhook_secret ? "webhook-secret-error" : undefined}
                        className={`w-full rounded-xl border px-3.5 py-2.5 font-mono text-sm outline-none transition focus:ring-2 disabled:bg-slate-100 dark:bg-gray-900 dark:text-gray-100 dark:disabled:bg-gray-800 ${
                            errors.webhook_secret
                                ? "border-red-500 focus:border-red-500 focus:ring-red-200 dark:border-red-500 dark:focus:ring-red-950"
                                : "border-slate-300 focus:border-blue-500 focus:ring-blue-100 dark:border-gray-600 dark:focus:border-blue-500 dark:focus:ring-blue-950"
                        }`}
                    />
                    {errors.webhook_secret && (
                        <p id="webhook-secret-error" role="alert" className="mt-1.5 text-xs font-medium text-red-600 dark:text-red-400">
                            {errors.webhook_secret}
                        </p>
                    )}
                </div>
            </div>

            {/* Security & Revision Notice */}
            <div className="flex items-start gap-2.5 rounded-xl border border-blue-200 bg-blue-50/70 p-3 text-xs leading-5 text-blue-900 dark:border-blue-800/50 dark:bg-blue-950/30 dark:text-blue-300">
                <Info size={15} className="mt-0.5 shrink-0 text-blue-600 dark:text-blue-400" aria-hidden="true" />
                <div className="space-y-1">
                    <p>
                        Webhooks require a public <strong>HTTPS</strong> endpoint (private/localhost addresses are rejected).
                    </p>
                    <p>
                        Changing the URL or signing secret increments the configuration revision (current: <strong className="font-mono">v{Number(webhookConfigRevision) || 1}</strong>) and invalidates any deliveries queued under the previous configuration.
                    </p>
                </div>
            </div>
        </div>
    );
}
