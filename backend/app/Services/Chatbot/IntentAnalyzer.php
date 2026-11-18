<?php

namespace App\Services\Chatbot;

use App\Exceptions\AssistantUnavailableException;

/**
 * Understands one chat message with the trained intent model.
 */
interface IntentAnalyzer
{
    /**
     * The model's analysis, or null only when the model is deliberately disabled
     * (services.dineai_ai.enabled = false selects the rule-based interpreter).
     *
     * @throws AssistantUnavailableException when the model is enabled but can't be used;
     *                                       there is no silent fallback to rules
     */
    public function analyze(string $message, string $conversationId): ?AiAnalysis;
}
