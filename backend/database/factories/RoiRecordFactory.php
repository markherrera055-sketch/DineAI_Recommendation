<?php

namespace Database\Factories;

use App\Models\Restaurant;
use App\Models\RoiRecord;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RoiRecord>
 */
class RoiRecordFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $start = fake()->dateTimeBetween('-6 months', '-1 month');

        return [
            'restaurant_id' => Restaurant::factory(),
            'title' => fake()->words(3, true).' campaign',
            'period_start' => $start,
            'period_end' => (clone $start)->modify('+30 days'),
            'campaign_cost' => 2000,
            'attributed_benefit' => 8400,
            'notes' => null,
        ];
    }
}
