<?php

namespace App\Http\Requests;

use App\Enums\BudgetRange;
use App\Enums\Municipality;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Optional Explore Map filters. Every filter is a temporary view setting and never
 * touches the customer's saved preferences.
 */
class RestaurantMapRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * Access is limited to signed-in users by the `auth:sanctum` route middleware.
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
            'municipality' => ['nullable', Rule::in(Municipality::secondDistrictValues())],
            'category' => ['nullable', 'string', Rule::exists('food_categories', 'slug')],
            'budget' => ['nullable', Rule::enum(BudgetRange::class)],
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
            'municipality.in' => 'Please choose one of the 2nd District municipalities.',
            'category.exists' => 'Please choose one of the listed food categories.',
            'budget.enum' => 'Please choose one of the listed budget ranges.',
        ];
    }
}
