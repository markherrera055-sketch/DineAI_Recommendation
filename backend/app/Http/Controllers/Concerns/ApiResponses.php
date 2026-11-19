<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * JSON responses that are not an Eloquent API Resource, in the shape the frontend already
 * reads everywhere: a human-readable `message` next to the payload's own top-level keys,
 * and a validation-style `errors` object on failures.
 *
 * Resource responses keep using JsonResource::additional(['message' => ...]).
 */
trait ApiResponses
{
    /**
     * HTTP 200 with a message and optional payload keys.
     *
     * @param  array<string, mixed>  $data
     */
    protected function ok(string $message, array $data = []): JsonResponse
    {
        return $this->success($message, $data);
    }

    /**
     * HTTP 201 for a newly created resource.
     *
     * @param  array<string, mixed>  $data
     */
    protected function created(string $message, array $data = []): JsonResponse
    {
        return $this->success($message, $data, Response::HTTP_CREATED);
    }

    /**
     * A successful response with any 2xx status code.
     *
     * @param  array<string, mixed>  $data
     */
    protected function success(string $message, array $data = [], int $status = Response::HTTP_OK): JsonResponse
    {
        return response()->json([...$data, 'message' => $message], $status);
    }

    /**
     * An error response. `errors` follows Laravel's validation format (field => messages).
     *
     * @param  array<string, list<string>>  $errors
     */
    protected function error(string $message, int $status, array $errors = []): JsonResponse
    {
        return response()->json(
            $errors === [] ? ['message' => $message] : ['message' => $message, 'errors' => $errors],
            $status,
        );
    }
}
