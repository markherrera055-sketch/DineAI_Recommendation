<?php

namespace App\Exceptions;

use Exception;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Wrong email or password. Rendered like a Laravel validation error on `email`, plus the
 * number of attempts left before the email is locked. Unknown emails get the same
 * response, so it never reveals whether an account exists.
 */
class InvalidLoginException extends Exception implements ShouldntReport
{
    public const MESSAGE = 'These credentials do not match our records.';

    public function __construct(public readonly int $attemptsRemaining)
    {
        parent::__construct(self::MESSAGE);
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'message' => self::MESSAGE,
            'errors' => ['email' => [self::MESSAGE]],
            'attempts_remaining' => $this->attemptsRemaining,
        ], Response::HTTP_UNPROCESSABLE_ENTITY);
    }
}
