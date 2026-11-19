<#
.SYNOPSIS
    Uploads frontend\dist to Hostinger with scp and publishes it. RUN ON YOUR WINDOWS COMPUTER.

.DESCRIPTION
    Use this when the server cannot build the React app itself (no suitable Node.js over SSH).

    1. Validates frontend\dist (build it first with build-frontend.ps1).
    2. scp copies it to a NEW folder on the server: ~/dineai-uploads/frontend-<timestamp>
       (nothing in public_html is touched by the upload itself).
    3. Over ssh, runs deploy/hostinger/publish-frontend.sh on that folder, which checks the build
       again, backs up the current frontend and publishes the new one (it asks to confirm).

    Your SSH user, host and port are shown in hPanel -> Advanced -> SSH Access. They are passed as
    parameters and are never stored. ssh/scp ask for your password or use your SSH key.

.EXAMPLE
    powershell -ExecutionPolicy Bypass -File deploy\windows\upload-frontend.ps1 -SshUser u123456789 -SshHost 203.0.113.10 -SshPort 65002
#>
[CmdletBinding()]
param(
    [Parameter(Mandatory = $true)][string]$SshUser,
    [Parameter(Mandatory = $true)][string]$SshHost,
    [Parameter(Mandatory = $true)][int]$SshPort,
    # The Git checkout on the server (see DEPLOYMENT.md, "Directory structure").
    [string]$RemoteRepo = '~/dineai-src',
    [string]$SiteUrl = 'https://dineai.site',
    # Upload only; publish later yourself with publish-frontend.sh.
    [switch]$NoPublish
)

. (Join-Path $PSScriptRoot 'common.ps1')

foreach ($tool in 'ssh', 'scp') {
    if (-not (Get-Command $tool -ErrorAction SilentlyContinue)) {
        throw "$tool was not found. Enable Windows' 'OpenSSH Client' (Settings -> System -> Optional features)."
    }
}

Write-Step 'Validating frontend\dist'
Test-DineAIBuild -Dist $DistDir -SiteUrl $SiteUrl

$target = "$SshUser@$SshHost"
$stamp = Get-Date -Format 'yyyyMMdd-HHmmss'
$remoteDir = "dineai-uploads/frontend-$stamp"

Write-Step "Uploading to ${target}:~/$remoteDir"
Invoke-Checked 'Preparing the upload folder (ssh)' { ssh -p $SshPort $target "mkdir -p ~/dineai-uploads && test ! -e ~/$remoteDir" }
# Copies the dist folder itself (including the hidden .htaccess) as ~/dineai-uploads/frontend-<stamp>.
Invoke-Checked 'Upload (scp)' { scp -P $SshPort -r "$DistDir" "${target}:$remoteDir" }
Write-Info 'Upload complete.'

$publish = "bash $RemoteRepo/deploy/hostinger/publish-frontend.sh ~/$remoteDir"
if ($NoPublish) {
    Write-Host "`nUploaded only. To publish, connect with ssh and run:`n    $publish" -ForegroundColor Green
    return
}

Write-Step 'Publishing on the server (publish-frontend.sh)'
Invoke-Checked 'Publishing (ssh)' { ssh -t -p $SshPort $target $publish }
Write-Host "`nDone. Check the site: deploy\windows\verify-production.ps1" -ForegroundColor Green
