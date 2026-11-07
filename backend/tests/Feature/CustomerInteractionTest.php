<?php

use App\Enums\InteractionType;
use App\Models\CustomerInteraction;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->customer = User::factory()->create();
    $this->restaurant = Restaurant::factory()->create();
    $this->dish = $this->restaurant->menuItems()->create(['name' => 'Pecho meal', 'price' => 180, 'is_available' => true]);
});

test('guests cannot record interactions', function () {
    $this->postJson('/api/customer/interactions', [])->assertUnauthorized();
});

test('a customer can record a restaurant view', function () {
    $this->actingAs($this->customer)
        ->postJson('/api/customer/interactions', [
            'restaurant_id' => $this->restaurant->id,
            'type' => 'restaurant_view',
            'source' => 'map',
        ])
        ->assertCreated()
        ->assertJsonPath('data.type', 'restaurant_view')
        ->assertJsonPath('data.source', 'map')
        ->assertJsonPath('data.menu_item_id', null);

    $interaction = CustomerInteraction::sole();
    expect($interaction->user_id)->toBe($this->customer->id)
        ->and($interaction->restaurant_id)->toBe($this->restaurant->id)
        ->and($interaction->type)->toBe(InteractionType::RestaurantView)
        ->and($interaction->created_at)->not->toBeNull();
});

test('a menu click records the dish', function () {
    $this->actingAs($this->customer)
        ->postJson('/api/customer/interactions', [
            'restaurant_id' => $this->restaurant->id,
            'type' => 'menu_item_click',
            'menu_item_id' => $this->dish->id,
        ])
        ->assertCreated()
        ->assertJsonPath('data.menu_item_id', $this->dish->id);
});

test('interactions are validated', function (Closure $body, string $field) {
    $this->actingAs($this->customer)
        ->postJson('/api/customer/interactions', $body($this))
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);
})->with([
    'missing restaurant' => [fn () => ['type' => 'restaurant_view'], 'restaurant_id'],
    'unknown type' => [fn ($test) => ['restaurant_id' => $test->restaurant->id, 'type' => 'purchase'], 'type'],
    'unknown source' => [fn ($test) => ['restaurant_id' => $test->restaurant->id, 'type' => 'restaurant_view', 'source' => 'email'], 'source'],
    'menu click without dish' => [fn ($test) => ['restaurant_id' => $test->restaurant->id, 'type' => 'menu_item_click'], 'menu_item_id'],
    'dish on a view' => [fn ($test) => ['restaurant_id' => $test->restaurant->id, 'type' => 'restaurant_view', 'menu_item_id' => $test->dish->id], 'menu_item_id'],
    'dish of another restaurant' => [fn ($test) => [
        'restaurant_id' => Restaurant::factory()->create()->id,
        'type' => 'menu_item_click',
        'menu_item_id' => $test->dish->id,
    ], 'menu_item_id'],
]);

test('interactions with hidden restaurants are refused', function () {
    $hidden = Restaurant::factory()->ownedBy(User::factory()->restaurantOwner()->rejected()->create())->create();

    $this->actingAs($this->customer)
        ->postJson('/api/customer/interactions', ['restaurant_id' => $hidden->id, 'type' => 'restaurant_view'])
        ->assertNotFound();

    $this->assertDatabaseCount('customer_interactions', 0);
});
