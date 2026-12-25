#Requires -Version 5.1
#Requires -RunAsAdministrator
<# Side-by-side update for a verified LOCAL-ONLY installation. LAN is disabled/re-enabled through the separate safe network transaction. #>
[CmdletBinding()]param([string]$InstallRoot='C:\ProgramData\POS',[string]$PackageDirectory,[ValidateRange(1024,65535)][int]$ProbePort=18123,[switch]$ConfirmMaintenance,[ValidatePattern('^[a-f0-9]{32}$')][string]$RecoverTransaction,[switch]$ResumeCommitted)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
if(-not $ConfirmMaintenance){throw 'Confirm closed-shift maintenance first.'}
foreach($module in @('PosNative.psm1','PosLanNative.psm1','PosMaintenanceNative.psm1')){Import-Module (Join-Path $PSScriptRoot $module)}
$i=Get-PosMaintenanceInstall $InstallRoot -AllowPendingUpdate:$([bool]$RecoverTransaction)
$lease=[IO.File]::Open((Join-Path $i.root 'control\.update-operation.lock'),[IO.FileMode]::OpenOrCreate,[IO.FileAccess]::ReadWrite,[IO.FileShare]::None)
$manager=Split-Path -Parent $PSScriptRoot;$journal=Join-Path $manager 'pos-update-journal.php';$candidateTool=Join-Path $manager 'pos-candidate.php';$releaseTool=Join-Path $manager 'pos-release.php';$planTool=Join-Path $manager 'pos-application-plan.php';$transaction=$RecoverTransaction;$work=$null;$probeProcess=$null;$committed=$false;$meta=$null;$oldPath=$env:PATH;$oldEnv=$env:OSPOS_ENV_DIR;$plan=$null;$fast=$false;$schema=$null;$capacityRefusedBeforeGate=$false
function Php([string[]]$Arg,[string]$InputText='', [string]$Cwd='', [int]$Timeout=120){Invoke-PosNative -Exe $i.php -Arguments (@('-c',$i.php_ini)+$Arg) -InputText $InputText -WorkingDirectory $Cwd -TimeoutSeconds $Timeout -LogFile $i.log}
function Journal([string]$State,[object]$Evidence){$path=Join-Path $work ('proof-'+$State+'-'+[Guid]::NewGuid().ToString('N')+'.json');Write-PosLanRecord $path $Evidence;$hash=(Get-FileHash -LiteralPath $path -Algorithm SHA256).Hash.ToLowerInvariant();[void](Php @($journal,'advance',$i.root,$transaction,$State,$hash))}
function Inspect-Journal{(Php @($journal,'inspect',$i.root,$transaction)).Output|ConvertFrom-Json}
function Get-SchemaVersion([string]$Database){
    $versions=Invoke-PosSql $i 'SELECT version FROM ospos_migrations ORDER BY version;' '' $Database 120
    $parsed=(Php @($planTool,'schema') ($versions+"`n")).Output|ConvertFrom-Json;return [long]$parsed.schema_version
}
function Assert-UpdateProtectedPath([string]$Path){
    $item=Get-Item -LiteralPath $Path -Force
    if($item.Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'Unsafe protected update path.'}
    $acl=Get-Acl -LiteralPath $item.FullName
    foreach($rule in $acl.GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier])){
        if($rule.AccessControlType -eq 'Allow' -and $rule.IdentityReference.Value -notin @('S-1-5-18','S-1-5-32-544')){throw 'Update trust/storage is not restricted to administrators and SYSTEM.'}
    }
}
function Lock-ProbeRuntime([string]$Database){
    if($Database -notmatch '^pos_candidate_([a-f0-9]{12})$'){throw 'Invalid isolated probe database identity.'}
    $suffix=$Matches[1];[void](Invoke-PosSql $i "ALTER USER IF EXISTS 'pos_mig_$suffix'@'127.0.0.1' ACCOUNT LOCK; ALTER USER IF EXISTS 'pos_run_$suffix'@'127.0.0.1' ACCOUNT LOCK;")
}
function Get-TableChecksums([string]$Database){
    $namesText=Invoke-PosSql $i 'SHOW FULL TABLES WHERE Table_type="BASE TABLE";' '' $Database 120
    $map=@{};foreach($line in ($namesText -split "`r?`n")){if(-not $line){continue};$name=($line -split "`t")[0];if($name -cnotmatch '^ospos_[a-zA-Z0-9_]+$'){throw 'Unexpected source table name.'};$r=Invoke-PosSql $i "CHECKSUM TABLE ``$name`` EXTENDED;" '' $Database 300;$value=($r -split "`t")[-1];if($value -notmatch '^\d+$'){throw 'Unable to verify table checksum.'};$map[$name]=$value};if($map.Count -lt 20){throw 'Incomplete database inventory.'};return $map
}
function Compare-Tables([hashtable]$Before,[hashtable]$After,[switch]$AfterMigration){
    if(-not $AfterMigration -and $Before.Count -ne $After.Count){throw 'Restored table inventory mismatch.'}
    foreach($name in $Before.Keys){if($AfterMigration -and $name -in @('ospos_migrations','ospos_sessions')){continue};if(-not $After.ContainsKey($name) -or $Before[$name] -ne $After[$name]){throw "Protected table mismatch: $name. Do not switch until a migration-specific reconciliation is approved."}}
}
function Read-Meta{[IO.File]::ReadAllText((Join-Path $work 'transaction.json'))|ConvertFrom-Json}
function Lock-OldRuntime{
    if((Inspect-Journal).mode -eq 'fast'){return}
    $record=[IO.File]::ReadAllText((Join-Path $work 'candidate-target.json'))|ConvertFrom-Json;$old=[string]$record.old_runtime_user
    if($old -notmatch '^(pos_app|pos_run_[a-f0-9]{12})$'){throw 'Cannot verify original runtime account; keep committed generation closed.'}
    [void](Invoke-PosSql $i "ALTER USER '$old'@'127.0.0.1' ACCOUNT LOCK;")
}
function Resume-NewGeneration{
    $j=Inspect-Journal;if($j.state -ne 'committed'){throw 'Only a durably committed generation may be resumed.'}
    $target=[IO.File]::ReadAllText((Join-Path $work 'candidate-target.json'))|ConvertFrom-Json
    $current=[IO.File]::ReadAllText((Join-Path $i.root 'control\installed.json'))|ConvertFrom-Json
    if($current.release -cne $j.candidate.id -or $current.database -cne $j.candidate.database -or (Get-FileHash -LiteralPath $i.apache_config).Hash -ine $target.apache_sha -or (Get-FileHash -LiteralPath $i.env_file).Hash -ine $target.env_sha){throw 'Committed generation configuration differs; do not reopen automatically.'}
    if(-not(Test-Path -LiteralPath $i.gate)){Write-PosLanRecord $i.gate @{transaction=$transaction;committed=$true}}
    Lock-OldRuntime
    [void](Invoke-PosNative -Exe $i.httpd -Arguments @('-f',$i.apache_config,'-t') -LogFile $i.log)
    Open-PosAfterMaintenance $i
    $ready=Invoke-WebRequest -UseBasicParsing -Uri ($current.url+'login') -TimeoutSec 15
    if($ready.StatusCode -ne 200 -or $ready.Content -notmatch 'login-form'){throw 'Committed generation health check failed; repair forward.'}
}
function Clear-PlaintextWork{
    foreach($name in @('recovery','candidate.sql','create.sql','lock.sql','migration-client.ini','runtime-client.ini','migrate.env','probe.env','probe-config','candidate-config','runtime.env','original.env')){$p=Join-Path $work $name;if(Test-Path -LiteralPath $p){Remove-Item -LiteralPath $p -Recurse -Force}}
}
function Recover-Original{
    $j=Inspect-Journal;if($j.state -eq 'committed'){if(Test-Path -LiteralPath $i.gate){throw 'Update already committed; resume verified new generation only. No old DB restore permitted.'};throw 'Update committed; old database cannot be reopened automatically.'}
    if($j.state -eq 'aborted'){return}
    if($j.state -eq 'prepared' -and -not(Test-Path -LiteralPath $i.gate) -and (Get-Service -Name $i.state.apache_service).Status -eq 'Running'){Journal 'rollback_pending' @{reason='no_switch_started'};Journal 'rolled_back_locked' @{original_running=$true;changes_applied=$false};Journal 'aborted' @{old_configuration_restored=$true};return}
    if(-not $meta){throw 'Recovery metadata unavailable; keep service closed and inspect protected journal.'}
    if($j.state -notin @('rollback_pending','rolled_back_locked')){Journal 'rollback_pending' @{reason='precommit_failure_or_interruption';transaction=$transaction}}
    if(-not(Test-Path -LiteralPath $i.gate)){Write-PosLanRecord $i.gate @{transaction=$transaction;recovery=$true}}
    Set-Service -Name $i.state.apache_service -StartupType Manual;Stop-Service -Name $i.state.apache_service -ErrorAction SilentlyContinue
    $targetPath=Join-Path $work 'candidate-target.json';$target=$null;if(Test-Path -LiteralPath $targetPath){$target=[IO.File]::ReadAllText($targetPath)|ConvertFrom-Json}
    foreach($file in @(@($i.apache_config,$meta.original_apache_sha,'apache_sha'),@($i.env_file,$meta.original_env_sha,'env_sha'),@((Join-Path $i.root 'control\installed.json'),$meta.original_state_sha,'state_sha'))){$actual=(Get-FileHash -LiteralPath $file[0]).Hash;$allowed=@($file[1]);if($target){$allowed+=@($target.($file[2]))};if($actual -notin $allowed){throw 'Live configuration changed outside this update; keep closed for reconciliation.'}}
    Lock-ProbeRuntime $j.probe_database
    foreach($pair in @(@('original-httpd.conf',$i.apache_config,$meta.original_apache_sha),@('original.env',$i.env_file,$meta.original_env_sha),@('original -in stalled.json',(Join-Path $i.root 'control\installed.json'),$meta.original_state_sha))){$source=Join-Path $work $pair[0];if((Get-FileHash -LiteralPath $source -Algorithm SHA256).Hash -ine $pair[2]){throw 'Original recovery file hash mismatch; keep service closed.'};Replace-PosLanFile $source $pair[1]}
    [void](Invoke-PosNative -Exe $i.httpd -Arguments @('-f',$i.apache_config,'-t') -LogFile $i.log)
    Start-Service -Name $i.state.apache_service;if((Get-Service $i.state.apache_service).Status -ne 'Running'){throw 'Original Apache did not restart.'}
    $j=Inspect-Journal;if($j.state -eq 'rollback_pending'){Journal 'rolled_back_locked' @{original_verified=$true;database=$j.original.database}}
    Journal 'aborted' @{old_configuration_restored=$true;original_db_never_written=$true};Open-PosAfterMaintenance $i
}
try{
    $env:PATH=(Join-Path $i.root 'runtime\php')+';'+(Join-Path $i.root 'runtime\apache\bin')+';'+$oldPath
    $i=Get-PosMaintenanceInstall $InstallRoot -AllowPendingUpdate:$([bool]$RecoverTransaction)
    if(Test-Path -LiteralPath (Join-Path $i.root 'control\lan-state.json')){throw 'Disable LAN using the verified LAN rollback first; re-enable the same trusted certificate after update. No data is changed.'}
    if($RecoverTransaction){$work=Join-Path $i.root ('control\updatework-'+$transaction);$meta=Read-Meta;if($ResumeCommitted){$committed=$true;Resume-NewGeneration;Clear-PlaintextWork;Write-Host 'Committed new generation resumed; old database remains locked.'}else{Recover-Original;Clear-PlaintextWork;Write-Host 'Original generation recovered; candidate database preserved for diagnosis.'};return}
    if(-not $PackageDirectory){throw 'Approved signed package directory required.'}
    $package=(Resolve-Path -LiteralPath $PackageDirectory).ProviderPath
    $descriptor=Join-Path $i.root 'control\update-trust.json'
    $signedNew=Test-Path -LiteralPath $descriptor -PathType Leaf
    if($signedNew){[void](Assert-PosApplicationDeliveryCapacity $i $manager $package)}
    if((Get-PosOpenShiftCount $i) -ne 0 -or (Test-Path -LiteralPath $i.gate)){throw 'Close all shifts and finish previous maintenance first.'}
    if(@(Get-NetTCPConnection -State Listen -LocalPort $ProbePort -ErrorAction SilentlyContinue).Count){throw 'Probe port occupied.'}
    if(Test-Path -LiteralPath (Join-Path $i.root 'control\backup-pending.json')){throw 'Recover interrupted backup before updating.'}
    $drive=[IO.DriveInfo]::new([IO.Path]::GetPathRoot($i.root));if($drive.AvailableFreeSpace -lt 2GB){throw 'Insufficient free disk space for maintenance staging and encrypted backup.'}
    if(-not $signedNew -and ($i.state.PSObject.Properties['trust_domain'] -or $i.state.PSObject.Properties['schema_version'] -or (Test-Path -LiteralPath (Join-Path $i.root 'control\manager-bootstrap.json')))){throw 'Missing protected independent trust descriptor; legacy fallback forbidden.'}
    if($signedNew){
        foreach($p in @($descriptor,(Join-Path $i.root 'control\update-trust'),(Join-Path $i.root 'control\update-candidates'))){Assert-UpdateProtectedPath $p}
        $schema=Get-SchemaVersion $i.state.database
        $plan=(Php @($planTool,'prepare',$i.root,$package,[string]$schema) '' '' 600).Output|ConvertFrom-Json
        [void](Assert-PosApplicationDeliveryCapacity $i $manager $package)
        $verified=$plan;$fast=$plan.mode -eq 'fast'
        $stagedPath=Join-Path (Join-Path $i.root 'releases') $verified.id
        if(Test-Path -LiteralPath $stagedPath){throw 'Inactive release already exists after previous attempt; use recovery or a new approved sequence.'}
        Move-Item -LiteralPath $plan.candidate_path -Destination $stagedPath
    }else{
        if((Test-Path -LiteralPath (Join-Path $package 'package.json')) -or (Test-Path -LiteralPath (Join-Path $package 'catalog.json'))){throw 'Independent trust has not been provisioned. Do not substitute the legacy key.'}
        $archive=Join-Path $package 'release.zip';$manifest=Join-Path $package 'manifest.json';$sig=Join-Path $package 'manifest.sig';$trust=Join-Path $i.root 'trust\release-public.pem'
        $verified=(Php @($releaseTool,'verify',$archive,$manifest,$sig,$trust)).Output|ConvertFrom-Json
        $stagedPath=Join-Path (Join-Path $i.root 'releases') $verified.id;if(-not(Test-Path -LiteralPath $stagedPath)){[void](Php @($releaseTool,'stage',$i.root,$archive,$manifest,$sig))};[void](Php @($releaseTool,'verify-staged',$i.root,$verified.id))
    }
    if([int]$verified.sequence -le [int]$i.state.sequence){throw 'Release must have a newer signed sequence.'}
    $candidate='pos_candidate_'+[Guid]::NewGuid().ToString('N').Substring(0,12)
    $targetDb=if($fast){[string]$i.state.database}else{$candidate}
    $original=@{id=$i.state.release;sequence=[int]$i.state.sequence;database=$i.state.database};$new=@{id=$verified.id;sequence=[int]$verified.sequence;database=$targetDb}
    $mode=if($fast){'fast'}else{'comprehensive'}
    $transaction=((Php @($journal,'begin',$i.root) (@{original=$original;candidate=$new;mode=$mode;probe_database=$candidate}|ConvertTo-Json -Depth 4 -Compress)).Output|ConvertFrom-Json).transaction
    $work=Join-Path $i.root ('control\updatework-'+$transaction);[void](New-Item -ItemType Directory -Path $work)
    $statePath=Join-Path $i.root 'control\installed.json';Copy-Item -LiteralPath $i.apache_config -Destination (Join-Path $work 'original-httpd.conf');Copy-Item -LiteralPath $i.env_file -Destination (Join-Path $work 'original.env');Copy-Item -LiteralPath $statePath -Destination (Join-Path $work 'original -in stalled.json')
    $meta=@{transaction=$transaction;original_apache_sha=(Get-FileHash -LiteralPath (Join-Path $work 'original-httpd.conf')).Hash;original_env_sha=(Get-FileHash -LiteralPath (Join-Path $work 'original.env')).Hash;original_state_sha=(Get-FileHash -LiteralPath (Join-Path $work 'original -in stalled.json')).Hash};Write-PosLanRecord (Join-Path $work 'transaction.json') $meta
    if($signedNew){
        Copy-Item -LiteralPath (Join-Path $package 'catalog.json') -Destination (Join-Path $work 'signed-catalog.json')
        Copy-Item -LiteralPath (Join-Path $package 'package.json') -Destination (Join-Path $work 'signed-package.json')
        if((Get-FileHash -LiteralPath (Join-Path $work 'signed-catalog.json')).Hash -ine $plan.catalog_sha256 -or (Get-FileHash -LiteralPath (Join-Path $work 'signed-package.json')).Hash -ine $plan.package_sha256){throw 'Signed metadata changed after preparation.'}
        $recheck=(Php @($planTool,'recheck',$i.root,(Join-Path $work 'signed-catalog.json'),(Join-Path $work 'signed-package.json'),[string]$schema) '' '' 600).Output|ConvertFrom-Json
        if(-not $recheck.verified -or $recheck.mode -cne $mode -or $recheck.id -cne $plan.id){throw 'Application authorization changed before maintenance.'}
        Write-PosLanRecord (Join-Path $work 'signed-plan.json') $plan
    }
    $expectedLocal=Join-Path $work 'canonical-original-httpd.conf';[void](Php @($candidateTool,'apache',$i.root,$original.id,[string]([uri]$i.state.url).Port,$expectedLocal));if(([IO.File]::ReadAllText($expectedLocal).Replace("`r`n","`n")) -cne ([IO.File]::ReadAllText($i.apache_config).Replace("`r`n","`n"))){throw 'Unexpected original web configuration; review before overwriting.'}
    $dbBytes=[long](Invoke-PosSql $i "SELECT COALESCE(SUM(data_length+index_length),0) FROM information_schema.TABLES WHERE TABLE_SCHEMA='$($i.state.database)';")
    if($drive.AvailableFreeSpace -lt ([Math]::Max(2GB,($dbBytes*4+512MB)))){$capacityRefusedBeforeGate=$signedNew;throw 'Insufficient space for verified snapshot and isolated DB probe.'}
    if($signedNew){
        try{[void](Assert-PosApplicationDeliveryCapacity $i $manager $package)}
        catch{if($_.Exception.Message -like '*Insufficient disk space*'){$capacityRefusedBeforeGate=$true};throw}
    }
    Close-PosForMaintenance $i $transaction;Journal 'maintenance_closed' @{apache='stopped';shifts=0}
    $backup=New-PosMaintenanceBackup $i $work $manager -KeepRestoreStage;Journal 'backup_verified' @{encrypted_sha256=$backup.backup.sha256;recovery_stage_verified=$true}
    $sourceDb=$i.state.database;$before=Get-TableChecksums $sourceDb
    $triggerCount=[int](Invoke-PosSql $i "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='$sourceDb';")
    $unsupported=[int](Invoke-PosSql $i "SELECT (SELECT COUNT(*) FROM information_schema.VIEWS WHERE TABLE_SCHEMA='$sourceDb')+(SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA='$sourceDb')+(SELECT COUNT(*) FROM information_schema.EVENTS WHERE EVENT_SCHEMA='$sourceDb');")
    if($unsupported -ne 0){throw 'Unsupported views, routines or events require a reviewed restore plan.'}
    $dbPortLine=[regex]::Match([IO.File]::ReadAllText($i.env_file),'(?m)^database\.default\.port\s*=\s*(\d+)\s*$');if(-not $dbPortLine.Success){throw 'Invalid database port.'};$dbPort=[int]$dbPortLine.Groups[1].Value
    $candidateMeta=(Php @($candidateTool,'prepare',$i.env_file,$work,$candidate,[string]$dbPort,[string]$ProbePort)).Output|ConvertFrom-Json
    $dump=Join-Path $work 'candidate.sql';[void](Php @($candidateTool,'rewrite-dump',(Join-Path $backup.restore.stage 'database'),$dump,[string]$triggerCount))
    [void](Invoke-PosSql $i ([IO.File]::ReadAllText((Join-Path $work 'create.sql'))))
    [void](Invoke-PosNative -Exe $i.client -Arguments @("--defaults-file=$(Join-Path $work 'migration-client.ini')", "--database=$candidate") -InputFile $dump -LogFile $i.log -TimeoutSeconds 1800)
    $restored=Get-TableChecksums $candidate;Compare-Tables $before $restored
    $rebound=[int](Invoke-PosSql $i "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='$candidate' AND DEFINER='$($candidateMeta.migration_user)@127.0.0.1';");if($rebound -ne $triggerCount){throw 'Candidate trigger definer inventory differs.'}
    Journal 'candidate_restored' @{tables=$before.Count;triggers=$rebound;source=$sourceDb;candidate=$candidate}
    $app=Join-Path (Join-Path $i.root 'releases') $verified.id
    if($signedNew){
        foreach($pair in @(@('writable','signed-writable-template'),@('public\uploads','signed-media-template'))){
            $actual=Join-Path $app $pair[0];$saved=Join-Path $work $pair[1]
            Move-Item -LiteralPath $actual -Destination $saved;Copy-Item -LiteralPath $saved -Destination $actual -Recurse
        }
    }
    $candidateConfig=Join-Path $work 'candidate-config';[void](New-Item -ItemType Directory -Path $candidateConfig);Copy-Item -LiteralPath (Join-Path $work 'migrate.env') -Destination (Join-Path $candidateConfig '.env');$env:OSPOS_ENV_DIR=$candidateConfig
    if(-not $fast){
        $migration=Php @('spark','migrate','-n','App') '' $app 600;if($migration.Output -match 'DatabaseException|\[Error\]|\[RuntimeException\]|Backtrace:' -or $migration.Output -notmatch 'Migrations complete\.|Nothing to migrate|No migrations'){throw 'Candidate migration completion not confirmed.'}
    }
    [void](Invoke-PosSql $i ([IO.File]::ReadAllText((Join-Path $work 'lock.sql'))))
    $after=Get-TableChecksums $candidate
    if($fast){Compare-Tables $before $after}else{Compare-Tables $before $after -AfterMigration}
    Compare-Tables $before (Get-TableChecksums $sourceDb)
    if($signedNew -and (Get-SchemaVersion $candidate) -ne $plan.schema_to){throw 'Candidate migration ledger differs from signed target schema.'}
    Journal 'candidate_migrated' @{mode=$mode;migration_executed=(-not $fast);protected_tables_verified=$true;source_unchanged=$true;candidate_definer_locked=$true}
    $probeConfig=Join-Path $work 'probe-config';[void](New-Item -ItemType Directory -Path $probeConfig);Copy-Item -LiteralPath (Join-Path $work 'probe.env') -Destination (Join-Path $probeConfig '.env');$probeConf=Join-Path $work 'probe-httpd.conf'
    [void](Php @($candidateTool,'probe-apache',$i.root,$verified.id,[string]$ProbePort,$probeConf,$work))
    $env:OSPOS_ENV_DIR=$probeConfig;[void](Invoke-PosNative -Exe $i.httpd -Arguments @('-f',$probeConf,'-t') -LogFile $i.log)
    $probeProcess=Start-Process -FilePath $i.httpd -ArgumentList @('-f',$probeConf,'-X') -PassThru -WindowStyle Hidden -RedirectStandardOutput (Join-Path $work 'probe-out.log') -RedirectStandardError (Join-Path $work 'probe-stderr.log')
    $healthy=$false;for($n=0;$n -lt 30;$n++){try{$r=Invoke-WebRequest -UseBasicParsing -Uri "http://127.0.0.1:$ProbePort/login" -TimeoutSec 4;if($r.StatusCode -eq 200 -and $r.Content -match 'login-form'){$healthy=$true;break}}catch{};Start-Sleep 1};if(-not $healthy){throw 'Isolated candidate HTTP startup failed.'}
    Stop-Process -Id $probeProcess.Id -Force;$probeProcess.WaitForExit();$probeProcess=$null
    Compare-Tables $before (Get-TableChecksums $candidate) -AfterMigration;Compare-Tables $before (Get-TableChecksums $sourceDb)
    if($fast){Lock-ProbeRuntime $candidate}
    if($signedNew){
        foreach($pair in @(@('writable','signed-writable-template','probe-writable'),@('public\uploads','signed-media-template','probe-media'))){
            Move-Item -LiteralPath (Join-Path $app $pair[0]) -Destination (Join-Path $work $pair[2])
            Move-Item -LiteralPath (Join-Path $work $pair[1]) -Destination (Join-Path $app $pair[0])
        }
        $finalPlan=(Php @($planTool,'recheck',$i.root,(Join-Path $work 'signed-catalog.json'),(Join-Path $work 'signed-package.json'),[string]$schema) '' '' 600).Output|ConvertFrom-Json
        if(-not $finalPlan.verified -or $finalPlan.mode -cne $mode -or $finalPlan.package_sha256 -cne $plan.package_sha256 -or $finalPlan.catalog_sha256 -cne $plan.catalog_sha256){throw 'Candidate authorization changed during preparation.'}
    }
    Journal 'candidate_healthy' @{loopback_probe=$true;finance_checksums=$true;mode=$mode}
    # Preserve the original live media/writable and never publish the probe configuration.
    Move-Item -LiteralPath (Join-Path $app 'writable') -Destination (Join-Path $work 'candidate-writable-template');Move-Item -LiteralPath (Join-Path $app 'public\uploads') -Destination (Join-Path $work 'candidate-media-template')
    [void](New-Item -ItemType Junction -Path (Join-Path $app 'writable') -Target (Join-Path $i.root 'writable'));[void](New-Item -ItemType Junction -Path (Join-Path $app 'public\uploads') -Target (Join-Path $i.root 'media'))
    $webSid="NT SERVICE\$($i.state.apache_service)";$icacls=Join-Path $env:SystemRoot 'System32\icacls.exe';[void](Invoke-PosNative -Exe $icacls -Arguments @($app,'/grant:r',"${webSid}:(RX)") -LogFile $i.log)
    foreach($p in @('app','vendor')){[void](Invoke-PosNative -Exe $icacls -Arguments @((Join-Path $app $p),'/grant:r',"${webSid}:(OI)(CI)(RX)") -LogFile $i.log)}
    $public=Join-Path $app 'public';[void](Invoke-PosNative -Exe $icacls -Arguments @($public,'/grant:r',"${webSid}:(RX)") -LogFile $i.log);foreach($entry in Get-ChildItem -LiteralPath $public -Force){if($entry.Attributes-band [IO.FileAttributes]::ReparsePoint){continue};$rights=if($entry.PSIsContainer){'(OI)(CI)(RX)'}else{'(RX)'};[void](Invoke-PosNative -Exe $icacls -Arguments @($entry.FullName,'/grant:r',"${webSid}:$rights") -LogFile $i.log)}
    # The new release junction objects need their own traverse ACL even though
    # the persistent targets already have the service's Modify permission.
    foreach($junctionPath in @((Join-Path $app 'writable'),(Join-Path $app 'public\uploads'))){
        if(((Get-Item -LiteralPath $junctionPath -Force).Attributes -band [IO.FileAttributes]::ReparsePoint) -eq 0){throw 'Expected managed data junction missing.'}
        [void](Invoke-PosNative -Exe $icacls -Arguments @($junctionPath,'/L','/grant:r',"${webSid}:(RX)") -LogFile $i.log)
    }
    $mainConf=Join-Path $work 'candidate-httpd.conf';$httpPort=([uri]$i.state.url).Port;[void](Php @($candidateTool,'apache',$i.root,$verified.id,[string]$httpPort,$mainConf));$runtimeEnv=Join-Path $work 'runtime.env';if($fast){$runtimeEnv=Join-Path $work 'original.env'};$newState=Join-Path $work 'candidate -in stalled.json';$current=[IO.File]::ReadAllText($statePath)|ConvertFrom-Json;$current.release=$verified.id;$current.sequence=[int]$verified.sequence;$current.database=$targetDb;if($signedNew){$current|Add-Member -NotePropertyName schema_version -NotePropertyValue ([long]$plan.schema_to) -Force;$current|Add-Member -NotePropertyName trust_domain -NotePropertyValue ([string]$plan.domain) -Force};Write-PosLanRecord $newState $current
    $oldRuntime=([regex]::Match([IO.File]::ReadAllText((Join-Path $work 'original.env')),'(?m)^database\.default\.username\s*=\s*[''"]?(pos_app|pos_run_[a-f0-9]{12})[''"]?\s*$')).Groups[1].Value;if($oldRuntime -notmatch '^(pos_app|pos_run_[a-f0-9]{12})$'){throw 'Original runtime identity unverified.'}
    Write-PosLanRecord (Join-Path $work 'candidate-target.json') @{old_runtime_user=$oldRuntime;apache_sha=(Get-FileHash -LiteralPath $mainConf).Hash;env_sha=(Get-FileHash -LiteralPath $runtimeEnv).Hash;state_sha=(Get-FileHash -LiteralPath $newState).Hash}
    Journal 'switching' @{candidate=$targetDb;probe_database=$candidate;mode=$mode;maintenance_gate=$true};Replace-PosLanFile $mainConf $i.apache_config;Replace-PosLanFile $runtimeEnv $i.env_file;Replace-PosLanFile $newState $statePath
    $env:OSPOS_ENV_DIR=Join-Path $i.root 'config\app';[void](Invoke-PosNative -Exe $i.httpd -Arguments @('-f',$i.apache_config,'-t') -LogFile $i.log);Start-Service -Name $i.state.apache_service
    $status=0;for($n=0;$n -lt 20;$n++){try{$r=Invoke-WebRequest -UseBasicParsing -Uri ($i.state.url+'login') -TimeoutSec 5;$status=[int]$r.StatusCode}catch{if($_.Exception.Response){$status=[int]$_.Exception.Response.StatusCode}};if($status -eq 503){break};Start-Sleep 1};if($status -ne 503){throw 'Switched main service is not demonstrably closed to sales.'}
    Journal 'switched_locked' @{main_service_running=$true;http_status=$status;candidate=$targetDb}
    Journal 'committed' @{release=$verified.id;database=$targetDb;mode=$mode;backup_sha256=$backup.backup.sha256};$committed=$true
    Lock-OldRuntime
    Set-Service -Name $i.state.apache_service -StartupType Automatic;Remove-Item -LiteralPath $i.gate -Force
    $ready=Invoke-WebRequest -UseBasicParsing -Uri ($i.state.url+'login') -TimeoutSec 15;if($ready.StatusCode -ne 200 -or $ready.Content -notmatch 'login-form'){throw 'Committed candidate did not become healthy; keep closed, repair forward.'}
    Clear-PlaintextWork
    [pscustomobject]@{state='committed';release=$verified.id;database=$targetDb;mode=$mode;backup=$backup.backup.backup;original_database_retained=$sourceDb;lan_reenable_required=$true}|ConvertTo-Json -Depth 4
}catch{
    if($probeProcess -and -not $probeProcess.HasExited){try{$probeProcess.Kill();$probeProcess.WaitForExit()}catch{}}
    if($transaction -and $work -and $meta -and -not $committed -and -not $RecoverTransaction){
        try{Recover-Original;Clear-PlaintextWork}catch{throw 'Update interrupted; keep Apache closed and run explicit recovery using the pending journal.'}
        # Only a verified pre-gate capacity refusal can put the untouched
        # candidate back in the protected staging area for the same delivery.
        # Other aborted releases are preserved for diagnosis; no auto-delete.
        if($capacityRefusedBeforeGate){
            try{
                if((Inspect-Journal).state -cne 'aborted' -or (Test-Path -LiteralPath $i.gate) -or (Get-Service -Name $i.state.apache_service).Status -ne 'Running' -or (Get-FileHash -LiteralPath (Join-Path $i.root 'control\installed.json')).Hash -ine $meta.original_state_sha){throw 'Original generation not verified after capacity denial.'}
                $target=Join-Path (Join-Path $i.root 'control\update-candidates') $plan.id
                if($target -cne $plan.candidate_path -or (Test-Path -LiteralPath $target)){throw 'Application retry staging identity differs.'}
                Assert-UpdateProtectedPath $stagedPath
                $retry=(Php @($planTool,'recheck',$i.root,(Join-Path $work 'signed-catalog.json'),(Join-Path $work 'signed-package.json'),[string]$schema) '' '' 600).Output|ConvertFrom-Json
                if(-not $retry.verified -or $retry.id -cne $plan.id -or $retry.package_sha256 -cne $plan.package_sha256){throw 'Application retry candidate differs.'}
                Move-Item -LiteralPath $stagedPath -Destination $target
            }catch{throw 'Insufficient disk space; original store is running. Inactive candidate retained for technician review; no rollback of sales.'}
        }
    }
    elseif($committed){try{if(-not(Test-Path -LiteralPath $i.gate)){Write-PosLanRecord $i.gate @{transaction=$transaction;committed=$true}};Stop-Service -Name $i.state.apache_service;Set-Service -Name $i.state.apache_service -StartupType Manual}catch{};throw 'Update committed. New generation must be repaired or resumed; old database rollback is forbidden.'}
    throw
}finally{$env:PATH=$oldPath;$env:OSPOS_ENV_DIR=$oldEnv;$lease.Dispose()}
