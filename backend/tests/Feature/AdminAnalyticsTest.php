<?php

use App\Models\CustomerInteraction;
use App\Models\FoodCategory;
use App\Models\MenuItem;
use App\Models\RecommendationLog;
use App\Models\Restaurant;
use App\Models\Review;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\FoodCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/*
 * Whole-number rates come back as JSON integers (e.g. a 100.0% change is `100`).
 */

/** A local (Asia/Manila) time as the UTC instant the database stores. */
function manila(string $time): CarbonImmutable
{
    return CarbonImmutable::parse($time, 'Asia/Manila')->utc();
}

function category(string $slug): FoodCategory
{
    return FoodCategory::where('slug', $slug)->sole();
}

/**
 * @param  list<string>  $categories
 */
function customerPreferring(?string $location, string $budget, array $categories, bool $completed = true): User
{
    $customer = User::factory()->create();
    $preference = $customer->preference()->create(['budget_range' => $budget, 'preferred_location' => $location, 'is_completed' => $completed]);
    $preference->categories()->sync(FoodCategory::whereIn('slug', $categories)->pluck('id'));

    return $customer;
}

beforeEach(function () {
    $this->seed(FoodCategorySeeder::class);
    // Saturday 14 November 2026, noon in Oriental Mindoro. The default range is 16 Oct – 14 Nov;
    // the previous period is 16 Sep – 15 Oct.
    $this->travelTo(manila('2026-11-14 12:00'));
    $this->admin = User::factory()->admin()->create();
});

test('summary cards report totals, additions in the range and change against the previous period', function () {
    $early = User::factory()->create(['created_at' => manila('2026-09-01 10:00')]);
    User::factory()->create(['created_at' => manila('2026-09-20 10:00')]);
    $recent = User::factory()->create(['created_at' => manila('2026-11-01 10:00')]);
    $latest = User::factory()->create(['created_at' => manila('2026-11-10 10:00')]);
    User::factory()->restaurantOwner()->create();

    $current = Restaurant::factory()->create();
    Restaurant::factory()->create(['created_at' => manila('2026-09-20 10:00')]);
    Restaurant::factory()->create()->delete();
    MenuItem::factory()->for($current)->create();

    CustomerInteraction::factory()->count(3)->for($current)->create(['user_id' => null]);
    CustomerInteraction::factory()->for($current)->create(['user_id' => null, 'created_at' => manila('2026-10-01 10:00')]);

    Review::factory()->for($current)->for($early)->create(['rating' => 4]);
    Review::factory()->for($current)->for($recent)->create(['rating' => 2]);
    Review::factory()->for($current)->for($latest)->create(['rating' => 5, 'hidden_at' => now()]);

    RecommendationLog::forceCreate(['context' => 'discover', 'results' => [], 'results_count' => 3]);
    RecommendationLog::forceCreate(['context' => 'discover', 'results' => [], 'results_count' => 2, 'created_at' => manila('2026-10-01 10:00')]);

    $this->actingAs($this->admin)->getJson('/api/admin/analytics/summary')
        ->assertOk()
        ->assertJsonPath('filters.from', '2026-10-16')
        ->assertJsonPath('filters.to', '2026-11-14')
        ->assertJsonPath('data.customers', ['total' => 4, 'current' => 2, 'previous' => 1, 'change' => 100])
        ->assertJsonPath('data.restaurants.total', 2)
        ->assertJsonPath('data.restaurants.change', 0)
        ->assertJsonPath('data.menu_items', ['total' => 1, 'current' => 1, 'previous' => 0, 'change' => null])
        ->assertJsonPath('data.interactions', ['total' => 4, 'current' => 3, 'previous' => 1, 'change' => 200])
        ->assertJsonPath('data.reviews.total', 2)
        ->assertJsonPath('data.reviews.average_rating', 3)
        ->assertJsonPath('data.recommendations.total', 5)
        ->assertJsonPath('data.recommendations.change', 50)
        ->assertJsonPath('data.recommendations.lists', 1);
});

