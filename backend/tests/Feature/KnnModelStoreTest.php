<?php

use App\Services\Recommendations\Collaborative\KnnModelStore;
use App\Services\Recommendations\Collaborative\KnnUnavailableException;
use Tests\Support\IntentModelFixtures;
use Tests\Support\KnnFixtures;

/*
 * KNN model installation, the mandatory manual review, activation, rollback and refusal of
 * tampered, synthetic, gate-failed, unreviewed, incompatible or misplaced bundles. Uses the SYNTHETIC fixture bundle and a
 * throwaway store per test; the chatbot's intent-model store is never touched.
 */

function knnRefusal(callable $action, string $reason): void
{
    try {
        $action();
    } catch (KnnUnavailableException $error) {
        expect($error->reason)->toBe($reason);

        return;
    }
    test()->fail("Expected the KNN model to be refused ({$reason}).");
}

beforeEach(function () {
    $this->root = IntentModelFixtures::tempDir('knn-store');
    $this->store = KnnFixtures::store($this->root);
});

afterEach(function () {
    IntentModelFixtures::removeDir($this->root);
    KnnFixtures::cleanup();
});

function knnBundleCopy(): string
{
    return KnnFixtures::copyBundle();
}

test('a bundle is verified, self-tested, installed as an immutable release and activated after review', function () {
    $manifest = KnnFixtures::manifest();
    $manifestSha = hash_file('sha256', KnnFixtures::bundle().'/manifest.json');

    $result = $this->store->install(KnnFixtures::bundle());

    expect($result['release'])->toBe($manifest['version'].'--'.substr($manifestSha, 0, 12))
        ->and($result['reused'])->toBeFalse()
        ->and($result['reviewed'])->toBeFalse()
        ->and($result['selftest']['cases'])->toBe($manifest['selftest_cases'])
        ->and($result['selftest']['failed'])->toBe(0);

    KnnFixtures::approve($this->store, $result['release']);
    $this->store->activate($result['release']);

    $dir = $this->root.'/releases/'.$result['release'];
    $pointer = json_decode(file_get_contents($this->root.'/current.json'), true);
    expect($pointer['release'])->toBe($result['release'])
        ->and($pointer['manifest_sha256'])->toBe($manifestSha)
        ->and($pointer['install_sha256'])->toBe(hash_file('sha256', $dir.'/install.json'))
        ->and(glob($this->root.'/.staging/*'))->toBe([]);
    foreach ($manifest['files'] as $name => $info) {
        expect(hash_file('sha256', $dir.'/'.$name))->toBe($info['sha256']);
    }

    $model = $this->store->active();
    expect($model->release)->toBe($result['release'])
        ->and($model->rowCount())->toBe($manifest['model']['rows'])
        ->and($model->pseudonymKeyId())->toBe($manifest['dataset']['pseudonym_key_id']);
});

test('installing the same bundle again re-verifies and reuses the release', function () {
    $first = $this->store->install(KnnFixtures::bundle());
    $again = $this->store->install(KnnFixtures::bundle());

    expect($again['release'])->toBe($first['release'])->and($again['reused'])->toBeTrue();
});

test('installing a new release never changes the active one', function () {
    $first = KnnFixtures::installActive($this->store);

    $result = $this->store->install(KnnFixtures::secondRelease());

    expect($result['reviewed'])->toBeFalse()
        ->and($result['release'])->not->toBe($first)
        ->and($this->store->active()->release)->toBe($first);
});

test('passing the training gate is not approval: an unreviewed release is never activated', function () {
    $release = $this->store->install(KnnFixtures::bundle())['release'];

    expect(is_file($this->root.'/current.json'))->toBeFalse();
    knnRefusal(fn () => $this->store->active(), KnnUnavailableException::NOT_INSTALLED);
    knnRefusal(fn () => $this->store->activate($release), KnnUnavailableException::REVIEW_REQUIRED);
    expect(is_file($this->root.'/current.json'))->toBeFalse()
        ->and($this->store->review($release))->toBeNull()
        ->and($this->store->releases()[0]['reviewed_by'])->toBeNull();
});

