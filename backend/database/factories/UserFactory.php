<?php

namespace Database\Factories;

use App\Enums\AccountStatus;
use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'role' => UserRole::Customer,
            'status' => AccountStatus::Approved,
            'remember_token' => Str::random(10),
        ];
    }

    /**
     * A restaurant owner. Approved by default so owner screens can be tested;
     * chain ->pending(), ->rejected() or ->suspended() for the other statuses.
     */
    public function restaurantOwner(): static
    {
        return $this->state(fn (array $attributes) => [
            'role' => UserRole::RestaurantOwner,
            'contact_number' => '09171234567',
        ]);
    }

    public function admin(): static
    {
        return $this->state(fn (array $attributes) => [
            'role' => UserRole::Admin,
        ]);
    }

    public function pending(): static
    {
        return $this->state(fn (array $attributes) => ['status' => AccountStatus::Pending]);
    }

    public function rejected(): static
    {
        return $this->state(fn (array $attributes) => ['status' => AccountStatus::Rejected]);
    }

    public function suspended(): static
    {
        return $this->state(fn (array $attributes) => ['status' => AccountStatus::Suspended]);
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }
}
