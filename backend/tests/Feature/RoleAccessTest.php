<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('customers can open customer screens', function (string $uri) {
    $this->actingAs(User::factory()->create())
        ->getJson($uri)
        ->assertOk()
        ->assertJsonPath('is_sample', true);
})->with([
    '/api/customer/discover',
    '/api/customer/chatbot',
    '/api/customer/restaurants/1',
]);

test('customers cannot open restaurant owner screens', function (string $uri) {
    $this->actingAs(User::factory()->create())
        ->getJson($uri)
        ->assertForbidden();
})->with([
    '/api/owner/dashboard',
    '/api/owner/insights',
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

test('restaurant owners cannot open customer screens', function (string $uri) {
    $this->actingAs(User::factory()->restaurantOwner()->create())
        ->getJson($uri)
        ->assertForbidden();
})->with([
    '/api/customer/discover',
    '/api/customer/chatbot',
    '/api/customer/restaurants/1',
]);

test('an unknown sample restaurant returns not found', function () {
    $this->actingAs(User::factory()->create())
        ->getJson('/api/customer/restaurants/999')
        ->assertNotFound();
});
