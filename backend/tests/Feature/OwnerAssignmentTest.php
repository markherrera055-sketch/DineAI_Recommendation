<?php

use App\Models\ActivityLog;
use App\Models\MenuItem;
use App\Models\Restaurant;
use App\Models\Review;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->admin()->create();
});

/**
 * @return array<string, mixed>
 */
function ownerAccountPayload(array $overrides = []): array
{
    return array_merge([
        'name' => 'Rosa Dela Cruz',
        'email' => 'Rosa@Example.com',
        'contact_number' => '0917 555 0101',
        'password' => 'Sablayan#Coast2026',
        'password_confirmation' => 'Sablayan#Coast2026',
        'status' => 'approved',
    ], $overrides);
}

test('administrators create an owner account linked to an existing restaurant without duplicating it', function () {
    $restaurant = Restaurant::factory()->create(['name' => 'Kusina ni Rosa']);
    MenuItem::factory()->for($restaurant)->create();
    Review::factory()->for($restaurant)->create();

    $this->actingAs($this->admin)->getJson('/api/admin/restaurants/assignable')
        ->assertOk()
        ->assertJsonPath('data.0.id', $restaurant->id);

    $this->actingAs($this->admin)
        ->postJson('/api/admin/users/restaurant-owners', ownerAccountPayload(['restaurant_id' => $restaurant->id]))
        ->assertCreated()
        ->assertJsonPath('data.email', 'rosa@example.com')
        ->assertJsonPath('data.status', 'approved')
        ->assertJsonPath('data.restaurant_id', $restaurant->id)
        ->assertJsonPath('data.restaurant_name', 'Kusina ni Rosa');

    $owner = User::where('email', 'rosa@example.com')->firstOrFail();

    // Same record, now owned; its menu and reviews are untouched.
    $this->assertDatabaseCount('restaurants', 1);
    expect($restaurant->refresh()->owner_id)->toBe($owner->id)
        ->and($restaurant->menuItems()->count())->toBe(1)
        ->and($restaurant->reviews()->count())->toBe(1)
        ->and($owner->approved_by)->toBe($this->admin->id)
        ->and(ActivityLog::whereIn('action', ['owner.created', 'restaurant.owner_assigned'])->count())->toBe(2);

    // It's no longer offered for assignment.
    $this->actingAs($this->admin)->getJson('/api/admin/restaurants/assignable')->assertJsonCount(0, 'data');
});

test('the owner sees the assigned restaurant after signing in', function () {
    $restaurant = Restaurant::factory()->create(['name' => 'Kusina ni Rosa']);

    $this->actingAs($this->admin)
        ->postJson('/api/admin/users/restaurant-owners', ownerAccountPayload(['restaurant_id' => $restaurant->id]))
        ->assertCreated();
    // Forget the administrator signed in by actingAs() so the login below starts fresh.
    auth()->guard('web')->logout();
    app('auth')->forgetGuards();

    // Sanctum only starts a session for requests from the SPA's origin.
    $this->withHeader('Origin', config('app.frontend_url'))
        ->postJson('/api/login', ['email' => 'rosa@example.com', 'password' => 'Sablayan#Coast2026'])
        ->assertOk()
        ->assertJsonPath('data.restaurant.id', $restaurant->id)
        ->assertJsonPath('data.restaurant.name', 'Kusina ni Rosa');

    $this->getJson('/api/user')->assertJsonPath('data.restaurant.id', $restaurant->id);
    $this->getJson('/api/owner/dashboard')->assertOk()->assertJsonPath('data.restaurant.id', $restaurant->id);
    $this->getJson('/api/owner/restaurant')->assertOk()->assertJsonPath('data.id', $restaurant->id);
});

