<#
.SYNOPSIS
    Checks the live DineAI site from the outside (routing, security, caching). Read-only.

.DESCRIPTION
    Runs anywhere with curl.exe (built into Windows 10/11). It only sends GET requests: it never
    signs in, writes data or changes anything. Exit code 1 when any check fails.

    Verifies that React answers its routes, that /api, /sanctum and /up reach Laravel (never
    index.html), that private files are refused, and that assets are cached correctly.

.EXAMPLE
    powershell -ExecutionPolicy Bypass -File deploy\windows\verify-production.ps1
.EXAMPLE
    powershell -ExecutionPolicy Bypass -File deploy\windows\verify-production.ps1 -ConnectTo 203.0.113.10:443
    (203.0.113.10 = the server IP shown in hPanel: checks the server before DNS points at it)
#>
[CmdletBinding()]
param(
    [string]$SiteUrl = 'https://dineai.site',
    # For a local rehearsal over plain HTTP: skip the HTTPS/www redirect and HSTS checks
    # (requests then carry X-Forwarded-Proto: https so the HTTPS redirect stays out of the way).
    [switch]$SkipHttpsChecks,
    # Send every request to this server:port instead of the address DNS gives (curl --connect-to).
    [string]$ConnectTo
)

$ErrorActionPreference = 'Stop'
Set-StrictMode -Version Latest
$SiteUrl = $SiteUrl.TrimEnd('/')
$tmp = Join-Path ([IO.Path]::GetTempPath()) ("dineai-verify-" + [guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Path $tmp | Out-Null
$script:failures = 0
$script:warnings = 0

function Invoke-Request([string]$Url, [string[]]$Headers = @()) {
    $body = Join-Path $tmp 'body'
    $head = Join-Path $tmp 'head'
    $curlArgs = @('-s', '-o', $body, '-D', $head, '-w', '%{http_code}', '--max-time', '20')
    foreach ($h in $Headers) { $curlArgs += @('-H', $h) }
    if ($SkipHttpsChecks) { $curlArgs += @('-H', 'X-Forwarded-Proto: https') }
    if ($ConnectTo) { $curlArgs += @('--connect-to', "::$ConnectTo") }
    $code = & curl.exe @curlArgs $Url
    [pscustomobject]@{
        Status  = [int]$code
        Headers = if (Test-Path $head) { [IO.File]::ReadAllText($head) } else { '' }
        Body    = if (Test-Path $body) { [IO.File]::ReadAllText($body) } else { '' }
    }
}

function Test-Check {
    param(
        [string]$Name, [string]$Path, [int[]]$Status, [string[]]$Headers = @(),
        [string]$HeaderMatch, [string]$BodyMatch, [string]$BodyNotMatch, [switch]$WarnOnly, [string]$Url
    )
    $target = if ($Url) { $Url } else { "$SiteUrl$Path" }
    $r = Invoke-Request $target $Headers
    $problems = @()
    if ($Status -notcontains $r.Status) { $problems += "HTTP $($r.Status), expected $($Status -join ' or ')" }
    if ($HeaderMatch -and $r.Headers -notmatch $HeaderMatch) { $problems += "headers do not match /$HeaderMatch/" }
    if ($BodyMatch -and $r.Body -notmatch $BodyMatch) { $problems += "body does not match /$BodyMatch/" }
    if ($BodyNotMatch -and $r.Body -match $BodyNotMatch) { $problems += "body matches /$BodyNotMatch/" }
    if (-not $problems) {
        Write-Host ("  PASS  {0,-46} {1}" -f $Name, $r.Status) -ForegroundColor Green
    } elseif ($WarnOnly) {
        $script:warnings++
        Write-Host ("  WARN  {0,-46} {1}" -f $Name, ($problems -join '; ')) -ForegroundColor Yellow
    } else {
        $script:failures++
        Write-Host ("  FAIL  {0,-46} {1}" -f $Name, ($problems -join '; ')) -ForegroundColor Red
    }
    return $r
}

$json = 'Accept: application/json'
$spa = '<div id="root"'

Write-Host "`nDineAI production checks for $SiteUrl`n"
Write-Host 'React (static files and client-side routes)'
$indexPage = Test-Check 'GET / -> React index.html' '/' 200 -BodyMatch $spa -HeaderMatch '(?im)^cache-control:.*no-cache'
foreach ($route in '/explore', '/restaurants/12', '/admin/dashboard', '/login') {
    [void](Test-Check "GET $route -> React (deep link)" $route 200 -BodyMatch $spa)
}
[void](Test-Check 'Security headers on pages' '/' 200 -HeaderMatch '(?im)^x-content-type-options:\s*nosniff')

$asset = [regex]::Match($indexPage.Body, '/assets/[^"'' ]+\.js').Value
if ($asset) {
    [void](Test-Check "GET $asset" $asset 200 -HeaderMatch '(?im)^cache-control:.*immutable' -BodyNotMatch 'https?://((localhost|0\.0\.0\.0|\[::1\]):[0-9]+|127\.0\.0\.1|[A-Za-z0-9-]+\.test([:/"`'']|$))')
} else {
    $script:failures++
    Write-Host '  FAIL  No /assets/*.js script found in index.html' -ForegroundColor Red
}
[void](Test-Check 'Missing asset -> 404 (not index.html)' '/assets/does-not-exist-12345678.js' 404)

Write-Host "`nInstallable app (PWA)"
[void](Test-Check 'GET /manifest.webmanifest' '/manifest.webmanifest' 200 -HeaderMatch '(?im)^content-type:\s*application/(manifest\+)?json' -BodyMatch '"display":\s*"standalone"')
[void](Test-Check 'GET /sw.js (fresh, generated worker)' '/sw.js' 200 -HeaderMatch '(?im)^cache-control:.*no-cache' -BodyMatch '__DINEAI_BUILD__')
[void](Test-Check 'GET /offline.html' '/offline.html' 200 -BodyMatch 'offline' -BodyNotMatch $spa)
foreach ($icon in '/icons/icon-192.png', '/icons/icon-512.png', '/icons/maskable-512.png', '/apple-touch-icon.png') {
    [void](Test-Check "GET $icon" $icon 200 -HeaderMatch '(?im)^content-type:\s*image/png')
}
if ($indexPage.Body -notmatch 'rel="manifest"') {
    $script:failures++
    Write-Host '  FAIL  index.html does not link the web app manifest' -ForegroundColor Red
}

Write-Host "`nLaravel (/api, /sanctum, /up)"
[void](Test-Check 'GET /up -> Laravel health check' '/up' 200 -BodyNotMatch $spa)
[void](Test-Check 'GET /api/user -> 401 JSON' '/api/user' 401 -Headers @($json) -HeaderMatch '(?im)^content-type:\s*application/json' -BodyMatch 'Unauthenticated')
[void](Test-Check 'GET /api/v1/user -> 401 JSON' '/api/v1/user' 401 -Headers @($json) -BodyMatch 'Unauthenticated')
[void](Test-Check 'Unknown /api route -> 404 JSON (not React)' '/api/this-route-does-not-exist' 404 -Headers @($json) -HeaderMatch '(?im)^content-type:\s*application/json' -BodyNotMatch $spa)
[void](Test-Check 'GET /api/food-categories -> 401 (sign-in needed)' '/api/food-categories' 401 -Headers @($json) -HeaderMatch '(?im)^content-type:\s*application/json')
$csrf = Test-Check 'GET /sanctum/csrf-cookie -> 204 + XSRF-TOKEN' '/sanctum/csrf-cookie' 204 -Headers @("Referer: $SiteUrl/") -HeaderMatch '(?im)^set-cookie:\s*XSRF-TOKEN='
if (-not $SkipHttpsChecks) {
    if ($csrf.Headers -notmatch '(?im)^set-cookie:\s*XSRF-TOKEN=[^\r\n]*;\s*secure') {
        $script:failures++; Write-Host '  FAIL  XSRF-TOKEN cookie is not Secure (SESSION_SECURE_COOKIE)' -ForegroundColor Red
    }
    if ($csrf.Headers -match '(?im)^set-cookie:\s*XSRF-TOKEN=[^\r\n]*;\s*domain=') {
        $script:warnings++; Write-Host '  WARN  XSRF-TOKEN cookie has a Domain attribute; SESSION_DOMAIN=null is expected on one domain' -ForegroundColor Yellow
    }
}

Write-Host "`nPrivate files must never be served"
$denied = 403, 404
foreach ($p in '/.env', '/.git/config', '/.htaccess', '/composer.json', '/composer.lock', '/package.json',
               '/index.php.bak', '/storage/test.php', '/vendor/autoload.php', '/backend/.env',
               '/database.sql', '/storage/logs/laravel.log', '/dineai-src/backend/.env') {
    [void](Test-Check "GET $p -> refused" $p $denied -BodyNotMatch '(APP_KEY|DB_PASSWORD|\[core\]|<\?php)')
}
[void](Test-Check 'Missing upload -> 404 (not React)' '/storage/restaurants/does-not-exist.jpg' 404 -BodyNotMatch $spa)
[void](Test-Check 'Directory listing off (/assets/)' '/assets/' 403, 404)

if (-not $SkipHttpsChecks) {
    Write-Host "`nHTTPS and canonical host"
    $uri = [uri]$SiteUrl
    [void](Test-Check 'http:// -> 301 to https://' '' 301 -Url "http://$($uri.Host)/explore" -HeaderMatch "(?im)^location:\s*https://$([regex]::Escape($uri.Host))/explore")
    [void](Test-Check 'www -> 301 to the bare domain' '' 301 -Url "https://www.$($uri.Host)/" -HeaderMatch "(?im)^location:\s*https://$([regex]::Escape($uri.Host))/" -WarnOnly)
    [void](Test-Check 'HSTS on API responses' '/up' 200 -HeaderMatch '(?im)^strict-transport-security:')
}

Remove-Item -Recurse -Force $tmp
Write-Host ""
if ($script:failures -gt 0) {
    Write-Host "$script:failures check(s) FAILED, $script:warnings warning(s)." -ForegroundColor Red
    exit 1
}
Write-Host "All checks passed ($script:warnings warning(s))." -ForegroundColor Green
