<?php

namespace App\Http\Controllers;

use App\Enums\AccountStatus;
use App\Enums\UserRole;
use App\Http\Requests\LoginRequest;
use App\Http\Requests\RegisterRequest;
use App\Http\Resources\UserResource;
use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Session-based (Sanctum SPA) authentication for the React frontend.
 */
class AuthController extends Controller
{
    /**
     * Create a customer account. Customers can use DineAI immediately.
     */
    public function registerCustomer(RegisterRequest $request): JsonResponse
    {
        $user = DB::transaction(function () use ($request): User {
            $user = User::create([
                ...$request->validated(),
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
     * Inactive (suspended) accounts are refused here, so a session is never started for them.
     * Legacy owners whose application is pending or rejected may still sign in, but only to
     * read their application status; the `approved` middleware guards everything else.
     */
    public function login(LoginRequest $request): UserResource
    {
        $credentials = $request->safe()->only(['email', 'password']);
        $guard = Auth::guard('web');

        if (! $guard->validate($credentials)) {
            throw ValidationException::withMessages([
                'email' => 'These credentials do not match our records.',
            ]);
        }

        /** @var User $user */
        $user = $guard->getLastAttempted();

        if ($user->status === AccountStatus::Suspended) {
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
     * Return the currently authenticated user.
     */
    public function user(Request $request): UserResource
    {
        return new UserResource($request->user());
    }

    /**
     * End the session and rotate the CSRF token.
     */
    public function logout(Request $request): JsonResponse
    {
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
