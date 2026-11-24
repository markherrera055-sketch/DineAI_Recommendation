<?php

use App\Enums\BehaviorDimension;
use App\Http\Resources\RecommendationResource;
use App\Models\CustomerInteraction;
use App\Models\FoodCategory;
use App\Models\MenuItem;
use App\Models\RecommendationLog;
use App\Models\Restaurant;
use App\Models\User;
use App\Models\UserBehaviorScore;
use App\Services\Recommendations\Behavior\BehaviorProfile;
use App\Services\Recommendations\Collaborative\CollaborativeRecommendations;
use App\Services\Recommendations\Collaborative\CollaborativeRecommender;
use App\Services\Recommendations\Collaborative\CollaborativeResult;
use App\Services\Recommendations\Collaborative\KnnModel;
use App\Services\Recommendations\Collaborative\KnnModelStore;
use App\Services\Recommendations\Hybrid\HybridRanker;
use App\Services\Recommendations\Hybrid\PersonalSignals;
use App\Services\Recommendations\Hybrid\PersonalSignalsResolver;
use App\Services\Recommendations\PreferenceRetriever;
use App\Services\Recommendations\RecommendationEngine;
use Database\Seeders\FoodCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\IntentModelFixtures;
use Tests\Support\KnnFixtures;

uses(RefreshDatabase::class);

/*
 * Hybrid Discover ranking: content-based rank adjusted by learned interests and collaborative
 * (KNN) scores. Every profile, interaction and collaborative result here is SYNTHETIC test
 * data; the only model used is the synthetic fixture, which is refused outside testing.
 */

beforeEach(function () {
    $this->seed(FoodCategorySeeder::class);
    $this->root = IntentModelFixtures::tempDir('knn-hybrid');
    config(['dineai.knn.path' => $this->root]);
    KnnModelStore::flushLoaded();
});

afterEach(function () {
    IntentModelFixtures::removeDir($this->root);
    KnnFixtures::cleanup();
});

/**
 * @param  list<string>  $categories  category slugs
 */
function hybridCustomer(array $categories, string $budget = '100_200', ?string $location = 'bongabong'): User
{
    $customer = User::factory()->create();
    $preference = $customer->preference()->create(['budget_range' => $budget, 'preferred_location' => $location, 'is_completed' => true]);
    $preference->categories()->sync(FoodCategory::whereIn('slug', $categories)->pluck('id'));

    return $customer;
}

/**
 * @param  list<array{0: string, 1: float, 2?: string}>  $dishes  [name, price, category slug (defaults to the restaurant's)]
 */
function hybridRestaurant(string $name, string $municipality, string $category, array $dishes): Restaurant
{
    $restaurant = Restaurant::factory()->create(['name' => $name, 'municipality' => $municipality]);
    $restaurant->categories()->sync(FoodCategory::where('slug', $category)->pluck('id'));
    foreach ($dishes as $dish) {
        MenuItem::factory()->for($restaurant)->create([
            'name' => $dish[0],
            'price' => $dish[1],
            'is_available' => true,
            'food_category_id' => FoodCategory::where('slug', $dish[2] ?? $category)->value('id'),
            'food_attributes' => [],
        ]);
    }

    return $restaurant;
}

function hybridLearn(User $customer, BehaviorDimension $dimension, int|string $key, float $score, int $events): void
{
    UserBehaviorScore::factory()->create([
        'user_id' => $customer->id,
        'dimension' => $dimension,
        'subject_key' => (string) $key,
        'score' => $score,
        'positive_events' => $events,
    ]);
}

function hybridCategoryId(string $slug): int
{
    return (int) FoodCategory::where('slug', $slug)->value('id');
}

/**
 * Synthetic collaborative scores for unit tests of the weighting.
 *
 * @param  array<string, float>  $userScores  "restaurant:3" => score
 * @param  array<string, int>  $contributors
 */
function syntheticKnn(float $confidence, array $userScores, array $contributors = []): CollaborativeRecommendations
{
    return new CollaborativeRecommendations(
        CollaborativeRecommendations::AVAILABLE,
        'synthetic--000000000000',
        new CollaborativeResult(neighbors: [[0, 0.9]], userScores: $userScores, contributors: $contributors, coverage: 1.0),
        $confidence,
        20,
        3,
        ['user' => 1.0, 'item' => 0.0],
    );
}

function learnedProfile(int $events, array $scores = []): BehaviorProfile
{
    return new BehaviorProfile($scores, $scores === [] ? [] : ['category' => $events]);
}

/**
 * @return array{restaurants: list<array<string, mixed>>, dishes: list<array<string, mixed>>}
 */
