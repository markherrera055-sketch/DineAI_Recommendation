<?php

namespace App\Exceptions;

use App\Services\LoginThrottle;
use Carbon\CarbonImmutable;
use Exception;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The email address is locked after too many wrong passwords. Rendered as HTTP 429 with
 * the time left, which the login page uses for its countdown. The message is the same
 * whether or not an account exists for the email.
 */
class LoginLockedException extends Exception implements ShouldntReport
{
    public const MESSAGE = 'Too many incorrect password attempts. Your account has been temporarily locked for security purposes.';

    public function __construct(public readonly CarbonImmutable $lockedUntil)
    {
        parent::__construct(self::MESSAGE);
    }

    public function render(): JsonResponse
    {
        $seconds = LoginThrottle::secondsUntil($this->lockedUntil);

        return response()->json([
            'message' => self::MESSAGE,
            'locked' => true,
            'retry_after' => $seconds,
            'retry_after_ms' => LoginThrottle::millisecondsUntil($this->lockedUntil),
            'locked_until' => $this->lockedUntil->toIso8601String(),
            'lockout_seconds' => LoginThrottle::LOCKOUT_SECONDS,
        ], Response::HTTP_TOO_MANY_REQUESTS, ['Retry-After' => $seconds]);
    }
}
