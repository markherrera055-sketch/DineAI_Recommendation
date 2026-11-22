<?php

namespace App\Http\Controllers;

use App\Enums\AccountStatus;
use App\Enums\AuthEvent;
use App\Enums\UserRole;
use App\Models\ActivityLog;
use App\Models\AuthenticationLog;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Socialite\Contracts\User as SocialiteUser;
use Laravel\Socialite\Facades\Socialite;
use Symfony\Component\HttpFoundation\RedirectResponse as SymfonyRedirect;
use Throwable;

/**
 * "Continue with Google" (OAuth 2.0 via Laravel Socialite), for customers and restaurant owners.
 *
 * - Off until GOOGLE_CLIENT_ID and GOOGLE_CLIENT_SECRET are set (config/services.php); the
 *   React app asks /api/auth/providers whether to show the button.
 * - Only a Google account with a VERIFIED email is accepted. It is matched by Google id,
 *   then by email (linking the existing account); otherwise a new CUSTOMER account is
 *   created. Owner and administrator accounts are never created here.
 * - Administrators must sign in with their password, and inactive (suspended) accounts are
 *   refused, exactly like the password form.
 * - The routes live in routes/web.php (session + CSRF middleware), at /api/auth/google/*
 *   so the same .htaccess rule that sends /api to Laravel covers them.
 */
class GoogleAuthController extends Controller
{
    public function providers(): JsonResponse
    {
        return response()->json([
            'google' => [
                'enabled' => self::enabled(),
                'url' => self::enabled() ? '/api/auth/google/redirect' : null,
            ],
        ]);
    }

    public function redirect(): RedirectResponse|SymfonyRedirect
    {
        if (! self::enabled()) {
            return $this->backToLogin('unavailable');
        }

        return Socialite::driver('google')->scopes(['openid', 'email', 'profile'])->redirect();
    }

    public function callback(Request $request): RedirectResponse
    {
        if (! self::enabled()) {
            return $this->backToLogin('unavailable');
        }

        if ($request->filled('error')) {
            return $this->backToLogin('cancelled');
        }

        try {
            $google = Socialite::driver('google')->user();
        } catch (Throwable $exception) {
            report($exception);

            return $this->backToLogin('failed');
        }

        $email = mb_strtolower(trim((string) $google->getEmail()));

        if ($email === '' || ! $this->emailIsVerified($google)) {
            return $this->backToLogin('unverified');
        }

        $user = User::firstWhere('google_id', $google->getId()) ?? User::firstWhere('email', $email);

        if ($user && $user->google_id !== null && $user->google_id !== (string) $google->getId()) {
            return $this->backToLogin('linked_elsewhere');
        }

        $request->attributes->set('auth_channel', AuthenticationLog::CHANNEL_GOOGLE);

        if ($user?->isAdmin()) {
            AuthenticationLog::record(AuthEvent::LoginRefused, $user, channel: AuthenticationLog::CHANNEL_GOOGLE);

            return $this->backToLogin('admin_password_required');
        }

        if ($user?->status === AccountStatus::Suspended) {
            AuthenticationLog::record(AuthEvent::LoginRefused, $user, channel: AuthenticationLog::CHANNEL_GOOGLE);

            return $this->backToLogin('inactive');
        }

        $user = $user ? $this->link($user, $google) : $this->createCustomer($google, $email);

        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        // The React app loads the signed-in user and sends them to their home page.
        return redirect()->away($this->frontendUrl('/login'));
    }

    public static function enabled(): bool
    {
        return filled(config('services.google.client_id')) && filled(config('services.google.client_secret'));
    }

    private function emailIsVerified(SocialiteUser $google): bool
    {
        $raw = method_exists($google, 'getRaw') ? $google->getRaw() : [];
        $verified = $raw['email_verified'] ?? $raw['verified_email'] ?? false;

        return $verified === true || $verified === 'true' || $verified === 1;
    }

    private function link(User $user, SocialiteUser $google): User
    {
        if ($user->google_id === null) {
            $user->forceFill([
                'google_id' => (string) $google->getId(),
                'email_verified_at' => $user->email_verified_at ?? now(),
            ])->save();

            ActivityLog::record($user, 'account.google_linked', "{$user->name} linked a Google account for sign-in.", $user);
        }

        return $user;
    }

    private function createCustomer(SocialiteUser $google, string $email): User
    {
        return DB::transaction(function () use ($google, $email): User {
            // role and status aren't fillable; they are set here, never from Google's data.
            // The random password is never shown: the account signs in with Google.
            $user = User::forceCreate([
                'name' => Str::limit(trim((string) ($google->getName() ?: Str::before($email, '@'))), 255, ''),
                'email' => $email,
                'google_id' => (string) $google->getId(),
                'email_verified_at' => now(),
                'password' => Str::password(40),
                'role' => UserRole::Customer,
                'status' => AccountStatus::Approved,
            ]);

            ActivityLog::record($user, 'customer.registered', "{$user->name} created a customer account with Google.", $user);

            return $user;
        });
    }

    private function backToLogin(string $error): RedirectResponse
    {
        return redirect()->away($this->frontendUrl('/login?oauth_error='.$error));
    }

    private function frontendUrl(string $path): string
    {
        return rtrim((string) config('app.frontend_url'), '/').$path;
    }
}