test('the runtime never serves an unreviewed release, even when current.json points at it', function () {
    $reviewed = KnnFixtures::installActive($this->store);
    $pointer = json_decode(file_get_contents($this->root.'/current.json'), true);

    // A hand-written pointer to a release that was installed but never reviewed.
    $unreviewed = $this->store->install(KnnFixtures::secondRelease())['release'];
    $dir = $this->root.'/releases/'.$unreviewed;
    file_put_contents($this->root.'/current.json', json_encode([
        'release' => $unreviewed,
        'manifest_sha256' => hash_file('sha256', $dir.'/manifest.json'),
        'install_sha256' => hash_file('sha256', $dir.'/install.json'),
    ]));
    knnRefusal(fn () => KnnFixtures::store($this->root)->active(), KnnUnavailableException::REVIEW_REQUIRED);

    // A review record copied from another release does not count.
    copy($this->root.'/reviews/'.$reviewed.'.json', $this->root.'/reviews/'.$unreviewed.'.json');
    knnRefusal(fn () => KnnFixtures::store($this->root)->active(), KnnUnavailableException::REVIEW_REQUIRED);

    // Deleting the review of the active release takes it out of service.
    file_put_contents($this->root.'/current.json', json_encode($pointer));
    expect(KnnFixtures::store($this->root)->active()->release)->toBe($reviewed);
    unlink($this->root.'/reviews/'.$reviewed.'.json');
    knnRefusal(fn () => KnnFixtures::store($this->root)->active(), KnnUnavailableException::REVIEW_REQUIRED);
});

test('a review records who approved the release and the evaluation it rests on', function () {
    $release = $this->store->install(KnnFixtures::bundle())['release'];
    $report = KnnFixtures::evaluationReport();

    $review = $this->store->approve($release, '  Test Reviewer ', $report, 'Checked both reports.');

    expect($review['reviewed_by'])->toBe('Test Reviewer')
        ->and($review['notes'])->toBe('Checked both reports.')
        ->and($review['manifest_sha256'])->toBe(hash_file('sha256', $this->root.'/releases/'.$release.'/manifest.json'))
        ->and($review['evaluation_report']['sha256'])->toBe(hash_file('sha256', $report))
        ->and($review['evaluation_report']['dataset_manifest_sha256'])->toBe(KnnFixtures::manifest()['dataset']['manifest_sha256'])
        ->and($review['evaluation_report']['evaluated_groups'])->toBe(['warm/restaurants'])
        ->and($review['evaluation_report']['hybrid_vs_content'])->toBe(['warm/restaurants' => 0.02])
        ->and($this->store->review($release))->toBe($review)
        ->and($this->store->releases()[0]['reviewed_by'])->toBe('Test Reviewer');

    expect($this->store->activate($release)['review']['reviewed_by'])->toBe('Test Reviewer');
});

test('a hybrid that ties content-based can be approved, and previewing a review records nothing', function () {
    $release = $this->store->install(KnnFixtures::bundle())['release'];
    $report = KnnFixtures::evaluationReport(change: fn (array $r) => array_replace_recursive($r, ['results' => ['warm' => ['restaurants' => ['methods' => ['hybrid' => ['ndcg@10' => 0.30]]]]]]));

    expect($this->store->previewReview($release, $report)['hybrid_vs_content'])->toBe(['warm/restaurants' => 0.0])
        ->and($this->store->review($release))->toBeNull()
        ->and($this->store->approve($release, 'Reviewer', $report)['evaluation_report']['hybrid_vs_content'])->toBe(['warm/restaurants' => 0.0]);
});

