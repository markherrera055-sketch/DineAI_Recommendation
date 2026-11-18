<?php

use App\Services\IntentModel\ModelStore;
use App\Services\IntentModel\ModelUnavailableException;
use Tests\Support\IntentModelFixtures;

/*
 * Versioned releases, SHA-256 verification, atomic activation and refusal of missing,
 * damaged, tampered or incompatible model files. Every test uses its own temporary store.
 */

function storeAt(string $root, ?string $pinned = null): ModelStore
{
    ModelStore::flushLoaded();

    return new ModelStore($root, app('cache')->store('array'), $pinned, 3600, public_path());
}

function expectRefusal(callable $action, string $reason): void
{
    try {
        $action();
    } catch (ModelUnavailableException $error) {
        expect($error->reason)->toBe($reason);

        return;
    }
    test()->fail("Expected the model to be refused ({$reason}).");
}

beforeEach(function () {
    $this->bundle = IntentModelFixtures::requireBundle();
    $this->root = IntentModelFixtures::tempDir();
    $this->store = storeAt($this->root);
});

// isset: without an exported bundle, beforeEach skips the test before $this->root is set.
afterEach(fn () => isset($this->root) && IntentModelFixtures::removeDir($this->root));

test('a bundle is verified, installed as an immutable versioned release and activated', function () {
    $manifestSha = hash_file('sha256', $this->bundle.'/manifest.json');
    $result = $this->store->install($this->bundle);
    $manifest = json_decode(file_get_contents($this->bundle.'/manifest.json'), true);

    expect($result['release'])->toBe($manifest['version'].'--'.substr($manifestSha, 0, 12))
        ->and($result['reused'])->toBeFalse()
        ->and($result['activated'])->toBeTrue()
        ->and($result['selftest']['cases'])->toBe($manifest['selftest_cases'])
        ->and($result['selftest']['failed'])->toBe(0);

    $dir = $this->root.'/releases/'.$result['release'];
    $pointer = json_decode(file_get_contents($this->root.'/current.json'), true);
    $install = json_decode(file_get_contents($dir.'/install.json'), true);
    expect($pointer['release'])->toBe($result['release'])
        ->and($pointer['manifest_sha256'])->toBe($manifestSha)
        ->and($pointer['install_sha256'])->toBe(hash_file('sha256', $dir.'/install.json'))
        ->and($install['compiled']['vocab.php']['sha256'])->toBe(hash_file('sha256', $dir.'/vocab.php'))
        ->and(glob($this->root.'/.staging/*'))->toBe([]);
    foreach ($manifest['files'] as $name => $info) {
        expect(hash_file('sha256', $dir.'/'.$name))->toBe($info['sha256']);
    }

    $model = $this->store->active();
    expect($model->release)->toBe($result['release'])
        ->and($model->version())->toBe($manifest['version'])
        ->and($model->analyze('Recommend affordable chicken meals in Gloria')['intent'])->toBe('location_based_recommendation');

    // The source joblib's fingerprint travels with the release.
    expect($model->manifest['source']['sha256'])->toMatch('/^[0-9a-f]{64}$/')
        ->and(str_starts_with($model->manifest['source']['sha256'], substr($manifest['version'], strlen('intent-'))))->toBeTrue();
});

test('the compiled vocabulary used with OPcache is identical to vocab.json', function () {
    $release = $this->store->install($this->bundle)['release'];
    $dir = $this->root.'/releases/'.$release;

    $compiled = include $dir.'/vocab.php';
    $json = json_decode(file_get_contents($dir.'/vocab.json'), true);

    expect($compiled)->toBe($json)
        ->and(count($compiled['word']))->toBe(10057)
        ->and(count($compiled['char']))->toBe(11162);
});

test('installing the same bundle again reuses the verified release', function () {
    $first = $this->store->install($this->bundle);
    $second = $this->store->install($this->bundle);

    expect($second['release'])->toBe($first['release'])->and($second['reused'])->toBeTrue()
        ->and(glob($this->root.'/releases/*'))->toHaveCount(1);
});

test('a bundle file that does not match the manifest SHA-256 is refused and nothing is activated', function () {
    $bundle = IntentModelFixtures::copyBundle();
    IntentModelFixtures::corrupt($bundle.'/weights.bin');

    expectRefusal(fn () => $this->store->install($bundle), ModelUnavailableException::CHECKSUM_MISMATCH);
    expect(file_exists($this->root.'/current.json'))->toBeFalse()
        ->and(glob($this->root.'/releases/*') ?: [])->toBe([]);
    IntentModelFixtures::removeDir($bundle);
});