test('registrations are grouped by local day, week, month or year', function () {
    // 04:00 on 14 Nov in Manila, but still 13 Nov in UTC.
    User::factory()->create(['created_at' => CarbonImmutable::parse('2026-11-13 20:00', 'UTC')]);
    User::factory()->create(['created_at' => CarbonImmutable::parse('2026-11-13 15:00', 'UTC')]);
    User::factory()->create(['created_at' => manila('2026-11-02 09:00')]);

    $daily = $this->actingAs($this->admin)->getJson('/api/admin/analytics/registrations?from=2026-11-08&to=2026-11-14&interval=day')
        ->assertOk()
        ->assertJsonCount(7, 'data.series')
        ->assertJsonPath('data.total', 2);
    expect($daily->json('data.series.6'))->toMatchArray(['key' => '2026-11-14', 'customers' => 1])
        ->and($daily->json('data.series.5'))->toMatchArray(['key' => '2026-11-13', 'customers' => 1]);

    $weekly = $this->actingAs($this->admin)->getJson('/api/admin/analytics/registrations?from=2026-11-01&to=2026-11-14&interval=week')->assertOk();
    expect($weekly->json('data.series'))->toBe([
        ['key' => '2026-10-26', 'start' => '2026-11-01', 'end' => '2026-11-01', 'customers' => 0],
        ['key' => '2026-11-02', 'start' => '2026-11-02', 'end' => '2026-11-08', 'customers' => 1],
        ['key' => '2026-11-09', 'start' => '2026-11-09', 'end' => '2026-11-14', 'customers' => 2],
    ]);

    $this->actingAs($this->admin)->getJson('/api/admin/analytics/registrations?from=2026-01-01&to=2026-11-14&interval=month')
        ->assertOk()
        ->assertJsonCount(11, 'data.series')
        ->assertJsonPath('data.series.10.customers', 3);

    $this->actingAs($this->admin)->getJson('/api/admin/analytics/registrations?from=2024-01-01&to=2026-11-14&interval=year')
        ->assertOk()
        ->assertJsonCount(3, 'data.series');
});

test('municipality and category filters narrow restaurants, customers and interactions', function () {
    $seafood = category('seafood');
    $gloriaSeafood = Restaurant::factory()->create(['municipality' => 'gloria']);
    $gloriaSeafood->categories()->attach($seafood);
    $bansud = Restaurant::factory()->create(['municipality' => 'bansud']);
    MenuItem::factory()->for($bansud)->create(['food_category_id' => $seafood->id]);
    Restaurant::factory()->create(['municipality' => 'gloria']);

    customerPreferring('gloria', '100_200', ['seafood']);
    customerPreferring('bansud', '100_200', ['noodles-and-pasta']);

    CustomerInteraction::factory()->count(2)->for($gloriaSeafood)->create();
    CustomerInteraction::factory()->for($bansud)->create();
    CustomerInteraction::factory()->create(['restaurant_id' => null, 'type' => 'search', 'search_query' => 'tilapia']);

    $distribution = $this->actingAs($this->admin)->getJson("/api/admin/analytics/restaurants?category={$seafood->id}")->assertOk();
    $byMunicipality = collect($distribution->json('data.municipalities'))->keyBy('municipality');
    expect($byMunicipality)->toHaveCount(7)
        ->and($byMunicipality['gloria'])->toMatchArray(['restaurants' => 1, 'customers_preferring' => 1])
        ->and($byMunicipality['bansud'])->toMatchArray(['restaurants' => 1, 'customers_preferring' => 0]);

    // The municipality filter highlights a bar instead of removing the others.
    $highlighted = $this->actingAs($this->admin)->getJson('/api/admin/analytics/restaurants?municipality=gloria')->assertOk()->assertJsonPath('data.highlight', 'gloria');
    expect(collect($highlighted->json('data.municipalities'))->firstWhere('municipality', 'gloria')['restaurants'])->toBe(2);

    $this->actingAs($this->admin)->getJson('/api/admin/analytics/summary?municipality=gloria')
        ->assertOk()
        ->assertJsonPath('filters.municipality_label', 'Gloria')
        ->assertJsonPath('data.restaurants.total', 2)
        ->assertJsonPath('data.customers.total', 1)
        ->assertJsonPath('data.interactions.total', 2);

    $this->actingAs($this->admin)->getJson("/api/admin/analytics/summary?category={$seafood->id}")
        ->assertOk()
        ->assertJsonPath('data.restaurants.total', 2)
        ->assertJsonPath('data.menu_items.total', 1)
        ->assertJsonPath('data.interactions.total', 3);

    $this->actingAs($this->admin)->getJson('/api/admin/analytics/engagement')
        ->assertOk()
        ->assertJsonPath('data.total', 4)
        ->assertJsonPath('data.searches_excluded', false)
        ->assertJsonPath('data.top_searches.0', ['query' => 'tilapia', 'value' => 1]);

    $this->actingAs($this->admin)->getJson('/api/admin/analytics/engagement?municipality=bansud')
        ->assertOk()
        ->assertJsonPath('data.total', 1)
        ->assertJsonPath('data.searches_excluded', true)
        ->assertJsonPath('data.top_searches', []);
});

