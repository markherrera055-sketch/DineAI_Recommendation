<?php

use App\Models\ActivityLog;
use App\Models\CustomerInteraction;
use App\Models\FoodCategory;
use App\Models\MenuItem;
use App\Models\RecommendationLog;
use App\Models\Restaurant;
use App\Models\Review;
use App\Models\User;
use Database\Seeders\FoodCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(FoodCategorySeeder::class);
    $this->admin = User::factory()->admin()->create();
});

/**
 * @return array<string, mixed>
 */
function restaurantPayload(array $overrides = []): array
{
    return array_merge([
        'name' => 'Admin Added Kitchen',
        'municipality' => 'mansalay',
        'description' => 'Home-style meals.',
        'address' => 'Poblacion, Mansalay',
        'contact_number' => '0917 222 3333',
        'email' => 'kitchen@example.com',
        'latitude' => 12.5205,
        'longitude' => 121.4386,
        'opening_hours' => [
            'mon' => ['closed' => false, 'open' => '08:00', 'close' => '20:00'],
            'sun' => ['closed' => true],
        ],
        'categories' => FoodCategory::whereIn('slug', ['filipino-food', 'seafood'])->pluck('id')->all(),
    ], $overrides);
}

test('administrators can add a restaurant without an owner and customers see it', function () {
    $response = $this->actingAs($this->admin)->postJson('/api/admin/restaurants', restaurantPayload())
        ->assertCreated()
        ->assertJsonPath('data.name', 'Admin Added Kitchen')
        ->assertJsonPath('data.owner', null)
        ->assertJsonPath('data.is_listed', true)
        // Compared key by key: MySQL's JSON type stores object keys in its own order.
        ->assertJsonPath('data.opening_hours.sun', fn (array $sunday) => collect($sunday)->sortKeys()->all() === ['close' => null, 'closed' => true, 'open' => null])
        ->assertJsonCount(2, 'data.categories');

    $id = $response->json('data.id');
    expect(ActivityLog::where('action', 'restaurant.created')->count())->toBe(1);

    $this->actingAs(User::factory()->create())->getJson("/api/customer/restaurants/{$id}")->assertOk()->assertJsonPath('restaurant.name', 'Admin Added Kitchen');
});

test('a restaurant can be open 24 hours and customers see it as open', function () {
    Carbon::setTestNow(Carbon::parse('2026-11-09 03:15', 'Asia/Manila')); // a Monday, small hours

    $hours = collect(['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'])
        // Times sent alongside all_day are ignored, just like for a closed day.
        ->mapWithKeys(fn (string $day) => [$day => ['closed' => false, 'all_day' => true, 'open' => '08:00', 'close' => '08:00']])
        ->all();

    $response = $this->actingAs($this->admin)->postJson('/api/admin/restaurants', restaurantPayload(['opening_hours' => $hours]))
        ->assertCreated()
        ->assertJsonPath('data.opening_hours.mon', fn (array $monday) => collect($monday)->sortKeys()->all() === ['all_day' => true, 'close' => null, 'closed' => false, 'open' => null])
        ->assertJsonPath('data.opening_hours_schedule.0.text', 'Open 24 hours')
        ->assertJsonPath('data.opening_hours_schedule.6.all_day', true);

    $this->actingAs(User::factory()->create())->getJson('/api/customer/restaurants/'.$response->json('data.id'))
        ->assertOk()
        ->assertJsonPath('restaurant.is_open_now', true)
        ->assertJsonPath('restaurant.opening_hours.0.text', 'Open 24 hours');

    Carbon::setTestNow();
});

test('a day that is neither closed nor open 24 hours still needs its times', function () {
    $this->actingAs($this->admin)->postJson('/api/admin/restaurants', restaurantPayload([
        'opening_hours' => ['mon' => ['closed' => false, 'all_day' => false]],
    ]))->assertUnprocessable()->assertJsonValidationErrors(['opening_hours.mon.open', 'opening_hours.mon.close']);
});