function engineFeed(User $customer, ?HybridRanker $hybrid): array
{
    $profile = app(PreferenceRetriever::class)->forCustomer($customer);
    $feed = app(RecommendationEngine::class)->feed($profile, 6, 8, hybrid: $hybrid);

    return [
        'restaurants' => $feed->restaurants->map(fn ($r) => [$r->restaurant->id, $r->match, $r->rankScore, $r->reasons])->all(),
        'dishes' => $feed->dishes->map(fn ($d) => [$d->dish->id, $d->match, $d->rankScore, $d->reasons])->all(),
    ];
}

// ------------------------------------------------------------------ cold start and fallback

test('a new customer gets exactly the content-based ranking', function () {
    $customer = hybridCustomer(['seafood', 'chicken']);
    hybridRestaurant('Bongabong Seafood', 'bongabong', 'seafood', [['Tilapia', 150], ['Sinigang', 190]]);
    hybridRestaurant('Gloria Chicken', 'gloria', 'chicken', [['Inasal', 140]]);
    hybridRestaurant('Roxas Pasta', 'roxas', 'noodles-and-pasta', [['Carbonara', 180]]);

    $signals = app(PersonalSignalsResolver::class)->forCustomer($customer);
    $hybrid = HybridRanker::for($signals);

    expect($signals->behavior->isEmpty())->toBeTrue()
        ->and($signals->collaborative->status)->toBe(CollaborativeRecommendations::NO_MODEL)
        ->and($hybrid->isActive())->toBeFalse()
        ->and($hybrid->strategy())->toBe(HybridRanker::STRATEGY_CONTENT)
        ->and(engineFeed($customer, $hybrid))->toEqual(engineFeed($customer, null));

    $response = $this->actingAs($customer)->getJson('/api/customer/discover')->assertOk();
    expect($response->json('meta.personalization'))->toBe([
        'strategy' => 'content_based',
        'learned_interests_used' => false,
        'collaborative_used' => false,
        'learning_paused' => false,
    ])
        ->and(collect($response->json('recommendations'))->pluck('restaurant.name')->all())->toBe(['Bongabong Seafood', 'Gloria Chicken', 'Roxas Pasta'])
        ->and($response->json('recommendations.0.personalization'))->toBe(['learned_interest' => false, 'similar_customers' => false]);
});

test('with a valid model but too little history, collaborative scores are not used', function () {
    KnnFixtures::installActive();
    $customer = hybridCustomer(['seafood']);
    CustomerInteraction::factory()->count(2)->create(['user_id' => $customer->id]);
    hybridLearn($customer, BehaviorDimension::Restaurant, 1, 5.0, 2);
    hybridRestaurant('Bongabong Seafood', 'bongabong', 'seafood', [['Tilapia', 150]]);

    $hybrid = HybridRanker::for(app(PersonalSignalsResolver::class)->forCustomer($customer));

    expect($hybrid->signals->collaborative->status)->toBe(CollaborativeRecommendations::INSUFFICIENT_HISTORY)
        ->and($hybrid->collaborativeWeight)->toBe(0.0)
        ->and($hybrid->strategy())->toBe(HybridRanker::STRATEGY_LEARNED);
});

test('when collaborative scoring is disabled or the model is broken, Discover still works content-based', function () {
    $customer = hybridCustomer(['seafood']);
    hybridRestaurant('Bongabong Seafood', 'bongabong', 'seafood', [['Tilapia', 150]]);
    $release = KnnFixtures::installActive();
    file_put_contents($this->root.'/releases/'.$release.'/model.json', ' ', FILE_APPEND);
    KnnModelStore::flushLoaded();
    CustomerInteraction::factory()->count(10)->create(['user_id' => $customer->id]);

    $broken = $this->actingAs($customer)->getJson('/api/customer/discover')->assertOk();
    config(['dineai.knn.enabled' => false]);
    $disabled = $this->actingAs($customer)->getJson('/api/customer/discover')->assertOk();

    foreach ([$broken, $disabled] as $response) {
        expect($response->json('meta.personalization.collaborative_used'))->toBeFalse()
            ->and($response->json('recommendations.0.restaurant.name'))->toBe('Bongabong Seafood');
    }
    expect(RecommendationLog::query()->latest('id')->first()->criteria['collaborative']['status'])->toBe(CollaborativeRecommendations::DISABLED);
});

// ------------------------------------------------------------------ confidence weighting

