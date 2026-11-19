<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    /** One year, the usual HSTS lifetime. */
    private const HSTS_MAX_AGE = 31536000;

    /**
     * Baseline browser security headers for every API response.
     *
     * The API only answers JSON (plus the /up health page), so nothing it serves needs to be
     * framed or content-sniffed. HSTS is only sent over HTTPS in production, so local HTTP
     * development is never pinned to HTTPS. Headers a response already set are kept.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $headers = [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
        ];

        if ($request->isSecure() && app()->isProduction()) {
            $headers['Strict-Transport-Security'] = 'max-age='.self::HSTS_MAX_AGE;
        }

        foreach ($headers as $name => $value) {
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        return $response;
    }
}