test('restaurant input is validated, including the district and opening hours', function (array $overrides, string $field) {
    $this->actingAs($this->admin)->postJson('/api/admin/restaurants', restaurantPayload($overrides))
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);
})->with([
    'no name' => [['name' => ''], 'name'],
    'Pola' => [['municipality' => 'pola'], 'municipality'],
    'pin outside the district' => [['latitude' => 13.4117, 'longitude' => 121.1803], 'latitude'],
    'bad time' => [['opening_hours' => ['mon' => ['closed' => false, 'open' => '8am', 'close' => '20:00']]], 'opening_hours.mon.open'],
    'missing close time' => [['opening_hours' => ['tue' => ['closed' => false, 'open' => '08:00']]], 'opening_hours.tue.close'],
    'unknown day' => [['opening_hours' => ['xyz' => ['closed' => true]]], 'opening_hours'],
    'bad email' => [['email' => 'not-an-email'], 'email'],
]);

test('administrators can edit, suspend, reactivate, archive and restore a restaurant', function () {
    $restaurant = Restaurant::factory()->create(['name' => 'Old Name']);
    $customer = User::factory()->create();

    $this->actingAs($this->admin)->putJson("/api/admin/restaurants/{$restaurant->id}", restaurantPayload(['name' => 'New Name']))
        ->assertOk()->assertJsonPath('data.name', 'New Name');

    $this->actingAs($this->admin)->patchJson("/api/admin/restaurants/{$restaurant->id}/suspend", ['reason' => ''])->assertJsonValidationErrors('reason');
    $this->actingAs($this->admin)->patchJson("/api/admin/restaurants/{$restaurant->id}/suspend", ['reason' => 'Health permit expired'])
        ->assertOk()
        ->assertJsonPath('data.status', 'suspended')
        ->assertJsonPath('data.is_listed', false);
    $this->actingAs($customer)->getJson("/api/customer/restaurants/{$restaurant->id}")->assertNotFound();
    $this->actingAs($this->admin)->patchJson("/api/admin/restaurants/{$restaurant->id}/suspend", ['reason' => 'Again please'])->assertConflict();

    $this->actingAs($this->admin)->patchJson("/api/admin/restaurants/{$restaurant->id}/reactivate")->assertOk()->assertJsonPath('data.status', 'active');

    Review::factory()->for($restaurant)->create();
    $this->actingAs($this->admin)->deleteJson("/api/admin/restaurants/{$restaurant->id}")->assertOk()->assertJsonPath('data.is_archived', true);
    $this->assertSoftDeleted($restaurant);
    $this->assertDatabaseCount('reviews', 1);
    $this->actingAs($customer)->getJson("/api/customer/restaurants/{$restaurant->id}")->assertNotFound();

    $this->actingAs($this->admin)->getJson('/api/admin/restaurants?status=archived')->assertJsonCount(1, 'data');
    $this->actingAs($this->admin)->patchJson("/api/admin/restaurants/{$restaurant->id}/restore")->assertOk()->assertJsonPath('data.is_archived', false);
    $this->actingAs($customer)->getJson("/api/customer/restaurants/{$restaurant->id}")->assertOk();

    expect(ActivityLog::whereIn('action', ['restaurant.updated', 'restaurant.suspended', 'restaurant.reactivated', 'restaurant.archived', 'restaurant.restored'])->count())->toBe(5);
});

test('an owner can be assigned to a restaurant once, and unassigned', function () {
    $restaurant = Restaurant::factory()->create();
    $owner = User::factory()->restaurantOwner()->create();
    $busyOwner = User::factory()->restaurantOwner()->create();
    Restaurant::factory()->ownedBy($busyOwner)->create();
    $customer = User::factory()->create();

    $this->actingAs($this->admin)->getJson('/api/admin/restaurants/assignable-owners')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $owner->id);

    $this->actingAs($this->admin)->putJson("/api/admin/restaurants/{$restaurant->id}/owner", ['owner_id' => $customer->id])->assertUnprocessable();
    $this->actingAs($this->admin)->putJson("/api/admin/restaurants/{$restaurant->id}/owner", ['owner_id' => $busyOwner->id])->assertConflict();
    $this->actingAs($this->admin)->putJson("/api/admin/restaurants/{$restaurant->id}/owner", ['owner_id' => $owner->id])
        ->assertOk()->assertJsonPath('data.owner.id', $owner->id);

    // The owner can now manage it.
    $this->actingAs($owner)->getJson('/api/owner/restaurant')->assertJsonPath('data.id', $restaurant->id);

    $this->actingAs($this->admin)->putJson("/api/admin/restaurants/{$restaurant->id}/owner", ['owner_id' => null])
        ->assertOk()->assertJsonPath('data.owner', null);
});

