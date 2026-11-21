<?php

use App\Enums\InteractionType;
use App\Enums\RestaurantStatus;
use App\Models\CustomerInteraction;
use App\Models\FoodCategory;
use App\Models\MenuItem;
use App\Models\Restaurant;
use App\Models\User;
use App\Services\Recommendations\Collaborative\KnnModel;
use App\Services\Recommendations\Collaborative\KnnModelStore;
use App\Services\Recommendations\Collaborative\KnnUnavailableException;
use App\Services\Recommendations\Collaborative\Pseudonymizer;
use App\Services\Recommendations\Evaluation\EvaluationDataset;
use App\Services\Recommendations\Evaluation\EvaluationException;
use App\Services\Recommendations\Evaluation\EvaluationThresholds;
use App\Services\Recommendations\Evaluation\RankingMetrics;
use App\Services\Recommendations\Evaluation\RecommendationEvaluator;
use App\Services\Recommendations\Evaluation\TimeSplit;
use App\Services\Recommendations\PreferenceRetriever;
use App\Services\Recommendations\RecommendationClock;
use App\Services\Recommendations\RecommendationEngine;
use Carbon\CarbonImmutable;
use Database\Seeders\FoodCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Support\IntentModelFixtures;
use Tests\Support\KnnFixtures;

uses(RefreshDatabase::class);

/*
 * Offline evaluation (dineai:recommendations:evaluate). Every dataset, customer and model here
 * is SYNTHETIC: the committed fixture from dineai-ml/recommender/make_fixture.py, rebuilt as
 * database rows so the real Discover engine can rank for those synthetic customers.
 */

const EVALUATION_FIXTURE = __DIR__.'/../Support/knn/evaluation';

beforeEach(function () {
    $this->seed(FoodCategorySeeder::class);
    $this->root = IntentModelFixtures::tempDir('knn-evaluation');
    config(['dineai.knn.path' => $this->root.'/store']);
    KnnModelStore::flushLoaded();
});

afterEach(function () {
    IntentModelFixtures::removeDir($this->root);
    KnnFixtures::cleanup();
});

/**
 * The fixture's catalog and customers as rows: restaurants, dishes and customer ids exactly as
 * in catalog.json and the pseudonyms (customer N = pseudonym of user id N).
 */
function seedEvaluationWorld(): void
{
    $catalog = json_decode(file_get_contents(EVALUATION_FIXTURE.'/dataset/catalog.json'), true);
    $categoryIds = FoodCategory::query()->orderBy('id')->pluck('id')->all();
    expect($categoryIds)->toBe(range(1, 12));

    foreach ($catalog['restaurants'] as $row) {
        $restaurant = Restaurant::factory()->create([
            'id' => $row['id'],
            'name' => 'Synthetic Restaurant '.$row['id'],
            'municipality' => $row['municipality'],
            'status' => $row['listed'] ? RestaurantStatus::Active : RestaurantStatus::Suspended,
        ]);
        $restaurant->categories()->sync($row['categories']);
    }
    foreach ($catalog['menu_items'] as $row) {
        MenuItem::factory()->create([
            'id' => $row['id'],
            'restaurant_id' => $row['restaurant_id'],
            'food_category_id' => $row['food_category_id'],
            'name' => 'Synthetic Dish '.$row['id'],
            'price' => 150,
            'is_available' => $row['available'],
            'food_attributes' => [],
        ]);
    }

    $restaurantCategories = collect($catalog['restaurants'])->pluck('categories', 'id');
    foreach (range(1, 36) as $id) {
        $customer = User::factory()->create(['id' => $id, 'name' => "Synthetic Customer {$id}", 'email' => "synthetic{$id}@example.test"]);
        $preference = $customer->preference()->create(['budget_range' => '100_200', 'preferred_location' => null, 'is_completed' => true]);
        $preference->categories()->sync($restaurantCategories[($id % 4) + 1]);
    }
}

function evaluationFixture(): array
{
    return json_decode(file_get_contents(EVALUATION_FIXTURE.'/expected.json'), true);
}

/**
 * @return array{model: KnnModel, manifest: array<string, mixed>, manifest_sha256: string}
 */
function evaluationModel(): array
{
    return KnnModelStore::fromConfig()->loadEvaluationBundle(EVALUATION_FIXTURE.'/model');
}

function copyEvaluationDataset(string $root): string
{
    File::copyDirectory(EVALUATION_FIXTURE.'/dataset', $root.'/dataset');

    return $root.'/dataset';
}

