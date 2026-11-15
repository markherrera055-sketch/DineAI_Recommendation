<#
.SYNOPSIS
  Starts the three DineAI services for local development, each in its own window:
    1. Laravel API         http://127.0.0.1:8000   (backend)
    2. Python AI service   http://127.0.0.1:8010   (dineai-ml/service)
    3. React frontend      http://localhost:5173   (frontend, Vite)

  Nothing is reconfigured: ports and URLs come from the existing .env files. A service
  whose port is already in use is left alone. Run from the DineAI folder:

    powershell -ExecutionPolicy Bypass -File .\start-dineai.ps1

  MySQL must already be running (start it from Laragon).
#>

$ErrorActionPreference = 'Stop'
$root = $PSScriptRoot

function Test-Port([int]$port) {
    return [bool](Get-NetTCPConnection -State Listen -LocalPort $port -ErrorAction SilentlyContinue)
}

function Read-EnvValue([string]$file, [string]$name, [string]$default) {
    $line = Get-Content $file -ErrorAction SilentlyContinue | Where-Object { $_ -match "^\s*$name\s*=" } | Select-Object -Last 1
    if (-not $line) { return $default }
    return ($line -split '=', 2)[1].Trim().Trim('"')
}

$backendEnv = Join-Path $root 'backend\.env'
$aiUrl = Read-EnvValue $backendEnv 'DINEAI_AI_URL' 'http://127.0.0.1:8010'
$aiPort = ([uri]$aiUrl).Port
$aiToken = Read-EnvValue $backendEnv 'DINEAI_AI_TOKEN' ''
$python = Join-Path $root 'dineai-ml\venv\Scripts\python.exe'

if (-not (Test-Path $python)) {
    Write-Host "Python venv not found. Create it first:" -ForegroundColor Yellow
    Write-Host "  cd dineai-ml; python -m venv venv; venv\Scripts\python -m pip install -r requirements.txt"
    exit 1
}
if (-not (Test-Path (Join-Path $root 'dineai-ml\models\dineai_intent_model.joblib'))) {
    Write-Host "Production model missing: run 'python preprocess_data.py' then 'python train_model.py' in dineai-ml." -ForegroundColor Yellow
    exit 1
}

# 1. Python AI service (started first so Laravel finds it on the first message)
if (Test-Port $aiPort) {
    Write-Host "AI service: port $aiPort already in use, leaving it running." -ForegroundColor DarkGray
} else {
    $aiCommand = "`$env:DINEAI_AI_TOKEN='$aiToken'; `$env:PYTHONUTF8='1'; Set-Location '$root\dineai-ml'; & '$python' -m uvicorn service.app:app --host 127.0.0.1 --port $aiPort"
    Start-Process powershell -ArgumentList '-NoExit', '-Command', "`$host.UI.RawUI.WindowTitle='DineAI AI service'; $aiCommand"
    Write-Host "AI service: starting on $aiUrl ..."
}

# 2. Laravel API
if (Test-Port 8000) {
    Write-Host "Laravel: port 8000 already in use, leaving it running." -ForegroundColor DarkGray
} else {
    Start-Process powershell -ArgumentList '-NoExit', '-Command', "`$host.UI.RawUI.WindowTitle='DineAI Laravel'; Set-Location '$root\backend'; php artisan serve --host=127.0.0.1 --port=8000"
    Write-Host "Laravel: starting on http://127.0.0.1:8000 ..."
}

# 3. React frontend
if (Test-Port 5173) {
    Write-Host "Frontend: port 5173 already in use, leaving it running." -ForegroundColor DarkGray
} else {
    Start-Process powershell -ArgumentList '-NoExit', '-Command', "`$host.UI.RawUI.WindowTitle='DineAI frontend'; Set-Location '$root\frontend'; npm run dev"
    Write-Host "Frontend: starting on http://localhost:5173 ..."
}

# Wait for the model to load (a few seconds) and report its health.
for ($i = 0; $i -lt 40; $i++) {
    try {
        $health = Invoke-RestMethod "$aiUrl/health" -TimeoutSec 2
        Write-Host "AI service ready: $($health.model_file) ($($health.pipeline))" -ForegroundColor Green
        break
    } catch { Start-Sleep -Milliseconds 500 }
}
if ($i -ge 40) {
    Write-Host "AI service did not answer yet. The chatbot still works with its rule-based fallback; check the 'DineAI AI service' window." -ForegroundColor Yellow
}

Write-Host ""
Write-Host "Open http://localhost:5173 and sign in as a customer to use the assistant." -ForegroundColor Cyan
