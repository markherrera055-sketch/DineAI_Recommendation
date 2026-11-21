<?php

use App\Enums\InteractionSource;
use App\Enums\InteractionType;
use App\Enums\Municipality;
use App\Models\CustomerInteraction;
use App\Models\FoodCategory;
use App\Models\Restaurant;
use App\Models\User;
use Database\Seeders\FoodCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

/*
 * Behavioural event collection for adaptive recommendations. All interactions here are
 * synthetic test fixtures.
 */

beforeEach(function () {
    $this->seed(FoodCategorySeeder::class);
    $this->customer = User::factory()->create();
    $this->restaurant = Restaurant::factory()->create(['municipality' => Municipality::Gloria]);
    $this->chicken = FoodCategory::where('slug', 'chicken')->sole();
    $this->dish = $this->restaurant->menuItems()->create(['name' => 'Inasal', 'price' => 150, 'is_available' => true, 'food_category_id' => $this->chicken->id]);
});

function postInteraction(array $body)
{
    return test()->actingAs(test()->customer)->postJson('/api/customer/interactions', $body);
}

test('the new restaurant events are recorded with the restaurant’s municipality', function (string $type) {
    postInteraction(['restaurant_id' => $this->restaurant->id, 'type' => $type, 'source' => 'restaurant_page'])
        ->assertCreated()
        ->assertJsonPath('data.type', $type)
        ->assertJsonPath('data.municipality', 'gloria');

    expect(CustomerInteraction::sole())
        ->user_id->toBe($this->customer->id)
        ->municipality->toBe('gloria');
})->with(['restaurant_link_click', 'restaurant_menu_view', 'map_interaction']);

test('a menu click keeps the dish’s food category', function () {
    postInteraction(['restaurant_id' => $this->restaurant->id, 'type' => 'menu_item_click', 'menu_item_id' => $this->dish->id, 'source' => 'discover'])
        ->assertCreated()
        ->assertJsonPath('data.food_category_id', $this->chicken->id);
});

test('exploring a municipality names the municipality, not a restaurant', function () {
    postInteraction(['type' => 'location_browse', 'municipality' => 'roxas', 'source' => 'map'])
        ->assertCreated()
        ->assertJsonPath('data.restaurant_id', null)
        ->assertJsonPath('data.municipality', 'roxas');
});

test('behavioural events are validated', function (array $body, string $field) {
    postInteraction($body)->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    'location browse without municipality' => [['type' => 'location_browse'], 'municipality'],
    'location browse with a restaurant' => [['type' => 'location_browse', 'municipality' => 'roxas', 'restaurant_id' => 1], 'restaurant_id'],
    'municipality outside the district' => [['type' => 'location_browse', 'municipality' => 'calapan'], 'municipality'],
    'retired municipality' => [['type' => 'location_browse', 'municipality' => 'pola'], 'municipality'],
    'municipality on a restaurant view' => [['type' => 'restaurant_view', 'restaurant_id' => 1, 'municipality' => 'roxas'], 'municipality'],
    'link click without restaurant' => [['type' => 'restaurant_link_click'], 'restaurant_id'],
    'server-only type' => [['type' => 'favorite_removed', 'restaurant_id' => 1], 'type'],
    'event id that is not a uuid' => [['type' => 'location_browse', 'municipality' => 'roxas', 'client_event_id' => 'abc'], 'client_event_id'],
]);

test('an event id is stored once per customer', function () {
    $body = ['restaurant_id' => $this->restaurant->id, 'type' => 'recommendation_click', 'client_event_id' => (string) Str::uuid()];

    postInteraction($body)->assertCreated();
    $this->travel(5)->minutes();
    postInteraction($body)->assertOk()->assertJsonPath('data', null)->assertJsonPath('meta.reason', 'duplicate');

    expect(CustomerInteraction::count())->toBe(1);
});

test('the same event moments later is stored once, and again after the window', function () {
    $body = ['restaurant_id' => $this->restaurant->id, 'type' => 'restaurant_view', 'source' => 'discover'];

    postInteraction([...$body, 'client_event_id' => (string) Str::uuid()])->assertCreated();
    postInteraction([...$body, 'client_event_id' => (string) Str::uuid()])->assertOk()->assertJsonPath('data', null);

    $this->travel(31)->seconds();
    postInteraction($body)->assertCreated();

    expect(CustomerInteraction::count())->toBe(2);
});

