<?php

use App\Models\FoodCategory;
use App\Models\MenuItem;
use App\Models\Restaurant;
use App\Models\Review;
use App\Models\User;
use Database\Seeders\FoodCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

/**
 * The AI service is faked with what dineai-ml/service returns for each message, so these
 * tests cover Laravel's side: context, routing, database answers and the fallback.
 */
function analysis(string $intent, array $entities = [], array $signals = [], string $language = 'English', float $confidence = 0.97): array
{
    return [
        'success' => true,
        'intent' => $intent,
        'confidence' => $confidence,
        'accepted' => $confidence >= 0.55,
        'alternatives' => [],
        'language' => $language,
        'entities' => $entities + [
            'municipality' => null, 'outside_area' => null, 'near_me' => false, 'open_now' => false,
            'max_price' => null, 'min_price' => null, 'budget_label' => null, 'assumed_budget' => false,
            'food_categories' => [], 'dishes' => [], 'cuisines' => [], 'dietary' => [], 'unsupported_dietary' => [],
            'meal_time' => null,
        ],
        'signals' => $signals + ['references_previous' => false, 'comparative' => false, 'short_fragment' => false],
        'processing_ms' => 5.0,
    ];
}

function fakeAi(array $responses): void
{
    config(['services.dineai_ai.enabled' => true, 'services.dineai_ai.driver' => 'service', 'services.dineai_ai.url' => 'http://ai.test', 'services.dineai_ai.token' => 'test-token']);
    Http::fake(['ai.test/*' => function (Request $request) use ($responses) {
        $message = $request['message'];

        return Http::response($responses[$message] ?? analysis('fallback'), 200);
    }]);
}

function chat(string $message, string $conversation = 'conv-a')
{
    return test()->actingAs(test()->customer)->postJson('/api/customer/chatbot/messages', ['message' => $message, 'conversation_id' => $conversation]);
}

beforeEach(function () {
    $this->seed(FoodCategorySeeder::class);
    $chicken = FoodCategory::where('slug', 'chicken')->value('id');
    $pork = FoodCategory::where('slug', 'pork')->value('id');

    // No saved municipality, so a vague request makes the assistant ask for one.
    $this->customer = User::factory()->create(['name' => 'Ana Cruz']);

    $this->house = Restaurant::factory()->create(['name' => 'Gloria Chicken House', 'municipality' => 'gloria', 'address' => 'Poblacion, Gloria']);
    MenuItem::factory()->for($this->house)->create(['name' => 'Chicken Adobo', 'price' => 50, 'food_category_id' => $chicken]);
    $this->grill = Restaurant::factory()->create(['name' => 'Gloria Grill', 'municipality' => 'gloria', 'address' => 'National Highway, Gloria']);
    MenuItem::factory()->for($this->grill)->create(['name' => 'Grilled Chicken', 'price' => 130, 'food_category_id' => $chicken]);
    MenuItem::factory()->for($this->grill)->create(['name' => 'Pork BBQ', 'price' => 90, 'food_category_id' => $pork]);
    MenuItem::factory()->for($this->grill)->create(['name' => 'Lechon Manok Platter', 'price' => 480, 'food_category_id' => $chicken]);
    $this->bansud = Restaurant::factory()->create(['name' => 'Bansud Diner', 'municipality' => 'bansud']);
    MenuItem::factory()->for($this->bansud)->create(['name' => 'Fried Chicken', 'price' => 99, 'food_category_id' => $chicken]);

    Review::factory()->for($this->house)->create(['rating' => 4]);
    Review::factory()->for($this->grill)->create(['rating' => 5]);
});

