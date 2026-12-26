<?php

namespace App\Http\Requests\Notifications;

use Illuminate\Foundation\Http\FormRequest;

class ShowNotificationSettingsRequest extends FormRequest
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
            'channel' => ['nullable', 'string', 'in:all,in_app,email,webhook'],
            'status' => ['nullable', 'string', 'in:all,pending,processing,sent,failed,skipped'],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