test('a restaurant that already has an owner cannot be assigned again', function () {
    $existingOwner = User::factory()->restaurantOwner()->create();
    $owned = Restaurant::factory()->ownedBy($existingOwner)->create();
    $archived = Restaurant::factory()->create();
    $archived->delete();

    foreach ([$owned->id, $archived->id, 999999] as $restaurantId) {
        $this->actingAs($this->admin)
            ->postJson('/api/admin/users/restaurant-owners', ownerAccountPayload(['restaurant_id' => $restaurantId]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('restaurant_id');
    }

    $this->assertDatabaseMissing('users', ['email' => 'rosa@example.com']);
    expect($owned->refresh()->owner_id)->toBe($existingOwner->id);

    // Reassigning an owned restaurant directly requires unassigning first.
    $newOwner = User::factory()->restaurantOwner()->create();
    $this->actingAs($this->admin)->putJson("/api/admin/restaurants/{$owned->id}/owner", ['owner_id' => $newOwner->id])->assertConflict();
    expect($owned->refresh()->owner_id)->toBe($existingOwner->id);
});

test('an owner account must be assigned an existing restaurant', function () {
    $this->actingAs($this->admin)->postJson('/api/admin/users/restaurant-owners', ownerAccountPayload())
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['restaurant_id' => 'Please choose the restaurant this owner manages.']);

    $this->assertDatabaseMissing('users', ['email' => 'rosa@example.com']);
    $this->assertDatabaseCount('restaurants', 0);
});

test('a legacy owner without a restaurant cannot create one, and can be assigned one later', function () {
    $owner = User::factory()->restaurantOwner()->create();

    $this->actingAs($owner)->putJson('/api/owner/restaurant', [
        'name' => 'Self-made duplicate', 'description' => 'x', 'municipality' => 'roxas',
        'address' => 'Roxas', 'contact_number' => '09171112222',
    ])->assertConflict();
    $this->assertDatabaseCount('restaurants', 0);

    $restaurant = Restaurant::factory()->create();
    $this->actingAs($this->admin)->getJson('/api/admin/restaurants/assignable-owners')->assertJsonPath('data.0.id', $owner->id);
    $this->actingAs($this->admin)->putJson("/api/admin/restaurants/{$restaurant->id}/owner", ['owner_id' => $owner->id])->assertOk();

    $this->actingAs($owner)->getJson('/api/owner/restaurant')->assertJsonPath('data.id', $restaurant->id);
});

test('an inactive owner account is linked to its restaurant but cannot sign in until reactivated', function () {
    $restaurant = Restaurant::factory()->create(['name' => 'Kusina ni Rosa']);

    $this->actingAs($this->admin)
        ->postJson('/api/admin/users/restaurant-owners', ownerAccountPayload(['restaurant_id' => $restaurant->id, 'status' => 'suspended']))
        ->assertCreated()
        ->assertJsonPath('data.status', 'suspended')
        ->assertJsonPath('data.restaurant_id', $restaurant->id);

    $owner = User::where('email', 'rosa@example.com')->firstOrFail();
    expect($restaurant->refresh()->owner_id)->toBe($owner->id);
    $this->assertDatabaseCount('restaurants', 1);

    auth()->guard('web')->logout();
    app('auth')->forgetGuards();

    $this->withHeader('Origin', config('app.frontend_url'))
        ->postJson('/api/login', ['email' => 'rosa@example.com', 'password' => 'Sablayan#Coast2026'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['email' => 'This account is inactive. Please contact a DineAI administrator.']);
    $this->assertGuest('web');

    $this->actingAs($this->admin)->patchJson("/api/admin/users/{$owner->id}/reactivate")->assertOk();
    auth()->guard('web')->logout();
    app('auth')->forgetGuards();

    $this->withHeader('Origin', config('app.frontend_url'))
        ->postJson('/api/login', ['email' => 'rosa@example.com', 'password' => 'Sablayan#Coast2026'])
        ->assertOk()
        ->assertJsonPath('data.restaurant.id', $restaurant->id);
    $this->getJson('/api/owner/dashboard')->assertOk();
});

test('only administrators can create owner accounts', function () {
    $owner = User::factory()->restaurantOwner()->create();
    $customer = User::factory()->create();

    $this->postJson('/api/admin/users/restaurant-owners', ownerAccountPayload())->assertUnauthorized();
    $this->actingAs($owner)->postJson('/api/admin/users/restaurant-owners', ownerAccountPayload())->assertForbidden();
    $this->actingAs($customer)->postJson('/api/admin/users/restaurant-owners', ownerAccountPayload())->assertForbidden();
    $this->actingAs($customer)->getJson('/api/admin/restaurants/assignable')->assertForbidden();
});

test('owner account input is validated', function (array $overrides, string $field) {
    User::factory()->create(['email' => 'taken@example.com']);

    $this->actingAs($this->admin)->postJson('/api/admin/users/restaurant-owners', ownerAccountPayload($overrides))
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);
})->with([
    'no name' => [['name' => ''], 'name'],
    'duplicate email' => [['email' => 'taken@example.com'], 'email'],
    'bad contact number' => [['contact_number' => 'call me'], 'contact_number'],
    'short password' => [['password' => 'short', 'password_confirmation' => 'short'], 'password'],
    'mismatched password' => [['password_confirmation' => 'different-password'], 'password'],
    'no restaurant' => [['restaurant_id' => null], 'restaurant_id'],
    'no status' => [['status' => ''], 'status'],
    'pending status' => [['status' => 'pending'], 'status'],
    'invented status' => [['status' => 'superuser'], 'status'],
]);
