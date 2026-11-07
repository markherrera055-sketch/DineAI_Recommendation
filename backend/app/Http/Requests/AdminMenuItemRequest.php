<?php

namespace App\Http\Requests;

use App\Support\RestaurantRules;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A dish saved by an administrator, who chooses (or changes) its restaurant.
 */
class AdminMenuItemRequest extends FormRequest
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
            ...RestaurantRules::menuItem(),
            // Archived restaurants can't receive dishes.
            'restaurant_id' => ['required', 'integer', Rule::exists('restaurants', 'id')->whereNull('deleted_at')],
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
            ...RestaurantRules::menuItemMessages(),
            'restaurant_id.required' => 'Please choose the restaurant this dish belongs to.',
            'restaurant_id.exists' => 'Please choose an existing (not archived) restaurant.',
        ];
    }
}
