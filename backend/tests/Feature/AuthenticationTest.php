<?php

use App\Enums\AccountStatus;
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
        'password' => 'Tamaraw#Trail2026',
        'password_confirmation' => 'Tamaraw#Trail2026',
    ], $overrides);
}

test('a customer can register, is active immediately and the password is hashed', function () {
    $response = $this->postJson('/api/register/customer', registrationPayload());

    $response->assertCreated()
        ->assertJsonPath('data.email', 'mark@example.com')
        ->assertJsonPath('data.role', 'customer')
        ->assertJsonPath('data.status', 'approved')
        ->assertJsonPath('data.status_label', 'Active')
        ->assertJsonMissingPath('data.password');

    $user = User::firstWhere('email', 'mark@example.com');

    expect($user)->not->toBeNull()
        ->and($user->role)->toBe(UserRole::Customer)
        ->and($user->status)->toBe(AccountStatus::Approved)
        ->and($user->password)->not->toBe('Tamaraw#Trail2026')
        ->and(Hash::check('Tamaraw#Trail2026', $user->password))->toBeTrue();

    $this->assertAuthenticatedAs($user);
    $this->getJson('/api/user/preferences')->assertOk();
});

test('registration ignores any role or status sent by the client', function () {
    $this->postJson('/api/register/customer', registrationPayload(['role' => 'admin', 'status' => 'approved']))
        ->assertCreated()
        ->assertJsonPath('data.role', 'customer');

    expect(User::where('role', 'admin')->exists())->toBeFalse();
});

test('the old combined registration endpoint no longer exists', function () {
    $this->postJson('/api/register', registrationPayload(['role' => 'customer']))->assertNotFound();
});

test('registration rejects a duplicate email address', function () {
    User::factory()->create(['email' => 'mark@example.com']);

    $this->postJson('/api/register/customer', registrationPayload(['email' => 'MARK@example.com']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['email' => 'An account with this email address already exists.']);
});

test('registration validates required fields, email format and password confirmation', function () {
    $this->postJson('/api/register/customer', [
        'name' => '',
        'email' => 'not-an-email',
        'password' => 'secret-pass-123',
        'password_confirmation' => 'different-pass',
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['name', 'email', 'password']);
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
    $user = User::factory()->restaurantOwner()->pending()->create();

    $this->actingAs($user)
        ->getJson('/api/user')
        ->assertOk()
        ->assertJsonPath('data.email', $user->email)
        ->assertJsonPath('data.role', 'restaurant_owner')
        ->assertJsonPath('data.status', 'pending');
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
    $this->getJson('/api/owner/application-status')->assertUnauthorized();
    $this->getJson('/api/admin/dashboard')->assertUnauthorized();
});
