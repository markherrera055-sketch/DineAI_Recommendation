<?php

namespace App\Services\IntentModel;

/**
 * The trained DineAI intent classifier, evaluated in PHP from its exported parameters.
 *
 * Reproduces, operation for operation, what scikit-learn 1.9 does for the deployed pipeline:
 *
 *   clean_text → FeatureUnion[ TfidfVectorizer(word, 1-2 grams), TfidfVectorizer(char_wb, 2-5 grams) ]
 *     tf = 1 + ln(count), × idf, L2-normalised per vectorizer, word columns first
 *   → CalibratedClassifierCV(LinearSVC, method="sigmoid", cv=3)
 *     per fold: decision_c = Σ x_j·w_jc + intercept_c;  p_c = 1 / (1 + exp(a_c·decision_c + b_c));
 *     p normalised to sum 1 (NumPy pairwise sum), then averaged over the folds.
 *
 * The weights stay on disk (weights.bin, float64 little-endian); only the rows of the
 * features present in a message are read, typically ~115 of 21,219.
 */
final class IntentClassifier
{
    private int $rowBytes;

    private int $featureCount;

    /**
     * @param  list<string>  $classes
     * @param  list<array{intercept: list<float>, a: list<float>, b: list<float>}>  $folds
     * @param  array<string, int>  $wordVocabulary
     * @param  array<string, int>  $charVocabulary
     */
    public function __construct(
        private TextCleaner $cleaner,
        private array $classes,
        private float $threshold,
        private array $folds,
        private array $wordVocabulary,
        private array $charVocabulary,
        private int $wordFeatures,
        private int $doublesPerRow,
        private string $weightsPath,
    ) {
        $this->rowBytes = $doublesPerRow * 8;
        $this->featureCount = $wordFeatures + count($charVocabulary);
    }

    /** @return list<string> */
    public function classes(): array
    {
        return $this->classes;
    }

    public function threshold(): float
    {
        return $this->threshold;
    }

    /**
     * Calibrated class probabilities, in the order of classes().
     *
     * @return list<float>
     */
    public function probabilities(string $message): array
    {
        $document = PythonText::lower($this->cleaner->clean($message));
        $features = $this->wordFeatures($document) + $this->charFeatures($document);
        ksort($features);

        $rows = $this->readRows(array_keys($features));
        $classCount = count($this->classes);
        $mean = array_fill(0, $classCount, 0.0);

        foreach ($this->folds as $k => $fold) {
            $offset = 1 + $k * $classCount;
            $probabilities = [];
            for ($c = 0; $c < $classCount; $c++) {
                $sum = 0.0;
                foreach ($features as $j => $value) {
                    $sum += $value * $rows[$j][$offset + $c];
                }
                $decision = $sum + $fold['intercept'][$c];
                $probabilities[] = 1.0 / (1.0 + exp($fold['a'][$c] * $decision + $fold['b'][$c]));
            }

            $denominator = self::pairwiseSum($probabilities);
            for ($c = 0; $c < $classCount; $c++) {
                $p = $denominator != 0.0 ? $probabilities[$c] / $denominator : 1.0 / $classCount;
                if ($p > 1.0 && $p <= 1.0 + 1e-5) {
                    $p = 1.0;
                }
                $mean[$c] += $p;
            }
        }

        $folds = count($this->folds);

        return array_map(fn (float $total) => $total / $folds, $mean);
    }

    /**
     * IntentAnalyzer.predict(): best intent, rounded confidence, acceptance and the next three.
     *
     * @return array{intent: string, confidence: float, accepted: bool, alternatives: list<array{intent: string, confidence: float}>, probabilities: list<float>}
     */
    public function predict(string $message): array
    {
        $probabilities = $this->probabilities($message);
        $order = self::descendingOrder($probabilities);
        $best = $order[0];

        return [
            'intent' => $this->classes[$best],
            'confidence' => PythonText::round($probabilities[$best], 4),
            'accepted' => $probabilities[$best] >= $this->threshold,
            'alternatives' => array_map(fn (int $i) => [
                'intent' => $this->classes[$i],
                'confidence' => PythonText::round($probabilities[$i], 4),
            ], array_slice($order, 1, 3)),
            'probabilities' => $probabilities,
        ];
    }

    /**
     * Word unigrams and bigrams of TfidfVectorizer(token_pattern=r"(?u)\b\w\w+\b").
     *
     * @return array<int, float> feature index => L2-normalised tf-idf
     */
    private function wordFeatures(string $document): array
    {
        $tokens = $this->cleaner->python()->findAll('\b\w\w+\b', $document);
        $counts = [];
        foreach ($tokens as $i => $token) {
            $counts[$token] = ($counts[$token] ?? 0) + 1;
            if ($i > 0) {
                $bigram = $tokens[$i - 1].' '.$token;
                $counts[$bigram] = ($counts[$bigram] ?? 0) + 1;
            }
        }

        return $this->tfidf($counts, $this->wordVocabulary, 0);
    }

