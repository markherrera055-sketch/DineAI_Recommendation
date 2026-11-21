<?php

namespace App\Http\Controllers;

use App\Services\Recommendations\Behavior\BehaviorProfileReader;
use App\Services\Recommendations\Behavior\BehaviorReset;
use App\Services\Recommendations\Behavior\LearnedPreferenceSummary;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The signed-in customer's own learned preferences: review them, pause learning, or reset.
 * Nothing here ever shows another customer's data.
 */
class LearnedPreferenceController extends Controller
{
    public function show(Request $request, BehaviorProfileReader $reader, LearnedPreferenceSummary $summary): JsonResponse
    {
        $customer = $request->user();
        $profile = $reader->forUser($customer);

        return response()->json([
            'data' => [
                'paused' => (bool) $customer->preference()->value('behavior_learning_paused'),
                'has_learned' => ! $profile->isEmpty(),
                'last_activity_at' => $profile->lastEventAt?->toIso8601String(),
                'interests' => $summary->describe($profile),
            ],
        ]);
    }

    /**
     * Pause or resume learning. While paused, interactions are stored without the
     * customer's id (restaurant totals still count them), nothing new is learned, and
     * nothing already learned adjusts their recommendations (PersonalSignalsResolver).
     * The learned scores are kept, so resuming picks up where it left off; only a reset
     * deletes them.
     */
    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate(['paused' => ['required', 'boolean']]);
        $customer = $request->user();
        $paused = (bool) $validated['paused'];

        $preference = $customer->preference()->firstOrNew();
        $preference->forceFill(['behavior_learning_paused' => $paused])->save();

        return response()->json([
            'data' => ['paused' => $paused],
            'message' => $paused
                ? 'Learning paused. Your picks now use only your saved food preferences. What DineAI learned is kept for when you turn this back on.'
                : 'Learning resumed. DineAI will use what it learned and keep learning from your activity.',
        ]);
    }

    /**
     * Forget what was learned (see BehaviorReset): learned scores deleted, past interactions
     * and recommendation logs unlinked from the customer, behavioural log criteria removed.
     * Favorites, reviews and onboarding answers are the customer's own content and are kept.
     */
    public function destroy(Request $request, BehaviorReset $reset): JsonResponse
    {
        return response()->json([
            'data' => $reset->reset($request->user()),
            'message' => 'DineAI has forgotten what it learned from your activity.',
        ]);
    }
}
