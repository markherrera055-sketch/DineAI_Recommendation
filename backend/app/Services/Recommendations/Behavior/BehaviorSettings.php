<?php

namespace App\Services\Recommendations\Behavior;

use App\Enums\InteractionType;
use Carbon\CarbonInterface;

/**
 * The behaviour-learning settings from `config/dineai.php` (`behavior`), with the
 * time-decay formula. Every learned score uses exponential decay:
 *
 *   score(t) = score(t0) × e^(−λ·(t − t0)),  λ = ln 2 ÷ half-life
 *
 * so an event's influence halves every `half_life_days`. Because decay is multiplicative,
 * a stored score can be brought up to date at any time without replaying events.
 */
final class BehaviorSettings
{
    /** @var array<string, float> */
    public readonly array $weights;

    /** @var array<int, float> */
    public readonly array $reviewRatings;

    public readonly float $halfLifeDays;

    public readonly float $restaurantSpread;

    public readonly float $municipalitySpread;

    public readonly int $searchDailyCap;

    /** @var array<string, int> */
    private array $dedupe;

    /**
     * @param  array<string, mixed>|null  $config  defaults to config('dineai.behavior')
     */
    public function __construct(?array $config = null)
    {
        $config ??= (array) config('dineai.behavior', []);

        $this->weights = array_map('floatval', (array) ($config['weights'] ?? []));
        $this->reviewRatings = array_map('floatval', (array) ($config['review_ratings'] ?? []));
        $this->halfLifeDays = max(0.01, (float) ($config['half_life_days'] ?? 30));
        $this->restaurantSpread = (float) ($config['spread']['restaurant'] ?? 0.5);
        $this->municipalitySpread = (float) ($config['spread']['municipality'] ?? 0.5);
        $this->searchDailyCap = max(1, (int) ($config['search_daily_cap'] ?? 3));
        $this->dedupe = array_map('intval', (array) ($config['dedupe_seconds'] ?? []));
    }

    public function weight(string $signal): float
    {
        return $this->weights[$signal] ?? 0.0;
    }

    public function reviewWeight(int $rating): float
    {
        return $this->reviewRatings[$rating] ?? 0.0;
    }

    public function dedupeSeconds(InteractionType $type): int
    {
        return $this->dedupe[$type->value] ?? $this->dedupe['default'] ?? 10;
    }

    /**
     * λ in 1/second.
     */
    public function decayRate(): float
    {
        return M_LN2 / ($this->halfLifeDays * 86400);
    }

    /**
     * The multiplier that ages a score from $from to $to (1 when $to is not later).
     */
    public function decayFactor(CarbonInterface $from, CarbonInterface $to): float
    {
        $seconds = $to->getTimestamp() - $from->getTimestamp();

        return $seconds <= 0 ? 1.0 : exp(-$this->decayRate() * $seconds);
    }
}
