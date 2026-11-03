<?php

namespace App\Http\Requests;

use App\Enums\Municipality;
use App\Rules\ContactNumber;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * Owner account fields plus the restaurant details an administrator reviews.
 */
class RegisterRestaurantOwnerRequest extends RegisterRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'contact_number' => ['required', 'string', new ContactNumber],
            'restaurant_name' => ['required', 'string', 'max:150'],
            'restaurant_description' => ['required', 'string', 'max:2000'],
            'restaurant_address' => ['required', 'string', 'max:255'],
            'municipality' => ['required', Rule::in(Municipality::secondDistrictValues())],
            'restaurant_contact_number' => ['required', 'string', new ContactNumber],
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
            ...parent::messages(),
            'municipality.in' => 'Please choose one of the 2nd District municipalities.',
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
            ...parent::attributes(),
            'name' => "owner's full name",
            'contact_number' => 'contact number',
            'restaurant_name' => 'restaurant name',
            'restaurant_description' => 'restaurant description',
            'restaurant_address' => 'restaurant address',
            'restaurant_contact_number' => 'restaurant contact number',
        ];
    }
}
