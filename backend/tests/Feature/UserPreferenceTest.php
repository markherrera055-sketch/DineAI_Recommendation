<?php

use App\Enums\BudgetRange;
use App\Enums\FoodAttribute;
use App\Enums\Municipality;
use App\Models\FoodCategory;
use App\Models\User;
use App\Models\UserPreference;
use Database\Seeders\FoodCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(FoodCategorySeeder::class);
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function preferencePayload(array $overrides = []): array
{
    return array_merge([
        'categories' => FoodCategory::whereIn('slug', ['chicken', 'seafood'])->pluck('id')->all(),
        'budget_range' => '100_200',
        'preferred_location' => 'pinamalayan',
    ], $overrides);
}

test('the food category seeder is idempotent', function () {
    $this->seed(FoodCategorySeeder::class);

    expect(FoodCategory::count())->toBe(12);
});

test('authenticated users can list the food categories', function () {
    $this->actingAs(User::factory()->create())
        ->getJson('/api/food-categories')
        ->assertOk()
        ->assertJsonCount(12, 'data')
        ->assertJsonPath('data.0.name', 'Filipino Food')
        ->assertJsonPath('data.0.slug', 'filipino-food');
});

test('guests cannot read or save preferences', function () {
    $this->getJson('/api/food-categories')->assertUnauthorized();
    $this->getJson('/api/user/preferences')->assertUnauthorized();
    $this->postJson('/api/user/preferences', preferencePayload())->assertUnauthorized();
});

test('restaurant owners are not part of customer onboarding', function () {
    $staff = User::factory()->restaurantOwner()->create();

    $this->actingAs($staff)->getJson('/api/user/preferences')->assertForbidden();
    $this->actingAs($staff)->postJson('/api/user/preferences', preferencePayload())->assertForbidden();

    $this->actingAs($staff)->getJson('/api/user')->assertJsonMissingPath('data.preferences_completed');
});

test('a new customer has not completed personalization', function () {
    $customer = User::factory()->create();

    $this->actingAs($customer)
        ->getJson('/api/user/preferences')
        ->assertOk()
        ->assertJsonPath('data', null)
        ->assertJsonPath('is_completed', false)
        ->assertJsonCount(count(BudgetRange::cases()), 'options.budget_ranges')
        ->assertJsonCount(count(Municipality::secondDistrict()), 'options.locations');

    $this->actingAs($customer)->getJson('/api/user')->assertJsonPath('data.preferences_completed', false);
});

test('a customer can save preferences', function () {
    $customer = User::factory()->create();

    $this->actingAs($customer)
        ->postJson('/api/user/preferences', preferencePayload())
        ->assertCreated()
        ->assertJsonPath('data.is_completed', true)
        ->assertJsonPath('data.budget_range', '100_200')
        ->assertJsonPath('data.preferred_location', 'pinamalayan')
        ->assertJsonPath('data.preferred_location_label', 'Pinamalayan')
        ->assertJsonCount(2, 'data.categories');

    $preference = $customer->preference()->with('categories')->first();

    expect($preference->is_completed)->toBeTrue()
        ->and($preference->budget_range)->toBe(BudgetRange::From100To200)
        ->and($preference->preferred_location)->toBe(Municipality::Pinamalayan)
        ->and($preference->categories->pluck('slug')->sort()->values()->all())->toBe(['chicken', 'seafood']);

    $this->actingAs($customer)->getJson('/api/user')->assertJsonPath('data.preferences_completed', true);
    $this->actingAs($customer)->getJson('/api/user/preferences')->assertJsonPath('is_completed', true);
});

test('saving again updates the existing record instead of creating a duplicate', function () {
    $customer = User::factory()->create();
    $this->actingAs($customer)->postJson('/api/user/preferences', preferencePayload())->assertCreated();

    $desserts = FoodCategory::firstWhere('slug', 'desserts');

    $this->actingAs($customer)
        ->postJson('/api/user/preferences', preferencePayload([
            'categories' => [$desserts->id],
            'budget_range' => 'above_500',
            'preferred_location' => 'roxas',
        ]))
        ->assertOk();

    expect(UserPreference::where('user_id', $customer->id)->count())->toBe(1);

    $preference = $customer->preference()->with('categories')->first();

    expect($preference->budget_range)->toBe(BudgetRange::Above500)
        ->and($preference->preferred_location)->toBe(Municipality::Roxas)
        ->and($preference->categories->pluck('id')->all())->toBe([$desserts->id]);

    $this->assertDatabaseCount('user_preferred_categories', 1);
});

test('each customer keeps independent preferences', function () {
    [$first, $second] = User::factory()->count(2)->create();

    $this->actingAs($first)->postJson('/api/user/preferences', preferencePayload())->assertCreated();
    $this->actingAs($second)->postJson('/api/user/preferences', preferencePayload([
        'categories' => FoodCategory::whereIn('slug', ['pork', 'beef', 'snacks'])->pluck('id')->all(),
        'budget_range' => 'below_100',
        'preferred_location' => 'bongabong',
    ]))->assertCreated();

    expect($first->preference->budget_range)->toBe(BudgetRange::From100To200)
        ->and($first->preference->categories)->toHaveCount(2)
        ->and($second->preference->budget_range)->toBe(BudgetRange::Below100)
        ->and($second->preference->categories)->toHaveCount(3);
});

