<?php

namespace App\Services\Chatbot;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * HTTP client for the DineAI AI service (dineai-ml/service, FastAPI on localhost).
 *
 * Never throws: when the service is disabled, slow or down it returns null and the
 * chatbot falls back to the rule-based MessageInterpreter. After a failure the service
 * is skipped for `retry_after` seconds so customers don't each wait for a timeout.
 * Message text is never written to the log.
 */
class AiClient
{
    private const DOWN_KEY = 'chatbot:ai-service-down';

    public function enabled(): bool
    {
        return (bool) config('services.dineai_ai.enabled');
    }

    public function analyze(string $message, string $conversationId): ?AiAnalysis
    {
        if (! $this->enabled() || Cache::has(self::DOWN_KEY)) {
            return null;
        }

        try {
            $response = $this->request()->post('/analyze', [
                'message' => $message,
                'conversation_id' => substr(hash('sha256', $conversationId), 0, 32),
            ]);
        } catch (ConnectionException $error) {
            $this->markDown('unreachable', $error);

            return null;
        } catch (Throwable $error) {
            $this->markDown('error', $error);

            return null;
        }

        if ($response->status() === 422) {
            return null; // the message itself was rejected; the service is fine
        }

        if (! $response->successful() || ! $response->json('success')) {
            $this->markDown('http_'.$response->status());

            return null;
        }

        $analysis = AiAnalysis::fromResponse($response->json());
        if ($analysis === null) {
            $this->markDown('malformed_response');
        }

        return $analysis;
    }

    /**
     * @return array<string, mixed>
     */
    public function health(): array
    {
        if (! $this->enabled()) {
            return ['status' => 'disabled'];
        }

        try {
            $response = $this->request()->get('/health');

            return $response->successful()
                ? ['status' => 'ok'] + $response->json()
                : ['status' => 'unavailable', 'http_status' => $response->status()];
        } catch (Throwable) {
            return ['status' => 'unreachable'];
        }
    }

    private function request()
    {
        $config = config('services.dineai_ai');

        return Http::baseUrl(rtrim($config['url'], '/'))
            ->acceptJson()
            ->asJson()
            ->connectTimeout(min(1.0, $config['timeout']))
            ->timeout($config['timeout'])
            ->withHeaders(array_filter(['X-DineAI-Token' => $config['token']]));
    }

    private function markDown(string $reason, ?Throwable $error = null): void
    {
        Cache::put(self::DOWN_KEY, $reason, now()->addSeconds((int) config('services.dineai_ai.retry_after', 30)));
        Log::warning('DineAI AI service unavailable; using the rule-based interpreter', [
            'reason' => $reason,
            'exception' => $error ? $error::class : null,
        ]);
    }
}
