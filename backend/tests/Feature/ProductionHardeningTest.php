<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/**
 * Loads config/trustedproxy.php with TRUSTED_PROXIES set to the given value.
 *
 * @return array<int, string>|null
 */
function trustedProxiesFor(string $value): ?array
{
    $_ENV['TRUSTED_PROXIES'] = $_SERVER['TRUSTED_PROXIES'] = $value;

    try {
        return (require config_path('trustedproxy.php'))['proxies'];
    } finally {
        unset($_ENV['TRUSTED_PROXIES'], $_SERVER['TRUSTED_PROXIES']);
    }
}

afterEach(function () {
    // TrustHosts stores the allowed hosts statically on the request class; don't leak them.
    Request::setTrustedHosts([]);
});

beforeEach(function () {
    Route::get('/_hardening/client', fn (Request $request) => [
        'ip' => $request->ip(),
        'secure' => $request->isSecure(),
        'host' => $request->getHost(),
    ]);
});

test('forwarded headers from an untrusted client are ignored', function () {
    config(['trustedproxy.proxies' => null]);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
        ->withHeaders(['X-Forwarded-For' => '198.51.100.1', 'X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'evil.example'])
        ->getJson('/_hardening/client')
        ->assertOk()
        ->assertJson(['ip' => '203.0.113.7', 'secure' => false])
        ->assertJsonMissing(['host' => 'evil.example']);
});

test('a configured proxy may set the client ip and scheme but never the host', function () {
    config(['trustedproxy.proxies' => ['203.0.113.0/24']]);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
        ->withHeaders(['X-Forwarded-For' => '198.51.100.1', 'X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'evil.example'])
        ->getJson('/_hardening/client')
        ->assertOk()
        ->assertJson(['ip' => '198.51.100.1', 'secure' => true])
        ->assertJsonMissing(['host' => 'evil.example']);
});

test('TRUSTED_PROXIES accepts only explicit addresses and ranges', function () {
    expect(trustedProxiesFor(''))->toBeNull()
        ->and(trustedProxiesFor('*'))->toBeNull()
        ->and(trustedProxiesFor('**, REMOTE_ADDR'))->toBeNull()
        ->and(trustedProxiesFor('203.0.113.9, 198.51.100.0/24, 2001:db8::/32'))->toBe(['203.0.113.9', '198.51.100.0/24', '2001:db8::/32'])
        ->and(trustedProxiesFor('10.0.0.0/33, not-an-ip, 192.0.2.1/abc, 192.0.2.2'))->toBe(['192.0.2.2']);
});

test('api responses carry baseline security headers', function () {
    $response = $this->getJson('/api/user');

    $response->assertUnauthorized()
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');

    // HSTS is never sent over plain HTTP or outside production.
    expect($response->headers->has('Strict-Transport-Security'))->toBeFalse();
});

test('hsts is sent over https in production only', function () {
    app()->detectEnvironment(fn () => 'production');
    config(['app.url' => 'https://api.dineai.test']);

    $this->get('https://api.dineai.test/up')->assertHeader('Strict-Transport-Security', 'max-age=31536000');
});

test('in production the api only answers requests addressed to its own host', function () {
    app()->detectEnvironment(fn () => 'production');
    config(['app.url' => 'https://api.dineai.test']);

    $this->get('https://api.dineai.test/up')->assertOk();
    $this->getJson('https://api.dineai.test/api/user')->assertUnauthorized();

    // The same files reached through the main site's domain, or with a forged Host header.
    $this->get('https://dineai.test/up')->assertStatus(400);
    $this->getJson('https://evil.example/api/user')->assertStatus(400);
    $this->getJson('https://api.dineai.test.evil.example/api/user')->assertStatus(400);
});

test('error responses in production do not reveal internals', function () {
    config(['app.debug' => false]);
    Route::get('/api/_hardening/boom', fn () => throw new RuntimeException('secret detail from '.base_path()));

    $this->getJson('/api/_hardening/boom')
        ->assertStatus(500)
        ->assertExactJson(['message' => 'Server Error']);
});