test('engagement is split by interaction type with previous period totals', function () {
    $restaurant = Restaurant::factory()->create();
    CustomerInteraction::factory()->count(2)->for($restaurant)->create(['created_at' => manila('2026-11-14 08:00')]);
    CustomerInteraction::factory()->for($restaurant)->create(['type' => 'favorite_added', 'created_at' => manila('2026-11-13 08:00')]);
    CustomerInteraction::factory()->for($restaurant)->create(['created_at' => manila('2026-10-10 08:00')]);

    $response = $this->actingAs($this->admin)->getJson('/api/admin/analytics/engagement?from=2026-11-13&to=2026-11-14')->assertOk();
    $types = collect($response->json('data.types'))->keyBy('key');

    expect($types['restaurant_view'])->toMatchArray(['total' => 2, 'previous_total' => 0])
        ->and($types['favorite_added']['total'])->toBe(1)
        ->and($response->json('data.series'))->toBe([
            ['key' => '2026-11-13', 'start' => '2026-11-13', 'end' => '2026-11-13', 'restaurant_view' => 0, 'menu_item_click' => 0, 'recommendation_click' => 0, 'search' => 0, 'favorite_added' => 1, 'review_posted' => 0],
            ['key' => '2026-11-14', 'start' => '2026-11-14', 'end' => '2026-11-14', 'restaurant_view' => 2, 'menu_item_click' => 0, 'recommendation_click' => 0, 'search' => 0, 'favorite_added' => 0, 'review_posted' => 0],
        ]);
});

test('food preferences and budgets come from completed customer preferences', function () {
    customerPreferring('gloria', '100_200', ['seafood']);
    customerPreferring('bansud', '100_200', ['noodles-and-pasta']);
    customerPreferring('gloria', 'above_500', ['seafood', 'noodles-and-pasta']);
    customerPreferring('gloria', 'below_100', ['seafood'], completed: false);

    $all = $this->actingAs($this->admin)->getJson('/api/admin/analytics/food-preferences')->assertOk()->assertJsonPath('data.customers_with_preferences', 3);
    expect(collect($all->json('data.categories'))->firstWhere('name', 'Seafood'))->toMatchArray(['value' => 2, 'share' => 66.7]);

    $gloria = $this->actingAs($this->admin)->getJson('/api/admin/analytics/food-preferences?municipality=gloria')->assertOk()->assertJsonPath('data.customers_with_preferences', 2);
    expect(collect($gloria->json('data.categories'))->firstWhere('name', 'Seafood'))->toMatchArray(['value' => 2, 'share' => 100]);

    $budgets = $this->actingAs($this->admin)->getJson('/api/admin/analytics/budgets')
        ->assertOk()
        ->assertJsonPath('data.total', 3)
        ->assertJsonPath('data.most_common', '₱100–₱200');
    expect(collect($budgets->json('data.ranges'))->pluck('customers', 'value')->all())
        ->toBe(['below_100' => 0, '100_200' => 2, '201_300' => 0, '301_500' => 0, 'above_500' => 1]);

    $noodles = category('noodles-and-pasta');
    $this->actingAs($this->admin)->getJson("/api/admin/analytics/budgets?category={$noodles->id}")
        ->assertOk()
        ->assertJsonPath('data.total', 2);
});

