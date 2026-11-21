<?php

namespace App\Services\Recommendations\Behavior;

use App\Enums\BehaviorDimension;
use App\Models\User;
use App\Models\UserBehaviorScore;
use Carbon\CarbonInterface;

/**
 * Loads a customer's learned profile, decayed to the present. One query.
 *
 * Interests that have faded below MIN_SCORE (about 1/20 of a single search after four
 * half-lives) are left out, so an old interest stops counting instead of lingering forever.
 */
class BehaviorProfileReader
{
    public const MIN_SCORE = 0.05;

    public function __construct(private BehaviorSettings $settings) {}

    public function forUser(User $customer, ?CarbonInterface $now = null): BehaviorProfile
    {
        $now ??= now();
        $scores = [];
        $events = [];
        $lastEventAt = null;

        $rows = UserBehaviorScore::query()->where('user_id', $customer->id)->get();

        foreach ($rows as $row) {
            $score = $row->scored_at === null ? 0.0 : $row->score * $this->settings->decayFactor($row->scored_at, $now);
            if ($score < self::MIN_SCORE) {
                continue;
            }

            $scores[$row->dimension->value][$row->subject_key] = round($score, 6);
            $events[$row->dimension->value] = ($events[$row->dimension->value] ?? 0) + $row->positive_events;

            if ($row->last_event_at !== null && ($lastEventAt === null || $row->last_event_at->greaterThan($lastEventAt))) {
                $lastEventAt = $row->last_event_at;
            }
        }

        foreach ($scores as $dimension => $subjects) {
            uksort($subjects, fn (string $a, string $b) => [$subjects[$b], $a] <=> [$subjects[$a], $b]);
            $scores[$dimension] = $subjects;
        }

        ksort($scores);

        return new BehaviorProfile($scores, $events, $lastEventAt);
    }

    /**
     * Event count behind the customer's interests in one dimension (for confidence checks).
     */
    public function eventCount(User $customer, BehaviorDimension $dimension): int
    {
        return (int) UserBehaviorScore::query()
            ->where('user_id', $customer->id)
            ->where('dimension', $dimension)
            ->sum('positive_events');
    }
}
