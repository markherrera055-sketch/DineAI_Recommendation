<?php

namespace App\Services\Recommendations\Hybrid;

use App\Enums\BehaviorDimension;
use App\Models\FoodCategory;
use App\Models\User;
use App\Models\UserPreference;
use App\Services\Recommendations\Behavior\BehaviorProfileReader;
use App\Services\Recommendations\Collaborative\CollaborativeRecommender;

/**
 * Loads a customer's PersonalSignals: the learned profile (one query), collaborative scores
 * from the active KNN model (none without a valid model or enough history), and the names
 * of the learned food categories (one query).
 *
 * While the customer has paused learning, nothing learned is used: no learned interests and
 * no collaborative scores (those are computed from the same learned history), so Discover is
 * content-based. The learned scores themselves are kept untouched, so personalisation picks
 * up where it left off when learning is resumed. Only a reset (BehaviorReset) deletes them.
 */
class PersonalSignalsResolver
{
    public function __construct(
        private BehaviorProfileReader $profiles,
        private CollaborativeRecommender $collaborative,
    ) {}

    public function forCustomer(User $customer, ?UserPreference $preference = null): PersonalSignals
    {
        if ((bool) $preference?->behavior_learning_paused) {
            return PersonalSignals::paused();
        }

        $behavior = $this->profiles->forUser($customer);
        $categoryKeys = array_keys($behavior->scores(BehaviorDimension::Category));

        return new PersonalSignals(
            behavior: $behavior,
            collaborative: $this->collaborative->forUser($customer, $behavior),
            categoryNames: $categoryKeys === [] ? [] : FoodCategory::query()->whereKey($categoryKeys)->pluck('name', 'id')->all(),
        );
    }
}
