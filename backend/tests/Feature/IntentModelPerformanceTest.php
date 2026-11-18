<?php

use App\Services\IntentModel\ModelStore;
use Illuminate\Process\Pool;
use Illuminate\Support\Facades\Process;
use Tests\Support\IntentModelFixtures;

/*
 * Memory, latency and concurrency of the PHP inference.
 *
 * Concurrency uses separate PHP processes (as PHP-FPM / LiteSpeed workers are) reading the
 * same store while releases are switched underneath them: every answer must still equal
 * Python's, and no request may see a half-written release.
 */

beforeEach(function () {
    $this->bundle = IntentModelFixtures::requireBundle();
    $this->root = IntentModelFixtures::tempDir('perf');
    ModelStore::flushLoaded();
    $this->store = new ModelStore($this->root, app('cache')->store('array'), null, 3600, public_path());
});

// isset: without an exported bundle, beforeEach skips the test before $this->root is set.
afterEach(fn () => isset($this->root) && IntentModelFixtures::removeDir($this->root));

/**
 * @return list<array<string, mixed>> self-test cases (Python's outputs), all languages and edge cases
 */
function selfTestCases(string $bundle, int $limit): array
{
    $cases = json_decode((string) file_get_contents($bundle.'/selftest.json'), true)['cases'];

    return array_slice($cases, 0, $limit);
}

test('memory stays small: weights are read from disk, not loaded into memory', function () {
    $this->store->install($this->bundle);
    ModelStore::flushLoaded();
    $cases = selfTestCases($this->bundle, 400);

    gc_collect_cycles();
    $before = memory_get_usage();
    $model = $this->store->active();
    $loaded = memory_get_usage() - $before;
    foreach ($cases as $case) {
        $model->analyze($case['text']);
    }
    $afterAnalyses = memory_get_usage() - $before;

    // The 10.9 MB weights file is never read whole; vocabulary + row cache stay well under it.
    expect($loaded / 1048576)->toBeLessThan(8.0)
        ->and($afterAnalyses / 1048576)->toBeLessThan(16.0);

    fwrite(STDERR, sprintf("\n[memory] model loaded: %.1f MB, after %d analyses: %.1f MB, process peak: %.1f MB\n",
        $loaded / 1048576, count($cases), $afterAnalyses / 1048576, memory_get_peak_usage(true) / 1048576));
});

test('analysis is fast enough for a chat request', function () {
    $this->store->install($this->bundle);
    ModelStore::flushLoaded();
    $cases = selfTestCases($this->bundle, 833);

    $started = hrtime(true);
    $model = $this->store->active(); // first request: full SHA-256 verification + load
    $coldMs = (hrtime(true) - $started) / 1e6;

    ModelStore::flushLoaded();
    $started = hrtime(true);
    $model = $this->store->active(); // later requests: verification cached until a file changes
    $warmLoadMs = (hrtime(true) - $started) / 1e6;

    $durations = [];
    foreach ($cases as $case) {
        $started = hrtime(true);
        $model->analyze($case['text']);
        $durations[] = (hrtime(true) - $started) / 1e6;
    }
    sort($durations);
    $median = $durations[intdiv(count($durations), 2)];
    $p95 = $durations[(int) floor(count($durations) * 0.95)];

    expect($median)->toBeLessThan(15.0)->and($p95)->toBeLessThan(40.0)
        ->and($warmLoadMs)->toBeLessThan(150.0)->and($coldMs)->toBeLessThan(1000.0);

    fwrite(STDERR, sprintf("\n[latency] %d messages: median %.2f ms, p95 %.2f ms, max %.2f ms; load: first %.0f ms (with SHA-256), later %.1f ms\n",
        count($durations), $median, $p95, end($durations), $coldMs, $warmLoadMs));
});

test('concurrent processes get Python-identical answers while releases are switched atomically', function () {
    $first = $this->store->install($this->bundle)['release'];
    $secondBundle = IntentModelFixtures::secondRelease();
    $second = $this->store->install($secondBundle)['release'];

    $casesFile = $this->root.'/worker-cases.json';
    file_put_contents($casesFile, json_encode(selfTestCases($this->bundle, 60)));
    $workers = 8;

    $pool = Process::pool(function (Pool $pool) use ($workers, $casesFile) {
        for ($i = 0; $i < $workers; $i++) {
            $pool->as("worker-{$i}")
                ->path(base_path())
                ->timeout(300)
                ->env([
                    'APP_ENV' => 'testing',
                    'CACHE_STORE' => 'array',
                    'SESSION_DRIVER' => 'array',
                    'DB_CONNECTION' => 'sqlite',
                    'DB_DATABASE' => ':memory:',
                    'LOG_CHANNEL' => 'null',
                    'DINEAI_AI_ENABLED' => 'true',
                    'DINEAI_AI_DRIVER' => 'local',
                    'DINEAI_MODEL_PATH' => $this->root,
                ])
                ->command([PHP_BINARY, 'tests/Support/intent-model-worker.php', $casesFile, '4']);
        }
    })->start();

    // Switch the active release back and forth while the workers run.
    $switches = 0;
    while ($pool->running()->isNotEmpty()) {
        $this->store->activate($switches % 2 === 0 ? $first : $second);
        $switches++;
    }
    $results = $pool->wait();

    $analyses = 0;
    $seen = [];
    foreach ($results as $name => $result) {
        expect($result->successful())->toBeTrue("{$name} failed: ".$result->errorOutput());
        $report = json_decode(trim($result->output()), true);
        expect($report['error_count'])->toBe(0, "{$name}: ".json_encode($report['errors']));
        $analyses += $report['analyses'];
        $seen = [...$seen, ...$report['releases']];
        $peaks[] = $report['peak_mb'];
        $medians[] = $report['median_ms'];
    }

    expect($analyses)->toBe($workers * 4 * 60)
        ->and($switches)->toBeGreaterThan(1)
        ->and(array_unique($seen))->toEqualCanonicalizing([$first, $second]);

    fwrite(STDERR, sprintf("\n[concurrency] %d processes, %d analyses, %d release switches, 0 errors; per-process peak memory %.1f–%.1f MB; median per-request load+analysis %.1f–%.1f ms\n",
        $workers, $analyses, $switches, min($peaks), max($peaks), min($medians), max($medians)));
    IntentModelFixtures::removeDir($secondBundle);
});
