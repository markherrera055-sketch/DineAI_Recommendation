<?php

use App\Enums\TokenAbility;
use App\Enums\UserRole;
use App\Models\MenuItem;
use App\Models\Restaurant;
use App\Models\User;
use Database\Seeders\FoodCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

/**
 * Creates a token with exactly these abilities, bypassing the issuing endpoint's rules.
 *
 * @param  list<TokenAbility>|list<string>  $abilities
 */
function tokenWith(User $user, array $abilities): string
{
    return $user->createToken('test', array_map(fn ($ability) => $ability instanceof TokenAbility ? $ability->value : $ability, $abilities))->plainTextToken;
}

test('every endpoint behind an approved account requires a token ability', function () {
    $always = ['v1.user', 'v1.logout', 'v1.tokens.index', 'v1.tokens.destroy-current', 'v1.tokens.destroy-all', 'v1.tokens.destroy'];
    $known = array_map(fn (TokenAbility $ability) => $ability->value, TokenAbility::cases());

    $protected = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => str_starts_with($route->getName() ?? '', 'v1.') && in_array('auth:sanctum', $route->gatherMiddleware(), true))
        ->reject(fn ($route) => in_array($route->getName(), $always, true));

    expect($protected)->not->toBeEmpty();

    foreach ($protected as $route) {
        $abilities = collect($route->gatherMiddleware())
            ->filter(fn ($middleware) => is_string($middleware) && str_starts_with($middleware, 'ability:'))
            ->flatMap(fn (string $middleware) => explode(',', substr($middleware, strlen('ability:'))));

        expect($abilities)->not->toBeEmpty("{$route->getName()} has no ability check");
        foreach ($abilities as $ability) {
            expect($known)->toContain($ability);
        }
    }
});

test('issued tokens carry the abilities of the user’s role', function (UserRole $role) {
    $user = User::factory()->create(['role' => $role]);

    $abilities = $this->postJson('/api/v1/tokens', ['email' => $user->email, 'password' => 'password', 'device_name' => 'x'])
        ->assertCreated()
        ->json('token_details.abilities');

    expect($abilities)->toBe(TokenAbility::names(TokenAbility::forRole($role)));
})->with([UserRole::Customer, UserRole::RestaurantOwner, UserRole::Admin]);

test('a token without the required ability is refused with 403', function () {
    $this->seed(FoodCategorySeeder::class);
    $customer = User::factory()->create();
    $readOnly = tokenWith($customer, [TokenAbility::CatalogRead, TokenAbility::FavoritesRead]);
    $restaurant = Restaurant::factory()->create();

    $this->withToken($readOnly)->getJson('/api/v1/food-categories')->assertOk();
    $this->withToken($readOnly)->getJson('/api/v1/customer/favorites')->assertOk();

    $this->withToken($readOnly)->putJson("/api/v1/customer/restaurants/{$restaurant->id}/favorite")->assertForbidden();
    expect($customer->favoriteRestaurants()->count())->toBe(0);
});

test('a token with the ability can use the endpoint', function () {
    $customer = User::factory()->create();
    $token = tokenWith($customer, [TokenAbility::FavoritesWrite]);
    $restaurant = Restaurant::factory()->create();

    $this->withToken($token)->putJson("/api/v1/customer/restaurants/{$restaurant->id}/favorite")->assertSuccessful();

    expect($customer->favoriteRestaurants()->count())->toBe(1);
});

test('abilities never widen what the role allows', function () {
    $customer = User::factory()->create();
    $token = tokenWith($customer, [TokenAbility::AdminRead, TokenAbility::UsersManage]);

    $this->withToken($token)->getJson('/api/v1/admin/users?role=customer')->assertForbidden();
});

test('owner tokens can be limited to reading their restaurant', function () {
    $owner = User::factory()->restaurantOwner()->create();
    $restaurant = Restaurant::factory()->ownedBy($owner)->create();
    $dish = MenuItem::factory()->for($restaurant)->create(['name' => 'Lechon']);
    $token = tokenWith($owner, [TokenAbility::OwnRestaurantRead]);

    $this->withToken($token)->getJson('/api/v1/owner/restaurant')->assertOk();
    $this->withToken($token)->patchJson("/api/v1/owner/menu-items/{$dish->id}", ['name' => 'Changed'])->assertForbidden();
    $this->withToken($token)->deleteJson("/api/v1/owner/menu-items/{$dish->id}")->assertForbidden();

    expect($dish->fresh()->name)->toBe('Lechon');
});

test('the React app’s session requests are not limited by abilities', function () {
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)->getJson('/api/admin/users?role=customer')->assertOk();
    $this->actingAs($admin)->getJson('/api/v1/admin/users?role=customer')->assertOk();
});

test('a real session login is not limited by abilities', function () {
    $owner = User::factory()->restaurantOwner()->create();
    $dish = MenuItem::factory()->for(Restaurant::factory()->ownedBy($owner)->create())->create();
    $this->withHeader('Origin', config('app.frontend_url'));

    $this->postJson('/api/login', ['email' => $owner->email, 'password' => 'password'])->assertOk();
    $this->patchJson("/api/v1/owner/menu-items/{$dish->id}", ['is_available' => false])->assertOk();
    $this->deleteJson("/api/v1/owner/menu-items/{$dish->id}")->assertOk();
});

test('a token with the wildcard ability is still limited to its role', function () {
    $owner = User::factory()->restaurantOwner()->create();
    Restaurant::factory()->ownedBy($owner)->create();
    $token = tokenWith($owner, ['*']);

    $this->withToken($token)->getJson('/api/v1/owner/restaurant')->assertOk();
    $this->withToken($token)->getJson('/api/v1/admin/dashboard')->assertForbidden();
});

test('a token can always see the user and revoke itself, whatever its abilities', function () {
    $customer = User::factory()->create();
    $token = tokenWith($customer, []);

    $this->withToken($token)->getJson('/api/v1/user')->assertOk();
    $this->withToken($token)->getJson('/api/v1/food-categories')->assertForbidden();
    $this->withToken($token)->deleteJson('/api/v1/tokens/current')->assertOk();
});
