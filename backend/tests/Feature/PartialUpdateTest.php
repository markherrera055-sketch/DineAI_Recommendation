<?php

use App\Models\FoodCategory;
use App\Models\MenuItem;
use App\Models\Restaurant;
use App\Models\User;
use Database\Seeders\FoodCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(FoodCategorySeeder::class);
    $this->owner = User::factory()->restaurantOwner()->create();
    $this->restaurant = Restaurant::factory()->ownedBy($this->owner)->create();
    $this->dish = MenuItem::factory()->for($this->restaurant)->create([
        'name' => 'Kare-kare',
        'description' => 'Oxtail in peanut sauce',
        'price' => 350,
        'is_available' => true,
        'food_category_id' => FoodCategory::where('slug', 'seafood')->value('id'),
        'food_attributes' => ['for_sharing'],
    ]);
    $this->url = "/api/v1/owner/menu-items/{$this->dish->id}";
});

test('PATCH changes only the fields that are sent', function () {
    $this->actingAs($this->owner)->patchJson($this->url, ['is_available' => false])
        ->assertOk()
        ->assertJsonPath('data.is_available', false)
        ->assertJsonPath('data.name', 'Kare-kare')
        ->assertJsonPath('message', 'The dish has been updated.');

    $dish = $this->dish->fresh();
    expect($dish->is_available)->toBeFalse()
        ->and($dish->name)->toBe('Kare-kare')
        ->and($dish->description)->toBe('Oxtail in peanut sauce')
        ->and((float) $dish->price)->toBe(350.0)
        ->and($dish->food_attributes)->toBe(['for_sharing'])
        ->and($dish->food_category_id)->not->toBeNull();
});

test('PATCH can clear a nullable field when it is sent as null', function () {
    $this->actingAs($this->owner)->patchJson($this->url, ['description' => null, 'price' => 299.5])->assertOk();

    $dish = $this->dish->fresh();
    expect($dish->description)->toBeNull()
        ->and((float) $dish->price)->toBe(299.5)
        ->and($dish->name)->toBe('Kare-kare');
});

test('PATCH validates the fields that are sent', function () {
    $this->actingAs($this->owner)->patchJson($this->url, ['price' => -1])->assertJsonValidationErrors('price');
    $this->actingAs($this->owner)->patchJson($this->url, ['name' => ''])->assertJsonValidationErrors('name');
    $this->actingAs($this->owner)->patchJson($this->url, ['food_attributes' => ['gluten_free']])->assertJsonValidationErrors('food_attributes.0');

    expect($this->dish->fresh()->name)->toBe('Kare-kare');
});

test('an empty PATCH is rejected', function () {
    $this->actingAs($this->owner)->patchJson($this->url, [])->assertJsonValidationErrors('fields');
    $this->actingAs($this->owner)->patchJson($this->url, ['restaurant_id' => 5])->assertJsonValidationErrors('fields');
});

test('PUT still requires the whole dish', function () {
    $this->actingAs($this->owner)->putJson($this->url, ['is_available' => false])
        ->assertJsonValidationErrors(['name', 'price']);
});

test('PATCH cannot touch another owner’s dish', function () {
    $other = User::factory()->restaurantOwner()->create();
    Restaurant::factory()->ownedBy($other)->create();

    $this->actingAs($other)->patchJson($this->url, ['is_available' => false])->assertForbidden();
    expect($this->dish->fresh()->is_available)->toBeTrue();
});
