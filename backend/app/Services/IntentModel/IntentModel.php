<?php

namespace App\Services\IntentModel;

/**
 * One verified, loaded release of the trained intent model: the PHP equivalent of
 * dineai-ml/service/analyzer.py IntentAnalyzer.analyze(), returning the same fields the
 * FastAPI service returned, so Laravel's AiAnalysis and ChatbotService are unchanged.
 */
final class IntentModel
{
    /** Words pointing back at results already shown (analyzer._REFERENCE). */
    private const REFERENCE = '\b(that|those|these|it|they|them|their|there|the (first|second|third|last|top) one|which one|'
        .'the two|both|yun|yon|iyon|iyan|yan|nila|sila|kanila|dun|doon|diyan|dyan|yung una|yung pangalawa|'
        .'pangatlo|dalawa|ano pa|iba pa|more|others?)\b';

    /** analyzer._COMPARATIVE */
    private const COMPARATIVE = '\b(cheaper|cheapest|more affordable|mas mura|pinakamura|pinaka ?mura|better|best|highest|lowest|'
        .'closer|closest|nearest|mas malapit|pinakamalapit|mas masarap|pinakamasarap|mas mataas|pinakamataas|'
        .'which (one|is|has)|alin)\b';

    /** Probability tolerance for the install self-test (another server's libm may differ in the last bits). */
    public const SELFTEST_PROBABILITY_TOLERANCE = 1e-9;

    /**
     * @param  array<string, mixed>  $manifest
     */
    public function __construct(
        public readonly string $release,
        public readonly array $manifest,
        private IntentClassifier $classifier,
        private TextCleaner $cleaner,
        private EntityExtractor $entities,
    ) {}

    public function version(): string
    {
        return (string) $this->manifest['version'];
    }

    public function classifier(): IntentClassifier
    {
        return $this->classifier;
    }

    /**
     * IntentAnalyzer.analyze(): intent, confidence, acceptance, alternatives, language,
     * entities and follow-up signals. The message text is never stored or logged.
     *
     * @return array{intent: string, confidence: float, accepted: bool, alternatives: list<array{intent: string, confidence: float}>, language: string, entities: array<string, mixed>, signals: array{references_previous: bool, comparative: bool, short_fragment: bool}, processing_ms: float, probabilities: list<float>}
     */
    public function analyze(string $message): array
    {
        $started = hrtime(true);
        $prediction = $this->classifier->predict($message);
        $entities = $this->entities->extract($message);

        $py = $this->cleaner->python();
        $lowered = PythonText::lower($message);
        $words = $py->findAll("[\\w₱'-]+", $lowered);

        return [
            'intent' => $prediction['intent'],
            'confidence' => $prediction['confidence'],
            'accepted' => $prediction['accepted'],
            'alternatives' => $prediction['alternatives'],
            'language' => $this->cleaner->detectLanguage($message),
            'entities' => $entities,
            'signals' => [
                'references_previous' => $py->search(self::REFERENCE, $lowered) !== null,
                'comparative' => $py->search(self::COMPARATIVE, $lowered) !== null,
                'short_fragment' => count($words) <= 4,
            ],
            'processing_ms' => PythonText::round((hrtime(true) - $started) / 1e6, 2),
            'probabilities' => $prediction['probabilities'],
        ];
    }

    /**
     * Differences between this release's output and Python's expected output for one message.
     *
     * @param  array<string, mixed>  $expected  a golden/self-test "expected" record
     * @param  array<string, mixed>  $actual  analyze() output
     * @return list<string> empty when they agree
     */
    public static function differences(array $expected, array $actual, float $tolerance): array
    {
        $differences = [];
        foreach (['intent', 'confidence', 'accepted', 'alternatives', 'language', 'entities', 'signals'] as $field) {
            if (self::normalize($expected[$field] ?? null) !== self::normalize($actual[$field] ?? null)) {
                $differences[] = $field;
            }
        }

        $expectedProbabilities = $expected['probabilities'] ?? [];
        $actualProbabilities = $actual['probabilities'] ?? [];
        if (count($expectedProbabilities) !== count($actualProbabilities)) {
            $differences[] = 'probabilities';
        } else {
            foreach ($expectedProbabilities as $i => $probability) {
                if (abs((float) $probability - (float) $actualProbabilities[$i]) > $tolerance) {
                    $differences[] = 'probabilities';
                    break;
                }
            }
        }

        return $differences;
    }

    /** JSON numbers decode as int or float; compare them as floats. */
    private static function normalize(mixed $value): mixed
    {
        return match (true) {
            is_int($value), is_float($value) => (float) $value,
            is_array($value) => array_map(self::normalize(...), $value),
            default => $value,
        };
    }

    /**
     * Run the bundle's self-test cases (Python's exact outputs).
     *
     * @param  list<array<string, mixed>>  $cases
     * @return array{cases: int, failed: int, failures: list<array{index: int, fields: list<string>}>, seconds: float}
     */
    public function selfTest(array $cases, float $tolerance = self::SELFTEST_PROBABILITY_TOLERANCE): array
    {
        $started = hrtime(true);
        $failures = [];
        foreach ($cases as $index => $case) {
            $fields = self::differences($case['expected'], $this->analyze((string) $case['text']), $tolerance);
            if ($fields !== []) {
                $failures[] = ['index' => $index, 'fields' => $fields];
            }
        }

        return [
            'cases' => count($cases),
            'failed' => count($failures),
            'failures' => array_slice($failures, 0, 20),
            'seconds' => round((hrtime(true) - $started) / 1e9, 2),
        ];
    }
}
