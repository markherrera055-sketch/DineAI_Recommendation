<?php

use App\Enums\InteractionSource;
use App\Enums\InteractionType;
use App\Models\ActivityLog;
use App\Models\CustomerInteraction;
use App\Models\FoodCategory;
use App\Models\Restaurant;
use App\Models\Review;
use App\Models\User;
use Database\Seeders\FoodCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->owner = User::factory()->restaurantOwner()->create();
    $this->restaurant = Restaurant::factory()->ownedBy($this->owner)->create();
});

/**
 * @param  array<string, mixed>  $attributes
 */
function interaction(Restaurant $restaurant, InteractionType $type, array $attributes = []): CustomerInteraction
{
    return CustomerInteraction::factory()->for($restaurant)->create(['type' => $type, ...$attributes]);
}

test('only approved owners can open analytics', function () {
    $this->actingAs(User::factory()->create())->getJson('/api/owner/analytics/engagement')->assertForbidden();

    $this->actingAs(User::factory()->restaurantOwner()->pending()->create())
        ->getJson('/api/owner/analytics/engagement')
        ->assertForbidden()
        ->assertJsonPath('account_status', 'pending');
});

test('owners without a restaurant are asked to create one first', function () {
    $this->actingAs(User::factory()->restaurantOwner()->create())
        ->getJson('/api/owner/analytics/engagement')
        ->assertConflict();
});

test('analytics count the owner’s restaurant engagement in the period', function () {
    $this->travelTo(now()->setTime(12, 0));
    $dish = $this->restaurant->menuItems()->create(['name' => 'Pecho meal', 'price' => 180, 'is_available' => true]);
    $quiet = $this->restaurant->menuItems()->create(['name' => 'Paa meal', 'price' => 130, 'is_available' => true]);

    interaction($this->restaurant, InteractionType::RestaurantView, ['source' => InteractionSource::Map]);
    interaction($this->restaurant, InteractionType::RestaurantView, ['source' => InteractionSource::Map, 'created_at' => now()->subDays(6)]);
    interaction($this->restaurant, InteractionType::MenuItemClick, ['menu_item_id' => $dish->id, 'source' => InteractionSource::RestaurantPage]);
    interaction($this->restaurant, InteractionType::RecommendationClick, ['source' => InteractionSource::Chatbot]);
    // Outside the 7-day period, and another restaurant's events: both ignored.
    interaction($this->restaurant, InteractionType::RestaurantView, ['created_at' => now()->subDays(7)]);
    interaction(Restaurant::factory()->create(), InteractionType::RestaurantView);

    User::factory()->create()->favoriteRestaurants()->attach($this->restaurant);
    User::factory()->create()->favoriteRestaurants()->attach($this->restaurant, ['created_at' => now()->subDays(20)]);
    Review::factory()->for($this->restaurant)->create(['rating' => 4]);

    $response = $this->actingAs($this->owner)
        ->getJson('/api/owner/analytics/engagement?days=7')
        ->assertOk()
        ->assertJsonPath('data.period.days', 7)
        ->assertJsonPath('data.period.from', now()->subDays(6)->toDateString())
        ->assertJsonPath('data.totals', [
            'restaurant_views' => 2,
            'menu_item_clicks' => 1,
            'recommendation_clicks' => 1,
            'favorites' => 2,
            'new_favorites' => 1,
        ])
        ->assertJsonPath('data.rating.average', 4)
        ->assertJsonCount(7, 'data.daily')
        ->assertJsonPath('data.daily.0', [
            'date' => now()->subDays(6)->toDateString(),
            'restaurant_views' => 1,
            'menu_item_clicks' => 0,
            'recommendation_clicks' => 0,
        ])
        ->assertJsonPath('data.daily.6.restaurant_views', 1)
        ->assertJsonPath('data.top_menu_items', [['id' => $dish->id, 'name' => 'Pecho meal', 'clicks' => 1]]);

    $sources = collect($response->json('data.sources'))->pluck('total', 'source');
    expect($sources->all())->toBe(['discover' => 0, 'chatbot' => 1, 'map' => 2, 'restaurant_page' => 1, 'favorites' => 0, 'browse' => 0])
        ->and($quiet->interactions()->count())->toBe(0);
});

test('analytics default to 30 days and only allow the listed periods', function () {
    $this->actingAs($this->owner)
        ->getJson('/api/owner/analytics/engagement')
        ->assertOk()
        ->assertJsonPath('data.period.days', 30)
        ->assertJsonCount(30, 'data.daily');

    $this->actingAs($this->owner)
        ->getJson('/api/owner/analytics/engagement?days=45')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('days');
});

test('owners can set the food categories their restaurant serves', function () {
    $this->seed(FoodCategorySeeder::class);
    $chicken = FoodCategory::where('slug', 'chicken')->value('id');
    $seafood = FoodCategory::where('slug', 'seafood')->value('id');

    $this->actingAs($this->owner)
        ->putJson('/api/owner/restaurant/categories', ['categories' => [$seafood, $chicken]])
        ->assertOk()
        ->assertJsonPath('data.*.slug', ['chicken', 'seafood']);

    $this->actingAs($this->owner)
        ->getJson('/api/owner/restaurant/categories')
        ->assertOk()
        ->assertJsonCount(2, 'data');

    expect(ActivityLog::where('action', 'restaurant.categories_updated')->exists())->toBeTrue();

    // The Explore Map category filter now finds the restaurant.
    $this->restaurant->update(['municipality' => 'bongabong', 'latitude' => 12.7446, 'longitude' => 121.4883]);
    $this->actingAs(User::factory()->create())
        ->getJson('/api/restaurants/map?category=seafood')
        ->assertJsonPath('data.0.id', $this->restaurant->id);
});

test('restaurant categories are validated', function (array $body) {
    $this->seed(FoodCategorySeeder::class);

    $this->actingAs($this->owner)
        ->putJson('/api/owner/restaurant/categories', $body)
        ->assertUnprocessable();
})->with([
    'missing' => [[]],
    'empty' => [['categories' => []]],
    'unknown category' => [['categories' => [999]]],
    'duplicates' => [['categories' => [1, 1]]],
]);
