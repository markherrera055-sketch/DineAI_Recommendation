<?php

use App\Models\CustomerInteraction;
use App\Models\FoodCategory;
use App\Models\MenuItem;
use App\Models\Restaurant;
use App\Models\User;
use Database\Seeders\FoodCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(FoodCategorySeeder::class);
    $this->owner = User::factory()->restaurantOwner()->create();
    $this->restaurant = Restaurant::factory()->ownedBy($this->owner)->create(['municipality' => 'roxas']);
    $this->otherOwner = User::factory()->restaurantOwner()->create();
    $this->otherRestaurant = Restaurant::factory()->ownedBy($this->otherOwner)->create();
    $this->otherDish = MenuItem::factory()->for($this->otherRestaurant)->create(['name' => 'Not yours', 'price' => 100]);
});

test('owners cannot touch another owner’s dishes by changing the id', function () {
    $payload = ['name' => 'Hacked', 'price' => 1, 'is_available' => false];

    $this->actingAs($this->owner)->putJson("/api/owner/menu-items/{$this->otherDish->id}", $payload)->assertForbidden();
    $this->actingAs($this->owner)->deleteJson("/api/owner/menu-items/{$this->otherDish->id}")->assertForbidden();
    $this->actingAs($this->owner)->post("/api/owner/menu-items/{$this->otherDish->id}/image", ['image' => UploadedFile::fake()->image('x.jpg')], ['Accept' => 'application/json'])->assertForbidden();

    expect($this->otherDish->fresh()->name)->toBe('Not yours');
});

test('a restaurant id in the body never moves a dish to another restaurant', function () {
    $id = $this->actingAs($this->owner)->postJson('/api/owner/menu-items', [
        'name' => 'Mine', 'price' => 120, 'is_available' => true, 'restaurant_id' => $this->otherRestaurant->id,
    ])->assertCreated()->json('data.id');

    expect(MenuItem::find($id)->restaurant_id)->toBe($this->restaurant->id);
});

