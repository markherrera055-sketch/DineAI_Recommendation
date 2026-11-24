<?php

use App\Enums\BehaviorDimension;
use App\Enums\Municipality;
use App\Models\CustomerInteraction;
use App\Models\FoodCategory;
use App\Models\Restaurant;
use App\Models\User;
use App\Models\UserBehaviorScore;
use App\Services\Recommendations\Behavior\BehaviorProfile;
use App\Services\Recommendations\Behavior\BehaviorProfileReader;
use Database\Seeders\FoodCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/*
 * Implicit-feedback scoring, time decay and immediate profile updates. All interactions
 * here are synthetic test fixtures, never real customer behaviour.
 */

beforeEach(function () {
    $this->seed(FoodCategorySeeder::class);
    $this->travelTo(now()->setTime(12, 0));
    $this->customer = User::factory()->create();
    $this->category = fn (string $slug) => FoodCategory::where('slug', $slug)->value('id');

    $this->grill = Restaurant::factory()->create(['municipality' => Municipality::Gloria]);
    $this->grill->categories()->sync([($this->category)('chicken'), ($this->category)('seafood')]);
    $this->inasal = $this->grill->menuItems()->create(['name' => 'Inasal', 'price' => 150, 'is_available' => true, 'food_category_id' => ($this->category)('chicken')]);

    $this->seafood = Restaurant::factory()->create(['municipality' => Municipality::Roxas]);
    $this->seafood->categories()->sync([($this->category)('seafood')]);
    $this->kinilaw = $this->seafood->menuItems()->create(['name' => 'Kinilaw', 'price' => 180, 'is_available' => true, 'food_category_id' => ($this->category)('seafood')]);
});

function behaviorAct(array $body): void
{
    test()->actingAs(test()->customer)->postJson('/api/customer/interactions', $body)->assertCreated();
}

function behaviorSearch(string $text): void
{
    test()->actingAs(test()->customer)->getJson('/api/customer/restaurants?search='.urlencode($text))->assertOk();
}

function behaviorProfile(): BehaviorProfile
{
    return app(BehaviorProfileReader::class)->forUser(test()->customer);
}

test('a restaurant view adds interest to the restaurant, the categories it serves and its municipality', function () {
    behaviorAct(['restaurant_id' => $this->grill->id, 'type' => 'restaurant_view']);

    // Tagged Chicken and Seafood, but every available dish is Chicken.
    $profile = behaviorProfile();
    expect($profile->score(BehaviorDimension::Restaurant, $this->grill->id))->toEqualWithDelta(2.0, 1e-9)
        ->and($profile->score(BehaviorDimension::Category, ($this->category)('chicken')))->toEqualWithDelta(2.0, 1e-9)
        ->and($profile->score(BehaviorDimension::Category, ($this->category)('seafood')))->toBe(0.0)
        ->and($profile->score(BehaviorDimension::Municipality, 'gloria'))->toEqualWithDelta(1.0, 1e-9);
});

test('a restaurant view is shared among categories by its menu, or by its tags without dishes', function () {
    foreach (['Lobster', 'Crab', 'Shrimp'] as $name) {
        $this->grill->menuItems()->create(['name' => $name, 'price' => 300, 'is_available' => true, 'food_category_id' => ($this->category)('seafood')]);
    }
    $this->grill->menuItems()->create(['name' => 'Hidden', 'price' => 300, 'is_available' => false, 'food_category_id' => ($this->category)('pork')]);
    $tagged = Restaurant::factory()->create(['municipality' => Municipality::Bansud]);
    $tagged->categories()->sync([($this->category)('beef'), ($this->category)('pork')]);

    behaviorAct(['restaurant_id' => $this->grill->id, 'type' => 'restaurant_view']);
    behaviorAct(['restaurant_id' => $tagged->id, 'type' => 'restaurant_view']);

    $profile = behaviorProfile();
    expect($profile->score(BehaviorDimension::Category, ($this->category)('seafood')))->toEqualWithDelta(1.5, 1e-9)
        ->and($profile->score(BehaviorDimension::Category, ($this->category)('chicken')))->toEqualWithDelta(0.5, 1e-9)
        ->and($profile->score(BehaviorDimension::Category, ($this->category)('beef')))->toEqualWithDelta(1.0, 1e-9)
        ->and($profile->score(BehaviorDimension::Category, ($this->category)('pork')))->toEqualWithDelta(1.0, 1e-9);
});

