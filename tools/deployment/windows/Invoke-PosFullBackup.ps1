#Requires -Version 5.1
#Requires -RunAsAdministrator
[CmdletBinding()]param([string]$InstallRoot='C:\ProgramData\POS',[switch]$ConfirmMaintenance,[switch]$Scheduled,[switch]$ResumeInterruptedBackup)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
if(-not($ConfirmMaintenance -or $Scheduled -or $ResumeInterruptedBackup)){throw 'Confirm closed-shift maintenance or run the approved scheduled task.'}
Import-Module (Join-Path $PSScriptRoot 'PosNative.psm1');Import-Module (Join-Path $PSScriptRoot 'PosLanNative.psm1');Import-Module (Join-Path $PSScriptRoot 'PosMaintenanceNative.psm1')
$i=Get-PosMaintenanceInstall $InstallRoot;$manager=Split-Path -Parent $PSScriptRoot;$lock=$null
$scheduledStart=[DateTime]::UtcNow;function RecordSchedule([string]$State){if($Scheduled -and [Security.Principal.WindowsIdentity]::GetCurrent().User.Value -ceq 'S-1-5-18'){try{Write-PosScheduledBackupReceipt $i.root $scheduledStart $State}catch{try{[IO.File]::AppendAllText($i.log,('Scheduled backup outcome receipt unavailable.'+[System.Environment]::NewLine))}catch{}}}}
try{$lock=[IO.File]::Open((Join-Path $i.root 'control\.update-operation.lock'),[IO.FileMode]::OpenOrCreate,[IO.FileAccess]::ReadWrite,[IO.FileShare]::None)}catch [IO.IOException]{
    if(($_.Exception.HResult -band 65535) -in @(32,33)){RecordSchedule 'deferred_busy';[pscustomobject]@{state='deferred_busy';integrity_verified=$false}|ConvertTo-Json;return}
    throw
}
$pending=Join-Path $i.root 'control\backup-pending.json';$owned=$false;$onlineAttempt=$false;$oldPath=$env:PATH
try{
    $i=Get-PosMaintenanceInstall $InstallRoot;$env:PATH=(Join-Path $i.root 'runtime\php')+';'+(Join-Path $i.root 'runtime\apache\bin')+';'+$oldPath
    if($ResumeInterruptedBackup){if(-not(Test-Path -LiteralPath $pending)){throw 'No interrupted backup record.'};$rec=[IO.File]::ReadAllText($pending)|ConvertFrom-Json;if($rec.release -cne $i.state.release -or $rec.database -cne $i.state.database){throw 'Generation changed; do not reopen.'};Open-PosAfterMaintenance $i;Move-Item -LiteralPath $pending -Destination (Join-Path $i.root ('control\backup-recovered-'+$rec.transaction+'.json'));Write-Host 'Original service reopened; incomplete backup was not declared valid.';return}
    if((Test-Path -LiteralPath $pending) -or (Test-Path -LiteralPath $i.gate)){throw 'Interrupted maintenance requires recovery first.'}
    # Compatible signed application: backup while Apache and open shifts
    # remain untouched. No maintenance gate, service stop, or database restore.
    if(Test-PosOnlineBackupSupported $i $manager){
        $onlineAttempt=$true
        if((Get-Service -Name $i.state.apache_service).Status -ne 'Running' -or (Get-Service -Name $i.state.mariadb_service).Status -ne 'Running'){throw 'Online backup requires healthy running services.'}
        $counts=Invoke-PosSql $i ("SELECT COUNT(*) FROM information_schema.EVENTS WHERE EVENT_SCHEMA = '"+$i.state.database+"';") '' $i.state.database
        if($counts -cne '0'){throw 'Unreviewed scheduled database events prevent online backup.'}
        $onlineWork=Join-Path $i.root ('control\online-backup-work-'+[Guid]::NewGuid().ToString('N'));[void](New-Item -ItemType Directory -Path $onlineWork)
        try{
            $online=(Invoke-PosNative -Exe $i.php -Arguments @('-c',$i.php_ini,(Join-Path $manager 'pos-full-backup.php'),'capture-online',$i.root,$i.dump,$i.root_client,$onlineWork,(Join-Path $i.root 'backups'),$i.key) -LogFile $i.log -TimeoutSeconds 3600).Output|ConvertFrom-Json
            if($online.state -ceq 'deferred_busy'){RecordSchedule 'deferred_busy';$online|ConvertTo-Json -Depth 4;return}
            if($online.state -cne 'online_backup_verified' -or -not $online.integrity_verified -or $online.sha256 -cnotmatch '^[a-f0-9]{64}$'){throw 'Encrypted online backup did not verify.'}
            $last=Join-Path $i.root 'control\last-backup.json';$lastTemp=Join-Path $onlineWork 'last-backup.json'
            Write-PosLanRecord $lastTemp @{created_utc=[DateTime]::UtcNow.ToString('o');backup=$online.backup;sha256=$online.sha256;integrity_verified=$true;restore_verified=$false;scope='full_transactional_online'}
            if(Test-Path -LiteralPath $last){Replace-PosLanFile $lastTemp $last}else{Move-Item -LiteralPath $lastTemp -Destination $last}
            RecordSchedule 'verified';$online|ConvertTo-Json -Depth 4
        }finally{
            if(Test-Path -LiteralPath $onlineWork){Remove-Item -LiteralPath $onlineWork -Recurse -Force}
        }
        return
    }
    if((Get-PosOpenShiftCount $i) -ne 0){if($Scheduled){[IO.File]::AppendAllText($i.log,([DateTime]::UtcNow.ToString('o')+' backup deferred: open shift.'+"`r`n"));RecordSchedule 'deferred_open_shift';Write-Host 'Scheduled backup deferred: open shift.';return};throw 'Close cash shifts first.'}
    $id=[Guid]::NewGuid().ToString('N');$work=Join-Path $i.root ('control\backup-work-'+$id);[void](New-Item -ItemType Directory -Path $work)
    Write-PosLanRecord $pending @{transaction=$id;release=$i.state.release;database=$i.state.database;started_utc=[DateTime]::UtcNow.ToString('o')};$owned=$true
    Close-PosForMaintenance $i $id
    $result=New-PosMaintenanceBackup $i $work $manager
    Open-PosAfterMaintenance $i;Move-Item -LiteralPath $pending -Destination (Join-Path $work 'completed.json');$owned=$false
    $last=Join-Path $i.root 'control\last-backup.json';$lastTemp=Join-Path $work 'last-backup.json';Write-PosLanRecord $lastTemp @{created_utc=[DateTime]::UtcNow.ToString('o');backup=$result.backup.backup;sha256=$result.backup.sha256;integrity_verified=$true;restore_verified=$false};if(Test-Path -LiteralPath $last){Replace-PosLanFile $lastTemp $last}else{Move-Item -LiteralPath $lastTemp -Destination $last}
    RecordSchedule 'verified'
    $result.backup|ConvertTo-Json -Depth 4
}catch{
    # Private diagnostic stays outside the public site; never include SQL input or credentials.
    try{[IO.File]::AppendAllText($i.log,("Backup stage error: "+$_.Exception.GetType().Name+": "+($_.Exception.Message -replace '(?i)[a-f0-9]{32,}','[redacted]')+"`r`n"),[Text.UTF8Encoding]::new($false))}catch{}
    if($owned){try{Open-PosAfterMaintenance $i;Move-Item -LiteralPath $pending -Destination (Join-Path $work 'failed.json');$owned=$false}catch{}}
    RecordSchedule 'failed'
    if($onlineAttempt){throw 'Online backup could not complete; sales services and shifts were not stopped. See protected backup log.'}
    throw 'Backup could not complete. No original database restore was attempted. Inspect protected log; recover interrupted service only with ResumeInterruptedBackup.'
}finally{$env:PATH=$oldPath;if($lock){$lock.Dispose()}}
