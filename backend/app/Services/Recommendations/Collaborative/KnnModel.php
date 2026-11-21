<?php

namespace App\Services\Recommendations\Collaborative;

use InvalidArgumentException;

/**
 * PHP inference for an exported KNN model (model.json from dineai-ml/recommender). Every
 * step mirrors recommender/knn.py `Model` operation for operation (same summation order,
 * same tie-break), so results match Python's to within 1e-12; install refuses a bundle whose
 * self-test differs.
 *
 * Feature vector of a profile (dimension => subject => decayed score):
 *   v[f] = weight[dimension] × log1p(score) for model features, then scaled to unit length.
 * User-based: cosine similarity to every model row (rows are unit vectors), keep rows with
 *   similarity > max(min_similarity, 1e-12) that aren't the caller's own (self tag), ordered by
 *   (−floor(sim × 1e10 + 0.5), row), first k; user[i] = Σ sim × X[n,i] ÷ Σ sim.
 * Item-based: item[i] = Σ over the customer's dishes/restaurants j of v[j] × S[j,i].
 *
 * The profile is the customer's LIVE learned profile, so results follow new behaviour
 * immediately, between retrains.
 */
final class KnnModel
{
    public const EPSILON = 1e-12;

    public const TOLERANCE = 1e-12;

    private const TIE_SCALE = 1e10;

    private const FEATURE_PATTERN = '/^(menu_item|restaurant|category):[^:]{1,64}$/';

    /** @var list<string> */
    private array $features;

    /** @var array<string, int> */
    private array $index;

    /** @var array<string, float> */
    private array $weights;

    /** @var array<int, true> */
    private array $targets;

    /** @var list<list<array{0: int, 1: float}>> */
    private array $rows = [];

    /** @var array<int, list<array{0: int, 1: float}>> feature => [row, value] */
    private array $postings = [];

    /** @var list<list<array{0: int, 1: float}>> */
    private array $locations = [];

    /** @var list<list<array{0: int, 1: float}>> */
    private array $itemLists = [];

    /** @var list<string> */
    private array $municipalities;

    /** @var list<string> */
    private array $selfTags;

    private int $k;

    private float $minSimilarity;

    /** @var array{user: float, item: float} */
    private array $blend;

