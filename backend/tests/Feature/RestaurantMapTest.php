<?php

use App\Models\FoodCategory;
use App\Models\Restaurant;
use App\Models\User;
use Database\Seeders\FoodCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(FoodCategorySeeder::class);
    $this->customer = User::factory()->create();
});

/**
 * Coordinates here are test fixtures inside each municipality's boundary, not real restaurants.
 *
 * @param  array<string, mixed>  $attributes
 * @param  list<string>  $categories  food category slugs
 * @param  list<array{0: string, 1: float, 2: bool}>  $menu  [name, price, is_available]
 */
function mapRestaurant(array $attributes = [], array $categories = [], array $menu = []): Restaurant
{
    $restaurant = Restaurant::create(array_merge([
        'name' => 'Test Kitchen',
        'cuisine' => 'Filipino',
        'municipality' => 'bongabong',
        'address' => 'Poblacion, Bongabong',
        'latitude' => 12.7446,
        'longitude' => 121.4883,
    ], $attributes));

    $restaurant->categories()->sync(FoodCategory::whereIn('slug', $categories)->pluck('id'));

    foreach ($menu as [$name, $price, $available]) {
        $restaurant->menuItems()->create(['name' => $name, 'price' => $price, 'is_available' => $available]);
    }

    return $restaurant;
}

test('guests cannot load the map', function () {
    $this->getJson('/api/restaurants/map')->assertUnauthorized();
});

test('the map is empty when no restaurants are registered', function () {
    $this->actingAs($this->customer)
        ->getJson('/api/restaurants/map')
        ->assertOk()
        ->assertJsonCount(0, 'data')
        ->assertJsonPath('meta.count', 0);
});

test('the map returns restaurant pins with public details only', function () {
    $restaurant = mapRestaurant(['name' => 'Inasal Corner'], ['chicken', 'filipino-food'], [
        ['Pecho meal', 180, true],
        ['Paa meal', 130, true],
        ['Sold out special', 999, false],
    ]);

    $this->actingAs($this->customer)
        ->getJson('/api/restaurants/map')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $restaurant->id)
        ->assertJsonPath('data.0.name', 'Inasal Corner')
        ->assertJsonPath('data.0.municipality', 'bongabong')
        ->assertJsonPath('data.0.municipality_label', 'Bongabong')
        ->assertJsonPath('data.0.latitude', 12.7446)
        ->assertJsonPath('data.0.longitude', 121.4883)
        ->assertJsonPath('data.0.categories.0.slug', 'filipino-food')
        ->assertJsonPath('data.0.price_range', ['min' => 130, 'max' => 180])
        ->assertJsonPath('data.0.menu_highlights', [
            ['name' => 'Pecho meal', 'price' => 180],
            ['name' => 'Paa meal', 'price' => 130],
        ])
        ->assertJsonMissingPath('data.0.created_at');
});

test('restaurants without valid 2nd District coordinates are left off the map', function () {
    mapRestaurant(['name' => 'No pin', 'latitude' => null, 'longitude' => null]);
    mapRestaurant(['name' => 'Swapped', 'latitude' => 121.4883, 'longitude' => 12.7446]);
    mapRestaurant(['name' => 'Calapan pin', 'latitude' => 13.4117, 'longitude' => 121.1803]);
    mapRestaurant(['name' => 'Pola listing', 'municipality' => 'pola', 'latitude' => 13.1440, 'longitude' => 121.4400]);
    mapRestaurant(['name' => 'Valid']);

    $this->actingAs($this->customer)
        ->getJson('/api/restaurants/map')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name', 'Valid');
});

test('the map filters by municipality', function () {
    mapRestaurant(['name' => 'Bongabong place']);
    mapRestaurant(['name' => 'Roxas place', 'municipality' => 'roxas', 'latitude' => 12.5858, 'longitude' => 121.5216]);

    $this->actingAs($this->customer)
        ->getJson('/api/restaurants/map?municipality=roxas')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name', 'Roxas place');
});

test('the map filters by food category', function () {
    mapRestaurant(['name' => 'Seafood grill'], ['seafood']);
    mapRestaurant(['name' => 'Cafe'], ['cafe-and-drinks']);

    $this->actingAs($this->customer)
        ->getJson('/api/restaurants/map?category=seafood')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name', 'Seafood grill');
});

test('the budget filter matches available dishes and highlights them', function () {
    mapRestaurant(['name' => 'Budget eats'], [], [['Tapsilog', 95, true], ['Family platter', 650, true]]);
    mapRestaurant(['name' => 'Fine dining'], [], [['Steak', 850, true], ['Hidden cheap item', 50, false]]);
    mapRestaurant(['name' => 'Mid range'], [], [['Pasta', 200.5, true]]);

    $this->actingAs($this->customer)
        ->getJson('/api/restaurants/map?budget=below_100')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name', 'Budget eats')
        ->assertJsonPath('data.0.menu_highlights', [['name' => 'Tapsilog', 'price' => 95]]);

    $this->actingAs($this->customer)
        ->getJson('/api/restaurants/map?budget=201_300')
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name', 'Mid range');

    $this->actingAs($this->customer)
        ->getJson('/api/restaurants/map?budget=above_500')
        ->assertJsonCount(2, 'data');
});

test('the map rejects unknown filters, including Pola', function () {
    $this->actingAs($this->customer)
        ->getJson('/api/restaurants/map?municipality=pola&category=unknown&budget=cheap')
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['municipality', 'category', 'budget']);
});

test('restaurant details show a registered restaurant from the database', function () {
    $restaurant = mapRestaurant(['name' => 'Inasal Corner'], ['chicken'], [['Pecho meal', 180, true], ['Halo-halo', 85.5, true], ['Sold out', 50, false]]);

    $this->actingAs($this->customer)
        ->getJson("/api/customer/restaurants/{$restaurant->id}")
        ->assertOk()
        ->assertJsonPath('restaurant.name', 'Inasal Corner')
        ->assertJsonPath('restaurant.categories.0.slug', 'chicken')
        ->assertJsonPath('restaurant.location', 'Bongabong, Oriental Mindoro')
        ->assertJsonPath('restaurant.rating.average', null)
        ->assertJsonPath('restaurant.rating.count', 0)
        ->assertJsonPath('restaurant.is_favorite', false)
        ->assertJsonPath('restaurant.price_range', ['min' => 85.5, 'max' => 180])
        ->assertJsonCount(2, 'restaurant.menu')
        ->assertJsonPath('restaurant.menu.0.name', 'Halo-halo')
        ->assertJsonPath('restaurant.menu.1.price', 180)
        ->assertJsonMissingPath('restaurant.owner');
});

test('suspended and archived restaurants are left off the map and their pages', function () {
    $suspended = mapRestaurant(['name' => 'Suspended']);
    $suspended->forceFill(['status' => 'suspended'])->save();
    $archived = mapRestaurant(['name' => 'Archived']);
    $archived->delete();
    mapRestaurant(['name' => 'Open']);

    $this->actingAs($this->customer)
        ->getJson('/api/restaurants/map')
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name', 'Open');

    $this->actingAs($this->customer)->getJson("/api/customer/restaurants/{$suspended->id}")->assertNotFound();
    $this->actingAs($this->customer)->getJson("/api/customer/restaurants/{$archived->id}")->assertNotFound();
});
