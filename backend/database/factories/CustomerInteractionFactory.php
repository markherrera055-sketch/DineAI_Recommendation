<?php

namespace Database\Factories;

use App\Enums\InteractionSource;
use App\Enums\InteractionType;
use App\Models\CustomerInteraction;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CustomerInteraction>
 */
class CustomerInteractionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'restaurant_id' => Restaurant::factory(),
            'menu_item_id' => null,
            'type' => InteractionType::RestaurantView,
            'source' => fake()->randomElement(InteractionSource::cases()),
        ];
    }
}
