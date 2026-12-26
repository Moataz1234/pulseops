<?php

namespace App\Http\Requests\Incidents;

use Illuminate\Foundation\Http\FormRequest;

class IndexIncidentsRequest extends FormRequest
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
            'search' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', 'string', 'in:all,open,acknowledged,resolved'],
            'severity' => ['nullable', 'string', 'in:all,warning,critical'],
            'source_type' => ['nullable', 'string', 'in:all,monitor,error_issue'],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
