<?php

namespace App\Http\Requests;

use App\Enums\BudgetRange;
use App\Enums\Municipality;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveUserPreferencesRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * Access is limited to customers by the `role:customer` route middleware.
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
            'categories' => ['required', 'array', 'min:1'],
            'categories.*' => ['required', 'integer', 'distinct', Rule::exists('food_categories', 'id')],
            'budget_range' => ['required', Rule::enum(BudgetRange::class)],
            'preferred_location' => ['required', Rule::enum(Municipality::class)],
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
            'categories.required' => 'Please select at least one food category.',
            'categories.min' => 'Please select at least one food category.',
            'categories.*.exists' => 'One of the selected food categories is no longer available.',
            'budget_range.required' => 'Please select your usual food budget.',
            'budget_range.enum' => 'Please select one of the listed budget ranges.',
            'preferred_location.required' => 'Please select your preferred municipality.',
            'preferred_location.enum' => 'Please select one of the listed municipalities.',
        ];
    }

    /**
     * Get custom attribute names for validator errors.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'categories' => 'food categories',
            'categories.*' => 'food category',
            'budget_range' => 'budget',
            'preferred_location' => 'preferred municipality',
        ];
    }
}
