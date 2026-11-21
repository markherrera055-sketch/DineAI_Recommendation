# Shared helpers for the DineAI Windows deployment scripts (dot-sourced; not run directly).
# Windows PowerShell 5.1 compatible.

$ErrorActionPreference = 'Stop'
Set-StrictMode -Version Latest

$script:RepoRoot = Split-Path -Parent (Split-Path -Parent $PSScriptRoot)
$script:FrontendDir = Join-Path $script:RepoRoot 'frontend'
$script:DistDir = Join-Path $script:FrontendDir 'dist'
$script:LocalApiPattern = 'https?://((localhost|0\.0\.0\.0|\[::1\]):[0-9]+|127\.0\.0\.1|[A-Za-z0-9-]+\.test([:/"`'']|$))'

function Write-Step([string]$Message) { Write-Host "`n==> $Message" -ForegroundColor Cyan }
function Write-Info([string]$Message) { Write-Host "    $Message" }
function Write-Warn([string]$Message) { Write-Host "    WARNING: $Message" -ForegroundColor Yellow }

# Runs a native command (npm, ssh, scp) and stops when it fails.
function Invoke-Checked([string]$What, [scriptblock]$Command) {
    & $Command
    if ($LASTEXITCODE -ne 0) { throw "$What failed (exit code $LASTEXITCODE)." }
}

# Refuses a build that must not be published. Same rules as deploy/hostinger/publish-frontend.sh.
function Test-DineAIBuild([string]$Dist, [string]$SiteUrl) {
    if (-not (Test-Path (Join-Path $Dist 'index.html'))) { throw "No production build: $Dist\index.html is missing. Run deploy\windows\build-frontend.ps1 first." }
    $assets = Join-Path $Dist 'assets'
    if (-not (Test-Path $assets) -or -not (Get-ChildItem $assets -File)) { throw "$assets is missing or empty." }

    $htaccess = Join-Path $Dist '.htaccess'
    if (-not (Test-Path $htaccess) -or -not (Select-String -Path $htaccess -SimpleMatch 'DineAI on ONE domain' -Quiet)) {
        throw "$htaccess is missing or is not DineAI's one-domain routing file (frontend\public\.htaccess)."
    }

    # Installable app (PWA): the build writes sw.js; the rest comes from frontend\public.
    foreach ($pwaFile in 'sw.js', 'manifest.webmanifest', 'offline.html', 'apple-touch-icon.png', 'icons\icon-192.png', 'icons\icon-512.png', 'icons\maskable-512.png') {
        if (-not (Test-Path (Join-Path $Dist $pwaFile))) { throw "$Dist\$pwaFile is missing (installable-app file). Rebuild with npm run build." }
    }
    if (-not (Select-String -Path (Join-Path $Dist 'sw.js') -SimpleMatch '__DINEAI_BUILD__' -Quiet)) {
        throw "$Dist\sw.js is not DineAI's generated service worker (pwa/vite-plugin.js)."
    }

    $forbidden = Get-ChildItem $Dist -Recurse -Force | Where-Object { $_.Name -like '*.php' -or $_.Name -like '.env*' -or $_.Name -eq 'node_modules' }
    if ($forbidden) { throw "The build contains files that must never be published: $($forbidden.FullName -join ', ')" }

    $code = Get-ChildItem $Dist -Recurse -File -Include *.js, *.html
    # A development API address: localhost/0.0.0.0/[::1] WITH a port, 127.0.0.1 or a Laragon *.test host.
    # (Bundled libraries use a bare "http://localhost" as a dummy URL-parsing base; that is not matched.)
    $local = $code | Select-String -Pattern $script:LocalApiPattern -List
    if ($local) { throw "The build contains a local development address ($(($local | ForEach-Object { $_.Filename }) -join ', ')). Rebuild with VITE_API_BASE_URL=$SiteUrl." }

    if (-not ($code | Select-String -SimpleMatch $SiteUrl -List | Select-Object -First 1)) {
        throw "The build was not made for $SiteUrl (check VITE_API_BASE_URL in frontend\.env.production)."
    }

    $files = @(Get-ChildItem $Dist -Recurse -File -Force)
    $sizeMb = [math]::Round((($files | Measure-Object Length -Sum).Sum) / 1MB, 2)
    Write-Info "Build OK: $($files.Count) files, $sizeMb MB, API origin $SiteUrl, no local addresses."
}
