#Requires -Version 5.1
#Requires -RunAsAdministrator
<# Disposable GitHub Windows runner only. Never invoke against a merchant installation. #>
[CmdletBinding()]param([Parameter(Mandatory)][string]$Root,[Parameter(Mandatory)][string]$Lab)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
if($Root -cnotmatch '^C:\\POSLab[0-9]+$' -or -not $env:GITHUB_ACTIONS -or -not $env:RUNNER_TEMP -or -not $Lab.StartsWith($env:RUNNER_TEMP+'\')){throw 'Native recovery acceptance requires an isolated Actions lab.'}
$deployment=Join-Path (Split-Path -Parent $PSScriptRoot) 'deployment'
$windows=Join-Path $deployment 'windows'
foreach($module in @('PosNative.psm1','PosLanNative.psm1','PosMaintenanceNative.psm1')){Import-Module (Join-Path $windows $module)}
$i=Get-PosMaintenanceInstall $Root
if($i.state.sequence -ne 2 -or $i.state.release -notmatch '^3\.4\.5-native-update-lab-' -or $i.state.database -notmatch '^pos_candidate_[a-f0-9]{12}$'){throw 'Expected staged lab generation two.'}
$work=Join-Path $Root ('control\recovery-lab-'+[Guid]::NewGuid().ToString('N'));[void](New-Item -ItemType Directory -Path $work)
function RunPhp([string[]]$ArgsList,[int]$Timeout=120){Invoke-PosNative -Exe $i.php -Arguments (@('-c',$i.php_ini)+$ArgsList) -LogFile $i.log -TimeoutSeconds $Timeout}
function Checksums([string]$Db){
    $map=@{};foreach($line in ((Invoke-PosSql $i 'SHOW FULL TABLES WHERE Table_type="BASE TABLE";' '' $Db) -split '\r?\n')){
        if(-not $line){continue};$table=($line -split "\x60t")[0]
        if($table -notmatch '^ospos_[A-Za-z0-9_]+$'){throw 'Unexpected fixture table.'}
        if($table -eq 'ospos_sessions'){continue}
        $r=Invoke-PosSql $i ("CHECKSUM TABLE "+[char]96+$table+[char]96+" EXTENDED;") '' $Db 300
        $value=($r -split "\x60t")[-1];if($value -notmatch '^\d+$'){throw 'Missing checksum.'};$map[$table]=$value
    }
    if($map.Count -lt 20){throw 'Incomplete table inventory.'};return $map
}
function MatchTables([hashtable]$Before,[hashtable]$After){if($Before.Count -ne $After.Count){throw 'Table count differs.'};foreach($k in $Before.Keys){if(-not $After.ContainsKey($k) -or $Before[$k] -ne $After[$k]){throw "Table mismatch: $k"}}}
$db=[string]$i.state.database
$marker='pos_lab_recovery_marker';$markerValue='native-recovery-fixture'
if((Get-PosOpenShiftCount $i) -ne 0){throw 'Lab shift unexpectedly open.'}
[void](Invoke-PosSql $i ('INSERT INTO ospos_app_config ('+[char]96+'key'+[char]96+','+[char]96+'value'+[char]96+") VALUES ('$marker','$markerValue');") '' $db)
$media=Join-Path $Root 'media\pos_lab_recovery_fixture.txt';[IO.File]::WriteAllText($media,'Native recovery media fixture',[Text.UTF8Encoding]::new($false))
$mediaHash=(Get-FileHash -LiteralPath $media).Hash;$before=Checksums $db
# Independent restore: create encrypted backup from actual running generation,
# decrypt into an isolated directory and import into a separately named DB.
& (Join-Path $windows 'Invoke-PosFullBackup.ps1') -InstallRoot $Root -ConfirmMaintenance | Out-Null
$last=[IO.File]::ReadAllText((Join-Path $Root 'control\last-backup.json'))|ConvertFrom-Json
if(-not $last.integrity_verified -or -not(Test-Path -LiteralPath $last.backup) -or (Get-FileHash -LiteralPath $last.backup).Hash -ine $last.sha256){throw 'Verified encrypted backup missing.'}
$restored=Join-Path $work 'restored'
$restore=(RunPhp @((Join-Path $deployment 'pos-full-backup.php'),'restore-stage',$last.backup,$i.key,$restored) 1800).Output|ConvertFrom-Json
if($restore.database -cne $db -or (Get-FileHash -LiteralPath (Join-Path $restored 'media\pos_lab_recovery_fixture.txt')).Hash -ine $mediaHash){throw 'Independent decrypted media/inventory mismatch.'}
$copy='pos_candidate_'+[Guid]::NewGuid().ToString('N').Substring(0,12)
$triggerCount=[int](Invoke-PosSql $i "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='$db';")
$port=[regex]::Match([IO.File]::ReadAllText($i.env_file),'(?m)^database\.default\.port\s*=\s*(\d+)\s*$').Groups[1].Value
$tool=Join-Path $deployment 'pos-candidate.php'
$copyMeta=(RunPhp @($tool,'prepare',$i.env_file,$work,$copy,$port,'18124')).Output|ConvertFrom-Json
$dump=Join-Path $work 'restore.sql';[void](RunPhp @($tool,'rewrite-dump',(Join-Path $restored 'database'),$dump,[string]$triggerCount))
[void](Invoke-PosSql $i ([IO.File]::ReadAllText((Join-Path $work 'create.sql'))))
[void](Invoke-PosNative -Exe $i.client -Arguments @("--defaults-file=$(Join-Path $work 'migration-client.ini')","--database=$copy") -InputFile $dump -LogFile $i.log -TimeoutSeconds 1800)
MatchTables $before (Checksums $copy)
$rebound=[int](Invoke-PosSql $i "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='$copy' AND DEFINER='$($copyMeta.migration_user)@127.0.0.1';")
if($rebound -ne $triggerCount){throw 'Independent restore triggers differ.'}
$denied=Invoke-PosNative -Exe $i.client -Arguments @("--defaults-file=$(Join-Path $work 'runtime-client.ini')","--database=$db") -InputText 'SELECT 1;' -AllowFailure
if($denied.ExitCode -eq 0){throw 'Restore user unexpectedly reached live database.'}
[void](Invoke-PosSql $i ([IO.File]::ReadAllText((Join-Path $work 'lock.sql'))))
[void](Invoke-PosSql $i "ALTER USER '$($copyMeta.runtime_user)'@'127.0.0.1' ACCOUNT LOCK;")
MatchTables $before (Checksums $db)
Write-Host "PASS independent encrypted restore: $($before.Count) matching non-session tables, $rebound triggers, media SHA and source isolation."
# Induce a *signed lab-only* candidate health failure, after candidate DB
# restore/migration, without altering the accepted release or real source.
$stateFile=Join-Path $Root 'control\installed.json'
$stateHash=(Get-FileHash -LiteralPath $stateFile).Hash;$envHash=(Get-FileHash -LiteralPath $i.env_file).Hash;$confHash=(Get-FileHash -LiteralPath $i.apache_config).Hash
$badOut=Join-Path $Lab 'negative-only';[void](New-Item -ItemType Directory -Path $badOut)
$index=Join-Path (Get-Location).Path 'public\index.php';$original=[IO.File]::ReadAllBytes($index)
try{
    [IO.File]::WriteAllText($index,'<?php http_response_code(503); echo "POS lab induced probe failure"; exit;',[Text.UTF8Encoding]::new($false))
    & (Get-Command php).Source (Join-Path $deployment 'pos-release.php') build (Get-Location).Path 3.4.5-native-failure-lab $env:GITHUB_SHA 3 $badOut (Join-Path $Lab 'lab-private.pem') | Out-Null
    if($LASTEXITCODE -ne 0){throw 'Signed negative fixture package could not be built.'}
}finally{[IO.File]::WriteAllBytes($index,$original)}
$bad=Get-ChildItem -LiteralPath $badOut -Directory|Select-Object -First 1
$failed=$false
try{& (Join-Path $windows 'Update-PosWindows.ps1') -InstallRoot $Root -PackageDirectory $bad.FullName -ProbePort 18123 -ConfirmMaintenance|Out-Null}catch{if($_.Exception.Message -notmatch 'Isolated candidate HTTP startup failed'){throw};$failed=$true}
if(-not $failed){throw 'Induced broken candidate was accepted.'}
if((Get-FileHash -LiteralPath $stateFile).Hash -ine $stateHash -or (Get-FileHash -LiteralPath $i.env_file).Hash -ine $envHash -or (Get-FileHash -LiteralPath $i.apache_config).Hash -ine $confHash -or (Test-Path -LiteralPath $i.gate)){throw 'Original generation configuration was not recovered.'}
$journal=$null
foreach($dir in (Get-ChildItem -LiteralPath (Join-Path $Root 'control') -Directory|Where-Object {$_.Name -match '^[a-f0-9]{32}$'})){
    $j=(RunPhp @((Join-Path $deployment 'pos-update-journal.php'),'inspect',$Root,$dir.Name)).Output|ConvertFrom-Json
    if($j.candidate.id -match '^3\.4\.5-native-failure-lab-'){$journal=$j;break}
}
if(-not $journal -or $journal.state -ne 'aborted'){throw 'Failed candidate did not have a durable aborted journal.'}
MatchTables $before (Checksums $db)
if((Get-FileHash -LiteralPath $media).Hash -ine $mediaHash){throw 'Live media changed during rollback.'}
$status=& (Join-Path $windows 'Get-PosWindowsStatus.ps1') -InstallRoot $Root|ConvertFrom-Json
if($LASTEXITCODE -ne 0 -or -not $status.http_ready -or $status.release -cne $i.state.release){throw 'Original service failed after rollback.'}
Write-Host "PASS induced signed candidate failure: previous generation recovered, candidate journal aborted, $($before.Count) protected tables unchanged, HTTP healthy."
[IO.File]::WriteAllText((Join-Path $Lab 'recovery-evidence.json'),(@{native_independent_restore=$true;native_induced_rollback=$true;protected_tables=$before.Count;restored_triggers=$rebound;media_hash_matched=$true;source_isolation=$true;http_healthy=$true;active_sequence=2}|ConvertTo-Json),[Text.UTF8Encoding]::new($false))
# All restored plaintext and fixture credentials are in the disposable runner,
# not in the uploaded artifacts. The broken package is not published.
