<?php

namespace App\Services\Chatbot;

use App\Exceptions\AssistantUnavailableException;
use App\Services\IntentModel\ModelStore;
use App\Services\IntentModel\ModelUnavailableException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Runs the trained intent model inside Laravel (no Python service) from the active,
 * checksum-verified release in the ModelStore.
 *
 * If the release is missing, damaged, tampered with or incompatible, the request is
 * refused with AssistantUnavailableException. The technical cause is logged at most once
 * a minute per cause, never with the customer's message.
 */
class LocalModelAnalyzer implements IntentAnalyzer
{
    private const LOG_EVERY_SECONDS = 60;

    public function __construct(private ModelStore $store) {}

    public function analyze(string $message, string $conversationId): ?AiAnalysis
    {
        if (! config('services.dineai_ai.enabled')) {
            return null;
        }

        try {
            $model = $this->store->active();
            $analysis = AiAnalysis::fromResponse($model->analyze($message));
        } catch (ModelUnavailableException $error) {
            $this->report($error->reason, $error->getMessage(), $error);
            throw new AssistantUnavailableException($error->reason);
        } catch (Throwable $error) {
            $this->report('runtime_error', 'The model raised an unexpected error.', $error);
            throw new AssistantUnavailableException('runtime_error');
        }

        if ($analysis === null) {
            $this->report('invalid_output', 'The model returned an incomplete analysis.');
            throw new AssistantUnavailableException('invalid_output');
        }

        return $analysis;
    }

    private function report(string $reason, string $detail, ?Throwable $error = null): void
    {
        try {
            if (! Cache::add("dineai:intent-model:logged:{$reason}", true, self::LOG_EVERY_SECONDS)) {
                return;
            }
        } catch (Throwable) {
            // Without a cache every occurrence is logged; still never the message text.
        }

        $channel = config('dineai.intent_model.log_channel');
        $logger = $channel ? Log::channel($channel) : Log::getFacadeRoot();
        $logger->critical('DineAI intent model unavailable; chatbot messages are refused until it is fixed.', [
            'reason' => $reason,
            'detail' => $detail,
            'exception' => $error ? $error::class : null,
            'previous' => $error?->getPrevious() ? $error->getPrevious()::class : null,
            'model_store' => basename($this->store->root()),
        ]);
    }
}