test('a review is refused without a reviewer or an evaluation that compared content and hybrid on the same dataset', function (callable $attempt) {
    $release = $this->store->install(KnnFixtures::bundle())['release'];

    knnRefusal(fn () => $attempt($this->store, $release), KnnUnavailableException::REVIEW_INVALID);
    expect($this->store->review($release))->toBeNull();
    knnRefusal(fn () => $this->store->activate($release), KnnUnavailableException::REVIEW_REQUIRED);
})->with([
    'blank reviewer' => [fn ($store, $release) => $store->approve($release, '   ', KnnFixtures::evaluationReport())],
    'multi-line reviewer' => [fn ($store, $release) => $store->approve($release, "Name\nOther", KnnFixtures::evaluationReport())],
    'missing report' => [fn ($store, $release) => $store->approve($release, 'Reviewer', sys_get_temp_dir().'/no-such-dineai-report.json')],
    'insufficient data' => [fn ($store, $release) => $store->approve($release, 'Reviewer', KnnFixtures::evaluationReport(change: fn (array $r) => ['status' => 'insufficient_data'] + $r))],
    'hybrid not evaluated' => [fn ($store, $release) => $store->approve($release, 'Reviewer', KnnFixtures::evaluationReport(change: fn (array $r) => ['evaluation_model' => null] + $r))],
    'another dataset' => [fn ($store, $release) => $store->approve($release, 'Reviewer', KnnFixtures::evaluationReport(change: fn (array $r) => array_replace_recursive($r, ['dataset' => ['manifest_sha256' => str_repeat('d', 64)]])))],
    'no evaluated group with enough history' => [fn ($store, $release) => $store->approve($release, 'Reviewer', KnnFixtures::evaluationReport(change: fn (array $r) => array_replace_recursive($r, ['results' => ['warm' => ['restaurants' => ['status' => 'insufficient_data']]]])))],
    'hybrid worse than content-based for customers with history' => [fn ($store, $release) => $store->approve($release, 'Reviewer', KnnFixtures::evaluationReport(change: fn (array $r) => array_replace_recursive($r, ['results' => ['warm' => ['restaurants' => ['methods' => ['hybrid' => ['ndcg@10' => 0.299999]]]]]])))],
    'hybrid worse than content-based for new customers' => [fn ($store, $release) => $store->approve($release, 'Reviewer', KnnFixtures::evaluationReport(change: fn (array $r) => array_replace_recursive($r, ['results' => ['cold_start' => ['dishes' => ['status' => 'evaluated', 'users' => 11, 'methods' => ['content' => ['users' => 11, 'ndcg@10' => 0.4], 'hybrid' => ['users' => 11, 'ndcg@10' => 0.35]]]]]])))],
    'hybrid missing from the evaluated group' => [function ($store, $release) {
        return $store->approve($release, 'Reviewer', KnnFixtures::evaluationReport(change: function (array $r) {
            unset($r['results']['warm']['restaurants']['methods']['hybrid']);

            return $r;
        }));
    }],
]);

test('outside the tests, a review based on a synthetic evaluation report is refused', function () {
    $bundle = knnBundleCopy();
    KnnFixtures::rewriteManifest($bundle, fn (array $m) => array_replace_recursive($m, ['synthetic' => false, 'dataset' => ['synthetic' => false]]));
    $production = KnnFixtures::store($this->root, allowSynthetic: false);
    $release = $production->install($bundle)['release'];

    knnRefusal(fn () => $production->approve($release, 'Reviewer', KnnFixtures::evaluationReport($bundle)), KnnUnavailableException::SYNTHETIC_REFUSED);

    $real = KnnFixtures::evaluationReport($bundle, fn (array $r) => array_replace_recursive($r, ['synthetic' => false, 'dataset' => ['synthetic' => false]]));
    expect($production->approve($release, 'Reviewer', $real)['reviewed_by'])->toBe('Reviewer')
        ->and($production->activate($release)['release'])->toBe($release);
});

