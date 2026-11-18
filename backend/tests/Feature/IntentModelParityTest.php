<?php

use App\Services\IntentModel\IntentModel;
use App\Services\IntentModel\ModelStore;
use App\Services\IntentModel\PythonText;
use Tests\Support\IntentModelFixtures;

/*
 * The PHP inference must reproduce the Python model (dineai-ml/service/analyzer.py) for
 * every message Python was asked about at export time: the full dataset (English, Tagalog
 * and Taglish), the benchmark, and edge cases (emoji, other scripts, Unicode tricks,
 * out-of-domain and unknown inputs). Compared fields: intent, rounded confidence,
 * acceptance, the three alternatives, language, entities, follow-up signals, and all 21
 * calibrated probabilities (|Δ| ≤ 1e-12).
 */

const PARITY_TOLERANCE = 1e-12;

function parityModel(): IntentModel
{
    static $model = null;
    if ($model === null) {
        $root = IntentModelFixtures::tempDir('parity');
        register_shutdown_function(fn () => IntentModelFixtures::removeDir($root));
        $store = new ModelStore($root, app('cache')->store('array'));
        $store->install(IntentModelFixtures::requireBundle());
        $model = $store->active();
    }

    return $model;
}

/**
 * @return array{count: int, mismatches: list<array{text: string, fields: list<string>}>, max_diff: float}
 */
function compareWithPython(callable $include): array
{
    $model = parityModel();
    $count = 0;
    $mismatches = [];
    $maxDiff = 0.0;
    foreach (IntentModelFixtures::goldenRecords() as $record) {
        if (! $include($record)) {
            continue;
        }
        $count++;
        $actual = $model->analyze($record['text']);
        foreach ($record['expected']['probabilities'] as $i => $probability) {
            $maxDiff = max($maxDiff, abs($probability - $actual['probabilities'][$i]));
        }
        $fields = IntentModel::differences($record['expected'], $actual, PARITY_TOLERANCE);
        if ($fields !== [] && count($mismatches) < 10) {
            $mismatches[] = ['text' => $record['text'], 'fields' => $fields];
        }
    }

    return ['count' => $count, 'mismatches' => $mismatches, 'max_diff' => $maxDiff];
}

beforeEach(fn () => IntentModelFixtures::requireBundle());

test('PHP matches Python on every dataset message by language', function (string $language, int $expectedCount) {
    $result = compareWithPython(fn (array $r) => $r['group'] === 'dataset' && $r['dataset_language'] === $language);

    expect($result['count'])->toBe($expectedCount)
        ->and($result['mismatches'])->toBe([])
        ->and($result['max_diff'])->toBeLessThanOrEqual(PARITY_TOLERANCE);
})->with([
    'English' => ['English', 7904],
    'Filipino (Tagalog)' => ['Tagalog', 8956],
    'mixed (Taglish)' => ['Taglish', 2909],
]);

test('PHP matches Python on the benchmark and on edge-case, unknown and out-of-domain inputs', function (string $group, int $expectedCount) {
    $result = compareWithPython(fn (array $r) => $r['group'] === $group);

    expect($result['count'])->toBe($expectedCount)
        ->and($result['mismatches'])->toBe([])
        ->and($result['max_diff'])->toBeLessThanOrEqual(PARITY_TOLERANCE);
})->with([
    // 230 benchmark messages; 10 also appear in the dataset and are compared there.
    'benchmark' => ['benchmark', 220],
    'edge cases' => ['edge', 109],
]);

test('representative Filipino, English and mixed messages get the trained model\'s answers', function (string $message, string $intent, float $confidence, bool $accepted, string $language) {
    $result = parityModel()->analyze($message);

    expect($result['intent'])->toBe($intent)
        ->and($result['confidence'])->toBe($confidence)
        ->and($result['accepted'])->toBe($accepted)
        ->and($result['language'])->toBe($language);
})->with([
    'English search' => ['Recommend affordable chicken meals in Gloria', 'location_based_recommendation', 0.9432, true, 'English'],
    'Filipino craving' => ['nagke-crave ako ng samgyup', 'food_category', 0.7371, true, 'Tagalog'],
    'Filipino price question' => ['magkano ang sisig sa Pinamalayan?', 'price_inquiry', 0.557, true, 'Tagalog'],
    'Taglish question' => ['pwede ba mag-dine in for the family', 'restaurant_information', 0.9124, true, 'Taglish'],
    'Filipino below threshold' => ['Gusto ko ng seafood under 300 sa Bongabong', 'location_based_recommendation', 0.4856, false, 'Tagalog'],
    'out-of-domain gibberish' => ['asdfghjkl', 'fallback', 0.9473, true, 'English'],
    'out-of-domain question' => ["What's the weather in Tokyo?", 'fallback', 0.9687, true, 'English'],
]);

