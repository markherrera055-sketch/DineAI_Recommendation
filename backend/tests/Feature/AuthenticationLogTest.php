<?php

use App\Enums\AuthEvent;
use App\Models\AuthenticationLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->freezeTime();
    $this->withHeader('Origin', config('app.frontend_url'));
    $this->withHeader('User-Agent', 'PestBrowser/1.0');

    $this->customer = User::factory()->create(['email' => 'juan@example.com', 'password' => 'secret-pass-123']);
});

function authEvents(): array
{
    return AuthenticationLog::query()->orderBy('id')->get()->map(fn (AuthenticationLog $log) => $log->event->value)->all();
}

test('a successful sign-in is logged with the IP address and browser', function () {
    $this->postJson('/api/login', ['email' => 'JUAN@example.com', 'password' => 'secret-pass-123'])->assertOk();

    $log = AuthenticationLog::sole();

    expect($log->event)->toBe(AuthEvent::LoginSucceeded)
        ->and($log->user_id)->toBe($this->customer->id)
        ->and($log->email)->toBe('juan@example.com')
        ->and($log->channel)->toBe('session')
        ->and($log->ip_address)->toBe('127.0.0.1')
        ->and($log->user_agent)->toBe('PestBrowser/1.0');
});

test('wrong passwords, the lockout and attempts on unknown emails are logged', function () {
    $this->postJson('/api/login', ['email' => 'juan@example.com', 'password' => 'nope-1'])->assertUnprocessable();
    $this->postJson('/api/login', ['email' => 'juan@example.com', 'password' => 'nope-2'])->assertUnprocessable();
    $this->postJson('/api/login', ['email' => 'juan@example.com', 'password' => 'nope-3'])->assertTooManyRequests();
    $this->postJson('/api/login', ['email' => 'ghost@example.com', 'password' => 'nope'])->assertUnprocessable();

    expect(authEvents())->toBe(['login_failed', 'login_failed', 'login_failed', 'locked_out', 'login_failed']);

    $lockout = AuthenticationLog::where('event', 'locked_out')->sole();
    expect($lockout->user_id)->toBe($this->customer->id);

    $unknown = AuthenticationLog::latest('id')->first();
    expect($unknown->user_id)->toBeNull()->and($unknown->email)->toBe('ghost@example.com');
});

test('the login responses are unchanged by the logging', function () {
    $this->postJson('/api/login', ['email' => 'juan@example.com', 'password' => 'nope'])
        ->assertUnprocessable()
        ->assertJsonPath('attempts_remaining', 2);

    $this->postJson('/api/login', ['email' => 'juan@example.com', 'password' => 'secret-pass-123'])
        ->assertOk()
        ->assertJsonPath('message', 'Logged in successfully.');
});

test('an inactive account is logged as refused and sign-outs are logged', function () {
    User::factory()->suspended()->create(['email' => 'off@example.com', 'password' => 'secret-pass-123']);
    $this->postJson('/api/login', ['email' => 'off@example.com', 'password' => 'secret-pass-123'])->assertUnprocessable();

    $this->postJson('/api/login', ['email' => 'juan@example.com', 'password' => 'secret-pass-123'])->assertOk();
    $this->postJson('/api/logout')->assertOk();

    expect(authEvents())->toBe(['login_refused', 'login_succeeded', 'logout']);
});

test('issuing and revoking API tokens is logged on the token channel', function () {
    $token = $this->postJson('/api/tokens', ['email' => 'juan@example.com', 'password' => 'secret-pass-123', 'device_name' => 'Script'])
        ->assertCreated()
        ->json('token');

    $this->flushHeaders()->withToken($token)->postJson('/api/logout')->assertOk();

    expect(authEvents())->toBe(['token_issued', 'token_revoked'])
        ->and(AuthenticationLog::pluck('channel')->unique()->all())->toBe(['token']);
});

