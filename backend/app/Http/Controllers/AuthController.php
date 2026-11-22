<?php

namespace App\Http\Controllers;

use App\Enums\AccountStatus;
use App\Enums\AuthEvent;
use App\Enums\UserRole;
use App\Http\Requests\LoginRequest;
use App\Http\Requests\RegisterRequest;
use App\Http\Resources\UserResource;
use App\Models\ActivityLog;
use App\Models\AuthenticationLog;
use App\Models\User;
use App\Services\LoginThrottle;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Session-based (Sanctum SPA) authentication for the React frontend. Other clients use
 * personal API tokens instead (see TokenController).
 */
class AuthController extends Controller
{
    /**
     * Create a customer account. Customers can use DineAI immediately.
     */
    public function registerCustomer(RegisterRequest $request): JsonResponse
    {
        $user = DB::transaction(function () use ($request): User {
            // role and status aren't fillable; they are set here, never from the request.
            $user = User::forceCreate([
                ...$request->safe()->only(['name', 'email', 'password']),
                'role' => UserRole::Customer,
                'status' => AccountStatus::Approved,
            ]);

            ActivityLog::record($user, 'customer.registered', "{$user->name} created a customer account.", $user);

            return $user;
        });

        return $this->signIn($request, $user, 'Your DineAI account has been created.');
    }

    /**
     * Verify the credentials against the database and start a session.
     *
     * LoginThrottle locks an email address for 2 minutes after 3 wrong passwords in a row
     * (HTTP 429 with the time left), without affecting any other email address. A successful
     * sign-in clears that email's counter. Existing passwords are checked as they are: the
     * stronger password policy only applies when a password is created or changed.
     *
     * Inactive (suspended) accounts are refused here, so a session is never started for them.
     * Legacy owners whose application is pending or rejected may still sign in, but only to
     * read their application status; the `approved` middleware guards everything else.
     */
    public function login(LoginRequest $request, LoginThrottle $throttle): UserResource
    {
        $credentials = $request->safe()->only(['email', 'password']);
        $guard = Auth::guard('web');

        /** @var User $user */
        $user = $throttle->attempt(
            $credentials['email'],
            fn (): ?User => $guard->validate($credentials) ? $guard->getLastAttempted() : null,
        );

        if ($user->status === AccountStatus::Suspended) {
            AuthenticationLog::record(AuthEvent::LoginRefused, $user);

            throw ValidationException::withMessages([
                'email' => 'This account is inactive. Please contact a DineAI administrator.',
            ]);
        }

        $guard->login($user, $request->boolean('remember'));
        $request->session()->regenerate();

        return (new UserResource($user))
            ->additional(['message' => 'Logged in successfully.']);
    }

    /**
     * Whether an email address is locked right now, and for how long.
     *
     * The login page calls this after a refresh, in another tab or browser, or when the
     * email changes, so the countdown always matches the server. It reveals nothing about
     * whether the account exists (unknown emails are locked the same way) and never shows
     * the failed attempt count.
     */
    public function lockoutStatus(Request $request, LoginThrottle $throttle): JsonResponse
    {
        $request->merge(['email' => LoginThrottle::normalizeEmail((string) $request->input('email'))]);
        $validated = $request->validate(['email' => ['required', 'string', 'email', 'max:255']]);

        $until = $throttle->lockedUntil($validated['email']);

        return response()->json([
            'locked' => $until !== null,
            'retry_after' => $until ? LoginThrottle::secondsUntil($until) : 0,
            'retry_after_ms' => $until ? LoginThrottle::millisecondsUntil($until) : 0,
            'locked_until' => $until?->toIso8601String(),
            'lockout_seconds' => LoginThrottle::LOCKOUT_SECONDS,
        ]);
    }

    /**
     * Return the currently authenticated user.
     */
    public function user(Request $request): UserResource
    {
        return new UserResource($request->user());
    }

    /**
     * End the session and rotate the CSRF token. A request made with an API token
     * (Authorization: Bearer) revokes that token instead, since it has no session.
     */
    public function logout(Request $request): JsonResponse
    {
        $token = $request->user()->currentAccessToken();

        if ($token instanceof PersonalAccessToken) {
            $token->delete();
            AuthenticationLog::record(AuthEvent::TokenRevoked, $request->user(), channel: AuthenticationLog::CHANNEL_TOKEN);

            return response()->json(['message' => 'You have been logged out. Your API token has been revoked.']);
        }

        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['message' => 'You have been logged out.']);
    }

    private function signIn(Request $request, User $user, string $message): JsonResponse
    {
        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return (new UserResource($user))
            ->additional(['message' => $message])
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }
}
