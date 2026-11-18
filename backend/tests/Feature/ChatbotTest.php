<?php

use App\Models\FoodCategory;
use App\Models\MenuItem;
use App\Models\RecommendationLog;
use App\Models\Restaurant;
use App\Models\User;
use Database\Seeders\FoodCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(FoodCategorySeeder::class);

    $this->customer = User::factory()->create(['name' => 'Ana Cruz']);
    $preference = $this->customer->preference()->create(['budget_range' => '100_200', 'preferred_location' => 'pinamalayan', 'is_completed' => true]);
    $preference->categories()->sync(FoodCategory::where('slug', 'chicken')->pluck('id'));

    $this->roxasSeafood = Restaurant::factory()->create(['name' => 'Roxas Fish Grill', 'municipality' => 'roxas', 'contact_number' => '0917 555 0101']);
    $this->roxasSeafood->categories()->sync(FoodCategory::where('slug', 'seafood')->pluck('id'));
    MenuItem::factory()->for($this->roxasSeafood)->create(['name' => 'Grilled bangus', 'price' => 140]);
    MenuItem::factory()->for($this->roxasSeafood)->create(['name' => 'Seafood platter', 'price' => 480]);

    $this->chicken = Restaurant::factory()->create(['name' => 'Pinamalayan Inasal', 'municipality' => 'pinamalayan']);
    $this->chicken->categories()->sync(FoodCategory::where('slug', 'chicken')->pluck('id'));
    MenuItem::factory()->for($this->chicken)->create(['name' => 'Pecho inasal', 'price' => 165]);
    MenuItem::factory()->for($this->chicken)->create(['name' => 'Halo-halo special', 'price' => 85]);
});

function ask(string $message)
{
    return test()->actingAs(test()->customer)->postJson('/api/customer/chatbot/messages', ['message' => $message]);
}

test('guests and non-customers cannot use the chatbot', function () {
    $this->postJson('/api/customer/chatbot/messages', ['message' => 'hi'])->assertUnauthorized();
    $this->actingAs(User::factory()->restaurantOwner()->create())->postJson('/api/customer/chatbot/messages', ['message' => 'hi'])->assertForbidden();
});

test('a message is required and limited in length', function () {
    ask('')->assertUnprocessable()->assertJsonValidationErrors('message');
    ask(str_repeat('a', 501))->assertUnprocessable()->assertJsonValidationErrors('message');
});

test('the welcome screen suggests prompts built from stored data', function () {
    $this->actingAs($this->customer)->getJson('/api/customer/chatbot')
        ->assertOk()
        ->assertJsonPath('data.listed_restaurants', 2)
        ->assertJsonPath('data.suggestions.1.prompt', 'Chicken under ₱150 in Pinamalayan');
});

test('category, budget and municipality in the message drive the recommendations', function () {
    $response = ask('Seafood under ₱200 in Roxas')->assertOk();

    expect($response->json('data.understood.categories'))->toBe(['Seafood'])
        ->and($response->json('data.understood.budget_label'))->toBe('up to ₱200')
        ->and($response->json('data.understood.municipality_label'))->toBe('Roxas')
        ->and(collect($response->json('data.recommendations'))->pluck('restaurant.name')->all())->toBe(['Roxas Fish Grill'])
        ->and($response->json('data.recommendations.0.dishes.0.name'))->toBe('Grilled bangus')
        ->and($response->json('data.reply'))->toContain('Roxas Fish Grill')
        ->and($response->json('data.reply'))->toContain('₱140');

    expect(RecommendationLog::where('context', 'chatbot')->count())->toBe(1);
});

test('without criteria the saved preferences are used, like the Discover feed', function () {
    $response = ask('Recommend something for me')->assertOk();

    expect($response->json('data.recommendations.0.restaurant.name'))->toBe('Pinamalayan Inasal')
        ->and($response->json('data.reply'))->toContain('Based on your saved preferences (Chicken · ₱100–₱200 · Pinamalayan)');
});

test('when nothing fits the budget the reply says so and relaxes it', function () {
    $response = ask('seafood under 100 in roxas')->assertOk();

    expect($response->json('data.reply'))->toStartWith('Nothing fits up to ₱100 right now')
        ->and($response->json('data.recommendations.0.restaurant.name'))->toBe('Roxas Fish Grill');
});

test('places outside the 2nd District are refused instead of invented', function () {
    $response = ask('Where can I eat in Calapan?')->assertOk();

    expect($response->json('data.reply'))->toContain('only covers the 2nd District')
        ->and($response->json('data.recommendations'))->toBe([]);
});

test('menus, contact details and hours come from the restaurant record', function () {
    $menu = ask("What's on the menu at Pinamalayan Inasal?")->assertOk();
    expect($menu->json('data.understood.intent'))->toBe('menu_inquiry')
        ->and($menu->json('data.reply'))->toContain('Halo-halo special — ₱85')
        ->and($menu->json('data.restaurant.id'))->toBe($this->chicken->id);

    $contact = ask('What is the contact number of Roxas Fish Grill?')->assertOk();
    expect($contact->json('data.reply'))->toContain('0917 555 0101');

    $hours = ask('Is Roxas Fish Grill open now?')->assertOk();
    expect($hours->json('data.reply'))->toContain("hasn't added its opening hours");

    $this->roxasSeafood->update(['opening_hours' => ['sat' => ['closed' => false, 'open' => '08:00', 'close' => '20:00']]]);
    Carbon::setTestNow(Carbon::parse('2026-11-07 10:00', 'Asia/Manila'));
    $open = ask('Is Roxas Fish Grill open now?')->assertOk();
    expect($open->json('data.reply'))->toContain('today (Saturday): 8:00 AM – 8:00 PM')
        ->and($open->json('data.reply'))->toContain('It is open right now.');
    Carbon::setTestNow();
});

test('dish prices are looked up by name and unknown dishes are reported, not invented', function () {
    $price = ask('How much is halo-halo?')->assertOk();
    expect($price->json('data.understood.intent'))->toBe('price_inquiry')
        ->and($price->json('data.dishes.0.name'))->toBe('Halo-halo special')
        ->and($price->json('data.dishes.0.price'))->toEqual(85)
        ->and($price->json('data.reply'))->toContain('at Pinamalayan Inasal (Pinamalayan)');

    $unknown = ask('I want pizza')->assertOk();
    expect($unknown->json('data.reply'))->toContain('I couldn\'t find dishes called “pizza”');
});

test('two named restaurants can be compared', function () {
    $response = ask('Compare Roxas Fish Grill and Pinamalayan Inasal')->assertOk();

    expect($response->json('data.understood.intent'))->toBe('comparison')
        ->and($response->json('data.comparison'))->toHaveCount(2)
        ->and($response->json('data.reply'))->toContain('not rated yet');
});

test('hidden restaurants are never mentioned', function () {
    $this->roxasSeafood->forceFill(['status' => 'suspended'])->save();

    $response = ask('seafood in roxas')->assertOk();

    expect(json_encode($response->json()))->not->toContain('Roxas Fish Grill');
});
