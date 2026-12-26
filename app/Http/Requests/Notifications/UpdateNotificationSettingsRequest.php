<?php

namespace App\Http\Requests\Notifications;

use App\Models\Project;
use App\Models\ProjectNotificationSetting;
use App\Services\Notifications\WebhookUrlValidator;
use Illuminate\Foundation\Http\FormRequest;
use InvalidArgumentException;

class UpdateNotificationSettingsRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'in_app_enabled' => ['required', 'boolean'],
            'email_enabled' => ['required', 'boolean'],
            'webhook_enabled' => ['required', 'boolean'],
            'webhook_url' => ['nullable', 'string', 'max:2048'],
            'webhook_secret' => ['nullable', 'string', 'max:255'],
            'min_severity' => ['required', 'string', 'in:warning,critical'],
            'notify_on_opened' => ['required', 'boolean'],
            'notify_on_reopened' => ['required', 'boolean'],
            'notify_on_resolved' => ['required', 'boolean'],
        ];
    }

    /**
     * Validate webhook URL safety and signing secret strength.
     */
    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $webhookEnabled = filter_var($this->input('webhook_enabled'), FILTER_VALIDATE_BOOLEAN);
            $rawUrl = $this->input('webhook_url');
            $rawSecret = $this->input('webhook_secret');

            if (is_string($rawUrl) && trim($rawUrl) !== '') {
                try {
                    app(WebhookUrlValidator::class)->validateAndNormalize($rawUrl);
                } catch (InvalidArgumentException $e) {
                    $validator->errors()->add('webhook_url', $e->getMessage());
                }
            } elseif ($webhookEnabled) {
                $validator->errors()->add('webhook_url', 'A valid HTTPS webhook URL is required when webhook delivery is enabled.');
            }

            if (is_string($rawSecret) && trim($rawSecret) !== '') {
                if (strlen(trim($rawSecret)) < 16) {
                    $validator->errors()->add('webhook_secret', 'Webhook signing secret must be at least 16 characters.');
                }
            } elseif ($webhookEnabled) {
                $project = $this->route('project');
                $hasExistingSecret = false;

                if ($project instanceof Project) {
                    $existing = ProjectNotificationSetting::where('project_id', $project->id)->first();
                    $hasExistingSecret = $existing !== null
                        && is_string($existing->webhook_secret)
                        && trim($existing->webhook_secret) !== '';
                }

                if (! $hasExistingSecret) {
                    $validator->errors()->add('webhook_secret', 'A webhook signing secret (at least 16 characters) is required when enabling webhooks.');
                }
            }
        });
    }
}
