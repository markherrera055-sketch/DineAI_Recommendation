<?php

use App\Models\Restaurant;
use App\Models\User;
use Database\Seeders\FoodCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

test('every endpoint is served under /api/v1 with a versioned route name', function () {
    $unversioned = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => str_starts_with($route->uri(), 'api/') && ! str_starts_with($route->uri(), 'api/v1/'));

    expect($unversioned)->not->toBeEmpty();

    foreach ($unversioned as $route) {
        $versioned = Route::getRoutes()->getByName('v1.'.$route->getName());

        expect($versioned)->not->toBeNull("{$route->getName()} has no v1 route")
            ->and($versioned->uri())->toBe('api/v1/'.substr($route->uri(), 4))
            ->and($versioned->methods())->toBe($route->methods())
            ->and($versioned->gatherMiddleware())->toBe($route->gatherMiddleware());
    }
});

test('the unversioned /api alias and /api/v1 return the same response', function () {
    $this->seed(FoodCategorySeeder::class);
    $customer = User::factory()->create();

    $alias = $this->actingAs($customer)->getJson('/api/food-categories')->assertOk()->json();
    $v1 = $this->actingAs($customer)->getJson('/api/v1/food-categories')->assertOk()->json();

    expect($v1)->toBe($alias);
});

test('versioned routes keep the same access rules', function () {
    $customer = User::factory()->create();

    $this->getJson('/api/v1/user')->assertUnauthorized();
    $this->actingAs($customer)->getJson('/api/v1/admin/dashboard')->assertForbidden();
    $this->actingAs($customer)->getJson('/api/v1/user')->assertOk()->assertJsonPath('data.id', $customer->id);
});

test('resources that depend on the route name behave the same under v1', function () {
    $admin = User::factory()->admin()->create();
    $restaurant = Restaurant::factory()->create();

    $this->actingAs($admin)->getJson("/api/v1/admin/restaurants/{$restaurant->id}")
        ->assertOk()
        ->assertJsonStructure(['data' => ['rating']]);
});

test('unknown versions are not routed', function () {
    $this->getJson('/api/v2/user')->assertNotFound();
});
