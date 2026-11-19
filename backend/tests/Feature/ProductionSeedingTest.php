<?php

use App\Enums\UserRole;
use App\Models\FoodCategory;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\FoodCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['dineai.initial_admin' => ['name' => 'Ops', 'email' => 'ops@dineai.test', 'password' => 'Kalamansi!Breeze42']]);
});

test('production seeding creates only the food categories and the administrator', function (string $environment) {
    app()->detectEnvironment(fn () => $environment);

    // The same command a deployment runs (production asks for confirmation without --force).
    $this->artisan('db:seed', ['--class' => DatabaseSeeder::class, '--force' => true])->assertSuccessful();

    expect(User::where('email', 'test@example.com')->exists())->toBeFalse()
        ->and(User::count())->toBe(1)
        ->and(User::first()->role)->toBe(UserRole::Admin)
        ->and(FoodCategory::count())->toBe(count(FoodCategorySeeder::CATEGORIES));
})->with(['production', 'staging']);

test('development seeding still creates the demo customer', function () {
    app()->detectEnvironment(fn () => 'local');

    $this->seed(DatabaseSeeder::class);
    $this->seed(DatabaseSeeder::class);

    expect(User::where('email', 'test@example.com')->count())->toBe(1)
        ->and(User::where('role', UserRole::Admin)->count())->toBe(1);
});
