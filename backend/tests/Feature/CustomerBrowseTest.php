<?php

use App\Models\CustomerInteraction;
use App\Models\FoodCategory;
use App\Models\MenuItem;
use App\Models\Restaurant;
use App\Models\Review;
use App\Models\User;
use Database\Seeders\FoodCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(FoodCategorySeeder::class);
    $this->customer = User::factory()->create();
});

test('customers can browse, search and filter listed restaurants', function () {
    $seafood = Restaurant::factory()->create(['name' => 'Bay Seafood', 'municipality' => 'roxas', 'description' => 'Fresh catch daily']);
    $seafood->categories()->sync(FoodCategory::where('slug', 'seafood')->pluck('id'));
    MenuItem::factory()->for($seafood)->create(['name' => 'Kinilaw', 'price' => 180]);

    $cafe = Restaurant::factory()->create(['name' => 'Kape Corner', 'municipality' => 'gloria']);
    MenuItem::factory()->for($cafe)->create(['name' => 'Iced coffee', 'price' => 90, 'food_category_id' => FoodCategory::where('slug', 'cafe-and-drinks')->value('id')]);

    Restaurant::factory()->create(['name' => 'Hidden'])->forceFill(['status' => 'suspended'])->save();

    $this->actingAs($this->customer)->getJson('/api/customer/restaurants')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.total', 2);

    $this->actingAs($this->customer)->getJson('/api/customer/restaurants?search=kinilaw')
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name', 'Bay Seafood')
        ->assertJsonPath('data.0.price_range', ['min' => 180, 'max' => 180]);

    $this->actingAs($this->customer)->getJson('/api/customer/restaurants?municipality=gloria')->assertJsonPath('data.0.name', 'Kape Corner');
    // A dish's category also counts for the category filter.
    $this->actingAs($this->customer)->getJson('/api/customer/restaurants?category=cafe-and-drinks')->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Kape Corner');
    $this->actingAs($this->customer)->getJson('/api/customer/restaurants?budget=below_100')->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Kape Corner');
    $this->actingAs($this->customer)->getJson('/api/customer/restaurants?municipality=pola')->assertUnprocessable();
});

test('searches are recorded for preference analysis', function () {
    $this->actingAs($this->customer)->getJson('/api/customer/restaurants?search=%20%20Sisig%20%20')->assertOk();

    $interaction = CustomerInteraction::sole();
    expect($interaction->type->value)->toBe('search')
        ->and($interaction->search_query)->toBe('sisig')
        ->and($interaction->restaurant_id)->toBeNull();
});

test('restaurants can be sorted by rating, with unrated ones last', function () {
    $good = Restaurant::factory()->create(['name' => 'B good']);
    $unrated = Restaurant::factory()->create(['name' => 'A unrated']);
    $okay = Restaurant::factory()->create(['name' => 'C okay']);
    Review::factory()->for($good)->create(['rating' => 5]);
    Review::factory()->for($okay)->create(['rating' => 3]);

    $names = collect($this->actingAs($this->customer)->getJson('/api/customer/restaurants?sort=rating')->json('data'))->pluck('name')->all();

    expect($names)->toBe(['B good', 'C okay', 'A unrated']);
});

test('the open now filter uses Philippine time and skips restaurants without hours', function () {
    Carbon::setTestNow(Carbon::parse('2026-11-09 21:30', 'Asia/Manila')); // a Monday night

    Restaurant::factory()->create(['name' => 'Late night', 'opening_hours' => ['mon' => ['closed' => false, 'open' => '18:00', 'close' => '02:00']]]);
    Restaurant::factory()->create(['name' => 'Day only', 'opening_hours' => ['mon' => ['closed' => false, 'open' => '08:00', 'close' => '17:00']]]);
    Restaurant::factory()->create(['name' => 'No hours']);

    $this->actingAs($this->customer)->getJson('/api/customer/restaurants?open_now=1')
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name', 'Late night')
        ->assertJsonPath('data.0.is_open_now', true);

    Carbon::setTestNow();
});

test('the restaurant page shows hours, contact details and favorite state', function () {
    $restaurant = Restaurant::factory()->create([
        'email' => 'hello@example.com',
        'opening_hours' => ['mon' => ['closed' => true, 'open' => null, 'close' => null], 'tue' => ['closed' => false, 'open' => '09:00', 'close' => '21:00']],
    ]);
    $this->customer->favoriteRestaurants()->attach($restaurant);

    $this->actingAs($this->customer)->getJson("/api/customer/restaurants/{$restaurant->id}")
        ->assertOk()
        ->assertJsonPath('restaurant.email', 'hello@example.com')
        ->assertJsonPath('restaurant.is_favorite', true)
        ->assertJsonPath('restaurant.favorites_count', 1)
        ->assertJsonPath('restaurant.opening_hours.0.text', 'Closed')
        ->assertJsonPath('restaurant.opening_hours.1.text', '9:00 AM – 9:00 PM')
        ->assertJsonPath('restaurant.opening_hours.2.text', 'Not provided');
});

test('favoriting records one interaction and never duplicates the favorite', function () {
    $restaurant = Restaurant::factory()->create();

    $this->actingAs($this->customer)->putJson("/api/customer/restaurants/{$restaurant->id}/favorite")->assertCreated();
    $this->actingAs($this->customer)->putJson("/api/customer/restaurants/{$restaurant->id}/favorite")->assertOk();

    $this->assertDatabaseCount('favorites', 1);
    expect(CustomerInteraction::where('type', 'favorite_added')->count())->toBe(1);

    $this->actingAs($this->customer)->getJson('/api/customer/favorites')
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.is_favorite', true)
        ->assertJsonPath('data.0.rating.count', 0);
});

test('the frontend can only report engagement events, not server-side ones', function () {
    $restaurant = Restaurant::factory()->create();

    $this->actingAs($this->customer)->postJson('/api/customer/interactions', ['restaurant_id' => $restaurant->id, 'type' => 'favorite_added'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('type');

    $this->actingAs($this->customer)->postJson('/api/customer/interactions', ['restaurant_id' => $restaurant->id, 'type' => 'restaurant_view', 'source' => 'browse'])
        ->assertCreated();
});