test('the learned weight grows with the events behind it', function () {
    $weight = fn (int $events) => (new HybridRanker(new PersonalSignals(
        learnedProfile($events, ['category' => ['1' => 3.0]]),
        CollaborativeRecommendations::unavailable(CollaborativeRecommendations::NO_MODEL),
    )))->learnedWeight;

    expect($weight(0))->toBe(0.0)
        ->and($weight(3))->toBe(0.04)
        ->and($weight(15))->toBe(0.2)
        ->and($weight(90))->toBe(0.2);
});

test('weak collaborative signals get little or no weight', function () {
    $ranker = fn (float $confidence) => new HybridRanker(new PersonalSignals(BehaviorProfile::empty(), syntheticKnn($confidence, ['restaurant:2' => 1.0])));

    expect($ranker(0.1)->collaborativeWeight)->toBe(0.0)
        ->and($ranker(0.1)->strategy())->toBe(HybridRanker::STRATEGY_CONTENT)
        ->and($ranker(0.4)->collaborativeWeight)->toBe(0.1)
        ->and($ranker(1.0)->collaborativeWeight)->toBe(0.25)
        ->and($ranker(1.0)->strategy())->toBe(HybridRanker::STRATEGY_HYBRID);
});

test('the content-based rank always keeps at least half of the weight', function () {
    $signals = new PersonalSignals(learnedProfile(50, ['category' => ['1' => 3.0]]), syntheticKnn(1.0, ['restaurant:2' => 1.0]));
    $ranker = new HybridRanker($signals, ['learned_weight' => 5, 'collaborative_weight' => 5]);

    expect($ranker->learnedWeight + $ranker->collaborativeWeight)->toBeLessThanOrEqual(0.5)
        ->and($ranker->learnedWeight)->toBeLessThanOrEqual(HybridRanker::LEARNED_MAX_WEIGHT)
        ->and($ranker->learnedWeight)->toBe(round(0.2 * 0.5 / 0.7, 6))
        ->and($ranker->collaborativeWeight)->toBe(round(0.5 * 0.5 / 0.7, 6));
});

test('the learned weight never exceeds 20% and can be switched off', function () {
    $weight = fn (mixed $configured) => (new HybridRanker(
        new PersonalSignals(learnedProfile(50, ['category' => ['1' => 3.0]]), CollaborativeRecommendations::unavailable(CollaborativeRecommendations::NO_MODEL)),
        ['learned_weight' => $configured],
    ))->learnedWeight;

    expect($weight(0.4))->toBe(0.2)
        ->and($weight(0.1))->toBe(0.1)
        ->and($weight(0))->toBe(0.0)
        ->and($weight(-1))->toBe(0.0);

    config(['dineai.hybrid.learned_weight' => 0.0]);
    $customer = hybridCustomer(['seafood', 'chicken']);
    hybridRestaurant('Alpha Chicken', 'bongabong', 'chicken', [['Inasal', 150]]);
    hybridRestaurant('Zeta Seafood', 'bongabong', 'seafood', [['Tilapia', 150]]);
    hybridLearn($customer, BehaviorDimension::Category, hybridCategoryId('seafood'), 6.0, 20);

    $response = $this->actingAs($customer)->getJson('/api/customer/discover')->assertOk();
    expect($response->json('meta.personalization.strategy'))->toBe('content_based')
        ->and($response->json('recommendations.0.restaurant.name'))->toBe('Alpha Chicken');
});

test('a weak signal cannot lift a poorly matching restaurant over a strong content match', function () {
    $strong = Restaurant::factory()->create();
    $weak = Restaurant::factory()->create();
    $signals = new PersonalSignals(
        learnedProfile(3, ['restaurant' => [(string) $weak->id => 4.0]]),
        syntheticKnn(0.3, ["restaurant:{$weak->id}" => 1.0], ["restaurant:{$weak->id}" => 5]),
    );
    $ranker = new HybridRanker($signals);

    $strongRank = $ranker->restaurant($strong, [], 0.9)->rank;
    $weakScore = $ranker->restaurant($weak, [], 0.6);

    expect($weakScore->collaborative)->toBe(1.0)
        ->and($weakScore->rank)->toBeGreaterThan(0.6)
        ->and($weakScore->rank)->toBeLessThan($strongRank);
});

// ------------------------------------------------------------------ learned interests on Discover