test('a user id in the payload is ignored', function () {
    [$customer, $other] = User::factory()->count(2)->create();

    $this->actingAs($customer)
        ->postJson('/api/user/preferences', preferencePayload(['user_id' => $other->id]))
        ->assertCreated();

    expect($customer->preference)->not->toBeNull()
        ->and($other->preference)->toBeNull();
});

test('invalid preferences are rejected and nothing is saved', function (array $overrides, string $field) {
    $customer = User::factory()->create();

    $this->actingAs($customer)
        ->postJson('/api/user/preferences', preferencePayload($overrides))
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);

    $this->assertDatabaseCount('user_preferences', 0);
    $this->assertDatabaseCount('user_preferred_categories', 0);
})->with([
    'no categories' => [['categories' => []], 'categories'],
    'unknown category' => [['categories' => [999]], 'categories.0'],
    'no budget' => [['budget_range' => null], 'budget_ranges'],
    'unknown budget' => [['budget_range' => 'cheap'], 'budget_ranges.0'],
    'empty budget list' => [['budget_range' => null, 'budget_ranges' => []], 'budget_ranges'],
    'repeated budget' => [['budget_ranges' => ['100_200', '100_200']], 'budget_ranges.0'],
    'Pola is outside the 2nd District' => [['preferred_location' => 'pola'], 'preferred_locations.0'],
    'Pola among several municipalities' => [['preferred_locations' => ['gloria', 'pola']], 'preferred_locations.1'],
    'unknown dish preference' => [['food_attributes' => ['gluten_free']], 'food_attributes.0'],
    'unknown location' => [['preferred_location' => 'manila'], 'preferred_locations.0'],
]);

test('a customer can pick several budget ranges and municipalities', function () {
    $customer = User::factory()->create();
    $chicken = FoodCategory::whereIn('slug', ['chicken'])->pluck('id')->all();

    $this->actingAs($customer)
        ->postJson('/api/user/preferences', [
            'categories' => $chicken,
            'budget_ranges' => ['201_300', '100_200'],
            'preferred_locations' => ['roxas', 'gloria'],
        ])
        ->assertCreated()
        ->assertJsonPath('data.budget_ranges.0.value', '100_200')
        ->assertJsonPath('data.budget_ranges.1.value', '201_300')
        ->assertJsonPath('data.budget_range_label', '₱100–₱200 or ₱201–₱300')
        ->assertJsonPath('data.preferred_locations.0.value', 'gloria')
        ->assertJsonPath('data.preferred_locations.1.value', 'roxas')
        ->assertJsonPath('data.preferred_location_label', 'Gloria or Roxas')
        // The single fields keep the highest budget and the first municipality for older readers.
        ->assertJsonPath('data.budget_range', '201_300')
        ->assertJsonPath('data.preferred_location', 'gloria');

    $preference = $customer->preference->fresh();

    expect($preference->budget_ranges)->toBe(['100_200', '201_300'])
        ->and($preference->preferred_locations)->toBe(['gloria', 'roxas'])
        ->and($preference->budget_range)->toBe(BudgetRange::From201To300)
        ->and($preference->preferred_location)->toBe(Municipality::Gloria);

    // Choosing "anywhere" again clears every municipality.
    $this->actingAs($customer)
        ->postJson('/api/user/preferences', ['categories' => $chicken, 'budget_ranges' => ['100_200'], 'preferred_locations' => []])
        ->assertOk()
        ->assertJsonPath('data.preferred_locations', [])
        ->assertJsonPath('data.preferred_location', null)
        ->assertJsonPath('data.preferred_location_label', null);
});

test('preferences saved before multiple selection still load as one-item lists', function () {
    $customer = User::factory()->create();
    $customer->preference()->create(['budget_range' => '301_500', 'preferred_location' => 'bansud', 'is_completed' => true]);

    $this->actingAs($customer)
        ->getJson('/api/user/preferences')
        ->assertOk()
        ->assertJsonPath('data.budget_ranges', [['value' => '301_500', 'label' => '₱301–₱500']])
        ->assertJsonPath('data.preferred_locations', [['value' => 'bansud', 'label' => 'Bansud']]);
});

test('the municipality and dish preferences are optional and dish preferences are saved', function () {
    $customer = User::factory()->create();

    $this->actingAs($customer)
        ->postJson('/api/user/preferences', preferencePayload(['preferred_location' => null, 'food_attributes' => ['spicy', 'vegetarian']]))
        ->assertCreated()
        ->assertJsonPath('data.preferred_location', null)
        ->assertJsonPath('data.food_attributes.0.value', 'spicy')
        ->assertJsonPath('data.food_attributes.1.label', 'Vegetarian');

    expect($customer->preference->fresh()->food_attributes)->toBe(['spicy', 'vegetarian'])
        ->and($customer->preference->fresh()->is_completed)->toBeTrue();
});

test('the preference options never offer Pola', function () {
    $this->actingAs(User::factory()->create())
        ->getJson('/api/user/preferences')
        ->assertOk()
        ->assertJsonMissing(['value' => 'pola'])
        ->assertJsonCount(count(FoodAttribute::cases()), 'options.food_attributes');
});
