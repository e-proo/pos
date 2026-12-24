#Requires -Version 5.1
#Requires -RunAsAdministrator
[CmdletBinding()]param([string]$InstallRoot='C:\ProgramData\POS',[switch]$ConfirmMaintenance,[switch]$Scheduled,[switch]$ResumeInterruptedBackup)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
if(-not($ConfirmMaintenance -or $Scheduled -or $ResumeInterruptedBackup)){throw 'Confirm closed-shift maintenance or run the approved scheduled task.'}
Import-Module (Join-Path $PSScriptRoot 'PosNative.psm1') -Force;Import-Module (Join-Path $PSScriptRoot 'PosLanNative.psm1') -Force;Import-Module (Join-Path $PSScriptRoot 'PosMaintenanceNative.psm1') -Force
$i=Get-PosMaintenanceInstall $InstallRoot;$lock=[IO.File]::Open((Join-Path $i.root 'control\.update-operation.lock'),[IO.FileMode]::OpenOrCreate,[IO.FileAccess]::ReadWrite,[IO.FileShare]::None);$manager=Split-Path -Parent $PSScriptRoot
$pending=Join-Path $i.root 'control\backup-pending.json';$owned=$false;$oldPath=$env:PATH
try{
    $i=Get-PosMaintenanceInstall $InstallRoot;$env:PATH=(Join-Path $i.root 'runtime\php')+';'+(Join-Path $i.root 'runtime\apache\bin')+';'+$oldPath
    if($ResumeInterruptedBackup){if(-not(Test-Path -LiteralPath $pending)){throw 'No interrupted backup record.'};$rec=[IO.File]::ReadAllText($pending)|ConvertFrom-Json;if($rec.release -cne $i.state.release -or $rec.database -cne $i.state.database){throw 'Generation changed; do not reopen.'};Open-PosAfterMaintenance $i;Move-Item -LiteralPath $pending -Destination (Join-Path $i.root ('control\backup-recovered-'+$rec.transaction+'.json'));Write-Host 'Original service reopened; incomplete backup was not declared valid.';return}
    if((Test-Path -LiteralPath $pending) -or (Test-Path -LiteralPath $i.gate)){throw 'Interrupted maintenance requires recovery first.'}
    if((Get-PosOpenShiftCount $i) -ne 0){if($Scheduled){[IO.File]::AppendAllText($i.log,([DateTime]::UtcNow.ToString('o')+' backup deferred: open shift.'+"`r`n"));Write-Host 'Scheduled backup deferred: open shift.';return};throw 'Close cash shifts first.'}
    $id=[Guid]::NewGuid().ToString('N');$work=Join-Path $i.root ('control\backup-work-'+$id);[void](New-Item -ItemType Directory -Path $work)
    Write-PosLanRecord $pending @{transaction=$id;release=$i.state.release;database=$i.state.database;started_utc=[DateTime]::UtcNow.ToString('o')};$owned=$true
    Close-PosForMaintenance $i $id
    $result=New-PosMaintenanceBackup $i $work $manager
    Open-PosAfterMaintenance $i;Move-Item -LiteralPath $pending -Destination (Join-Path $work 'completed.json');$owned=$false
    $last=Join-Path $i.root 'control\last-backup.json';$lastTemp=Join-Path $work 'last-backup.json';Write-PosLanRecord $lastTemp @{created_utc=[DateTime]::UtcNow.ToString('o');backup=$result.backup.backup;sha256=$result.backup.sha256;integrity_verified=$true;restore_verified=$false};if(Test-Path -LiteralPath $last){Replace-PosLanFile $lastTemp $last}else{Move-Item -LiteralPath $lastTemp -Destination $last}
    $result.backup|ConvertTo-Json -Depth 4
}catch{
    # Private diagnostic stays outside the public site; never include SQL input or credentials.
    try{[IO.File]::AppendAllText($i.log,("Backup stage error: "+$_.Exception.GetType().Name+": "+($_.Exception.Message -replace '(?i)[a-f0-9]{32,}','[redacted]')+"`r`n"),[Text.UTF8Encoding]::new($false))}catch{}
    if($owned){try{Open-PosAfterMaintenance $i;Move-Item -LiteralPath $pending -Destination (Join-Path $work 'failed.json');$owned=$false}catch{}}
    throw 'Backup could not complete. No original database restore was attempted. Inspect protected log; recover interrupted service only with ResumeInterruptedBackup.'
}finally{$env:PATH=$oldPath;$lock.Dispose()}
