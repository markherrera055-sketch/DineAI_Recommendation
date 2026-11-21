<?php

namespace App\Services\Recommendations\Collaborative;

use Illuminate\Contracts\Cache\Repository as Cache;
use InvalidArgumentException;
use Throwable;

/**
 * Versioned, checksummed storage of exported KNN bundles, outside the public directory
 * (default storage/app/recommendation-model). Separate from the chatbot's intent-model store
 * (App\Services\IntentModel\ModelStore), whose design it follows:
 *
 *   current.json                       which release is active (+ its manifest and install SHA-256)
 *   releases/<version>--<manifest12>/  immutable: manifest.json, model.json, selftest.json, install.json
 *   reviews/<release>.json             the recorded manual quality review of a release
 *   .staging/ .trash/ .install.lock    used only while installing
 *
 * Install: verify every file's SHA-256 against the manifest, refuse synthetic bundles outside
 * the testing environment and bundles that didn't pass the training quality gate, copy into
 * staging, verify again, run the self-test (Python's exact outputs), then publish with one
 * directory rename. Installing never activates.
 *
 * Passing the training gate is not approval. A release can be activated (and is served) only
 * after approve() has recorded a manual quality review: a named reviewer, plus an evaluation
 * report (dineai:recommendations:evaluate) of the same dataset that compared content-based and
 * hybrid rankings. Activation swaps current.json atomically. Rollback re-activates the previous
 * (already reviewed) release after re-verifying it.
 *
 * At runtime the manifest hash and file sizes are checked on every load; full SHA-256 checks
 * run on first use, whenever a file changes, and at least every `verify_ttl` seconds. Any
 * failure makes the model unavailable, and recommendations stay content-based.
 *
 * Evaluation bundles (`"purpose": "evaluation"`, trained only on history before the test
 * window) are never installed or activated; loadEvaluationBundle() opens one read-only for
 * dineai:recommendations:evaluate after the same checksum and self-test checks.
 */
final class KnnModelStore
{
    public const FORMAT = 'dineai-knn-model';

    public const FORMAT_VERSION = 1;

    public const BUNDLE_FILES = ['model.json', 'selftest.json'];

    private const RELEASE_PATTERN = '/^[A-Za-z0-9._-]{1,80}--[0-9a-f]{12}$/';

    private const FAILURE_SECONDS = 30;

    /** @var array<string, KnnModel> loaded releases, by fingerprint (per PHP process) */
    private static array $loaded = [];

    public function __construct(
        private string $root,
        private Cache $cache,
        private ?string $pinnedManifestSha256 = null,
        private int $verifyTtl = 21600,
        private ?string $publicPath = null,
        private bool $allowSynthetic = false,
    ) {
        $this->root = rtrim($root, '/\\');
    }

    /**
     * Synthetic (test) bundles are accepted only when the application runs its automated tests.
     */
    public static function fromConfig(): self
    {
        return new self(
            (string) config('dineai.knn.path'),
            app('cache')->store(),
            config('dineai.knn.pinned_manifest_sha256') ?: null,
            (int) config('dineai.knn.verify_ttl', 21600),
            public_path(),
            app()->environment('testing'),
        );
    }

    public function root(): string
    {
        return $this->root;
    }

    public static function flushLoaded(): void
    {
        self::$loaded = [];
    }

    // ================================================================== runtime

    /**
     * The active, verified release.
     *
     * @throws KnnUnavailableException
     */
    public function active(): KnnModel
    {
        $this->assertSafeLocation();
        $pointer = $this->pointer() ?? throw new KnnUnavailableException(KnnUnavailableException::NOT_INSTALLED, 'No KNN model release is active. Recommendations are content-based.');
        $dir = $this->releaseDir($pointer['release']);
        $manifest = $this->readManifest($dir, $pointer['manifest_sha256']);
        $this->readInstallRecord($dir, $pointer['install_sha256'] ?? null);
        $this->assertReviewed($pointer['release'], $pointer['manifest_sha256']);
        $fingerprint = $this->fingerprint($pointer, $dir, $manifest);

        if (isset(self::$loaded[$fingerprint])) {
            return self::$loaded[$fingerprint];
        }

        $failure = $this->cacheGet("dineai:knn-model:failed:{$fingerprint}");
        if (is_array($failure)) {
            throw new KnnUnavailableException((string) $failure['reason'], (string) $failure['detail']);
        }

        try {
            if ($this->cacheGet("dineai:knn-model:verified:{$fingerprint}") !== true) {
                $this->verifyFiles($dir, $manifest['files']);
                $this->cachePut("dineai:knn-model:verified:{$fingerprint}", true, $this->verifyTtl);
            }
            $model = $this->load($pointer['release'], $dir, $manifest);
        } catch (KnnUnavailableException $error) {
            $this->cachePut("dineai:knn-model:failed:{$fingerprint}", ['reason' => $error->reason, 'detail' => $error->getMessage()], self::FAILURE_SECONDS);
            throw $error;
        }

        if (count(self::$loaded) >= 2) {
            self::$loaded = [];
        }

        return self::$loaded[$fingerprint] = $model;
    }