test('a dish opened from a recommendation counts more than one opened on the menu', function () {
    behaviorAct(['restaurant_id' => $this->grill->id, 'type' => 'menu_item_click', 'menu_item_id' => $this->inasal->id, 'source' => 'discover']);
    behaviorAct(['restaurant_id' => $this->seafood->id, 'type' => 'menu_item_click', 'menu_item_id' => $this->kinilaw->id, 'source' => 'restaurant_page']);

    $profile = behaviorProfile();
    expect($profile->score(BehaviorDimension::MenuItem, $this->inasal->id))->toEqualWithDelta(3.0, 1e-9)
        ->and($profile->score(BehaviorDimension::MenuItem, $this->kinilaw->id))->toEqualWithDelta(2.0, 1e-9)
        ->and($profile->score(BehaviorDimension::Restaurant, $this->grill->id))->toEqualWithDelta(1.5, 1e-9)
        ->and($profile->score(BehaviorDimension::Municipality, 'roxas'))->toEqualWithDelta(1.0, 1e-9);
});

test('interest halves every half-life', function () {
    behaviorAct(['restaurant_id' => $this->grill->id, 'type' => 'restaurant_view']);

    $this->travel(30)->days();
    expect(behaviorProfile()->score(BehaviorDimension::Restaurant, $this->grill->id))->toEqualWithDelta(1.0, 1e-6);

    $this->travel(30)->days();
    expect(behaviorProfile()->score(BehaviorDimension::Restaurant, $this->grill->id))->toEqualWithDelta(0.5, 1e-6);
});

test('a long-faded interest drops out of the profile', function () {
    behaviorAct(['restaurant_id' => $this->grill->id, 'type' => 'restaurant_view']);
    $this->travel(365)->days();

    expect(behaviorProfile()->scores(BehaviorDimension::Restaurant))->toBe([]);
});

test('removing a favorite takes back the interest the favorite added, never below zero', function () {
    $this->actingAs($this->customer)->putJson("/api/customer/restaurants/{$this->seafood->id}/favorite")->assertCreated();
    expect(behaviorProfile()->score(BehaviorDimension::Restaurant, $this->seafood->id))->toEqualWithDelta(5.0, 1e-9);

    $this->travel(1)->minutes();
    $this->actingAs($this->customer)->deleteJson("/api/customer/restaurants/{$this->seafood->id}/favorite")->assertOk();

    expect(behaviorProfile()->scores(BehaviorDimension::Restaurant))->toBe([])
        ->and(UserBehaviorScore::where('dimension', 'restaurant')->sole()->score)->toBe(0.0);
});

test('a review counts by its stars', function (int $rating, float $expected) {
    $this->actingAs($this->customer)->putJson("/api/customer/restaurants/{$this->seafood->id}/review", ['rating' => $rating])->assertCreated();

    expect(UserBehaviorScore::where('dimension', 'restaurant')->value('score') ?? 0.0)->toEqualWithDelta($expected, 1e-9);
})->with([
    'five stars' => [5, 4.0],
    'three stars' => [3, 1.0],
    'one star (nothing positive to learn)' => [1, 0.0],
]);

test('only the first three searches per category a day count', function () {
    foreach (['chicken', 'fried chicken', 'chicken wings', 'grilled chicken', 'chicken curry'] as $text) {
        behaviorSearch($text);
        $this->travel(1)->minutes();
    }

    expect(CustomerInteraction::count())->toBe(5)
        ->and(behaviorProfile()->score(BehaviorDimension::Category, ($this->category)('chicken')))->toEqualWithDelta(3.0, 1e-3);

    $this->travel(1)->days();
    behaviorSearch('chicken');
    expect(UserBehaviorScore::where('dimension', 'category')->sole()->positive_events)->toBe(4);
});

