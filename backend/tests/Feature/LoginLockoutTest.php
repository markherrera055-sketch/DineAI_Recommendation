<?php

use App\Models\User;
use App\Services\LoginThrottle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->freezeTime();
    $this->withHeader('Origin', config('app.frontend_url'));

    $this->first = User::factory()->create(['email' => 'user1@gmail.com', 'password' => 'secret-pass-123']);
    $this->second = User::factory()->create(['email' => 'user2@gmail.com', 'password' => 'another-pass-456']);
});

function failLogin(string $email = 'user1@gmail.com'): TestResponse
{
    return test()->postJson('/api/login', ['email' => $email, 'password' => 'wrong-password']);
}

function lockEmail(string $email = 'user1@gmail.com'): void
{
    failLogin($email);
    failLogin($email);
    failLogin($email)->assertTooManyRequests();
}

test('the first two wrong passwords show an error with the attempts left', function () {
    failLogin()->assertUnprocessable()
        ->assertJsonValidationErrors(['email' => 'These credentials do not match our records.'])
        ->assertJsonPath('attempts_remaining', 2);

    failLogin()->assertUnprocessable()->assertJsonPath('attempts_remaining', 1);

    $this->assertGuest();
});

test('the third wrong password locks the email for exactly 120 seconds', function () {
    failLogin();
    failLogin();

    failLogin()->assertTooManyRequests()
        ->assertHeader('Retry-After', '120')
        ->assertJsonPath('locked', true)
        ->assertJsonPath('retry_after', 120)
        ->assertJsonPath('retry_after_ms', 120000)
        ->assertJsonPath('lockout_seconds', 120)
        ->assertJsonPath('locked_until', now()->addSeconds(120)->toIso8601String())
        ->assertJsonPath('message', 'Too many incorrect password attempts. Your account has been temporarily locked for security purposes.');
});

test('a locked email is refused even with the correct password', function () {
    lockEmail();

    $this->postJson('/api/login', ['email' => 'user1@gmail.com', 'password' => 'secret-pass-123'])
        ->assertTooManyRequests()
        ->assertJsonPath('locked', true);

    $this->assertGuest();
});

test('the lockout of one email never affects another email', function () {
    lockEmail('user1@gmail.com');

    $this->postJson('/api/login', ['email' => 'user2@gmail.com', 'password' => 'another-pass-456'])
        ->assertOk()
        ->assertJsonPath('data.id', $this->second->id);
    $this->assertAuthenticatedAs($this->second);

    // A wrong password for user2 starts user2's own counter at the first attempt.
    $this->postJson('/api/logout');
    failLogin('user2@gmail.com')->assertUnprocessable()->assertJsonPath('attempts_remaining', 2);

    $this->postJson('/api/login/lockout', ['email' => 'user2@gmail.com'])->assertJsonPath('locked', false);
    $this->postJson('/api/login/lockout', ['email' => 'user1@gmail.com'])->assertJsonPath('locked', true);
});

test('requests during the lockout neither extend nor restart it', function () {
    lockEmail();

    $this->travel(30)->seconds();
    failLogin()->assertTooManyRequests()->assertJsonPath('retry_after', 90);

    $this->travel(60)->seconds();
    $this->postJson('/api/login', ['email' => 'user1@gmail.com', 'password' => 'secret-pass-123'])
        ->assertTooManyRequests()
        ->assertJsonPath('retry_after', 30);
});

test('the lockout ends after 120 seconds, not one second earlier', function () {
    lockEmail();

    $this->travel(119)->seconds();
    $this->postJson('/api/login', ['email' => 'user1@gmail.com', 'password' => 'secret-pass-123'])
        ->assertTooManyRequests()
        ->assertJsonPath('retry_after', 1);

    $this->travel(1)->seconds();
    $this->postJson('/api/login', ['email' => 'user1@gmail.com', 'password' => 'secret-pass-123'])->assertOk();
    $this->assertAuthenticatedAs($this->first);
});

test('after a lockout the email gets three fresh attempts and is locked again on the third', function () {
    lockEmail();
    $this->travel(120)->seconds();

    failLogin()->assertUnprocessable()->assertJsonPath('attempts_remaining', 2);
    failLogin()->assertUnprocessable()->assertJsonPath('attempts_remaining', 1);
    failLogin()->assertTooManyRequests()->assertJsonPath('retry_after', 120);
});