    /**
     * @param  array<string, mixed>  $manifest
     * @param  array<string, mixed>  $model  decoded model.json
     *
     * @throws InvalidArgumentException when model.json is malformed
     */
    public function __construct(public readonly string $release, public readonly array $manifest, array $model)
    {
        $features = $model['features'] ?? null;
        if (! is_array($features) || ! array_is_list($features)) {
            throw new InvalidArgumentException('features must be a list.');
        }
        foreach ($features as $feature) {
            if (! is_string($feature) || ! preg_match(self::FEATURE_PATTERN, $feature)) {
                throw new InvalidArgumentException('Invalid feature name.');
            }
        }
        $this->features = $features;
        $this->index = array_flip($features);
        if (count($this->index) !== count($features)) {
            throw new InvalidArgumentException('Duplicate feature names.');
        }
        $featureCount = count($features);

        $weights = $model['feature_weights'] ?? null;
        if (! is_array($weights) || $weights === []) {
            throw new InvalidArgumentException('feature_weights is missing.');
        }
        foreach ($weights as $dimension => $weight) {
            if (! in_array($dimension, ['menu_item', 'restaurant', 'category'], true) || ! $this->isNumber($weight) || $weight <= 0) {
                throw new InvalidArgumentException('Invalid feature weight.');
            }
            $this->weights[$dimension] = (float) $weight;
        }

        $this->targets = [];
        foreach ((array) ($model['targets'] ?? []) as $target) {
            if (! is_int($target) || $target < 0 || $target >= $featureCount || ! preg_match('/^(menu_item|restaurant):/', $features[$target])) {
                throw new InvalidArgumentException('Invalid target.');
            }
            $this->targets[$target] = true;
        }

        $this->municipalities = $model['municipalities'] ?? null;
        if (! is_array($this->municipalities) || ! array_is_list($this->municipalities)) {
            throw new InvalidArgumentException('municipalities must be a list.');
        }

        $this->rows = $this->sparse($model['users'] ?? null, $featureCount, 'users');
        foreach ($this->rows as $row => $entries) {
            foreach ($entries as [$feature, $value]) {
                $this->postings[$feature][] = [$row, $value];
            }
        }
        $this->locations = $this->sparse($model['locations'] ?? null, count($this->municipalities), 'locations');
        if (count($this->locations) !== count($this->rows)) {
            throw new InvalidArgumentException('locations must have one row per user.');
        }
        $this->itemLists = $this->sparse($model['item_knn'] ?? null, $featureCount, 'item_knn', sortedIndices: false);
        if (count($this->itemLists) !== $featureCount) {
            throw new InvalidArgumentException('item_knn must have one row per feature.');
        }

        $tags = $model['self_tags'] ?? null;
        if (! is_array($tags) || count($tags) !== count($this->rows)) {
            throw new InvalidArgumentException('self_tags must have one entry per user.');
        }
        foreach ($tags as $tag) {
            if (! is_string($tag) || ! preg_match('/^[0-9a-f]{16}$/', $tag)) {
                throw new InvalidArgumentException('Invalid self tag.');
            }
        }
        $this->selfTags = $tags;

        $k = $model['user_knn']['k'] ?? null;
        $minSimilarity = $model['user_knn']['min_similarity'] ?? null;
        if (! is_int($k) || $k < 1 || ! $this->isNumber($minSimilarity)) {
            throw new InvalidArgumentException('user_knn settings are invalid.');
        }
        $this->k = $k;
        $this->minSimilarity = (float) $minSimilarity;

        $blend = $model['blend'] ?? ['user' => 0.5, 'item' => 0.5];
        $user = is_array($blend) ? ($blend['user'] ?? null) : null;
        $item = is_array($blend) ? ($blend['item'] ?? null) : null;
        if (! $this->isNumber($user) || ! $this->isNumber($item) || $user < 0 || $item < 0 || abs($user + $item - 1) > 1e-9) {
            throw new InvalidArgumentException('blend must be two non-negative shares that add up to 1.');
        }
        $this->blend = ['user' => (float) $user, 'item' => (float) $item];
    }

    /**
     * The user-based/item-based mix chosen on validation data (recommender/evaluate.py
     * `score_methods`); the hybrid ranking blends the two the same way.
     *
     * @return array{user: float, item: float}
     */
    public function blend(): array
    {
        return $this->blend;
    }

    public function rowCount(): int
    {
        return count($this->rows);
    }

    public function featureCount(): int
    {
        return count($this->features);
    }

    public function pseudonymKeyId(): ?string
    {
        $keyId = $this->manifest['dataset']['pseudonym_key_id'] ?? null;

        return is_string($keyId) ? $keyId : null;
    }

    /**
     * @param  array<string, array<int|string, float|int>>  $profile  dimension => subject => score
     * @return array{0: array<int, float>, 1: float} [unit vector (feature => value, ascending), coverage]
     */
    public function vector(array $profile): array
    {
        $raw = [];
        $everything = 0.0;
        $dimensions = array_map('strval', array_keys($profile));
        sort($dimensions, SORT_STRING);
        foreach ($dimensions as $dimension) {
            $weight = $this->weights[$dimension] ?? null;
            if (! $weight || ! is_array($profile[$dimension])) {
                continue;
            }
            $subjects = array_map('strval', array_keys($profile[$dimension]));
            sort($subjects, SORT_STRING);
            foreach ($subjects as $subject) {
                $score = (float) $profile[$dimension][$subject];
                if ($score <= 0) {
                    continue;
                }
                $value = $weight * log1p($score);
                $everything += $value * $value;
                $feature = $this->index[$dimension.':'.$subject] ?? null;
                if ($feature !== null) {
                    $raw[$feature] = $value;
                }
            }
        }

        ksort($raw);
        $total = 0.0;
        foreach ($raw as $value) {
            $total += $value * $value;
        }
        if ($total <= 0) {
            return [[], 0.0];
        }
        $norm = sqrt($total);
        $vector = [];
        foreach ($raw as $feature => $value) {
            $vector[$feature] = $value / $norm;
        }

        return [$vector, $total / $everything];
    }

