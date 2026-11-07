<?php

namespace Database\Factories;

use App\Enums\Municipality;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A DineAI-managed listing by default (no owner), so it is visible to customers.
 * Chain ->ownedBy($owner) for an owner's restaurant.
 *
 * @extends Factory<Restaurant>
 */
class RestaurantFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->company(),
            'cuisine' => 'Filipino',
            'description' => fake()->sentence(),
            'municipality' => fake()->randomElement(Municipality::secondDistrict()),
            'address' => fake()->streetAddress(),
            'contact_number' => '09171234567',
            'latitude' => null,
            'longitude' => null,
        ];
    }

    public function ownedBy(User $owner): static
    {
        return $this->state(fn (array $attributes) => ['owner_id' => $owner->id]);
    }
}