test('signing in still works if the log table is missing', function () {
    Schema::drop('authentication_logs');

    $this->postJson('/api/login', ['email' => 'juan@example.com', 'password' => 'secret-pass-123'])->assertOk();
    $this->assertAuthenticatedAs($this->customer);
});

test('administrators can list, filter and search the authentication log', function () {
    $admin = User::factory()->admin()->create();
    $this->postJson('/api/login', ['email' => 'juan@example.com', 'password' => 'nope'])->assertUnprocessable();
    $this->postJson('/api/login', ['email' => 'juan@example.com', 'password' => 'secret-pass-123'])->assertOk();
    $this->postJson('/api/logout')->assertOk();

    $this->flushHeaders()->actingAs($admin)->getJson('/api/v1/admin/authentication-logs')
        ->assertOk()
        ->assertJsonCount(3, 'data')
        ->assertJsonPath('data.0.event', 'logout')
        ->assertJsonPath('data.0.user.name', $this->customer->name)
        ->assertJsonPath('summary.today.login_failed', 1)
        ->assertJsonPath('summary.today.login_succeeded', 1)
        ->assertJsonPath('meta.total', 3);

    $this->getJson('/api/v1/admin/authentication-logs?event=login_failed')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.is_warning', true);

    $this->getJson('/api/v1/admin/authentication-logs?direction=asc&per_page=5')
        ->assertOk()
        ->assertJsonPath('data.0.event', 'login_failed')
        ->assertJsonPath('meta.per_page', 5);

    $this->getJson('/api/v1/admin/authentication-logs?search=nobody')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/admin/authentication-logs?search='.urlencode($this->customer->name))->assertOk()->assertJsonCount(3, 'data');

    $today = now('Asia/Manila')->toDateString();
    $this->getJson("/api/v1/admin/authentication-logs?from={$today}&to={$today}")->assertOk()->assertJsonCount(3, 'data');
    $this->getJson('/api/v1/admin/authentication-logs?from=2020-01-01&to=2020-01-31')->assertOk()->assertJsonCount(0, 'data');
});

test('the authentication log rejects invalid filters', function () {
    $this->flushHeaders()->actingAs(User::factory()->admin()->create())
        ->getJson('/api/v1/admin/authentication-logs?event=hacked&channel=fax&from=2026-02-10&to=2026-02-01&per_page=1000')
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['event', 'channel', 'to', 'per_page']);
});

test('only administrators can read or export the logs', function (string $uri) {
    $this->flushHeaders();
    $this->actingAs($this->customer)->getJson($uri)->assertForbidden();
    $this->actingAs(User::factory()->restaurantOwner()->create())->getJson($uri)->assertForbidden();
    $this->actingAs(User::factory()->admin()->create())->get($uri)->assertOk();
})->with([
    '/api/v1/admin/authentication-logs',
    '/api/v1/admin/authentication-logs/export',
    '/api/v1/admin/activity-logs',
    '/api/v1/admin/activity-logs/export',
    '/api/v1/admin/reports/analytics',
]);

test('the authentication log exports as CSV with the same filters', function () {
    $this->postJson('/api/login', ['email' => 'juan@example.com', 'password' => 'nope'])->assertUnprocessable();
    $this->postJson('/api/login', ['email' => 'juan@example.com', 'password' => 'secret-pass-123'])->assertOk();

    $response = $this->flushHeaders()->actingAs(User::factory()->admin()->create())
        ->get('/api/v1/admin/authentication-logs/export?event=login_failed')
        ->assertOk()
        ->assertHeader('Content-Type', 'text/csv; charset=UTF-8')
        ->assertDownload('dineai-authentication-logs-'.now('Asia/Manila')->toDateString().'.csv');

    $lines = array_values(array_filter(explode("\n", trim(ltrim($response->streamedContent(), "\xEF\xBB\xBF")))));

    expect($lines)->toHaveCount(2)
        ->and($lines[0])->toStartWith('"Date and time (PHT)",Event,Channel,Email')
        ->and($lines[1])->toContain('Wrong password')->toContain('juan@example.com');
});
