#Requires -Version 5.1
#Requires -RunAsAdministrator
<# One-time synthetic owner trial only. Restores the last verified encrypted
   backup into a uniquely named private candidate database on the dedicated
   POSFieldLocal MariaDB. Never switches the active app, stops services or
   replaces live data. No key, password, paths or data are printed. #>
[CmdletBinding()]
param([switch]$ConfirmTemporaryRestore)
Set-StrictMode -Version Latest
$ErrorActionPreference='Stop'
if(-not $ConfirmTemporaryRestore){throw 'Explicit confirmation of temporary isolated field restore required.'}
$root='C:\POSFieldLocal'
$source='7211bdf108cf3510237f00b70efc01dae921e9d3'
$expectedRelease='3.4.5-beta-lab-field-2-'+$source
$expectedAnchor='284532023caf87f26f3f09640439bedc2c617631b4776fb88e80f52ac01afa60'
$bootstrap=Join-Path $root 'bootstrap'
$control=Join-Path $root 'control'
$managerLease=$null;$operationLease=$null;$work=$null;$created=$false;$complete=$false
$oldPath=$env:PATH
function Refuse([string]$Message){throw $Message}
function Read-State{[IO.File]::ReadAllText((Join-Path $control 'installed.json'))|ConvertFrom-Json}
function Checksum-Map([string]$Db){
    if($Db -cnotmatch '^pos_[a-z0-9_]{1,55}$'){Refuse 'Unexpected database identity.'}
    $map=@{}
    foreach($line in ((Invoke-PosSql $i 'SHOW FULL TABLES WHERE Table_type="BASE TABLE";' '' $Db) -split '\r?\n')){
        if(-not $line){continue}
        $table=($line -split '\t')[0]
        if($table -cnotmatch '^ospos_[A-Za-z0-9_]+$'){Refuse 'Unexpected table name.'}
        if($table -ceq 'ospos_sessions'){continue}
        $value=((Invoke-PosSql $i ("CHECKSUM TABLE "+[char]96+$table+[char]96+" EXTENDED;") '' $Db 300) -split '\t')[-1]
        if($value -notmatch '^\d+$'){Refuse 'Checksum unavailable.'}
        $map[$table]=$value
    }
    if($map.Count -lt 20){Refuse 'Incomplete table inventory.'}
    return $map
}
function Match-Map([hashtable]$A,[hashtable]$B){
    if($A.Count -ne $B.Count){Refuse 'Table inventory mismatch.'}
    foreach($name in $A.Keys){if(-not $B.ContainsKey($name) -or $A[$name] -cne $B[$name]){Refuse 'Non-session database checksum mismatch.'}}
}
function Php([string[]]$ArgsList,[int]$Timeout=120){
    (Invoke-PosNative -Exe $i.php -Arguments (@('-c',$i.php_ini)+$ArgsList) -TimeoutSeconds $Timeout).Output|ConvertFrom-Json
}
try{
    foreach($dir in @($root,$bootstrap,$control,(Join-Path $bootstrap 'windows'))){
        if(-not(Test-Path -LiteralPath $dir -PathType Container) -or ((Get-Item -LiteralPath $dir -Force).Attributes -band [IO.FileAttributes]::ReparsePoint)){Refuse 'Dedicated trial installation required.'}
    }
    Import-Module (Join-Path $bootstrap 'windows\PosNative.psm1')
    Import-Module (Join-Path $bootstrap 'windows\PosMaintenanceNative.psm1')
    foreach($path in @($bootstrap,$control,(Join-Path $bootstrap 'windows'),(Join-Path $control 'installed.json'))){Assert-PosGatewayPath $path}
    $managerLease=[IO.File]::Open((Join-Path $control '.manager-launch.lock'),[IO.FileMode]::OpenOrCreate,[IO.FileAccess]::ReadWrite,[IO.FileShare]::None)
    $operationLease=[IO.File]::Open((Join-Path $control '.update-operation.lock'),[IO.FileMode]::OpenOrCreate,[IO.FileAccess]::ReadWrite,[IO.FileShare]::None)
    $i=Get-PosMaintenanceInstall $root
    if($i.root -ine $root -or $i.state.release -cne $expectedRelease -or $i.state.sequence -ne 2 -or $i.state.apache_service -cne 'POSFieldLocal-Apache' -or $i.state.mariadb_service -cne 'POSFieldLocal-MariaDB'){Refuse 'Not the exact owner field trial.'}
    if((Get-PosOpenShiftCount $i) -ne 0 -or (Test-Path -LiteralPath $i.gate)){Refuse 'Close all shifts and complete maintenance first.'}
    foreach($name in @('backup-pending.json','manager-pending.json','runtime-pending.json','lan-pending.json','update-lan-continuation.json','FAILED.json')){if(Test-Path -LiteralPath (Join-Path $control $name)){Refuse 'Unfinished maintenance; do not restore.'}}
    $env:PATH=(Join-Path $root 'runtime\php')+';'+(Join-Path $root 'runtime\apache\bin')+';'+$oldPath
    $current=Php @((Join-Path $bootstrap 'pos-manager.php'),'current',$root)
    if($current.domain -cne 'beta' -or $current.anchor_sha256 -cne $expectedAnchor -or $current.id -cne ('2.0.0-'+$source) -or $current.sequence -ne 2){Refuse 'Unexpected trial manager identity.'}
    $manager=[string]$current.path
    Assert-PosGatewayPath $manager
    $record=Join-Path $control 'last-backup.json';Assert-PosGatewayPath $record
    $last=[IO.File]::ReadAllText($record)|ConvertFrom-Json
    if(-not $last.integrity_verified -or $last.sha256 -cnotmatch '^[a-f0-9]{64}$'){Refuse 'Verified backup record required.'}
    $backup=[IO.Path]::GetFullPath([string]$last.backup)
    $backupRoot=Join-Path $root 'backups'
    if(-not $backup.StartsWith($backupRoot+'\',[StringComparison]::OrdinalIgnoreCase)){Refuse 'Backup not inside this dedicated installation.'}
    Assert-PosGatewayPath $backupRoot
    Assert-PosGatewayPath $backup
    Assert-PosGatewayPath $i.key
    if((Get-FileHash -LiteralPath $backup -Algorithm SHA256).Hash -ine $last.sha256){Refuse 'Backup checksum mismatch.'}
    $drive=[IO.DriveInfo]::new([IO.Path]::GetPathRoot($root))
    if($drive.AvailableFreeSpace -lt ([long](Get-Item -LiteralPath $backup).Length*8+3GB)){Refuse 'Insufficient capacity for safe restore.'}
    $db=[string]$i.state.database
    if($db -cnotmatch '^pos_[a-z0-9_]{1,55}$'){Refuse 'Invalid active database.'}
    $stateHash=(Get-FileHash -LiteralPath (Join-Path $control 'installed.json')).Hash
    $configHash=(Get-FileHash -LiteralPath $i.env_file).Hash
    $apachePid=(Get-CimInstance Win32_Service -Filter "Name='POSFieldLocal-Apache'").ProcessId
    $dbPid=(Get-CimInstance Win32_Service -Filter "Name='POSFieldLocal-MariaDB'").ProcessId
    if(-not $apachePid -or -not $dbPid){Refuse 'Trial services are not running.'}
    $before=Checksum-Map $db
    $triggerCount=[int](Invoke-PosSql $i "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='$db';")
    $token=[guid]::NewGuid().ToString('N')
    $work=Join-Path $control ('field-restore-'+$token)
    [void](New-Item -ItemType Directory -Path $work)
    Assert-PosGatewayPath $work
    $stage=Join-Path $work 'restored'
    $restore=Php @((Join-Path $manager 'pos-full-backup.php'),'restore-stage',$backup,$i.key,$stage) 1800
    if($restore.database -cne $db -or $restore.release -cne $expectedRelease -or $restore.active_changed -or $restore.files -lt 2){Refuse 'Restored snapshot does not identify the current trial.'}
    Assert-PosGatewayPath $stage
    $copy='pos_candidate_'+$token.Substring(0,12)
    $migration='pos_mig_'+$token.Substring(0,12)
    $runtime='pos_run_'+$token.Substring(0,12)
    if($copy -ceq $db){Refuse 'Candidate equals active database.'}
    if([int](Invoke-PosSql $i "SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='$copy';") -ne 0){Refuse 'Candidate already exists.'}
    if([int](Invoke-PosSql $i "SELECT COUNT(*) FROM mysql.user WHERE User IN ('$migration','$runtime');") -ne 0){Refuse 'Candidate users already exist.'}
    $port=([regex]::Match([IO.File]::ReadAllText($i.env_file),'(?m)^database\.default\.port\s*=\s*(\d+)\s*$')).Groups[1].Value
    if(-not $port){Refuse 'Dedicated database port unavailable.'}
    $tool=Join-Path $manager 'pos-candidate.php'
    $meta=Php @($tool,'prepare',$i.env_file,$work,$copy,$port,'18124')
    if($meta.database -cne $copy -or $meta.previous_database -cne $db -or $meta.migration_user -cne $migration -or $meta.runtime_user -cne $runtime){Refuse 'Candidate ownership mismatch.'}
    $dump=Join-Path $work 'restore.sql'
    $rewritten=Php @($tool,'rewrite-dump',(Join-Path $stage 'database'),$dump,[string]$triggerCount) 1800
    if($rewritten.source_database -cne $db -or $rewritten.rebound_triggers -ne $triggerCount){Refuse 'Backup trigger inventory mismatch.'}
    # These fixed tool-generated statements create only the checked random
    # candidate schema and users; they do not change the active database.
    [void](Invoke-PosSql $i ([IO.File]::ReadAllText((Join-Path $work 'create.sql'))))
    $created=$true
    [void](Invoke-PosNative -Exe $i.client -Arguments @("--defaults-file=$(Join-Path $work 'migration-client.ini')","--database=$copy") -InputFile $dump -TimeoutSeconds 1800)
    Match-Map $before (Checksum-Map $copy)
    $rebound=[int](Invoke-PosSql $i "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='$copy' AND DEFINER='$migration@127.0.0.1';")
    if($rebound -ne $triggerCount){Refuse 'Candidate trigger inventory mismatch.'}
    $denied=Invoke-PosNative -Exe $i.client -Arguments @("--defaults-file=$(Join-Path $work 'runtime-client.ini')","--database=$db") -InputText 'SELECT 1;' -AllowFailure
    if($denied.ExitCode -eq 0){Refuse 'Candidate user unexpectedly reached active database.'}
    Match-Map $before (Checksum-Map $db)
    if((Read-State).database -cne $db -or (Get-FileHash -LiteralPath (Join-Path $control 'installed.json')).Hash -cne $stateHash -or (Get-FileHash -LiteralPath $i.env_file).Hash -cne $configHash -or (Get-PosOpenShiftCount $i) -ne 0){Refuse 'Active generation or business data changed during rehearsal.'}
    if((Get-CimInstance Win32_Service -Filter "Name='POSFieldLocal-Apache'").ProcessId -ne $apachePid -or (Get-CimInstance Win32_Service -Filter "Name='POSFieldLocal-MariaDB'").ProcessId -ne $dbPid){Refuse 'Trial services changed during rehearsal.'}
    # Temporary artifacts were created and matched above. Remove only this
    # random candidate and its two new accounts; no other data is selected.
    [void](Invoke-PosSql $i "ALTER USER '$migration'@'127.0.0.1' ACCOUNT LOCK; ALTER USER '$runtime'@'127.0.0.1' ACCOUNT LOCK;")
    [void](Invoke-PosSql $i ('DROP DATABASE '+[char]96+$copy+[char]96+"; DROP USER '$migration'@'127.0.0.1', '$runtime'@'127.0.0.1';"))
    $created=$false
    if([int](Invoke-PosSql $i "SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='$copy';") -ne 0){Refuse 'Temporary database cleanup incomplete.'}
    # Only this newly created and protected restore scratch may be removed.
    Assert-PosGatewayPath $work
    Remove-Item -LiteralPath $work -Recurse -Force
    $complete=$true
    [pscustomobject]@{state='field_isolated_restore_pass';backup_file_verified=$true;restored_files=$restore.files;matched_non_session_tables=$before.Count;restored_triggers=$rebound;candidate_access_to_source_denied=$true;source_data_unchanged=$true;services_unchanged=$true;temporary_candidate_removed=$true;commercial=$false}|ConvertTo-Json
}catch{
    if($created){
        try{[void](Invoke-PosSql $i "ALTER USER '$migration'@'127.0.0.1' ACCOUNT LOCK; ALTER USER '$runtime'@'127.0.0.1' ACCOUNT LOCK;")}catch{}
    }
    # Never print database paths, credentials, SQL or raw native errors. On
    # uncertainty leave the unique protected workspace for maintainer review.
    throw 'Trial restore not confirmed; do not rerun or delete any resources. The maintainer must inspect the protected state.'
}finally{
    $env:PATH=$oldPath
    if($operationLease){$operationLease.Dispose()}
    if($managerLease){$managerLease.Dispose()}
}
