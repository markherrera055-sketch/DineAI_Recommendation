<?php

/*
|--------------------------------------------------------------------------
| Trusted Proxies
|--------------------------------------------------------------------------
|
| Read by Laravel's TrustProxies middleware on every request. Only requests that arrive
| FROM one of these addresses may set the client IP and scheme through X-Forwarded-For,
| X-Forwarded-Proto and X-Forwarded-Port (X-Forwarded-Host is never trusted; see
| bootstrap/app.php). The client IP drives the per-IP rate limits, such as the login
| limiter, so trusting the wrong source lets anyone pick their own IP.
|
| TRUSTED_PROXIES is a comma-separated list of IP addresses or CIDR ranges, e.g. the
| published egress ranges of a CDN placed in front of the API. Leave it empty when the
| web server receives visitors directly (the default; Hostinger shared hosting without
| the CDN). Wildcards ("*", "**") and "REMOTE_ADDR" would trust every client and are
| ignored on purpose, as is anything that isn't a valid IP address or range.
|
*/

$trustedProxies = array_values(array_filter(
    array_map(trim(...), explode(',', (string) env('TRUSTED_PROXIES', ''))),
    function (string $entry): bool {
        [$address, $prefix] = array_pad(explode('/', $entry, 2), 2, null);
        $version = filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? 32 : (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? 128 : null);

        if ($version === null) {
            return false;
        }

        return $prefix === null || (ctype_digit($prefix) && (int) $prefix <= $version);
    },
));

return [

    'proxies' => $trustedProxies === [] ? null : $trustedProxies,

];
