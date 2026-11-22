<?php

namespace App\Models;

use App\Enums\AuthEvent;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Throwable;

/**
 * A security log entry: a sign-in, failed attempt, lockout, sign-out or API token event,
 * with the client's IP address and browser. Written by App\Listeners\RecordAuthenticationEvent
 * and shown on the administrator's Authentication Logs page.
 *
 * Entries are append-only: there is no update or delete endpoint.
 */
#[Fillable(['user_id', 'email', 'event', 'channel', 'ip_address', 'user_agent'])]
class AuthenticationLog extends Model
{
    public const UPDATED_AT = null;

    /** How the user signed in. */
    public const CHANNEL_SESSION = 'session';

    public const CHANNEL_TOKEN = 'token';

    public const CHANNEL_GOOGLE = 'google';

    public const CHANNELS = [self::CHANNEL_SESSION, self::CHANNEL_TOKEN, self::CHANNEL_GOOGLE];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'event' => AuthEvent::class,
        ];
    }

    /**
     * Records an event for the current request. Logging never breaks a sign-in: a failure
     * here (e.g. the table is missing during a deploy) is reported and swallowed.
     */
    public static function record(AuthEvent $event, ?User $user, ?string $email = null, ?string $channel = null, ?Request $request = null): ?self
    {
        $request ??= request();

        try {
            return self::create([
                'user_id' => $user?->id,
                'email' => self::normalizeEmail($email ?? $user?->email),
                'event' => $event,
                'channel' => $channel ?? self::channelFor($request),
                'ip_address' => $request?->ip(),
                'user_agent' => $request ? Str::limit((string) $request->userAgent(), 509) ?: null : null,
            ]);
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }

    /**
     * Google sign-ins mark the request (GoogleAuthController); token routes (POST /api/tokens)
     * and Bearer requests are "token"; everything else is the React app's session.
     */
    public static function channelFor(?Request $request): string
    {
        if ($request && in_array($request->attributes->get('auth_channel'), self::CHANNELS, true)) {
            return $request->attributes->get('auth_channel');
        }

        if ($request && ($request->routeIs('tokens.*', 'v1.tokens.*') || $request->bearerToken())) {
            return self::CHANNEL_TOKEN;
        }

        return self::CHANNEL_SESSION;
    }

    private static function normalizeEmail(?string $email): ?string
    {
        $email = $email === null ? '' : mb_strtolower(trim($email));

        return $email === '' ? null : Str::limit($email, 252);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Free-text search over the email address and the account's name.
     *
     * @param  Builder<self>  $query
     */
    public function scopeSearch(Builder $query, ?string $term): void
    {
        $term = trim((string) $term);

        if ($term === '') {
            return;
        }

        $like = '%'.addcslashes($term, '%_\\').'%';

        $query->where(fn (Builder $inner) => $inner
            ->where('email', 'like', $like)
            ->orWhereHas('user', fn (Builder $user) => $user->where('name', 'like', $like)));
    }
}
