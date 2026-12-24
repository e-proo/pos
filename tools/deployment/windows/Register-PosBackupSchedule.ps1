#Requires -Version 5.1
#Requires -RunAsAdministrator
[CmdletBinding()]param([string]$InstallRoot='C:\ProgramData\POS',[ValidatePattern('^([01][0-9]|2[0-3]):[0-5][0-9]$')][string]$DailyTime='03:00',[switch]$ConfirmOfflineRecoveryKey,[switch]$ConfirmMaintenanceWindow)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
if(-not $ConfirmOfflineRecoveryKey -or -not $ConfirmMaintenanceWindow){throw 'Confirm an independently protected copy of the recovery key and the shop maintenance window.'}
Import-Module (Join-Path $PSScriptRoot 'PosMaintenanceNative.psm1') -Force
$i=Get-PosMaintenanceInstall $InstallRoot;if(-not(Test-Path -LiteralPath $i.key -PathType Leaf)){throw 'Recovery key missing.'}
$taskName=$i.state.apache_service+'-FullBackup';if(Get-ScheduledTask -TaskName $taskName -ErrorAction SilentlyContinue){throw 'Backup task already exists; inspect it rather than overwriting.'}
$script=Join-Path $i.root 'management\windows\Invoke-PosFullBackup.ps1';$backupAction=''
$descriptor=Join-Path $i.root 'control\update-trust.json'
if(Test-Path -LiteralPath $descriptor){
    $d=Get-Content -LiteralPath $descriptor -Raw|ConvertFrom-Json
    if($d.PSObject.Properties['manager_release']){$script=Join-Path $i.root 'bootstrap\windows\Invoke-PosMaintenance.ps1';$backupAction=' -Action Backup'}
}
if(-not(Test-Path -LiteralPath $script -PathType Leaf)){throw 'Installed backup management script missing.'}
$time=[DateTime]::Today.Add([TimeSpan]::Parse($DailyTime))
$action=New-ScheduledTaskAction -Execute "$env:SystemRoot\System32\WindowsPowerShell\v1.0\powershell.exe" -Argument "-NoProfile -NonInteractive -ExecutionPolicy RemoteSigned -File `"$script`" -InstallRoot `"$($i.root)`"$backupAction -Scheduled"
$trigger=New-ScheduledTaskTrigger -Daily -At $time
$settings=New-ScheduledTaskSettingsSet -StartWhenAvailable -MultipleInstances IgnoreNew -ExecutionTimeLimit (New-TimeSpan -Hours 3)
Register-ScheduledTask -TaskName $taskName -Action $action -Trigger $trigger -Settings $settings -User SYSTEM -RunLevel Highest -Description 'POS encrypted full backup; defer if shifts are open; never auto restore.'
