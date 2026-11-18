<?php

namespace App\Exceptions;

use Exception;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The chatbot refuses to answer because the trained intent model (or the AI service) is
 * unavailable. It never falls back to rule-based intent guessing. The technical cause is
 * logged where it happens (without the customer's message); customers only see this
 * friendly, generic message.
 */
class AssistantUnavailableException extends Exception implements ShouldntReport
{
    public const MESSAGE = 'The DineAI assistant is temporarily unavailable. Please try again in a few minutes.';

    public const RETRY_AFTER_SECONDS = 60;

    public function __construct(public readonly string $reason)
    {
        parent::__construct(self::MESSAGE);
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'message' => self::MESSAGE,
            'code' => 'assistant_unavailable',
        ], Response::HTTP_SERVICE_UNAVAILABLE, ['Retry-After' => (string) self::RETRY_AFTER_SECONDS]);
    }
}
