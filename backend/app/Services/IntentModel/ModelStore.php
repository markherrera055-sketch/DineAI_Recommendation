<?php

namespace App\Services\IntentModel;

use Illuminate\Contracts\Cache\Repository as Cache;
use Throwable;

/**
 * Versioned, checksummed storage of exported intent-model bundles, outside the public
 * directory (default storage/app/intent-model):
 *
 *   current.json                       which release is active (+ its manifest and install SHA-256)
 *   releases/<version>--<manifest12>/  immutable: manifest.json, model.json, vocab.json, vocab.php,
 *                                      weights.bin, nlp.json, selftest.json, install.json
 *   .staging/ .trash/ .install.lock    used only while installing
 *
 * Install: verify every file's SHA-256 against the bundle manifest, copy into staging,
 * verify again, compile the vocabulary, run the self-test (Python's exact outputs), then
 * publish the release with one directory rename. Activation swaps current.json with one
 * atomic rename, so a request always sees the old release or the new one, never a mix,
 * and releases are never modified after publishing.
 *
 * At runtime every request checks the manifest hash and file sizes; full SHA-256 checks
 * run on first use, whenever a file's size or modification time changes, and at least
 * every `verify_ttl` seconds. Any failure refuses predictions (ModelUnavailableException).
 */
final class ModelStore
{
    public const FORMAT = 'dineai-intent-model';

    public const FORMAT_VERSION = 1;

    public const BUNDLE_FILES = ['model.json', 'vocab.json', 'weights.bin', 'nlp.json', 'selftest.json'];

    private const RELEASE_PATTERN = '/^[A-Za-z0-9._-]{1,80}--[0-9a-f]{12}$/';

    private const FAILURE_SECONDS = 30;

    /** @var array<string, IntentModel> loaded releases, by fingerprint (per PHP process) */
    private static array $loaded = [];

    public function __construct(
        private string $root,
        private Cache $cache,
        private ?string $pinnedManifestSha256 = null,
        private int $verifyTtl = 21600,
        private ?string $publicPath = null,
    ) {
        $this->root = rtrim($root, '/\\');
    }

    public static function fromConfig(): self
    {
        return new self(
            (string) config('dineai.intent_model.path'),
            app('cache')->store(),
            config('dineai.intent_model.pinned_manifest_sha256') ?: null,
            (int) config('dineai.intent_model.verify_ttl', 21600),
            public_path(),
        );
    }

    public function root(): string
    {
        return $this->root;
    }

    /** Forget releases loaded by this process (tests, long-running workers after an update). */
    public static function flushLoaded(): void
    {
        self::$loaded = [];
    }

    // ================================================================== runtime

    /**
     * The active, verified release, ready to analyze messages.
     *
     * @throws ModelUnavailableException
     */
    public function active(): IntentModel
    {
        $this->assertSafeLocation();
        $pointer = $this->pointer() ?? throw new ModelUnavailableException(ModelUnavailableException::NOT_INSTALLED, 'No intent model release is active. Run php artisan dineai:model:install.');
        $dir = $this->releaseDir($pointer['release']);
        $manifest = $this->readManifest($dir, $pointer['manifest_sha256']);
        $install = $this->readInstallRecord($dir, $pointer['install_sha256'] ?? null);
        $fingerprint = $this->fingerprint($pointer, $dir, $manifest, $install);

        if (isset(self::$loaded[$fingerprint])) {
            return self::$loaded[$fingerprint];
        }

        $failure = $this->cacheGet("dineai:intent-model:failed:{$fingerprint}");
        if (is_array($failure)) {
            throw new ModelUnavailableException((string) $failure['reason'], (string) $failure['detail']);
        }

        try {
            if ($this->cacheGet("dineai:intent-model:verified:{$fingerprint}") !== true) {
                $this->verifyChecksums($dir, $manifest, $install);
                $this->cachePut("dineai:intent-model:verified:{$fingerprint}", true, $this->verifyTtl);
            }
            $model = $this->load($pointer['release'], $dir, $manifest);
        } catch (ModelUnavailableException $error) {
            // Don't re-hash 11 MB on every request while the files stay broken.
            $this->cachePut("dineai:intent-model:failed:{$fingerprint}", ['reason' => $error->reason, 'detail' => $error->getMessage()], self::FAILURE_SECONDS);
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
            throw new ModelUnavailableException(ModelUnavailableException::POINTER_INVALID, 'current.json is unreadable or malformed.');
        }

        return $pointer;
    }

