<?php

namespace App\Http\Requests;

use App\Enums\UserRole;
use App\Support\RestaurantRules;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A restaurant created or edited by an administrator. Administrators may add listings
 * before an owner registers, so description, address and contact number are optional.
 */
class AdminRestaurantRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * Access is limited to administrators by the `role:admin` route middleware.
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
            ...RestaurantRules::profile(detailsRequired: false),
            'categories' => ['nullable', 'array'],
            'categories.*' => ['integer', 'distinct', Rule::exists('food_categories', 'id')],
            // Only on create; assigning later goes through the owner endpoint.
            'owner_id' => [
                Rule::excludeIf($this->isMethod('PUT')),
                'nullable',
                'integer',
                Rule::exists('users', 'id')->where('role', UserRole::RestaurantOwner->value),
                Rule::unique('restaurants', 'owner_id'),
            ],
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
            ...RestaurantRules::profileMessages(),
            'categories.*.exists' => 'One of the selected food categories no longer exists.',
            'owner_id.exists' => 'Please choose a registered restaurant owner.',
            'owner_id.unique' => 'This owner already has a restaurant.',
        ];
    }
}
