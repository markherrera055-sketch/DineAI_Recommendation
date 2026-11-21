<?php

use App\Enums\Municipality;
use App\Models\CustomerInteraction;
use App\Models\FoodCategory;
use App\Models\RecommendationLog;
use App\Models\Restaurant;
use App\Models\User;
use App\Models\UserBehaviorScore;
use Database\Seeders\FoodCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/*
 * A customer's review / pause / reset of their own learned preferences.
 * All interactions here are synthetic test fixtures.
 */

beforeEach(function () {
    $this->seed(FoodCategorySeeder::class);
    $this->customer = User::factory()->create();
    $this->other = User::factory()->create();
    $this->restaurant = Restaurant::factory()->create(['municipality' => Municipality::Gloria, 'name' => 'Ihaw-Ihaw Gloria']);
    $this->restaurant->categories()->sync([FoodCategory::where('slug', 'chicken')->value('id')]);
});

function learnedView(User $customer, Restaurant $restaurant): void
{
    test()->actingAs($customer)->postJson('/api/customer/interactions', ['restaurant_id' => $restaurant->id, 'type' => 'restaurant_view'])->assertCreated();
}

test('guests, owners and admins cannot use learned preferences', function () {
    $this->getJson('/api/customer/learned-preferences')->assertUnauthorized();
    $this->deleteJson('/api/customer/learned-preferences')->assertUnauthorized();

    foreach ([User::factory()->restaurantOwner()->create(), User::factory()->admin()->create()] as $user) {
        $this->actingAs($user)->getJson('/api/customer/learned-preferences')->assertForbidden();
        $this->actingAs($user)->deleteJson('/api/customer/learned-preferences')->assertForbidden();
        $this->actingAs($user)->putJson('/api/customer/learned-preferences/settings', ['paused' => true])->assertForbidden();
    }
});

test('a customer sees what was learned from their own activity only', function () {
    learnedView($this->customer, $this->restaurant);
    learnedView($this->other, Restaurant::factory()->create(['name' => 'Someone Else’s Spot']));

    $data = $this->actingAs($this->customer)->getJson('/api/customer/learned-preferences')->assertOk()->json('data');

    expect($data['has_learned'])->toBeTrue()
        ->and($data['paused'])->toBeFalse()
        ->and($data['interests']['restaurants'])->toBe([['key' => (string) $this->restaurant->id, 'name' => 'Ihaw-Ihaw Gloria', 'strength' => 100]])
        ->and($data['interests']['categories'][0]['name'])->toBe('Chicken')
        ->and($data['interests']['municipalities'][0])->toBe(['key' => 'gloria', 'name' => 'Gloria', 'strength' => 100])
        ->and(json_encode($data))->not->toContain('Someone Else');
});

test('a new customer has learned nothing yet', function () {
    $this->actingAs($this->customer)->getJson('/api/customer/learned-preferences')
        ->assertOk()
        ->assertJsonPath('data.has_learned', false)
        ->assertJsonPath('data.interests.restaurants', []);
});

test('resetting forgets the profile and unlinks past events, keeping restaurant totals', function () {
    learnedView($this->customer, $this->restaurant);
    learnedView($this->other, $this->restaurant);
    $this->actingAs($this->customer)->putJson("/api/customer/restaurants/{$this->restaurant->id}/favorite")->assertCreated();

    $this->actingAs($this->customer)->deleteJson('/api/customer/learned-preferences')
        ->assertOk()
        ->assertJsonPath('data.interactions_unlinked', 2);

    expect(UserBehaviorScore::where('user_id', $this->customer->id)->count())->toBe(0)
        ->and(CustomerInteraction::where('user_id', $this->customer->id)->count())->toBe(0)
        ->and(CustomerInteraction::where('restaurant_id', $this->restaurant->id)->count())->toBe(3)
        ->and(UserBehaviorScore::where('user_id', $this->other->id)->count())->toBeGreaterThan(0)
        ->and(CustomerInteraction::where('user_id', $this->other->id)->count())->toBe(1)
        // The favorite itself is the customer's own content and stays.
        ->and($this->customer->favoriteRestaurants()->count())->toBe(1);

    $this->actingAs($this->customer)->getJson('/api/customer/learned-preferences')->assertJsonPath('data.has_learned', false);
});

test('resetting unlinks recommendation logs and strips learned criteria, keeping impressions', function () {
    $this->restaurant->menuItems()->create(['name' => 'Inasal', 'price' => 150, 'is_available' => true, 'food_category_id' => FoodCategory::where('slug', 'chicken')->value('id')]);
    $admin = User::factory()->admin()->create();

    foreach ([$this->customer, $this->other] as $customer) {
        $this->actingAs($customer)->putJson("/api/customer/restaurants/{$this->restaurant->id}/favorite")->assertCreated();
        $this->actingAs($customer)->getJson('/api/customer/discover')->assertOk();
    }

    $mine = RecommendationLog::where('user_id', $this->customer->id)->sole();
    expect($mine->criteria['learned_categories'])->not->toBe([]);
    $results = $mine->results;
    $impressions = DB::table('recommendation_log_items')->count();
    $analytics = $this->actingAs($admin)->getJson('/api/admin/analytics/recommendations')->assertOk()->json('data');

    $this->actingAs($this->customer)->deleteJson('/api/customer/learned-preferences')
        ->assertOk()
        ->assertJsonPath('data.recommendation_logs_unlinked', 1);

    $mine->refresh();
    expect($mine->user_id)->toBeNull()
        ->and($mine->criteria)->not->toHaveKey('learned_categories')
        ->and($mine->criteria)->toHaveKey('categories')
        ->and($mine->results)->toBe($results)
        ->and(DB::table('recommendation_log_items')->count())->toBe($impressions)
        ->and(RecommendationLog::where('user_id', $this->other->id)->sole()->criteria)->toHaveKey('learned_categories')
        ->and($this->actingAs($admin)->getJson('/api/admin/analytics/recommendations')->assertOk()->json('data'))->toBe($analytics);
});

test('learning can be paused and resumed', function () {
    $this->actingAs($this->customer)->putJson('/api/customer/learned-preferences/settings', ['paused' => true])
        ->assertOk()
        ->assertJsonPath('data.paused', true);

    learnedView($this->customer, $this->restaurant);
    expect(UserBehaviorScore::count())->toBe(0)
        ->and(CustomerInteraction::sole()->user_id)->toBeNull();

    $this->actingAs($this->customer)->putJson('/api/customer/learned-preferences/settings', ['paused' => false])->assertOk();
    $this->travel(1)->minutes();
    learnedView($this->customer, $this->restaurant);

    $this->actingAs($this->customer)->getJson('/api/customer/learned-preferences')
        ->assertJsonPath('data.paused', false)
        ->assertJsonPath('data.has_learned', true);
});

test('the pause setting is validated', function () {
    $this->actingAs($this->customer)->putJson('/api/customer/learned-preferences/settings', [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('paused');
});

test('deleting an account deletes its learned profile', function () {
    learnedView($this->customer, $this->restaurant);
    $this->customer->delete();

    expect(UserBehaviorScore::count())->toBe(0)
        ->and(CustomerInteraction::sole()->user_id)->toBeNull();
});
