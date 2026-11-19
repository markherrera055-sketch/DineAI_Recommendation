<?php

namespace App\Http\Requests;

use App\Enums\TokenAbility;
use App\Services\LoginThrottle;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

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
            // Least privilege: ask only for what the client needs. Omitted = every ability of the role.
            'abilities' => ['sometimes', 'array', 'min:1'],
            'abilities.*' => ['string', 'distinct', Rule::enum(TokenAbility::class)],
            'expires_in_days' => ['sometimes', 'integer', 'min:1', 'max:'.self::maxLifetimeDays()],
        ];
    }

    /**
     * Get custom messages for validator errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'abilities.*.enum' => 'Unknown ability. See App\Enums\TokenAbility for the list.',
        ];
    }

    /**
     * The abilities the client asked for, or null when it didn't ask (meaning: all of its role's).
     *
     * @return list<TokenAbility>|null
     */
    public function requestedAbilities(): ?array
    {
        if (! $this->has('abilities')) {
            return null;
        }

        return array_map(fn (string $ability) => TokenAbility::from($ability), $this->validated('abilities'));
    }

    public function lifetimeDays(): int
    {
        return (int) ($this->validated('expires_in_days') ?? self::maxLifetimeDays());
    }

    private static function maxLifetimeDays(): int
    {
        return max(1, (int) config('dineai.api_tokens.max_lifetime_days'));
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
            'abilities' => ['description' => 'Optional. Only these abilities (each must belong to the account\'s role). Omit for every ability of the role.', 'example' => ['catalog:read', 'restaurants:read']],
            'expires_in_days' => ['description' => 'Optional. Days until the token expires; at most the configured maximum (30 by default), which is also the default.', 'example' => 7],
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
