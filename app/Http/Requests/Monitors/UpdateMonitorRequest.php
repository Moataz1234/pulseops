<?php

namespace App\Http\Requests\Monitors;

use App\Services\Monitoring\MonitorUrlValidator;
use Illuminate\Foundation\Http\FormRequest;
use InvalidArgumentException;

class UpdateMonitorRequest extends FormRequest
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
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'url' => ['sometimes', 'required', 'string', 'max:2048'],
            'method' => ['sometimes', 'required', 'string', 'in:GET,HEAD'],
            'interval_minutes' => ['sometimes', 'required', 'integer', 'min:1', 'max:1440'],
            'timeout_seconds' => ['sometimes', 'required', 'integer', 'min:1', 'max:60'],
        ];
    }

    /**
     * Get the validated data from the request.
     *
     * @param  array|int|string|null  $key
     * @param  mixed  $default
     * @return mixed
     */
    public function validated($key = null, $default = null)
    {
        $validated = parent::validated($key, $default);

        if (is_array($validated) && isset($validated['url'])) {
            $validated['url'] = app(MonitorUrlValidator::class)->validateAndNormalize($validated['url']);
        }

        return $validated;
    }

    /**
     * Configure the validator instance with custom URL safety validation.
     */
    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            if ($this->has('url')) {
                $rawUrl = $this->input('url');
                if (is_string($rawUrl) && ! empty($rawUrl)) {
                    try {
                        app(MonitorUrlValidator::class)->validateAndNormalize($rawUrl);
                    } catch (InvalidArgumentException $e) {
                        $validator->errors()->add('url', $e->getMessage());
                    }
                }
            }
        });
    }
}
