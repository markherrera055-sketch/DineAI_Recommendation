<?php

namespace App\Http\Requests;

use App\Services\LoginThrottle;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class LoginRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
            'remember' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * Normalize input before validation runs. The same normalization keys the per-email
     * login lockout, so "User@Example.com " and "user@example.com" share one counter.
     */
    protected function prepareForValidation(): void
    {
        $this->merge([
            'email' => LoginThrottle::normalizeEmail((string) $this->input('email')),
        ]);
    }
}