test('different customers’ identical events are both stored', function () {
    $body = ['restaurant_id' => $this->restaurant->id, 'type' => 'restaurant_view'];

    postInteraction($body)->assertCreated();
    $this->actingAs(User::factory()->create())->postJson('/api/customer/interactions', $body)->assertCreated();

    expect(CustomerInteraction::count())->toBe(2);
});

test('removing a favorite is recorded only when one was removed', function () {
    $this->actingAs($this->customer)->putJson("/api/customer/restaurants/{$this->restaurant->id}/favorite")->assertCreated();
    $this->actingAs($this->customer)->deleteJson("/api/customer/restaurants/{$this->restaurant->id}/favorite")->assertOk();
    $this->travel(1)->minutes();
    $this->actingAs($this->customer)->deleteJson("/api/customer/restaurants/{$this->restaurant->id}/favorite")->assertOk();

    expect(CustomerInteraction::where('type', InteractionType::FavoriteRemoved)->count())->toBe(1);
});

test('searches are resolved to a food category and municipality', function () {
    $this->actingAs($this->customer)->getJson('/api/customer/restaurants?search='.urlencode('Grilled Chicken Gloria'))->assertOk();

    expect(CustomerInteraction::sole())
        ->type->toBe(InteractionType::Search)
        ->search_query->toBe('grilled chicken gloria')
        ->food_category_id->toBe($this->chicken->id)
        ->municipality->toBe('gloria');
});

test('a search for a dish name resolves to the dish’s category', function () {
    $this->actingAs($this->customer)->getJson('/api/customer/restaurants?search=inasal')->assertOk();

    expect(CustomerInteraction::sole()->food_category_id)->toBe($this->chicken->id);
});

test('a word inside a category name resolves to that category', function () {
    $this->actingAs($this->customer)->getJson('/api/customer/restaurants?search=noodles')->assertOk();

    expect(CustomerInteraction::sole()->food_category_id)->toBe(FoodCategory::where('slug', 'noodles-and-pasta')->value('id'));
});

test('repeating a search within ten minutes is stored once', function () {
    $this->actingAs($this->customer)->getJson('/api/customer/restaurants?search=chicken')->assertOk();
    $this->actingAs($this->customer)->getJson('/api/customer/restaurants?search=chicken&sort=name')->assertOk();
    $this->travel(11)->minutes();
    $this->actingAs($this->customer)->getJson('/api/customer/restaurants?search=chicken')->assertOk();

    expect(CustomerInteraction::where('type', InteractionType::Search)->count())->toBe(2);
});

test('filtering Browse by municipality records a location search', function () {
    $this->actingAs($this->customer)->getJson('/api/customer/restaurants?municipality=bansud')->assertOk();
    $this->actingAs($this->customer)->getJson('/api/customer/restaurants?municipality=bansud&page=2')->assertOk();

    expect(CustomerInteraction::sole())
        ->type->toBe(InteractionType::LocationSearch)
        ->source->toBe(InteractionSource::Browse)
        ->municipality->toBe('bansud');
});

test('behavioural events leave the owner engagement analytics unchanged', function () {
    $owner = User::factory()->restaurantOwner()->create();
    $this->restaurant->forceFill(['owner_id' => $owner->id])->save();

    $before = $this->actingAs($owner)->getJson('/api/owner/analytics/engagement?days=7')->assertOk()->json('data');

    foreach (['restaurant_link_click', 'restaurant_menu_view', 'map_interaction'] as $type) {
        postInteraction(['restaurant_id' => $this->restaurant->id, 'type' => $type, 'source' => 'restaurant_page'])->assertCreated();
    }

    $after = $this->actingAs($owner)->getJson('/api/owner/analytics/engagement?days=7')->assertOk()->json('data');

    expect($after['totals'])->toBe($before['totals'])
        ->and($after['sources'] ?? null)->toBe($before['sources'] ?? null)
        ->and($after['daily'])->toBe($before['daily']);
});

test('the admin dashboard keeps counting the original interaction types', function () {
    $admin = User::factory()->admin()->create();
    postInteraction(['restaurant_id' => $this->restaurant->id, 'type' => 'restaurant_view'])->assertCreated();
    postInteraction(['restaurant_id' => $this->restaurant->id, 'type' => 'restaurant_link_click'])->assertCreated();
    postInteraction(['type' => 'location_browse', 'municipality' => 'roxas'])->assertCreated();

    $engagement = $this->actingAs($admin)->getJson('/api/admin/analytics/engagement')->assertOk()->json('data');

    expect(array_column($engagement['types'], 'key'))->toBe(array_map(fn (InteractionType $type) => $type->value, InteractionType::dashboard()))
        ->and($engagement['total'])->toBe(1);
});
