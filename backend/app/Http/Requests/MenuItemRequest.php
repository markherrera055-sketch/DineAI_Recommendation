<?php

namespace App\Http\Requests;

use App\Support\RestaurantRules;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * A dish saved by a restaurant owner. Which restaurant it belongs to is never taken
 * from the request: it is always the signed-in owner's restaurant.
 *
 * POST and PUT send the whole dish. PATCH is a partial update: every field is optional,
 * only the fields sent are validated and changed, and at least one must be sent.
 */
class MenuItemRequest extends FormRequest
{
    private const FIELDS = ['name', 'description', 'price', 'is_available', 'food_category_id', 'food_attributes'];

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
        $rules = RestaurantRules::menuItem();

        if (! $this->isPartialUpdate()) {
            return $rules;
        }

        return collect($rules)
            ->map(fn (array $fieldRules, string $field) => str_contains($field, '.') ? $fieldRules : ['sometimes', ...$fieldRules])
            ->all();
    }

    /**
     * Get the "after" validation callables for the request.
     *
     * @return array<int, Closure(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($this->isPartialUpdate() && ! $this->hasAny(self::FIELDS)) {
                    $validator->errors()->add('fields', 'Send at least one field to change: '.implode(', ', self::FIELDS).'.');
                }
            },
        ];
    }

    private function isPartialUpdate(): bool
    {
        return $this->isMethod('PATCH');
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