// ------------------------------------------------------------------ same split as Python

test('the PHP split reproduces the Python training split, windows and readiness exactly', function () {
    $expected = evaluationFixture();
    $split = new TimeSplit(EvaluationDataset::load(EVALUATION_FIXTURE.'/dataset'));
    $readiness = $split->readiness();

    expect($readiness)->toEqual($expected['readiness'])
        ->and($split->cutPoints())->toBe([$expected['split']['t1'], $expected['split']['t2']])
        ->and($split->end())->toBe($expected['split']['end'])
        ->and($split->window($expected['split']['t1'], $expected['split']['t2'])->summary())->toBe($expected['windows']['validation'])
        ->and($split->window($expected['split']['t2'], $expected['split']['end'])->summary())->toBe($expected['windows']['test']);
});

test('rebuilt profiles match the decay of the live behaviour profile', function () {
    $split = new TimeSplit(EvaluationDataset::load(EVALUATION_FIXTURE.'/dataset'));
    $t2 = evaluationFixture()['split']['t2'];
    $profiles = $split->profiles($t2);
    $profile = TimeSplit::behaviorProfile(reset($profiles));

    expect($profile->isEmpty())->toBeFalse()
        ->and($profile->eventCount())->toBeGreaterThan(0);
    foreach ($profile->scores as $subjects) {
        expect(array_values($subjects))->toBe(collect($subjects)->sortDesc()->values()->all());
    }
    expect(TimeSplit::behaviorProfile(null)->isEmpty())->toBeTrue();
});

test('the metrics match the hand-worked values of the Python tests', function () {
    $ranked = ['a', 'b', 'c', 'd', 'e'];
    $relevant = ['b', 'e', 'z'];

    expect(RankingMetrics::precisionAt($ranked, $relevant, 5))->toBe(0.4)
        ->and(RankingMetrics::recallAt($ranked, $relevant, 5))->toBe(2 / 3)
        ->and(RankingMetrics::hitAt($ranked, $relevant, 5))->toBe(1.0)
        ->and(RankingMetrics::hitAt(['x'], $relevant, 5))->toBe(0.0)
        ->and(round(RankingMetrics::ndcgAt($ranked, $relevant, 5), 10))->toBe(round((1 / log(3, 2) + 1 / log(6, 2)) / (1 + 1 / log(3, 2) + 1 / log(4, 2)), 10))
        ->and(RankingMetrics::summarize([]))->toBe(['users' => 0]);
});

// ------------------------------------------------------------------ evaluation results

test('content, learned and hybrid rankings are evaluated on the held-out window with the evaluation model', function () {
    seedEvaluationWorld();
    $dataset = EvaluationDataset::load(EVALUATION_FIXTURE.'/dataset');

    $report = app(RecommendationEvaluator::class)->evaluate($dataset, evaluationModel(), new EvaluationThresholds(minTestUsers: 5));
    $expected = evaluationFixture();

    expect($report['status'])->toBe('evaluated')
        ->and($report['synthetic'])->toBeTrue()
        ->and($report['split']['t2'])->toBe($expected['split']['t2'])
        ->and($report['windows']['test'])->toBe($expected['windows']['test'])
        ->and($report['customers']['judged'])->toBe($expected['windows']['test']['warm_users'] + $expected['windows']['test']['cold_users'])
        ->and($report['customers']['not_found'])->toBe(0)
        ->and($report['evaluation_model']['trained_on_history_before'])->toBe(CarbonImmutable::createFromTimestampUTC($expected['split']['t2'])->toIso8601String());

    $dishes = $report['results']['warm']['dishes'];
    expect($dishes['status'])->toBe('evaluated')
        ->and(array_keys($dishes['methods']))->toBe(['popularity', 'content', 'content_learned', 'hybrid']);
    foreach ($dishes['methods'] as $metrics) {
        expect($metrics['users'])->toBe($dishes['users'])
            ->and(array_keys($metrics))->toBe(['users', 'precision@5', 'recall@5', 'ndcg@5', 'hit_rate@5', 'precision@10', 'recall@10', 'ndcg@10', 'hit_rate@10']);
        foreach (array_slice($metrics, 1) as $value) {
            expect($value)->toBeGreaterThanOrEqual(0)->toBeLessThanOrEqual(1);
        }
    }
    expect($report['comparison']['warm']['dishes'])->toHaveKeys(['content_vs_popularity', 'learned_vs_content', 'hybrid_vs_content', 'hybrid_vs_learned'])
        ->and($report['results']['cold_start']['dishes']['status'])->toBe('insufficient_data');
});