test('a learned interest breaks ties between equally matching restaurants and explains itself', function () {
    $customer = hybridCustomer(['seafood', 'chicken']);
    hybridRestaurant('Alpha Chicken', 'bongabong', 'chicken', [['Inasal', 150]]);
    hybridRestaurant('Zeta Seafood', 'bongabong', 'seafood', [['Tilapia', 150]]);

    $before = $this->actingAs($customer)->getJson('/api/customer/discover')->assertOk();
    hybridLearn($customer, BehaviorDimension::Category, hybridCategoryId('seafood'), 6.0, 20);
    $after = $this->actingAs($customer)->getJson('/api/customer/discover')->assertOk();

    expect(collect($before->json('recommendations'))->pluck('restaurant.name')->all())->toBe(['Alpha Chicken', 'Zeta Seafood'])
        ->and(collect($after->json('recommendations'))->pluck('restaurant.name')->all())->toBe(['Zeta Seafood', 'Alpha Chicken'])
        ->and(collect($after->json('recommendations'))->pluck('match', 'restaurant.name')->sortKeys()->all())->toBe(collect($before->json('recommendations'))->pluck('match', 'restaurant.name')->sortKeys()->all())
        ->and($after->json('meta.personalization.strategy'))->toBe('content_with_learned_interests')
        ->and($after->json('recommendations.0.reasons.0.factor'))->toBe('category')
        ->and($after->json('recommendations.0.reasons.1'))->toBe(['factor' => 'learned', 'text' => 'Matches your recent interest in Seafood'])
        ->and($after->json('recommendations.0.personalization.learned_interest'))->toBeTrue()
        ->and(collect($after->json('recommendations.1.reasons'))->pluck('factor'))->not->toContain('learned');

    $contentReasons = fn ($response, int $index) => collect($response->json("recommendations.{$index}.reasons"))->reject(fn ($r) => $r['factor'] === 'learned')->values()->all();
    expect($contentReasons($after, 0))->toEqual($contentReasons($before, 1));

    expect($after->json('dish_recommendations.0.dish.name'))->toBe('Tilapia')
        ->and($after->json('dish_recommendations.0.reasons.1.factor'))->toBe('learned');
});

test('learned interests never override eligibility, district or saved-budget rules', function () {
    $customer = hybridCustomer(['seafood']);
    $expensive = hybridRestaurant('Pricey Seafood', 'bongabong', 'seafood', [['Lobster', 900]]);
    $hidden = hybridRestaurant('Hidden Seafood', 'bongabong', 'seafood', [['Shrimp', 150]]);
    $hidden->forceFill(['status' => 'suspended'])->save();
    $outside = hybridRestaurant('Pola Seafood', 'pola', 'seafood', [['Crab', 150]]);
    hybridRestaurant('Bongabong Seafood', 'bongabong', 'seafood', [['Tilapia', 150]]);
    hybridRestaurant('Bongabong Pasta', 'bongabong', 'noodles-and-pasta', [['Carbonara', 150]]);

    foreach ([$expensive, $hidden, $outside] as $restaurant) {
        hybridLearn($customer, BehaviorDimension::Restaurant, $restaurant->id, 9.0, 10);
        hybridLearn($customer, BehaviorDimension::MenuItem, $restaurant->menuItems()->value('id'), 9.0, 10);
    }
    hybridLearn($customer, BehaviorDimension::Category, hybridCategoryId('noodles-and-pasta'), 9.0, 10);

    $response = $this->actingAs($customer)->getJson('/api/customer/discover')->assertOk();

    // Noodles and Pasta is now an implicit preferred category, so pasta qualifies (and leads,
    // being the strongest interest), but the pricey, hidden and out-of-district places never do:
    // Seafood is a saved category, so its dishes keep the saved budget.
    expect(collect($response->json('recommendations'))->pluck('restaurant.name')->all())->toBe(['Bongabong Pasta', 'Bongabong Seafood'])
        ->and(collect($response->json('dish_recommendations'))->pluck('dish.name')->sort()->values()->all())->toBe(['Carbonara', 'Tilapia']);
});

// ------------------------------------------------------------------ implicit preferences

