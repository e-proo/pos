#Requires -Version 5.1
#Requires -RunAsAdministrator
<# Native scheduled-backup rehearsal, disposable Actions runner only. #>
[CmdletBinding()]param([Parameter(Mandatory)][string]$Root,[Parameter(Mandatory)][string]$Lab)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
if($Root -cnotmatch '^C:\\POSLab[0-9]+$' -or $env:GITHUB_ACTIONS -ne 'true' -or -not $Lab.StartsWith($env:RUNNER_TEMP+'\')){throw 'Disposable lab only.'}
$state=[IO.File]::ReadAllText((Join-Path $Root 'control\installed.json'))|ConvertFrom-Json
if($state.sequence -ne 4 -or $state.release -notmatch '^3\.4\.5-beta-lab-4-'){throw 'Expected healthy signed application generation 4.'}
$management=Join-Path $Root 'management\windows';$taskName=$state.apache_service+'-FullBackup'
$recent=Join-Path $Root 'control\last-backup.json';$previous=[IO.File]::ReadAllText($recent)|ConvertFrom-Json
$copyDir=Join-Path $env:RUNNER_TEMP ('pos-key-test-'+[Guid]::NewGuid().ToString('N'))
[void](New-Item -ItemType Directory -Path $copyDir)
try{
    # Separate runner drive is a synthetic rehearsal only; it is NOT a claim
    # that a merchant's physical encrypted offline media has been provisioned.
    if([IO.Path]::GetPathRoot($Root) -eq [IO.Path]::GetPathRoot($copyDir)){throw 'Runner does not have an independent drive for key rehearsal.'}
    & "$env:SystemRoot\System32\icacls.exe" $copyDir '/inheritance:r' '/grant:r' '*S-1-5-18:(OI)(CI)(F)' '*S-1-5-32-544:(OI)(CI)(F)'|Out-Null
    if($LASTEXITCODE -ne 0){throw 'Could not protect fixture key destination.'}
    $keyResult=& (Join-Path $management 'Export-PosRecoveryKey.ps1') -InstallRoot $Root -ProtectedOfflineDirectory $copyDir -ConfirmProtectedOfflineMedia|ConvertFrom-Json
    if(-not $keyResult.verified){throw 'Synthetic independent key export failed.'}
    # Register the actual installed task and trigger it under SYSTEM.
    & (Join-Path $management 'Register-PosBackupSchedule.ps1') -InstallRoot $Root -DailyTime '03:00' -ConfirmOfflineRecoveryKey -ConfirmMaintenanceWindow|Out-Null
    $task=Get-ScheduledTask -TaskName $taskName
    if($task.Principal.UserId -notin @('SYSTEM','NT AUTHORITY\SYSTEM','S-1-5-18')){throw 'Scheduled backup does not run under SYSTEM.'}
    $started=[DateTime]::Now.AddSeconds(-2)
    Start-ScheduledTask -TaskName $taskName
    $ok=$false;$confirmed='';$lastState='unknown';$lastResult=-1
    for($n=0;$n -lt 120;$n++){
        Start-Sleep -Seconds 2
        # Scheduler State and LastTaskResult are separate, non-atomic reads.
        # 0x41301 (267009) means running, not a terminal failure. Require two
        # consecutive Ready/0 observations of this run and the same new backup.
        $firstState=(Get-ScheduledTask -TaskName $taskName).State
        $info=Get-ScheduledTaskInfo -TaskName $taskName
        $lastState=(Get-ScheduledTask -TaskName $taskName).State
        $lastResult=$info.LastTaskResult
        if($firstState -ne 'Ready' -or $lastState -ne 'Ready' -or $info.LastRunTime -lt $started -or $lastResult -ne 0){$confirmed='';continue}
        try{$now=[IO.File]::ReadAllText($recent)|ConvertFrom-Json}catch{$confirmed='';continue}
        if($now.sha256 -eq $previous.sha256 -or -not $now.integrity_verified){$confirmed='';continue}
        if($confirmed -cne $now.sha256){$confirmed=$now.sha256;continue}
        if((Get-FileHash -LiteralPath $now.backup).Hash -ine $now.sha256){throw 'Scheduled backup checksum differs.'}
        $ok=$true;break
    }
    if(-not $ok){throw "Scheduled backup did not publish a new verified snapshot (state $lastState, result $lastResult)."}
    $status=& (Join-Path $management 'Get-PosWindowsStatus.ps1') -InstallRoot $Root|ConvertFrom-Json
    if($LASTEXITCODE -ne 0 -or -not $status.http_ready -or $status.backup_stale){throw 'Service or backup health failed after schedule.'}
    [IO.File]::WriteAllText((Join-Path $Lab 'schedule-evidence.json'),(@{scheduled_task_system=$true;verified_new_encrypted_backup=$true;key_export_rehearsal=$true;http_healthy=$true}|ConvertTo-Json),[Text.UTF8Encoding]::new($false))
    Write-Host 'PASS native SYSTEM scheduled task: new verified encrypted backup, separate fixture key copy, healthy POS.'
}finally{
    if(Get-ScheduledTask -TaskName $taskName -ErrorAction SilentlyContinue){Unregister-ScheduledTask -TaskName $taskName -Confirm:$false}
    if(Test-Path -LiteralPath $copyDir){Remove-Item -LiteralPath $copyDir -Recurse -Force}
}
