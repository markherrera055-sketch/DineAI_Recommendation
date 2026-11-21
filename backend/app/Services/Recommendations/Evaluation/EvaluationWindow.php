<?php

namespace App\Services\Recommendations\Evaluation;

/**
 * One judged window of the time-based split (see TimeSplit). Keyed by pseudonym; nothing here
 * leaves the evaluation except counts and averages.
 */
final readonly class EvaluationWindow
{
    /**
     * @param  array<string, array{scores: array<string, array<string, float>>, events: array<string, int>}>  $history  profiles at the cut
     * @param  array<string, list<string>>  $warm  relevant features of customers with enough history
     * @param  array<string, list<string>>  $cold  relevant features of customers with too little history
     * @param  list<string>  $popularity  candidate features, most popular first
     * @param  array<string, int>  $eventsBefore  events per customer before the cut
     */
    public function __construct(
        public int $cut,
        public int $end,
        public array $history,
        public array $warm,
        public array $cold,
        public array $popularity,
        public array $eventsBefore,
    ) {}

    /**
     * Same counts as evaluate.window_summary() in Python, to prove both judged the same data.
     *
     * @return array{warm_users: int, cold_users: int, relevant_restaurants: int, relevant_dishes: int}
     */
    public function summary(): array
    {
        $count = function (string $dimension): int {
            $total = 0;
            foreach ([...array_values($this->warm), ...array_values($this->cold)] as $features) {
                foreach ($features as $feature) {
                    $total += str_starts_with($feature, $dimension.':') ? 1 : 0;
                }
            }

            return $total;
        };

        return [
            'warm_users' => count($this->warm),
            'cold_users' => count($this->cold),
            'relevant_restaurants' => $count('restaurant'),
            'relevant_dishes' => $count('menu_item'),
        ];
    }
}