test('missing, malformed and incompatible bundles are refused', function () {
    $missing = IntentModelFixtures::copyBundle();
    unlink($missing.'/nlp.json');
    expectRefusal(fn () => $this->store->install($missing), ModelUnavailableException::FILE_MISSING);

    $noManifest = IntentModelFixtures::copyBundle();
    unlink($noManifest.'/manifest.json');
    expectRefusal(fn () => $this->store->install($noManifest), ModelUnavailableException::FILE_MISSING);

    $future = IntentModelFixtures::copyBundle();
    IntentModelFixtures::rewriteManifest($future, fn (array $m) => ['format_version' => 2] + $m);
    expectRefusal(fn () => $this->store->install($future), ModelUnavailableException::INCOMPATIBLE);

    $foreign = IntentModelFixtures::copyBundle();
    IntentModelFixtures::rewriteManifest($foreign, fn (array $m) => ['format' => 'something-else'] + $m);
    expectRefusal(fn () => $this->store->install($foreign), ModelUnavailableException::MANIFEST_INVALID);

    $badModel = IntentModelFixtures::copyBundle();
    file_put_contents($badModel.'/model.json', '{"classes": "not a model"');
    IntentModelFixtures::rewriteManifest($badModel);
    expectRefusal(fn () => $this->store->install($badModel), ModelUnavailableException::INVALID_DATA);

    expect(file_exists($this->root.'/current.json'))->toBeFalse();
    foreach ([$missing, $noManifest, $future, $foreign, $badModel] as $dir) {
        IntentModelFixtures::removeDir($dir);
    }
});

test('a self-consistent bundle whose predictions differ from Python is refused by the self-test', function () {
    $active = $this->store->install($this->bundle)['release'];

    $wrong = IntentModelFixtures::copyBundle();
    $model = json_decode(file_get_contents($wrong.'/model.json'), true);
    $model['confidence_threshold'] = 0.9;
    file_put_contents($wrong.'/model.json', json_encode($model));
    IntentModelFixtures::rewriteManifest($wrong, fn (array $m) => ['created_at' => '1999-01-01T00:00:00Z'] + $m);

    expectRefusal(fn () => $this->store->install($wrong), ModelUnavailableException::SELFTEST_FAILED);
    expect(storeAt($this->root)->active()->release)->toBe($active);
    IntentModelFixtures::removeDir($wrong);
});

test('a pinned manifest SHA-256 only allows that exact release', function () {
    expectRefusal(fn () => storeAt($this->root, str_repeat('0', 64))->install($this->bundle), ModelUnavailableException::PINNED_MISMATCH);

    $this->store->install($this->bundle);
    expectRefusal(fn () => storeAt($this->root, str_repeat('a', 64))->active(), ModelUnavailableException::PINNED_MISMATCH);
    expect(storeAt($this->root, hash_file('sha256', $this->bundle.'/manifest.json'))->active())->not->toBeNull();
});

test('damage to the active release is detected at runtime and refuses predictions', function (string $file, string $reason) {
    $release = $this->store->install($this->bundle)['release'];
    $this->store->active();
    $path = $this->root.'/releases/'.$release.'/'.$file;

    if ($reason === ModelUnavailableException::FILE_MISSING) {
        unlink($path);
    } else {
        IntentModelFixtures::corrupt($path, min(4096, filesize($path) - 10));
    }

    expectRefusal(fn () => storeAt($this->root)->active(), $reason);
})->with([
    'weights changed' => ['weights.bin', ModelUnavailableException::CHECKSUM_MISMATCH],
    'vocabulary changed' => ['vocab.json', ModelUnavailableException::CHECKSUM_MISMATCH],
    'compiled vocabulary changed' => ['vocab.php', ModelUnavailableException::CHECKSUM_MISMATCH],
    'manifest changed' => ['manifest.json', ModelUnavailableException::CHECKSUM_MISMATCH],
    'install record changed' => ['install.json', ModelUnavailableException::CHECKSUM_MISMATCH],
    'weights missing' => ['weights.bin', ModelUnavailableException::FILE_MISSING],
    'word lists missing' => ['nlp.json', ModelUnavailableException::FILE_MISSING],
]);

