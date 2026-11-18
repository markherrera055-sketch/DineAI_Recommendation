<?php

/**
 * Child process for IntentModelPerformanceTest: boots the application, then analyzes the
 * given cases repeatedly, re-reading the active release before every message (like a new
 * web request) while the parent test switches releases. Prints one JSON line.
 *
 *   php tests/Support/intent-model-worker.php <cases.json> <iterations>
 *
 * Environment: DINEAI_MODEL_PATH (the store), plus APP_ENV/CACHE_STORE/DB_* set by the test.
 */

use App\Services\IntentModel\IntentModel;
use App\Services\IntentModel\ModelStore;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$cases = json_decode((string) file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
$iterations = (int) ($argv[2] ?? 1);

$errors = [];
$releases = [];
$durations = [];
for ($i = 0; $i < $iterations; $i++) {
    foreach ($cases as $index => $case) {
        try {
            ModelStore::flushLoaded();
            $started = hrtime(true);
            $model = app(ModelStore::class)->active();
            $result = $model->analyze($case['text']);
            $durations[] = (hrtime(true) - $started) / 1e6;
            $releases[$model->release] = true;
            $differences = IntentModel::differences($case['expected'], $result, 1e-12);
            if ($differences !== []) {
                $errors[] = ['case' => $index, 'fields' => $differences];
            }
        } catch (Throwable $error) {
            $errors[] = ['case' => $index, 'error' => $error::class.': '.$error->getMessage()];
        }
    }
}

sort($durations);
echo json_encode([
    'analyses' => count($durations),
    'error_count' => count($errors),
    'errors' => array_slice($errors, 0, 5),
    'releases' => array_keys($releases),
    'median_ms' => $durations[intdiv(count($durations), 2)] ?? null,
    'peak_mb' => round(memory_get_peak_usage(true) / 1048576, 1),
]), "\n";
