#Requires -Version 5.1
#Requires -RunAsAdministrator
[CmdletBinding()]param([Parameter(Mandatory)][string]$Lab)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
if($env:GITHUB_ACTIONS -ne 'true' -or $env:GITHUB_RUN_ID -cnotmatch '^[0-9]+$'){throw 'Disposable hosted Windows schema fixture only.'}
$root='C:\POSLabMgr'+$env:GITHUB_RUN_ID;$prefix=Split-Path -Leaf $root
if(Test-Path -LiteralPath $root){throw 'Focused fixture installation must be new.'}
$epoch=(git show -s --format=%ct $env:GITHUB_SHA).Trim()
$meta=& php (Join-Path $PSScriptRoot 'pos-native-schema-focused-publisher.php') (Get-Location).Path $Lab $env:GITHUB_SHA $epoch|ConvertFrom-Json
if($LASTEXITCODE -ne 0){throw 'Focused publisher fixture failed.'}
$delivery=Join-Path $Lab 'manager-fixtures';$dist=Join-Path $Lab 'distribution'
$pin=((Get-Content -LiteralPath (Join-Path $Lab 'runtime-sha.txt') -Raw).Trim())
$publisher=(Get-FileHash -LiteralPath (Join-Path $Lab 'lab-public.pem') -Algorithm SHA256).Hash
$pass=ConvertTo-SecureString 'Fixture-Admin-Only-2026!' -AsPlainText -Force
try{
    & (Join-Path $dist 'Install-POS.ps1') -ExpectedRuntimeManifestSha256 $pin -ExpectedPublisherKeySha256 $publisher -InstallRoot $root -ServicePrefix $prefix -HttpPort 18091 -DatabasePort 13307 -AdminPassword $pass -ConfirmFreshInstall -ConfirmLabUse -TrustRootFile (Join-Path $delivery 'root.json') -ExpectedRootSha256 $meta.root_sha256 -TrustDomain beta -ManagerPackageDirectory (Join-Path $delivery 'manager-1') -ConfirmInitializeManager|Out-Null
    $launcher=Join-Path $root 'bootstrap\windows\Invoke-PosMaintenance.ps1'
    & $launcher -InstallRoot $root -Action ManagerUpdate -PackageDirectory (Join-Path $delivery 'manager-2')|Out-Null
    & $launcher -InstallRoot $root -Action Apply -PackageDirectory (Join-Path $delivery 'app-2') -ConfirmMaintenance|Out-Null
    $state=& $launcher -InstallRoot $root -Action Status|ConvertFrom-Json
    if($state.manager -cne '2.0.0' -or $state.application_sequence -ne 2){throw 'Focused baseline is not committed.'}
    # The reused before-runtime sale also proves a real SYSTEM scheduled backup
    # with an open shift. Provision its disposable task before that test, just
    # as the full manager lab does; do not skip backup assertions.
    $daily=& $launcher -InstallRoot $root -Action ScheduleBackup -ConfirmOfflineRecoveryKey -ConfirmMaintenanceWindow -DailyTime 'daily:03:00'|ConvertFrom-Json
    if(-not $daily.enabled -or $daily.mode -cne 'daily' -or $daily.time -cne '03:00' -or -not $daily.next_run_utc){throw 'Focused disposable backup task readback differs.'}
    $task=Get-ScheduledTask -TaskName "$prefix-Apache-FullBackup" -TaskPath '\'
    if(-not $task -or $task.State -eq 'Disabled'){throw 'Focused disposable backup task not enrolled.'}
    # Create the same four actual baseline sales, without repeating already
    # accepted runtime upgrade/recovery tests. This is NOT their proof.
    $env:POS55_FIXTURE_ROOT=$root
    try{foreach($mode in @('before','after','apache-after','engine-after')){
        & python (Join-Path $PSScriptRoot 'pos-native-runtime-sale.py') $mode
        if($LASTEXITCODE -ne 0){throw 'Focused baseline sale failed.'}
    }}finally{Remove-Item Env:POS55_FIXTURE_ROOT -ErrorAction SilentlyContinue}
    & (Join-Path $PSScriptRoot 'pos-native-schema-acceptance.ps1') -Root $root -Lab $Lab -TargetSchema ([long]$meta.schema_target) -Focused
    Write-Host 'PASS FOCUSED Windows schema-finance regression; no runtime transition or full release acceptance claimed.'
}finally{
    if(Test-Path -LiteralPath (Join-Path $root 'control\installed.json')){
        & (Join-Path $dist 'deployment\windows\Remove-PosLab.ps1') -InstallRoot $root -ExpectedServicePrefix $prefix -ConfirmRemoveLab -DiscardTrialData|Out-Null
    }
}
if(Test-Path -LiteralPath $root){throw 'Focused disposable lab cleanup incomplete.'}