    // ================================================================== install / activate

    /**
     * Install an exported bundle as a new immutable release, and activate it unless told not to.
     *
     * @return array{release: string, version: string, reused: bool, activated: bool, selftest: array<string, mixed>}
     *
     * @throws ModelUnavailableException
     */
    public function install(string $bundleDir, bool $activate = true): array
    {
        $this->assertSafeLocation(create: true);
        $bundleDir = rtrim($bundleDir, '/\\');

        return $this->locked(function () use ($bundleDir, $activate): array {
            [$manifest, $manifestRaw] = $this->readBundleManifest($bundleDir);
            $this->verifyFiles($bundleDir, $manifest['files']);

            $manifestSha = hash('sha256', $manifestRaw);
            $this->assertPinned($manifestSha);
            $release = $manifest['version'].'--'.substr($manifestSha, 0, 12);
            $finalDir = $this->releaseDir($release);

            $reused = false;
            if (is_dir($finalDir)) {
                try {
                    $install = $this->readInstallRecord($finalDir, null);
                    $this->verifyChecksums($finalDir, $this->readManifest($finalDir, $manifestSha), $install);
                    $reused = true;
                } catch (ModelUnavailableException) {
                    $this->moveToTrash($finalDir);
                }
            }

            if (! $reused) {
                $staging = $this->root.'/.staging/'.$release.'-'.bin2hex(random_bytes(6));
                $this->makeDir($staging);
                try {
                    foreach (['manifest.json', ...array_keys($manifest['files'])] as $name) {
                        if (! @copy($bundleDir.'/'.$name, $staging.'/'.$name)) {
                            throw new ModelUnavailableException(ModelUnavailableException::FILE_UNREADABLE, "Could not copy {$name} into staging.");
                        }
                    }
                    $this->verifyFiles($staging, $manifest['files']);
                    if (hash_file('sha256', $staging.'/manifest.json') !== $manifestSha) {
                        throw new ModelUnavailableException(ModelUnavailableException::CHECKSUM_MISMATCH, 'manifest.json changed while it was being copied.');
                    }

                    $vocabulary = $this->decodeJsonFile($staging.'/vocab.json');
                    $this->validateVocabulary($vocabulary);
                    $this->writeFile($staging.'/vocab.php', "<?php\n\n// Generated by dineai:model:install from vocab.json. Do not edit.\n\nreturn ".var_export($vocabulary, true).";\n");

                    $model = $this->load($release, $staging, $manifest, preferCompiled: false);
                    $selftest = $model->selfTest($this->selfTestCases($staging));
                    if ($selftest['failed'] > 0) {
                        throw new ModelUnavailableException(ModelUnavailableException::SELFTEST_FAILED, "PHP results differ from Python's on {$selftest['failed']} of {$selftest['cases']} self-test messages (first: ".json_encode(array_slice($selftest['failures'], 0, 3)).').');
                    }

                    $this->writeFile($staging.'/install.json', json_encode([
                        'release' => $release,
                        'version' => $manifest['version'],
                        'manifest_sha256' => $manifestSha,
                        'installed_at' => now()->toIso8601String(),
                        'compiled' => ['vocab.php' => ['sha256' => hash_file('sha256', $staging.'/vocab.php'), 'bytes' => filesize($staging.'/vocab.php')]],
                        'selftest' => ['cases' => $selftest['cases'], 'failed' => 0, 'seconds' => $selftest['seconds']],
                        'environment' => self::environment(),
                    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

                    $this->makeDir($this->root.'/releases');
                    if (! $this->renameWithRetry($staging, $finalDir)) {
                        throw new ModelUnavailableException(ModelUnavailableException::FILE_UNREADABLE, 'Could not publish the release directory.');
                    }
                } finally {
                    if (is_dir($staging)) {
                        $this->removeDir($staging);
                    }
                }
            } else {
                $selftest = $this->readInstallRecord($finalDir, null)['selftest'] ?? [];
            }

            if ($activate) {
                $this->writePointer($release, $finalDir);
            }

            return ['release' => $release, 'version' => (string) $manifest['version'], 'reused' => $reused, 'activated' => $activate, 'selftest' => $selftest];
        });
    }

    /**
     * Make an installed release the active one (also used for rollback). It is fully
     * re-verified (SHA-256 + self-test) first; on any failure the active release stays.
     *
     * @return array{release: string, previous: string|null, selftest: array<string, mixed>}
     */
    public function activate(string $release): array
    {
        $this->assertSafeLocation();
        if (! preg_match(self::RELEASE_PATTERN, $release)) {
            throw new ModelUnavailableException(ModelUnavailableException::RELEASE_MISSING, 'Invalid release name.');
        }

        return $this->locked(function () use ($release): array {
            $check = $this->verifyRelease($release);
            $previous = $this->pointer()['release'] ?? null;
            $this->writePointer($release, $this->releaseDir($release));

            return ['release' => $release, 'previous' => $previous, 'selftest' => $check['selftest']];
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
            throw new ModelUnavailableException(ModelUnavailableException::RELEASE_MISSING, 'There is no previous release to roll back to.');
        }

        return $this->activate($previous);
    }

    /**
     * Full check of one release: manifest, every SHA-256, then the self-test.
     *
     * @return array{release: string, version: string, selftest: array<string, mixed>}
     */
    public function verifyRelease(string $release): array
    {
        $dir = $this->releaseDir($release);
        $manifestRaw = @file_get_contents($dir.'/manifest.json');
        if ($manifestRaw === false) {
            throw new ModelUnavailableException(ModelUnavailableException::RELEASE_MISSING, "Release {$release} is not installed.");
        }
        $manifestSha = hash('sha256', $manifestRaw);
        if (substr($manifestSha, 0, 12) !== substr($release, -12)) {
            throw new ModelUnavailableException(ModelUnavailableException::CHECKSUM_MISMATCH, 'manifest.json does not match the release name.');
        }
        $this->assertPinned($manifestSha);
        $manifest = $this->readManifest($dir, $manifestSha);
        $this->verifyChecksums($dir, $manifest, $this->readInstallRecord($dir, null));

        $model = $this->load($release, $dir, $manifest, preferCompiled: false);
        $selftest = $model->selfTest($this->selfTestCases($dir));
        if ($selftest['failed'] > 0) {
            throw new ModelUnavailableException(ModelUnavailableException::SELFTEST_FAILED, "Self-test failed on {$selftest['failed']} of {$selftest['cases']} messages.");
        }

        return ['release' => $release, 'version' => (string) $manifest['version'], 'selftest' => $selftest];
    }

    /**
     * Installed releases, newest first.
     *
     * @return list<array{release: string, version: string|null, installed_at: string|null, active: bool, bytes: int}>
     */
    public function releases(): array
    {
        $active = null;
        try {
            $active = $this->pointer()['release'] ?? null;
        } catch (ModelUnavailableException) {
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
                'active' => $name === $active,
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
            } catch (ModelUnavailableException) {
            }
            $protected = array_filter([$pointer['release'] ?? null, $pointer['previous'] ?? null]);

            $removed = [];
            foreach (array_slice($this->releases(), max(0, $keep)) as $release) {
                if (! in_array($release['release'], $protected, true)) {
                    $this->moveToTrash($this->releaseDir($release['release']));
                    $removed[] = $release['release'];
                }
            }
            $this->removeDir($this->root.'/.trash');

            return $removed;
        });
    }

    /**
     * @return array<string, string|bool>
     */
    public static function environment(): array
    {
        return [
            'php' => PHP_VERSION,
            'pcre' => PCRE_VERSION,
            'icu' => defined('INTL_ICU_VERSION') ? INTL_ICU_VERSION : 'polyfill',
            'opcache' => self::opcacheEnabled(),
        ];
    }

    // ================================================================== loading

    /**
     * @param  array<string, mixed>  $manifest
     */
    private function load(string $release, string $dir, array $manifest, bool $preferCompiled = true): IntentModel
    {
        try {
            $model = $this->decodeJsonFile($dir.'/model.json');
            $nlp = $this->decodeJsonFile($dir.'/nlp.json');
            $vocabulary = $preferCompiled && self::opcacheEnabled() && is_file($dir.'/vocab.php')
                ? (static fn (string $path): mixed => include $path)($dir.'/vocab.php')
                : $this->decodeJsonFile($dir.'/vocab.json');

            // Every entry was validated at install (and the files are SHA-256 protected), so
            // the per-request load only checks the shape.
            if (! $preferCompiled) {
                $this->validateVocabulary($vocabulary);
            } elseif (! is_array($vocabulary) || ! is_array($vocabulary['word'] ?? null) || ! is_array($vocabulary['char'] ?? null)) {
                throw new ModelUnavailableException(ModelUnavailableException::INVALID_DATA, 'The vocabulary is malformed.');
            }
            $classes = $model['classes'] ?? null;
            $folds = $model['folds'] ?? null;
            $features = $model['features'] ?? null;
            $weights = $model['weights'] ?? null;
            if (! is_array($classes) || count($classes) < 3 || $classes !== $manifest['classes']
                || ! is_array($folds) || $folds === [] || ! is_array($features) || ! is_array($weights)
                || ($model['cleaner'] ?? null) !== 'clean_text'
                || ($features['word'] ?? null) !== count($vocabulary['word']) || ($features['char'] ?? null) !== count($vocabulary['char'])
                || ($weights['dtype'] ?? null) !== 'float64' || ($weights['byte_order'] ?? null) !== 'little'
                || ($weights['doubles_per_row'] ?? null) !== 1 + count($folds) * count($classes)
                || ! is_float($model['confidence_threshold'] ?? null) && ! is_int($model['confidence_threshold'] ?? null)) {
                throw new ModelUnavailableException(ModelUnavailableException::INVALID_DATA, 'model.json does not describe a supported model.');
            }
            foreach ($folds as $fold) {
                foreach (['intercept', 'a', 'b'] as $key) {
                    if (! is_array($fold[$key] ?? null) || count($fold[$key]) !== count($classes)) {
                        throw new ModelUnavailableException(ModelUnavailableException::INVALID_DATA, "model.json fold {$key} has the wrong size.");
                    }
                }
            }
            $expectedBytes = ($features['word'] + $features['char']) * $weights['doubles_per_row'] * 8;
            if (@filesize($dir.'/weights.bin') !== $expectedBytes) {
                throw new ModelUnavailableException(ModelUnavailableException::INVALID_DATA, 'weights.bin has the wrong size for this model.');
            }
            foreach (['supported_municipalities', 'outside_areas', 'category_synonyms', 'dish_words', 'cuisine_words', 'dietary_words', 'supported_dietary', 'meal_time_words', 'cheap_words', 'number_words', 'tagalog_words', 'english_words', 'neutral_words', 'unicode'] as $key) {
                if (! isset($nlp[$key])) {
                    throw new ModelUnavailableException(ModelUnavailableException::INVALID_DATA, "nlp.json is missing {$key}.");
                }
            }

            $python = new PythonText($nlp['unicode']['word'], $nlp['unicode']['decimal']);
            $cleaner = new TextCleaner($python, $nlp['tagalog_words'], $nlp['english_words'], $nlp['neutral_words']);
            $classifier = new IntentClassifier(
                $cleaner,
                array_map('strval', $classes),
                (float) $model['confidence_threshold'],
                array_map(fn (array $fold) => [
                    'intercept' => array_map('floatval', $fold['intercept']),
                    'a' => array_map('floatval', $fold['a']),
                    'b' => array_map('floatval', $fold['b']),
                ], $folds),
                $vocabulary['word'],
                $vocabulary['char'],
                (int) $features['word'],
                (int) $weights['doubles_per_row'],
                $dir.'/weights.bin',
            );

            return new IntentModel($release, $manifest, $classifier, $cleaner, new EntityExtractor($cleaner, $nlp));
        } catch (ModelUnavailableException $error) {
            throw $error;
        } catch (Throwable $error) {
            throw new ModelUnavailableException(ModelUnavailableException::INVALID_DATA, 'The model files could not be loaded: '.$error::class, $error);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function selfTestCases(string $dir): array
    {
        $selftest = $this->decodeJsonFile($dir.'/selftest.json');
        if (! is_array($selftest['cases'] ?? null) || $selftest['cases'] === []) {
            throw new ModelUnavailableException(ModelUnavailableException::INVALID_DATA, 'selftest.json has no cases.');
        }

        return $selftest['cases'];
    }

    // ================================================================== verification

    /**
     * @return array{0: array<string, mixed>, 1: string}
     */
    private function readBundleManifest(string $bundleDir): array
    {
        $raw = @file_get_contents($bundleDir.'/manifest.json');
        if ($raw === false) {
            throw new ModelUnavailableException(ModelUnavailableException::FILE_MISSING, 'The bundle has no manifest.json.');
        }

        return [$this->validateManifest($raw), $raw];
    }

    /**
     * @return array<string, mixed>
     */
    private function readManifest(string $dir, string $expectedSha256): array
    {
        $raw = @file_get_contents($dir.'/manifest.json');
        if ($raw === false) {
            throw new ModelUnavailableException(ModelUnavailableException::RELEASE_MISSING, 'The active release has no manifest.json.');
        }
        if (! hash_equals($expectedSha256, hash('sha256', $raw))) {
            throw new ModelUnavailableException(ModelUnavailableException::CHECKSUM_MISMATCH, 'manifest.json does not match its recorded SHA-256.');
        }
        $this->assertPinned($expectedSha256);

        return $this->validateManifest($raw);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateManifest(string $raw): array
    {
        $manifest = json_decode($raw, true);
        if (! is_array($manifest) || ($manifest['format'] ?? null) !== self::FORMAT) {
            throw new ModelUnavailableException(ModelUnavailableException::MANIFEST_INVALID, 'manifest.json is not a DineAI intent model manifest.');
        }
        if (($manifest['format_version'] ?? null) !== self::FORMAT_VERSION) {
            throw new ModelUnavailableException(ModelUnavailableException::INCOMPATIBLE, 'Unsupported bundle format_version '.json_encode($manifest['format_version'] ?? null).' (this application supports '.self::FORMAT_VERSION.').');
        }
        if (! is_string($manifest['version'] ?? null) || ! preg_match('/^[A-Za-z0-9._-]{1,80}$/', $manifest['version'])
            || ! is_array($manifest['classes'] ?? null) || ! is_array($manifest['files'] ?? null)) {
            throw new ModelUnavailableException(ModelUnavailableException::MANIFEST_INVALID, 'manifest.json is missing its version, classes or files.');
        }
        if (array_diff(self::BUNDLE_FILES, array_keys($manifest['files'])) !== []) {
            throw new ModelUnavailableException(ModelUnavailableException::MANIFEST_INVALID, 'manifest.json does not list every model file.');
        }
        foreach ($manifest['files'] as $name => $info) {
            if (! in_array($name, self::BUNDLE_FILES, true) || ! is_string($info['sha256'] ?? null) || ! preg_match('/^[0-9a-f]{64}$/', $info['sha256']) || ! is_int($info['bytes'] ?? null)) {
                throw new ModelUnavailableException(ModelUnavailableException::MANIFEST_INVALID, 'manifest.json has an invalid file entry.');
            }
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
            throw new ModelUnavailableException(ModelUnavailableException::FILE_MISSING, 'The release has no install.json.');
        }
        if ($expectedSha256 !== null && ! hash_equals($expectedSha256, hash('sha256', $raw))) {
            throw new ModelUnavailableException(ModelUnavailableException::CHECKSUM_MISMATCH, 'install.json does not match its recorded SHA-256.');
        }
        $install = json_decode($raw, true);
        if (! is_array($install) || ! is_array($install['compiled']['vocab.php'] ?? null)) {
            throw new ModelUnavailableException(ModelUnavailableException::INVALID_DATA, 'install.json is malformed.');
        }

        return $install;
    }

    /**
     * @param  array<string, array{sha256: string, bytes: int}>  $files
     */
    private function verifyFiles(string $dir, array $files): void
    {
        foreach ($files as $name => $info) {
            $path = $dir.'/'.$name;
            if (! is_file($path)) {
                throw new ModelUnavailableException(ModelUnavailableException::FILE_MISSING, "{$name} is missing.");
            }
            if (filesize($path) !== $info['bytes']) {
                throw new ModelUnavailableException(ModelUnavailableException::CHECKSUM_MISMATCH, "{$name} has the wrong size.");
            }
            $hash = @hash_file('sha256', $path);
            if ($hash === false) {
                throw new ModelUnavailableException(ModelUnavailableException::FILE_UNREADABLE, "{$name} could not be read.");
            }
            if (! hash_equals($info['sha256'], $hash)) {
                throw new ModelUnavailableException(ModelUnavailableException::CHECKSUM_MISMATCH, "{$name} does not match its SHA-256 in the manifest.");
            }
        }
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @param  array<string, mixed>  $install
     */
    private function verifyChecksums(string $dir, array $manifest, array $install): void
    {
        $this->verifyFiles($dir, [...$manifest['files'], 'vocab.php' => $install['compiled']['vocab.php']]);
    }

    /**
     * Cheap per-request identity of the active release: pointer, manifest, and every file's
     * size and modification time. Any change triggers a full SHA-256 verification.
     *
     * @param  array<string, mixed>  $pointer
     * @param  array<string, mixed>  $manifest
     * @param  array<string, mixed>  $install
     */
    private function fingerprint(array $pointer, string $dir, array $manifest, array $install): string
    {
        clearstatcache();
        $stats = [];
        foreach ([...array_keys($manifest['files']), 'vocab.php', 'install.json'] as $name) {
            $path = $dir.'/'.$name;
            if (! is_file($path)) {
                throw new ModelUnavailableException(ModelUnavailableException::FILE_MISSING, "{$name} is missing from the active release.");
            }
            $size = filesize($path);
            $expected = $name === 'vocab.php' ? $install['compiled']['vocab.php']['bytes'] : ($manifest['files'][$name]['bytes'] ?? null);
            if ($expected !== null && $size !== $expected) {
                throw new ModelUnavailableException(ModelUnavailableException::CHECKSUM_MISMATCH, "{$name} has the wrong size.");
            }
            $stats[] = [$name, $size, filemtime($path)];
        }

        return hash('sha256', json_encode([$pointer, $stats]));
    }

    private function assertPinned(string $manifestSha256): void
    {
        if ($this->pinnedManifestSha256 !== null && ! hash_equals(strtolower($this->pinnedManifestSha256), $manifestSha256)) {
            throw new ModelUnavailableException(ModelUnavailableException::PINNED_MISMATCH, 'The manifest SHA-256 differs from DINEAI_MODEL_MANIFEST_SHA256.');
        }
    }

    /**
     * @param  mixed  $vocabulary
     */
    private function validateVocabulary($vocabulary): void
    {
        if (! is_array($vocabulary) || ! is_array($vocabulary['word'] ?? null) || ! is_array($vocabulary['char'] ?? null)
            || $vocabulary['word'] === [] || $vocabulary['char'] === []) {
            throw new ModelUnavailableException(ModelUnavailableException::INVALID_DATA, 'vocab.json is malformed.');
        }
        foreach (['word', 'char'] as $kind) {
            $count = count($vocabulary[$kind]);
            foreach ($vocabulary[$kind] as $index) {
                if (! is_int($index) || $index < 0 || $index >= $count) {
                    throw new ModelUnavailableException(ModelUnavailableException::INVALID_DATA, "vocab.json has an invalid {$kind} index.");
                }
            }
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
                throw new ModelUnavailableException(ModelUnavailableException::FILE_UNREADABLE, 'The model directory could not be created.');
            }

            return; // nothing installed; active() reports not_installed
        }
        $normalize = fn (string $path): string => rtrim(str_replace('\\', '/', PHP_OS_FAMILY === 'Windows' ? strtolower($path) : $path), '/').'/';
        foreach (array_filter([$this->publicPath, function_exists('storage_path') ? storage_path('app/public') : null]) as $public) {
            $publicReal = realpath($public);
            if ($publicReal !== false && str_starts_with($normalize($root), $normalize($publicReal))) {
                throw new ModelUnavailableException(ModelUnavailableException::INSECURE_LOCATION, 'The model directory is inside a publicly served directory.');
            }
        }
    }

    // ================================================================== files

    private function releaseDir(string $release): string
    {
        if (! preg_match(self::RELEASE_PATTERN, $release)) {
            throw new ModelUnavailableException(ModelUnavailableException::POINTER_INVALID, 'Invalid release name.');
        }

        return $this->root.'/releases/'.$release;
    }

    private function writePointer(string $release, string $dir): void
    {
        $previous = null;
        try {
            $previous = $this->pointer()['release'] ?? null;
        } catch (ModelUnavailableException) {
        }

        $pointer = [
            'release' => $release,
            'manifest_sha256' => hash_file('sha256', $dir.'/manifest.json'),
            'install_sha256' => hash_file('sha256', $dir.'/install.json'),
            'activated_at' => now()->toIso8601String(),
            'previous' => $previous === $release ? ($this->pointer()['previous'] ?? null) : $previous,
        ];
        $this->writeFile($this->root.'/current.json', json_encode($pointer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /**
     * Write a file atomically: a temporary file in the same directory, flushed, then renamed.
     */
    private function writeFile(string $path, string $contents): void
    {
        $temporary = dirname($path).'/.'.basename($path).'.'.bin2hex(random_bytes(6)).'.tmp';
        $handle = @fopen($temporary, 'xb');
        if ($handle === false) {
            throw new ModelUnavailableException(ModelUnavailableException::FILE_UNREADABLE, 'Could not write '.basename($path).'.');
        }
        try {
            $written = fwrite($handle, $contents);
            fflush($handle);
            if (function_exists('fsync')) {
                @fsync($handle);
            }
        } finally {
            fclose($handle);
        }
        if ($written !== strlen($contents) || ! $this->renameWithRetry($temporary, $path)) {
            @unlink($temporary);
            throw new ModelUnavailableException(ModelUnavailableException::FILE_UNREADABLE, 'Could not write '.basename($path).'.');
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

    /**
     * @return mixed
     */
    private function decodeJsonFile(string $path)
    {
        $raw = @file_get_contents($path);
        if ($raw === false) {
            throw new ModelUnavailableException(ModelUnavailableException::FILE_MISSING, basename($path).' is missing.');
        }
        try {
            return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new ModelUnavailableException(ModelUnavailableException::INVALID_DATA, basename($path).' is not valid JSON.');
        }
    }

    private function makeDir(string $dir): void
    {
        if (! is_dir($dir) && ! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
            throw new ModelUnavailableException(ModelUnavailableException::FILE_UNREADABLE, 'Could not create '.basename($dir).'.');
        }
    }

    private function moveToTrash(string $dir): void
    {
        $this->makeDir($this->root.'/.trash');
        $target = $this->root.'/.trash/'.basename($dir).'-'.bin2hex(random_bytes(4));
        if (! $this->renameWithRetry($dir, $target)) {
            throw new ModelUnavailableException(ModelUnavailableException::FILE_UNREADABLE, 'Could not retire '.basename($dir).'.');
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
     * Run under an exclusive lock so two installs/activations never interleave.
     *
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
            throw new ModelUnavailableException(ModelUnavailableException::LOCKED, 'Could not open the install lock.');
        }
        try {
            if (! flock($handle, LOCK_EX)) {
                throw new ModelUnavailableException(ModelUnavailableException::LOCKED, 'Could not acquire the install lock.');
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
            return null; // a cache outage only means verifying again
        }
    }

    private function cachePut(string $key, mixed $value, int $seconds): void
    {
        try {
            $this->cache->put($key, $value, $seconds);
        } catch (Throwable) {
        }
    }

    public static function opcacheEnabled(): bool
    {
        if (! function_exists('opcache_get_status')) {
            return false;
        }
        $enabled = filter_var(ini_get('opcache.enable'), FILTER_VALIDATE_BOOL);

        return PHP_SAPI === 'cli' ? $enabled && filter_var(ini_get('opcache.enable_cli'), FILTER_VALIDATE_BOOL) : $enabled;
    }
}
