<?php

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

beforeEach(function () {
    // Requests from the SPA origin are treated as stateful (session) requests by Sanctum.
    $this->withHeader('Origin', config('app.frontend_url'));
});

function registrationPayload(array $overrides = []): array
{
    return array_merge([
        'name' => 'Mark Dela Cruz',
        'email' => 'mark@example.com',
        'password' => 'secret-pass-123',
        'password_confirmation' => 'secret-pass-123',
        'role' => 'customer',
    ], $overrides);
}

test('a customer can register and the account is stored with a hashed password', function () {
    $response = $this->postJson('/api/register', registrationPayload());

    $response->assertCreated()
        ->assertJsonPath('data.email', 'mark@example.com')
        ->assertJsonPath('data.role', 'customer')
        ->assertJsonMissingPath('data.password');

    $user = User::firstWhere('email', 'mark@example.com');

    expect($user)->not->toBeNull()
        ->and($user->role)->toBe(UserRole::Customer)
        ->and($user->password)->not->toBe('secret-pass-123')
        ->and(Hash::check('secret-pass-123', $user->password))->toBeTrue();

    $this->assertAuthenticatedAs($user);
});

test('a restaurant owner or staff member can register', function () {
    $this->postJson('/api/register', registrationPayload(['role' => 'restaurant_staff']))
        ->assertCreated()
        ->assertJsonPath('data.role', 'restaurant_staff');

    expect(User::firstWhere('email', 'mark@example.com')->role)->toBe(UserRole::RestaurantStaff);
});

test('registration cannot assign the administrator role', function () {
    $this->postJson('/api/register', registrationPayload(['role' => 'admin']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('role');

    expect(User::count())->toBe(0);
});

test('registration rejects a duplicate email address', function () {
    User::factory()->create(['email' => 'mark@example.com']);

    $this->postJson('/api/register', registrationPayload(['email' => 'MARK@example.com']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['email' => 'An account with this email address already exists.']);
});

test('registration validates required fields, email format and password confirmation', function () {
    $this->postJson('/api/register', [
        'name' => '',
        'email' => 'not-an-email',
        'password' => 'secret-pass-123',
        'password_confirmation' => 'different-pass',
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['name', 'email', 'password', 'role']);
});

test('a user can log in with credentials stored in the database', function () {
    $user = User::factory()->create(['email' => 'mark@example.com', 'password' => 'secret-pass-123']);

    $this->postJson('/api/login', ['email' => 'mark@example.com', 'password' => 'secret-pass-123'])
        ->assertOk()
        ->assertJsonPath('data.id', $user->id)
        ->assertJsonMissingPath('data.password');

    $this->assertAuthenticatedAs($user);
});

test('login fails with an incorrect password', function () {
    User::factory()->create(['email' => 'mark@example.com', 'password' => 'secret-pass-123']);

    $this->postJson('/api/login', ['email' => 'mark@example.com', 'password' => 'wrong-password'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['email' => 'These credentials do not match our records.']);

    $this->assertGuest();
});

test('the current user endpoint returns the signed in user', function () {
    $user = User::factory()->restaurantStaff()->create();

    $this->actingAs($user)
        ->getJson('/api/user')
        ->assertOk()
        ->assertJsonPath('data.email', $user->email)
        ->assertJsonPath('data.role', 'restaurant_staff');
});

test('logging out ends the session', function () {
    User::factory()->create(['email' => 'mark@example.com', 'password' => 'secret-pass-123']);

    $this->postJson('/api/login', ['email' => 'mark@example.com', 'password' => 'secret-pass-123'])->assertOk();

    $this->postJson('/api/logout')->assertOk();

    $this->assertGuest('web');
});

test('guests cannot access protected endpoints', function () {
    $this->getJson('/api/user')->assertUnauthorized();
    $this->postJson('/api/logout')->assertUnauthorized();
    $this->getJson('/api/customer/discover')->assertUnauthorized();
    $this->getJson('/api/owner/dashboard')->assertUnauthorized();
});
