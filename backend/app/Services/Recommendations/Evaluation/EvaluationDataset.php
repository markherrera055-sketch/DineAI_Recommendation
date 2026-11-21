<?php

namespace App\Services\Recommendations\Evaluation;

use App\Services\Recommendations\Collaborative\DatasetExporter;
use DateTimeImmutable;
use Throwable;

/**
 * A dataset exported by `php artisan dineai:knn:export-dataset`, read and verified the same
 * way as dineai-ml/recommender/dataset.py: every file must match its SHA-256 in the manifest,
 * pseudonyms must look like pseudonyms, and events must be ordered by time, then seq.
 *
 * The candidates are what a customer can be shown today: listed restaurants and their
 * available dishes, as "restaurant:<id>" / "menu_item:<id>" features.
 */
final readonly class EvaluationDataset
{
    public const DIMENSIONS = ['menu_item', 'restaurant', 'category', 'municipality'];

    private const FILES = ['events.csv', 'catalog.json'];

    private const COLUMNS = ['seq', 'user', 'hour', 'type', 'dimension', 'subject', 'delta'];

    /**
     * @param  array<string, mixed>  $manifest
     * @param  list<array{seq: int, user: string, at: int, type: string, dimension: string, subject: string, delta: float}>  $contributions
     * @param  array<string, mixed>  $catalog
     * @param  array<string, true>  $candidates
     */
    public function __construct(
        public string $path,
        public array $manifest,
        public string $manifestSha256,
        public array $contributions,
        public array $catalog,
        public array $candidates,
    ) {}

    /**
     * @throws EvaluationException when the dataset is missing, damaged or not a DineAI KNN dataset
     */
    public static function load(string $dir): self
    {
        $dir = rtrim($dir, '/\\');
        $raw = @file_get_contents($dir.'/manifest.json');
        if ($raw === false) {
            throw new EvaluationException("{$dir} has no manifest.json (export one with php artisan dineai:knn:export-dataset).");
        }
        $manifest = json_decode($raw, true);
        if (! is_array($manifest) || ($manifest['format'] ?? null) !== DatasetExporter::FORMAT) {
            throw new EvaluationException('manifest.json is not a DineAI KNN dataset manifest.');
        }
        if (($manifest['format_version'] ?? null) !== DatasetExporter::FORMAT_VERSION) {
            throw new EvaluationException('Unsupported dataset format_version '.json_encode($manifest['format_version'] ?? null).'.');
        }
        foreach (['exported_at', 'settings', 'files', 'counts'] as $key) {
            if (! isset($manifest[$key])) {
                throw new EvaluationException("manifest.json is missing {$key}.");
            }
        }
        if (! is_bool($manifest['synthetic'] ?? null)) {
            throw new EvaluationException('manifest.json must say whether the data is synthetic.');
        }
        foreach (self::FILES as $name) {
            $info = $manifest['files'][$name] ?? null;
            $file = $dir.'/'.$name;
            if (! is_array($info) || ! is_file($file)) {
                throw new EvaluationException("{$name} is missing.");
            }
            if (filesize($file) !== ($info['bytes'] ?? null) || hash_file('sha256', $file) !== ($info['sha256'] ?? null)) {
                throw new EvaluationException("{$name} does not match its SHA-256 in manifest.json.");
            }
        }

        $contributions = self::readEvents($dir.'/events.csv');
        $catalog = json_decode((string) file_get_contents($dir.'/catalog.json'), true);
        if (! is_array($catalog)) {
            throw new EvaluationException('catalog.json is not valid JSON.');
        }

        return new self($dir, $manifest, hash('sha256', $raw), $contributions, $catalog, self::candidateFeatures($catalog));
    }

    public function isSynthetic(): bool
    {
        return (bool) $this->manifest['synthetic'];
    }

    public function keyId(): ?string
    {
        return is_string($this->manifest['pseudonym_key_id'] ?? null) ? $this->manifest['pseudonym_key_id'] : null;
    }

    public function halfLifeDays(): float
    {
        return (float) $this->manifest['settings']['half_life_days'];
    }

    public function minScore(): float
    {
        return (float) $this->manifest['settings']['min_score'];
    }

    /**
     * Distinct events per pseudonym (one event can have several contributions), optionally
     * only those before a time.
     *
     * @return array<string, int>
     */
    public function eventCounts(?int $before = null): array
    {
        $seen = [];
        foreach ($this->contributions as $contribution) {
            if ($before === null || $contribution['at'] < $before) {
                $seen[$contribution['user']][$contribution['seq']] = true;
            }
        }

        return array_map('count', $seen);
    }

    /**
     * @return array{customers: int, events: int, contributions: int, exported_at: string, manifest_sha256: string, synthetic: bool}
     */
    public function summary(): array
    {
        return [
            'customers' => count($this->eventCounts()),
            'events' => array_sum($this->eventCounts()),
            'contributions' => count($this->contributions),
            'exported_at' => (string) $this->manifest['exported_at'],
            'manifest_sha256' => $this->manifestSha256,
            'synthetic' => $this->isSynthetic(),
        ];
    }

    /**
     * @return list<array{seq: int, user: string, at: int, type: string, dimension: string, subject: string, delta: float}>
     */
    private static function readEvents(string $file): array
    {
        $handle = fopen($file, 'rb');
        if ($handle === false) {
            throw new EvaluationException('events.csv could not be read.');
        }

        try {
            if (fgetcsv($handle, escape: '') !== self::COLUMNS) {
                throw new EvaluationException('events.csv has unexpected columns.');
            }

            $contributions = [];
            $previous = null;
            $line = 1;
            while (($row = fgetcsv($handle, escape: '')) !== false) {
                $line++;
                if ($row === [null]) {
                    continue;
                }
                if (count($row) !== 7 || ! preg_match('/^[0-9a-f]{32}$/', (string) $row[1]) || ! in_array($row[4], self::DIMENSIONS, true)
                    || $row[5] === '' || ! is_numeric($row[0]) || ! is_numeric($row[6])) {
                    throw new EvaluationException("events.csv line {$line} is malformed.");
                }
                try {
                    $at = (new DateTimeImmutable((string) $row[2]))->getTimestamp();
                } catch (Throwable) {
                    throw new EvaluationException("events.csv line {$line} is malformed.");
                }
                $contribution = [
                    'seq' => (int) $row[0],
                    'user' => (string) $row[1],
                    'at' => $at,
                    'type' => (string) $row[3],
                    'dimension' => (string) $row[4],
                    'subject' => (string) $row[5],
                    'delta' => (float) $row[6],
                ];
                $key = [$contribution['at'], $contribution['seq']];
                if ($previous !== null && $key < $previous) {
                    throw new EvaluationException('events.csv must be ordered by time, then seq.');
                }
                $previous = $key;
                $contributions[] = $contribution;
            }

            return $contributions;
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param  array<string, mixed>  $catalog
     * @return array<string, true>
     */
    private static function candidateFeatures(array $catalog): array
    {
        $listed = [];
        foreach ($catalog['restaurants'] ?? [] as $restaurant) {
            if (! empty($restaurant['listed'])) {
                $listed[(int) $restaurant['id']] = true;
            }
        }
        $features = [];
        foreach (array_keys($listed) as $id) {
            $features["restaurant:{$id}"] = true;
        }
        foreach ($catalog['menu_items'] ?? [] as $item) {
            if (! empty($item['available']) && isset($listed[(int) $item['restaurant_id']])) {
                $features['menu_item:'.(int) $item['id']] = true;
            }
        }

        return $features;
    }
}