test('a vague request asks for a town, then each follow-up refines the same search', function () {
    fakeAi([
        'Can you recommend affordable restaurants?' => analysis('restaurant_search', ['max_price' => 150, 'budget_label' => 'up to ₱150', 'assumed_budget' => true]),
        'Gloria.' => analysis('location_based_recommendation', ['municipality' => 'gloria'], ['short_fragment' => true]),
        'What about chicken?' => analysis('food_category', ['food_categories' => ['chicken']], ['short_fragment' => true]),
        'Below 120 pesos.' => analysis('budget_inquiry', ['max_price' => 120, 'budget_label' => 'up to ₱120'], ['short_fragment' => true]),
    ]);

    $ask = chat('Can you recommend affordable restaurants?')->assertOk();
    expect($ask->json('data.reply'))->toContain('municipality')
        ->and($ask->json('data.recommendations'))->toBe([])
        ->and($ask->json('data.suggestions'))->toContain('In Gloria');

    $gloria = chat('Gloria.')->assertOk();
    expect(collect($gloria->json('data.recommendations'))->pluck('restaurant.municipality')->unique()->all())->toBe(['gloria'])
        ->and($gloria->json('data.context.summary'))->toBe('restaurants up to ₱150 in Gloria');

    $chicken = chat('What about chicken?')->assertOk();
    $dishes = collect($chicken->json('data.recommendations'))->flatMap(fn ($r) => collect($r['dishes'])->pluck('name'))->all();
    expect($dishes)->toContain('Chicken Adobo', 'Grilled Chicken')
        ->not->toContain('Pork BBQ', 'Lechon Manok Platter', 'Fried Chicken'); // pork, over budget, other town

    $budget = chat('Below 120 pesos.')->assertOk();
    expect(collect($budget->json('data.recommendations'))->pluck('restaurant.name')->all())->toBe(['Gloria Chicken House'])
        ->and($budget->json('data.reply'))->toContain('Chicken Adobo (₱50)')
        ->and($budget->json('data.meta.analyzer'))->toBe('model');

    Http::assertSent(fn (Request $request) => $request->hasHeader('X-DineAI-Token', 'test-token'));
});

test('follow-up questions use the restaurants that were just shown', function () {
    fakeAi([
        'Chicken in Gloria' => analysis('location_based_recommendation', ['municipality' => 'gloria', 'food_categories' => ['chicken']]),
        'Which one is cheaper?' => analysis('comparison', ['max_price' => 150, 'assumed_budget' => true], ['comparative' => true, 'references_previous' => true, 'short_fragment' => true], confidence: 0.49),
        'Which has the highest rating?' => analysis('restaurant_rating', [], ['comparative' => true]),
        'Where is that restaurant?' => analysis('restaurant_location', [], ['references_previous' => true]),
    ]);

    chat('Chicken in Gloria')->assertOk();

    $cheaper = chat('Which one is cheaper?')->assertOk();
    expect($cheaper->json('data.intent'))->toBe('comparison')
        ->and($cheaper->json('data.reply'))->toStartWith('Gloria Chicken House is the cheaper option: Chicken Adobo at ₱50')
        ->and($cheaper->json('data.context.summary'))->toBe('Chicken dishes in Gloria'); // no ₱150 budget was added

    $rating = chat('Which has the highest rating?')->assertOk();
    expect($rating->json('data.reply'))->toStartWith('Gloria Grill has the highest rating (5★)');

    $where = chat('Where is that restaurant?')->assertOk();
    expect($where->json('data.reply'))->toContain('Gloria Grill')->toContain('National Highway, Gloria');
});

test('a dish or restaurant named after a search is answered for itself, not for the previous results', function () {
    fakeAi([
        'Chicken in Gloria' => analysis('location_based_recommendation', ['municipality' => 'gloria', 'food_categories' => ['chicken']]),
        'magkano ang sisig sa Bansud?' => analysis('price_inquiry', ['municipality' => 'bansud', 'dishes' => ['sisig']], language: 'Tagalog'),
        'May chicken ba sa Bansud Diner?' => analysis('food_category', ['food_categories' => ['chicken']], language: 'Tagalog'),
        'magkano ang chicken adobo doon?' => analysis('price_inquiry', ['dishes' => ['adobo']], ['references_previous' => true], language: 'Tagalog'),
    ]);

    chat('Chicken in Gloria')->assertOk();

    // A dish nobody serves, in another town: not the price range of the restaurant shown last.
    $sisig = chat('magkano ang sisig sa Bansud?')->assertOk();
    expect($sisig->json('data.reply'))->toContain('sisig')
        ->not->toContain('Gloria Chicken House')
        ->not->toContain('Gloria Grill');

    // A named restaurant in another town: its own menu, not a search of Gloria under ₱150.
    $diner = chat('May chicken ba sa Bansud Diner?')->assertOk();
    expect($diner->json('data.reply'))->toContain('Bansud Diner')->toContain('Fried Chicken')
        ->and($diner->json('data.restaurant.id'))->toBe($this->bansud->id);

    // A dish that is listed is still priced from the live menu.
    $adobo = chat('magkano ang chicken adobo doon?')->assertOk();
    expect($adobo->json('data.reply'))->toContain('Chicken Adobo')->toContain('₱50');
});

