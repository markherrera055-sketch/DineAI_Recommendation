<?php

namespace Tests\Support;

use App\Services\Recommendations\Collaborative\KnnModelStore;

/**
 * The SYNTHETIC KNN test bundle in tests/Support/knn (regenerate with
 * `cd dineai-ml && venv\Scripts\python -m recommender.make_fixture`), plus throwaway stores.
 * It is stamped synthetic, so it installs only in stores that allow synthetic bundles
 * (the testing environment).
 */
final class KnnFixtures
{
    /** @var list<string> bundle copies made by the current test */
    private static array $copies = [];

    public static function bundle(): string
    {
        return __DIR__.'/knn/bundle';
    }

    /** Python's reference outputs for extra profiles (checksum-verified). */
    public static function golden(): array
    {
        $path = __DIR__.'/knn/parity/golden.json';
        expect(hash_file('sha256', $path))->toBe(trim((string) file_get_contents(__DIR__.'/knn/parity/golden.sha256')));

        return json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    }

    public static function manifest(?string $bundle = null): array
    {
        return json_decode((string) file_get_contents(($bundle ?? self::bundle()).'/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    public static function store(string $root, bool $allowSynthetic = true, ?string $pinned = null): KnnModelStore
    {
        KnnModelStore::flushLoaded();

        return new KnnModelStore($root, app('cache')->store('array'), $pinned, 3600, public_path(), $allowSynthetic);
    }

    public static function copyBundle(): string
    {
        return self::$copies[] = IntentModelFixtures::copyBundle(self::bundle());
    }

    /** Remove every bundle copy made since the last call. */
    public static function cleanup(): void
    {
        foreach (self::$copies as $dir) {
            IntentModelFixtures::removeDir($dir);
        }
        self::$copies = [];
    }

    /**
     * Change manifest.json (the files' SHA-256 entries stay valid) and return its new hash.
     */
    public static function rewriteManifest(string $bundle, callable $change): string
    {
        $manifest = $change(self::manifest($bundle));
        file_put_contents($bundle.'/manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION));

        return hash_file('sha256', $bundle.'/manifest.json');
    }

    /**
     * Replace a file and fix its manifest entry, like a bundle built from a different model
     * whose checksums are consistent.
     */
    public static function replaceFile(string $bundle, string $name, string $contents): void
    {
        file_put_contents($bundle.'/'.$name, $contents);
        self::rewriteManifest($bundle, function (array $manifest) use ($bundle, $name) {
            $manifest['files'][$name] = ['sha256' => hash_file('sha256', $bundle.'/'.$name), 'bytes' => filesize($bundle.'/'.$name)];

            return $manifest;
        });
    }

    /**
     * Install a bundle, record a manual review backed by an evaluation report of its dataset,
     * and activate it: the only way a release becomes active.
     */
    public static function installActive(?KnnModelStore $store = null, ?string $bundle = null): string
    {
        $store ??= KnnModelStore::fromConfig();
        $release = $store->install($bundle ?? self::bundle())['release'];
        self::approve($store, $release, $bundle);
        $store->activate($release);

        return $release;
    }

    public static function approve(KnnModelStore $store, string $release, ?string $bundle = null): array
    {
        return $store->approve($release, 'Test Reviewer', self::evaluationReport($bundle));
    }

    /**
     * A minimal report.json, shaped like dineai:recommendations:evaluate's, for the bundle's
     * dataset (SYNTHETIC, like the fixture). $change edits it before it is written.
     */
    public static function evaluationReport(?string $bundle = null, ?callable $change = null): string
    {
        $manifest = self::manifest($bundle);
        $methods = fn (float $content, float $hybrid) => [
            'popularity' => ['users' => 12, 'ndcg@10' => 0.2],
            'content' => ['users' => 12, 'ndcg@10' => $content],
            'content_learned' => ['users' => 12, 'ndcg@10' => $content],
            'hybrid' => ['users' => 12, 'ndcg@10' => $hybrid],
        ];
        $report = [
            'status' => 'evaluated',
            'synthetic' => true,
            'generated_at' => '2026-06-02T00:00:00+00:00',
            'dataset' => ['manifest_sha256' => $manifest['dataset']['manifest_sha256'], 'synthetic' => true],
            'evaluation_model' => ['version' => 'knn-eval', 'manifest_sha256' => str_repeat('e', 64)],
            'results' => [
                'warm' => [
                    'restaurants' => ['status' => 'evaluated', 'users' => 12, 'methods' => $methods(0.30, 0.32)],
                    'dishes' => ['status' => 'insufficient_data', 'users' => 4, 'required' => 10],
                ],
                'cold_start' => [
                    'restaurants' => ['status' => 'insufficient_data', 'users' => 2, 'required' => 10],
                    'dishes' => ['status' => 'insufficient_data', 'users' => 1, 'required' => 10],
                ],
            ],
            'comparison' => ['warm' => ['restaurants' => ['hybrid_vs_content' => 0.02]]],
        ];
        if ($change !== null) {
            $report = $change($report);
        }

        $dir = self::$copies[] = IntentModelFixtures::tempDir('knn-review');
        file_put_contents($dir.'/report.json', json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return $dir.'/report.json';
    }

    /** A second, distinct release of the same model (different manifest => different release name). */
    public static function secondRelease(): string
    {
        $bundle = self::copyBundle();
        self::rewriteManifest($bundle, fn (array $manifest) => ['created_at' => '2026-07-01T00:00:00+00:00'] + $manifest);

        return $bundle;
    }
}
