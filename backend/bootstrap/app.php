<?php

use App\Http\Middleware\EnsureAccountIsApproved;
use App\Http\Middleware\EnsureTokenHasAbility;
use App\Http\Middleware\EnsureUserHasRole;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laravel\Sanctum\Exceptions\MissingAbilityException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->statefulApi();

        // Which proxies are trusted comes from TRUSTED_PROXIES (config/trustedproxy.php; none by
        // default). Even from a trusted proxy, only the client IP, scheme and port are accepted:
        // X-Forwarded-Host could otherwise make generated URLs point at a host the client chose.
        $middleware->trustProxies(headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PROTO);

        // Outside local development, only answer requests addressed to APP_URL's host (or its
        // subdomains). On shared hosting the API folder can also be reachable through the main
        // domain; this refuses those requests (HTTP 400) and any forged Host header.
        $middleware->trustHosts();

        $middleware->append(SecurityHeaders::class);

        $middleware->alias([
            'role' => EnsureUserHasRole::class,
            'approved' => EnsureAccountIsApproved::class,
            // API token abilities (App\Enums\TokenAbility). Session requests always pass.
            'ability' => EnsureTokenHasAbility::class,
        ]);

        $middleware->redirectGuestsTo(fn () => rtrim(config('app.frontend_url'), '/').'/login');
        $middleware->redirectUsersTo(fn () => rtrim(config('app.frontend_url'), '/'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $wantsJson = fn (Request $request) => $request->is('api/*') || $request->expectsJson();

        $exceptions->shouldRenderJsonWhen($wantsJson);

        // A missing record (findOrFail, route model binding) would otherwise be reported as
        // "No query results for model [App\Models\User] 5", exposing internal class names.
        $exceptions->render(function (NotFoundHttpException $e, Request $request) use ($wantsJson) {
            $missing = $e->getPrevious();

            if ($missing instanceof ModelNotFoundException && $wantsJson($request)) {
                $resource = Str::of(class_basename($missing->getModel()))->snake(' ')->toString();

                return response()->json(['message' => "The requested {$resource} was not found."], Response::HTTP_NOT_FOUND);
            }
        });

        // An API token without the ability a route needs (App\Enums\TokenAbility).
        $exceptions->render(function (AccessDeniedHttpException $e, Request $request) use ($wantsJson) {
            $missing = $e->getPrevious();

            if ($missing instanceof MissingAbilityException && $wantsJson($request)) {
                return response()->json([
                    'message' => 'This API token does not have the ability needed for this request.',
                    'required_abilities' => array_values($missing->abilities()),
                ], Response::HTTP_FORBIDDEN);
            }
        });
    })->create();
