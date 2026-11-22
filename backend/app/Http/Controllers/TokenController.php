<?php

namespace App\Http\Controllers;

use App\Enums\AccountStatus;
use App\Enums\AuthEvent;
use App\Enums\TokenAbility;
use App\Http\Requests\IssueTokenRequest;
use App\Http\Resources\ApiTokenResource;
use App\Http\Resources\UserResource;
use App\Models\AuthenticationLog;
use App\Models\User;
use App\Services\LoginThrottle;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Personal API tokens (Laravel Sanctum) for clients that can't use the React app's session
 * cookie. Send the token as `Authorization: Bearer <token>`. The same `auth:sanctum` guard
 * accepts both, so every endpoint works with either.
 *
 * Tokens are opaque random strings stored as SHA-256 hashes, not JWTs: each one can be
 * revoked on its own, and a revoked token is refused on its very next request.
 */
class TokenController extends Controller
{
    /**
     * Check the credentials and issue a new token.
     *
     * Wrong passwords count towards the same per-email lockout as the login form, and
     * inactive (suspended) accounts are refused.
     *
     * Least privilege: a token can only get abilities of the user's role
     * (App\Enums\TokenAbility::forRole()), the client may ask for fewer (`abilities`), and
     * every token expires (`expires_in_days`, at most dineai.api_tokens.max_lifetime_days).
     *
     * @response 201 scenario="Token issued" {"token": "7|Xb3kq9...", "token_type": "Bearer", "token_details": {"id": 7, "name": "Reporting script", "abilities": ["catalog:read", "restaurants:read"], "is_current": false, "last_used_at": null, "expires_at": "2026-12-19T08:00:00+00:00", "created_at": "2026-11-19T08:00:00+00:00"}, "data": {"id": 12, "name": "Juan Dela Cruz", "email": "customer@example.com", "role": "customer"}, "message": "Your API token has been created. Copy it now: it will not be shown again."}
     * @response 422 scenario="Ability outside the role" {"message": "A Customer token cannot have: users:manage.", "errors": {"abilities": ["A Customer token cannot have: users:manage."]}}
     * @response 429 scenario="Too many wrong passwords" {"message": "Too many incorrect password attempts. Your account has been temporarily locked for security purposes.", "locked": true, "retry_after": 120, "retry_after_ms": 120000, "locked_until": "2026-11-19T08:02:00+00:00", "lockout_seconds": 120}
     */
    public function store(IssueTokenRequest $request, LoginThrottle $throttle): JsonResponse
    {
        $credentials = $request->safe()->only(['email', 'password']);
        $guard = Auth::guard('web');

        /** @var User $user */
        $user = $throttle->attempt(
            $credentials['email'],
            fn (): ?User => $guard->validate($credentials) ? $guard->getLastAttempted() : null,
        );

        if ($user->status === AccountStatus::Suspended) {
            AuthenticationLog::record(AuthEvent::LoginRefused, $user, channel: AuthenticationLog::CHANNEL_TOKEN);

            throw ValidationException::withMessages([
                'email' => 'This account is inactive. Please contact a DineAI administrator.',
            ]);
        }

        $allowed = TokenAbility::forRole($user->role);
        $abilities = $request->requestedAbilities() ?? $allowed;
        $outsideRole = array_diff(TokenAbility::names($abilities), TokenAbility::names($allowed));

        if ($outsideRole !== []) {
            throw ValidationException::withMessages([
                'abilities' => "A {$user->role->label()} token cannot have: ".implode(', ', $outsideRole).'.',
            ]);
        }

        $token = $user->createToken(
            $request->validated('device_name'),
            TokenAbility::names($abilities),
            now()->addDays($request->lifetimeDays()),
        );

        AuthenticationLog::record(AuthEvent::TokenIssued, $user, channel: AuthenticationLog::CHANNEL_TOKEN);

        return $this->created('Your API token has been created. Copy it now: it will not be shown again.', [
            'token' => $token->plainTextToken,
            'token_type' => 'Bearer',
            'token_details' => new ApiTokenResource($token->accessToken),
            'data' => new UserResource($user),
        ]);
    }

    /**
     * The signed-in user's tokens, newest first.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        return ApiTokenResource::collection($request->user()->tokens()->latest()->latest('id')->get());
    }

    /**
     * Revoke the token this request was authenticated with.
     *
     * @response 200 {"message": "Your API token has been revoked."}
     * @response 400 scenario="Signed in with the session cookie" {"message": "This request was not made with an API token. Use POST /api/v1/logout to end a browser session."}
     */
    public function destroyCurrent(Request $request): JsonResponse
    {
        $token = $request->user()->currentAccessToken();

        if (! $token instanceof PersonalAccessToken) {
            return $this->error('This request was not made with an API token. Use POST /api/v1/logout to end a browser session.', Response::HTTP_BAD_REQUEST);
        }

        $token->delete();
        AuthenticationLog::record(AuthEvent::TokenRevoked, $request->user(), channel: AuthenticationLog::CHANNEL_TOKEN);

        return $this->ok('Your API token has been revoked.');
    }

    /**
     * Revoke one of the signed-in user's tokens. Another user's token id is reported as not found.
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $token = $request->user()->tokens()->findOrFail($id);
        $token->delete();
        AuthenticationLog::record(AuthEvent::TokenRevoked, $request->user(), channel: AuthenticationLog::CHANNEL_TOKEN);

        return $this->ok("The API token \"{$token->name}\" has been revoked.");
    }

    /**
     * Revoke every token of the signed-in user, e.g. after a device was lost.
     */
    public function destroyAll(Request $request): JsonResponse
    {
        $revoked = $request->user()->tokens()->delete();

        if ($revoked > 0) {
            AuthenticationLog::record(AuthEvent::TokenRevoked, $request->user(), channel: AuthenticationLog::CHANNEL_TOKEN);
        }

        return $this->ok($revoked === 1 ? '1 API token has been revoked.' : "{$revoked} API tokens have been revoked.", ['revoked' => $revoked]);
    }
}
