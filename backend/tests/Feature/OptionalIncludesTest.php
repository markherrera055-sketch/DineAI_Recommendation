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
    $this->admin = User::factory()->admin()->create();
    $this->restaurant = Restaurant::factory()->create();
    $this->restaurant->categories()->attach(FoodCategory::where('slug', 'seafood')->value('id'));
    MenuItem::factory()->for($this->restaurant)->create(['name' => 'Sinigang']);
    MenuItem::factory()->for($this->restaurant)->create(['name' => 'Adobo']);
    MenuItem::factory()->for($this->restaurant)->create(['name' => 'Archived dish'])->delete();
});

test('the restaurant list leaves optional data out by default', function () {
    $restaurant = $this->actingAs($this->admin)->getJson('/api/v1/admin/restaurants')->assertOk()->json('data.0');

    expect($restaurant)->not->toHaveKey('categories')
        ->and($restaurant)->not->toHaveKey('menu_items')
        ->and($restaurant['menu_items_count'])->toBe(2);
});

test('the restaurant list loads only the requested includes', function () {
    $this->actingAs($this->admin)->getJson('/api/v1/admin/restaurants?include=categories')
        ->assertOk()
        ->assertJsonPath('data.0.categories.0.slug', 'seafood')
        ->assertJsonMissingPath('data.0.menu_items');

    $this->actingAs($this->admin)->getJson('/api/v1/admin/restaurants?include=menu_items,categories')
        ->assertOk()
        ->assertJsonCount(1, 'data.0.categories')
        ->assertJsonPath('data.0.menu_items.*.name', ['Adobo', 'Sinigang']);
});

test('a restaurant’s menu is included only on request, without archived dishes', function () {
    $url = "/api/v1/admin/restaurants/{$this->restaurant->id}";

    $this->actingAs($this->admin)->getJson($url)->assertOk()->assertJsonMissingPath('data.menu_items');

    $this->actingAs($this->admin)->getJson("{$url}?include=menu_items")
        ->assertOk()
        ->assertJsonCount(2, 'data.menu_items')
        ->assertJsonPath('data.menu_items.0.name', 'Adobo')
        ->assertJsonStructure(['data' => ['menu_items' => [['id', 'name', 'price', 'is_available', 'category']]], 'history']);
});

test('unknown includes are rejected instead of silently ignored', function () {
    $this->actingAs($this->admin)->getJson('/api/v1/admin/restaurants?include=owner_password')
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['include' => 'Unknown include: owner_password. Allowed: categories, menu_items.']);

    $this->actingAs($this->admin)->getJson('/api/v1/admin/restaurants?include[]=categories')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('include');
});

test('duplicate and blank include names are tolerated', function () {
    $this->actingAs($this->admin)->getJson('/api/v1/admin/restaurants?include=menu_items,,menu_items,%20')
        ->assertOk()
        ->assertJsonCount(2, 'data.0.menu_items');
});