    /**
     * @return array{release: string, manifest_sha256: string, install_sha256?: string, activated_at?: string, previous?: string|null}|null
     */
    public function pointer(): ?array
    {
        $path = $this->root.'/current.json';
        if (! is_file($path)) {
            return null;
        }
        $pointer = json_decode((string) @file_get_contents($path), true);
        if (! is_array($pointer) || ! is_string($pointer['release'] ?? null) || ! preg_match(self::RELEASE_PATTERN, $pointer['release'])
            || ! is_string($pointer['manifest_sha256'] ?? null) || ! preg_match('/^[0-9a-f]{64}$/', $pointer['manifest_sha256'])) {
            throw new KnnUnavailableException(KnnUnavailableException::POINTER_INVALID, 'current.json is unreadable or malformed.');
        }

        return $pointer;
    }

    // ================================================================== evaluation bundles

    /**
     * Open an evaluation-only bundle in place (nothing is copied or installed), after
     * verifying every file's SHA-256 and running the self-test.
     *
     * @return array{model: KnnModel, manifest: array<string, mixed>, manifest_sha256: string}
     *
     * @throws KnnUnavailableException
     */
    public function loadEvaluationBundle(string $bundleDir): array
    {
        $bundleDir = rtrim($bundleDir, '/\\');
        $raw = @file_get_contents($bundleDir.'/manifest.json');
        if ($raw === false) {
            throw new KnnUnavailableException(KnnUnavailableException::FILE_MISSING, 'The evaluation bundle has no manifest.json.');
        }
        $manifest = $this->validateManifest($raw, evaluation: true);
        $this->verifyFiles($bundleDir, $manifest['files']);
        $manifestSha = hash('sha256', $raw);
        $model = $this->load($manifest['version'].'--'.substr($manifestSha, 0, 12), $bundleDir, $manifest);
        $this->runSelfTest($model, $bundleDir);

        return ['model' => $model, 'manifest' => $manifest, 'manifest_sha256' => $manifestSha];
    }

    // ================================================================== install / activate