test('activation and rollback switch releases atomically and keep the previous one', function () {
    $first = KnnFixtures::installActive($this->store);
    $second = KnnFixtures::installActive($this->store, KnnFixtures::secondRelease());

    expect($this->store->active()->release)->toBe($second)
        ->and($this->store->pointer()['previous'])->toBe($first);

    $rolledBack = $this->store->rollback();
    expect($rolledBack['release'])->toBe($first)
        ->and($rolledBack['previous'])->toBe($second)
        ->and($this->store->active()->release)->toBe($first);

    $this->store->activate($second);
    expect($this->store->active()->release)->toBe($second);
});

test('rollback without a previous release is refused and nothing changes', function () {
    $release = KnnFixtures::installActive($this->store);

    knnRefusal(fn () => $this->store->rollback(), KnnUnavailableException::RELEASE_MISSING);
    expect($this->store->active()->release)->toBe($release);
});

test('deactivating turns KNN off without deleting releases', function () {
    $release = KnnFixtures::installActive($this->store);

    expect($this->store->deactivate())->toBe($release);
    knnRefusal(fn () => $this->store->active(), KnnUnavailableException::NOT_INSTALLED);
    expect($this->store->releases())->toHaveCount(1);

    $this->store->activate($release);
    expect($this->store->active()->release)->toBe($release);
});

test('a synthetic bundle is refused outside the testing environment, at install and at runtime', function () {
    $production = KnnFixtures::store($this->root, allowSynthetic: false);
    knnRefusal(fn () => $production->install(KnnFixtures::bundle()), KnnUnavailableException::SYNTHETIC_REFUSED);
    expect(is_file($this->root.'/current.json'))->toBeFalse();

    // Even if a synthetic release was copied into a production store by hand, it is never served.
    $release = KnnFixtures::installActive($this->store);
    knnRefusal(fn () => KnnFixtures::store($this->root, allowSynthetic: false)->active(), KnnUnavailableException::SYNTHETIC_REFUSED);
    knnRefusal(fn () => KnnFixtures::store($this->root, allowSynthetic: false)->activate($release), KnnUnavailableException::SYNTHETIC_REFUSED);
});

test('a bundle claiming to be real while its dataset was synthetic is still refused in production', function () {
    $bundle = knnBundleCopy();
    KnnFixtures::rewriteManifest($bundle, fn (array $manifest) => array_replace($manifest, ['synthetic' => false]));

    knnRefusal(fn () => KnnFixtures::store($this->root, allowSynthetic: false)->install($bundle), KnnUnavailableException::SYNTHETIC_REFUSED);
});

test('the real store refuses synthetic bundles unless the app runs its tests', function () {
    config(['dineai.knn.path' => $this->root]);
    app()->detectEnvironment(fn () => 'production');
    try {
        knnRefusal(fn () => KnnModelStore::fromConfig()->install(KnnFixtures::bundle()), KnnUnavailableException::SYNTHETIC_REFUSED);
    } finally {
        app()->detectEnvironment(fn () => 'testing');
    }
    expect(KnnModelStore::fromConfig()->install(KnnFixtures::bundle())['selftest']['failed'])->toBe(0);
});

test('a bundle that failed the quality gate is refused', function (callable $change) {
    $bundle = knnBundleCopy();
    KnnFixtures::rewriteManifest($bundle, $change);

    knnRefusal(fn () => $this->store->install($bundle), KnnUnavailableException::GATE_FAILED);
})->with([
    'gate failed' => [fn (array $m) => array_replace_recursive($m, ['evaluation' => ['gate' => ['passed' => false]]])],
    'no evaluation' => [function (array $m) {
        unset($m['evaluation']);

        return $m;
    }],
]);