test('administrators manage menus across restaurants', function () {
    $first = Restaurant::factory()->create(['name' => 'First']);
    $second = Restaurant::factory()->create(['name' => 'Second']);
    $archived = Restaurant::factory()->create();
    $archived->delete();
    $seafood = FoodCategory::where('slug', 'seafood')->value('id');

    $dish = $this->actingAs($this->admin)->postJson('/api/admin/menu-items', [
        'restaurant_id' => $first->id, 'name' => 'Sinigang na hipon', 'price' => 220, 'is_available' => true,
        'food_category_id' => $seafood, 'food_attributes' => ['spicy'], 'description' => 'Sour soup',
    ])->assertCreated()
        ->assertJsonPath('data.restaurant.name', 'First')
        ->assertJsonPath('data.category.slug', 'seafood')
        ->assertJsonPath('data.food_attributes.0.value', 'spicy')
        ->json('data.id');

    $this->actingAs($this->admin)->postJson('/api/admin/menu-items', ['restaurant_id' => $archived->id, 'name' => 'X', 'price' => 1, 'is_available' => true])
        ->assertJsonValidationErrors('restaurant_id');
    $this->actingAs($this->admin)->postJson('/api/admin/menu-items', ['name' => 'X', 'price' => 1, 'is_available' => true])
        ->assertJsonValidationErrors('restaurant_id');

    // Moving the dish to its correct restaurant.
    $this->actingAs($this->admin)->putJson("/api/admin/menu-items/{$dish}", ['restaurant_id' => $second->id, 'name' => 'Sinigang na hipon', 'price' => 235.5, 'is_available' => false])
        ->assertOk()
        ->assertJsonPath('data.restaurant.name', 'Second')
        ->assertJsonPath('data.price', 235.5)
        ->assertJsonPath('data.is_available', false);

    $this->actingAs($this->admin)->getJson('/api/admin/menu-items?availability=unavailable')->assertJsonCount(1, 'data');

    $this->actingAs($this->admin)->deleteJson("/api/admin/menu-items/{$dish}")->assertOk();
    $this->assertSoftDeleted('menu_items', ['id' => $dish]);
    $this->actingAs($this->admin)->getJson('/api/admin/menu-items?availability=archived')->assertJsonCount(1, 'data');
    $this->actingAs($this->admin)->patchJson("/api/admin/menu-items/{$dish}/restore")->assertOk();
});

test('food categories can be added, renamed, and only deleted when unused', function () {
    $id = $this->actingAs($this->admin)->postJson('/api/admin/food-categories', ['name' => '  Korean  '])
        ->assertCreated()
        ->assertJsonPath('data.slug', 'korean')
        ->json('data.id');

    $this->actingAs($this->admin)->postJson('/api/admin/food-categories', ['name' => 'korean'])->assertJsonValidationErrors('name');
    $this->actingAs($this->admin)->putJson("/api/admin/food-categories/{$id}", ['name' => 'Korean Food'])->assertOk()->assertJsonPath('data.slug', 'korean-food');

    // Customers see the new category during personalization.
    $this->actingAs(User::factory()->create())->getJson('/api/food-categories')->assertJsonFragment(['name' => 'Korean Food']);

    $restaurant = Restaurant::factory()->create();
    $restaurant->categories()->attach($id);
    $this->actingAs($this->admin)->deleteJson("/api/admin/food-categories/{$id}")->assertConflict();

    $restaurant->categories()->detach($id);
    $this->actingAs($this->admin)->deleteJson("/api/admin/food-categories/{$id}")->assertOk();
    $this->assertDatabaseMissing('food_categories', ['id' => $id]);
});

