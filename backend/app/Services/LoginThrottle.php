<?php

namespace App\Services;

use App\Exceptions\InvalidLoginException;
use App\Exceptions\LoginLockedException;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Per-email login lockout: three consecutive wrong passwords lock that email address
 * for 120 seconds. Other email addresses are never affected.
 *
 * - Keys are a SHA-256 hash of the normalized email (trimmed, lowercase), so changing
 *   case or adding spaces can't dodge the counter, and the cache never stores the address.
 * - Unknown emails are counted exactly like real ones, so a lockout never reveals whether
 *   an account exists.
 * - Every attempt for one email runs under an atomic cache lock that covers the lockout
 *   check, the password check and the counter update. Parallel requests are handled one
 *   at a time, so they can't squeeze in more than three guesses.
 * - The lockout stores its own expiry time. Requests made during it are refused without
 *   checking the password and never extend it. The counter starts again at zero after it.
 * - Uses the default cache store (the database in this app), which survives restarts
 *   and is shared by every server process.
 */
class LoginThrottle
{
    public const MAX_ATTEMPTS = 3;

    public const LOCKOUT_SECONDS = 120;

    /** Wrong passwords that don't reach the limit are forgotten after this long without another one. */
    public const FAILURE_WINDOW_SECONDS = 900;

    /** How long a request waits for another attempt on the same email to finish. */
    private const MUTEX_SECONDS = 10;

    public function __construct(private readonly Repository $cache) {}

    public static function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    /**
     * Milliseconds left until the given lockout end, never negative.
     */
    public static function millisecondsUntil(CarbonImmutable $until): int
    {
        return max(0, (int) ($until->getPreciseTimestamp(3) - now()->getPreciseTimestamp(3)));
    }

    /**
     * Whole seconds left, rounded up, so a fresh lockout reads 120 and the last moment reads 1.
     */
    public static function secondsUntil(CarbonImmutable $until): int
    {
        return (int) ceil(self::millisecondsUntil($until) / 1000);
    }

    /**
     * When the email's lockout ends, or null if it isn't locked.
     */
    public function lockedUntil(string $email): ?CarbonImmutable
    {
        $until = $this->cache->get($this->key('lockout', $email));

        if (! is_numeric($until) || (float) $until <= $this->currentTime()) {
            return null;
        }

        return CarbonImmutable::createFromTimestamp((float) $until);
    }

    /**
     * Runs the credential check for one email under the lockout rules.
     *
     * @template TResult
     *
     * @param  Closure(): (TResult|null|false)  $authenticate  returns the user on success, null or false on a wrong password
     * @return TResult
     *
     * @throws LoginLockedException when the email is locked, or this failure locks it
     * @throws InvalidLoginException when the password is wrong but attempts remain
     */
    public function attempt(string $email, Closure $authenticate): mixed
    {
        $email = self::normalizeEmail($email);

        try {
            return $this->cache->lock($this->key('mutex', $email), self::MUTEX_SECONDS)
                ->block(self::MUTEX_SECONDS, function () use ($email, $authenticate) {
                    $this->ensureNotLocked($email);

                    $result = $authenticate();

                    if ($result) {
                        $this->clear($email);

                        return $result;
                    }

                    // Guard::validate() fires no Failed event, so the authentication log hears it here.
                    event(new Failed('web', null, ['email' => $email]));

                    $this->recordFailure($email);
                });
        } catch (LockTimeoutException) {
            throw new HttpException(429, 'Another sign-in for this email address is still being checked. Please try again in a moment.', headers: ['Retry-After' => 5]);
        }
    }

    /**
     * Forgets the email's failed attempts and lockout, e.g. after a successful sign-in.
     */
    public function clear(string $email): void
    {
        $email = self::normalizeEmail($email);

        $this->cache->forget($this->key('failures', $email));
        $this->cache->forget($this->key('lockout', $email));
    }

    /**
     * @throws LoginLockedException
     */
    private function ensureNotLocked(string $email): void
    {
        if ($until = $this->lockedUntil($email)) {
            throw new LoginLockedException($until);
        }
    }

    /**
     * @throws LoginLockedException|InvalidLoginException
     */
    private function recordFailure(string $email): never
    {
        $failures = (int) $this->cache->get($this->key('failures', $email)) + 1;

        if ($failures < self::MAX_ATTEMPTS) {
            $this->cache->put($this->key('failures', $email), $failures, self::FAILURE_WINDOW_SECONDS);

            throw new InvalidLoginException(self::MAX_ATTEMPTS - $failures);
        }

        $until = $this->currentTime() + self::LOCKOUT_SECONDS;
        $this->cache->put($this->key('lockout', $email), $until, self::LOCKOUT_SECONDS);
        $this->cache->forget($this->key('failures', $email));

        // Never the email itself: a short hash is enough to correlate repeated lockouts.
        Log::warning('Login temporarily locked after repeated failed attempts.', [
            'email_hash' => substr($this->hash($email), 0, 16),
            'ip' => request()->ip(),
            'locked_seconds' => self::LOCKOUT_SECONDS,
        ]);

        // Recorded in the authentication log (App\Listeners\RecordAuthenticationEvent).
        event(new Lockout(request()));

        throw new LoginLockedException(CarbonImmutable::createFromTimestamp($until));
    }

    /** Unix time with milliseconds, so a lockout lasts exactly LOCKOUT_SECONDS. */
    private function currentTime(): float
    {
        return now()->getPreciseTimestamp(3) / 1000;
    }

    private function key(string $purpose, string $email): string
    {
        return "login:{$purpose}:{$this->hash($email)}";
    }

    private function hash(string $email): string
    {
        return hash('sha256', $email);
    }
}
