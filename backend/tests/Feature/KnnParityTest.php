<?php

use App\Services\Recommendations\Collaborative\KnnModel;
use App\Services\Recommendations\Collaborative\Pseudonymizer;
use Tests\Support\IntentModelFixtures;
use Tests\Support\KnnFixtures;

/*
 * PHP inference vs Python's reference (dineai-ml/recommender/knn.py) on the SYNTHETIC
 * fixture: the same neighbours in the same order, the same scored dishes/restaurants and
 * contributor counts, every number within 1e-12. Also checks that PHP's pseudonyms and self
 * tags are the ones Python's training data used.
 */

beforeEach(function () {
    $this->root = IntentModelFixtures::tempDir('knn-parity');
    $store = KnnFixtures::store($this->root);
    KnnFixtures::installActive($store);
    $this->model = $store->active();
});

afterEach(function () {
    IntentModelFixtures::removeDir($this->root);
    KnnFixtures::cleanup();
});

/**
 * @param  list<array<string, mixed>>  $cases
 * @return array{cases: int, neighbors: int, scores: int, max_diff: float}
 */
function knnCompare(KnnModel $model, array $cases): array
{
    $stats = ['cases' => 0, 'neighbors' => 0, 'scores' => 0, 'max_diff' => 0.0];
    foreach ($cases as $number => $case) {
        $actual = $model->recommend($case['profile'], $case['self_tag'])->toArray();
        $expected = $case['expected'];

        expect(array_column($actual['neighbors'], 0))->toBe(array_column($expected['neighbors'], 0), "case {$number}: neighbour rows");
        foreach ($actual['neighbors'] as $i => [, $similarity]) {
            $stats['max_diff'] = max($stats['max_diff'], abs($similarity - $expected['neighbors'][$i][1]));
        }
        foreach (['user', 'item', 'locations'] as $key) {
            $want = $expected[$key];
            expect(array_keys($actual[$key]))->toEqualCanonicalizing(array_map('strval', array_keys($want)), "case {$number}: {$key} keys");
            foreach ($actual[$key] as $name => $value) {
                $stats['max_diff'] = max($stats['max_diff'], abs($value - $want[$name]));
                $stats['scores']++;
            }
        }
        expect($actual['contributors'])->toEqual($expected['contributors'], "case {$number}: contributors");
        $stats['max_diff'] = max($stats['max_diff'], abs($actual['coverage'] - $expected['coverage']));
        $stats['neighbors'] += count($actual['neighbors']);
        $stats['cases']++;
    }

    return $stats;
}

test('PHP matches Python on every self-test and golden case', function () {
    $selftest = json_decode(file_get_contents(KnnFixtures::bundle().'/selftest.json'), true)['cases'];
    $golden = KnnFixtures::golden()['cases'];

    $stats = knnCompare($this->model, [...$selftest, ...$golden]);

    expect($stats['cases'])->toBe(count($selftest) + count($golden))
        ->and($stats['neighbors'])->toBeGreaterThan(500)
        ->and($stats['scores'])->toBeGreaterThan(5000)
        ->and($stats['max_diff'])->toBeLessThanOrEqual(KnnModel::TOLERANCE);

    fwrite(STDERR, sprintf("\n  KNN parity: %d cases, %d neighbours, %d scores, max |PHP - Python| = %.3e\n",
        $stats['cases'], $stats['neighbors'], $stats['scores'], $stats['max_diff']));
});

test('PHP pseudonyms and self tags are the ones the synthetic training data used', function () {
    $pseudonyms = Pseudonymizer::fromConfig();
    $model = json_decode(file_get_contents(KnnFixtures::bundle().'/model.json'), true);
    $manifest = KnnFixtures::manifest();

    expect($pseudonyms->keyId())->toBe($manifest['dataset']['pseudonym_key_id'])
        ->and($this->model->pseudonymKeyId())->toBe($pseudonyms->keyId());

    // The synthetic customers have ids 1..N; every model row is one of them.
    $tags = array_map(fn (int $id) => $pseudonyms->selfTag($id), range(1, $manifest['dataset']['customers']));
    expect(array_diff($model['self_tags'], $tags))->toBe([]);
});

test('the caller\'s own row is never one of their neighbours', function () {
    $selftest = json_decode(file_get_contents(KnnFixtures::bundle().'/selftest.json'), true)['cases'];
    $model = json_decode(file_get_contents(KnnFixtures::bundle().'/model.json'), true);

    $checked = 0;
    foreach ($selftest as $case) {
        if ($case['self_tag'] === null) {
            continue;
        }
        $own = array_search($case['self_tag'], $model['self_tags'], true);
        $rows = array_column($this->model->recommend($case['profile'], $case['self_tag'])->neighbors, 0);
        if ($own !== false) {
            expect($rows)->not->toContain($own);
            $checked++;
        }
    }
    expect($checked)->toBeGreaterThan(10);
});

test('inference is deterministic and ties are broken by row', function () {
    $case = json_decode(file_get_contents(KnnFixtures::bundle().'/selftest.json'), true)['cases'][0];

    expect($this->model->recommend($case['profile'], $case['self_tag']))
        ->toEqual($this->model->recommend($case['profile'], $case['self_tag']));

    $neighbors = $this->model->neighbors([0 => 1.0], null);
    $keys = array_map(fn (array $n) => [-KnnModel::tieKey($n[1]), $n[0]], $neighbors);
    $sorted = $keys;
    sort($sorted);
    expect($keys)->toBe($sorted);
});

test('profiles with nothing the model knows give no scores', function (array $profile) {
    $result = $this->model->recommend($profile);

    expect($result->isEmpty())->toBeTrue()->and($result->neighbors)->toBe([]);
})->with([
    'empty' => [[]],
    'unknown dish' => [['menu_item' => ['999999' => 4.0]]],
    'area only' => [['municipality' => ['gloria' => 3.0]]],
    'zero and negative scores' => [['restaurant' => ['1' => 0.0, '2' => -1.0]]],
]);
