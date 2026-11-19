<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\PersonalAccessToken;

uses(RefreshDatabase::class);

/**
 * Issues a token through the API, the way a real client would.
 */
function issueToken(User $user, string $device = 'Test client'): string
{
    return test()->postJson('/api/v1/tokens', [
        'email' => $user->email,
        'password' => 'password',
        'device_name' => $device,
    ])->assertCreated()->json('token');
}

/**
 * Guards cache the authenticated user for the whole test; real requests each start fresh.
 */
function freshRequest(): void
{
    app('auth')->forgetGuards();
}

test('valid credentials issue a bearer token that authenticates API requests', function () {
    $customer = User::factory()->create();

    $response = $this->postJson('/api/v1/tokens', [
        'email' => strtoupper($customer->email),
        'password' => 'password',
        'device_name' => 'Reporting script',
    ]);

    $response->assertCreated()
        ->assertJsonPath('token_type', 'Bearer')
        ->assertJsonPath('token_details.name', 'Reporting script')
        ->assertJsonPath('data.id', $customer->id)
        ->assertJsonStructure(['token', 'token_details' => ['id', 'abilities', 'expires_at', 'created_at'], 'message']);

    $token = $response->json('token');
    expect(PersonalAccessToken::findToken($token)->tokenable->is($customer))->toBeTrue();

    $this->withToken($token)->getJson('/api/v1/user')->assertOk()->assertJsonPath('data.id', $customer->id);
});

test('tokens are stored hashed, never in plain text', function () {
    $token = issueToken(User::factory()->create());

    [, $secret] = explode('|', $token, 2);

    expect(PersonalAccessToken::query()->value('token'))->toBe(hash('sha256', $secret));
});

test('wrong credentials are refused and count towards the per-email lockout', function () {
    $customer = User::factory()->create();
    $attempt = fn () => $this->postJson('/api/v1/tokens', ['email' => $customer->email, 'password' => 'wrong', 'device_name' => 'x']);

    $attempt()->assertUnprocessable()->assertJsonValidationErrors('email');
    $attempt()->assertUnprocessable();
    $attempt()->assertStatus(429);

    $this->postJson('/api/v1/tokens', ['email' => $customer->email, 'password' => 'password', 'device_name' => 'x'])->assertStatus(429);
    expect(PersonalAccessToken::count())->toBe(0);
});

test('suspended accounts cannot get a token', function () {
    $user = User::factory()->suspended()->create();

    $this->postJson('/api/v1/tokens', ['email' => $user->email, 'password' => 'password', 'device_name' => 'x'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('email');

    expect(PersonalAccessToken::count())->toBe(0);
});

test('a device name is required', function () {
    $customer = User::factory()->create();

    $this->postJson('/api/v1/tokens', ['email' => $customer->email, 'password' => 'password'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('device_name');
});

test('an invalid or missing token is unauthenticated', function () {
    $this->getJson('/api/v1/user')->assertUnauthorized()->assertJsonPath('message', 'Unauthenticated.');
    $this->withToken('1|not-a-real-token')->getJson('/api/v1/user')->assertUnauthorized();
});

test('the current token can be revoked and stops working immediately', function () {
    $token = issueToken(User::factory()->create());

    $this->withToken($token)->deleteJson('/api/v1/tokens/current')->assertOk()->assertJsonPath('message', 'Your API token has been revoked.');

    freshRequest();
    $this->withToken($token)->getJson('/api/v1/user')->assertUnauthorized();
    expect(PersonalAccessToken::count())->toBe(0);
});

test('logging out with a token revokes that token only', function () {
    $customer = User::factory()->create();
    $phone = issueToken($customer, 'Phone');
    $laptop = issueToken($customer, 'Laptop');

    $this->withToken($phone)->postJson('/api/v1/logout')->assertOk();

    freshRequest();
    $this->withToken($phone)->getJson('/api/v1/user')->assertUnauthorized();
    freshRequest();
    $this->withToken($laptop)->getJson('/api/v1/user')->assertOk();
});

test('users list their own tokens and can revoke one by id, but not another user’s', function () {
    $customer = User::factory()->create();
    $other = User::factory()->create();
    $mine = issueToken($customer, 'Phone');
    issueToken($customer, 'Laptop');
    issueToken($other, 'Not mine');
    $othersTokenId = $other->tokens()->value('id');

    $list = $this->withToken($mine)->getJson('/api/v1/tokens')->assertOk()->assertJsonCount(2, 'data');
    expect(collect($list->json('data'))->pluck('name')->sort()->values()->all())->toBe(['Laptop', 'Phone'])
        ->and(collect($list->json('data'))->firstWhere('name', 'Phone')['is_current'])->toBeTrue()
        ->and(collect($list->json('data'))->firstWhere('name', 'Laptop')['is_current'])->toBeFalse();

    $this->withToken($mine)->deleteJson("/api/v1/tokens/{$othersTokenId}")->assertNotFound();
    expect($other->tokens()->count())->toBe(1);

    $laptopId = $customer->tokens()->where('name', 'Laptop')->value('id');
    $this->withToken($mine)->deleteJson("/api/v1/tokens/{$laptopId}")->assertOk();
    expect($customer->tokens()->pluck('name')->all())->toBe(['Phone']);
});

test('all of a user’s tokens can be revoked at once', function () {
    $customer = User::factory()->create();
    $token = issueToken($customer, 'Phone');
    issueToken($customer, 'Laptop');

    $this->withToken($token)->deleteJson('/api/v1/tokens')->assertOk()->assertJsonPath('revoked', 2);

    expect($customer->tokens()->count())->toBe(0);
});

test('revoking "the current token" from a browser session explains what to do instead', function () {
    $this->actingAs(User::factory()->create())
        ->deleteJson('/api/v1/tokens/current')
        ->assertBadRequest();
});

test('changing the password revokes every other token', function () {
    $customer = User::factory()->create();
    $current = issueToken($customer, 'Current');
    issueToken($customer, 'Old phone');

    $this->withToken($current)->putJson('/api/v1/user/password', [
        'current_password' => 'password',
        'password' => 'Tamaraw#Trail2026',
        'password_confirmation' => 'Tamaraw#Trail2026',
    ])->assertOk();

    expect($customer->tokens()->pluck('name')->all())->toBe(['Current']);
});

test('changing the password in a browser session revokes all tokens', function () {
    $customer = User::factory()->create();
    issueToken($customer, 'Old phone');

    $this->actingAs($customer)->putJson('/api/user/password', [
        'current_password' => 'password',
        'password' => 'Tamaraw#Trail2026',
        'password_confirmation' => 'Tamaraw#Trail2026',
    ])->assertOk();

    expect($customer->tokens()->count())->toBe(0);
});

test('the browser session login and logout are unchanged', function () {
    $customer = User::factory()->create();
    $this->withHeader('Origin', config('app.frontend_url'));

    $this->postJson('/api/login', ['email' => $customer->email, 'password' => 'password'])->assertOk();
    $this->getJson('/api/user')->assertOk();
    $this->postJson('/api/logout')->assertOk()->assertJsonPath('message', 'You have been logged out.');
});
