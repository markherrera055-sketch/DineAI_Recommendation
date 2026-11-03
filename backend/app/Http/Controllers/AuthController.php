<?php

namespace App\Http\Controllers;

use App\Enums\AccountStatus;
use App\Enums\UserRole;
use App\Http\Requests\LoginRequest;
use App\Http\Requests\RegisterRequest;
use App\Http\Requests\RegisterRestaurantOwnerRequest;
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
     * Create a restaurant owner account and its restaurant. The account stays pending
     * until an administrator approves it, so no owner screens are unlocked here.
     */
    public function registerRestaurantOwner(RegisterRestaurantOwnerRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $user = DB::transaction(function () use ($validated): User {
            $user = User::create([
                'name' => $validated['name'],
                'email' => $validated['email'],
                'password' => $validated['password'],
                'contact_number' => $validated['contact_number'],
                'role' => UserRole::RestaurantOwner,
                'status' => AccountStatus::Pending,
            ]);

            $restaurant = $user->restaurant()->create([
                'name' => $validated['restaurant_name'],
                'description' => $validated['restaurant_description'],
                'address' => $validated['restaurant_address'],
                'municipality' => $validated['municipality'],
                'contact_number' => $validated['restaurant_contact_number'],
            ]);

            ActivityLog::record($user, 'owner.registered', "{$user->name} applied to list {$restaurant->name}.", $user);

            return $user;
        });

        return $this->signIn(
            $request,
            $user,
            'Your restaurant application has been submitted. An administrator will review it before your dashboard is unlocked.',
        );
    }

    /**
     * Verify the credentials against the database and start a session.
     *
     * Owners who are pending, rejected or suspended may still sign in, but only to read
     * their application status; the `approved` middleware guards everything else.
     */
    public function login(LoginRequest $request): UserResource
    {
        $credentials = $request->safe()->only(['email', 'password']);

        if (! Auth::guard('web')->attempt($credentials, $request->boolean('remember'))) {
            throw ValidationException::withMessages([
                'email' => 'These credentials do not match our records.',
            ]);
        }

        $request->session()->regenerate();

        return (new UserResource($request->user()))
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
