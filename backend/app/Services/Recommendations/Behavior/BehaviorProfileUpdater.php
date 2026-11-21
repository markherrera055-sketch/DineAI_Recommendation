<?php

namespace App\Services\Recommendations\Behavior;

use App\Enums\BehaviorDimension;
use App\Models\CustomerInteraction;
use App\Models\UserBehaviorScore;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Immediate learning: applies one interaction to the customer's stored profile, without
 * retraining anything. For each change from BehaviorSignals:
 *
 *   score = max(0, score × decay(scored_at → event time) + delta),  scored_at = event time
 *
 * An event older than the row's `scored_at` (out of order) is decayed forward instead:
 * score = max(0, score + delta × decay(event time → scored_at)). Either way the result
 * equals replaying every event in time order (BehaviorProfileRebuilder), apart from the
 * zero floor.
 */
class BehaviorProfileUpdater
{
    private const ATTEMPTS = 2;

    public function __construct(private BehaviorSignals $signals, private BehaviorSettings $settings) {}

    public function apply(CustomerInteraction $event): void
    {
        if ($event->user_id === null) {
            return;
        }

        // Whole seconds, as the database stores them, so live updates and rebuilds agree.
        $at = $event->created_at->copy()->startOfSecond();

        foreach ($this->signals->contributions($event) as $change) {
            $this->change((int) $event->user_id, $change['dimension'], $change['key'], $change['delta'], $at);
        }
    }

    private function change(int $userId, BehaviorDimension $dimension, string $key, float $delta, CarbonInterface $at): void
    {
        for ($attempt = 1; $attempt <= self::ATTEMPTS; $attempt++) {
            try {
                DB::transaction(fn () => $this->write($userId, $dimension, $key, $delta, $at));

                return;
            } catch (UniqueConstraintViolationException $error) {
                // Another request created the row first; the retry locks and updates it.
                if ($attempt === self::ATTEMPTS) {
                    throw $error;
                }
            }
        }
    }

    private function write(int $userId, BehaviorDimension $dimension, string $key, float $delta, CarbonInterface $at): void
    {
        $row = UserBehaviorScore::query()
            ->where('user_id', $userId)
            ->where('dimension', $dimension)
            ->where('subject_key', $key)
            ->lockForUpdate()
            ->first();

        if ($row === null) {
            $row = new UserBehaviorScore(['dimension' => $dimension, 'subject_key' => $key]);
            $row->forceFill(['user_id' => $userId, 'score' => 0.0, 'positive_events' => 0, 'negative_events' => 0]);
        }

        if ($row->scored_at === null || $at->greaterThanOrEqualTo($row->scored_at)) {
            $base = $row->scored_at === null ? 0.0 : $row->score * $this->settings->decayFactor($row->scored_at, $at);
            $row->score = max(0.0, $base + $delta);
            $row->scored_at = $at;
        } else {
            $row->score = max(0.0, $row->score + $delta * $this->settings->decayFactor($at, $row->scored_at));
        }

        if ($delta > 0) {
            $row->positive_events++;
        } else {
            $row->negative_events++;
        }

        if ($row->last_event_at === null || $at->greaterThan($row->last_event_at)) {
            $row->last_event_at = $at;
        }

        $row->save();
    }
}