test('popular dishes are counted from recommendation logs and dish clicks', function () {
    $seafood = category('seafood');
    $gloria = Restaurant::factory()->create(['municipality' => 'gloria']);
    $roxas = Restaurant::factory()->create(['municipality' => 'roxas']);
    $tilapia = MenuItem::factory()->for($gloria)->create(['name' => 'Grilled tilapia', 'food_category_id' => $seafood->id]);
    $pancit = MenuItem::factory()->for($roxas)->create(['name' => 'Pancit']);

    RecommendationLog::forceCreate(['context' => 'discover', 'results_count' => 2, 'results' => [
        ['restaurant_id' => $gloria->id, 'dish_ids' => [$tilapia->id]],
        ['restaurant_id' => $roxas->id, 'dish_ids' => [$pancit->id]],
    ]]);
    RecommendationLog::forceCreate(['context' => 'chatbot', 'results_count' => 1, 'results' => [['restaurant_id' => $gloria->id, 'dish_ids' => [$tilapia->id]]]]);
    // Logged before dish tracking existed.
    RecommendationLog::forceCreate(['context' => 'discover', 'results_count' => 1, 'results' => [['restaurant_id' => $gloria->id]]]);
    // Outside the range.
    RecommendationLog::forceCreate(['context' => 'discover', 'results_count' => 1, 'results' => [['restaurant_id' => $roxas->id, 'dish_ids' => [$pancit->id]]], 'created_at' => manila('2026-01-01 10:00')]);

    CustomerInteraction::factory()->for($roxas)->create(['type' => 'menu_item_click', 'menu_item_id' => $pancit->id]);
    CustomerInteraction::factory()->for($gloria)->create(['type' => 'recommendation_click']);

    $this->actingAs($this->admin)->getJson('/api/admin/analytics/recommendations')
        ->assertOk()
        ->assertJsonPath('data.recommended_dishes.0.name', 'Grilled tilapia')
        ->assertJsonPath('data.recommended_dishes.0.value', 2)
        ->assertJsonPath('data.recommended_dishes.0.category', 'Seafood')
        ->assertJsonPath('data.recommended_dishes.1', fn ($dish) => $dish['name'] === 'Pancit' && $dish['value'] === 1)
        ->assertJsonPath('data.clicked_dishes.0.name', 'Pancit')
        ->assertJsonPath('data.stats.lists_generated', 3)
        ->assertJsonPath('data.stats.lists_with_dish_data', 2)
        ->assertJsonPath('data.stats.restaurants_shown', 4)
        ->assertJsonPath('data.stats.click_through_rate', 25)
        ->assertJsonPath('data.stats.by_context.1.shown', 1);

    $this->actingAs($this->admin)->getJson('/api/admin/analytics/recommendations?municipality=roxas')
        ->assertOk()
        ->assertJsonCount(1, 'data.recommended_dishes')
        ->assertJsonPath('data.recommended_dishes.0.name', 'Pancit')
        ->assertJsonPath('data.stats.lists_generated', 1)
        ->assertJsonPath('data.stats.restaurants_shown', 1);

    $this->actingAs($this->admin)->getJson("/api/admin/analytics/recommendations?category={$seafood->id}")
        ->assertOk()
        ->assertJsonCount(1, 'data.recommended_dishes')
        ->assertJsonPath('data.recommended_dishes.0.name', 'Grilled tilapia');

    $this->actingAs($this->admin)->getJson('/api/admin/analytics/summary?municipality=gloria')
        ->assertOk()
        ->assertJsonPath('data.recommendations.total', 3)
        ->assertJsonPath('data.recommendations.lists', 3);
});

