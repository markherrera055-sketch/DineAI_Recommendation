<?php

use App\Models\FoodCategory;
use App\Models\MenuItem;
use App\Models\RecommendationLog;
use App\Models\Restaurant;
use App\Models\Review;
use App\Models\User;
use App\Services\Recommendations\PreferenceRetriever;
use App\Services\Recommendations\RecommendationEngine;
use Database\Seeders\FoodCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(FoodCategorySeeder::class);
});

/**
 * @param  list<string>  $categories  category slugs
 * @param  array<string, mixed>  $preferences
 */
function customerWithPreferences(array $categories, string $budget = '100_200', ?string $location = 'bongabong', array $preferences = []): User
{
    $customer = User::factory()->create();
    $preference = $customer->preference()->create([
        'budget_range' => $budget,
        'preferred_location' => $location,
        'is_completed' => true,
        ...$preferences,
    ]);
    $preference->categories()->sync(FoodCategory::whereIn('slug', $categories)->pluck('id'));

    return $customer;
}

/**
 * @param  list<string>  $categories
 * @param  list<array{0: string, 1: float, 2?: bool, 3?: array<string, mixed>}>  $dishes
 */
function recommendable(string $name, string $municipality, array $categories, array $dishes, array $attributes = []): Restaurant
{
    $restaurant = Restaurant::factory()->create(['name' => $name, 'municipality' => $municipality, ...$attributes]);
    $restaurant->categories()->sync(FoodCategory::whereIn('slug', $categories)->pluck('id'));

    foreach ($dishes as $dish) {
        MenuItem::factory()->for($restaurant)->create([
            'name' => $dish[0],
            'price' => $dish[1],
            'is_available' => $dish[2] ?? true,
            ...($dish[3] ?? []),
        ]);
    }

    return $restaurant;
}

test('the discover feed ranks restaurants that match the saved preferences first', function () {
    $customer = customerWithPreferences(['seafood'], '100_200', 'bongabong');

    recommendable('Far Pasta House', 'bulalacao', ['noodles-and-pasta'], [['Carbonara', 180]]);
    recommendable('Bongabong Seafood', 'bongabong', ['seafood'], [['Grilled tilapia', 150], ['Shrimp sinigang', 190]]);
    recommendable('Gloria Seafood', 'gloria', ['seafood'], [['Fish fillet', 160]]);

    $response = $this->actingAs($customer)->getJson('/api/customer/discover')->assertOk();

    expect(collect($response->json('recommendations'))->pluck('restaurant.name')->all())
        ->toBe(['Bongabong Seafood', 'Gloria Seafood', 'Far Pasta House']);

    $top = $response->json('recommendations.0');
    expect($top['match'])->toBe(100)
        ->and(collect($top['reasons'])->pluck('factor')->all())->toContain('category', 'budget', 'location', 'rating')
        ->and(collect($top['reasons'])->firstWhere('factor', 'category')['text'])->toBe('Serves Seafood — your preferred category')
        ->and(collect($top['reasons'])->firstWhere('factor', 'location')['text'])->toBe('In Bongabong, your preferred municipality')
        ->and(collect($top['reasons'])->firstWhere('factor', 'rating')['text'])->toBe('New on DineAI — not rated yet')
        ->and($top['dishes'][0]['name'])->toBe('Grilled tilapia');

    expect($response->json('recommendations.2.match'))->toBeLessThan($response->json('recommendations.1.match'));
});

