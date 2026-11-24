<?php

namespace App\Services\Recommendations\Evaluation;

use App\Enums\UserRole;
use App\Models\User;
use App\Services\Recommendations\Behavior\BehaviorProfile;
use App\Services\Recommendations\Behavior\ImplicitPreferences;
use App\Services\Recommendations\Collaborative\CollaborativeRecommendations;
use App\Services\Recommendations\Collaborative\CollaborativeRecommender;
use App\Services\Recommendations\Collaborative\KnnModel;
use App\Services\Recommendations\Collaborative\Pseudonymizer;
use App\Services\Recommendations\Hybrid\HybridRanker;
use App\Services\Recommendations\Hybrid\PersonalSignals;
use App\Services\Recommendations\PreferenceRetriever;
use App\Services\Recommendations\RecommendationClock;
use App\Services\Recommendations\RecommendationEngine;
use App\Services\Recommendations\RecommendationFeed;
use Carbon\CarbonImmutable;

/**
 * Offline comparison of Discover's rankings on the time-based split of a KNN training dataset
 * (TimeSplit, the same split as dineai-ml/recommender/evaluate.py).
 *
 * For every customer judged in the test window, Laravel's real engine ranks restaurants and
 * dishes AS OF the test cut (RecommendationClock: popularity, ratings, favorites and clicks
 * only count rows created before it) in four ways:
 *
 *  - popularity       the Python baseline: most customers with the item in their history
 *  - content          the content-based ranking (saved preferences; what the chatbot uses)
 *  - content_learned  plus learned interests rebuilt from history before the cut (HybridRanker)
 *  - hybrid           plus collaborative scores from the EVALUATION model (trained by Python on
 *                     history before the cut only); not evaluated without one. The active
 *                     production model is never used: it has seen the test window.
 *
 * Items the customer already interacted with before the cut are dropped from every list (the
 * relevant items are new discoveries), then lists are cut at K. Customers with enough history
 * and cold-start customers are reported separately, and restaurants and dishes separately.
 *
 * With too little data (the readiness check, or fewer than min_test_users customers in a group)
 * no numbers are reported. Results are counts and averages only: no customer, pseudonym or
 * per-customer score ever appears in the report.
 */
class RecommendationEvaluator
{
    public const METHODS = ['popularity', 'content', 'content_learned', 'hybrid'];

    public const KINDS = ['restaurants' => 'restaurant', 'dishes' => 'menu_item'];

    public function __construct(
        private PreferenceRetriever $preferences,
        private RecommendationEngine $engine,
        private CollaborativeRecommender $collaborative,
        private Pseudonymizer $pseudonyms,
        private RecommendationClock $clock,
        private ImplicitPreferences $implicit,
    ) {}

