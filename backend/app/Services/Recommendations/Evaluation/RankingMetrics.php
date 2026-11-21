<?php

namespace App\Services\Recommendations\Evaluation;

/**
 * Precision, Recall, NDCG and hit rate at K, averaged over customers; the same formulas as
 * dineai-ml/recommender/evaluate.py.
 */
final class RankingMetrics
{
    public const KS = [5, 10];

    /**
     * @param  list<string>  $ranked
     * @param  list<string>  $relevant
     */
    public static function precisionAt(array $ranked, array $relevant, int $k): float
    {
        return self::hits($ranked, $relevant, $k) / $k;
    }

    /**
     * @param  list<string>  $ranked
     * @param  list<string>  $relevant
     */
    public static function recallAt(array $ranked, array $relevant, int $k): float
    {
        return $relevant === [] ? 0.0 : self::hits($ranked, $relevant, $k) / count($relevant);
    }

    /**
     * @param  list<string>  $ranked
     * @param  list<string>  $relevant
     */
    public static function ndcgAt(array $ranked, array $relevant, int $k): float
    {
        $relevantSet = array_flip($relevant);
        $dcg = 0.0;
        foreach (array_slice($ranked, 0, $k) as $position => $feature) {
            if (isset($relevantSet[$feature])) {
                $dcg += 1.0 / log($position + 2, 2);
            }
        }
        $ideal = 0.0;
        for ($position = 0; $position < min($k, count($relevant)); $position++) {
            $ideal += 1.0 / log($position + 2, 2);
        }

        return $ideal > 0 ? $dcg / $ideal : 0.0;
    }

    /**
     * @param  list<string>  $ranked
     * @param  list<string>  $relevant
     */
    public static function hitAt(array $ranked, array $relevant, int $k): float
    {
        return self::hits($ranked, $relevant, $k) > 0 ? 1.0 : 0.0;
    }

    /**
     * @param  list<array{0: list<string>, 1: list<string>}>  $rankings  [ranked, relevant] per customer
     * @return array<string, int|float>
     */
    public static function summarize(array $rankings): array
    {
        $users = count($rankings);
        if ($users === 0) {
            return ['users' => 0];
        }
        $summary = ['users' => $users];
        foreach (self::KS as $k) {
            foreach (['precision' => 'precisionAt', 'recall' => 'recallAt', 'ndcg' => 'ndcgAt', 'hit_rate' => 'hitAt'] as $name => $method) {
                $total = 0.0;
                foreach ($rankings as [$ranked, $relevant]) {
                    $total += self::$method($ranked, $relevant, $k);
                }
                $summary["{$name}@{$k}"] = round($total / $users, 6);
            }
        }

        return $summary;
    }

    /**
     * @param  list<string>  $ranked
     * @param  list<string>  $relevant
     */
    private static function hits(array $ranked, array $relevant, int $k): int
    {
        $relevantSet = array_flip($relevant);

        return count(array_filter(array_slice($ranked, 0, $k), fn (string $feature) => isset($relevantSet[$feature])));
    }
}
