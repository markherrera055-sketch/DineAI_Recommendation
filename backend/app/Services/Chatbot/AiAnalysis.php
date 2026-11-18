<?php

namespace App\Services\Chatbot;

/**
 * What the DineAI AI service understood from one message: the model's intent and
 * confidence, the language, rule-extracted entities and follow-up signals.
 */
final readonly class AiAnalysis
{
    /**
     * @param  list<array{intent: string, confidence: float}>  $alternatives
     * @param  array<string, mixed>  $entities
     * @param  array{references_previous?: bool, comparative?: bool, short_fragment?: bool}  $signals
     */
    public function __construct(
        public string $intent,
        public float $confidence,
        public bool $accepted,
        public array $alternatives,
        public string $language,
        public array $entities,
        public array $signals,
        public float $processingMs,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromResponse(array $payload): ?self
    {
        if (! isset($payload['intent'], $payload['confidence'], $payload['entities']) || ! is_array($payload['entities'])) {
            return null;
        }

        return new self(
            intent: (string) $payload['intent'],
            confidence: (float) $payload['confidence'],
            accepted: (bool) ($payload['accepted'] ?? true),
            alternatives: $payload['alternatives'] ?? [],
            language: in_array($payload['language'] ?? null, ['English', 'Tagalog', 'Taglish'], true) ? $payload['language'] : 'English',
            entities: $payload['entities'],
            signals: $payload['signals'] ?? [],
            processingMs: (float) ($payload['processing_ms'] ?? 0),
        );
    }

    public function entity(string $key, mixed $default = null): mixed
    {
        return $this->entities[$key] ?? $default;
    }

    public function signal(string $key): bool
    {
        return (bool) ($this->signals[$key] ?? false);
    }
}