test('a single price is stated once, not as a range from a price to itself', function () {
    fakeAi([
        'How much at Gloria Chicken House?' => analysis('price_inquiry'),
        'Tell me about Gloria Chicken House' => analysis('restaurant_information'),
        'magkano sa Gloria Chicken House?' => analysis('price_inquiry', language: 'Tagalog'),
    ]);

    expect(chat('How much at Gloria Chicken House?')->assertOk()->json('data.reply'))
        ->toContain('Chicken Adobo')->toContain('₱50')->not->toContain('₱50 to ₱50');
    expect(chat('magkano sa Gloria Chicken House?')->assertOk()->json('data.reply'))
        ->toContain('₱50')->not->toContain('₱50 hanggang ₱50');
    expect(chat('Tell me about Gloria Chicken House')->assertOk()->json('data.reply'))
        ->toContain('₱50')->not->toContain('₱50–₱50');
});

test('general food questions are answered without touching the active search', function () {
    fakeAi([
        'Restaurants in Gloria' => analysis('location_based_recommendation', ['municipality' => 'gloria']),
        'What is the difference between ramen and udon?' => analysis('food_information', ['dishes' => ['ramen', 'udon']], confidence: 0.64),
        'Any others?' => analysis('follow_up_question', [], ['references_previous' => true, 'short_fragment' => true]),
    ]);

    chat('Restaurants in Gloria')->assertOk();
    $food = chat('What is the difference between ramen and udon?')->assertOk();
    expect($food->json('data.reply'))->toContain('Ramen (Japanese)')->toContain('Udon (Japanese)')
        ->and($food->json('data.recommendations'))->toBe([])
        ->and($food->json('data.context.summary'))->toBe('restaurants in Gloria');
});

test('replies follow the customer language', function () {
    fakeAi([
        'Saan may masarap na kainan sa Gloria?' => analysis('location_based_recommendation', ['municipality' => 'gloria'], language: 'Tagalog'),
        'May affordable chicken meal ba below 150?' => analysis('budget_inquiry', ['max_price' => 150, 'budget_label' => 'up to ₱150', 'food_categories' => ['chicken']], language: 'Taglish'),
    ]);

    $tagalog = chat('Saan may masarap na kainan sa Gloria?')->assertOk();
    expect($tagalog->json('data.language'))->toBe('Tagalog')
        ->and($tagalog->json('data.reply'))->toMatch('/(Ito ang nahanap ko|Heto ang mga pasok)/u');

    $taglish = chat('May affordable chicken meal ba below 150?', 'conv-b')->assertOk();
    expect($taglish->json('data.language'))->toBe('Taglish')
        ->and(collect($taglish->json('data.recommendations'))->pluck('restaurant.name')->all())->toContain('Gloria Chicken House', 'Bansud Diner');
});

test('unsupported places and impossible budgets are explained, not invented', function () {
    fakeAi([
        'Recommend restaurants in Calapan.' => analysis('location_based_recommendation', ['outside_area' => 'Calapan']),
        'Find a meal below ₱1 in Gloria.' => analysis('budget_inquiry', ['municipality' => 'gloria', 'max_price' => 1, 'budget_label' => 'up to ₱1']),
    ]);

    $calapan = chat('Recommend restaurants in Calapan.')->assertOk();
    expect($calapan->json('data.reply'))->toContain('only covers the 2nd District')->toContain('Calapan')
        ->and($calapan->json('data.recommendations'))->toBe([]);

    $one = chat('Find a meal below ₱1 in Gloria.', 'conv-c')->assertOk();
    expect($one->json('data.reply'))->toContain('Nothing fits up to ₱1');
});

