<?php

namespace App\Http\Requests;

use App\Enums\BudgetRange;
use App\Enums\Municipality;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Filters for browsing and searching listed restaurants. View-only: they never change
 * the customer's saved preferences.
 */
class BrowseRestaurantsRequest extends FormRequest
{
    public const SORTS = ['rating', 'name', 'newest', 'price_low'];

    /**
     * Determine if the user is authorized to make this request.
     *
     * Access is limited to approved customers by the route middleware.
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
            'search' => ['nullable', 'string', 'max:100'],
            'municipality' => ['nullable', Rule::in(Municipality::secondDistrictValues())],
            'category' => ['nullable', 'string', Rule::exists('food_categories', 'slug')],
            'budget' => ['nullable', Rule::enum(BudgetRange::class)],
            'open_now' => ['nullable', 'boolean'],
            'sort' => ['nullable', Rule::in(self::SORTS)],
            'page' => ['nullable', 'integer', 'min:1'],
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
