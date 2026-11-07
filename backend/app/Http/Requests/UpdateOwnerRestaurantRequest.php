<?php

namespace App\Http\Requests;

use App\Enums\Municipality;
use App\Models\Restaurant;
use App\Rules\ContactNumber;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateOwnerRestaurantRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * Access is limited to approved owners by the `role` and `approved` route middleware,
     * and the controller only ever touches the signed-in owner's restaurant.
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
        $bounds = Restaurant::DISTRICT_BOUNDS;

        return [
            'name' => ['required', 'string', 'max:150'],
            'cuisine' => ['nullable', 'string', 'max:100'],
            'description' => ['required', 'string', 'max:2000'],
            'municipality' => ['required', Rule::in(Municipality::secondDistrictValues())],
            'address' => ['required', 'string', 'max:255'],
            'contact_number' => ['required', 'string', new ContactNumber],
            // A map pin is optional, but both halves are needed and it must sit inside the district.
            'latitude' => ['nullable', 'required_with:longitude', 'numeric', "between:{$bounds['south']},{$bounds['north']}"],
            'longitude' => ['nullable', 'required_with:latitude', 'numeric', "between:{$bounds['west']},{$bounds['east']}"],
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
            'latitude.between' => 'This latitude is outside Oriental Mindoro’s 2nd District. Check that latitude and longitude aren’t swapped.',
            'longitude.between' => 'This longitude is outside Oriental Mindoro’s 2nd District. Check that latitude and longitude aren’t swapped.',
        ];
    }
}