test('ratings report the average, star distribution and trend of visible reviews', function () {
    $restaurant = Restaurant::factory()->create();
    Review::factory()->for($restaurant)->create(['rating' => 5, 'created_at' => manila('2026-11-14 09:00')]);
    Review::factory()->for($restaurant)->create(['rating' => 4, 'created_at' => manila('2026-11-14 09:00')]);
    Review::factory()->for($restaurant)->create(['rating' => 4, 'created_at' => manila('2026-11-13 09:00')]);
    Review::factory()->for($restaurant)->create(['rating' => 1, 'created_at' => manila('2026-11-12 09:00')]);
    Review::factory()->for($restaurant)->create(['rating' => 1, 'created_at' => manila('2026-11-14 09:00'), 'hidden_at' => now()]);

    $this->actingAs($this->admin)->getJson('/api/admin/analytics/ratings?from=2026-11-13&to=2026-11-14')
        ->assertOk()
        ->assertJsonPath('data.average', 4.33)
        ->assertJsonPath('data.count', 3)
        ->assertJsonPath('data.previous_average', 1)
        ->assertJsonPath('data.previous_count', 1)
        ->assertJsonPath('data.overall_average', 3.5)
        ->assertJsonPath('data.distribution.0', ['rating' => 5, 'reviews' => 1])
        ->assertJsonPath('data.distribution.1', ['rating' => 4, 'reviews' => 2])
        ->assertJsonPath('data.trend.0', ['key' => '2026-11-13', 'start' => '2026-11-13', 'end' => '2026-11-13', 'reviews' => 1, 'average' => 4])
        ->assertJsonPath('data.trend.1.average', 4.5);
});

test('top restaurants are ranked, sortable and paginated', function () {
    $busy = Restaurant::factory()->create(['name' => 'Busy Grill']);
    $quiet = Restaurant::factory()->create(['name' => 'Quiet Cafe']);
    Restaurant::factory()->count(4)->sequence(fn ($sequence) => ['name' => 'Zeta '.$sequence->index])->create();

    CustomerInteraction::factory()->count(3)->for($busy)->create();
    CustomerInteraction::factory()->for($quiet)->create();
    Review::factory()->for($busy)->create(['rating' => 5]);
    Review::factory()->for($quiet)->create(['rating' => 3]);
    User::factory()->create()->favoriteRestaurants()->attach($busy);
    RecommendationLog::forceCreate(['context' => 'discover', 'results_count' => 2, 'results' => [['restaurant_id' => $quiet->id], ['restaurant_id' => $busy->id]]]);
    RecommendationLog::forceCreate(['context' => 'discover', 'results_count' => 1, 'results' => [['restaurant_id' => $quiet->id]]]);

    $this->actingAs($this->admin)->getJson('/api/admin/analytics/top-restaurants?per_page=5')
        ->assertOk()
        ->assertJsonPath('meta', ['current_page' => 1, 'last_page' => 2, 'per_page' => 5, 'total' => 6])
        ->assertJsonPath('data.0', fn ($row) => $row['rank'] === 1 && $row['name'] === 'Busy Grill' && $row['engagement'] === 3 && $row['rating'] === 5 && $row['favorites'] === 1 && $row['recommendations'] === 1)
        ->assertJsonPath('data.1.name', 'Quiet Cafe')
        ->assertJsonPath('data.1.recommendations', 2);

    $this->actingAs($this->admin)->getJson('/api/admin/analytics/top-restaurants?per_page=5&page=2')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.rank', 6);

    $this->actingAs($this->admin)->getJson('/api/admin/analytics/top-restaurants?sort=recommendations')->assertOk()->assertJsonPath('data.0.name', 'Quiet Cafe');

    // Unrated restaurants stay last whichever way ratings are sorted.
    $ascending = $this->actingAs($this->admin)->getJson('/api/admin/analytics/top-restaurants?sort=rating&direction=asc')->assertOk();
    expect(collect($ascending->json('data'))->pluck('name')->take(2)->all())->toBe(['Quiet Cafe', 'Busy Grill'])
        ->and($ascending->json('data.5.rating'))->toBeNull();
});

