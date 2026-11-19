<?php

namespace App\Http\Controllers;

use App\Enums\AccountStatus;
use App\Enums\TokenAbility;
use App\Http\Requests\IssueTokenRequest;
use App\Http\Resources\ApiTokenResource;
use App\Http\Resources\UserResource;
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
     * inactive (suspended) accounts are refused. The token gets the abilities of the
     * user's role (App\Enums\TokenAbility::forRole()).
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
            throw ValidationException::withMessages([
                'email' => 'This account is inactive. Please contact a DineAI administrator.',
            ]);
        }

        $token = $user->createToken($request->validated('device_name'), TokenAbility::names(TokenAbility::forRole($user->role)));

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
     */
    public function destroyCurrent(Request $request): JsonResponse
    {
        $token = $request->user()->currentAccessToken();

        if (! $token instanceof PersonalAccessToken) {
            return $this->error('This request was not made with an API token. Use POST /api/v1/logout to end a browser session.', Response::HTTP_BAD_REQUEST);
        }

        $token->delete();

        return $this->ok('Your API token has been revoked.');
    }

    /**
     * Revoke one of the signed-in user's tokens. Another user's token id is reported as not found.
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $token = $request->user()->tokens()->findOrFail($id);
        $token->delete();

        return $this->ok("The API token \"{$token->name}\" has been revoked.");
    }

    /**
     * Revoke every token of the signed-in user, e.g. after a device was lost.
     */
    public function destroyAll(Request $request): JsonResponse
    {
        $revoked = $request->user()->tokens()->delete();

        return $this->ok($revoked === 1 ? '1 API token has been revoked.' : "{$revoked} API tokens have been revoked.", ['revoked' => $revoked]);
    }
}