test('owners can save dishes with categories, attributes and photos', function () {
    Storage::fake('public');

    $id = $this->actingAs($this->owner)->postJson('/api/owner/menu-items', [
        'name' => 'Spicy squid', 'description' => 'Adobong pusit', 'price' => 210, 'is_available' => true,
        'food_category_id' => FoodCategory::where('slug', 'seafood')->value('id'),
        'food_attributes' => ['spicy', 'for_sharing'],
    ])->assertCreated()
        ->assertJsonPath('data.category.name', 'Seafood')
        ->assertJsonCount(2, 'data.food_attributes')
        ->json('data.id');

    $this->actingAs($this->owner)->postJson('/api/owner/menu-items', ['name' => 'X', 'price' => 1, 'is_available' => true, 'food_attributes' => ['gluten_free']])
        ->assertJsonValidationErrors('food_attributes.0');

    $this->actingAs($this->owner)->post("/api/owner/menu-items/{$id}/image", ['image' => UploadedFile::fake()->image('squid.webp')], ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonPath('data.image_url', fn ($url) => str_contains($url, '/storage/menu-items/'));

    $this->actingAs($this->owner)->deleteJson("/api/owner/menu-items/{$id}")->assertOk();
    $this->assertSoftDeleted('menu_items', ['id' => $id]);
});

test('owners can save opening hours, email and a photo on their profile', function () {
    Storage::fake('public');

    $this->actingAs($this->owner)->putJson('/api/owner/restaurant', [
        'name' => 'Owner Grill', 'description' => 'Grilled food', 'municipality' => 'roxas', 'address' => 'Poblacion',
        'contact_number' => '0917 111 2222', 'email' => 'grill@example.com',
        'opening_hours' => ['fri' => ['closed' => false, 'open' => '10:00', 'close' => '22:00'], 'sat' => ['closed' => true]],
    ])->assertOk()
        ->assertJsonPath('data.email', 'grill@example.com')
        ->assertJsonPath('data.opening_hours_schedule.4.text', '10:00 AM – 10:00 PM')
        ->assertJsonPath('data.opening_hours_schedule.5.text', 'Closed');

    $this->actingAs($this->owner)->post('/api/owner/restaurant/image', ['image' => UploadedFile::fake()->image('front.jpg')], ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonPath('data.image_url', fn ($url) => str_contains($url, '/storage/restaurants/'));
});

test('owners see why a suspended restaurant is hidden, and archived ones are locked', function () {
    $this->restaurant->forceFill(['status' => 'suspended', 'status_reason' => 'Permit expired'])->save();

    $this->actingAs($this->owner)->getJson('/api/owner/restaurant')
        ->assertJsonPath('data.status', 'suspended')
        ->assertJsonPath('data.status_reason', 'Permit expired')
        ->assertJsonPath('data.is_listed', false);

    $this->restaurant->delete();

    $this->actingAs($this->owner)->getJson('/api/owner/restaurant')->assertJsonPath('data.is_archived', true);
    $this->actingAs($this->owner)->putJson('/api/owner/restaurant', [
        'name' => 'X', 'description' => 'X', 'municipality' => 'roxas', 'address' => 'X', 'contact_number' => '0917 111 2222',
    ])->assertConflict();
    $this->actingAs($this->owner)->getJson('/api/owner/insights')->assertConflict();
});

test('the owner dashboard shows only the owner’s own data', function () {
    MenuItem::factory()->for($this->restaurant)->create(['is_available' => true]);
    MenuItem::factory()->for($this->restaurant)->create(['is_available' => false]);
    $dish = MenuItem::factory()->for($this->restaurant)->create(['name' => 'Best seller']);
    CustomerInteraction::factory()->for($this->restaurant)->create(['type' => 'menu_item_click', 'menu_item_id' => $dish->id]);
    CustomerInteraction::factory()->for($this->otherRestaurant)->create(['type' => 'restaurant_view']);

    $local = User::factory()->create();
    $preference = $local->preference()->create(['budget_range' => '100_200', 'preferred_location' => 'roxas', 'is_completed' => true]);
    $preference->categories()->sync(FoodCategory::where('slug', 'seafood')->pluck('id'));

    $this->actingAs($this->owner)->getJson('/api/owner/dashboard')
        ->assertOk()
        ->assertJsonPath('data.restaurant.id', $this->restaurant->id)
        ->assertJsonPath('data.menu', ['total' => 3, 'available' => 2, 'unavailable' => 1])
        ->assertJsonPath('data.engagement_30d.restaurant_views', 0)
        ->assertJsonPath('data.popular_menu_items.0.name', 'Best seller')
        ->assertJsonPath('data.preference_insights.customers', 1)
        ->assertJsonPath('data.preference_insights.categories.0.name', 'Seafood')
        ->assertJsonPath('data.preference_insights.categories.0.served', false);

    $this->actingAs($this->owner)->getJson('/api/owner/insights')
        ->assertOk()
        ->assertJsonCount(6, 'data.rating_trend')
        ->assertJsonCount(8, 'data.favorites_trend')
        ->assertJsonPath('data.local_budget_preferences.1.customers', 1);
});

test('pending, rejected and suspended owners cannot use management functions', function (string $state) {
    $owner = User::factory()->restaurantOwner()->{$state}()->create();
    Restaurant::factory()->ownedBy($owner)->create();

    foreach (['/api/owner/dashboard', '/api/owner/restaurant', '/api/owner/insights', '/api/owner/reviews'] as $uri) {
        $this->actingAs($owner)->getJson($uri)->assertForbidden()->assertJsonPath('account_status', $state);
    }
    $this->actingAs($owner)->postJson('/api/owner/menu-items', ['name' => 'X', 'price' => 1, 'is_available' => true])->assertForbidden();
})->with(['pending', 'rejected', 'suspended']);
