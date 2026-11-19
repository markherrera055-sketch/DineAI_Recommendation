<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\Exceptions\MissingAbilityException;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

class EnsureTokenHasAbility
{
    /**
     * Allow a request made with a personal API token only when the token has at least one
     * of the given abilities (App\Enums\TokenAbility). Requests from the React app (session
     * cookie) are not limited by abilities: their access is decided by the role and
     * account-status middleware alone, as before tokens existed.
     *
     * Usage: ->middleware('ability:menu-items:own:update')
     *
     * @param  Closure(Request): (Response)  $next
     *
     * @throws MissingAbilityException
     */
    public function handle(Request $request, Closure $next, string ...$abilities): Response
    {
        $token = $request->user()?->currentAccessToken();

        if ($token instanceof PersonalAccessToken && ! collect($abilities)->contains(fn (string $ability) => $token->can($ability))) {
            throw new MissingAbilityException($abilities);
        }

        return $next($request);
    }
}