test('restaurant and dish photos are validated and stored with random names', function () {
    Storage::fake('public');
    $restaurant = Restaurant::factory()->create();
    $dish = MenuItem::factory()->for($restaurant)->create();

    $this->actingAs($this->admin)->post("/api/admin/restaurants/{$restaurant->id}/image", ['image' => UploadedFile::fake()->create('menu.pdf', 100, 'application/pdf')], ['Accept' => 'application/json'])
        ->assertJsonValidationErrors('image');
    $this->actingAs($this->admin)->post("/api/admin/restaurants/{$restaurant->id}/image", ['image' => UploadedFile::fake()->image('big.jpg')->size(3000)], ['Accept' => 'application/json'])
        ->assertJsonValidationErrors('image');

    $url = $this->actingAs($this->admin)->post("/api/admin/restaurants/{$restaurant->id}/image", ['image' => UploadedFile::fake()->image('My Family Photo.jpg', 800, 600)], ['Accept' => 'application/json'])
        ->assertOk()
        ->json('data.image_url');

    $path = $restaurant->fresh()->image_path;
    expect($url)->toEndWith($path)->and($path)->not->toContain('Family');
    Storage::disk('public')->assertExists($path);

    $this->actingAs($this->admin)->post("/api/admin/menu-items/{$dish->id}/image", ['image' => UploadedFile::fake()->image('dish.png')], ['Accept' => 'application/json'])->assertOk();
    $this->actingAs($this->admin)->deleteJson("/api/admin/restaurants/{$restaurant->id}/image")->assertOk()->assertJsonPath('data.image_url', null);
    Storage::disk('public')->assertMissing($path);
});

test('the dashboard totals are computed from stored records', function () {
    $restaurant = Restaurant::factory()->create(['name' => 'Popular Place']);
    $dish = MenuItem::factory()->for($restaurant)->create(['name' => 'Famous dish']);
    Restaurant::factory()->create()->forceFill(['status' => 'suspended'])->save();
    $customer = User::factory()->create();
    $customer->favoriteRestaurants()->attach($restaurant);
    Review::factory()->count(2)->for($restaurant)->create(['rating' => 4]);
    CustomerInteraction::factory()->for($restaurant)->create(['type' => 'restaurant_view']);
    CustomerInteraction::factory()->for($restaurant)->create(['type' => 'menu_item_click', 'menu_item_id' => $dish->id]);
    CustomerInteraction::factory()->for($restaurant)->create(['type' => 'recommendation_click']);
    RecommendationLog::create(['context' => 'discover', 'results' => [['restaurant_id' => $restaurant->id]], 'results_count' => 4]);

    $this->actingAs($this->admin)->getJson('/api/admin/dashboard')
        ->assertOk()
        ->assertJsonPath('metrics.total_restaurants', 2)
        ->assertJsonPath('metrics.approved_restaurants', 1)
        ->assertJsonPath('metrics.suspended_restaurants', 1)
        ->assertJsonPath('metrics.total_menu_items', 1)
        ->assertJsonPath('metrics.total_reviews', 2)
        ->assertJsonPath('metrics.total_favorites', 1)
        ->assertJsonPath('metrics.recommendations_shown_30d', 4)
        ->assertJsonPath('metrics.recommendation_clicks_30d', 1);
});

test('administrators can open a customer account with its activity', function () {
    $customer = User::factory()->create();
    $customer->favoriteRestaurants()->attach(Restaurant::factory()->create());

    $this->actingAs($this->admin)->getJson("/api/admin/users/{$customer->id}")
        ->assertOk()
        ->assertJsonPath('data.email', $customer->email)
        ->assertJsonPath('details.favorites_count', 1);

    $this->actingAs($this->admin)->getJson("/api/admin/users/{$this->admin->id}")->assertNotFound();
});
