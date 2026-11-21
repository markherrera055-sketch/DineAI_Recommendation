<?php

namespace Database\Factories;

use App\Enums\BehaviorDimension;
use App\Models\User;
use App\Models\UserBehaviorScore;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test fixtures only: learned scores in production come from real interactions.
 *
 * @extends Factory<UserBehaviorScore>
 */
class UserBehaviorScoreFactory extends Factory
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
            'dimension' => BehaviorDimension::Municipality,
            'subject_key' => 'gloria',
            'score' => 2.0,
            'positive_events' => 1,
            'negative_events' => 0,
            'last_event_at' => now(),
            'scored_at' => now(),
        ];
    }
}