test('eligibility filtering excludes unavailable dishes, hidden restaurants and dishes over budget', function () {
    $customer = customerWithPreferences(['chicken'], '100_200');

    recommendable('Only sold out', 'bongabong', ['chicken'], [['Inasal', 150, false]]);
    recommendable('Too expensive', 'bongabong', ['chicken'], [['Whole lechon manok', 650]]);
    $suspended = recommendable('Suspended grill', 'bongabong', ['chicken'], [['Wings', 150]]);
    $suspended->forceFill(['status' => 'suspended'])->save();
    recommendable('Archived grill', 'bongabong', ['chicken'], [['Wings', 150]])->delete();
    $pendingOwner = User::factory()->restaurantOwner()->pending()->create();
    recommendable('Pending owner grill', 'bongabong', ['chicken'], [['Wings', 150]], ['owner_id' => $pendingOwner->id]);
    recommendable('Pola grill', 'pola', ['chicken'], [['Wings', 150]]);
    recommendable('Eligible grill', 'bongabong', ['chicken'], [['Pecho', 180], ['Family bucket', 700]]);

    $response = $this->actingAs($customer)->getJson('/api/customer/discover')->assertOk();

    expect(collect($response->json('recommendations'))->pluck('restaurant.name')->all())->toBe(['Eligible grill'])
        ->and($response->json('recommendations.0.dishes'))->toHaveCount(1)
        ->and($response->json('recommendations.0.dishes.0.name'))->toBe('Pecho');
});

test('a cheaper dish still fits a higher budget, and above ₱500 has no price cap', function () {
    recommendable('Budget eats', 'bongabong', ['rice-meals'], [['Tapsilog', 95]]);
    recommendable('Fine dining', 'bongabong', ['beef'], [['Steak', 850]]);

    $mid = customerWithPreferences(['rice-meals'], '201_300');
    $big = customerWithPreferences(['beef'], 'above_500');

    expect(collect($this->actingAs($mid)->getJson('/api/customer/discover')->json('recommendations'))->pluck('restaurant.name')->all())
        ->toBe(['Budget eats']);
    expect(collect($this->actingAs($big)->getJson('/api/customer/discover')->json('recommendations'))->pluck('restaurant.name')->all())
        ->toBe(['Fine dining', 'Budget eats']);
});

test('new restaurants without ratings are recommended and well rated restaurants rank higher', function () {
    $customer = customerWithPreferences(['seafood'], '100_200', null);

    $rated = recommendable('Rated seafood', 'roxas', ['seafood'], [['Fish', 150]]);
    recommendable('New seafood', 'roxas', ['seafood'], [['Fish', 150]]);
    $poor = recommendable('Poor seafood', 'roxas', ['seafood'], [['Fish', 150]]);
    Review::factory()->count(3)->for($rated)->create(['rating' => 5]);
    Review::factory()->count(3)->for($poor)->create(['rating' => 1]);

    $response = $this->actingAs($customer)->getJson('/api/customer/discover')->assertOk();

    expect(collect($response->json('recommendations'))->pluck('restaurant.name')->all())->toBe(['Rated seafood', 'New seafood', 'Poor seafood'])
        // Ratings rank but never change the preference match.
        ->and(collect($response->json('recommendations'))->pluck('match')->unique()->all())->toBe([100]);
});

test('hidden reviews do not count toward the rating used for ranking', function () {
    $customer = customerWithPreferences(['seafood'], '100_200', null);
    $restaurant = recommendable('Seafood place', 'roxas', ['seafood'], [['Fish', 150]]);
    Review::factory()->for($restaurant)->create(['rating' => 5]);
    Review::factory()->for($restaurant)->create(['rating' => 1])->forceFill(['hidden_at' => now()])->save();

    $this->actingAs($customer)->getJson('/api/customer/discover')
        ->assertJsonPath('recommendations.0.restaurant.rating.average', 5)
        ->assertJsonPath('recommendations.0.restaurant.rating.count', 1);
});