test('the strongest learned categories become preferred categories on Discover', function () {
    $customer = hybridCustomer(['chicken', 'pork', 'beef'], '201_300');
    hybridRestaurant('Alpha Grill', 'bongabong', 'chicken', [['Inasal', 180], ['Liempo', 200, 'pork'], ['Tapa', 220, 'beef']]);
    $bilao = hybridRestaurant('Zeta Bilao', 'bongabong', 'filipino-food', [['Pancit Bilao', 280]]);
    $bilao->menuItems()->sole()->update(['food_category_id' => hybridCategoryId('desserts')]);

    $before = $this->actingAs($customer)->getJson('/api/customer/discover')->assertOk();
    expect($before->json('meta.interest_categories'))->toBe([])
        ->and(collect($before->json('dish_recommendations'))->pluck('dish.name'))->not->toContain('Pancit Bilao');

    hybridLearn($customer, BehaviorDimension::Category, hybridCategoryId('desserts'), 20.0, 30);
    hybridLearn($customer, BehaviorDimension::Category, hybridCategoryId('chicken'), 9.0, 30);
    hybridLearn($customer, BehaviorDimension::Category, hybridCategoryId('seafood'), 4.0, 10);

    $after = $this->actingAs($customer)->getJson('/api/customer/discover')->assertOk();

    // Desserts (100%) is an interest; Chicken (45%) is already saved; Seafood (20%) is too weak.
    expect($after->json('meta.interest_categories'))->toBe([['id' => hybridCategoryId('desserts'), 'name' => 'Desserts', 'price_cap' => null]])
        ->and($after->json('dish_recommendations.0.dish.name'))->toBe('Pancit Bilao')
        ->and($after->json('dish_recommendations.0.reasons.0'))->toBe(['factor' => 'interest', 'text' => 'Desserts — what you’ve been exploring lately'])
        ->and(collect($after->json('dish_recommendations.0.reasons'))->pluck('factor'))->not->toContain('learned')
        ->and(collect(collect($after->json('recommendations'))->firstWhere('restaurant.name', 'Zeta Bilao')['reasons'])->pluck('text'))->toContain('Serves Desserts — what you’ve been exploring lately')
        // Saved-category matches score exactly as before.
        ->and(collect($after->json('recommendations'))->firstWhere('restaurant.name', 'Alpha Grill')['match'])
        ->toBe(collect($before->json('recommendations'))->firstWhere('restaurant.name', 'Alpha Grill')['match']);
});

test('dishes in an interest category may be priced like the ones the customer opened', function () {
    $customer = hybridCustomer(['chicken'], '201_300');
    hybridRestaurant('Alpha Grill', 'bongabong', 'chicken', [['Inasal', 180]]);
    $bilao = hybridRestaurant('Bilao House', 'bongabong', 'filipino-food', [['Small Bilao', 1299], ['Large Bilao', 2299], ['Fiesta Bilao', 2600]]);
    $category = hybridCategoryId('filipino-food');
    $large = $bilao->menuItems()->where('name', 'Large Bilao')->value('id');
    $pricey = hybridRestaurant('Pricey Grill', 'bongabong', 'chicken', [['Lechon Manok Set', 900]]);

    hybridLearn($customer, BehaviorDimension::Category, $category, 20.0, 30);
    hybridLearn($customer, BehaviorDimension::MenuItem, $large, 6.0, 3);
    hybridLearn($customer, BehaviorDimension::MenuItem, $pricey->menuItems()->value('id'), 6.0, 3);

    $response = $this->actingAs($customer)->getJson('/api/customer/discover')->assertOk();
    $dishes = collect($response->json('dish_recommendations'));

    expect($response->json('meta.interest_categories'))->toBe([['id' => $category, 'name' => 'Filipino Food', 'price_cap' => 2299]])
        ->and($dishes->pluck('dish.name')->all())->toContain('Small Bilao', 'Large Bilao', 'Inasal')
        // Above the highest price the customer opened, and saved categories keep the budget.
        ->and($dishes->pluck('dish.name')->all())->not->toContain('Fiesta Bilao')
        ->and($dishes->pluck('dish.name')->all())->not->toContain('Lechon Manok Set')
        ->and(collect($response->json('recommendations'))->pluck('restaurant.name')->all())->toContain('Bilao House')
        ->and(collect($response->json('recommendations'))->pluck('restaurant.name')->all())->not->toContain('Pricey Grill')
        ->and(collect($dishes->firstWhere('dish.name', 'Large Bilao')['reasons'])->pluck('text'))->toContain('Priced like the Filipino Food you’ve opened');
});

test('implicit preferences need enough activity and are off while learning is paused or switched off', function () {
    $customer = hybridCustomer(['chicken']);
    hybridRestaurant('Alpha Grill', 'bongabong', 'chicken', [['Inasal', 150]]);
    hybridRestaurant('Zeta Desserts', 'bongabong', 'desserts', [['Halo-halo', 120]]);
    $interests = fn () => $this->actingAs($customer)->getJson('/api/customer/discover')->assertOk()->json('meta.interest_categories');

    hybridLearn($customer, BehaviorDimension::Category, hybridCategoryId('desserts'), 5.0, 3);
    expect($interests())->toBe([]);

    UserBehaviorScore::query()->update(['positive_events' => 12]);
    expect($interests())->toHaveCount(1);

    config(['dineai.hybrid.learned_weight' => 0.0]);
    expect($interests())->toBe([]);
    config(['dineai.hybrid.learned_weight' => 0.2]);

    $customer->preference()->update(['behavior_learning_paused' => true]);
    $customer->refresh();
    expect($interests())->toBe([]);
});

