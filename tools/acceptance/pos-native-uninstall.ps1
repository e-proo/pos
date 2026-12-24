#Requires -RunAsAdministrator
#Requires -Version 5.1
[CmdletBinding()]param([Parameter(Mandatory)][string]$Root,[Parameter(Mandatory)][string]$Lab)
$ErrorActionPreference='Stop'
$prefix=Split-Path -Leaf $Root
if($env:GITHUB_ACTIONS -ne 'true' -or $prefix -cnotmatch '^POSLab[0-9]+$'){throw 'This destructive acceptance is restricted to a disposable hosted runner.'}
$script=Join-Path $Root 'management\windows\Remove-PosLab.ps1'
$outsideScript=Join-Path $Lab 'distribution\deployment\windows\Remove-PosLab.ps1'
if((Get-FileHash $script).Hash -cne (Get-FileHash $outsideScript).Hash){throw 'Installed removal utility differs.'}
$state=Get-Content -LiteralPath (Join-Path $Root 'control\installed.json') -Raw|ConvertFrom-Json
$web=$state.apache_service;$db=$state.mariadb_service;$taskName="$web-FullBackup"
$outside=Join-Path $Lab 'uninstall-unrelated-sentinel';New-Item -ItemType Directory -Path $outside|Out-Null
$sentinel=Join-Path $outside 'keep.txt';Set-Content -LiteralPath $sentinel -Value 'Unrelated fixture must remain untouched.'
$hash=(Get-FileHash $sentinel).Hash
function Reject([scriptblock]$Action){
    $denied=$false;try{& $Action|Out-Null}catch{$denied=$true}
    if(-not $denied){throw 'Unsafe removal request unexpectedly accepted.'}
}
& (Join-Path $Root 'management\windows\Register-PosBackupSchedule.ps1') -InstallRoot $Root -DailyTime '03:00' -ConfirmOfflineRecoveryKey -ConfirmMaintenanceWindow|Out-Null
$plan=& $outsideScript -InstallRoot $Root -ExpectedServicePrefix $prefix|ConvertFrom-Json
if($plan.state -ne 'plan_only' -or $plan.services.Count -ne 2 -or $taskName -notin $plan.scheduled_tasks -or $plan.estimated_bytes -lt 1MB){throw 'Removal preview did not identify the exact resources.'}
Reject { & $outsideScript -InstallRoot $Root -ExpectedServicePrefix 'POSLabWrong' }
Reject { & $outsideScript -InstallRoot $Root -ExpectedServicePrefix $prefix -ConfirmRemoveLab }
$junction=Join-Path $Root 'media\not-owned-by-pos'
New-Item -ItemType Junction -Path $junction -Target $outside|Out-Null
try { Reject { & $outsideScript -InstallRoot $Root -ExpectedServicePrefix $prefix -ConfirmRemoveLab -DiscardTrialData } }
finally { [IO.Directory]::Delete($junction,$false) }
if((Get-Service $web).Status -ne 'Running' -or (Get-Service $db).Status -ne 'Running' -or (Get-FileHash $sentinel).Hash -cne $hash){throw 'Rejected plan modified the fixture.'}
$removed=& $outsideScript -InstallRoot $Root -ExpectedServicePrefix $prefix -ConfirmRemoveLab -DiscardTrialData|ConvertFrom-Json
if($removed.state -ne 'lab_removed' -or (Test-Path -LiteralPath $Root) -or (Get-Service -Name $web,$db -ErrorAction SilentlyContinue) -or (Get-ScheduledTask -TaskName $taskName -ErrorAction SilentlyContinue) -or (Test-Path -LiteralPath (Join-Path ([Environment]::GetFolderPath([Environment+SpecialFolder]::CommonDesktopDirectory)) "$prefix.url"))){throw 'Lab removal incomplete.'}
if((Get-FileHash $sentinel).Hash -cne $hash){throw 'Unrelated sentinel changed.'}
[IO.File]::WriteAllText((Join-Path $Lab 'uninstall-evidence.json'),(@{plan_read_only=$true;wrong_prefix_rejected=$true;missing_discard_rejected=$true;external_junction_rejected=$true;services_removed=$true;shortcut_removed=$true;scheduled_task_removed=$true;isolated_root_removed=$true;unrelated_sentinel_preserved=$true}|ConvertTo-Json),[Text.UTF8Encoding]::new($false))
Write-Host 'PASS isolated disposable lab removal; unrelated files and previously running fixture preserved.'
