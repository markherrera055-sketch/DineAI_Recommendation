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
    ['/api/customer/restaurants', 'data'],
    ['/api/customer/restaurants/1', 'restaurant'],
    ['/api/customer/favorites', 'data'],
]);

test('customers can open the screens that still return sample data', function (string $uri) {
    $this->actingAs(User::factory()->create())
        ->getJson($uri)
        ->assertOk()
        ->assertJsonPath('is_sample', true);
})->with([
    '/api/customer/chatbot',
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
]);

test('restaurant owners can open restaurant owner screens', function (string $uri) {
    $this->actingAs(User::factory()->restaurantOwner()->create())
        ->getJson($uri)
        ->assertOk()
        ->assertJsonPath('is_sample', true);
})->with([
    '/api/owner/dashboard',
    '/api/owner/insights',
]);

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
