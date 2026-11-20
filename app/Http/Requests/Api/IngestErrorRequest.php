<?php

namespace App\Http\Requests\Api;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Symfony\Component\HttpFoundation\Response;

class IngestErrorRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true; // Authenticated via API key in controller
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'exception' => ['required', 'array'],
            'exception.class' => ['required', 'string', 'max:255'],
            'exception.message' => ['required', 'string', 'max:5000'],
            'exception.file' => ['nullable', 'string', 'max:500'],
            'exception.line' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'exception.stack_trace' => ['nullable', 'array', 'max:200'],
            'environment' => ['nullable', 'string', 'max:50'],
            'request' => ['nullable', 'array'],
            'user' => ['nullable', 'array'],
            'occurred_at' => ['nullable', 'date'],
        ];
    }

    /**
     * Handle a failed validation attempt with a clean JSON 422 response.
     */
    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(
            response()->json([
                'message' => 'Validation error',
                'errors' => $validator->errors(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY)
        );
    }
}