test('a misspelled search still teaches its category, but short or distant words never guess', function () {
    behaviorSearch('seafod');
    behaviorSearch('chiken inasal');
    behaviorSearch('seao');
    behaviorSearch('xyzzyq');

    expect(CustomerInteraction::query()->orderBy('id')->pluck('food_category_id')->all())
        ->toBe([($this->category)('seafood'), ($this->category)('chicken'), null, null]);
});

test('a search that names nothing known teaches nothing', function () {
    behaviorSearch('something nice');

    expect(CustomerInteraction::count())->toBe(1)
        ->and(UserBehaviorScore::count())->toBe(0);
});

test('the profile follows interests as they change over the months', function () {
    // Month 1: chicken.
    foreach (range(1, 6) as $day) {
        behaviorAct(['restaurant_id' => $this->grill->id, 'type' => 'menu_item_click', 'menu_item_id' => $this->inasal->id, 'source' => 'discover']);
        $this->travel(4)->days();
    }
    $monthOne = behaviorProfile();
    expect($monthOne->top(BehaviorDimension::Category, 1))->toBe([(string) ($this->category)('chicken')]);

    // Month 2: seafood.
    foreach (range(1, 6) as $day) {
        behaviorAct(['restaurant_id' => $this->seafood->id, 'type' => 'menu_item_click', 'menu_item_id' => $this->kinilaw->id, 'source' => 'discover']);
        $this->travel(4)->days();
    }
    // Month 3: restaurants in Gloria.
    foreach (range(1, 6) as $day) {
        behaviorAct(['type' => 'location_browse', 'municipality' => 'gloria']);
        $this->travel(4)->days();
    }

    $monthThree = behaviorProfile();
    expect($monthThree->top(BehaviorDimension::Category, 1))->toBe([(string) ($this->category)('seafood')])
        ->and($monthThree->top(BehaviorDimension::Municipality, 1))->toBe(['gloria'])
        ->and($monthThree->score(BehaviorDimension::Category, ($this->category)('chicken')))->toBeGreaterThan(0.0)
        // Chicken's events are 24 days older than seafood's: 2^(-24/30) of its strength is left.
        ->and($monthThree->strength(BehaviorDimension::Category, ($this->category)('chicken')))->toEqualWithDelta(2 ** (-24 / 30), 1e-6);
});

test('live updates equal a rebuild from the stored interactions', function () {
    behaviorAct(['restaurant_id' => $this->grill->id, 'type' => 'restaurant_view']);
    $this->travel(3)->days();
    behaviorSearch('kinilaw roxas');
    $this->travel(2)->hours();
    $this->actingAs($this->customer)->putJson("/api/customer/restaurants/{$this->seafood->id}/favorite")->assertCreated();
    $this->travel(9)->days();
    behaviorAct(['restaurant_id' => $this->grill->id, 'type' => 'menu_item_click', 'menu_item_id' => $this->inasal->id, 'source' => 'chatbot']);
    $this->travel(20)->days();
    behaviorAct(['type' => 'location_browse', 'municipality' => 'bansud']);
    $this->actingAs($this->customer)->deleteJson("/api/customer/restaurants/{$this->seafood->id}/favorite")->assertOk();

    $snapshot = fn () => UserBehaviorScore::query()->orderBy('dimension')->orderBy('subject_key')->get()
        ->map(fn (UserBehaviorScore $row) => [$row->dimension->value, $row->subject_key, round($row->score, 9), $row->positive_events, $row->negative_events, $row->scored_at->toIso8601String()])
        ->all();

    $live = $snapshot();
    $this->artisan('dineai:behavior:rebuild')->assertSuccessful();

    expect($snapshot())->toBe($live)->and($live)->not->toBe([]);
});

test('paused learning stores events without the customer and learns nothing', function () {
    $this->customer->preference()->create(['is_completed' => true])->forceFill(['behavior_learning_paused' => true])->save();

    behaviorAct(['restaurant_id' => $this->grill->id, 'type' => 'restaurant_view']);

    expect(CustomerInteraction::sole()->user_id)->toBeNull()
        ->and(CustomerInteraction::sole()->restaurant_id)->toBe($this->grill->id)
        ->and(UserBehaviorScore::count())->toBe(0);
});
