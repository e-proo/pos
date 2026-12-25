#Requires -Version 5.1
[CmdletBinding()]param([Parameter(Mandatory)][string]$Lab)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
if($env:GITHUB_ACTIONS -ne 'true'){throw 'Disposable native VC verification only.'}
Import-Module (Join-Path $PSScriptRoot '../deployment/windows/PosVcRuntime.psm1') -Force
$fixtures=Join-Path $Lab 'runtime-package-fixtures'
$manifest=@(Get-ChildItem -LiteralPath $fixtures -Directory|ForEach-Object{
    $path=Join-Path $_.FullName 'manifest.json';$m=[IO.File]::ReadAllText($path)|ConvertFrom-Json
    if((@($m.components.PSObject.Properties.Name) -join ',') -ceq 'vc'){$path}
})
if($manifest.Count -ne 1){throw 'Actual vendor VC runtime fixture not uniquely identified.'}
$stage=Join-Path $Lab ('vc-skip-'+[guid]::NewGuid().ToString('N'));[void][IO.Directory]::CreateDirectory($stage)
try{
    Copy-Item -LiteralPath (Join-Path (Join-Path $Lab 'runtime') 'prerequisites') -Destination (Join-Path $stage 'prerequisites') -Recurse
    Copy-Item -LiteralPath $manifest[0] -Destination (Join-Path $stage '.runtime-manifest.json')
    $pin=(Get-FileHash -LiteralPath $manifest[0] -Algorithm SHA256).Hash.ToLowerInvariant()
    $p=Get-PosVcTrustedPrerequisite $stage $pin -RuntimeCandidate
    $sig=Get-PosVcSignedInstaller $p.source
    if($sig.sha256 -cne $p.sha256 -or $sig.thumbprint -ine $p.thumbprint -or $sig.version -cne $p.required.ToString()){throw 'Actual Microsoft prerequisite signature differs from reviewed manifest.'}
    $before=Get-PosVcInstalledVersion
    if((Get-PosVcAction $before $p.required (Test-PosVcDlls $p.required)) -ne 'skip'){throw 'Skip fixture requires the already-compatible installed Microsoft runtime (never downgrade).'}
    $r=Invoke-PosVcVerifiedUpgrade $p $stage
    if($r.state -cne 'already_compatible' -or (Get-PosVcInstalledVersion) -ne $before -or @(Get-ChildItem -LiteralPath $stage -Directory -Filter 'vc-execution-*').Count){throw 'Compatible prerequisite attempted an unnecessary executable.'}
    Write-Host 'PASS actual reviewed Microsoft VC++ signature, runtime manifest, installed registry/DLL compatibility; already-compatible prerequisite skips execution.'
}finally{Remove-Item -LiteralPath $stage -Recurse -Force}
