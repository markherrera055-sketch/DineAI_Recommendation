<?php

namespace App\Http\Requests;

use App\Services\LoginThrottle;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Credentials for issuing a personal API token (Authorization: Bearer) to a client that
 * can't use the SPA's session cookie, such as a script or a mobile app.
 */
class IssueTokenRequest extends FormRequest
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
            'device_name' => ['required', 'string', 'max:100'],
        ];
    }

    /**
     * Describes the body parameters for the API documentation.
     *
     * @return array<string, array{description: string, example: mixed}>
     */
    public function bodyParameters(): array
    {
        return [
            'email' => ['description' => 'The account email address.', 'example' => 'customer@example.com'],
            'password' => ['description' => 'The account password.', 'example' => 'Tamaraw#Trail2026'],
            'device_name' => ['description' => 'A name for the token, so it can be recognised in the token list.', 'example' => 'Reporting script'],
        ];
    }

    /**
     * Uses the same normalization as the login form, so both share one lockout counter per email.
     */
    protected function prepareForValidation(): void
    {
        $this->merge([
            'email' => LoginThrottle::normalizeEmail((string) $this->input('email')),
        ]);
    }
}