test('tampered files are refused at install', function (string $file, callable $tamper) {
    $bundle = knnBundleCopy();
    $tamper($bundle.'/'.$file);

    knnRefusal(fn () => $this->store->install($bundle), KnnUnavailableException::CHECKSUM_MISMATCH);
    expect(is_file($this->root.'/current.json'))->toBeFalse();
})->with([
    'model.json byte appended' => ['model.json', fn (string $path) => file_put_contents($path, ' ', FILE_APPEND)],
    'model.json value changed (same size)' => ['model.json', function (string $path) {
        $raw = file_get_contents($path);
        $position = strpos($raw, '0.', strpos($raw, '"values":[') + 10);
        $raw[$position + 3] = $raw[$position + 3] === '1' ? '2' : '1';
        file_put_contents($path, $raw);
    }],
    'selftest.json changed' => ['selftest.json', fn (string $path) => file_put_contents($path, file_get_contents($path).' ')],
]);

test('a consistent bundle whose model differs from Python\'s self-test is refused', function () {
    $bundle = knnBundleCopy();
    $model = json_decode(file_get_contents($bundle.'/model.json'), true);
    $model['user_knn']['k'] = max(1, $model['user_knn']['k'] - 1);  // checksums fixed below, outputs change
    KnnFixtures::replaceFile($bundle, 'model.json', json_encode($model, JSON_PRESERVE_ZERO_FRACTION));

    knnRefusal(fn () => $this->store->install($bundle), KnnUnavailableException::SELFTEST_FAILED);
    expect($this->store->releases())->toBe([]);
});

test('a malformed model is refused even with valid checksums', function (callable $break) {
    $bundle = knnBundleCopy();
    $model = $break(json_decode(file_get_contents($bundle.'/model.json'), true));
    KnnFixtures::replaceFile($bundle, 'model.json', json_encode($model, JSON_PRESERVE_ZERO_FRACTION));

    knnRefusal(fn () => $this->store->install($bundle), KnnUnavailableException::INVALID_DATA);
})->with([
    'feature index out of range' => [fn (array $m) => array_replace_recursive($m, ['users' => ['indices' => [0 => 999999]]])],
    'missing self tags' => [fn (array $m) => array_replace($m, ['self_tags' => []])],
    'bad feature name' => [fn (array $m) => array_replace_recursive($m, ['features' => [0 => 'email:someone@example.com']])],
    'non-finite weight' => [fn (array $m) => array_replace_recursive($m, ['feature_weights' => ['restaurant' => -1]])],
]);

test('missing files, a broken manifest and unsupported formats are refused', function () {
    $bundle = knnBundleCopy();
    unlink($bundle.'/selftest.json');
    knnRefusal(fn () => $this->store->install($bundle), KnnUnavailableException::FILE_MISSING);

    $bundle = knnBundleCopy();
    KnnFixtures::rewriteManifest($bundle, fn (array $m) => array_replace($m, ['format_version' => 2]));
    knnRefusal(fn () => $this->store->install($bundle), KnnUnavailableException::INCOMPATIBLE);

    $bundle = knnBundleCopy();
    KnnFixtures::rewriteManifest($bundle, fn (array $m) => array_replace($m, ['format' => 'dineai-intent-model']));
    knnRefusal(fn () => $this->store->install($bundle), KnnUnavailableException::MANIFEST_INVALID);

    $bundle = knnBundleCopy();
    file_put_contents($bundle.'/manifest.json', '{not json');
    knnRefusal(fn () => $this->store->install($bundle), KnnUnavailableException::MANIFEST_INVALID);
});

test('files damaged after installation make the model unavailable at runtime', function () {
    $release = KnnFixtures::installActive($this->store);
    $this->store->active();

    $file = $this->root.'/releases/'.$release.'/model.json';
    $raw = file_get_contents($file);
    $raw[100] = $raw[100] === '1' ? '2' : '1';
    file_put_contents($file, $raw);
    touch($file, time() + 5);

    knnRefusal(fn () => KnnFixtures::store($this->root)->active(), KnnUnavailableException::CHECKSUM_MISMATCH);
    knnRefusal(fn () => $this->store->verifyRelease($release), KnnUnavailableException::CHECKSUM_MISMATCH);
});