test('when the AI service is down the chatbot refuses instead of guessing with rules', function () {
    config(['services.dineai_ai.enabled' => true, 'services.dineai_ai.driver' => 'service', 'services.dineai_ai.url' => 'http://ai.test']);
    $calls = 0;
    Http::fake(function () use (&$calls) {
        $calls++;
        throw new ConnectionException('Connection refused');
    });

    chat('chicken under 150 in gloria')
        ->assertServiceUnavailable()
        ->assertHeader('Retry-After', '60')
        ->assertExactJson(['message' => 'The DineAI assistant is temporarily unavailable. Please try again in a few minutes.', 'code' => 'assistant_unavailable']);
    expect(Cache::has('chatbot:ai-service-down'))->toBeTrue();

    // While marked down, the service is not called again and nothing is answered by rules.
    chat('hello')->assertServiceUnavailable();
    expect($calls)->toBe(1);
});

test('conversations are kept apart and can be forgotten', function () {
    fakeAi([
        'Restaurants in Gloria' => analysis('location_based_recommendation', ['municipality' => 'gloria']),
        'Which has the highest rating?' => analysis('restaurant_rating', [], ['comparative' => true]),
    ]);

    chat('Restaurants in Gloria', 'conv-one')->assertOk();
    expect(chat('Which has the highest rating?', 'conv-two')->json('data.reply'))->toContain('Top-rated restaurants on DineAI');

    $this->actingAs($this->customer)->deleteJson('/api/customer/chatbot/conversations/conv-one')->assertNoContent();
    expect(chat('Which has the highest rating?', 'conv-one')->json('data.reply'))->toContain('Top-rated restaurants on DineAI');

    chat('hi', 'bad id!')->assertUnprocessable()->assertJsonValidationErrors('conversation_id');
});

test('restaurants and dishes added or edited through management appear without retraining', function () {
    fakeAi([
        'Recommend chicken meals in Gloria below 150 pesos.' => analysis('budget_inquiry', ['municipality' => 'gloria', 'max_price' => 150, 'budget_label' => 'up to ₱150', 'food_categories' => ['chicken']]),
    ]);
    $admin = User::factory()->admin()->create();
    $chicken = FoodCategory::where('slug', 'chicken')->value('id');
    $ask = fn () => collect(chat('Recommend chicken meals in Gloria below 150 pesos.')->assertOk()->json('data.recommendations'));

    $restaurantId = $this->actingAs($admin)->postJson('/api/admin/restaurants', [
        'name' => 'Brand New Manukan', 'municipality' => 'gloria', 'cuisine' => 'Filipino',
    ])->assertCreated()->json('data.id');
    $item = $this->actingAs($admin)->postJson('/api/admin/menu-items', [
        'restaurant_id' => $restaurantId, 'name' => 'Inasal Paa', 'price' => 120, 'is_available' => true, 'food_category_id' => $chicken,
    ])->assertCreated()->json('data');

    $found = $ask()->firstWhere('restaurant.name', 'Brand New Manukan');
    expect($found)->not->toBeNull()
        ->and(collect($found['dishes'])->pluck('price')->all())->toEqual([120]);

    $update = ['restaurant_id' => $restaurantId, 'name' => 'Inasal Paa', 'price' => 180, 'is_available' => true, 'food_category_id' => $chicken];
    $this->actingAs($admin)->putJson("/api/admin/menu-items/{$item['id']}", $update)->assertOk();
    expect($ask()->pluck('restaurant.name')->all())->not->toContain('Brand New Manukan');

    $this->actingAs($admin)->putJson("/api/admin/menu-items/{$item['id']}", ['price' => 120, 'is_available' => false] + $update)->assertOk();
    expect($ask()->pluck('restaurant.name')->all())->not->toContain('Brand New Manukan');
});