    /**
     * @param  array<int, float>  $vector  from vector()
     * @return list<array{0: int, 1: float}>
     */
    public function neighbors(array $vector, ?string $selfTag): array
    {
        ksort($vector);
        $similarities = [];
        foreach ($vector as $feature => $weight) {
            foreach ($this->postings[$feature] ?? [] as [$row, $value]) {
                $similarities[$row] = ($similarities[$row] ?? 0.0) + $weight * $value;
            }
        }

        $floor = max($this->minSimilarity, self::EPSILON);
        $found = [];
        foreach ($similarities as $row => $similarity) {
            if ($similarity > $floor && ($selfTag === null || $this->selfTags[$row] !== $selfTag)) {
                $found[] = [$row, $similarity];
            }
        }
        usort($found, fn (array $a, array $b) => [self::tieKey($b[1]), $a[0]] <=> [self::tieKey($a[1]), $b[0]]);

        return array_slice($found, 0, $this->k);
    }

    /**
     * @param  array<string, array<int|string, float|int>>  $profile  dimension => subject => score
     */
    public function recommend(array $profile, ?string $selfTag = null): CollaborativeResult
    {
        [$vector, $coverage] = $this->vector($profile);
        if ($vector === []) {
            return new CollaborativeResult(coverage: $coverage);
        }

        $neighbors = $this->neighbors($vector, $selfTag);
        $user = $contributors = $locations = [];
        if ($neighbors !== []) {
            $total = 0.0;
            foreach ($neighbors as [, $similarity]) {
                $total += $similarity;
            }
            $numerators = $counts = $places = [];
            foreach ($neighbors as [$row, $similarity]) {
                foreach ($this->rows[$row] as [$feature, $value]) {
                    if (isset($this->targets[$feature])) {
                        $numerators[$feature] = ($numerators[$feature] ?? 0.0) + $similarity * $value;
                        $counts[$feature] = ($counts[$feature] ?? 0) + 1;
                    }
                }
                foreach ($this->locations[$row] as [$municipality, $share]) {
                    $places[$municipality] = ($places[$municipality] ?? 0.0) + $similarity * $share;
                }
            }
            ksort($numerators);
            ksort($places);
            foreach ($numerators as $feature => $numerator) {
                $user[$this->features[$feature]] = $numerator / $total;
                $contributors[$this->features[$feature]] = $counts[$feature];
            }
            foreach ($places as $municipality => $numerator) {
                $locations[$this->municipalities[$municipality]] = $numerator / $total;
            }
        }

        $items = [];
        foreach ($vector as $feature => $weight) {
            if (! isset($this->targets[$feature])) {
                continue;
            }
            foreach ($this->itemLists[$feature] as [$item, $similarity]) {
                $items[$item] = ($items[$item] ?? 0.0) + $weight * $similarity;
            }
        }
        ksort($items);
        $itemScores = [];
        foreach ($items as $item => $score) {
            $itemScores[$this->features[$item]] = $score;
        }

        return new CollaborativeResult($neighbors, $user, $contributors, $itemScores, $locations, $coverage);
    }