test('a tampered pointer or manifest is refused at runtime', function () {
    $release = KnnFixtures::installActive($this->store);

    file_put_contents($this->root.'/releases/'.$release.'/manifest.json', ' ', FILE_APPEND);
    knnRefusal(fn () => KnnFixtures::store($this->root)->active(), KnnUnavailableException::CHECKSUM_MISMATCH);

    file_put_contents($this->root.'/current.json', '{"release":"../../etc","manifest_sha256":"x"}');
    knnRefusal(fn () => KnnFixtures::store($this->root)->active(), KnnUnavailableException::POINTER_INVALID);
});

test('activation re-verifies the release and keeps the current one on failure', function () {
    $first = KnnFixtures::installActive($this->store);
    $secondBundle = KnnFixtures::secondRelease();
    $second = $this->store->install($secondBundle)['release'];
    KnnFixtures::approve($this->store, $second, $secondBundle);

    file_put_contents($this->root.'/releases/'.$second.'/selftest.json', ' ', FILE_APPEND);

    knnRefusal(fn () => $this->store->activate($second), KnnUnavailableException::CHECKSUM_MISMATCH);
    expect($this->store->active()->release)->toBe($first);
    knnRefusal(fn () => $this->store->activate('../outside--000000000000'), KnnUnavailableException::RELEASE_MISSING);
});

test('a pinned manifest hash refuses any other bundle', function () {
    $pinned = KnnFixtures::store($this->root, pinned: str_repeat('a', 64));
    knnRefusal(fn () => $pinned->install(KnnFixtures::bundle()), KnnUnavailableException::PINNED_MISMATCH);

    $exact = KnnFixtures::store($this->root, pinned: hash_file('sha256', KnnFixtures::bundle().'/manifest.json'));
    expect($exact->install(KnnFixtures::bundle())['selftest']['failed'])->toBe(0);
});

test('the store refuses a directory inside the public folder', function () {
    $public = public_path('knn-test-'.bin2hex(random_bytes(4)));
    try {
        knnRefusal(fn () => KnnFixtures::store($public)->install(KnnFixtures::bundle()), KnnUnavailableException::INSECURE_LOCATION);
    } finally {
        IntentModelFixtures::removeDir($public);
    }
});

test('prune keeps the active and previous releases', function () {
    $bundles = [KnnFixtures::bundle()];
    foreach (['2026-07-01', '2026-08-01', '2026-09-01'] as $date) {
        $bundle = knnBundleCopy();
        KnnFixtures::rewriteManifest($bundle, fn (array $m) => ['created_at' => $date.'T00:00:00+00:00'] + $m);
        $bundles[] = $bundle;
    }
    $releases = [];
    foreach ($bundles as $bundle) {
        $releases[] = KnnFixtures::installActive($this->store, $bundle);
        usleep(1100000); // distinct installed_at seconds
    }

    $removed = $this->store->prune(keep: 1);

    expect($removed)->toBe([$releases[1], $releases[0]])
        ->and(array_column($this->store->releases(), 'release'))->toBe([$releases[3], $releases[2]])
        ->and(is_file($this->root.'/reviews/'.$releases[0].'.json'))->toBeFalse()
        ->and(is_file($this->root.'/reviews/'.$releases[3].'.json'))->toBeTrue();
});

