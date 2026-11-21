<?php

namespace App\Services\Recommendations\Behavior;

use App\Models\CustomerInteraction;
use App\Models\User;
use App\Models\UserBehaviorScore;
use Illuminate\Support\Facades\DB;

/**
 * Recomputes learned profiles from the stored interactions, oldest first, with the current
 * settings. Used after weights or the half-life change (dineai:behavior:rebuild); live
 * updates (BehaviorProfileUpdater) give the same result.
 *
 * Review weights use the review's current rating, and restaurant events the restaurant's
 * current categories.
 */
class BehaviorProfileRebuilder
{
    private const CHUNK = 500;

    public function __construct(private BehaviorProfileUpdater $updater) {}

    /**
     * @return int events replayed
     */
    public function rebuild(User $customer): int
    {
        return DB::transaction(function () use ($customer) {
            UserBehaviorScore::query()->where('user_id', $customer->id)->delete();

            $replayed = 0;
            CustomerInteraction::query()
                ->where('user_id', $customer->id)
                ->orderBy('created_at')
                ->orderBy('id')
                ->chunk(self::CHUNK, function ($events) use (&$replayed) {
                    foreach ($events as $event) {
                        $this->updater->apply($event);
                        $replayed++;
                    }
                });

            return $replayed;
        });
    }
}
