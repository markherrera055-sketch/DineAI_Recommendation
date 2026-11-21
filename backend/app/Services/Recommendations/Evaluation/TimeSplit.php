<?php

namespace App\Services\Recommendations\Evaluation;

use App\Services\Recommendations\Behavior\BehaviorProfile;

/**
 * The time-based split, windows and readiness check of dineai-ml/recommender/evaluate.py
 * (and the profile rebuild of profiles.py), ported step for step so Laravel judges the
 * content-based and hybrid Discover rankings on exactly the customers and items the Python
 * training judged:
 *
 *    |---------- train ----------|-- validation --|---- test ----|
 *                                t1 (70%)         t2 (85%)        (quantiles of event times)
 *
 * In a window [cut, end) a customer's relevant items are the dishes and restaurants they
 * showed positive interest in during the window and had NOT interacted with before it, among
 * items listed and available today. Customers with fewer than min_user_events events before
 * the cut form the cold-start group.
 */
final class TimeSplit
{
    public const CUTS = [0.70, 0.85];

    public const TARGETS = ['menu_item', 'restaurant'];

    public function __construct(
        public readonly EvaluationDataset $dataset,
        public readonly EvaluationThresholds $thresholds = new EvaluationThresholds,
    ) {}

    /**
     * @return array{0: int, 1: int}|null [t1, t2] in unix seconds, or null with too few events
     */
    public function cutPoints(): ?array
    {
        $times = [];
        foreach ($this->dataset->contributions as $contribution) {
            if ($contribution['delta'] > 0) {
                $times[$contribution['at'].':'.$contribution['seq']] = [$contribution['at'], $contribution['seq']];
            }
        }
        $times = array_values($times);
        usort($times, fn (array $a, array $b) => $a <=> $b);
        $count = count($times);
        if ($count < 3) {
            return null;
        }
        $t1 = $times[min($count - 1, (int) ($count * self::CUTS[0]))][0];
        $t2 = $times[min($count - 1, (int) ($count * self::CUTS[1]))][0];
        if (! ($times[0][0] < $t1 && $t1 < $t2 && $t2 <= $times[$count - 1][0])) {
            return null;
        }

        return [$t1, $t2];
    }

    public function end(): int
    {
        return max(array_column($this->dataset->contributions, 'at')) + 1;
    }

    /**
     * Same as evaluate.readiness(): enough active customers, items, and judged customers in
     * both the validation and the test window.
     *
     * @return array{ready: bool, checks: array<string, array{value: int, required: int, ok: bool}>, customers: int, events: int, cuts: list<int>|null}
     */
    public function readiness(): array
    {
        $counts = $this->dataset->eventCounts();
        $active = count(array_filter($counts, fn (int $events) => $events >= $this->thresholds->minUserEvents));
        $items = [];
        foreach ($this->dataset->contributions as $contribution) {
            if ($contribution['delta'] > 0 && in_array($contribution['dimension'], self::TARGETS, true)) {
                $items[$contribution['dimension'].':'.$contribution['subject']] = true;
            }
        }

        $cuts = $this->cutPoints();
        $validationUsers = $testUsers = 0;
        if ($cuts !== null) {
            $validationUsers = count($this->window($cuts[0], $cuts[1])->warm);
            $testUsers = count($this->window($cuts[1], $this->end())->warm);
        }

        $checks = [
            'active_users' => ['value' => $active, 'required' => $this->thresholds->minActiveUsers],
            'items' => ['value' => count($items), 'required' => $this->thresholds->minItems],
            'validation_users' => ['value' => $validationUsers, 'required' => $this->thresholds->minTestUsers],
            'test_users' => ['value' => $testUsers, 'required' => $this->thresholds->minTestUsers],
        ];
        foreach ($checks as $name => $check) {
            $checks[$name]['ok'] = $check['value'] >= $check['required'];
        }

        return [
            'ready' => ! in_array(false, array_column($checks, 'ok'), true),
            'checks' => $checks,
            'customers' => count($counts),
            'events' => array_sum($counts),
            'cuts' => $cuts,
        ];
    }

