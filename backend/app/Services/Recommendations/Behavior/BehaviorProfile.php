<?php

namespace App\Services\Recommendations\Behavior;

use App\Enums\BehaviorDimension;
use Carbon\CarbonInterface;

/**
 * A customer's learned interests at one moment: decayed scores per dimension, strongest
 * first. Scores have no fixed scale (they are sums of decayed event weights), so use
 * strength() (0–1 against the strongest subject of the same dimension) to compare.
 */
final readonly class BehaviorProfile
{
    /**
     * @param  array<string, array<string, float>>  $scores  dimension value => (subject key => score), strongest first
     * @param  array<string, int>  $events  dimension value => positive events behind it
     */
    public function __construct(
        public array $scores = [],
        public array $events = [],
        public ?CarbonInterface $lastEventAt = null,
    ) {}

    public static function empty(): self
    {
        return new self;
    }

    public function isEmpty(): bool
    {
        return array_filter($this->scores) === [];
    }

    /**
     * @return array<string, float> subject key => score, strongest first
     */
    public function scores(BehaviorDimension $dimension): array
    {
        return $this->scores[$dimension->value] ?? [];
    }

    public function score(BehaviorDimension $dimension, int|string $key): float
    {
        return $this->scores[$dimension->value][(string) $key] ?? 0.0;
    }

    /**
     * 0–1 relative to the strongest subject of the dimension (0 when nothing was learned).
     */
    public function strength(BehaviorDimension $dimension, int|string $key): float
    {
        $highest = max([0.0, ...array_values($this->scores($dimension))]);

        return $highest > 0 ? $this->score($dimension, $key) / $highest : 0.0;
    }

    /**
     * @return list<string> the strongest subject keys
     */
    public function top(BehaviorDimension $dimension, int $limit): array
    {
        return array_slice(array_map('strval', array_keys($this->scores($dimension))), 0, $limit);
    }

    public function eventCount(): int
    {
        return array_sum($this->events);
    }
}
