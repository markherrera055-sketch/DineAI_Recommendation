<?php

use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->customer = User::factory()->create();
    $this->restaurant = Restaurant::factory()->create(['name' => 'Inasal Corner']);
});

test('guests cannot use favorites', function () {
    $this->getJson('/api/customer/favorites')->assertUnauthorized();
    $this->putJson("/api/customer/restaurants/{$this->restaurant->id}/favorite")->assertUnauthorized();
});

test('restaurant owners and admins cannot use customer favorites', function (User $user) {
    $this->actingAs($user)
        ->putJson("/api/customer/restaurants/{$this->restaurant->id}/favorite")
        ->assertForbidden();
})->with([
    'owner' => fn () => User::factory()->restaurantOwner()->create(),
    'admin' => fn () => User::factory()->admin()->create(),
]);

test('a customer can save a restaurant once', function () {
    $this->actingAs($this->customer)
        ->putJson("/api/customer/restaurants/{$this->restaurant->id}/favorite")
        ->assertCreated()
        ->assertJsonPath('data.is_favorite', true)
        ->assertJsonPath('message', 'Inasal Corner has been saved to your favorites.');

    // Saving again is idempotent.
    $this->actingAs($this->customer)
        ->putJson("/api/customer/restaurants/{$this->restaurant->id}/favorite")
        ->assertOk();

    $this->assertDatabaseCount('favorites', 1);
});

test('a customer can list and remove their favorites', function () {
    $older = Restaurant::factory()->create(['name' => 'Older Pick']);
    $this->customer->favoriteRestaurants()->attach($older, ['created_at' => now()->subDay()]);
    $this->customer->favoriteRestaurants()->attach($this->restaurant);
    $this->restaurant->menuItems()->create(['name' => 'Pecho meal', 'price' => 180, 'is_available' => true]);

    $this->actingAs($this->customer)
        ->getJson('/api/customer/favorites')
        ->assertOk()
        ->assertJsonPath('meta.count', 2)
        ->assertJsonPath('data.0.name', 'Inasal Corner')
        ->assertJsonPath('data.0.price_range', ['min' => 180, 'max' => 180])
        ->assertJsonPath('data.1.name', 'Older Pick');

    $this->actingAs($this->customer)
        ->deleteJson("/api/customer/restaurants/{$this->restaurant->id}/favorite")
        ->assertOk()
        ->assertJsonPath('data.is_favorite', false);

    expect($this->customer->favoriteRestaurants()->pluck('restaurants.id')->all())->toBe([$older->id]);
});

test('favorites only list the signed-in customer’s restaurants', function () {
    User::factory()->create()->favoriteRestaurants()->attach($this->restaurant);

    $this->actingAs($this->customer)
        ->getJson('/api/customer/favorites')
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

test('hidden restaurants cannot be saved and drop out of favorites', function () {
    $owner = User::factory()->restaurantOwner()->create();
    $hidden = Restaurant::factory()->ownedBy($owner)->create();
    $this->customer->favoriteRestaurants()->attach($hidden);

    $owner->forceFill(['status' => 'suspended'])->save();

    $this->actingAs($this->customer)
        ->putJson("/api/customer/restaurants/{$hidden->id}/favorite")
        ->assertNotFound();

    $this->actingAs($this->customer)
        ->getJson('/api/customer/favorites')
        ->assertJsonCount(0, 'data');
});

test('saving an unknown restaurant returns not found', function () {
    $this->actingAs($this->customer)
        ->putJson('/api/customer/restaurants/999/favorite')
        ->assertNotFound()
        ->assertJsonPath('message', 'Restaurant not found.');
});