test('the popularity baseline scores exactly what the Python reference computes on the same window', function () {
    seedEvaluationWorld();

    $report = app(RecommendationEvaluator::class)->evaluate(EvaluationDataset::load(EVALUATION_FIXTURE.'/dataset'), null, new EvaluationThresholds(minTestUsers: 5));

    foreach (evaluationFixture()['popularity_by_list'] as $list => $expected) {
        $actual = $report['results']['warm'][$list]['methods']['popularity'];
        expect(array_keys($actual))->toBe(array_keys($expected));
        foreach ($expected as $metric => $value) {
            expect($actual[$metric])->toEqualWithDelta($value, 1e-6);
        }
    }
    expect(evaluationFixture()['popularity_by_list']['restaurants']['ndcg@10'])->toBeGreaterThan(0);
});

test('without an evaluation model the hybrid is reported as not evaluated, never taken from the active model', function () {
    seedEvaluationWorld();
    KnnFixtures::installActive();

    $report = app(RecommendationEvaluator::class)->evaluate(EvaluationDataset::load(EVALUATION_FIXTURE.'/dataset'), null, new EvaluationThresholds(minTestUsers: 5));

    expect($report['evaluation_model'])->toBeNull()
        ->and($report['results']['warm']['dishes']['methods']['hybrid']['status'])->toBe('not_evaluated')
        ->and($report['results']['warm']['dishes']['methods']['content']['users'])->toBeGreaterThan(0)
        ->and($report['comparison']['warm']['dishes'])->not->toHaveKey('hybrid_vs_content');
});

test('groups below the minimum number of customers report insufficient data and no numbers', function () {
    seedEvaluationWorld();

    $report = app(RecommendationEvaluator::class)->evaluate(EvaluationDataset::load(EVALUATION_FIXTURE.'/dataset'), evaluationModel());

    foreach ($report['results'] as $kinds) {
        foreach ($kinds as $summary) {
            if ($summary['status'] === 'insufficient_data') {
                expect($summary)->toHaveKeys(['users', 'required'])->not->toHaveKey('methods')
                    ->and($summary['users'])->toBeLessThan(10);
            } else {
                expect($summary['users'])->toBeGreaterThanOrEqual(10);
            }
        }
    }
    expect($report['results']['cold_start']['restaurants']['status'])->toBe('insufficient_data');
});

test('customers who paused learning since the export are left out of the evaluation', function () {
    seedEvaluationWorld();
    $judged = array_key_first((new TimeSplit(EvaluationDataset::load(EVALUATION_FIXTURE.'/dataset')))->window(evaluationFixture()['split']['t2'], evaluationFixture()['split']['end'])->warm);
    $pseudonyms = app(Pseudonymizer::class);
    $userId = collect(range(1, 36))->first(fn (int $id) => $pseudonyms->pseudonym($id) === $judged);
    User::find($userId)->preference->forceFill(['behavior_learning_paused' => true])->save();
    User::find(36)->delete();

    $report = app(RecommendationEvaluator::class)->evaluate(EvaluationDataset::load(EVALUATION_FIXTURE.'/dataset'), null, new EvaluationThresholds(minTestUsers: 5));

    expect($report['customers']['paused'])->toBe(1)
        ->and($report['customers']['judged'] + $report['customers']['paused'] + $report['customers']['not_found'])->toBe(16);
});

test('the report holds counts and averages only: no customers, pseudonyms or emails', function () {
    seedEvaluationWorld();
    $out = $this->root.'/report';

    $this->artisan('dineai:recommendations:evaluate', ['dataset' => EVALUATION_FIXTURE.'/dataset', '--knn-model' => EVALUATION_FIXTURE.'/model', '--out' => $out])
        ->assertExitCode(0);

    $json = file_get_contents($out.'/report.json');
    $markdown = file_get_contents($out.'/report.md');
    $pseudonyms = app(Pseudonymizer::class);
    foreach (range(1, 36) as $id) {
        expect($json)->not->toContain($pseudonyms->pseudonym($id))->not->toContain("synthetic{$id}@")
            ->and($markdown)->not->toContain($pseudonyms->pseudonym($id));
    }
    expect($json)->not->toContain('Synthetic Customer')
        ->and($markdown)->toContain('SYNTHETIC TEST DATA')
        ->and($markdown)->toContain('Customers with enough history: dishes')
        ->and(json_decode($json, true)['status'])->toBe('evaluated');
});

