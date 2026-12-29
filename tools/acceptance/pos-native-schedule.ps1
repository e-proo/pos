#Requires -Version 5.1
#Requires -RunAsAdministrator
<# Native scheduled-backup rehearsal, disposable Actions runner only. #>
[CmdletBinding()]param([Parameter(Mandatory)][string]$Root,[Parameter(Mandatory)][string]$Lab)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
if($Root -cnotmatch '^C:\\POSLab[0-9]+$' -or $env:GITHUB_ACTIONS -ne 'true' -or -not $Lab.StartsWith($env:RUNNER_TEMP+'\')){throw 'Disposable lab only.'}
$state=[IO.File]::ReadAllText((Join-Path $Root 'control\installed.json'))|ConvertFrom-Json
if($state.sequence -ne 4 -or $state.release -notmatch '^3\.4\.5-beta-lab-4-'){throw 'Expected healthy signed application generation 4.'}
$management=Join-Path $Root 'management\windows';$taskName=$state.apache_service+'-FullBackup'
Import-Module (Join-Path $management 'PosMaintenanceNative.psm1') -Force -WarningAction SilentlyContinue
$i=Get-PosMaintenanceInstall $Root
function Run-ScheduleFixture([string]$Mode){
    $env:POS49_FIXTURE_ROOT=$Root;$env:POS49_FIXTURE_HTTP=$state.url;$env:POS49_FIXTURE_DB=$state.database
    try{& python (Join-Path $PSScriptRoot 'pos-native-postcommit-sale.py') $Mode;if($LASTEXITCODE -ne 0){throw "Schedule UI fixture $Mode failed."}}
    finally{Remove-Item Env:POS49_FIXTURE_ROOT,Env:POS49_FIXTURE_HTTP,Env:POS49_FIXTURE_DB -ErrorAction SilentlyContinue}
}
function ServiceIdentity{
    @(Get-CimInstance Win32_Service|Where-Object{$_.Name -in @($state.apache_service,$state.mariadb_service)}|Sort-Object Name|Select-Object Name,State,ProcessId)|ConvertTo-Json -Compress
}
$fixtureOpened=$false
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
    # Verify actual daily, weekly, custom, disable and re-enable triggers.
    $register=Join-Path $management 'Register-PosBackupSchedule.ps1'
    $future=[DateTime]::Now.AddHours(2).ToString('HH:mm',[Globalization.CultureInfo]::InvariantCulture)
    foreach($spec in @($future,"weekly:${future}:Monday","custom:${future}:Monday,Wednesday,Friday",'disable',"daily:$future")){
        $schedule=& $register -InstallRoot $Root -DailyTime $spec -ConfirmOfflineRecoveryKey -ConfirmMaintenanceWindow 3>$null|Out-String|ConvertFrom-Json
        if($spec -ceq 'disable'){if($schedule.enabled){throw 'Actual schedule disable failed.'}}
        else{
            $parsed=ConvertTo-PosBackupSchedule $spec
            if(-not $schedule.enabled -or $schedule.mode -cne $parsed.mode -or $schedule.time -cne $parsed.time -or ($schedule.days -join ',') -cne ($parsed.days -join ',')){throw 'Actual schedule pattern differs.'}
        }
    }
    Write-Host 'PASS native daily, weekly, custom, disable and re-enable schedule patterns.'
    Run-ScheduleFixture 'backup-open';$fixtureOpened=$true
    if((Get-PosOpenShiftCount $i) -ne 1){throw 'Expected real open fixture shift.'}
    $servicesBefore=ServiceIdentity
    # Prove that the Windows scheduler clock starts the real SYSTEM task,
    # without manually starting it, while the cash shift remains open.
    $clockNow=[DateTime]::Now
    if($clockNow.AddMinutes(3).Date -ne $clockNow.Date){Start-Sleep -Seconds ([int][Math]::Ceiling(($clockNow.Date.AddDays(1)-$clockNow).TotalSeconds)+1);$clockNow=[DateTime]::Now}
    $due=$clockNow.Date.AddHours($clockNow.Hour).AddMinutes($clockNow.Minute+3)
    $time=$due.ToString('HH:mm',[Globalization.CultureInfo]::InvariantCulture)
    $schedule=& $register -InstallRoot $Root -DailyTime ("daily:"+$time) -ConfirmOfflineRecoveryKey -ConfirmMaintenanceWindow 3>$null|Out-String|ConvertFrom-Json
    if(-not $schedule.enabled -or $schedule.time -cne $time -or $schedule.mode -cne 'daily'){throw 'Automatic clock trigger registration differs.'}
    $task=Get-ScheduledTask -TaskName $taskName
    $next=Get-ScheduledTaskInfo -TaskName $taskName
    if($task.Principal.UserId -notin @('SYSTEM','NT AUTHORITY\SYSTEM','S-1-5-18') -or -not $task.Settings.StartWhenAvailable -or $next.NextRunTime -lt $due.AddSeconds(-2) -or $next.NextRunTime -gt $due.AddSeconds(2)){throw 'Scheduler principal, next run, or catch-up setting differs.'}
    $started=$due.AddSeconds(-3)
    $ok=$false;$confirmed='';$lastState='unknown';$lastResult=-1;$failureSeen=$false
    while([DateTime]::Now -lt $due.AddMinutes(6)){
        Start-Sleep -Seconds 2
        # Scheduler State and LastTaskResult are separate, non-atomic reads.
        # 0x41301 (267009) means running, not a terminal failure. Require two
        # consecutive Ready/0 observations of this run and the same new backup.
        $firstState=(Get-ScheduledTask -TaskName $taskName).State
        $info=Get-ScheduledTaskInfo -TaskName $taskName
        $lastState=(Get-ScheduledTask -TaskName $taskName).State
        $lastResult=$info.LastTaskResult
        if($firstState -eq 'Ready' -and $lastState -eq 'Ready' -and $info.LastRunTime -ge $started -and $lastResult -ne 0){
            # Two consecutive terminal non-zero reads prevent waiting for
            # minutes after a genuine failed run, while tolerating a race.
            if($failureSeen){throw "Automatic scheduled backup failed (result $lastResult)."}
            $failureSeen=$true;$confirmed='';continue
        }
        $failureSeen=$false
        if($firstState -ne 'Ready' -or $lastState -ne 'Ready' -or $info.LastRunTime -lt $started -or $lastResult -ne 0){$confirmed='';continue}
        try{$now=[IO.File]::ReadAllText($recent)|ConvertFrom-Json}catch{$confirmed='';continue}
        if($now.sha256 -eq $previous.sha256 -or -not $now.integrity_verified){$confirmed='';continue}
        if($confirmed -cne $now.sha256){$confirmed=$now.sha256;continue}
        if((Get-FileHash -LiteralPath $now.backup).Hash -ine $now.sha256){throw 'Scheduled backup checksum differs.'}
        $ok=$true;break
    }
    if(-not $ok){throw "Scheduled backup did not publish a new verified snapshot (state $lastState, result $lastResult)."}
    if([DateTimeOffset]::Parse([string]$now.created_utc).UtcDateTime -lt $due.ToUniversalTime().AddSeconds(-3)){throw 'Verified backup predates the scheduled clock trigger.'}
    if($now.scope -cne 'full_transactional_online'){throw 'Expected verified online transactional backup rather than closed-shift fallback.'}
    if((Get-PosOpenShiftCount $i) -ne 1 -or (ServiceIdentity) -cne $servicesBefore){throw 'Online backup stopped services or changed open shift.'}
    $schedule=Get-PosBackupScheduleStatus $i
    if($schedule.last_outcome -cne 'verified'){throw 'Scheduled status did not report verified receipt.'}
    Run-ScheduleFixture 'backup-close';$fixtureOpened=$false
    $status=& (Join-Path $management 'Get-PosWindowsStatus.ps1') -InstallRoot $Root|ConvertFrom-Json
    if($LASTEXITCODE -ne 0 -or -not $status.http_ready -or $status.backup_stale){throw 'Service or backup health failed after schedule.'}
    [IO.File]::WriteAllText((Join-Path $Lab 'schedule-evidence.json'),(@{scheduled_task_system=$true;verified_new_encrypted_backup=$true;key_export_rehearsal=$true;http_healthy=$true;online_open_shift_preserved=$true;service_pids_preserved=$true;schedule_patterns_verified=$true;clock_triggered=$true;manual_start_used=$false;catch_up_configured=$true;missed_run_after_shutdown_verified=$false}|ConvertTo-Json),[Text.UTF8Encoding]::new($false))
    Write-Host 'PASS native clock-fired SYSTEM scheduled task: open shift and service PIDs preserved; verified encrypted online backup, schedule patterns, separate fixture key copy and healthy POS.'
}finally{
    if($fixtureOpened){try{if((Get-PosOpenShiftCount $i) -eq 1){Run-ScheduleFixture 'backup-close'}}catch{Write-Warning 'Fixture shift cleanup failed; isolated runner will end.'}}
    if(Get-ScheduledTask -TaskName $taskName -ErrorAction SilentlyContinue){Unregister-ScheduledTask -TaskName $taskName -Confirm:$false}
    if(Test-Path -LiteralPath $copyDir){Remove-Item -LiteralPath $copyDir -Recurse -Force}
}
