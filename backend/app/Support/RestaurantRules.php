<?php

namespace App\Support;

use App\Enums\FoodAttribute;
use App\Enums\Municipality;
use App\Models\Restaurant;
use App\Rules\ContactNumber;
use Illuminate\Validation\Rule;

/**
 * Validation shared by the owner and administrator restaurant and menu forms, so both
 * sides accept exactly the same data.
 */
class RestaurantRules
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public static function profile(bool $detailsRequired = true): array
    {
        $bounds = Restaurant::DISTRICT_BOUNDS;
        $detail = $detailsRequired ? 'required' : 'nullable';

        return [
            'name' => ['required', 'string', 'max:150'],
            'cuisine' => ['nullable', 'string', 'max:100'],
            'description' => [$detail, 'string', 'max:2000'],
            'municipality' => ['required', Rule::in(Municipality::secondDistrictValues())],
            'address' => [$detail, 'string', 'max:255'],
            'contact_number' => [$detail, 'string', new ContactNumber],
            'email' => ['nullable', 'string', 'email', 'max:255'],
            // A map pin is optional, but both halves are needed and it must sit inside the district.
            'latitude' => ['nullable', 'required_with:longitude', 'numeric', "between:{$bounds['south']},{$bounds['north']}"],
            'longitude' => ['nullable', 'required_with:latitude', 'numeric', "between:{$bounds['west']},{$bounds['east']}"],
            ...OpeningHours::rules(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function profileMessages(): array
    {
        return [
            'municipality.in' => 'Please choose one of the 2nd District municipalities.',
            'latitude.between' => 'This latitude is outside Oriental Mindoro’s 2nd District. Check that latitude and longitude aren’t swapped.',
            'longitude.between' => 'This longitude is outside Oriental Mindoro’s 2nd District. Check that latitude and longitude aren’t swapped.',
            'opening_hours.*.open.regex' => 'Use a 24-hour time such as 08:00.',
            'opening_hours.*.close.regex' => 'Use a 24-hour time such as 20:00.',
            'opening_hours.*.open.required_if' => 'Enter an opening time or mark the day as closed.',
            'opening_hours.*.close.required_if' => 'Enter a closing time or mark the day as closed.',
            'opening_hours.*.close.different' => 'The closing time must differ from the opening time.',
        ];
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function menuItem(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:1000'],
            'price' => ['required', 'numeric', 'min:0', 'max:99999.99', 'decimal:0,2'],
            'is_available' => ['required', 'boolean'],
            'food_category_id' => ['nullable', 'integer', Rule::exists('food_categories', 'id')],
            'food_attributes' => ['nullable', 'array'],
            'food_attributes.*' => ['string', 'distinct', Rule::in(FoodAttribute::values())],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function menuItemMessages(): array
    {
        return [
            'food_category_id.exists' => 'Please choose one of the listed food categories.',
            'food_attributes.*.in' => 'Please choose from the listed dish attributes.',
        ];
    }

    /**
     * Rules for an uploaded restaurant or dish photo.
     *
     * @return array<string, array<int, string>>
     */
    public static function image(): array
    {
        return [
            'image' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048', 'dimensions:max_width=5000,max_height=5000'],
        ];
    }

    /**
     * Profile input ready to save: opening hours normalized, blank optional strings as null.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    public static function profileAttributes(array $validated): array
    {
        $attributes = collect($validated)
            ->only(['name', 'cuisine', 'description', 'municipality', 'address', 'contact_number', 'email', 'latitude', 'longitude'])
            ->all();

        if (array_key_exists('opening_hours', $validated)) {
            $attributes['opening_hours'] = OpeningHours::normalize($validated['opening_hours']);
        }

        return $attributes;
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    public static function menuItemAttributes(array $validated): array
    {
        $attributes = collect($validated)->only(['name', 'description', 'price', 'is_available', 'food_category_id'])->all();

        if (array_key_exists('food_attributes', $validated)) {
            $attributes['food_attributes'] = array_values($validated['food_attributes'] ?? []) ?: null;
        }

        return $attributes;
    }
}