test('while learning is paused, learned interests do not change the ranking, and resuming brings them back', function () {
    $customer = hybridCustomer(['seafood', 'chicken']);
    hybridRestaurant('Alpha Chicken', 'bongabong', 'chicken', [['Inasal', 150]]);
    hybridRestaurant('Zeta Seafood', 'bongabong', 'seafood', [['Tilapia', 150]]);
    hybridLearn($customer, BehaviorDimension::Category, hybridCategoryId('seafood'), 6.0, 20);
    $contentOnly = engineFeed($customer, null);

    $active = $this->actingAs($customer)->getJson('/api/customer/discover')->assertOk();
    expect($active->json('recommendations.0.restaurant.name'))->toBe('Zeta Seafood')
        ->and($active->json('meta.personalization.learned_interests_used'))->toBeTrue();

    $this->actingAs($customer)->putJson('/api/customer/learned-preferences/settings', ['paused' => true])->assertOk();
    $paused = $this->actingAs($customer)->getJson('/api/customer/discover')->assertOk();

    expect($paused->json('meta.personalization'))->toBe([
        'strategy' => 'content_based',
        'learned_interests_used' => false,
        'collaborative_used' => false,
        'learning_paused' => true,
    ])
        ->and($paused->json('recommendations.0.restaurant.name'))->toBe('Alpha Chicken')
        ->and($paused->json('recommendations.0.personalization'))->toBe(['learned_interest' => false, 'similar_customers' => false])
        ->and(collect($paused->json('recommendations'))->pluck('restaurant.id')->all())->toBe(collect($contentOnly['restaurants'])->pluck(0)->all())
        ->and(collect($paused->json('dish_recommendations'))->pluck('dish.id')->all())->toBe(collect($contentOnly['dishes'])->pluck(0)->all())
        ->and(RecommendationLog::query()->latest('id')->first()->criteria['behavior'])->toBe(['weight' => 0, 'confidence' => 0, 'paused' => true])
        ->and(RecommendationLog::query()->latest('id')->first()->criteria['collaborative']['status'])->toBe(CollaborativeRecommendations::LEARNING_PAUSED);

    expect(UserBehaviorScore::query()->where('user_id', $customer->id)->count())->toBe(1)
        ->and((float) UserBehaviorScore::query()->where('user_id', $customer->id)->value('score'))->toBe(6.0);

    $this->actingAs($customer)->putJson('/api/customer/learned-preferences/settings', ['paused' => false])->assertOk();
    $resumed = $this->actingAs($customer)->getJson('/api/customer/discover')->assertOk();

    expect($resumed->json('recommendations.0.restaurant.name'))->toBe('Zeta Seafood')
        ->and($resumed->json('meta.personalization.learned_interests_used'))->toBeTrue()
        ->and($resumed->json('meta.personalization.learning_paused'))->toBeFalse();
});

test('while learning is paused, collaborative scores are not computed from the customer history', function () {
    $customer = hybridCustomer(['seafood']);
    $customer->preference->forceFill(['behavior_learning_paused' => true])->save();
    $this->mock(CollaborativeRecommender::class, fn ($mock) => $mock->shouldNotReceive('forUser'));

    $signals = app(PersonalSignalsResolver::class)->forCustomer($customer, $customer->preference);

    expect($signals->learningPaused)->toBeTrue()
        ->and($signals->behavior->isEmpty())->toBeTrue()
        ->and($signals->collaborative->status)->toBe(CollaborativeRecommendations::LEARNING_PAUSED)
        ->and(HybridRanker::for($signals)->isActive())->toBeFalse();
});

test('a paused signal set never personalises, even if it carries learned or collaborative data', function () {
    $ranker = new HybridRanker(new PersonalSignals(
        learnedProfile(50, ['category' => ['1' => 3.0]]),
        syntheticKnn(1.0, ['restaurant:2' => 1.0]),
        learningPaused: true,
    ));

    expect($ranker->learnedWeight)->toBe(0.0)
        ->and($ranker->collaborativeWeight)->toBe(0.0)
        ->and($ranker->strategy())->toBe(HybridRanker::STRATEGY_CONTENT);
});

// ------------------------------------------------------------------ collaborative explanations and privacy

test('"similar customers" is only said with enough similar customers and never reveals who or how many', function () {
    $restaurant = Restaurant::factory()->create();
    $explain = fn (int $contributors) => (new HybridRanker(new PersonalSignals(
        BehaviorProfile::empty(),
        syntheticKnn(1.0, ["restaurant:{$restaurant->id}" => 1.0], ["restaurant:{$restaurant->id}" => $contributors]),
    )))->restaurant($restaurant, [], 0.5);

    expect($explain(2)->collaborativeReason)->toBeNull()
        ->and($explain(2)->collaborative)->toBe(1.0)
        ->and($explain(3)->collaborativeReason)->toBe('Liked by customers with tastes similar to yours')
        ->and($explain(3)->collaborativeReason)->not->toMatch('/\d/');
});