    /**
     * @param  array{model: KnnModel, manifest: array<string, mixed>, manifest_sha256: string}|null  $evaluationModel  from KnnModelStore::loadEvaluationBundle()
     * @return array<string, mixed> the report (see EvaluationReport for the Markdown version)
     *
     * @throws EvaluationException
     */
    public function evaluate(EvaluationDataset $dataset, ?array $evaluationModel = null, EvaluationThresholds $thresholds = new EvaluationThresholds): array
    {
        if (! $this->pseudonyms->isConfigured() || $dataset->keyId() !== $this->pseudonyms->keyId()) {
            throw new EvaluationException('This dataset was exported with a different DINEAI_KNN_PSEUDONYM_KEY (or none is set here), so its customers cannot be recognised. Export a new dataset in this environment.');
        }

        $split = new TimeSplit($dataset, $thresholds);
        $readiness = $split->readiness();
        $report = [
            'status' => null,
            'synthetic' => $dataset->isSynthetic(),
            'generated_at' => now()->utc()->toIso8601String(),
            'dataset' => $dataset->summary(),
            'thresholds' => $thresholds->toArray(),
            'readiness' => $readiness,
        ];

        if (! $readiness['ready']) {
            return [...$report, 'status' => 'insufficient_data', 'message' => 'Insufficient data: the readiness requirements are not met, so no performance numbers are reported. Discover keeps using its content-based ranking (plus learned interests, which need no model).'];
        }

        [$t1, $t2] = $readiness['cuts'];
        $end = $split->end();
        $this->assertEvaluationModelMatches($evaluationModel, $dataset, $t2);

        $window = $split->window($t2, $end);
        $customers = $this->customers([...array_keys($window->warm), ...array_keys($window->cold)]);

        $rankings = [];
        $coverage = ['judged' => 0, 'not_found' => 0, 'paused' => 0];
        $coldHistory = ['no_history' => 0, 'some_history' => 0];
        $this->clock->travel(CarbonImmutable::createFromTimestampUTC($t2), function () use ($window, $customers, $evaluationModel, &$rankings, &$coverage, &$coldHistory) {
            foreach (['warm' => $window->warm, 'cold_start' => $window->cold] as $group => $judged) {
                foreach ($judged as $pseudonym => $relevant) {
                    $customer = $customers[$pseudonym] ?? null;
                    if ($customer === null) {
                        $coverage['not_found']++;

                        continue;
                    }
                    if ($customer->preference?->behavior_learning_paused) {
                        $coverage['paused']++;

                        continue;
                    }
                    $coverage['judged']++;
                    if ($group === 'cold_start') {
                        $coldHistory[($window->eventsBefore[$pseudonym] ?? 0) === 0 ? 'no_history' : 'some_history']++;
                    }

                    foreach ($this->rank($customer, $pseudonym, $window, $evaluationModel) as $method => $lists) {
                        foreach (self::KINDS as $kind => $dimension) {
                            $relevantOfKind = array_values(array_filter($relevant, fn (string $f) => str_starts_with($f, $dimension.':')));
                            if ($relevantOfKind !== []) {
                                $rankings[$group][$kind][$method][] = [$lists[$kind], $relevantOfKind];
                            }
                        }
                    }
                }
            }
        });

        $results = [];
        foreach (['warm', 'cold_start'] as $group) {
            foreach (array_keys(self::KINDS) as $kind) {
                $results[$group][$kind] = $this->summarizeGroup($rankings[$group][$kind] ?? [], $thresholds, $evaluationModel !== null);
            }
        }

        return [
            ...$report,
            'status' => 'evaluated',
            'message' => 'Evaluated on the held-out test window. Compare methods within a row only; these are offline estimates, not live results.',
            'split' => ['t1' => $t1, 't2' => $t2, 'end' => $end, 't1_at' => self::iso($t1), 't2_at' => self::iso($t2)],
            'windows' => ['test' => $window->summary()],
            'customers' => [...$coverage, 'cold_start' => $coldHistory],
            'evaluation_model' => $evaluationModel === null ? null : [
                'version' => $evaluationModel['model']->manifest['version'] ?? null,
                'manifest_sha256' => $evaluationModel['manifest_sha256'],
                'trained_on_history_before' => self::iso($t2),
            ],
            'results' => $results,
            'comparison' => $this->compare($results),
        ];
    }

    /**
     * The four ranked lists (restaurants and dishes, known items removed, cut at the largest K).
     *
     * @param  array{model: KnnModel, manifest: array<string, mixed>, manifest_sha256: string}|null  $evaluationModel
     * @return array<string, array{restaurants: list<string>, dishes: list<string>}>
     */
    private function rank(User $customer, string $pseudonym, EvaluationWindow $window, ?array $evaluationModel): array
    {
        $limit = max(RankingMetrics::KS);
        $known = TimeSplit::known($window->history[$pseudonym]['scores'] ?? []);
        $knownOf = fn (string $dimension) => count(array_filter(array_keys($known), fn (string $f) => str_starts_with($f, $dimension.':')));
        $profile = $this->preferences->fromPreference($customer, $customer->preference);
        $behavior = TimeSplit::behaviorProfile($window->history[$pseudonym] ?? null);
        $events = $window->eventsBefore[$pseudonym] ?? 0;

        // Learned lists also get the implicit preferences, exactly as on Discover.
        $feed = fn (?HybridRanker $hybrid) => $this->lists(
            $this->engine->feed($hybrid === null ? $profile : $this->implicit->apply($profile, $hybrid), $limit + $knownOf('restaurant'), $limit + $knownOf('menu_item'), hybrid: $hybrid),
            $known,
            $limit,
        );

        $popularity = fn (string $dimension) => array_slice(array_values(array_filter(
            $window->popularity,
            fn (string $f) => str_starts_with($f, $dimension.':') && ! isset($known[$f]),
        )), 0, $limit);

        $lists = [
            'popularity' => ['restaurants' => $popularity('restaurant'), 'dishes' => $popularity('menu_item')],
            'content' => $feed(null),
            'content_learned' => $feed(new HybridRanker($this->signals($behavior, CollaborativeRecommendations::unavailable(CollaborativeRecommendations::NO_MODEL)))),
        ];
        if ($evaluationModel !== null) {
            $collaborative = $this->collaborative->score($evaluationModel['model'], $behavior, $events, $customer->id);
            $lists['hybrid'] = $feed(new HybridRanker($this->signals($behavior, $collaborative)));
        }

        return $lists;
    }

    private function signals(BehaviorProfile $behavior, CollaborativeRecommendations $collaborative): PersonalSignals
    {
        return new PersonalSignals($behavior, $collaborative);
    }

