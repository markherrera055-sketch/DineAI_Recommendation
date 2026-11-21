<?php

namespace App\Services\Recommendations\Collaborative;

use App\Models\CustomerInteraction;
use App\Models\User;
use App\Services\Recommendations\Behavior\BehaviorProfile;
use App\Services\Recommendations\Behavior\BehaviorProfileReader;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Collaborative (KNN) scores for a customer, computed in PHP from the active model and the
 * customer's LIVE learned profile, so they follow new behaviour without retraining.
 *
 * Falls back (returns unavailable, never throws) when:
 *  - collaborative recommendations are disabled (DINEAI_KNN_ENABLED=false);
 *  - no model is installed, or the active one fails verification (logged, at most every 10 min);
 *  - the model was trained with a different pseudonym key (its own row couldn't be skipped);
 *  - the customer has fewer than `min_user_events` interactions;
 *  - the customer's interests don't overlap the model at all.
 *
 * Confidence = min(1, interactions ÷ confidence_events) × coverage (the share of the
 * customer's interest the model knows).
 */
class CollaborativeRecommender
{
    public function __construct(
        private KnnModelStore $store,
        private BehaviorProfileReader $profiles,
        private Pseudonymizer $pseudonyms,
    ) {}

    public function forUser(User $customer, ?BehaviorProfile $profile = null): CollaborativeRecommendations
    {
        if (! config('dineai.knn.enabled')) {
            return CollaborativeRecommendations::unavailable(CollaborativeRecommendations::DISABLED);
        }

        try {
            $model = $this->store->active();
        } catch (KnnUnavailableException $error) {
            if ($error->reason === KnnUnavailableException::NOT_INSTALLED) {
                return CollaborativeRecommendations::unavailable(CollaborativeRecommendations::NO_MODEL);
            }
            $this->warn('knn-model-unavailable', "KNN model unavailable ({$error->reason}): {$error->getMessage()}");

            return CollaborativeRecommendations::unavailable(CollaborativeRecommendations::MODEL_UNAVAILABLE);
        }

        if (! $this->pseudonyms->isConfigured() || $model->pseudonymKeyId() !== $this->pseudonyms->keyId()) {
            $this->warn('knn-key-mismatch', 'KNN model '.$model->release.' was trained with a different DINEAI_KNN_PSEUDONYM_KEY (or none is set); it is not used until a dataset is re-exported and the model retrained.');

            return CollaborativeRecommendations::unavailable(CollaborativeRecommendations::KEY_MISMATCH, release: $model->release);
        }

        $events = CustomerInteraction::query()->where('user_id', $customer->id)->count();
        if ($events < (int) config('dineai.knn.min_user_events', 5)) {
            return CollaborativeRecommendations::unavailable(CollaborativeRecommendations::INSUFFICIENT_HISTORY, $events, $model->release);
        }

        return $this->score($model, $profile ?? $this->profiles->forUser($customer), $events, $customer->id);
    }

    /**
     * Scores from a loaded model for a customer with $events interactions and this learned
     * profile. Discover uses the live profile and the active model; the offline evaluation
     * (dineai:recommendations:evaluate) uses the profile and the evaluation model as of the
     * test cut, so both go through exactly the same steps.
     */
    public function score(KnnModel $model, BehaviorProfile $profile, int $events, int $customerId): CollaborativeRecommendations
    {
        if ($events < (int) config('dineai.knn.min_user_events', 5)) {
            return CollaborativeRecommendations::unavailable(CollaborativeRecommendations::INSUFFICIENT_HISTORY, $events, $model->release);
        }

        try {
            $result = $model->recommend($profile->scores, $this->pseudonyms->selfTag($customerId));
        } catch (Throwable $error) {
            $this->warn('knn-inference-failed', 'KNN inference failed: '.$error::class.': '.$error->getMessage());

            return CollaborativeRecommendations::unavailable(CollaborativeRecommendations::MODEL_UNAVAILABLE, $events, $model->release);
        }

        if ($result->isEmpty()) {
            return CollaborativeRecommendations::unavailable(CollaborativeRecommendations::NO_OVERLAP, $events, $model->release);
        }

        $history = min(1.0, $events / max(1, (int) config('dineai.knn.confidence_events', 20)));

        return new CollaborativeRecommendations(
            CollaborativeRecommendations::AVAILABLE,
            $model->release,
            $result,
            round($history * $result->coverage, 6),
            $events,
            (int) config('dineai.knn.min_explanation_neighbors', 3),
            $model->blend(),
        );
    }

    private function warn(string $key, string $message): void
    {
        try {
            if (! Cache::add("dineai:{$key}:logged", true, 600)) {
                return;
            }
        } catch (Throwable) {
        }
        Log::warning($message);
    }
}