test('invalid or oversized filters are rejected', function (string $query, string $field) {
    $this->actingAs($this->admin)->getJson("/api/admin/analytics/summary?{$query}")->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    'future end date' => ['to=2026-11-15', 'to'],
    'end before start' => ['from=2026-11-10&to=2026-11-01', 'to'],
    'unknown municipality' => ['municipality=pola', 'municipality'],
    'unknown category' => ['category=9999', 'category'],
    'unknown interval' => ['interval=hour', 'interval'],
    'daily view over a year' => ['from=2025-01-01&to=2026-11-14&interval=day', 'interval'],
    'range over five years' => ['from=2020-01-01&to=2026-11-14&interval=year', 'from'],
]);

test('only administrators can open the analytics endpoints', function () {
    $this->getJson('/api/admin/analytics/summary')->assertUnauthorized();
    $this->actingAs(User::factory()->restaurantOwner()->create())->getJson('/api/admin/analytics/ratings')->assertForbidden();
    $this->actingAs(User::factory()->create())->getJson('/api/admin/analytics/batch?sections=summary')->assertForbidden();
});

test('the batch endpoint returns several sections exactly as their own endpoints do', function () {
    $gloria = Restaurant::factory()->create(['municipality' => 'gloria']);
    $dish = MenuItem::factory()->for($gloria)->create();
    customerPreferring('gloria', '100_200', ['seafood']);
    CustomerInteraction::factory()->count(2)->for($gloria)->create(['user_id' => null]);
    Review::factory()->for($gloria)->create(['rating' => 4]);
    RecommendationLog::forceCreate(['context' => 'discover', 'results_count' => 1, 'results' => [['restaurant_id' => $gloria->id, 'dish_ids' => [$dish->id]]]]);

    $sections = ['summary', 'registrations', 'restaurants', 'food-preferences', 'recommendations', 'engagement', 'budgets', 'ratings'];
    $query = 'from=2026-10-01&to=2026-11-14&interval=week&municipality=gloria';

    $batch = $this->actingAs($this->admin)->getJson('/api/admin/analytics/batch?sections='.implode(',', $sections).'&'.$query)
        ->assertOk()
        ->assertJsonPath('errors', [])
        ->assertJsonPath('filters.municipality', 'gloria');

    foreach ($sections as $section) {
        $single = $this->actingAs($this->admin)->getJson("/api/admin/analytics/{$section}?{$query}")->assertOk();
        expect($batch->json("data.{$section}"))->toEqual($single->json('data'));
    }
});

test('the batch endpoint rejects unknown, repeated or missing sections', function (string $query, string $field) {
    $this->actingAs($this->admin)->getJson("/api/admin/analytics/batch?{$query}")->assertUnprocessable()->assertJsonValidationErrorFor($field);
})->with([
    'missing' => ['', 'sections'],
    'unknown' => ['sections=summary,top-restaurants', 'sections.1'],
    'repeated' => ['sections=summary,summary', 'sections.1'],
]);

test('each recommendation log also stores one row per restaurant and dish shown', function () {
    $first = Restaurant::factory()->create();
    $second = Restaurant::factory()->create();
    $dishes = MenuItem::factory()->count(2)->for($first)->create();

    $log = RecommendationLog::forceCreate(['context' => 'chatbot', 'results_count' => 2, 'results' => [
        ['restaurant_id' => $first->id, 'dish_ids' => $dishes->pluck('id')->all()],
        ['restaurant_id' => $second->id],
    ]]);

    $this->assertDatabaseHas('recommendation_log_items', ['recommendation_log_id' => $log->id, 'restaurant_id' => $first->id, 'position' => 1, 'context' => 'chatbot', 'has_dish_data' => true]);
    $this->assertDatabaseHas('recommendation_log_items', ['recommendation_log_id' => $log->id, 'restaurant_id' => $second->id, 'position' => 2, 'has_dish_data' => false]);
    $this->assertDatabaseCount('recommendation_log_dishes', 2);
    $this->assertDatabaseHas('recommendation_log_dishes', ['recommendation_log_id' => $log->id, 'restaurant_id' => $first->id, 'menu_item_id' => $dishes[1]->id]);
});