    /**
     * @param  array<string, true>  $known
     * @return array{restaurants: list<string>, dishes: list<string>}
     */
    private function lists(RecommendationFeed $feed, array $known, int $limit): array
    {
        $keep = fn (array $features) => array_slice(array_values(array_filter($features, fn (string $f) => ! isset($known[$f]))), 0, $limit);

        return [
            'restaurants' => $keep($feed->restaurants->map(fn ($r) => 'restaurant:'.$r->restaurant->id)->all()),
            'dishes' => $keep($feed->dishes->map(fn ($d) => 'menu_item:'.$d->dish->id)->all()),
        ];
    }

    /**
     * @param  array<string, list<array{0: list<string>, 1: list<string>}>>  $methods
     * @return array<string, mixed>
     */
    private function summarizeGroup(array $methods, EvaluationThresholds $thresholds, bool $hasEvaluationModel): array
    {
        $users = count($methods['content'] ?? []);
        if ($users < $thresholds->minTestUsers) {
            return ['status' => 'insufficient_data', 'users' => $users, 'required' => $thresholds->minTestUsers];
        }

        $summary = ['status' => 'evaluated', 'users' => $users, 'methods' => []];
        foreach (self::METHODS as $method) {
            $summary['methods'][$method] = $method === 'hybrid' && ! $hasEvaluationModel
                ? ['status' => 'not_evaluated', 'reason' => 'No evaluation model given (--knn-model=<training out>/evaluation/bundle).']
                : RankingMetrics::summarize($methods[$method] ?? []);
        }

        return $summary;
    }

    /**
     * NDCG@10 differences between methods, for the groups that were evaluated.
     *
     * @param  array<string, array<string, array<string, mixed>>>  $results
     * @return array<string, array<string, array<string, float>>>
     */
    private function compare(array $results): array
    {
        $comparison = [];
        foreach ($results as $group => $kinds) {
            foreach ($kinds as $kind => $summary) {
                if (($summary['status'] ?? null) !== 'evaluated') {
                    continue;
                }
                $ndcg = fn (string $method) => $summary['methods'][$method]['ndcg@10'] ?? null;
                $pairs = [
                    'content_vs_popularity' => ['content', 'popularity'],
                    'learned_vs_content' => ['content_learned', 'content'],
                    'hybrid_vs_content' => ['hybrid', 'content'],
                    'hybrid_vs_learned' => ['hybrid', 'content_learned'],
                ];
                foreach ($pairs as $name => [$a, $b]) {
                    if ($ndcg($a) !== null && $ndcg($b) !== null) {
                        $comparison[$group][$kind][$name] = round($ndcg($a) - $ndcg($b), 6);
                    }
                }
            }
        }

        return $comparison;
    }

    /**
     * Current customers by pseudonym, with their saved preferences, for the given pseudonyms.
     *
     * @param  list<string>  $pseudonyms
     * @return array<string, User>
     */
    private function customers(array $pseudonyms): array
    {
        $wanted = array_flip($pseudonyms);
        $found = [];
        User::query()
            ->withRole(UserRole::Customer)
            ->with('preference.categories')
            ->lazyById(500)
            ->each(function (User $user) use ($wanted, &$found) {
                $pseudonym = $this->pseudonyms->pseudonym($user->id);
                if (isset($wanted[$pseudonym])) {
                    $found[$pseudonym] = $user;
                }
            });

        return $found;
    }

    /**
     * @param  array{model: KnnModel, manifest: array<string, mixed>, manifest_sha256: string}|null  $evaluationModel
     */
    private function assertEvaluationModelMatches(?array $evaluationModel, EvaluationDataset $dataset, int $t2): void
    {
        if ($evaluationModel === null) {
            return;
        }
        $manifest = $evaluationModel['manifest'];
        if (($manifest['dataset']['manifest_sha256'] ?? null) !== $dataset->manifestSha256) {
            throw new EvaluationException('The evaluation model was trained on a different dataset. Pass the dataset directory that was given to recommender.train.');
        }
        $trainedUntil = strtotime((string) ($manifest['training']['reference_time'] ?? ''));
        if ($trainedUntil !== $t2) {
            throw new EvaluationException('The evaluation model was not trained on history before this test window, so it would leak test events.');
        }
        if ($dataset->isSynthetic() !== (bool) $manifest['synthetic']) {
            throw new EvaluationException('The evaluation model and the dataset disagree on whether the data is synthetic.');
        }
    }

    private static function iso(int $seconds): string
    {
        return CarbonImmutable::createFromTimestampUTC($seconds)->toIso8601String();
    }
}
