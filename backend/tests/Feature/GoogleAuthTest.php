<?php

use App\Enums\AccountStatus;
use App\Enums\UserRole;
use App\Models\ActivityLog;
use App\Models\AuthenticationLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as GoogleUser;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'services.google.client_id' => 'test-client.apps.googleusercontent.com',
        'services.google.client_secret' => 'test-secret',
        'app.frontend_url' => 'https://dineai.test',
    ]);
});

function fakeGoogleUser(string $id = 'g-123', string $email = 'maria@gmail.com', bool $verified = true, string $name = 'Maria Santos'): void
{
    $user = (new GoogleUser)->setRaw(['sub' => $id, 'email' => $email, 'email_verified' => $verified])->map([
        'id' => $id,
        'name' => $name,
        'email' => $email,
    ]);

    Socialite::shouldReceive('driver->user')->andReturn($user);
}

test('the providers endpoint reports whether Google sign-in is on', function () {
    $this->getJson('/api/v1/auth/providers')
        ->assertOk()
        ->assertJsonPath('google.enabled', true)
        ->assertJsonPath('google.url', '/api/auth/google/redirect');

    config(['services.google.client_secret' => null]);

    $this->getJson('/api/auth/providers')->assertOk()->assertJsonPath('google.enabled', false)->assertJsonPath('google.url', null);
});

test('the redirect sends the browser to Google', function () {
    $this->get('/api/auth/google/redirect')
        ->assertRedirect()
        ->assertRedirectContains('accounts.google.com');
});

test('when Google is not configured the routes go back to the login page', function () {
    config(['services.google.client_id' => null]);

    $this->get('/api/auth/google/redirect')->assertRedirect('https://dineai.test/login?oauth_error=unavailable');
    $this->get('/api/auth/google/callback')->assertRedirect('https://dineai.test/login?oauth_error=unavailable');
});

test('a new Google user gets an active customer account and is signed in', function () {
    fakeGoogleUser();

    $this->get('/api/auth/google/callback?code=abc&state=xyz')->assertRedirect('https://dineai.test/login');

    $user = User::firstWhere('email', 'maria@gmail.com');

    expect($user->role)->toBe(UserRole::Customer)
        ->and($user->status)->toBe(AccountStatus::Approved)
        ->and($user->google_id)->toBe('g-123')
        ->and($user->email_verified_at)->not->toBeNull()
        ->and(ActivityLog::where('action', 'customer.registered')->where('actor_id', $user->id)->exists())->toBeTrue();

    $this->assertAuthenticatedAs($user);

    $log = AuthenticationLog::sole();
    expect($log->event->value)->toBe('login_succeeded')->and($log->channel)->toBe('google');
});

test('an existing account with the same email is linked, not duplicated', function () {
    $owner = User::factory()->restaurantOwner()->create(['email' => 'maria@gmail.com']);
    fakeGoogleUser(email: 'Maria@Gmail.com');

    $this->get('/api/auth/google/callback?code=abc')->assertRedirect('https://dineai.test/login');

    expect(User::where('email', 'maria@gmail.com')->count())->toBe(1)
        ->and($owner->fresh()->google_id)->toBe('g-123')
        ->and($owner->fresh()->role)->toBe(UserRole::RestaurantOwner);

    $this->assertAuthenticatedAs($owner);
});

test('an unverified Google email is refused', function () {
    fakeGoogleUser(verified: false);

    $this->get('/api/auth/google/callback?code=abc')->assertRedirect('https://dineai.test/login?oauth_error=unverified');

    expect(User::count())->toBe(0);
    $this->assertGuest();
});

test('administrators must use their password', function () {
    User::factory()->admin()->create(['email' => 'maria@gmail.com']);
    fakeGoogleUser();

    $this->get('/api/auth/google/callback?code=abc')->assertRedirect('https://dineai.test/login?oauth_error=admin_password_required');

    $this->assertGuest();
    expect(AuthenticationLog::sole()->event->value)->toBe('login_refused');
});

test('inactive accounts are refused', function () {
    User::factory()->suspended()->create(['email' => 'maria@gmail.com']);
    fakeGoogleUser();

    $this->get('/api/auth/google/callback?code=abc')->assertRedirect('https://dineai.test/login?oauth_error=inactive');
    $this->assertGuest();
});

test('an account already linked to another Google account is refused', function () {
    User::factory()->create(['email' => 'maria@gmail.com', 'google_id' => 'g-other']);
    fakeGoogleUser();

    $this->get('/api/auth/google/callback?code=abc')->assertRedirect('https://dineai.test/login?oauth_error=linked_elsewhere');
    $this->assertGuest();
});

test('cancelling on Google or a failed exchange returns to the login page', function () {
    $this->get('/api/auth/google/callback?error=access_denied')->assertRedirect('https://dineai.test/login?oauth_error=cancelled');

    Socialite::shouldReceive('driver->user')->andThrow(new RuntimeException('invalid state'));
    $this->get('/api/auth/google/callback?code=abc')->assertRedirect('https://dineai.test/login?oauth_error=failed');
    $this->assertGuest();
});
