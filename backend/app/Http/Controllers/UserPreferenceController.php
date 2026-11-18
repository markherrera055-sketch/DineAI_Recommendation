<?php

namespace App\Http\Controllers;

use App\Enums\BudgetRange;
use App\Enums\FoodAttribute;
use App\Enums\Municipality;
use App\Http\Requests\SaveUserPreferencesRequest;
use App\Http\Resources\UserPreferenceResource;
use App\Models\UserPreference;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Food preference onboarding for the signed-in customer.
 *
 * The user is always taken from the session, never from the request body.
 */
class UserPreferenceController extends Controller
{
    /**
     * Return the customer's saved preferences (or null) and the selectable options.
     */
    public function show(Request $request): JsonResponse
    {
        $preference = $request->user()->preference()->with('categories')->first();

        return response()->json([
            'data' => $preference ? new UserPreferenceResource($preference) : null,
            'is_completed' => (bool) $preference?->is_completed,
            'options' => [
                'budget_ranges' => BudgetRange::options(),
                'locations' => Municipality::options(),
                'food_attributes' => FoodAttribute::options(),
            ],
        ]);
    }

    /**
     * Create or update the customer's preferences and their selected categories.
     */
    public function store(SaveUserPreferencesRequest $request): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validated();

        $preference = DB::transaction(function () use ($user, $validated): UserPreference {
            $preference = $user->preference()->updateOrCreate(
                [],
                [
                    'budget_range' => $validated['budget_range'],
                    'preferred_location' => $validated['preferred_location'] ?? null,
                    'food_attributes' => array_values($validated['food_attributes'] ?? []) ?: null,
                ],
            );

            $preference->categories()->sync($validated['categories']);

            $preference->update(['is_completed' => true]);

            return $preference;
        });

        $preference->load('categories');

        return (new UserPreferenceResource($preference))
            ->additional(['message' => 'Your food preferences have been saved.'])
            ->response();
    }
}
