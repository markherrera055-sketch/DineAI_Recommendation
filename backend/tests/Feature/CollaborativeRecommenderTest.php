<?php

use App\Enums\BehaviorDimension;
use App\Models\CustomerInteraction;
use App\Models\FoodCategory;
use App\Models\MenuItem;
use App\Models\Restaurant;
use App\Models\User;
use App\Models\UserBehaviorScore;
use App\Services\Recommendations\Behavior\BehaviorProfileReader;
use App\Services\Recommendations\Collaborative\CollaborativeRecommendations;
use App\Services\Recommendations\Collaborative\CollaborativeRecommender;
use App\Services\Recommendations\Collaborative\KnnModelStore;
use App\Services\Recommendations\Collaborative\Pseudonymizer;
use Database\Seeders\FoodCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\Support\IntentModelFixtures;
use Tests\Support\KnnFixtures;

uses(RefreshDatabase::class);

/*
 * Collaborative scores for a customer and every fallback to content-based recommendations.
 * The model is the SYNTHETIC fixture (its customers are ids 1..36 under the test pseudonym
 * key); profiles and interactions here are synthetic test data.
 */

beforeEach(function () {
    $this->root = IntentModelFixtures::tempDir('knn-recommender');
    config(['dineai.knn.path' => $this->root]);
    KnnModelStore::flushLoaded();
});

afterEach(function () {
    IntentModelFixtures::removeDir($this->root);
    KnnFixtures::cleanup();
});

function knnInstall(): string
{
    return KnnFixtures::installActive();
}

/**
 * A customer with $events interactions and learned interest in fixture restaurants/dishes.
 *
 * @param  array<string, float>  $interests  "restaurant:3" => score
 */
function knnCustomer(int $id, int $events, array $interests = ['restaurant:1' => 6.0, 'restaurant:5' => 4.0, 'menu_item:101' => 3.0]): User
{
    $customer = User::factory()->create(['id' => $id]);
    CustomerInteraction::factory()->count($events)->create(['user_id' => $customer->id]);
    foreach ($interests as $feature => $score) {
        [$dimension, $key] = explode(':', $feature);
        UserBehaviorScore::factory()->create([
            'user_id' => $customer->id,
            'dimension' => BehaviorDimension::from($dimension),
            'subject_key' => $key,
            'score' => $score,
        ]);
    }

    return $customer;
}

function knnFor(User $customer): CollaborativeRecommendations
{
    KnnModelStore::flushLoaded();

    return app(CollaborativeRecommender::class)->forUser($customer);
}

/**
 * Synthetic customer #$id's own training profile, from the fixture's self-test.
 *
 * @return array<string, float>
 */
function knnTrainingInterests(int $id): array
{
    $tag = Pseudonymizer::fromConfig()->selfTag($id);
    $case = collect(json_decode(file_get_contents(KnnFixtures::bundle().'/selftest.json'), true)['cases'])->firstWhere('self_tag', $tag);
    $interests = [];
    foreach ($case['profile'] as $dimension => $subjects) {
        foreach ($subjects as $key => $score) {
            $interests["{$dimension}:{$key}"] = $score;
        }
    }

    return $interests;
}

test('with an active model a customer with enough history gets collaborative scores from the live profile', function () {
    $release = knnInstall();
    $customer = knnCustomer(3, 6, knnTrainingInterests(3));

    $result = knnFor($customer);

    expect($result->status)->toBe(CollaborativeRecommendations::AVAILABLE)
        ->and($result->isAvailable())->toBeTrue()
        ->and($result->release)->toBe($release)
        ->and($result->events)->toBe(6)
        ->and($result->neighborCount())->toBeGreaterThan(0)
        ->and($result->confidence)->toBeGreaterThan(0.0)->toBeLessThanOrEqual(1.0)
        ->and($result->result->userScores)->not->toBeEmpty()
        ->and($result->result->itemScores)->not->toBeEmpty();

    // Exactly what the model computes for the profile, skipping the customer's own row.
    $profile = app(BehaviorProfileReader::class)->forUser($customer);
    $own = Pseudonymizer::fromConfig()->selfTag(3);
    $model = KnnModelStore::fromConfig()->active();
    expect($result->result)->toEqual($model->recommend($profile->scores, $own))
        ->and($result->result)->not->toEqual($model->recommend($profile->scores, null));

    $tags = json_decode(file_get_contents(KnnFixtures::bundle().'/model.json'), true)['self_tags'];
    expect(array_column($result->result->neighbors, 0))->not->toContain(array_search($own, $tags, true));

    // Score helpers read the same numbers; "similar customers" needs 3+ contributing neighbours.
    $feature = array_key_first($result->result->userScores);
    [$dimension, $key] = explode(':', $feature);
    expect($result->userScore(BehaviorDimension::from($dimension), $key))->toBe($result->result->userScores[$feature])
        ->and($result->canExplainSimilarCustomers(BehaviorDimension::from($dimension), $key))->toBe($result->result->contributors[$feature] >= 3)
        ->and($result->userScore(BehaviorDimension::Restaurant, 999999))->toBe(0.0);
});