test('Discover exposes no scores, model details or other customers', function () {
    KnnFixtures::installActive();
    $other = User::factory()->create(['name' => 'Neighbour Person', 'email' => 'neighbour@example.test']);
    hybridLearn($other, BehaviorDimension::Restaurant, 1, 9.0, 9);
    $customer = hybridCustomer(['seafood']);
    CustomerInteraction::factory()->count(8)->create(['user_id' => $customer->id]);
    hybridLearn($customer, BehaviorDimension::Restaurant, 1, 6.0, 8);
    hybridRestaurant('Bongabong Seafood', 'bongabong', 'seafood', [['Tilapia', 150]]);

    $response = $this->actingAs($customer)->getJson('/api/customer/discover')->assertOk();
    $body = $response->getContent();

    expect($body)->not->toContain('Neighbour Person')
        ->not->toContain('neighbour@example.test')
        ->not->toContain('"neighbors"')
        ->not->toContain('"contributors"')
        ->not->toContain('"release"')
        ->not->toContain('"confidence"')
        ->and(array_keys($response->json('meta.personalization')))->toBe(['strategy', 'learned_interests_used', 'collaborative_used', 'learning_paused'])
        ->and(collect($response->json('meta.personalization'))->except('strategy')->every(fn ($value) => is_bool($value)))->toBeTrue();

    foreach ([...$response->json('recommendations'), ...$response->json('dish_recommendations')] as $item) {
        expect(array_keys($item['personalization']))->toBe(['learned_interest', 'similar_customers'])
            ->and($item['personalization'])->each->toBeBool();
    }
});

test('the log keeps personalisation details under keys that a reset removes', function () {
    $customer = hybridCustomer(['seafood']);
    hybridRestaurant('Bongabong Seafood', 'bongabong', 'seafood', [['Tilapia', 150]]);
    hybridLearn($customer, BehaviorDimension::Category, hybridCategoryId('seafood'), 6.0, 20);

    $this->actingAs($customer)->getJson('/api/customer/discover')->assertOk();
    $log = RecommendationLog::query()->latest('id')->first();

    expect($log->criteria['behavior'])->toBe(['weight' => 0.2, 'confidence' => 1, 'paused' => false])
        ->and($log->criteria['collaborative']['status'])->toBe(CollaborativeRecommendations::NO_MODEL)
        ->and($log->criteria['collaborative']['weight'])->toEqual(0);

    $this->actingAs($customer)->deleteJson('/api/customer/learned-preferences')->assertOk();
    $log->refresh();

    expect($log->user_id)->toBeNull()
        ->and($log->criteria)->not->toHaveKeys(['behavior', 'collaborative', 'learned_categories', 'interest_categories', 'interest_price_caps'])
        ->and($log->results)->not->toBeEmpty();

    $after = $this->actingAs($customer)->getJson('/api/customer/discover')->assertOk();
    expect($after->json('meta.personalization.strategy'))->toBe('content_based');
});

// ------------------------------------------------------------------ diversity

test('recommended dishes are spread across food categories while other fitting dishes remain', function () {
    $customer = hybridCustomer(['seafood', 'chicken']);
    foreach (['A', 'B', 'C', 'D'] as $letter) {
        hybridRestaurant("Seafood {$letter}", 'bongabong', 'seafood', [["Fish {$letter}1", 120], ["Fish {$letter}2", 130]]);
    }
    hybridRestaurant('Far Chicken 1', 'bulalacao', 'chicken', [['Inasal 1', 150]]);
    hybridRestaurant('Far Chicken 2', 'bulalacao', 'chicken', [['Inasal 2', 150]]);

    $dishes = collect($this->actingAs($customer)->getJson('/api/customer/discover')->assertOk()->json('dish_recommendations'));
    $categories = $dishes->pluck('dish.category');

    expect($dishes)->toHaveCount(8)
        ->and($categories->take(5)->countBy()->all())->toEqual(['Seafood' => 3, 'Chicken' => 2])
        ->and($categories->countBy()->all())->toEqual(['Seafood' => 6, 'Chicken' => 2])
        ->and($dishes->countBy('restaurant.id')->max())->toBeLessThanOrEqual(2);
});

