#Requires -Version 5.1
#Requires -RunAsAdministrator
[CmdletBinding()]param([string]$InstallRoot='C:\ProgramData\POS',[ValidateLength(1,120)][string]$DailyTime='03:00',[switch]$ConfirmOfflineRecoveryKey,[switch]$ConfirmMaintenanceWindow)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
Import-Module (Join-Path $PSScriptRoot 'PosMaintenanceNative.psm1') -Force
$spec=ConvertTo-PosBackupSchedule $DailyTime
if(-not $ConfirmMaintenanceWindow -or ($spec.mode -cne 'disable' -and -not $ConfirmOfflineRecoveryKey)){throw 'Confirm an independently protected copy of the recovery key and the shop maintenance window.'}
$i=Get-PosMaintenanceInstall $InstallRoot
# Same protected operation lock as backup/update; never replace a running task.
$lock=[IO.File]::Open((Join-Path $i.root 'control\.update-operation.lock'),[IO.FileMode]::OpenOrCreate,[IO.FileAccess]::ReadWrite,[IO.FileShare]::None)
try{
    $i=Get-PosMaintenanceInstall $InstallRoot
    $definition=Get-PosBackupTaskDefinition $i;$task=Get-PosBackupOwnedTask $definition
    if($task){
        [void](Get-PosBackupTaskPattern $task)
        if($task.State -in @('Running','Queued')){throw 'Wait for the running backup to finish.'}
        if(-not $spec.replace){throw 'Backup task already exists; explicit schedule change required.'}
    }
    if($spec.mode -ceq 'disable'){
        if($task -and $task.Settings.Enabled){Disable-ScheduledTask -TaskName $definition.name -TaskPath '\'|Out-Null}
    }else{
        if(-not(Test-Path -LiteralPath $i.key -PathType Leaf)){throw 'Recovery key missing.'}
        $time=[DateTime]::Today.Add([TimeSpan]::ParseExact($spec.time,'hh\:mm',[Globalization.CultureInfo]::InvariantCulture))
        $trigger=if($spec.mode -ceq 'daily'){New-ScheduledTaskTrigger -Daily -At $time}else{New-ScheduledTaskTrigger -Weekly -WeeksInterval 1 -DaysOfWeek $spec.days -At $time}
        if($task){
            Set-ScheduledTask -TaskName $definition.name -TaskPath '\' -Trigger $trigger|Out-Null
            $task=Get-PosBackupOwnedTask $definition
            if(-not $task.Settings.Enabled){Enable-ScheduledTask -TaskName $definition.name -TaskPath '\'|Out-Null}
        }else{
            $action=New-ScheduledTaskAction -Execute $definition.execute -Argument $definition.arguments
            $settings=New-ScheduledTaskSettingsSet -StartWhenAvailable -MultipleInstances IgnoreNew -ExecutionTimeLimit (New-TimeSpan -Hours 3)
            Register-ScheduledTask -TaskName $definition.name -TaskPath '\' -Action $action -Trigger $trigger -Settings $settings -User SYSTEM -RunLevel Highest -Description 'POS encrypted full backup; online when compatible, otherwise defer during open shifts; never auto restore.'|Out-Null
        }
    }
    $status=Get-PosBackupScheduleStatus $i
    if($spec.mode -ceq 'disable'){if($status.enabled){throw 'Backup schedule disable not verified.'}}
    elseif(-not $status.enabled -or $status.mode -cne $spec.mode -or $status.time -cne $spec.time -or ($status.days -join ',') -cne ($spec.days -join ',')){throw 'Backup schedule change not verified.'}
    $status|ConvertTo-Json -Depth 4
}finally{$lock.Dispose()}