test('scores follow new behaviour immediately, without retraining', function () {
    knnInstall();
    $customer = knnCustomer(3, 6, ['restaurant:1' => 6.0]);
    $before = knnFor($customer)->result;

    UserBehaviorScore::factory()->create(['user_id' => $customer->id, 'dimension' => BehaviorDimension::Restaurant, 'subject_key' => '4', 'score' => 9.0]);
    $after = knnFor($customer)->result;

    expect($after->userScores)->not->toEqual($before->userScores)
        ->and($after->itemScores)->not->toEqual($before->itemScores);
});

test('without an installed model recommendations stay content-based', function () {
    $result = knnFor(knnCustomer(3, 10));

    expect($result->status)->toBe(CollaborativeRecommendations::NO_MODEL)
        ->and($result->isAvailable())->toBeFalse()
        ->and($result->userScore(BehaviorDimension::Restaurant, 1))->toBe(0.0)
        ->and($result->canExplainSimilarCustomers(BehaviorDimension::Restaurant, 1))->toBeFalse();
});

test('collaborative scores can be switched off', function () {
    knnInstall();
    config(['dineai.knn.enabled' => false]);

    expect(knnFor(knnCustomer(3, 10))->status)->toBe(CollaborativeRecommendations::DISABLED);
});

test('customers with too little history fall back', function () {
    knnInstall();
    config(['dineai.knn.min_user_events' => 5]);

    $result = knnFor(knnCustomer(3, 4));

    expect($result->status)->toBe(CollaborativeRecommendations::INSUFFICIENT_HISTORY)->and($result->events)->toBe(4);
});

test('interests the model does not know fall back', function () {
    knnInstall();

    expect(knnFor(knnCustomer(3, 8, ['municipality:gloria' => 5.0, 'restaurant:999999' => 4.0]))->status)
        ->toBe(CollaborativeRecommendations::NO_OVERLAP);
});

test('a model trained with another pseudonym key, or no key at all, is not used', function (?string $key) {
    knnInstall();
    config(['dineai.knn.pseudonym_key' => $key]);
    Log::spy();

    expect(knnFor(knnCustomer(3, 10))->status)->toBe(CollaborativeRecommendations::KEY_MISMATCH);
    Log::shouldHaveReceived('warning')->once();
})->with([
    'rotated key' => [str_repeat('k', 64)],
    'no key' => [null],
    'too short' => ['short-key'],
]);

test('a tampered active model falls back and is logged once', function () {
    $release = knnInstall();
    $file = $this->root.'/releases/'.$release.'/model.json';
    file_put_contents($file, ' ', FILE_APPEND);
    Log::spy();
    $customer = knnCustomer(3, 10);

    expect(knnFor($customer)->status)->toBe(CollaborativeRecommendations::MODEL_UNAVAILABLE)
        ->and(knnFor($customer)->status)->toBe(CollaborativeRecommendations::MODEL_UNAVAILABLE);
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message) => str_contains($message, 'checksum_mismatch'));
});

test('a synthetic model is never used outside the testing environment', function () {
    knnInstall();
    app()->detectEnvironment(fn () => 'production');
    try {
        expect(knnFor(knnCustomer(3, 10))->status)->toBe(CollaborativeRecommendations::MODEL_UNAVAILABLE);
    } finally {
        app()->detectEnvironment(fn () => 'testing');
    }
});

test('an active KNN model only reorders Discover and adds reasons: same restaurants, matches and content reasons', function () {
    $this->seed(FoodCategorySeeder::class);
    $customer = knnCustomer(3, 8);
    $preference = $customer->preference()->create(['budget_range' => '100_200', 'preferred_location' => 'gloria', 'is_completed' => true]);
    $preference->categories()->sync(FoodCategory::whereIn('slug', ['seafood', 'chicken'])->pluck('id'));
    foreach ([['Gloria Grill', 'gloria', 'chicken'], ['Roxas Seafood', 'roxas', 'seafood'], ['Bansud Pasta', 'bansud', 'noodles-and-pasta']] as [$name, $town, $slug]) {
        $restaurant = Restaurant::factory()->create(['name' => $name, 'municipality' => $town]);
        $restaurant->categories()->sync(FoodCategory::where('slug', $slug)->pluck('id'));
        MenuItem::factory()->for($restaurant)->create(['price' => 150, 'is_available' => true]);
    }
    $feed = fn () => $this->actingAs($customer)->getJson('/api/customer/discover')->assertOk()->json();
    $contentView = fn (array $items, string $key) => collect($items)->mapWithKeys(fn (array $item) => [$item[$key]['id'] => [
        'match' => $item['match'],
        'reasons' => collect($item['reasons'])->reject(fn (array $reason) => in_array($reason['factor'], ['learned', 'similar_customers'], true))->values()->all(),
    ]])->sortKeys()->all();

    $without = $feed();
    knnInstall();
    expect(knnFor($customer)->isAvailable())->toBeTrue();
    $with = $feed();

    expect($without['recommendations'])->not->toBeEmpty()
        ->and($without['meta']['personalization']['collaborative_used'])->toBeFalse()
        ->and($with['meta']['personalization']['collaborative_used'])->toBeTrue()
        ->and($contentView($with['recommendations'], 'restaurant'))->toEqual($contentView($without['recommendations'], 'restaurant'))
        ->and($contentView($with['dish_recommendations'], 'dish'))->toEqual($contentView($without['dish_recommendations'], 'dish'));
});