test('every evaluated report states the preferences-and-catalog limitation before any numbers', function () {
    seedEvaluationWorld();
    $out = $this->root.'/report';

    $this->artisan('dineai:recommendations:evaluate', ['dataset' => EVALUATION_FIXTURE.'/dataset', '--knn-model' => EVALUATION_FIXTURE.'/model', '--out' => $out])
        ->expectsOutputToContain('Known limitation')
        ->assertExitCode(0);

    $markdown = file_get_contents($out.'/report.md');
    $limitation = strpos($markdown, "## Known limitation: today's saved preferences and catalog");
    expect($limitation)->toBeInt()
        ->and($limitation)->toBeLessThan(strpos($markdown, '## Customers with enough history'))
        ->and($markdown)->toContain('read as they are **today**')
        ->and($markdown)->toContain('activation needs the recorded manual review');
});

test('a real evaluation report of the same dataset is checked against content-based before a reviewer can approve the model', function () {
    seedEvaluationWorld();
    $out = $this->root.'/report';
    $this->artisan('dineai:recommendations:evaluate', ['dataset' => EVALUATION_FIXTURE.'/dataset', '--knn-model' => EVALUATION_FIXTURE.'/model', '--out' => $out])
        ->assertExitCode(0);

    // The production fixture bundle was trained on the same dataset as the evaluation model.
    expect(KnnFixtures::manifest()['dataset']['manifest_sha256'])->toBe(hash_file('sha256', EVALUATION_FIXTURE.'/dataset/manifest.json'));

    $store = KnnModelStore::fromConfig();
    $release = $store->install(KnnFixtures::bundle())['release'];
    expect(fn () => $store->activate($release))->toThrow(KnnUnavailableException::class, 'no recorded manual quality review');

    // On this synthetic data the hybrid ranks dishes worse than content-based. Every other
    // check (status, same dataset, evaluation model, an evaluated warm group) passes, so this
    // is the only reason approval is refused, and nothing is recorded or activated.
    $report = json_decode(file_get_contents($out.'/report.json'), true);
    $dishes = $report['results']['warm']['dishes'];
    expect($dishes['status'])->toBe('evaluated')
        ->and($dishes['methods']['hybrid']['ndcg@10'])->toBeLessThan($dishes['methods']['content']['ndcg@10'])
        ->and($report['evaluation_model']['manifest_sha256'])->toBe(hash_file('sha256', EVALUATION_FIXTURE.'/model/manifest.json'));

    expect(fn () => $store->approve($release, 'Test Reviewer', $out.'/report.json'))
        ->toThrow(KnnUnavailableException::class, 'the hybrid ranked worse than content-based (NDCG@10) in warm/dishes');
    expect($store->review($release))->toBeNull()
        ->and(fn () => $store->activate($release))->toThrow(KnnUnavailableException::class, 'no recorded manual quality review')
        ->and(fn () => $store->active())->toThrow(KnnUnavailableException::class);
});

// ------------------------------------------------------------------ insufficient data

test('with too little real activity the command reports insufficient data and exports nothing it keeps', function () {
    $customer = User::factory()->create();
    $restaurant = Restaurant::factory()->create();
    CustomerInteraction::factory()->count(6)->create(['user_id' => $customer->id, 'restaurant_id' => $restaurant->id, 'type' => InteractionType::RestaurantView]);
    $out = $this->root.'/report';

    $this->artisan('dineai:recommendations:evaluate', ['--out' => $out])
        ->expectsOutputToContain('INSUFFICIENT_DATA')
        ->assertExitCode(3);

    $report = json_decode(file_get_contents($out.'/report.json'), true);
    expect($report['status'])->toBe('insufficient_data')
        ->and($report['readiness']['ready'])->toBeFalse()
        ->and($report['readiness']['checks']['active_users']['value'])->toBe(1)
        ->and($report)->not->toHaveKeys(['results', 'comparison', 'split'])
        ->and(file_get_contents($out.'/report.md'))->toContain('No performance numbers')
        ->and(glob(storage_path('app/knn-datasets/.evaluate-*')) ?: [])->toBe([]);
});

// ------------------------------------------------------------------ refusals

test('a synthetic dataset is refused outside the automated tests', function () {
    $this->app['env'] = 'production';

    $this->artisan('dineai:recommendations:evaluate', ['dataset' => EVALUATION_FIXTURE.'/dataset', '--out' => $this->root.'/report'])
        ->expectsOutputToContain('synthetic')
        ->assertExitCode(2);
});

