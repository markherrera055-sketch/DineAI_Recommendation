<?php

use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withHeader('Origin', config('app.frontend_url'));
});

const STRONG_PASSWORD = 'Tamaraw#Trail2026';

dataset('weak passwords', [
    'too short' => 'Ab1!short',
    'no uppercase letter' => 'tamaraw#trail2026',
    'no lowercase letter' => 'TAMARAW#TRAIL2026',
    'no number' => 'Tamaraw#TrailSouth',
    'no special character' => 'TamarawTrail2026',
    'common word with suffix' => 'Password123!',
    'common word with look-alike symbols' => 'P@ssw0rd2026!',
    'common word with prefix' => '2026!Welcome',
    'few different characters' => 'Aa1!Aa1!Aa1!',
    'contains the email name' => 'Juandelacruz#9',
    'longer than 72 characters' => str_repeat('Ab1!', 19),
]);

function registerWith(string $password): TestResponse
{
    return test()->postJson('/api/register/customer', [
        'name' => 'Juan Dela Cruz',
        'email' => 'juandelacruz@example.com',
        'password' => $password,
        'password_confirmation' => $password,
    ]);
}

test('registration rejects weak passwords', function (string $password) {
    registerWith($password)->assertUnprocessable()->assertJsonValidationErrors('password');

    expect(User::where('email', 'juandelacruz@example.com')->exists())->toBeFalse();
})->with('weak passwords');

test('registration accepts a strong password and stores only its bcrypt hash', function () {
    registerWith(STRONG_PASSWORD)->assertCreated()->assertJsonMissingPath('data.password');

    $user = User::firstWhere('email', 'juandelacruz@example.com');
    expect($user->password)->not->toBe(STRONG_PASSWORD)
        ->and(Hash::info($user->password)['algoName'])->toBe('bcrypt')
        ->and(Hash::check(STRONG_PASSWORD, $user->password))->toBeTrue();
});

test('changing a password enforces the policy', function (string $password) {
    $user = User::factory()->create(['email' => 'juandelacruz@example.com']);

    $this->actingAs($user)->putJson('/api/user/password', [
        'current_password' => 'password',
        'password' => $password,
        'password_confirmation' => $password,
    ])->assertUnprocessable()->assertJsonValidationErrors('password');

    expect(Hash::check('password', $user->fresh()->password))->toBeTrue();
})->with('weak passwords');

test('changing a password to a strong one works', function () {
    $user = User::factory()->restaurantOwner()->create();

    $this->actingAs($user)->putJson('/api/user/password', [
        'current_password' => 'password',
        'password' => STRONG_PASSWORD,
        'password_confirmation' => STRONG_PASSWORD,
    ])->assertOk();

    expect(Hash::check(STRONG_PASSWORD, $user->fresh()->password))->toBeTrue();
});

test('the administrator password and admin-created owner passwords follow the policy', function () {
    $admin = User::factory()->admin()->create();
    $restaurant = Restaurant::factory()->create();

    $this->actingAs($admin)->putJson('/api/admin/account', [
        'name' => $admin->name,
        'email' => $admin->email,
        'current_password' => 'password',
        'password' => 'adminpassword1',
        'password_confirmation' => 'adminpassword1',
    ])->assertUnprocessable()->assertJsonValidationErrors('password');

    $owner = [
        'name' => 'Rosa Reyes',
        'email' => 'rosa@example.com',
        'contact_number' => '0917 123 4567',
        'restaurant_id' => $restaurant->id,
        'status' => 'approved',
    ];

    $this->actingAs($admin)->postJson('/api/admin/users/restaurant-owners', [...$owner, 'password' => 'temporary1', 'password_confirmation' => 'temporary1'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('password');

    $this->actingAs($admin)->postJson('/api/admin/users/restaurant-owners', [...$owner, 'password' => STRONG_PASSWORD, 'password_confirmation' => STRONG_PASSWORD])
        ->assertCreated();
});

test('existing accounts keep logging in with their old weak passwords, which stay unchanged', function () {
    $user = User::factory()->create(['email' => 'legacy@example.com']);
    $user->forceFill(['password' => Hash::make('short1')])->save();
    $hashBefore = $user->fresh()->password;

    $this->postJson('/api/login', ['email' => 'legacy@example.com', 'password' => 'short1'])->assertOk();
    $this->assertAuthenticatedAs($user);

    expect($user->fresh()->password)->toBe($hashBefore);
});

test('passwords found in a data breach are rejected', function () {
    config(['dineai.passwords.check_compromised' => true]);
    $sha1 = strtoupper(sha1(STRONG_PASSWORD));
    Http::fake(['api.pwnedpasswords.com/range/'.substr($sha1, 0, 5) => Http::response(substr($sha1, 5).":1043\r\n0018A45C4D1DEF81644B54AB7F969B88D65:3")]);

    registerWith(STRONG_PASSWORD)->assertUnprocessable()->assertJsonValidationErrors('password');

    // Only the 5-character hash prefix is sent, never the password.
    Http::assertSent(fn ($request) => $request->url() === 'https://api.pwnedpasswords.com/range/'.substr($sha1, 0, 5)
        && ! str_contains($request->url().$request->body(), STRONG_PASSWORD));
});

test('sign-up still works when the breach check service is unreachable', function () {
    config(['dineai.passwords.check_compromised' => true]);
    Http::fake(fn () => throw new ConnectionException('offline'));

    registerWith(STRONG_PASSWORD)->assertCreated();
});

test('role and status cannot be mass assigned, even through the profile form', function () {
    $user = User::factory()->create();

    expect((new User)->fill(['role' => 'admin', 'status' => 'approved'])->getAttributes())->not->toHaveKeys(['role', 'status']);

    $this->actingAs($user)->putJson('/api/user/profile', ['name' => 'Juan', 'email' => $user->email, 'role' => 'admin', 'status' => 'suspended'])->assertOk();

    expect($user->fresh())
        ->role->value->toBe('customer')
        ->status->value->toBe('approved');
});

test('protected endpoints refuse guests with 401 and other roles with 403', function () {
    $this->getJson('/api/user')->assertUnauthorized();
    $this->putJson('/api/user/password', [])->assertUnauthorized();
    $this->getJson('/api/admin/users?role=customer')->assertUnauthorized();

    $this->actingAs(User::factory()->create())->getJson('/api/admin/users?role=customer')->assertForbidden();
});
