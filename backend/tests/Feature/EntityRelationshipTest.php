<?php

use App\Enums\InteractionType;
use App\Models\CustomerInteraction;
use App\Models\Restaurant;
use App\Models\Review;
use App\Models\RoiRecord;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('customers and restaurants are linked through favorites, reviews and interactions', function () {
    $customer = User::factory()->create();
    $restaurant = Restaurant::factory()->create();
    $dish = $restaurant->menuItems()->create(['name' => 'Sisig rice', 'price' => 120, 'is_available' => true]);

    $customer->favoriteRestaurants()->attach($restaurant);
    $review = Review::factory()->for($customer)->for($restaurant)->create();
    $interaction = CustomerInteraction::factory()->for($customer)->for($restaurant)->create([
        'type' => InteractionType::MenuItemClick,
        'menu_item_id' => $dish->id,
    ]);
    $roi = RoiRecord::factory()->for($restaurant)->create();

    expect($restaurant->favoritedBy->modelKeys())->toBe([$customer->id])
        ->and($customer->reviews->modelKeys())->toBe([$review->id])
        ->and($restaurant->reviews->modelKeys())->toBe([$review->id])
        ->and($customer->interactions->modelKeys())->toBe([$interaction->id])
        ->and($dish->interactions->modelKeys())->toBe([$interaction->id])
        ->and($interaction->menuItem->is($dish))->toBeTrue()
        ->and($roi->restaurant->is($restaurant))->toBeTrue()
        ->and($restaurant->roiRecords->modelKeys())->toBe([$roi->id]);
});

test('a customer can favorite and review a restaurant only once', function (Closure $repeat) {
    $customer = User::factory()->create();
    $restaurant = Restaurant::factory()->create();

    $repeat($customer, $restaurant);
    $repeat($customer, $restaurant);
})->with([
    'favorite' => [fn ($customer, $restaurant) => $customer->favoriteRestaurants()->attach($restaurant)],
    'review' => [fn ($customer, $restaurant) => Review::factory()->for($customer)->for($restaurant)->create()],
])->throws(UniqueConstraintViolationException::class);

test('archiving a restaurant keeps its favorites, reviews, interactions and ROI records', function () {
    $restaurant = Restaurant::factory()->create();
    User::factory()->create()->favoriteRestaurants()->attach($restaurant);
    Review::factory()->for($restaurant)->create();
    CustomerInteraction::factory()->for($restaurant)->create();
    RoiRecord::factory()->for($restaurant)->create();

    $restaurant->delete();

    expect($restaurant->fresh()->trashed())->toBeTrue();
    foreach (['favorites', 'reviews', 'customer_interactions', 'roi_records'] as $table) {
        $this->assertDatabaseCount($table, 1);
    }
});

test('permanently deleting a restaurant removes its favorites, reviews, interactions and ROI records', function () {
    $restaurant = Restaurant::factory()->create();
    User::factory()->create()->favoriteRestaurants()->attach($restaurant);
    Review::factory()->for($restaurant)->create();
    CustomerInteraction::factory()->for($restaurant)->create();
    RoiRecord::factory()->for($restaurant)->create();

    $restaurant->forceDelete();

    foreach (['favorites', 'reviews', 'customer_interactions', 'roi_records'] as $table) {
        $this->assertDatabaseCount($table, 0);
    }
});

test('deleting a customer keeps their interactions for restaurant analytics', function () {
    $customer = User::factory()->create();
    $interaction = CustomerInteraction::factory()->for($customer)->create();
    Review::factory()->for($customer)->create();

    $customer->delete();

    expect($interaction->fresh()->user_id)->toBeNull();
    $this->assertDatabaseCount('reviews', 0);
});

test('deleting a dish keeps its click history', function () {
    $restaurant = Restaurant::factory()->create();
    $dish = $restaurant->menuItems()->create(['name' => 'Halo-halo', 'price' => 90, 'is_available' => true]);
    $interaction = CustomerInteraction::factory()->for($restaurant)->create([
        'type' => InteractionType::MenuItemClick,
        'menu_item_id' => $dish->id,
    ]);

    $dish->delete();

    expect($dish->fresh()->trashed())->toBeTrue()
        ->and($interaction->fresh()->menu_item_id)->toBe($dish->id)
        ->and($interaction->fresh()->menuItem->name)->toBe('Halo-halo');

    $dish->forceDelete();

    expect($interaction->fresh())->not->toBeNull()
        ->and($interaction->fresh()->menu_item_id)->toBeNull();
});
