import { useEffect } from "react";
import { useForm } from "@inertiajs/react";
import { useFormProtection } from "@/Hooks/useRealtimeReload";
import NotificationChannelSettings from "./NotificationChannelSettings";
import WebhookSettings from "./WebhookSettings";
import AlertPreferences from "./AlertPreferences";
import { Save, Loader2 } from "lucide-react";

export default function NotificationSettingsForm({
    projectId,
    settings,
    emailRecipient,
    onProtectionChange,
}) {
    const { data, setData, put, processing, errors, isDirty, clearErrors } = useForm({
        in_app_enabled: Boolean(settings?.in_app_enabled),
        email_enabled: Boolean(settings?.email_enabled),
        webhook_enabled: Boolean(settings?.webhook_enabled),
        webhook_url: settings?.webhook_url || "",
        webhook_secret: "",
        min_severity: settings?.min_severity || "warning",
        notify_on_opened: Boolean(settings?.notify_on_opened),
        notify_on_reopened: Boolean(settings?.notify_on_reopened),
        notify_on_resolved: Boolean(settings?.notify_on_resolved),
    });

    const isProtected = Boolean(isDirty || processing || data.webhook_secret.length > 0);
    useFormProtection(isProtected);

    useEffect(() => {
        onProtectionChange?.(isProtected);
        return () => onProtectionChange?.(false);
    }, [isProtected, onProtectionChange]);

    const handleSubmit = (event) => {
        event.preventDefault();
        if (processing || !projectId) return;

        const endpoint =
            typeof route === "function" && route().has?.("projects.notifications.settings.update")
                ? route("projects.notifications.settings.update", { project: projectId })
                : `/projects/${projectId}/notifications/settings`;

        put(endpoint, {
            preserveScroll: true,
            onSuccess: () => {
                clearErrors();
                setData("webhook_secret", "");
            },
        });
    };

    return (
        <form
            onSubmit={handleSubmit}
            noValidate
            className="space-y-6 rounded-2xl border border-slate-200 bg-white p-6 shadow-2xs sm:p-8 dark:border-gray-700 dark:bg-gray-800"
        >
            <NotificationChannelSettings
                data={data}
                setData={setData}
                errors={errors}
                processing={processing}
                emailRecipient={emailRecipient}
            />

            <WebhookSettings
                data={data}
                setData={setData}
                errors={errors}
                processing={processing}
                hasWebhookSecret={Boolean(settings?.has_webhook_secret)}
                webhookConfigRevision={settings?.webhook_config_revision}
            />

            <AlertPreferences
                data={data}
                setData={setData}
                errors={errors}
                processing={processing}
            />

            <div className="flex items-center justify-end border-t border-slate-100 pt-5 dark:border-gray-700">
                <button
                    type="submit"
                    disabled={processing}
                    className="inline-flex items-center gap-2 rounded-xl bg-blue-600 px-5 py-2.5 text-sm font-semibold text-white shadow-xs transition hover:bg-blue-700 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:ring-offset-2 disabled:opacity-60 dark:bg-blue-600 dark:hover:bg-blue-500 dark:focus:ring-offset-gray-800"
                >
                    {processing ? (
                        <>
                            <Loader2 size={16} className="animate-spin" />
                            <span>Saving Settings...</span>
                        </>
                    ) : (
                        <>
                            <Save size={16} aria-hidden="true" />
                            <span>Save Notification Settings</span>
                        </>
                    )}
                </button>
            </div>
        </form>
    );
}