    /**
     * Run Python's recorded cases and compare: same neighbours in the same order, the same
     * scored features and contributor counts, every number within 1e-12 (relative above 1).
     *
     * @param  list<array<string, mixed>>  $cases
     * @return array{cases: int, failed: int, failures: list<array<string, mixed>>, seconds: float}
     */
    public function selfTest(array $cases): array
    {
        $started = microtime(true);
        $failures = [];
        foreach ($cases as $number => $case) {
            $profile = is_array($case['profile'] ?? null) ? $case['profile'] : [];
            $tag = is_string($case['self_tag'] ?? null) ? $case['self_tag'] : null;
            $problem = $this->difference($this->recommend($profile, $tag)->toArray(), (array) ($case['expected'] ?? []));
            if ($problem !== null) {
                $failures[] = ['case' => $number, 'problem' => $problem];
            }
        }

        return ['cases' => count($cases), 'failed' => count($failures), 'failures' => $failures, 'seconds' => round(microtime(true) - $started, 3)];
    }

    /**
     * @param  array<string, mixed>  $actual
     * @param  array<string, mixed>  $expected
     */
    private function difference(array $actual, array $expected): ?string
    {
        $expectedNeighbors = $expected['neighbors'] ?? null;
        if (! is_array($expectedNeighbors) || count($expectedNeighbors) !== count($actual['neighbors'])) {
            return 'neighbour count';
        }
        foreach ($actual['neighbors'] as $i => [$row, $similarity]) {
            if (($expectedNeighbors[$i][0] ?? null) !== $row || ! self::close($similarity, $expectedNeighbors[$i][1] ?? null)) {
                return "neighbour {$i}";
            }
        }
        foreach (['user', 'item', 'locations'] as $key) {
            $want = (array) ($expected[$key] ?? []);
            if (count($want) !== count($actual[$key])) {
                return "{$key} size";
            }
            foreach ($actual[$key] as $name => $value) {
                if (! array_key_exists($name, $want) || ! self::close($value, $want[$name])) {
                    return "{$key} {$name}";
                }
            }
        }
        if ((array) ($expected['contributors'] ?? []) != $actual['contributors']) {
            return 'contributors';
        }

        return self::close($actual['coverage'], $expected['coverage'] ?? null) ? null : 'coverage';
    }

    public static function close(float $actual, mixed $expected): bool
    {
        return (is_float($expected) || is_int($expected))
            && abs($actual - $expected) <= self::TOLERANCE * max(1.0, abs((float) $expected));
    }

    public static function tieKey(float $similarity): int
    {
        return (int) floor($similarity * self::TIE_SCALE + 0.5);
    }

    private function isNumber(mixed $value): bool
    {
        return (is_float($value) || is_int($value)) && is_finite((float) $value);
    }

    /**
     * Decode a CSR block {indptr, indices, values} into rows of [index, value].
     *
     * @return list<list<array{0: int, 1: float}>>
     */
    private function sparse(mixed $block, int $width, string $name, bool $sortedIndices = true): array
    {
        $indptr = $block['indptr'] ?? null;
        $indices = $block['indices'] ?? null;
        $values = $block['values'] ?? null;
        if (! is_array($indptr) || ! is_array($indices) || ! is_array($values) || $indptr === [] || $indptr[0] !== 0
            || count($indices) !== count($values) || end($indptr) !== count($indices)) {
            throw new InvalidArgumentException("{$name} is not a valid sparse matrix.");
        }
        $rows = [];
        for ($row = 0, $last = count($indptr) - 1; $row < $last; $row++) {
            $from = $indptr[$row];
            $to = $indptr[$row + 1];
            if (! is_int($from) || ! is_int($to) || $to < $from) {
                throw new InvalidArgumentException("{$name} has an invalid row pointer.");
            }
            $entries = [];
            $previous = -1;
            for ($p = $from; $p < $to; $p++) {
                $index = $indices[$p];
                $value = $values[$p];
                if (! is_int($index) || $index < 0 || $index >= $width || ! $this->isNumber($value) || ($sortedIndices && $index <= $previous)) {
                    throw new InvalidArgumentException("{$name} has an invalid entry.");
                }
                $previous = $index;
                $entries[] = [$index, (float) $value];
            }
            $rows[] = $entries;
        }

        return $rows;
    }
}