test('a customer who only likes one category still gets a full dish list', function () {
    $customer = hybridCustomer(['seafood']);
    foreach (['A', 'B', 'C', 'D'] as $letter) {
        hybridRestaurant("Seafood {$letter}", 'bongabong', 'seafood', [["Fish {$letter}1", 120], ["Fish {$letter}2", 130]]);
    }

    $dishes = collect($this->actingAs($customer)->getJson('/api/customer/discover')->assertOk()->json('dish_recommendations'));

    expect($dishes)->toHaveCount(8)
        ->and($dishes->pluck('dish.category')->unique()->all())->toBe(['Seafood']);
});

// ------------------------------------------------------------------ API compatibility

test('Discover keeps every existing field; the new ones are additive', function () {
    $customer = hybridCustomer(['seafood']);
    hybridRestaurant('Bongabong Seafood', 'bongabong', 'seafood', [['Tilapia', 150]]);

    foreach (['/api/customer/discover', '/api/v1/customer/discover'] as $url) {
        $response = $this->actingAs($customer)->getJson($url)->assertOk();

        $response->assertJsonStructure([
            'preferences',
            'recommendations' => [['restaurant', 'match', 'reasons' => [['factor', 'text']], 'distance_km', 'dishes', 'personalization']],
            'dish_recommendations' => [['dish', 'restaurant', 'match', 'reasons', 'distance_km', 'personalization']],
            'categories',
            'options' => ['budget_ranges', 'locations'],
            'meta' => ['used_device_location', 'device_location_ignored', 'listed_restaurants', 'personalization'],
        ]);
        expect(array_keys($response->json()))->toBe(['preferences', 'recommendations', 'dish_recommendations', 'categories', 'options', 'meta'])
            ->and(array_keys($response->json('recommendations.0')))->toBe(['restaurant', 'match', 'reasons', 'distance_km', 'dishes', 'personalization'])
            ->and(array_keys($response->json('dish_recommendations.0')))->toBe(['dish', 'restaurant', 'match', 'reasons', 'distance_km', 'personalization']);
    }
});

test('the chatbot path stays content-based with unchanged recommendation fields', function () {
    $customer = hybridCustomer(['seafood']);
    hybridRestaurant('Bongabong Seafood', 'bongabong', 'seafood', [['Tilapia', 150]]);
    hybridLearn($customer, BehaviorDimension::Category, hybridCategoryId('seafood'), 6.0, 20);

    $profile = app(PreferenceRetriever::class)->forCustomer($customer);
    $results = app(RecommendationEngine::class)->recommend($profile, 3);

    expect($results->first()->personalization)->toBeNull()
        ->and(collect($results->first()->reasons)->pluck('factor'))->not->toContain('learned')
        ->and(array_keys(RecommendationResource::collection($results)->resolve()[0]))->toBe(['restaurant', 'match', 'reasons', 'distance_km', 'dishes']);
});

// ------------------------------------------------------------------ collaborative blend

test('the collaborative score mixes scaled user and item scores by the model blend', function () {
    $knn = new CollaborativeRecommendations(
        CollaborativeRecommendations::AVAILABLE,
        'synthetic--000000000000',
        new CollaborativeResult(
            neighbors: [[0, 0.9]],
            userScores: ['restaurant:1' => 2.0, 'restaurant:2' => 1.0],
            itemScores: ['restaurant:2' => 4.0, 'restaurant:3' => 1.0],
            coverage: 1.0,
        ),
        1.0,
        blend: ['user' => 0.75, 'item' => 0.25],
    );

    expect($knn->hybridScore(BehaviorDimension::Restaurant, 1))->toBe(0.75)
        ->and($knn->hybridScore(BehaviorDimension::Restaurant, 2))->toBe(0.75 * 0.5 + 0.25)
        ->and($knn->hybridScore(BehaviorDimension::Restaurant, 3))->toBe(0.0625)
        ->and($knn->hybridScore(BehaviorDimension::Restaurant, 4))->toBe(0.0)
        ->and(CollaborativeRecommendations::unavailable(CollaborativeRecommendations::NO_MODEL)->hybridScore(BehaviorDimension::Restaurant, 1))->toBe(0.0);
});

test('the installed model carries its validated blend, and a malformed blend is refused', function () {
    $model = json_decode(file_get_contents(KnnFixtures::bundle().'/model.json'), true);

    expect((new KnnModel('r', [], $model))->blend())->toBe($model['blend']);

    foreach ([['user' => 0.7, 'item' => 0.7], ['user' => -0.5, 'item' => 1.5], 'half'] as $blend) {
        expect(fn () => new KnnModel('r', [], ['blend' => $blend] + $model))
            ->toThrow(InvalidArgumentException::class, 'blend');
    }
});
