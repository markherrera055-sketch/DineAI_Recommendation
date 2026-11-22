<?php

namespace App\Enums;

/**
 * What an authentication log entry records (App\Models\AuthenticationLog).
 */
enum AuthEvent: string
{
    case LoginSucceeded = 'login_succeeded';
    case LoginFailed = 'login_failed';
    case LockedOut = 'locked_out';
    case LoginRefused = 'login_refused';
    case Logout = 'logout';
    case TokenIssued = 'token_issued';
    case TokenRevoked = 'token_revoked';

    public function label(): string
    {
        return match ($this) {
            self::LoginSucceeded => 'Signed in',
            self::LoginFailed => 'Wrong password',
            self::LockedOut => 'Locked out',
            self::LoginRefused => 'Sign-in refused',
            self::Logout => 'Signed out',
            self::TokenIssued => 'API token issued',
            self::TokenRevoked => 'API token revoked',
        };
    }

    /** Whether the event is a security warning (shown highlighted to administrators). */
    public function isWarning(): bool
    {
        return in_array($this, [self::LoginFailed, self::LockedOut, self::LoginRefused], true);
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(fn (self $event) => $event->value, self::cases());
    }
}
