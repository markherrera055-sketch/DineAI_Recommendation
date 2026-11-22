<?php

namespace App\Listeners;

use App\Enums\AuthEvent;
use App\Models\AuthenticationLog;
use App\Models\User;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Events\Dispatcher;

/**
 * Writes Laravel's authentication events to the authentication log, so the sign-in code
 * itself doesn't change:
 *
 * - Login: the web guard started a session (password, registration or Google).
 * - Failed: a wrong password (also for unknown email addresses, with no user).
 * - Lockout: App\Services\LoginThrottle just locked an email address.
 * - Logout: a session ended.
 *
 * Token issuance/revocation and refused (inactive) accounts are recorded where they happen,
 * since Laravel has no event for them.
 */
class RecordAuthenticationEvent
{
    public function onLogin(Login $event): void
    {
        if ($event->user instanceof User) {
            AuthenticationLog::record(AuthEvent::LoginSucceeded, $event->user);
        }
    }

    public function onFailed(Failed $event): void
    {
        $email = mb_strtolower(trim((string) ($event->credentials['email'] ?? '')));
        $user = $event->user instanceof User ? $event->user : ($email === '' ? null : User::firstWhere('email', $email));

        AuthenticationLog::record(AuthEvent::LoginFailed, $user, $email);
    }

    public function onLockout(Lockout $event): void
    {
        $email = mb_strtolower(trim((string) $event->request->input('email')));

        AuthenticationLog::record(AuthEvent::LockedOut, User::firstWhere('email', $email), $email, request: $event->request);
    }

    public function onLogout(Logout $event): void
    {
        if ($event->user instanceof User) {
            AuthenticationLog::record(AuthEvent::Logout, $event->user);
        }
    }

    /**
     * @return array<class-string, string>
     */
    public function subscribe(Dispatcher $events): array
    {
        return [
            Login::class => 'onLogin',
            Failed::class => 'onFailed',
            Lockout::class => 'onLockout',
            Logout::class => 'onLogout',
        ];
    }
}