test('unknown inputs are not accepted, exactly as in Python', function () {
    $unknown = [];
    foreach (IntentModelFixtures::goldenRecords() as $record) {
        if ($record['group'] === 'edge' && ! $record['expected']['accepted']) {
            $unknown[] = $record;
        }
    }

    expect($unknown)->toHaveCount(40);
    foreach ($unknown as $record) {
        $result = parityModel()->analyze($record['text']);
        expect($result['accepted'])->toBeFalse()
            ->and($result['intent'])->toBe($record['expected']['intent'])
            ->and($result['confidence'])->toBe((float) $record['expected']['confidence']);
    }

    foreach (['', '🍕🍕🍕', 'Ελληνικό φαγητό', 'طعام حلال', "zero\u{200B}width"] as $message) {
        expect(parityModel()->analyze($message)['accepted'])->toBeFalse();
    }
});

test('probabilities are calibrated, confidence and alternatives come from them, and acceptance uses the 0.55 threshold', function () {
    $model = parityModel();
    $threshold = $model->classifier()->threshold();
    expect($threshold)->toBe(0.55);

    foreach (['Recommend affordable chicken meals in Gloria', 'nagke-crave ako ng samgyup', 'asdfghjkl', '', 'a b c d e f g', 'allergic ako sa shrimp'] as $message) {
        $result = $model->analyze($message);
        $probabilities = $result['probabilities'];
        arsort($probabilities);
        $order = array_keys($probabilities);
        $classes = $model->classifier()->classes();

        expect(array_sum($result['probabilities']))->toEqualWithDelta(1.0, 1e-12)
            ->and(min($result['probabilities']))->toBeGreaterThan(0.0)
            ->and(max($result['probabilities']))->toBeLessThanOrEqual(1.0)
            ->and($result['intent'])->toBe($classes[$order[0]])
            ->and($result['confidence'])->toBe(PythonText::round($probabilities[$order[0]], 4))
            ->and($result['accepted'])->toBe($probabilities[$order[0]] >= $threshold)
            ->and(array_column($result['alternatives'], 'intent'))->toBe([$classes[$order[1]], $classes[$order[2]], $classes[$order[3]]])
            ->and(array_column($result['alternatives'], 'confidence'))->toBe([
                PythonText::round($probabilities[$order[1]], 4),
                PythonText::round($probabilities[$order[2]], 4),
                PythonText::round($probabilities[$order[3]], 4),
            ]);
    }

    // The two messages closest to the threshold, on either side (Python: 0.55106 and 0.54465).
    expect(max($model->analyze('a b c d e f g')['probabilities']))->toEqualWithDelta(0.5510556330164014, PARITY_TOLERANCE)
        ->and($model->analyze('a b c d e f g')['accepted'])->toBeTrue()
        ->and(max($model->analyze('allergic ako sa shrimp')['probabilities']))->toEqualWithDelta(0.5446450261180028, PARITY_TOLERANCE)
        ->and($model->analyze('allergic ako sa shrimp')['accepted'])->toBeFalse();
});

test('Python number formatting and Unicode rules are reproduced, not PHP\'s', function () {
    // PHP 8.3's round() disagrees with Python on ties; Python rounds the exact binary value.
    expect(PythonText::round(0.00015, 4))->toBe(0.0001)
        ->and(PythonText::round(0.12345, 4))->toBe(0.1235)
        ->and(PythonText::round(0.4951, 4))->toBe(0.4951)
        ->and(array_map(PythonText::formatG(...), [150.0, 99.5, 12345.67, 99999.99, 1000000.0, 0.0001, 0.00001, 20.0]))
        ->toBe(['150', '99.5', '12345.7', '100000', '1e+06', '0.0001', '1e-05', '20']);

    // \w follows Python 3.13 (Unicode 15.1) even where the server's PCRE tables are older:
    // U+31350 (CJK Extension H, Unicode 15.0) is a word character in Python.
    $nlp = json_decode((string) file_get_contents(IntentModelFixtures::requireBundle().'/nlp.json'), true);
    $python = new PythonText($nlp['unicode']['word'], $nlp['unicode']['decimal']);
    expect(preg_match($python->regex('^\w+$'), "\u{31350}\u{31351}"))->toBe(1)
        ->and(preg_match($python->regex('\b'), '  '))->toBe(0)
        ->and(PythonText::split("a\u{1C}b\u{A0}c\u{200B}d"))->toBe(['a', 'b', "c\u{200B}d"])
        ->and($python->toFloat('١٥٠'))->toBe(150.0);
});