test('a successful login resets that email counter only', function () {
    failLogin('user1@gmail.com');
    failLogin('user1@gmail.com');
    failLogin('user2@gmail.com');

    $this->postJson('/api/login', ['email' => 'user1@gmail.com', 'password' => 'secret-pass-123'])->assertOk();
    $this->postJson('/api/logout');

    failLogin('user1@gmail.com')->assertUnprocessable()->assertJsonPath('attempts_remaining', 2);
    // user2's earlier failure still counts.
    failLogin('user2@gmail.com')->assertUnprocessable()->assertJsonPath('attempts_remaining', 1);
});

test('changing case or adding spaces to the email cannot dodge the counter', function () {
    failLogin('User1@Gmail.com')->assertJsonPath('attempts_remaining', 2);
    failLogin('  user1@gmail.com  ')->assertJsonPath('attempts_remaining', 1);
    failLogin('USER1@GMAIL.COM')->assertTooManyRequests();

    $this->postJson('/api/login', ['email' => ' User1@GMAIL.com', 'password' => 'secret-pass-123'])->assertTooManyRequests();
    $this->postJson('/api/login/lockout', ['email' => 'uSeR1@gmail.com '])->assertJsonPath('locked', true);
});

test('unknown emails get the same responses, so lockouts never reveal which accounts exist', function () {
    $known = [failLogin('user1@gmail.com')->json(), failLogin('user1@gmail.com')->json(), failLogin('user1@gmail.com')->json()];
    $unknown = [failLogin('nobody@gmail.com')->json(), failLogin('nobody@gmail.com')->json(), failLogin('nobody@gmail.com')->json()];

    expect($unknown)->toBe($known);
});

test('the lockout status endpoint reports the remaining time without exposing attempt counts', function () {
    failLogin();

    $this->postJson('/api/login/lockout', ['email' => 'user1@gmail.com'])
        ->assertOk()
        ->assertExactJson(['locked' => false, 'retry_after' => 0, 'retry_after_ms' => 0, 'locked_until' => null, 'lockout_seconds' => 120]);

    failLogin();
    failLogin();
    $this->travel(45)->seconds();

    $this->postJson('/api/login/lockout', ['email' => 'user1@gmail.com'])
        ->assertOk()
        ->assertJsonPath('locked', true)
        ->assertJsonPath('retry_after', 75)
        ->assertJsonMissingPath('attempts_remaining');

    $this->postJson('/api/login/lockout', ['email' => 'not-an-email'])->assertUnprocessable();
});

test('the lockout survives in the shared cache and a client cannot clear it', function () {
    lockEmail();

    // A new browser: fresh cookies and session. The lockout lives server-side only.
    $this->flushSession();
    $this->app['auth']->forgetGuards();

    $this->postJson('/api/login', ['email' => 'user1@gmail.com', 'password' => 'secret-pass-123', 'locked' => false, 'retry_after' => 0])
        ->assertTooManyRequests();
    expect(app(LoginThrottle::class)->lockedUntil('user1@gmail.com'))->not->toBeNull();
});

test('the lockout is logged without the email address or password', function () {
    Log::spy();

    lockEmail();

    Log::shouldHaveReceived('warning')->once()->withArgs(function (string $message, array $context) {
        $logged = $message.json_encode($context);

        return str_contains($message, 'Login temporarily locked')
            && ! str_contains($logged, 'user1')
            && ! str_contains($logged, 'wrong-password')
            && strlen($context['email_hash']) === 16;
    });
});

test('a successful login regenerates the session id', function () {
    $this->withSession(['visited' => true]);
    $before = session()->getId();

    $this->postJson('/api/login', ['email' => 'user1@gmail.com', 'password' => 'secret-pass-123'])->assertOk();

    expect(session()->getId())->not->toBe($before);
});

test('one IP address is capped across many different emails', function () {
    foreach (range(1, 30) as $attempt) {
        failLogin("person{$attempt}@gmail.com")->assertUnprocessable();
    }

    failLogin('person31@gmail.com')->assertTooManyRequests()->assertJsonMissingPath('locked');
});
