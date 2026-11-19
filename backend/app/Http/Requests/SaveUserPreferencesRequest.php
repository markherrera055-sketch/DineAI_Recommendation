<?php

namespace App\Http\Requests;

use App\Enums\BudgetRange;
use App\Enums\FoodAttribute;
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
     * Accept the older single-choice fields too (`budget_range`, `preferred_location`), as
     * one-item lists, so clients built before multiple selection keep working.
     */
    protected function prepareForValidation(): void
    {
        if (! $this->has('budget_ranges') && $this->filled('budget_range')) {
            $this->merge(['budget_ranges' => [$this->input('budget_range')]]);
        }

        if (! $this->has('preferred_locations') && $this->has('preferred_location')) {
            $this->merge(['preferred_locations' => $this->filled('preferred_location') ? [$this->input('preferred_location')] : []]);
        }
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
            'budget_ranges' => ['required', 'array', 'min:1'],
            'budget_ranges.*' => ['required', 'string', 'distinct', Rule::enum(BudgetRange::class)],
            // Optional: no municipality means "anywhere in the 2nd District".
            'preferred_locations' => ['nullable', 'array'],
            'preferred_locations.*' => ['required', 'string', 'distinct', Rule::in(Municipality::secondDistrictValues())],
            'food_attributes' => ['nullable', 'array'],
            'food_attributes.*' => ['string', 'distinct', Rule::in(FoodAttribute::values())],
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
            'budget_ranges.required' => 'Please select at least one food budget.',
            'budget_ranges.min' => 'Please select at least one food budget.',
            'budget_ranges.*.enum' => 'Please select from the listed budget ranges.',
            'preferred_locations.*.in' => 'Please select from the 2nd District municipalities.',
            'food_attributes.*.in' => 'One of the selected dish preferences is not available.',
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
            'budget_ranges' => 'budget',
            'budget_ranges.*' => 'budget',
            'preferred_locations' => 'preferred municipalities',
            'preferred_locations.*' => 'preferred municipality',
            'food_attributes' => 'dish preferences',
        ];
    }
}
