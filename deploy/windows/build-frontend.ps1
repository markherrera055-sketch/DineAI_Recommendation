<#
.SYNOPSIS
    Builds the DineAI React app for production. RUN ON YOUR WINDOWS COMPUTER.

.DESCRIPTION
    1. Checks Node.js (Vite 8 needs 20.19+ or 22.12+).
    2. Creates frontend\.env.production from the committed example if it is missing, and checks
       that VITE_API_BASE_URL is the production site (default https://dineai.site).
    3. npm ci (exact versions from package-lock.json), npm run lint, npm run build.
    4. Validates frontend\dist: index.html, assets, the one-domain .htaccess, no localhost.

    It only writes frontend\node_modules, frontend\dist and (once) frontend\.env.production,
    all of which are ignored by Git. Upload the result with upload-frontend.ps1.

.EXAMPLE
    powershell -ExecutionPolicy Bypass -File deploy\windows\build-frontend.ps1
.EXAMPLE
    powershell -ExecutionPolicy Bypass -File deploy\windows\build-frontend.ps1 -SkipInstall
#>
[CmdletBinding()]
param(
    [string]$SiteUrl = 'https://dineai.site',
    [switch]$SkipInstall,
    [switch]$SkipLint
)

. (Join-Path $PSScriptRoot 'common.ps1')

Write-Step 'Checking Node.js'
$nodeVersion = (& node -v) -replace '^v', ''
if ($LASTEXITCODE -ne 0) { throw 'Node.js was not found. Install the LTS version from nodejs.org.' }
$v = [version]$nodeVersion
if (-not (($v.Major -eq 20 -and $v.Minor -ge 19) -or ($v.Major -eq 22 -and $v.Minor -ge 12) -or $v.Major -ge 23)) {
    throw "Node.js $nodeVersion is too old for Vite 8 (needs 20.19+ or 22.12+)."
}
Write-Info "Node.js $nodeVersion"

Write-Step 'Checking frontend\.env.production'
$envFile = Join-Path $FrontendDir '.env.production'
if (-not (Test-Path $envFile)) {
    Copy-Item (Join-Path $FrontendDir '.env.production.example') $envFile
    Write-Info 'Created it from .env.production.example.'
}
$apiLine = Get-Content $envFile | Where-Object { $_ -match '^\s*VITE_API_BASE_URL\s*=' } | Select-Object -Last 1
$apiValue = if ($apiLine) { ($apiLine -split '=', 2)[1].Trim().Trim('"').Trim("'") } else { '' }
if ($apiValue -ne $SiteUrl) {
    throw "VITE_API_BASE_URL in $envFile is '$apiValue', expected '$SiteUrl' (the site origin only: every request path already starts with /api or /sanctum)."
}
Write-Info "VITE_API_BASE_URL=$apiValue"

Push-Location $FrontendDir
try {
    if (-not $SkipInstall) {
        Write-Step 'npm ci'
        Invoke-Checked 'npm ci' { npm ci --no-audit --no-fund }
    }
    if (-not $SkipLint) {
        Write-Step 'npm run lint'
        Invoke-Checked 'npm run lint' { npm run lint }
    }
    Write-Step 'npm run build (production)'
    Invoke-Checked 'npm run build' { npm run build }
}
finally {
    Pop-Location
}

Write-Step 'Validating frontend\dist'
Test-DineAIBuild -Dist $DistDir -SiteUrl $SiteUrl
Write-Host "`nNext: deploy\windows\upload-frontend.ps1 (or see DEPLOYMENT.md)." -ForegroundColor Green