    /**
     * Install an exported bundle as a new immutable release. It is NOT activated: that needs a
     * recorded manual quality review (approve()) and then activate().
     *
     * @return array{release: string, version: string, reused: bool, reviewed: bool, selftest: array<string, mixed>}
     *
     * @throws KnnUnavailableException
     */
    public function install(string $bundleDir): array
    {
        $this->assertSafeLocation(create: true);
        $bundleDir = rtrim($bundleDir, '/\\');

        return $this->locked(function () use ($bundleDir): array {
            $raw = @file_get_contents($bundleDir.'/manifest.json');
            if ($raw === false) {
                throw new KnnUnavailableException(KnnUnavailableException::FILE_MISSING, 'The bundle has no manifest.json.');
            }
            $manifest = $this->validateManifest($raw);
            $this->verifyFiles($bundleDir, $manifest['files']);

            $manifestSha = hash('sha256', $raw);
            $this->assertPinned($manifestSha);
            $release = $manifest['version'].'--'.substr($manifestSha, 0, 12);
            $finalDir = $this->releaseDir($release);

            $reused = false;
            if (is_dir($finalDir)) {
                try {
                    $this->readInstallRecord($finalDir, null);
                    $this->verifyFiles($finalDir, $this->readManifest($finalDir, $manifestSha)['files']);
                    $reused = true;
                } catch (KnnUnavailableException) {
                    $this->moveToTrash($finalDir);
                }
            }

            if (! $reused) {
                $staging = $this->root.'/.staging/'.$release.'-'.bin2hex(random_bytes(6));
                $this->makeDir($staging);
                try {
                    foreach (['manifest.json', ...self::BUNDLE_FILES] as $name) {
                        if (! @copy($bundleDir.'/'.$name, $staging.'/'.$name)) {
                            throw new KnnUnavailableException(KnnUnavailableException::FILE_UNREADABLE, "Could not copy {$name} into staging.");
                        }
                    }
                    $this->verifyFiles($staging, $manifest['files']);
                    if (hash_file('sha256', $staging.'/manifest.json') !== $manifestSha) {
                        throw new KnnUnavailableException(KnnUnavailableException::CHECKSUM_MISMATCH, 'manifest.json changed while it was being copied.');
                    }

                    $selftest = $this->runSelfTest($this->load($release, $staging, $manifest), $staging);

                    $this->writeFile($staging.'/install.json', json_encode([
                        'release' => $release,
                        'version' => $manifest['version'],
                        'manifest_sha256' => $manifestSha,
                        'installed_at' => now()->toIso8601String(),
                        'synthetic' => $manifest['synthetic'],
                        'selftest' => ['cases' => $selftest['cases'], 'failed' => 0, 'seconds' => $selftest['seconds']],
                        'environment' => ['php' => PHP_VERSION],
                    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

                    $this->makeDir($this->root.'/releases');
                    if (! $this->renameWithRetry($staging, $finalDir)) {
                        throw new KnnUnavailableException(KnnUnavailableException::FILE_UNREADABLE, 'Could not publish the release directory.');
                    }
                } finally {
                    if (is_dir($staging)) {
                        $this->removeDir($staging);
                    }
                }
            } else {
                $selftest = $this->readInstallRecord($finalDir, null)['selftest'] ?? [];
            }

            return ['release' => $release, 'version' => (string) $manifest['version'], 'reused' => $reused, 'reviewed' => $this->review($release) !== null, 'selftest' => $selftest];
        });
    }

    /**
     * Record the manual quality review of an installed release, the prerequisite for
     * activating it. The release is fully re-verified, and the evaluation report must show a
     * completed content-versus-hybrid comparison of the dataset this release was trained on:
     * status "evaluated", an evaluation model, and at least one evaluated group of customers
     * with enough history, and no evaluated group in which the hybrid's NDCG@10 is below
     * content-based. Beyond that, whether the numbers are good enough is the reviewer's
     * judgement (DEPLOYMENT.md, "Decide").
     *
     * @return array{release: string, manifest_sha256: string, reviewed_by: string, reviewed_at: string, notes: string|null, evaluation_report: array<string, mixed>}
     *
     * @throws KnnUnavailableException
     */
    public function approve(string $release, string $reviewedBy, string $evaluationReportPath, ?string $notes = null): array
    {
        $this->assertSafeLocation();
        $reviewedBy = trim($reviewedBy);
        if ($reviewedBy === '' || mb_strlen($reviewedBy) > 100 || preg_match('/[\x00-\x1F\x7F]/', $reviewedBy)) {
            throw new KnnUnavailableException(KnnUnavailableException::REVIEW_INVALID, 'Name the reviewer (1-100 characters, one line).');
        }
        $notes = $notes === null ? null : trim($notes);
        if ($notes !== null && mb_strlen($notes) > 1000) {
            throw new KnnUnavailableException(KnnUnavailableException::REVIEW_INVALID, 'Review notes are limited to 1000 characters.');
        }

        return $this->locked(function () use ($release, $reviewedBy, $evaluationReportPath, $notes): array {
            [$manifestSha, $evidence] = $this->reviewEvidence($release, $evaluationReportPath);

            $review = [
                'release' => $release,
                'manifest_sha256' => $manifestSha,
                'reviewed_by' => $reviewedBy,
                'reviewed_at' => now()->toIso8601String(),
                'notes' => $notes === '' ? null : $notes,
                'evaluation_report' => $evidence,
            ];
            $this->makeDir($this->root.'/reviews');
            $this->writeFile($this->reviewPath($release), json_encode($review, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            return $review;
        });
    }

    /**
     * Run every check approve() runs, without recording anything, so the reviewer can see the
     * evidence (including hybrid versus content-based NDCG@10 per group) before confirming.
     *
     * @return array<string, mixed> the evidence approve() would record
     *
     * @throws KnnUnavailableException
     */
    public function previewReview(string $release, string $evaluationReportPath): array
    {
        $this->assertSafeLocation();

        return $this->reviewEvidence($release, $evaluationReportPath)[1];
    }

    /**
     * @return array{0: string, 1: array<string, mixed>} the manifest SHA-256 and the report evidence
     *
     * @throws KnnUnavailableException
     */
    private function reviewEvidence(string $release, string $evaluationReportPath): array
    {
        $this->verifyRelease($release);
        $manifestSha = (string) hash_file('sha256', $this->releaseDir($release).'/manifest.json');
        $manifest = $this->readManifest($this->releaseDir($release), $manifestSha);

        return [$manifestSha, $this->checkEvaluationReport($evaluationReportPath, $manifest)];
    }

    /**
     * The recorded review of a release, or null when it has none (or the record does not
     * belong to this exact release).
     *
     * @return array<string, mixed>|null
     */
    public function review(string $release): ?array
    {
        $raw = @file_get_contents($this->reviewPath($release));
        if ($raw === false) {
            return null;
        }
        $review = json_decode($raw, true);
        if (! is_array($review) || ($review['release'] ?? null) !== $release
            || ! is_string($review['manifest_sha256'] ?? null) || ! is_string($review['reviewed_by'] ?? null) || trim($review['reviewed_by']) === ''
            || ! is_array($review['evaluation_report'] ?? null)) {
            return null;
        }

        return $review;
    }

    /**
     * Make an installed, reviewed release the active one (also used for rollback). It is fully
     * re-verified (SHA-256, synthetic and gate checks, self-test) and its review checked first;
     * on any failure the active release stays.
     *
     * @return array{release: string, previous: string|null, selftest: array<string, mixed>, review: array<string, mixed>}
     */
    public function activate(string $release): array
    {
        $this->assertSafeLocation();
        if (! preg_match(self::RELEASE_PATTERN, $release)) {
            throw new KnnUnavailableException(KnnUnavailableException::RELEASE_MISSING, 'Invalid release name.');
        }

        return $this->locked(function () use ($release): array {
            $check = $this->verifyRelease($release);
            $review = $this->assertReviewed($release, (string) hash_file('sha256', $this->releaseDir($release).'/manifest.json'));
            $previous = null;
            try {
                $previous = $this->pointer()['release'] ?? null;
            } catch (KnnUnavailableException) {
            }
            $this->writePointer($release, $this->releaseDir($release));

            return ['release' => $release, 'previous' => $previous, 'selftest' => $check['selftest'], 'review' => $review];
        });
    }

    /**
     * Re-activate the release that was active before the current one.
     *
     * @return array{release: string, previous: string|null, selftest: array<string, mixed>}
     */
    public function rollback(): array
    {
        $previous = $this->pointer()['previous'] ?? null;
        if (! is_string($previous) || $previous === '') {
            throw new KnnUnavailableException(KnnUnavailableException::RELEASE_MISSING, 'There is no previous release to roll back to.');
        }

        return $this->activate($previous);
    }

    /**
     * Turn collaborative recommendations off by removing the active pointer (releases stay
     * installed and can be activated again).
     */
    public function deactivate(): ?string
    {
        return $this->locked(function (): ?string {
            $release = null;
            try {
                $release = $this->pointer()['release'] ?? null;
            } catch (KnnUnavailableException) {
            }
            @unlink($this->root.'/current.json');
            self::flushLoaded();

            return $release;
        });
    }

    /**
     * Full check of one release: manifest, every SHA-256, synthetic and gate checks, self-test.
     *
     * @return array{release: string, version: string, selftest: array<string, mixed>}
     */
    public function verifyRelease(string $release): array
    {
        $dir = $this->releaseDir($release);
        $raw = @file_get_contents($dir.'/manifest.json');
        if ($raw === false) {
            throw new KnnUnavailableException(KnnUnavailableException::RELEASE_MISSING, "Release {$release} is not installed.");
        }
        $manifestSha = hash('sha256', $raw);
        if (substr($manifestSha, 0, 12) !== substr($release, -12)) {
            throw new KnnUnavailableException(KnnUnavailableException::CHECKSUM_MISMATCH, 'manifest.json does not match the release name.');
        }
        $manifest = $this->readManifest($dir, $manifestSha);
        $this->readInstallRecord($dir, null);
        $this->verifyFiles($dir, $manifest['files']);

        $selftest = $this->runSelfTest($this->load($release, $dir, $manifest), $dir);

        return ['release' => $release, 'version' => (string) $manifest['version'], 'selftest' => $selftest];
    }

    /**
     * Installed releases, newest first.
     *
     * @return list<array{release: string, version: string|null, installed_at: string|null, synthetic: bool|null, active: bool, reviewed_by: string|null, bytes: int}>
     */
    public function releases(): array
    {
        $active = null;
        try {
            $active = $this->pointer()['release'] ?? null;
        } catch (KnnUnavailableException) {
        }

        $releases = [];
        foreach (glob($this->root.'/releases/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $name = basename($dir);
            if (! preg_match(self::RELEASE_PATTERN, $name)) {
                continue;
            }
            $install = json_decode((string) @file_get_contents($dir.'/install.json'), true);
            $bytes = 0;
            foreach (glob($dir.'/*') ?: [] as $file) {
                $bytes += (int) @filesize($file);
            }
            $releases[] = [
                'release' => $name,
                'version' => is_array($install) ? ($install['version'] ?? null) : null,
                'installed_at' => is_array($install) ? ($install['installed_at'] ?? null) : null,
                'synthetic' => is_array($install) ? ($install['synthetic'] ?? null) : null,
                'active' => $name === $active,
                'reviewed_by' => $this->review($name)['reviewed_by'] ?? null,
                'bytes' => $bytes,
            ];
        }
        usort($releases, fn (array $a, array $b) => strcmp((string) $b['installed_at'], (string) $a['installed_at']));

        return $releases;
    }

    /**
     * Delete old releases, keeping the active one, the previous one (for rollback) and the
     * newest `$keep`.
     *
     * @return list<string> removed releases
     */
    public function prune(int $keep = 3): array
    {
        return $this->locked(function () use ($keep): array {
            $pointer = null;
            try {
                $pointer = $this->pointer();
            } catch (KnnUnavailableException) {
            }
            $protected = array_filter([$pointer['release'] ?? null, $pointer['previous'] ?? null]);

            $removed = [];
            foreach (array_slice($this->releases(), max(0, $keep)) as $release) {
                if (! in_array($release['release'], $protected, true)) {
                    $this->moveToTrash($this->releaseDir($release['release']));
                    @unlink($this->reviewPath($release['release']));
                    $removed[] = $release['release'];
                }
            }
            $this->removeDir($this->root.'/.trash');

            return $removed;
        });
    }

    // ================================================================== loading + verification

    /**
     * @param  array<string, mixed>  $manifest
     */
    private function load(string $release, string $dir, array $manifest): KnnModel
    {
        $data = $this->decodeJsonFile($dir.'/model.json');
        try {
            $model = new KnnModel($release, $manifest, is_array($data) ? $data : []);
        } catch (InvalidArgumentException $error) {
            throw new KnnUnavailableException(KnnUnavailableException::INVALID_DATA, 'model.json does not describe a supported model: '.$error->getMessage(), $error);
        } catch (Throwable $error) {
            throw new KnnUnavailableException(KnnUnavailableException::INVALID_DATA, 'model.json could not be loaded: '.$error::class, $error);
        }
        if ($model->rowCount() !== ($manifest['model']['rows'] ?? null) || $model->featureCount() !== ($manifest['model']['features'] ?? null)) {
            throw new KnnUnavailableException(KnnUnavailableException::INVALID_DATA, 'model.json does not match the manifest.');
        }

        return $model;
    }

    /**
     * @return array{cases: int, failed: int, failures: list<array<string, mixed>>, seconds: float}
     */
    private function runSelfTest(KnnModel $model, string $dir): array
    {
        $selftest = $this->decodeJsonFile($dir.'/selftest.json');
        if (! is_array($selftest['cases'] ?? null) || $selftest['cases'] === [] || ($selftest['version'] ?? null) !== ($model->manifest['version'] ?? false)) {
            throw new KnnUnavailableException(KnnUnavailableException::INVALID_DATA, 'selftest.json has no cases for this model.');
        }
        $result = $model->selfTest($selftest['cases']);
        if ($result['failed'] > 0) {
            throw new KnnUnavailableException(KnnUnavailableException::SELFTEST_FAILED, "PHP results differ from Python's on {$result['failed']} of {$result['cases']} self-test cases (first: ".json_encode(array_slice($result['failures'], 0, 3)).').');
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function readManifest(string $dir, string $expectedSha256): array
    {
        $raw = @file_get_contents($dir.'/manifest.json');
        if ($raw === false) {
            throw new KnnUnavailableException(KnnUnavailableException::RELEASE_MISSING, 'The release has no manifest.json.');
        }
        if (! hash_equals($expectedSha256, hash('sha256', $raw))) {
            throw new KnnUnavailableException(KnnUnavailableException::CHECKSUM_MISMATCH, 'manifest.json does not match its recorded SHA-256.');
        }
        $this->assertPinned($expectedSha256);

        return $this->validateManifest($raw);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateManifest(string $raw, bool $evaluation = false): array
    {
        $manifest = json_decode($raw, true);
        if (! is_array($manifest) || ($manifest['format'] ?? null) !== self::FORMAT) {
            throw new KnnUnavailableException(KnnUnavailableException::MANIFEST_INVALID, 'manifest.json is not a DineAI KNN model manifest.');
        }
        if (($manifest['format_version'] ?? null) !== self::FORMAT_VERSION) {
            throw new KnnUnavailableException(KnnUnavailableException::INCOMPATIBLE, 'Unsupported bundle format_version '.json_encode($manifest['format_version'] ?? null).' (this application supports '.self::FORMAT_VERSION.').');
        }
        if (! is_string($manifest['version'] ?? null) || ! preg_match('/^[A-Za-z0-9._-]{1,80}$/', $manifest['version'])
            || ! is_array($manifest['files'] ?? null) || ! is_bool($manifest['synthetic'] ?? null) || ! is_array($manifest['dataset'] ?? null)
            || ! is_array($manifest['model'] ?? null)) {
            throw new KnnUnavailableException(KnnUnavailableException::MANIFEST_INVALID, 'manifest.json is missing its version, files, synthetic flag, dataset or model summary.');
        }
        $names = array_map('strval', array_keys($manifest['files']));
        sort($names);
        if ($names !== self::BUNDLE_FILES) {
            throw new KnnUnavailableException(KnnUnavailableException::MANIFEST_INVALID, 'manifest.json must list exactly model.json and selftest.json.');
        }
        foreach ($manifest['files'] as $info) {
            if (! is_string($info['sha256'] ?? null) || ! preg_match('/^[0-9a-f]{64}$/', $info['sha256']) || ! is_int($info['bytes'] ?? null)) {
                throw new KnnUnavailableException(KnnUnavailableException::MANIFEST_INVALID, 'manifest.json has an invalid file entry.');
            }
        }
        if (($manifest['synthetic'] || ($manifest['dataset']['synthetic'] ?? true) !== false) && ! $this->allowSynthetic) {
            throw new KnnUnavailableException(KnnUnavailableException::SYNTHETIC_REFUSED, 'This bundle was trained on synthetic test data. It is accepted only by the automated tests, never in this environment.');
        }
        $isEvaluationBundle = ($manifest['purpose'] ?? null) === 'evaluation';
        if ($evaluation) {
            if (! $isEvaluationBundle || ! is_string($manifest['training']['reference_time'] ?? null)) {
                throw new KnnUnavailableException(KnnUnavailableException::WRONG_PURPOSE, 'This is not an evaluation bundle. Use <training out>/evaluation/bundle, which was trained only on history before the test window.');
            }

            return $manifest;
        }
        if ($isEvaluationBundle) {
            throw new KnnUnavailableException(KnnUnavailableException::WRONG_PURPOSE, 'This is an evaluation-only bundle (trained on part of the history, for dineai:recommendations:evaluate). Install <training out>/bundle instead.');
        }
        if (($manifest['evaluation']['gate']['passed'] ?? null) !== true) {
            throw new KnnUnavailableException(KnnUnavailableException::GATE_FAILED, 'This bundle did not pass the training quality gate (readiness and no worse than the popularity baseline).');
        }

        return $manifest;
    }

    /**
     * @return array<string, mixed>
     */
    private function readInstallRecord(string $dir, ?string $expectedSha256): array
    {
        $raw = @file_get_contents($dir.'/install.json');
        if ($raw === false) {
            throw new KnnUnavailableException(KnnUnavailableException::FILE_MISSING, 'The release has no install.json.');
        }
        if ($expectedSha256 !== null && ! hash_equals($expectedSha256, hash('sha256', $raw))) {
            throw new KnnUnavailableException(KnnUnavailableException::CHECKSUM_MISMATCH, 'install.json does not match its recorded SHA-256.');
        }
        $install = json_decode($raw, true);
        if (! is_array($install) || ! is_array($install['selftest'] ?? null)) {
            throw new KnnUnavailableException(KnnUnavailableException::INVALID_DATA, 'install.json is malformed.');
        }

        return $install;
    }

    /**
     * @return array<string, mixed> the review
     *
     * @throws KnnUnavailableException when the release has no review recorded for this exact manifest
     */
    private function assertReviewed(string $release, string $manifestSha256): array
    {
        $review = $this->review($release);
        if ($review === null || ! hash_equals($manifestSha256, $review['manifest_sha256'])) {
            throw new KnnUnavailableException(KnnUnavailableException::REVIEW_REQUIRED, "Release {$release} has no recorded manual quality review. Passing the training gate is not approval: complete the review (DEPLOYMENT.md, \"Decide\"), then run dineai:knn:activate {$release} --reviewed-by=<name> --evaluation-report=<report.json>.");
        }

        return $review;
    }

    /**
     * The evidence a review rests on, from a dineai:recommendations:evaluate report.json.
     *
     * @param  array<string, mixed>  $manifest  the release's manifest
     * @return array{path: string, sha256: string, generated_at: string|null, dataset_manifest_sha256: string, evaluation_model_sha256: string, evaluated_groups: list<string>, hybrid_vs_content: array<string, float>, comparison: array<string, mixed>}
     *
     * @throws KnnUnavailableException
     */
    private function checkEvaluationReport(string $path, array $manifest): array
    {
        $refuse = fn (string $why) => new KnnUnavailableException(KnnUnavailableException::REVIEW_INVALID, "Evaluation report {$path}: {$why}");

        $raw = is_file($path) ? @file_get_contents($path) : false;
        $report = $raw === false ? null : json_decode($raw, true);
        if (! is_array($report)) {
            throw $refuse('not found or not a report.json written by dineai:recommendations:evaluate.');
        }
        if (($report['status'] ?? null) !== 'evaluated') {
            throw $refuse('its status is '.json_encode($report['status'] ?? null).', not "evaluated". With insufficient data there is nothing to review, so no model may be activated.');
        }
        if (($report['synthetic'] ?? true) !== false || ($report['dataset']['synthetic'] ?? true) !== false) {
            if (! $this->allowSynthetic) {
                throw new KnnUnavailableException(KnnUnavailableException::SYNTHETIC_REFUSED, "Evaluation report {$path} describes synthetic test data, not real customers.");
            }
        }
        $datasetSha = $manifest['dataset']['manifest_sha256'] ?? null;
        if (! is_string($datasetSha) || ! is_string($report['dataset']['manifest_sha256'] ?? null) || ! hash_equals($datasetSha, $report['dataset']['manifest_sha256'])) {
            throw $refuse('it evaluated a different dataset than the one this release was trained on. Evaluate the same export with this training run\'s evaluation bundle.');
        }
        if (! is_string($report['evaluation_model']['manifest_sha256'] ?? null)) {
            throw $refuse('the hybrid was not evaluated (no --knn-model=<training out>/evaluation/bundle), so content-based and hybrid rankings were never compared.');
        }

        $evaluated = [];
        foreach (['restaurants', 'dishes'] as $kind) {
            $summary = $report['results']['warm'][$kind] ?? null;
            if (($summary['status'] ?? null) === 'evaluated' && is_numeric($summary['methods']['hybrid']['ndcg@10'] ?? null) && is_numeric($summary['methods']['content']['ndcg@10'] ?? null)) {
                $evaluated[] = "warm/{$kind}";
            }
        }
        if ($evaluated === []) {
            throw $refuse('no group of customers with enough history was evaluated for both content-based and hybrid rankings.');
        }

        $hybridVsContent = [];
        $worse = [];
        foreach ($report['results'] ?? [] as $group => $kinds) {
            foreach (is_array($kinds) ? $kinds : [] as $kind => $summary) {
                $hybrid = $summary['methods']['hybrid']['ndcg@10'] ?? null;
                $content = $summary['methods']['content']['ndcg@10'] ?? null;
                if (($summary['status'] ?? null) !== 'evaluated' || ! is_numeric($hybrid) || ! is_numeric($content)) {
                    continue;
                }
                $delta = round((float) $hybrid - (float) $content, 6);
                $hybridVsContent["{$group}/{$kind}"] = $delta;
                if ($delta < 0) {
                    $worse[] = "{$group}/{$kind} ({$delta})";
                }
            }
        }
        if ($worse !== []) {
            throw $refuse('the hybrid ranked worse than content-based (NDCG@10) in '.implode(', ', $worse).'. A hybrid that does worse than content-based cannot be approved.');
        }

        return [
            'path' => $path,
            'sha256' => hash('sha256', $raw),
            'generated_at' => is_string($report['generated_at'] ?? null) ? $report['generated_at'] : null,
            'dataset_manifest_sha256' => $datasetSha,
            'evaluation_model_sha256' => $report['evaluation_model']['manifest_sha256'],
            'evaluated_groups' => $evaluated,
            'hybrid_vs_content' => $hybridVsContent,
            'comparison' => is_array($report['comparison'] ?? null) ? $report['comparison'] : [],
        ];
    }

    private function reviewPath(string $release): string
    {
        if (! preg_match(self::RELEASE_PATTERN, $release)) {
            throw new KnnUnavailableException(KnnUnavailableException::POINTER_INVALID, 'Invalid release name.');
        }

        return $this->root.'/reviews/'.$release.'.json';
    }

    /**
     * @param  array<string, array{sha256: string, bytes: int}>  $files
     */
    private function verifyFiles(string $dir, array $files): void
    {
        foreach ($files as $name => $info) {
            $path = $dir.'/'.$name;
            if (! is_file($path)) {
                throw new KnnUnavailableException(KnnUnavailableException::FILE_MISSING, "{$name} is missing.");
            }
            if (filesize($path) !== $info['bytes']) {
                throw new KnnUnavailableException(KnnUnavailableException::CHECKSUM_MISMATCH, "{$name} has the wrong size.");
            }
            $hash = @hash_file('sha256', $path);
            if ($hash === false) {
                throw new KnnUnavailableException(KnnUnavailableException::FILE_UNREADABLE, "{$name} could not be read.");
            }
            if (! hash_equals($info['sha256'], $hash)) {
                throw new KnnUnavailableException(KnnUnavailableException::CHECKSUM_MISMATCH, "{$name} does not match its SHA-256 in the manifest.");
            }
        }
    }

    /**
     * Cheap per-load identity of the active release: pointer and every file's size and
     * modification time. Any change triggers a full SHA-256 verification.
     *
     * @param  array<string, mixed>  $pointer
     * @param  array<string, mixed>  $manifest
     */
    private function fingerprint(array $pointer, string $dir, array $manifest): string
    {
        clearstatcache();
        $stats = [];
        foreach ([...self::BUNDLE_FILES, 'install.json'] as $name) {
            $path = $dir.'/'.$name;
            if (! is_file($path)) {
                throw new KnnUnavailableException(KnnUnavailableException::FILE_MISSING, "{$name} is missing from the active release.");
            }
            $size = filesize($path);
            $expected = $manifest['files'][$name]['bytes'] ?? null;
            if ($expected !== null && $size !== $expected) {
                throw new KnnUnavailableException(KnnUnavailableException::CHECKSUM_MISMATCH, "{$name} has the wrong size.");
            }
            $stats[] = [$name, $size, filemtime($path)];
        }

        return hash('sha256', json_encode([$pointer, $stats]));
    }

    private function assertPinned(string $manifestSha256): void
    {
        if ($this->pinnedManifestSha256 !== null && ! hash_equals(strtolower($this->pinnedManifestSha256), $manifestSha256)) {
            throw new KnnUnavailableException(KnnUnavailableException::PINNED_MISMATCH, 'The manifest SHA-256 differs from DINEAI_KNN_MANIFEST_SHA256.');
        }
    }

    /**
     * Model files must never be reachable over HTTP.
     */
    private function assertSafeLocation(bool $create = false): void
    {
        if ($create) {
            $this->makeDir($this->root);
        }
        $root = realpath($this->root);
        if ($root === false) {
            if ($create) {
                throw new KnnUnavailableException(KnnUnavailableException::FILE_UNREADABLE, 'The model directory could not be created.');
            }

            return;
        }
        $normalize = fn (string $path): string => rtrim(str_replace('\\', '/', PHP_OS_FAMILY === 'Windows' ? strtolower($path) : $path), '/').'/';
        foreach (array_filter([$this->publicPath, function_exists('storage_path') ? storage_path('app/public') : null]) as $public) {
            $publicReal = realpath($public);
            if ($publicReal !== false && str_starts_with($normalize($root), $normalize($publicReal))) {
                throw new KnnUnavailableException(KnnUnavailableException::INSECURE_LOCATION, 'The model directory is inside a publicly served directory.');
            }
        }
    }

    // ================================================================== files

    private function releaseDir(string $release): string
    {
        if (! preg_match(self::RELEASE_PATTERN, $release)) {
            throw new KnnUnavailableException(KnnUnavailableException::POINTER_INVALID, 'Invalid release name.');
        }

        return $this->root.'/releases/'.$release;
    }

    private function writePointer(string $release, string $dir): void
    {
        $current = null;
        try {
            $current = $this->pointer();
        } catch (KnnUnavailableException) {
        }
        $previous = $current['release'] ?? null;

        $this->writeFile($this->root.'/current.json', json_encode([
            'release' => $release,
            'manifest_sha256' => hash_file('sha256', $dir.'/manifest.json'),
            'install_sha256' => hash_file('sha256', $dir.'/install.json'),
            'activated_at' => now()->toIso8601String(),
            'previous' => $previous === $release ? ($current['previous'] ?? null) : $previous,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private function writeFile(string $path, string $contents): void
    {
        $temporary = dirname($path).'/.'.basename($path).'.'.bin2hex(random_bytes(6)).'.tmp';
        $handle = @fopen($temporary, 'xb');
        if ($handle === false) {
            throw new KnnUnavailableException(KnnUnavailableException::FILE_UNREADABLE, 'Could not write '.basename($path).'.');
        }
        try {
            $written = fwrite($handle, $contents);
            fflush($handle);
        } finally {
            fclose($handle);
        }
        if ($written !== strlen($contents) || ! $this->renameWithRetry($temporary, $path)) {
            @unlink($temporary);
            throw new KnnUnavailableException(KnnUnavailableException::FILE_UNREADABLE, 'Could not write '.basename($path).'.');
        }
    }

    /** Windows refuses to replace a file another process has open for a moment; retry briefly. */
    private function renameWithRetry(string $from, string $to): bool
    {
        for ($attempt = 0; $attempt < 50; $attempt++) {
            if (@rename($from, $to)) {
                return true;
            }
            usleep(20000);
        }

        return false;
    }

    private function decodeJsonFile(string $path): mixed
    {
        $raw = @file_get_contents($path);
        if ($raw === false) {
            throw new KnnUnavailableException(KnnUnavailableException::FILE_MISSING, basename($path).' is missing.');
        }
        try {
            return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new KnnUnavailableException(KnnUnavailableException::INVALID_DATA, basename($path).' is not valid JSON.');
        }
    }

    private function makeDir(string $dir): void
    {
        if (! is_dir($dir) && ! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
            throw new KnnUnavailableException(KnnUnavailableException::FILE_UNREADABLE, 'Could not create '.basename($dir).'.');
        }
    }

    private function moveToTrash(string $dir): void
    {
        $this->makeDir($this->root.'/.trash');
        $target = $this->root.'/.trash/'.basename($dir).'-'.bin2hex(random_bytes(4));
        if (! $this->renameWithRetry($dir, $target)) {
            throw new KnnUnavailableException(KnnUnavailableException::FILE_UNREADABLE, 'Could not retire '.basename($dir).'.');
        }
    }

    private function removeDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $item) {
            $item->isDir() && ! $item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function locked(callable $callback): mixed
    {
        $this->makeDir($this->root);
        $handle = @fopen($this->root.'/.install.lock', 'c');
        if ($handle === false) {
            throw new KnnUnavailableException(KnnUnavailableException::LOCKED, 'Could not open the install lock.');
        }
        try {
            if (! flock($handle, LOCK_EX)) {
                throw new KnnUnavailableException(KnnUnavailableException::LOCKED, 'Could not acquire the install lock.');
            }

            return $callback();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    private function cacheGet(string $key): mixed
    {
        try {
            return $this->cache->get($key);
        } catch (Throwable) {
            return null;
        }
    }

    private function cachePut(string $key, mixed $value, int $seconds): void
    {
        try {
            $this->cache->put($key, $value, $seconds);
        } catch (Throwable) {
        }
    }
}
