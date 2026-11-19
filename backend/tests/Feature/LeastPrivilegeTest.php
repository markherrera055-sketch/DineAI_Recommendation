<?php

use App\Enums\TokenAbility;
use App\Enums\UserRole;
use App\Models\Restaurant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\PersonalAccessToken;

uses(RefreshDatabase::class);

/**
 * @param  array<string, mixed>  $extra
 */
function requestToken(User $user, array $extra = []): TestResponse
{
    return test()->postJson('/api/v1/tokens', ['email' => $user->email, 'password' => 'password', 'device_name' => 'x', ...$extra]);
}

test('each role’s abilities are disjoint where they should be', function () {
    $customer = TokenAbility::names(TokenAbility::forRole(UserRole::Customer));
    $owner = TokenAbility::names(TokenAbility::forRole(UserRole::RestaurantOwner));
    $admin = TokenAbility::names(TokenAbility::forRole(UserRole::Admin));

    // Nobody but administrators gets an administrator or "any restaurant" ability.
    foreach ([...$customer, ...$owner] as $ability) {
        expect($ability)->not->toStartWith('admin:')
            ->and(in_array($ability, ['users:manage', 'restaurants:manage', 'menu-items:create', 'menu-items:update', 'menu-items:delete', 'categories:manage', 'reviews:moderate', 'applications:review'], true))->toBeFalse();
    }
    // Administrators don't get owner-only or customer-only abilities they have no use for.
    expect(array_intersect($admin, $owner))->toBe(['catalog:read'])
        ->and(array_values(array_intersect($admin, $customer)))->toBe(['catalog:read']);
});

test('clients can ask for a narrower token', function () {
    $customer = User::factory()->create();

    $response = requestToken($customer, ['abilities' => ['catalog:read', 'restaurants:read']])->assertCreated();

    expect($response->json('token_details.abilities'))->toBe(['catalog:read', 'restaurants:read']);
    $this->withToken($response->json('token'))->getJson('/api/v1/customer/favorites')->assertForbidden();
});

test('a token can never get an ability outside the user’s role', function () {
    $customer = User::factory()->create();

    requestToken($customer, ['abilities' => ['restaurants:read', 'users:manage']])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['abilities' => 'A Customer token cannot have: users:manage.']);

    requestToken(User::factory()->restaurantOwner()->create(), ['abilities' => ['menu-items:update']])
        ->assertJsonValidationErrors('abilities');

    expect(PersonalAccessToken::count())->toBe(0);
});

test('the wildcard and unknown abilities are refused', function () {
    $admin = User::factory()->admin()->create();

    requestToken($admin, ['abilities' => ['*']])->assertJsonValidationErrors('abilities.0');
    requestToken($admin, ['abilities' => ['root']])->assertJsonValidationErrors('abilities.0');
    requestToken($admin, ['abilities' => []])->assertJsonValidationErrors('abilities');

    expect(PersonalAccessToken::count())->toBe(0);
});

test('tokens expire after the configured lifetime, or sooner when asked', function () {
    $customer = User::factory()->create();
    config(['dineai.api_tokens.max_lifetime_days' => 30]);

    $default = requestToken($customer)->assertCreated()->json('token_details.expires_at');
    expect(CarbonImmutable::parse($default)->diffInDays(now(), true))->toEqualWithDelta(30, 0.01);

    $short = requestToken($customer, ['expires_in_days' => 7])->assertCreated()->json('token_details.expires_at');
    expect(CarbonImmutable::parse($short)->diffInDays(now(), true))->toEqualWithDelta(7, 0.01);

    requestToken($customer, ['expires_in_days' => 31])->assertJsonValidationErrors('expires_in_days');
});

test('an expired token is refused', function () {
    $customer = User::factory()->create();
    $token = requestToken($customer, ['expires_in_days' => 1])->json('token');

    $this->travel(25)->hours();

    $this->withToken($token)->getJson('/api/v1/user')->assertUnauthorized();
});

test('suspending an account revokes its tokens, and reactivating does not restore them', function () {
    $admin = User::factory()->admin()->create();
    $owner = User::factory()->restaurantOwner()->create();
    Restaurant::factory()->ownedBy($owner)->create();
    $token = requestToken($owner)->json('token');

    $this->actingAs($admin)->patchJson("/api/v1/admin/users/{$owner->id}/suspend")->assertOk();
    expect($owner->tokens()->count())->toBe(0);

    $this->actingAs($admin)->patchJson("/api/v1/admin/users/{$owner->id}/reactivate")->assertOk();
    app('auth')->forgetGuards();
    $this->withToken($token)->getJson('/api/v1/owner/restaurant')->assertUnauthorized();
});

test('a read-only owner token cannot change anything', function () {
    $owner = User::factory()->restaurantOwner()->create();
    Restaurant::factory()->ownedBy($owner)->create(['name' => 'Kusina']);
    $token = requestToken($owner, ['abilities' => ['restaurant:own:read']])->json('token');

    $this->withToken($token)->getJson('/api/v1/owner/restaurant')->assertOk();
    $this->withToken($token)->postJson('/api/v1/owner/menu-items', ['name' => 'X', 'price' => 1, 'is_available' => true])->assertForbidden();
    $this->withToken($token)->putJson('/api/v1/user/profile', ['name' => 'Changed'])->assertForbidden();
    $this->withToken($token)->postJson('/api/v1/owner/roi-records', [])->assertForbidden();
});