    /**
     * Character n-grams of TfidfVectorizer(analyzer="char_wb", ngram_range=(2, 5)), counted
     * in code points exactly like sklearn's _char_wb_ngrams().
     *
     * @return array<int, float>
     */
    private function charFeatures(string $document): array
    {
        $document = $this->cleaner->python()->sub('\s\s+', ' ', $document);
        $counts = [];
        foreach (PythonText::split($document) as $word) {
            $chars = mb_str_split(' '.$word.' ', 1, 'UTF-8');
            $length = count($chars);
            for ($n = 2; $n <= 5; $n++) {
                $offset = 0;
                $gram = implode('', array_slice($chars, $offset, $n));
                $counts[$gram] = ($counts[$gram] ?? 0) + 1;
                while ($offset + $n < $length) {
                    $offset++;
                    $gram = implode('', array_slice($chars, $offset, $n));
                    $counts[$gram] = ($counts[$gram] ?? 0) + 1;
                }
                if ($offset === 0) {
                    break;
                }
            }
        }

        return $this->tfidf($counts, $this->charVocabulary, $this->wordFeatures);
    }

    /**
     * @param  array<string|int, int>  $counts
     * @param  array<string|int, int>  $vocabulary
     * @return array<int, float>
     */
    private function tfidf(array $counts, array $vocabulary, int $base): array
    {
        $indexes = [];
        foreach ($counts as $term => $count) {
            if (isset($vocabulary[$term])) {
                $indexes[$base + $vocabulary[$term]] = $count;
            }
        }
        if ($indexes === []) {
            return [];
        }
        ksort($indexes);

        $idf = $this->readRows(array_keys($indexes));
        $values = [];
        $squares = 0.0;
        foreach ($indexes as $j => $count) {
            $value = (log($count) + 1.0) * $idf[$j][0];
            $values[$j] = $value;
            $squares += $value * $value;
        }
        $norm = sqrt($squares);
        if ($norm == 0.0) {
            return [];
        }
        foreach ($values as $j => $value) {
            $values[$j] = $value / $norm;
        }

        return $values;
    }

    /** @var array<int, list<float>> rows read during this request */
    private array $rowCache = [];

    /**
     * Read the idf and weights of the given features from weights.bin.
     *
     * @param  list<int>  $features  sorted ascending
     * @return array<int, list<float>> 0-based: [0] = idf, [1 + k*C + c] = weight of fold k, class c
     */
    private function readRows(array $features): array
    {
        $missing = array_values(array_filter($features, fn (int $j) => ! isset($this->rowCache[$j])));
        if ($missing !== []) {
            $handle = @fopen($this->weightsPath, 'rb');
            if ($handle === false) {
                throw new ModelUnavailableException(ModelUnavailableException::FILE_UNREADABLE, 'weights.bin could not be opened.');
            }
            try {
                foreach ($missing as $j) {
                    if ($j < 0 || $j >= $this->featureCount) {
                        throw new ModelUnavailableException(ModelUnavailableException::INVALID_DATA, "Feature index {$j} is out of range.");
                    }
                    if (fseek($handle, $j * $this->rowBytes) !== 0) {
                        throw new ModelUnavailableException(ModelUnavailableException::FILE_UNREADABLE, 'weights.bin seek failed.');
                    }
                    $bytes = fread($handle, $this->rowBytes);
                    if ($bytes === false || strlen($bytes) !== $this->rowBytes) {
                        throw new ModelUnavailableException(ModelUnavailableException::FILE_UNREADABLE, 'weights.bin is truncated.');
                    }
                    $this->rowCache[$j] = array_values(unpack('e'.$this->doublesPerRow, $bytes));
                }
            } finally {
                fclose($handle);
            }
            // Bound memory in long-running processes (queue workers, CLI).
            if (count($this->rowCache) > 4096) {
                $this->rowCache = array_intersect_key($this->rowCache, array_flip($features));
            }
        }

        return array_intersect_key($this->rowCache, array_flip($features));
    }

    /**
     * numpy.sum over a contiguous float64 row (pairwise summation; n ≤ 128 uses 8 accumulators).
     *
     * @param  list<float>  $values
     */
    public static function pairwiseSum(array $values): float
    {
        $n = count($values);
        if ($n < 8) {
            $sum = -0.0;
            foreach ($values as $value) {
                $sum += $value;
            }

            return $sum;
        }
        if ($n > 128) {
            $half = intdiv($n, 2);
            $half -= $half % 8;

            return self::pairwiseSum(array_slice($values, 0, $half)) + self::pairwiseSum(array_slice($values, $half));
        }

        $r = array_slice($values, 0, 8);
        $i = 8;
        for (; $i < $n - ($n % 8); $i += 8) {
            for ($k = 0; $k < 8; $k++) {
                $r[$k] += $values[$i + $k];
            }
        }
        $sum = (($r[0] + $r[1]) + ($r[2] + $r[3])) + (($r[4] + $r[5]) + ($r[6] + $r[7]));
        for (; $i < $n; $i++) {
            $sum += $values[$i];
        }

        return $sum;
    }

    /**
     * probabilities.argsort()[::-1]: highest first; equal values keep NumPy's order
     * (reversed ascending order, so the later class comes first).
     *
     * @param  list<float>  $probabilities
     * @return list<int>
     */
    private static function descendingOrder(array $probabilities): array
    {
        $order = array_keys($probabilities);
        usort($order, fn (int $a, int $b) => [$probabilities[$a], $a] <=> [$probabilities[$b], $b]);

        return array_reverse($order);
    }
}
