<?php

namespace App\Http\Requests\Dashboard;

use Illuminate\Foundation\Http\FormRequest;

class DashboardFilterRequest extends FormRequest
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
            'project_id' => ['nullable', 'string', 'max:36'],
            'range' => ['nullable', 'string', 'in:24h,7d,30d'],
        ];
    }

    /**
     * Normalized project filter ('all' or specific project ID string).
     */
    public function projectFilter(): string
    {
        $raw = trim((string) ($this->validated('project_id') ?? ''));

        return $raw === '' ? 'all' : $raw;
    }

    /**
     * Normalized date range filter ('24h', '7d', or '30d').
     */
    public function rangeFilter(): string
    {
        return (string) ($this->validated('range') ?? '24h');
    }
}
