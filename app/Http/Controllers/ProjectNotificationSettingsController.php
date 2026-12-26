<?php

namespace App\Http\Controllers;

use App\Http\Requests\Notifications\ShowNotificationSettingsRequest;
use App\Http\Requests\Notifications\UpdateNotificationSettingsRequest;
use App\Models\NotificationDelivery;
use App\Models\Project;
use App\Models\ProjectNotificationSetting;
use App\Services\Notifications\WebhookUrlValidator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class ProjectNotificationSettingsController extends Controller
{
    /**
     * Display the project's notification settings and delivery history.
     */
    public function show(ShowNotificationSettingsRequest $request, Project $project): Response
    {
        Gate::authorize('update', $project);

        $validated = $request->validated();
        $channel = (string) ($validated['channel'] ?? 'all');
        $status = (string) ($validated['status'] ?? 'all');

        $settings = ProjectNotificationSetting::effectiveForProject($project);
        $owner = $project->user;

        $deliveriesQuery = NotificationDelivery::where('project_id', $project->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($channel !== 'all') {
            $deliveriesQuery->where('channel', $channel);
        }

        if ($status !== 'all') {
            $deliveriesQuery->where('status', $status);
        }

        $deliveries = $deliveriesQuery
            ->paginate(15)
            ->withQueryString()
            ->through(fn (NotificationDelivery $delivery) => [
                'id' => (string) $delivery->id,
                'incident_id' => (string) $delivery->incident_id,
                'event_type' => $delivery->event_type,
                'channel' => $delivery->channel,
                'status' => $delivery->status,
                'attempts' => (int) $delivery->attempts,
                'max_attempts' => (int) $delivery->max_attempts,
                'response_status' => $delivery->response_status !== null ? (int) $delivery->response_status : null,
                'error_message' => $delivery->error_message,
                'last_attempted_at' => $delivery->last_attempted_at?->toISOString(),
                'next_retry_at' => $delivery->next_retry_at?->toISOString(),
                'sent_at' => $delivery->sent_at?->toISOString(),
                'created_at' => $delivery->created_at?->toISOString(),
            ]);

        return Inertia::render('Projects/NotificationSettings', [
            'project' => [
                'id' => (string) $project->id,
                'name' => $project->name,
                'slug' => $project->slug,
            ],
            'settings' => [
                'in_app_enabled' => (bool) $settings->in_app_enabled,
                'email_enabled' => (bool) $settings->email_enabled,
                'webhook_enabled' => (bool) $settings->webhook_enabled,
                'webhook_url' => $settings->webhook_url,
                'has_webhook_secret' => is_string($settings->webhook_secret) && trim($settings->webhook_secret) !== '',
                'min_severity' => $settings->min_severity,
                'notify_on_opened' => (bool) $settings->notify_on_opened,
                'notify_on_reopened' => (bool) $settings->notify_on_reopened,
                'notify_on_resolved' => (bool) $settings->notify_on_resolved,
                'webhook_config_revision' => (int) $settings->webhook_config_revision,
            ],
            'email_recipient' => [
                'email' => $owner?->email,
                'is_verified' => $owner ? $owner->hasVerifiedEmail() : false,
            ],
            'deliveries' => $deliveries,
            'filters' => [
                'channel' => $channel,
                'status' => $status,
            ],
        ]);
    }

    /**
     * Update the project's notification settings.
     */
    public function update(
        UpdateNotificationSettingsRequest $request,
        Project $project,
        WebhookUrlValidator $urlValidator
    ): RedirectResponse {
        Gate::authorize('update', $project);

        $validated = $request->validated();

        $normalizedUrl = null;
        if (isset($validated['webhook_url']) && is_string($validated['webhook_url']) && trim($validated['webhook_url']) !== '') {
            $normalizedUrl = $urlValidator->validateAndNormalize($validated['webhook_url']);
        }

        $setting = ProjectNotificationSetting::firstOrNew(['project_id' => $project->id]);
        if (! $setting->exists) {
            $setting->fill(ProjectNotificationSetting::defaults());
            $setting->project_id = (string) $project->id;
        }

        $newSecretInput = isset($validated['webhook_secret']) && is_string($validated['webhook_secret'])
            ? trim($validated['webhook_secret'])
            : '';

        $urlChanged = $setting->webhook_url !== $normalizedUrl;
        $secretChanged = $newSecretInput !== '';

        $setting->in_app_enabled = (bool) $validated['in_app_enabled'];
        $setting->email_enabled = (bool) $validated['email_enabled'];
        $setting->webhook_enabled = (bool) $validated['webhook_enabled'];
        $setting->webhook_url = $normalizedUrl;
        $setting->min_severity = (string) $validated['min_severity'];
        $setting->notify_on_opened = (bool) $validated['notify_on_opened'];
        $setting->notify_on_reopened = (bool) $validated['notify_on_reopened'];
        $setting->notify_on_resolved = (bool) $validated['notify_on_resolved'];

        if ($secretChanged) {
            $setting->webhook_secret = $newSecretInput;
        }

        if ($setting->exists && ($urlChanged || $secretChanged)) {
            $setting->webhook_config_revision = ((int) $setting->webhook_config_revision) + 1;
        }

        $setting->save();

        return redirect()
            ->route('projects.notifications.settings', $project)
            ->with('success', 'Notification settings updated.');
    }
}
