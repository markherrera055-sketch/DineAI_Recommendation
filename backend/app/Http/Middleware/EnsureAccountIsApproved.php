<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureAccountIsApproved
{
    /**
     * Block pending, rejected and suspended accounts. The status is read from the
     * database on every request, so a suspension takes effect immediately.
     *
     * The `account_status` field lets the frontend send the user to their status page.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null || ! $user->isApproved()) {
            return response()->json([
                'message' => 'Your account does not have access to this area yet.',
                'account_status' => $user?->status->value,
            ], Response::HTTP_FORBIDDEN);
        }

        return $next($request);
    }
}
