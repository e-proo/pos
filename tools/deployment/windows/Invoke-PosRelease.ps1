#Requires -Version 5.1
<# Staging only. The trusted publisher key must have been provisioned independently. #>
[CmdletBinding()]
param(
    [Parameter(Mandatory)][ValidateSet('Verify','Stage','VerifyStaged')][string]$Action,
    [Parameter(Mandatory)][string]$PhpExe,
    [Parameter(Mandatory)][string]$InstallRoot,
    [string]$PackageDirectory,
    [string]$ReleaseId
)
Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
$php = (Resolve-Path -LiteralPath $PhpExe).ProviderPath
$manager = Join-Path (Split-Path -Parent $PSScriptRoot) 'pos-release.php'
$root = (Resolve-Path -LiteralPath $InstallRoot).ProviderPath
$key = Join-Path $root 'trust\release-public.pem'
if (-not (Test-Path -LiteralPath $key -PathType Leaf)) { throw 'Trusted publisher key is missing. Do not trust a key delivered inside an update package.' }
if ($Action -eq 'VerifyStaged') {
    if ([string]::IsNullOrWhiteSpace($ReleaseId)) { throw 'ReleaseId is required.' }
    & $php $manager 'verify-staged' $root $ReleaseId
} else {
    if ([string]::IsNullOrWhiteSpace($PackageDirectory)) { throw 'PackageDirectory is required.' }
    $package = (Resolve-Path -LiteralPath $PackageDirectory).ProviderPath
    $archive = Join-Path $package 'release.zip'
    $manifest = Join-Path $package 'manifest.json'
    $signature = Join-Path $package 'manifest.sig'
    if ($Action -eq 'Verify') { & $php $manager 'verify' $archive $manifest $signature $key }
    else { & $php $manager 'stage' $root $archive $manifest $signature }
}
if ($LASTEXITCODE -ne 0) { throw "POS release $Action failed (exit $LASTEXITCODE). Active installation was not changed." }