test('an evaluation model from another dataset or split is refused, so test events cannot leak', function () {
    seedEvaluationWorld();
    $dataset = copyEvaluationDataset($this->root);
    $manifest = json_decode(file_get_contents($dataset.'/manifest.json'), true);
    $manifest['note'] .= ' (copy)';
    file_put_contents($dataset.'/manifest.json', json_encode($manifest));

    expect(fn () => app(RecommendationEvaluator::class)->evaluate(EvaluationDataset::load($dataset), evaluationModel()))
        ->toThrow(EvaluationException::class, 'different dataset');
});

test('the production bundle cannot be used as an evaluation model, and an evaluation model cannot be installed', function () {
    $store = KnnModelStore::fromConfig();

    expect(fn () => $store->loadEvaluationBundle(KnnFixtures::bundle()))
        ->toThrow(fn (KnnUnavailableException $e) => expect($e->reason)->toBe(KnnUnavailableException::WRONG_PURPOSE))
        ->and(fn () => $store->install(EVALUATION_FIXTURE.'/model'))
        ->toThrow(fn (KnnUnavailableException $e) => expect($e->reason)->toBe(KnnUnavailableException::WRONG_PURPOSE))
        ->and($store->pointer())->toBeNull();

    $this->artisan('dineai:knn:install', ['bundle' => EVALUATION_FIXTURE.'/model'])->assertFailed();
});

test('a tampered dataset or evaluation model is refused', function () {
    $dataset = copyEvaluationDataset($this->root);
    file_put_contents($dataset.'/events.csv', "\n", FILE_APPEND);
    expect(fn () => EvaluationDataset::load($dataset))->toThrow(EvaluationException::class, 'SHA-256');

    File::copyDirectory(EVALUATION_FIXTURE.'/model', $this->root.'/model');
    file_put_contents($this->root.'/model/model.json', ' ', FILE_APPEND);
    expect(fn () => KnnModelStore::fromConfig()->loadEvaluationBundle($this->root.'/model'))->toThrow(KnnUnavailableException::class);
});

test('a dataset exported with another pseudonym key is refused', function () {
    config(['dineai.knn.pseudonym_key' => str_repeat('another-key-', 4)]);
    app()->forgetInstance(Pseudonymizer::class);

    expect(fn () => app(RecommendationEvaluator::class)->evaluate(EvaluationDataset::load(EVALUATION_FIXTURE.'/dataset')))
        ->toThrow(EvaluationException::class, 'DINEAI_KNN_PSEUDONYM_KEY');
});

// ------------------------------------------------------------------ point-in-time ranking

test('ranking as of a past time ignores engagement, favorites and reviews that came later', function () {
    $cut = CarbonImmutable::parse('2026-05-01 00:00:00');
    $early = Restaurant::factory()->create(['name' => 'Alpha Early']);
    $late = Restaurant::factory()->create(['name' => 'Zeta Late']);
    foreach ([$early, $late] as $restaurant) {
        MenuItem::factory()->for($restaurant)->create(['is_available' => true, 'price' => 100]);
    }
    $viewer = User::factory()->create();
    CustomerInteraction::factory()->create(['user_id' => $viewer->id, 'restaurant_id' => $early->id, 'type' => InteractionType::RestaurantView, 'created_at' => $cut->subDays(2)]);
    CustomerInteraction::factory()->count(5)->create(['user_id' => $viewer->id, 'restaurant_id' => $late->id, 'type' => InteractionType::RestaurantView, 'created_at' => $cut->addDay()]);
    $late->favoritedBy()->attach($viewer->id, ['created_at' => $cut->addDay(), 'updated_at' => $cut->addDay()]);

    $customer = User::factory()->create();
    $order = function () use ($customer) {
        $profile = app(PreferenceRetriever::class)->forCustomer($customer);

        return app(RecommendationEngine::class)->recommend($profile)->pluck('restaurant.name')->all();
    };

    $this->travelTo($cut->addDays(3));
    $clock = app(RecommendationClock::class);

    expect($order())->toBe(['Zeta Late', 'Alpha Early'])
        ->and($clock->travel($cut, $order))->toBe(['Alpha Early', 'Zeta Late'])
        ->and($clock->isTravelling())->toBeFalse()
        ->and($order())->toBe(['Zeta Late', 'Alpha Early']);
});
