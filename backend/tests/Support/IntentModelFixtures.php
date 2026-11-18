<?php

namespace Tests\Support;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Locates the exported model bundle and Python's golden outputs, and builds throwaway
 * model stores for tests.
 *
 * The bundle comes from `python export_model.py` (dineai-ml/exports/<version>/, ignored by
 * git). Set DINEAI_TEST_MODEL_BUNDLE to use another bundle directory. Without a bundle the
 * model tests are skipped with an explanation; they never run against the live store.
 */
final class IntentModelFixtures
{
    public static function bundle(): ?string
    {
        $configured = getenv('DINEAI_TEST_MODEL_BUNDLE');
        if (is_string($configured) && $configured !== '' && is_file($configured.'/manifest.json')) {
            return rtrim($configured, '/\\');
        }

        $manifests = glob(dirname(base_path()).'/dineai-ml/exports/*/bundle/manifest.json') ?: [];
        usort($manifests, fn (string $a, string $b) => filemtime($b) <=> filemtime($a));

        return $manifests === [] ? null : dirname($manifests[0]);
    }

    public static function requireBundle(): string
    {
        $bundle = self::bundle();
        if ($bundle === null) {
            test()->markTestSkipped('No exported model bundle. Run: cd dineai-ml && venv\\Scripts\\python export_model.py');
        }

        return $bundle;
    }

    /** Python's outputs for every dataset, benchmark and edge-case message (checksum-verified). */
    public static function requireGolden(): string
    {
        $parity = dirname(self::requireBundle()).'/parity';
        $golden = $parity.'/golden_full.jsonl';
        if (! is_file($golden) || ! is_file($parity.'/golden_full.sha256')) {
            test()->markTestSkipped('No golden_full.jsonl next to the bundle. Re-run export_model.py.');
        }
        expect(hash_file('sha256', $golden))->toBe(trim((string) file_get_contents($parity.'/golden_full.sha256')));

        return $golden;
    }

    /**
     * @return \Generator<int, array<string, mixed>>
     */
    public static function goldenRecords(): \Generator
    {
        $handle = fopen(self::requireGolden(), 'rb');
        try {
            while (($line = fgets($handle)) !== false) {
                if (trim($line) !== '') {
                    yield json_decode($line, true, 512, JSON_THROW_ON_ERROR);
                }
            }
        } finally {
            fclose($handle);
        }
    }

    public static function tempDir(string $name = 'store'): string
    {
        $dir = sys_get_temp_dir().'/dineai-model-tests/'.$name.'-'.bin2hex(random_bytes(6));
        mkdir($dir, 0755, true);

        return $dir;
    }

    public static function copyBundle(?string $source = null): string
    {
        $source ??= self::requireBundle();
        $target = self::tempDir('bundle');
        foreach (glob($source.'/*') ?: [] as $file) {
            copy($file, $target.'/'.basename($file));
        }

        return $target;
    }

    /**
     * Change the bundle's manifest (and re-hash the listed files) so it is self-consistent.
     *
     * @param  callable(array<string, mixed>): array<string, mixed>|null  $change
     */
    public static function rewriteManifest(string $bundle, ?callable $change = null): void
    {
        $manifest = json_decode((string) file_get_contents($bundle.'/manifest.json'), true);
        foreach (array_keys($manifest['files']) as $name) {
            $manifest['files'][$name] = ['sha256' => hash_file('sha256', $bundle.'/'.$name), 'bytes' => filesize($bundle.'/'.$name)];
        }
        if ($change !== null) {
            $manifest = $change($manifest);
        }
        file_put_contents($bundle.'/manifest.json', json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /** A bundle with identical model files but a different manifest, i.e. a different release. */
    public static function secondRelease(): string
    {
        $bundle = self::copyBundle();
        self::rewriteManifest($bundle, fn (array $manifest) => ['created_at' => '2000-01-01T00:00:00Z'] + $manifest);

        return $bundle;
    }

    /** Overwrite bytes in a file and move its modification time, like an on-disk corruption. */
    public static function corrupt(string $file, int $offset = 4096): void
    {
        $handle = fopen($file, 'r+b');
        fseek($handle, $offset);
        $byte = fread($handle, 1);
        fseek($handle, $offset);
        fwrite($handle, chr(ord($byte) ^ 0xFF));
        fclose($handle);
        touch($file, time() + 5);
        clearstatcache();
    }

    public static function removeDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }
}
