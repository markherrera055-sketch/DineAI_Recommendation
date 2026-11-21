<?php

namespace App\Services\Recommendations;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Database\Query\Builder;

/**
 * The time the recommendation engine works "as of". Normally that is now, and nothing changes.
 *
 * The offline evaluation (dineai:recommendations:evaluate) replays the engine at a past cut
 * time with travel(): the 30-day engagement window, dish clicks, favorites, reviews and the
 * learned categories then count only rows created BEFORE the cut, so events from the
 * held-out test window can't leak into the ranking being judged.
 *
 * Bound as a scoped singleton (one per request or job).
 */
final class RecommendationClock
{
    private ?CarbonImmutable $asOf = null;

    public function now(): CarbonInterface
    {
        return $this->asOf ?? now();
    }

    public function isTravelling(): bool
    {
        return $this->asOf !== null;
    }

    /**
     * Run $callback as of $at, then return to the present (even if it throws).
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function travel(CarbonInterface $at, callable $callback): mixed
    {
        $previous = $this->asOf;
        $this->asOf = CarbonImmutable::instance($at)->setTimezone((string) config('app.timezone'));

        try {
            return $callback();
        } finally {
            $this->asOf = $previous;
        }
    }

    /**
     * Limit a query to rows created before the "as of" time. Does nothing in the present.
     *
     * @template TBuilder of Builder
     *
     * @param  TBuilder  $query
     * @return TBuilder
     */
    public function before(Builder $query, string $column = 'created_at'): Builder
    {
        if ($this->asOf !== null) {
            $query->where($column, '<', $this->asOf);
        }

        return $query;
    }
}