test('the artisan commands install, review, activate, report, roll back and switch KNN off', function () {
    config(['dineai.knn.path' => $this->root]);
    $secondBundle = KnnFixtures::secondRelease();
    $releaseOf = fn (string $bundle) => KnnFixtures::manifest($bundle)['version'].'--'.substr(hash_file('sha256', $bundle.'/manifest.json'), 0, 12);
    [$first, $second] = [$releaseOf(KnnFixtures::bundle()), $releaseOf($secondBundle)];
    $question = 'Have you completed every item of this review, and do you approve this release for production?';

    $this->artisan('dineai:knn:status')->expectsOutputToContain('Active release: none')->assertSuccessful();
    $this->artisan('dineai:knn:install', ['bundle' => KnnFixtures::bundle()])
        ->expectsOutputToContain('0 differences from Python')
        ->expectsOutputToContain('Not activated. Passing the training gate is not approval')
        ->assertSuccessful();
    $this->artisan('dineai:knn:status')->expectsOutputToContain('Active release: none')->assertSuccessful();

    // No review, a declined confirmation, --no-interaction, a missing option or a report with
    // nothing to judge: nothing is recorded or activated.
    $this->artisan('dineai:knn:activate', ['release' => $first])->expectsOutputToContain('no recorded manual quality review')->assertFailed();
    $review = ['release' => $first, '--reviewed-by' => 'Test Reviewer', '--evaluation-report' => KnnFixtures::evaluationReport()];
    $this->artisan('dineai:knn:activate', $review)->expectsConfirmation($question, 'no')->expectsOutputToContain('Not approved')->assertFailed();
    $this->artisan('dineai:knn:activate', [...$review, '--no-interaction' => true])->expectsOutputToContain('cannot be recorded with --no-interaction')->assertFailed();
    $this->artisan('dineai:knn:activate', ['release' => $first, '--reviewed-by' => 'Test Reviewer'])->expectsOutputToContain('Both --reviewed-by and --evaluation-report')->assertFailed();
    $badReport = KnnFixtures::evaluationReport(change: fn (array $r) => ['status' => 'insufficient_data'] + $r);
    $this->artisan('dineai:knn:activate', [...$review, '--evaluation-report' => $badReport])->expectsOutputToContain('Refused (review_invalid)')->assertFailed();
    $worseReport = KnnFixtures::evaluationReport(change: fn (array $r) => array_replace_recursive($r, ['results' => ['warm' => ['restaurants' => ['methods' => ['hybrid' => ['ndcg@10' => 0.29]]]]]]));
    $this->artisan('dineai:knn:activate', [...$review, '--evaluation-report' => $worseReport])
        ->expectsOutputToContain('hybrid ranked worse than content-based (NDCG@10) in warm/restaurants (-0.01)')
        ->assertFailed();
    expect(is_file($this->root.'/current.json'))->toBeFalse()
        ->and(glob($this->root.'/reviews/*') ?: [])->toBe([]);

    $this->artisan('dineai:knn:activate', $review)
        ->expectsConfirmation($question, 'yes')
        ->expectsOutputToContain('Review recorded: Test Reviewer')
        ->expectsOutputToContain('warm/restaurants: hybrid vs content-based NDCG@10 +0.02')
        ->expectsOutputToContain("Activated {$first}")
        ->assertSuccessful();
    $this->artisan('dineai:knn:status', ['--verify' => true])->expectsOutputToContain('Full verification passed')->assertSuccessful();

    $this->artisan('dineai:knn:install', ['bundle' => $secondBundle])->assertSuccessful();
    $this->artisan('dineai:knn:activate', [...$review, 'release' => $second, '--evaluation-report' => KnnFixtures::evaluationReport($secondBundle)])
        ->expectsConfirmation($question, 'yes')->assertSuccessful();
    $this->artisan('dineai:knn:rollback')->expectsOutputToContain('Rolled back to')->assertSuccessful();
    $this->artisan('dineai:knn:rollback', ['--off' => true])->expectsOutputToContain('Deactivated')->assertSuccessful();
    $this->artisan('dineai:knn:activate', ['release' => $second])->expectsOutputToContain('Previously reviewed by Test Reviewer')->assertSuccessful();
    $this->artisan('dineai:knn:install', ['bundle' => $this->root.'/missing'])->assertFailed();

    $tampered = knnBundleCopy();
    file_put_contents($tampered.'/model.json', ' ', FILE_APPEND);
    $this->artisan('dineai:knn:install', ['bundle' => $tampered])->expectsOutputToContain('Refused (checksum_mismatch)')->assertFailed();
});