test('dish attributes and saved favorites influence the match', function () {
    $customer = customerWithPreferences(['filipino-food'], '100_200', null, ['food_attributes' => ['spicy']]);

    recommendable('Mild kitchen', 'gloria', ['filipino-food'], [['Tinola', 150]]);
    recommendable('Spicy kitchen', 'gloria', ['filipino-food'], [['Bicol express', 160, true, ['food_attributes' => ['spicy']]]]);

    $response = $this->actingAs($customer)->getJson('/api/customer/discover')->assertOk();

    expect($response->json('recommendations.0.restaurant.name'))->toBe('Spicy kitchen')
        ->and(collect($response->json('recommendations.0.reasons'))->firstWhere('factor', 'attributes')['text'])->toBe('Has spicy dishes');

    // Saving a Seafood restaurant teaches the engine about Seafood.
    $seafood = recommendable('Seafood shack', 'gloria', ['seafood'], [['Fish', 150]]);
    $customer->favoriteRestaurants()->attach($seafood);

    $profile = app(PreferenceRetriever::class)->forCustomer($customer);
    expect($profile->learnedCategoryIds)->toBe([FoodCategory::where('slug', 'seafood')->value('id')]);
});

test('distance is measured from the device location when it is inside the district', function () {
    $customer = customerWithPreferences(['seafood'], '100_200', 'bulalacao');
    recommendable('Pinamalayan seafood', 'pinamalayan', ['seafood'], [['Fish', 150]], ['latitude' => 13.0350, 'longitude' => 121.4890]);
    recommendable('Bulalacao seafood', 'bulalacao', ['seafood'], [['Fish', 150]], ['latitude' => 12.3236, 'longitude' => 121.3437]);

    $nearPinamalayan = $this->actingAs($customer)->getJson('/api/customer/discover?latitude=13.0300&longitude=121.4850')->assertOk();
    expect($nearPinamalayan->json('recommendations.0.restaurant.name'))->toBe('Pinamalayan seafood')
        ->and($nearPinamalayan->json('meta.used_device_location'))->toBeTrue()
        ->and(collect($nearPinamalayan->json('recommendations.0.reasons'))->firstWhere('factor', 'location')['text'])->toBe('Less than 1 km from your location');

    // Manila is outside the district, so the saved municipality is used instead.
    $manila = $this->actingAs($customer)->getJson('/api/customer/discover?latitude=14.5995&longitude=120.9842')->assertOk();
    expect($manila->json('recommendations.0.restaurant.name'))->toBe('Bulalacao seafood')
        ->and($manila->json('meta.device_location_ignored'))->toBeTrue();
});

test('each feed is recorded for recommendation analytics without personal details', function () {
    $customer = customerWithPreferences(['seafood']);
    $restaurant = recommendable('Seafood place', 'bongabong', ['seafood'], [['Fish', 150]]);

    $this->actingAs($customer)->getJson('/api/customer/discover')->assertOk();

    $log = RecommendationLog::sole();
    expect($log->user_id)->toBe($customer->id)
        ->and($log->context)->toBe('discover')
        ->and($log->results_count)->toBe(1)
        ->and($log->results[0]['restaurant_id'])->toBe($restaurant->id)
        ->and($log->results[0]['dish_ids'])->toBe([$restaurant->menuItems()->sole()->id])
        ->and($log->criteria)->toHaveKeys(['categories', 'max_price', 'municipality'])
        ->and(json_encode($log->criteria))->not->toContain($customer->email);
});

test('the feed is empty, not fake, when nothing is eligible', function () {
    $this->actingAs(customerWithPreferences(['seafood']))
        ->getJson('/api/customer/discover')
        ->assertOk()
        ->assertJsonCount(0, 'recommendations')
        ->assertJsonPath('meta.listed_restaurants', 0);
});

test('the engine applies request filters for the chatbot', function () {
    $customer = customerWithPreferences(['seafood']);
    recommendable('Roxas seafood', 'roxas', ['seafood'], [['Fish', 150]]);
    recommendable('Gloria seafood', 'gloria', ['seafood'], [['Fish', 150]]);

    $profile = app(PreferenceRetriever::class)->forCustomer($customer);
    $results = app(RecommendationEngine::class)->recommend($profile, 5, ['municipality' => 'roxas']);

    expect($results->map(fn ($recommendation) => $recommendation->restaurant->name)->all())->toBe(['Roxas seafood']);
});
