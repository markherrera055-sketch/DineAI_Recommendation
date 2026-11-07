<?php

namespace App\Http\Requests;

use App\Support\RestaurantRules;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A dish saved by a restaurant owner. Which restaurant it belongs to is never taken
 * from the request: it is always the signed-in owner's restaurant.
 */
class MenuItemRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * Ownership of an existing dish is checked in the controller with MenuItemPolicy.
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
        return RestaurantRules::menuItem();
    }

    /**
     * Get custom messages for validator errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return RestaurantRules::menuItemMessages();
    }
}
