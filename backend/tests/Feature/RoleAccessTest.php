<?php

use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('customers can open customer screens, which return database records', function (string $uri, string $path) {
    Restaurant::factory()->create(['id' => 1]);

    $this->actingAs(User::factory()->create())
        ->getJson($uri)
        ->assertOk()
        ->assertJsonMissingPath('is_sample')
        ->assertJsonStructure([$path]);
})->with([
    ['/api/customer/discover', 'recommendations'],
    ['/api/customer/chatbot', 'data'],
    ['/api/customer/restaurants', 'data'],
    ['/api/customer/restaurants/1', 'restaurant'],
    ['/api/customer/favorites', 'data'],
]);

test('customers cannot open restaurant owner or administrator screens', function (string $uri) {
    $this->actingAs(User::factory()->create())
        ->getJson($uri)
        ->assertForbidden();
})->with([
    '/api/owner/dashboard',
    '/api/owner/insights',
    '/api/owner/restaurant',
    '/api/admin/dashboard',
    '/api/admin/restaurants',
    '/api/admin/menu-items',
    '/api/admin/analytics/summary',
    '/api/admin/analytics/top-restaurants',
]);

test('restaurant owners can open their dashboard', function () {
    $owner = User::factory()->restaurantOwner()->create();
    Restaurant::factory()->ownedBy($owner)->create(['name' => 'Owner Grill']);

    $this->actingAs($owner)
        ->getJson('/api/owner/dashboard')
        ->assertOk()
        ->assertJsonMissingPath('is_sample')
        ->assertJsonPath('data.restaurant.name', 'Owner Grill')
        ->assertJsonPath('data.menu.total', 0);

    $this->actingAs($owner)->getJson('/api/owner/insights')->assertOk()->assertJsonStructure(['data' => ['local_category_demand', 'rating_trend']]);
});

test('restaurant owners cannot open customer or administrator screens', function (string $uri) {
    $this->actingAs(User::factory()->restaurantOwner()->create())
        ->getJson($uri)
        ->assertForbidden();
})->with([
    '/api/customer/discover',
    '/api/customer/chatbot',
    '/api/customer/restaurants',
    '/api/customer/restaurants/1',
    '/api/admin/dashboard',
    '/api/admin/restaurants',
]);

test('an unknown restaurant returns not found instead of sample data', function () {
    $this->actingAs(User::factory()->create())
        ->getJson('/api/customer/restaurants/999')
        ->assertNotFound();
});