    public function window(int $cut, int $end): EvaluationWindow
    {
        $history = $this->profiles($cut);
        $future = [];
        foreach ($this->dataset->contributions as $contribution) {
            if ($cut <= $contribution['at'] && $contribution['at'] < $end && $contribution['delta'] > 0
                && in_array($contribution['dimension'], self::TARGETS, true)) {
                $future[$contribution['user']][$contribution['dimension'].':'.$contribution['subject']] = true;
            }
        }

        $counts = $this->dataset->eventCounts($cut);
        $warm = $cold = [];
        foreach ($future as $user => $features) {
            $known = self::known($history[$user]['scores'] ?? []);
            $relevant = array_values(array_filter(
                array_keys($features),
                fn (string $feature) => ! isset($known[$feature]) && isset($this->dataset->candidates[$feature]),
            ));
            if ($relevant === []) {
                continue;
            }
            sort($relevant);
            if (($counts[$user] ?? 0) >= $this->thresholds->minUserEvents) {
                $warm[$user] = $relevant;
            } else {
                $cold[$user] = $relevant;
            }
        }
        ksort($warm);
        ksort($cold);

        $usersWith = [];
        foreach ($history as $profile) {
            foreach (array_keys(self::known($profile['scores'])) as $feature) {
                $usersWith[$feature] = ($usersWith[$feature] ?? 0) + 1;
            }
        }
        $popular = array_values(array_filter(array_map('strval', array_keys($this->dataset->candidates)), fn (string $f) => isset($usersWith[$f])));
        usort($popular, fn (string $a, string $b) => [-$usersWith[$a], $a] <=> [-$usersWith[$b], $b]);
        $unpopular = array_values(array_filter(array_map('strval', array_keys($this->dataset->candidates)), fn (string $f) => ! isset($usersWith[$f])));
        sort($unpopular);

        return new EvaluationWindow($cut, $end, $history, $warm, $cold, [...$popular, ...$unpopular], $counts);
    }

    /**
     * Every customer's profile as of $at from contributions strictly before it (profiles.build),
     * plus the positive events behind each kept interest, as BehaviorProfileReader counts them.
     *
     * @return array<string, array{scores: array<string, array<string, float>>, events: array<string, int>}>
     */
    public function profiles(int $at): array
    {
        $rate = log(2) / (max(0.01, $this->dataset->halfLifeDays()) * 86400);
        $state = [];
        foreach ($this->dataset->contributions as $contribution) {
            if ($contribution['at'] >= $at) {
                continue;
            }
            $key = $contribution['user']."\0".$contribution['dimension']."\0".$contribution['subject'];
            $positive = $contribution['delta'] > 0 ? 1 : 0;
            if (! isset($state[$key])) {
                $state[$key] = [max(0.0, $contribution['delta']), $contribution['at'], $positive];

                continue;
            }
            [$score, $last, $events] = $state[$key];
            if ($contribution['at'] >= $last) {
                $state[$key] = [max(0.0, $score * exp(-$rate * ($contribution['at'] - $last)) + $contribution['delta']), $contribution['at'], $events + $positive];
            } else {
                $state[$key] = [max(0.0, $score + $contribution['delta'] * exp(-$rate * ($last - $contribution['at']))), $last, $events + $positive];
            }
        }

        $profiles = [];
        foreach ($state as $key => [$score, $last, $events]) {
            [$user, $dimension, $subject] = explode("\0", $key, 3);
            $value = $at > $last ? $score * exp(-$rate * ($at - $last)) : $score;
            if ($value >= $this->dataset->minScore()) {
                $profiles[$user]['scores'][$dimension][$subject] = $value;
                $profiles[$user]['events'][$dimension] = ($profiles[$user]['events'][$dimension] ?? 0) + $events;
            }
        }

        return $profiles;
    }

    /**
     * A rebuilt profile in the shape BehaviorProfileReader returns for the live profile
     * (rounded, strongest first), for HybridRanker and the KNN model.
     *
     * @param  array{scores: array<string, array<string, float>>, events: array<string, int>}|null  $profile
     */
    public static function behaviorProfile(?array $profile): BehaviorProfile
    {
        if ($profile === null) {
            return BehaviorProfile::empty();
        }
        $scores = [];
        foreach ($profile['scores'] as $dimension => $subjects) {
            $rounded = array_map(fn (float $score) => round($score, 6), $subjects);
            uksort($rounded, fn (int|string $a, int|string $b) => [$rounded[$b], (string) $a] <=> [$rounded[$a], (string) $b]);
            $scores[$dimension] = $rounded;
        }
        ksort($scores);

        return new BehaviorProfile($scores, $profile['events']);
    }

    /**
     * @param  array<string, array<string, float>>  $scores
     * @return array<string, true> the dish and restaurant features in a profile
     */
    public static function known(array $scores): array
    {
        $known = [];
        foreach (self::TARGETS as $dimension) {
            foreach (array_keys($scores[$dimension] ?? []) as $subject) {
                $known[$dimension.':'.$subject] = true;
            }
        }

        return $known;
    }
}
