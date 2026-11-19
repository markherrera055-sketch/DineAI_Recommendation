<?php

use App\Enums\TokenAbility;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

beforeEach(function () {
    // Production behaviour: no stack traces or exception details.
    config(['app.debug' => false]);
});

test('a missing record is a 404 that does not reveal internal class names', function (string $url, string $message) {
    $admin = User::factory()->admin()->create();

    $response = $this->actingAs($admin)->getJson($url)->assertNotFound();

    expect($response->json())->toBe(['message' => $message])
        ->and($response->getContent())->not->toContain('App\\\\Models');
})->with([
    'restaurant' => ['/api/v1/admin/restaurants/999999', 'The requested restaurant was not found.'],
    'user' => ['/api/v1/admin/users/999999', 'The requested user was not found.'],
    'unversioned alias' => ['/api/admin/restaurants/999999', 'The requested restaurant was not found.'],
]);

test('route model binding misses get the same message', function () {
    $owner = User::factory()->restaurantOwner()->create();
    Restaurant::factory()->ownedBy($owner)->create();

    $this->actingAs($owner)->deleteJson('/api/v1/owner/menu-items/999999')
        ->assertNotFound()
        ->assertExactJson(['message' => 'The requested menu item was not found.']);
});

test('custom 404 messages written by the controllers are kept', function () {
    $customer = User::factory()->create();
    $restaurant = Restaurant::factory()->create();

    $this->actingAs($customer)->deleteJson("/api/v1/customer/restaurants/{$restaurant->id}/review")
        ->assertNotFound()
        ->assertJsonPath('message', 'You have not reviewed this restaurant.');
});

test('a token missing an ability gets a 403 that says which abilities would do', function () {
    $customer = User::factory()->create();
    $token = $customer->createToken('x', [TokenAbility::CatalogRead->value])->plainTextToken;
    $restaurant = Restaurant::factory()->create();

    $this->withToken($token)->putJson("/api/v1/customer/restaurants/{$restaurant->id}/favorite")
        ->assertForbidden()
        ->assertExactJson([
            'message' => 'This API token does not have the ability needed for this request.',
            'required_abilities' => ['favorites:write'],
        ]);
});

test('other errors keep their JSON shape and status codes', function () {
    $customer = User::factory()->create();

    $this->getJson('/api/v1/user')->assertUnauthorized()->assertExactJson(['message' => 'Unauthenticated.']);
    $this->actingAs($customer)->getJson('/api/v1/admin/dashboard')->assertForbidden()->assertJsonPath('message', 'Your account type does not have access to this area.');
    $this->getJson('/api/v1/no-such-endpoint')->assertNotFound()->assertJsonStructure(['message']);
    $this->postJson('/api/v1/user')->assertMethodNotAllowed()->assertJsonStructure(['message']);
    $this->postJson('/api/v1/tokens', [])->assertUnprocessable()->assertJsonStructure(['message', 'errors' => ['email', 'password', 'device_name']]);
});

test('unexpected server errors hide their details in production', function () {
    Route::get('/api/v1/__test-crash', fn () => throw new RuntimeException('database password is hunter2'));

    $response = $this->getJson('/api/v1/__test-crash')->assertServerError();

    expect($response->json())->toBe(['message' => 'Server Error']);
});

test('pages outside the API are not forced into JSON', function () {
    $this->get('/no-such-page')->assertNotFound()->assertHeader('content-type', 'text/html; charset=utf-8');
});