test('a missing or malformed active-release pointer refuses predictions', function () {
    expectRefusal(fn () => $this->store->active(), ModelUnavailableException::NOT_INSTALLED);

    $this->store->install($this->bundle);
    file_put_contents($this->root.'/current.json', '{"release": "../../etc", "manifest_sha256": "x"}');
    expectRefusal(fn () => storeAt($this->root)->active(), ModelUnavailableException::POINTER_INVALID);

    file_put_contents($this->root.'/current.json', json_encode(['release' => 'intent-000000000000--000000000000', 'manifest_sha256' => str_repeat('0', 64)]));
    expectRefusal(fn () => storeAt($this->root)->active(), ModelUnavailableException::RELEASE_MISSING);
});

test('releases can be activated and rolled back, and a damaged release is never activated', function () {
    $first = $this->store->install($this->bundle)['release'];
    $secondBundle = IntentModelFixtures::secondRelease();
    $second = $this->store->install($secondBundle)['release'];

    expect($second)->not->toBe($first)
        ->and(storeAt($this->root)->active()->release)->toBe($second)
        ->and($this->store->pointer()['previous'])->toBe($first);

    $rolledBack = $this->store->rollback();
    expect($rolledBack['release'])->toBe($first)->and(storeAt($this->root)->active()->release)->toBe($first);

    IntentModelFixtures::corrupt($this->root.'/releases/'.$second.'/weights.bin');
    expectRefusal(fn () => $this->store->activate($second), ModelUnavailableException::CHECKSUM_MISMATCH);
    expect(storeAt($this->root)->active()->release)->toBe($first);

    expectRefusal(fn () => $this->store->activate('../outside--000000000000'), ModelUnavailableException::RELEASE_MISSING);
    IntentModelFixtures::removeDir($secondBundle);
});

test('installing without activation keeps the current release', function () {
    $first = $this->store->install($this->bundle)['release'];
    $secondBundle = IntentModelFixtures::secondRelease();
    $second = $this->store->install($secondBundle, activate: false);

    expect($second['activated'])->toBeFalse()->and(storeAt($this->root)->active()->release)->toBe($first);
    IntentModelFixtures::removeDir($secondBundle);
});

test('pruning keeps the active and previous releases', function () {
    $bundles = [];
    $releases = [$this->store->install($this->bundle)['release']];
    foreach (['2001', '2002', '2003'] as $year) {
        $bundle = IntentModelFixtures::copyBundle();
        IntentModelFixtures::rewriteManifest($bundle, fn (array $m) => ['created_at' => "{$year}-01-01T00:00:00Z"] + $m);
        $releases[] = $this->store->install($bundle)['release'];
        $bundles[] = $bundle;
        usleep(1100000); // distinct installed_at seconds
    }
    $this->store->activate($releases[1]); // active: #1, previous: #3

    $removed = $this->store->prune(1);

    $left = array_column($this->store->releases(), 'release');
    expect($left)->toContain($releases[1])->toContain($releases[3])
        ->and($removed)->toContain($releases[0])
        ->and(storeAt($this->root)->active()->release)->toBe($releases[1]);
    foreach ($bundles as $bundle) {
        IntentModelFixtures::removeDir($bundle);
    }
});

test('model files are refused inside a publicly served directory', function () {
    $public = IntentModelFixtures::tempDir('public');
    $store = new ModelStore($public.'/models', app('cache')->store('array'), null, 3600, $public);

    expectRefusal(fn () => $store->install($this->bundle), ModelUnavailableException::INSECURE_LOCATION);
    IntentModelFixtures::removeDir($public);

    expect(config('dineai.intent_model.path'))->toBe(storage_path('app/intent-model'))
        ->and(str_starts_with(str_replace('\\', '/', storage_path('app/intent-model')), str_replace('\\', '/', public_path())))->toBeFalse();
});

test('the artisan commands install, report, verify and refuse', function () {
    config(['dineai.intent_model.path' => $this->root]);

    $this->artisan('dineai:model:install', ['bundle' => $this->bundle])
        ->expectsOutputToContain('0 differences from Python')
        ->assertSuccessful();
    $this->artisan('dineai:model:status', ['--verify' => true])
        ->expectsOutputToContain('Full verification passed')
        ->assertSuccessful();

    $tampered = IntentModelFixtures::copyBundle();
    IntentModelFixtures::corrupt($tampered.'/vocab.json', 100);
    $this->artisan('dineai:model:install', ['bundle' => $tampered])
        ->expectsOutputToContain('Refused (checksum_mismatch)')
        ->assertFailed();
    $this->artisan('dineai:model:activate', ['release' => 'intent-000000000000--000000000000'])->assertFailed();
    IntentModelFixtures::removeDir($tampered);
});
