#Requires -Version 5.1
#Requires -RunAsAdministrator
[CmdletBinding()]param([Parameter(Mandatory)][string]$Lab)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
if($env:GITHUB_ACTIONS -ne 'true'){throw 'Disposable GitHub runner only.'}
$root='C:\POSLabMgr'+$env:GITHUB_RUN_ID;$prefix=Split-Path -Leaf $root
$epoch=(git show -s --format=%ct $env:GITHUB_SHA).Trim()
$fixture=(Join-Path $PSScriptRoot 'pos-native-manager-publisher.php')
$source=(Get-Location).Path
$metadata=& php $fixture $source $Lab $env:GITHUB_SHA $epoch|ConvertFrom-Json
if($LASTEXITCODE -ne 0){throw 'Manager publisher fixture failed.'}
$delivery=Join-Path $Lab 'manager-fixtures';$dist=Join-Path $Lab 'distribution'
$prior=Join-Path $Lab 'prior-php-8.4.28';$oldRuntime=Join-Path $Lab 'runtime-prior-php'
[void][IO.Directory]::CreateDirectory($oldRuntime)
foreach($component in @('prerequisites')){Copy-Item -LiteralPath (Join-Path (Join-Path $Lab 'runtime') $component) -Destination (Join-Path $oldRuntime $component) -Recurse}
Copy-Item -LiteralPath $prior -Destination (Join-Path $oldRuntime 'php') -Recurse
$priorApache=Join-Path $Lab 'prior-apache-2.4.71'
& (Join-Path $PSScriptRoot 'pos-prior-apache-windows.ps1') -OutputDirectory $priorApache
Copy-Item -LiteralPath $priorApache -Destination (Join-Path $oldRuntime 'apache') -Recurse
# The original runtime package includes the reviewed vendor-source inventory.
Copy-Item -LiteralPath (Join-Path $Lab 'runtime\apache\vendor-notices\POS-runtime-sources.json') -Destination (Join-Path $oldRuntime 'apache\vendor-notices\POS-runtime-sources.json')
$priorMaria=Join-Path $Lab 'prior-mariadb-11.8.8'
& (Join-Path $PSScriptRoot 'pos-prior-mariadb-windows.ps1') -OutputDirectory $priorMaria
Copy-Item -LiteralPath $priorMaria -Destination (Join-Path $oldRuntime 'mariadb') -Recurse
$notice=Join-Path $oldRuntime 'apache\vendor-notices\POS-runtime-sources.json'
$meta=[IO.File]::ReadAllText($notice)|ConvertFrom-Json
foreach($entry in $meta){if($entry.name -ceq 'apache'){$entry.version='2.4.71 VS18 x64, prior lab only';$entry.url='https://www.apachelounge.com/download/VS18/binaries/httpd-2.4.71-261112-Win64-VS18.zip';$entry.sha='44961a929dff16b767b3adbcea55760a942a00239b2891dc55806be34029e1fc'}elseif($entry.name -ceq 'php'){$entry.version='8.4.28 VS17 x64 Thread Safe, prior lab only';$entry.url='https://downloads.php.net/~windows/releases/archives/php-8.4.28-Win32-vs17-x64.zip';$entry.sha='59ccaa095d0f0c3fbb9f7e2bfd86713ebac032d5783cc22bc8934e2285629999'}elseif($entry.name -ceq 'mariadb'){$entry.version='11.8.8 winx64, prior lab only';$entry.url='https://archive.mariadb.org/mariadb-11.8.8/winx64-packages/mariadb-11.8.8-winx64.zip';$entry.sha='20871a79964e1819ddaad9247b676b9d08c958c345e5e3d4748242b2b2965ff1';$entry.source='https://archive.mariadb.org/mariadb-11.8.8/';$entry.folder='mariadb-11.8.8-winx64'}}
[IO.File]::WriteAllText($notice,($meta|ConvertTo-Json -Depth 5),[Text.UTF8Encoding]::new($false))
$publisher=Join-Path $Lab 'lab-public.pem'
$oldPin=(& ./tools/deployment/windows/New-PosRuntimeManifest.ps1 -RuntimeBundle $oldRuntime|ConvertFrom-Json).sha256
$applicationPackage=(Get-ChildItem -LiteralPath (Join-Path $Lab 'packages') -Directory|Select-Object -First 1).FullName
$priorDist=Join-Path $Lab 'distribution-prior-php'
& ./tools/deployment/windows/New-PosOfflineInstaller.ps1 -RuntimeBundle $oldRuntime -RuntimeManifestSha256 $oldPin -PackageDirectory $applicationPackage -PublisherPublicKey $publisher -PublisherKeySha256 (Get-FileHash -LiteralPath $publisher).Hash -OutputDirectory $priorDist -LabOnly|Out-Null

$pass=ConvertTo-SecureString 'Fixture-Admin-Only-2026!' -AsPlainText -Force
Import-Module (Join-Path $priorDist 'PosInstallerWizard.psm1') -Force
$wizardArgs=@{ExpectedRuntimeManifestSha256=$oldPin;ExpectedPublisherKeySha256=(Get-FileHash (Join-Path $Lab 'lab-public.pem')).Hash;InstallRoot=$root;ServicePrefix=$prefix;HttpPort=18091;DatabasePort=13307;AdminPassword=$pass;ConfirmFreshInstall=$true;ConfirmLabUse=$true;TrustRootFile=(Join-Path $delivery 'root.json');ExpectedRootSha256=$metadata.root_sha256;TrustDomain='beta';ManagerPackageDirectory=(Join-Path $delivery 'manager-1');ConfirmInitializeManager=$true}
$wizardResult=Invoke-PosWizardInstall $priorDist $wizardArgs
if($wizardResult.state -cne 'ready_verified' -or -not $wizardResult.center -or $wizardResult.manager -cne '1.0.0'){throw 'Graphical setup backend did not verify the native manager and service readiness.'}
Write-Host 'PASS same graphical setup worker uses reviewed native engine and independently verifies live center readiness.'
$launcher=Join-Path $root 'bootstrap\windows\Invoke-PosMaintenance.ps1'
function Status{& $launcher -InstallRoot $root -Action Status|ConvertFrom-Json}
$state=Status
if($state.manager -cne '1.0.0' -or $state.application_sequence -ne 1){throw 'Initial independently trusted manager not committed.'}
Write-Host 'PASS fresh installer provisions independently pinned Beta manager 1.'
$statePath=Join-Path $root 'control\installed.json'
$hashPaths=@($statePath,(Join-Path $root 'config\app\.env'),(Join-Path $root 'config\apache\httpd.conf'),(Join-Path $root 'runtime\php\php.exe'),(Join-Path $root 'runtime\apache\bin\httpd.exe'),(Join-Path $root 'runtime\mariadb\bin\mariadbd.exe'),(Join-Path $root 'trust\release-public.pem'))
$before=@($hashPaths|ForEach-Object{(Get-FileHash -LiteralPath $_).Hash})
$svc=@(Get-CimInstance Win32_Service|Where-Object {$_.Name -in @("$prefix-Apache","$prefix-MariaDB")}|Sort-Object Name|Select-Object Name,ProcessId|ConvertTo-Json -Compress)
# Capture actual immutable application/runtime/LAN configuration, database
# logical contents and grants, schema, measured runtime, and owned service
# identities around the manager-only activation. No raw database data leaves
# the lab. The initial and target managers are disposable fixtures built from
# the same source; this is explicitly NOT prior-commercial-release evidence.
function Get-NativeManagerPreservationProof{
    $probe=Import-Module (Join-Path $root 'management\windows\PosRuntimeNative.psm1') -Force -PassThru
    & $probe {
        param($Root)
        $I=Get-PosMaintenanceInstall $Root
        Assert-PosRuntimeOwnedServices $I -Running
        $logical=Get-PosMariaLogicalProof $I
        $runtime=Get-PosWebRuntimeVersions $I
        $schema=Get-PosRuntimeSchema $I
        $static=@(Get-PosRuntimeStaticIdentity $I)
        if(-not $logical.logical.sha256 -or -not $logical.privileges.sha256 -or -not $schema -or $static.Count -lt 5){throw 'Manager preservation proof is incomplete.'}
        [pscustomobject]@{logical=$logical.logical.sha256;grants=$logical.privileges.sha256;runtime=$runtime;schema=$schema;static=($static -join ';');ready=(Test-PosRuntimeHttp $I)}
    } $root
}
$managerBefore=Get-NativeManagerPreservationProof
if(-not $managerBefore.ready -or $managerBefore.schema -ne [long]$metadata.schema){throw 'Manager base schema/HTTP proof differs.'}
$denied=$false;try{& $launcher -InstallRoot $root -Action Import -PackageDirectory (Join-Path $delivery 'app-2')|Out-Null}catch{$denied=$true};if(-not $denied){throw 'Manager 1 accepted application requiring 2.'}
Write-Host 'PASS application requiring manager 2 rejected by manager 1.'
$bad=Join-Path $delivery 'bad-manager';Copy-Item -LiteralPath (Join-Path $delivery 'manager-2') -Destination $bad -Recurse;[IO.File]::AppendAllText((Join-Path $bad 'release.zip'),'x')
$denied=$false;try{& $launcher -InstallRoot $root -Action ManagerUpdate -PackageDirectory $bad|Out-Null}catch{$denied=$true};if(-not $denied -or (Status).manager -cne '1.0.0'){throw 'Corrupt manager update accepted.'}
$php=Join-Path $root 'runtime\php\php.exe';$ini=Join-Path $root 'config\php\php.ini';$tool=Join-Path $root 'bootstrap\pos-manager.php'
& $php -c $ini $tool prepare $root (Join-Path $delivery 'manager-2') ([string]$metadata.schema)|Out-Null
if($LASTEXITCODE -ne 0){throw 'Preparation for interruption fixture failed.'}
& $launcher -InstallRoot $root -Action RecoverManager|Out-Null
if((Status).manager -cne '1.0.0'){throw 'Precommit interrupted manager pointer not retained.'}
Write-Host 'PASS interrupted manager preparation leaves committed version 1.'
& (Join-Path $PSScriptRoot 'pos-native-gateway.ps1') -Root $root -Lab $Lab -ManagerFirst
if((Status).manager -cne '2.0.0'){throw 'Manager 2 not committed.'}
$after=@($hashPaths|ForEach-Object{(Get-FileHash -LiteralPath $_).Hash})
$svcAfter=@(Get-CimInstance Win32_Service|Where-Object {$_.Name -in @("$prefix-Apache","$prefix-MariaDB")}|Sort-Object Name|Select-Object Name,ProcessId|ConvertTo-Json -Compress)
if(($before -join ',') -cne ($after -join ',') -or ($svc -join ',') -cne ($svcAfter -join ',')){throw 'Manager update changed app, database config, runtime or running service identity.'}
$managerAfter=Get-NativeManagerPreservationProof
if($managerAfter.logical -cne $managerBefore.logical -or $managerAfter.grants -cne $managerBefore.grants -or $managerAfter.schema -ne $managerBefore.schema -or $managerAfter.static -cne $managerBefore.static -or (ConvertTo-Json $managerAfter.runtime -Compress) -cne (ConvertTo-Json $managerBefore.runtime -Compress) -or -not $managerAfter.ready){throw 'Manager-only update disturbed application, runtime, logical DB/grants, LAN identity, or HTTP.'}
Write-Host 'PASS manager 1 to 2 independent update; actual schema, logical database/grants, measured runtime, LAN configuration, HTTP and service PIDs unchanged.'
# Exercise pending-runtime barrier on the actual installed fixed launcher;
# no service or financial change, marker is disposable test evidence only.
$runtimeMarker=Join-Path $root 'control\runtime-pending.json'
try{
    [IO.File]::WriteAllText($runtimeMarker,'{}',[Text.UTF8Encoding]::new($false))
    if(-not (Status).runtime_pending){throw 'Fixed status does not recognize runtime pending.'}
    $pendingCenter=& $launcher -InstallRoot $root -Action CenterStatus|ConvertFrom-Json
    if(-not $pendingCenter.pending){throw 'Maintenance center does not recognize runtime pending.'}
    foreach($action in @('Check','Download','Import','Apply','Backup','ManagerUpdate','Recover','ResumeLan')){
        $denied=$false
        try{& $launcher -InstallRoot $root -Action $action|Out-Null}catch{$denied=$_.Exception.Message -like '*Runtime maintenance pending*'}
        if(-not $denied){throw "Runtime pending did not deny other maintenance action: $action"}
    }
    Write-Host 'PASS actual runtime pending barrier blocks eight other maintenance actions; read-only status retained.'
}finally{if(Test-Path -LiteralPath $runtimeMarker){Remove-Item -LiteralPath $runtimeMarker -Force}}
$center= & $launcher -InstallRoot $root -Action CenterStatus|ConvertFrom-Json
if($center.state -cne 'center_status' -or $center.manager -cne '2.0.0' -or $center.application_sequence -ne 1 -or -not $center.http_ready -or $center.pending -or $center.open_shifts -ne 0 -or -not $center.runtime.php){throw 'Maintenance center read-only status mismatch.'}
$centerRecord=[IO.File]::ReadAllText((Join-Path $root 'control\center-shortcut.json'),[Text.Encoding]::UTF8)|ConvertFrom-Json
$centerLink=Join-Path ([Environment]::GetFolderPath([Environment+SpecialFolder]::CommonDesktopDirectory)) $centerRecord.name
if((Get-FileHash -LiteralPath $centerLink -Algorithm SHA256).Hash -ine $centerRecord.sha256){throw 'Desktop maintenance shortcut missing or changed.'}
# Verify the exact final link bytes under an ASCII inspection path: legacy WScript
# automation may fail to reopen an Arabic filename, though Explorer supports Unicode.
# This does not rewrite the desktop link or alter the bytes being inspected.
$inspectLink=Join-Path $Lab ('center-inspect-'+[Guid]::NewGuid().ToString('N')+'.lnk')
[IO.File]::Copy($centerLink,$inspectLink)
$shortcutShell=$null;$shortcutObject=$null
$expectedTarget=Join-Path $env:SystemRoot 'System32\WindowsPowerShell\v1.0\powershell.exe'
$actualRoot=(Resolve-Path -LiteralPath $root).ProviderPath
$actualLauncher=Join-Path $actualRoot 'bootstrap\windows\Invoke-PosMaintenance.ps1'
$expectedArguments="-NoProfile -STA -WindowStyle Hidden -ExecutionPolicy RemoteSigned -File $actualLauncher -InstallRoot $actualRoot -Action Center"
$header=[IO.File]::ReadAllBytes($centerLink)
try{
    if((Get-FileHash -LiteralPath $inspectLink).Hash -cne (Get-FileHash -LiteralPath $centerLink).Hash){throw 'Shortcut inspection copy differs.'}
    $shortcutShell=New-Object -ComObject WScript.Shell;$shortcutObject=$shortcutShell.CreateShortcut($inspectLink)
    if($shortcutObject.TargetPath -ine $expectedTarget -or $shortcutObject.Arguments -cne $expectedArguments){
        Write-Host "CENTER shortcut target='$($shortcutObject.TargetPath)' args='$($shortcutObject.Arguments)' expected='$expectedArguments'"
        throw 'Shortcut fixed launcher target/arguments differ after saving.'
    }
    if($header.Length -lt 76 -or [BitConverter]::ToUInt32($header,0) -ne 76 -or ([BitConverter]::ToUInt32($header,20) -band 0x2000) -eq 0){throw 'Shortcut lacks native Windows RunAsUser elevation flag.'}
}finally{
    if($shortcutObject){[void][Runtime.InteropServices.Marshal]::ReleaseComObject($shortcutObject)}
    if($shortcutShell){[void][Runtime.InteropServices.Marshal]::ReleaseComObject($shortcutShell)}
    Remove-Item -LiteralPath $inspectLink -Force
}
Write-Host 'PASS Arabic shortcut filename, ownership digest, exact persisted target/arguments and native RunAsUser flag.'
foreach($rule in (Get-Acl -LiteralPath $launcher).GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier])){
    if($rule.AccessControlType -eq 'Allow' -and $rule.IdentityReference.Value -notin @('S-1-5-18','S-1-5-32-544')){throw 'Fixed launcher accessible outside Windows administrative boundary.'}
}
& (Join-Path $PSScriptRoot 'pos-native-cashier-boundary.ps1') -Root $root -Launcher $launcher
$layout=& $launcher -InstallRoot $root -Action Center -CenterLayoutProbe
if(@($layout.layout).Count -ne 6 -or -not $layout.unverified_apply_denied -or -not $layout.open_shift_blocked -or -not $layout.busy_apply_blocked -or -not $layout.background_status -or -not $layout.offline_check -or -not $layout.busy_close_blocked){throw 'Maintenance center layout coverage missing.'}
Write-Host 'PASS maintenance shortcut UAC, read-only live status and six RTL simulated layouts.'
[IO.File]::WriteAllText((Join-Path $Lab 'pos54-evidence.json'),(@{shortcut_uac=$true;protected_launcher_acl=$true;standard_cashier_denied=$true;read_only_status=$true;layout=$layout.layout;unverified_apply_denied=$layout.unverified_apply_denied;open_shift_blocked=$layout.open_shift_blocked;busy_apply_blocked=$layout.busy_apply_blocked;background_status=$layout.background_status;offline_check=$layout.offline_check;busy_close_blocked=$layout.busy_close_blocked}|ConvertTo-Json -Depth 5),[Text.UTF8Encoding]::new($false))

$managerReplay=$false
try{& $launcher -InstallRoot $root -Action ManagerUpdate -PackageDirectory (Join-Path $delivery 'manager-2')|Out-Null}catch{$managerReplay=$true}
if(-not $managerReplay -or (Status).manager -cne '2.0.0'){throw 'Committed manager candidate replay accepted.'}
Write-Host 'MANAGER: rejecting replay of old version.'
$denied=$false;try{& $launcher -InstallRoot $root -Action ManagerUpdate -PackageDirectory (Join-Path $delivery 'manager-1')|Out-Null}catch{$denied=$true};if(-not $denied){throw 'Old manager replay accepted.'}
Write-Host 'MANAGER: verifying independent offline application import.'
$import=& $launcher -InstallRoot $root -Action Import -PackageDirectory (Join-Path $delivery 'app-2')|ConvertFrom-Json
if($import.state -cne 'verified_import' -or $import.active){throw 'Manager 2 offline application import failed.'}
Write-Host 'PASS manager 2 offline application import verified without activation.'
$download=& (Join-Path $PSScriptRoot 'pos-native-gateway.ps1') -Root $root -Lab $Lab
if((Invoke-WebRequest -Uri 'http://127.0.0.1:18091/login' -UseBasicParsing -TimeoutSec 10).StatusCode -ne 200){throw 'POS stopped after gateway shutdown.'}
& $launcher -InstallRoot $root -Action Apply -PackageDirectory $download -ConfirmMaintenance|Out-Null
$state=Status
if($state.application_sequence -ne 2 -or $state.manager -cne '2.0.0'){throw 'Application requiring new manager not committed.'}
Write-Host 'PASS same fixed launcher imported and applied downloaded application requiring manager 2.'
& $launcher -InstallRoot $root -Action Backup -ConfirmMaintenance|Out-Null
$backup=Get-Content -LiteralPath (Join-Path $root 'control\last-backup.json') -Raw|ConvertFrom-Json
if(-not $backup.integrity_verified){throw 'Manager backup did not verify.'}
& $launcher -InstallRoot $root -Action ScheduleBackup -ConfirmOfflineRecoveryKey -ConfirmMaintenanceWindow -DailyTime '03:00'|Out-Null
$taskName="$prefix-Apache-FullBackup";$task=Get-ScheduledTask -TaskName $taskName
# Existing R7 launcher passes an explicit, strictly parsed schedule spec via DailyTime.
$weekly=& $launcher -InstallRoot $root -Action ScheduleBackup -ConfirmOfflineRecoveryKey -ConfirmMaintenanceWindow -DailyTime 'weekly:04:15:Monday'|ConvertFrom-Json
if(-not $weekly.enabled -or $weekly.mode -cne 'weekly' -or $weekly.time -cne '04:15' -or ($weekly.days -join ',') -cne 'Monday'){throw 'Weekly schedule readback differs.'}
$custom=& $launcher -InstallRoot $root -Action ScheduleBackup -ConfirmOfflineRecoveryKey -ConfirmMaintenanceWindow -DailyTime 'custom:05:25:Sunday,Wednesday,Friday'|ConvertFrom-Json
if(-not $custom.enabled -or $custom.mode -cne 'custom' -or $custom.time -cne '05:25' -or ($custom.days -join ',') -cne 'Sunday,Wednesday,Friday'){throw 'Custom schedule readback differs.'}
$paused=& $launcher -InstallRoot $root -Action ScheduleBackup -ConfirmMaintenanceWindow -DailyTime 'disable'|ConvertFrom-Json
if($paused.enabled -or -not $paused.configured -or $paused.next_run_utc){throw 'Disable did not preserve the existing schedule safely.'}
$daily=& $launcher -InstallRoot $root -Action ScheduleBackup -ConfirmOfflineRecoveryKey -ConfirmMaintenanceWindow -DailyTime 'daily:03:00'|ConvertFrom-Json
if(-not $daily.enabled -or $daily.mode -cne 'daily' -or $daily.time -cne '03:00' -or -not $daily.next_run_utc){throw 'Daily schedule restore readback differs.'}
$task=Get-ScheduledTask -TaskName $taskName -TaskPath '\'
Write-Host 'PASS actual native weekly/custom/disabled/daily schedule via unchanged R7 launcher.'

if($task.Actions.Arguments -notlike "*$launcher*"){throw 'Scheduled task does not use fixed bootstrap.'}
$started=[DateTime]::Now.AddSeconds(-2)
Start-ScheduledTask -TaskName $taskName
$ok=$false;$confirmed='';$lastState='unknown';$lastResult=-1
for($n=0;$n -lt 90;$n++){
    Start-Sleep -Seconds 2
    $firstState=(Get-ScheduledTask -TaskName $taskName).State
    $info=Get-ScheduledTaskInfo -TaskName $taskName
    $lastState=(Get-ScheduledTask -TaskName $taskName).State;$lastResult=$info.LastTaskResult
    if($firstState -ne 'Ready' -or $lastState -ne 'Ready' -or $info.LastRunTime -lt $started -or $lastResult -ne 0){$confirmed='';continue}
    try{$latest=Get-Content -LiteralPath (Join-Path $root 'control\last-backup.json') -Raw|ConvertFrom-Json}catch{$confirmed='';continue}
    if($latest.sha256 -eq $backup.sha256 -or -not $latest.integrity_verified){$confirmed='';continue}
    if($confirmed -cne $latest.sha256){$confirmed=$latest.sha256;continue}
    if((Get-FileHash -LiteralPath $latest.backup).Hash -ine $latest.sha256){throw 'Fixed launcher scheduled backup checksum differs.'}
    $ok=$true;break
}
if(-not $ok){throw "Fixed launcher scheduled backup failed (state $lastState, result $lastResult)."}
Write-Host 'PASS future scheduled backup follows committed manager through stable launcher.'
# Isolated application/database probe against the actual installed manager.
# The target PHP is isolated and not activated.
$native=Import-Module (Join-Path $root 'management\windows\PosRuntimeNative.psm1') -Force -PassThru
Import-Module (Join-Path $root 'management\windows\PosMaintenanceNative.psm1') -Force
$installation=Get-PosMaintenanceInstall $root
$tx=[guid]::NewGuid().ToString('N');$work=Join-Path $root ('control\runtime-work-'+$tx)
[void][IO.Directory]::CreateDirectory((Join-Path $work 'native-candidates'))
$prior=Join-Path (Join-Path $Lab 'runtime') 'php'
if(-not(Test-Path -LiteralPath (Join-Path $prior 'php.exe'))){throw 'Actual target PHP fixture missing.'}
& $native {param($src,$dst) Copy-PosRuntimeTree $src $dst} $prior (Join-Path $work 'native-candidates\php')
$estimate=Get-PosRuntimeFreeSpaceEstimate $installation 100MB 40MB
if($estimate.required_bytes -lt 2GB -or $estimate.download_bytes -ne 40MB -or $estimate.available_bytes -le 0){throw 'Runtime capacity preflight not measured.'}
$liveBefore=Get-PosRuntimeFinancialFingerprint $installation $installation.state.database
$svcBefore=(Get-CimInstance Win32_Service -Filter "Name='$prefix-Apache'").ProcessId
try{
    $probe=Invoke-PosRuntimeCandidateApplicationProbe $installation (Join-Path $root 'management') $tx @('php')
    if(-not $probe.isolated -or -not $probe.http_ready -or -not $probe.candidate_database_verified -or $probe.tables -ne $liveBefore.tables -or $probe.triggers -ne $liveBefore.triggers){throw 'Actual isolated candidate POS/database probe failed.'}
    $liveAfter=Get-PosRuntimeFinancialFingerprint $installation $installation.state.database
    if($liveAfter.sha256 -cne $liveBefore.sha256 -or (Get-CimInstance Win32_Service -Filter "Name='$prefix-Apache'").ProcessId -ne $svcBefore){throw 'Probe changed live financial tables or Apache service.'}
    $suffix=$tx.Substring(0,12)
    if((Invoke-PosSql $installation "SELECT (SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='pos_candidate_$suffix')+(SELECT COUNT(*) FROM mysql.user WHERE User IN ('pos_mig_$suffix','pos_run_$suffix'));") -ne '0' -or (Test-Path -LiteralPath (Join-Path $work 'application-probe'))){throw 'Disposable DB users or plaintext probe scratch retained.'}
    Write-Host "PASS actual isolated copied POS with restored database: $($probe.tables) business tables, $($probe.triggers) triggers, target PHP tested without live service interruption; clone cleaned."
}finally{if(Test-Path -LiteralPath $work){Remove-Item -LiteralPath $work -Recurse -Force}}

# Actual signed, independent PHP 8.4.28 -> 8.4.29 upgrade, same URLs,
# application generation, DB and Apache service identities. A test-only
# one-shot delayed failure is injected through module scope (not product flags).
$offlineRuntime=Join-Path $delivery 'php-runtime-2'
$importRuntime=& $launcher -InstallRoot $root -Action Import -PackageDirectory $offlineRuntime|ConvertFrom-Json
if($importRuntime.state -cne 'verified_import' -or $importRuntime.package_type -cne 'runtime' -or $importRuntime.active){throw 'Offline runtime import failed.'}
$packageDigest=(Get-FileHash -LiteralPath (Join-Path $offlineRuntime 'package.json') -Algorithm SHA256).Hash.ToLowerInvariant()
$catalogDigest=(Get-FileHash -LiteralPath (Join-Path $offlineRuntime 'catalog.json') -Algorithm SHA256).Hash.ToLowerInvariant()
$runtimeDelivery=Join-Path $root ('control\gateway-cache\delivery-'+$packageDigest+'-'+$catalogDigest)
if((Get-FileHash -LiteralPath (Join-Path $runtimeDelivery 'release.zip')).Hash -cne (Get-FileHash -LiteralPath (Join-Path $importRuntime.delivery 'release.zip')).Hash){throw 'Verified online and offline runtime bytes differ.'}
Write-Host 'PASS offline runtime import and online verified runtime delivery match; activation uses downloaded bytes.'

$preview=& $launcher -InstallRoot $root -Action RuntimePreview -PackageDirectory $runtimeDelivery|ConvertFrom-Json
if($preview.state -cne 'runtime_offer' -or $preview.components.php.from -cne '8.4.28' -or $preview.components.php.to -cne '8.4.29' -or -not $preview.space.sufficient -or $preview.expanded_bytes -le $preview.archive_bytes){throw 'Signed actual runtime preview/space plan differs.'}
$descriptorPath=Join-Path $root 'control\update-trust.json'
$oldDescriptor=(Get-FileHash -LiteralPath $descriptorPath).Hash
$oldPhp=(Get-FileHash -LiteralPath (Join-Path $root 'runtime\php\php.exe')).Hash
$env:POS55_FIXTURE_ROOT=$root
& python (Join-Path $PSScriptRoot 'pos-native-runtime-sale.py') before
if($LASTEXITCODE -ne 0){throw 'Actual pre-runtime sale fixture failed.'}
$beforeRuntime=Get-PosRuntimeFinancialFingerprint $installation $installation.state.database
$appHash=(Get-FileHash -LiteralPath (Join-Path $root 'control\installed.json')).Hash
$failed=$false
try{
    & $native {
        param($I,$manager,$delivery)
        # Scoped override of the HTTP health function calls the genuine
        # function except for the first locked health check after native swap.
        $original=(Get-Command Test-PosRuntimeHttp -CommandType Function).ScriptBlock
        $script:labFaultOnce=$true
        function script:Test-PosRuntimeHttp([object]$I,[switch]$Locked){
            if($Locked -and $script:labFaultOnce -and (Get-PosWebRuntimeVersions $I).php -ceq '8.4.29'){
                $script:labFaultOnce=$false
                throw 'Disposable induced post-swap precommit health failure.'
            }
            & $script:labOriginalHttp $I -Locked:$Locked
        }
        $script:labOriginalHttp=$original
        try{Invoke-PosWebRuntimeUpdate $I $manager $delivery}finally{Set-Item Function:script:Test-PosRuntimeHttp $original;Remove-Variable labFaultOnce,labOriginalHttp -Scope Script -ErrorAction SilentlyContinue}
    } $installation (Join-Path $root 'management') $runtimeDelivery|Out-Null
}catch{
    $reason=$_.Exception.Message
    $failed=$reason -like '*safely reverted*' -and $reason -like '*Disposable induced post-swap precommit health failure*'
    $safe=($reason -replace '(?i)[a-f0-9]{32,}','[redacted]' -replace '(?i)(password|secret|token|authorization|cookie|key)\s*[=:]\s*\S+','$1=[redacted]') -replace '([\x22\x27]).*?\1','[quoted]'
    Write-Host "Runtime fault result: $safe"
}
$pending=Test-Path -LiteralPath (Join-Path $root 'control\runtime-pending.json')
$oldPointerMatches=(Get-FileHash -LiteralPath $descriptorPath).Hash -ceq $oldDescriptor
$oldBinaryMatches=(Test-Path -LiteralPath (Join-Path $root 'runtime\php\php.exe')) -and (Get-FileHash -LiteralPath (Join-Path $root 'runtime\php\php.exe')).Hash -ceq $oldPhp
$oldFinanceMatches=$false
try{$oldFinanceMatches=(Get-PosRuntimeFinancialFingerprint $installation $installation.state.database).sha256 -ceq $beforeRuntime.sha256}catch{Write-Host 'Runtime recovery financial proof unavailable.'}
$serviceStatus=(Get-Service -Name "$prefix-Apache").Status
$gate=Test-Path -LiteralPath $installation.gate
Write-Host "Runtime rollback checks: injected_fault_reverted=$failed pending=$pending pointer_exact=$oldPointerMatches binary_exact=$oldBinaryMatches finance_exact=$oldFinanceMatches apache=$serviceStatus gate=$gate"
if(-not $failed -or $pending -or -not $oldPointerMatches -or -not $oldBinaryMatches -or -not $oldFinanceMatches -or $gate -or $serviceStatus -ne 'Running'){
    # Test failure diagnostics only: report explicitly fixed error prefixes,
    # never dump SQL, command arguments, paths containing credentials or rows.
    if(Test-Path -LiteralPath $installation.log){
        Get-Content -LiteralPath $installation.log | Where-Object {$_ -match 'runtime failure phase=|runtime automatic recovery failure|^POS runtime (transaction|package) rejected:|^POS backup rejected:|^POS full backup rejected:|^PHP (Fatal error|Warning):|php\.exe exit=[1-9]'} | Select-Object -Last 30 | ForEach-Object {
            $safe=($_ -replace '(?i)[a-f0-9]{32,}','[redacted]' -replace '(?i)(password|secret|token|authorization|cookie|key)\s*[=:]\s*\S+','$1=[redacted]') -replace '([\x22\x27]).*?\1','[quoted]'
            Write-Host "Runtime diagnostic: $safe"
        }
    }
}

foreach($journal in Get-ChildItem -LiteralPath (Join-Path $root 'control') -Directory -Filter 'runtime-work-*'){
    $phases=@(Get-ChildItem -LiteralPath $journal.FullName -File|Where-Object{$_.Name -cmatch '^[0-9]{6}\.json$'}|Sort-Object Name|ForEach-Object{([IO.File]::ReadAllText($_.FullName)|ConvertFrom-Json).state})
    if($phases.Count){Write-Host ('Runtime transaction phases: '+($phases -join ' -> '))}
}
if(-not $failed -or $pending -or -not $oldPointerMatches -or -not $oldBinaryMatches -or -not $oldFinanceMatches -or $gate -or $serviceStatus -ne 'Running'){throw 'Actual post-swap precommit runtime fault did not recover exact prior binary, pointer and finance.'}
Write-Host 'PASS actual PHP post-swap precommit failure restored prior PHP 8.4.28, pointer and protected business tables.'
$result=& $launcher -InstallRoot $root -Action RuntimeApply -PackageDirectory $runtimeDelivery -ConfirmMaintenance|ConvertFrom-Json
if($result.state -cne 'committed' -or -not $result.traffic_ready -or (Test-Path -LiteralPath (Join-Path $root 'control\runtime-pending.json'))){throw 'Actual PHP runtime update did not commit and reopen.'}
$d=[IO.File]::ReadAllText($descriptorPath)|ConvertFrom-Json
if($d.runtime_versions.php -cne '8.4.29' -or $d.runtime_sequence -ne 2 -or $d.manager_version -cne '2.0.0' -or (Get-FileHash -LiteralPath (Join-Path $root 'control\installed.json')).Hash -cne $appHash -or (Get-PosRuntimeFinancialFingerprint $installation $installation.state.database).sha256 -cne $beforeRuntime.sha256 -or (Get-FileHash -LiteralPath (Join-Path $root 'runtime\php\php.exe')).Hash -ceq $oldPhp){throw 'Native runtime commit changed application/database or missed binary swap.'}
$updatedStatus=& $launcher -InstallRoot $root -Action CenterStatus|ConvertFrom-Json
if(-not $updatedStatus.http_ready -or $updatedStatus.runtime.php -cne '8.4.29' -or $updatedStatus.application_sequence -ne 2){throw 'Updated fixed launcher and POS HTTP not healthy.'}
$denied=$false;try{& $launcher -InstallRoot $root -Action RuntimeApply -PackageDirectory $runtimeDelivery -ConfirmMaintenance|Out-Null}catch{$denied=$true};if(-not $denied){throw 'Committed runtime replay accepted.'}
Write-Host 'PASS actual signed PHP 8.4.28 to 8.4.29 runtime-only upgrade, original URL/app/financial state preserved, replay denied.'
& python (Join-Path $PSScriptRoot 'pos-native-runtime-sale.py') after
if($LASTEXITCODE -ne 0){throw 'Actual post-runtime sale fixture failed.'}
$apacheDelivery=Join-Path $delivery 'apache-runtime-3'
$apacheOffer=& $launcher -InstallRoot $root -Action RuntimePreview -PackageDirectory $apacheDelivery|ConvertFrom-Json
if($apacheOffer.components.apache.from -cne '2.4.71' -or $apacheOffer.components.apache.to -cne '2.4.72' -or -not $apacheOffer.space.sufficient){throw 'Apache signed independent preview differs.'}
$apacheBefore=Get-PosRuntimeFinancialFingerprint $installation $installation.state.database
$apacheDescriptor=(Get-FileHash -LiteralPath $descriptorPath).Hash
$apacheBinary=(Get-FileHash -LiteralPath $installation.httpd).Hash
$apacheFailed=$false
try{
    & $native {
        param($I,$manager,$delivery)
        $original=(Get-Command Test-PosRuntimeHttp -CommandType Function).ScriptBlock
        $script:labApacheFaultOnce=$true;$script:labApacheOriginal=$original
        function script:Test-PosRuntimeHttp([object]$I,[switch]$Locked){
            if($Locked -and $script:labApacheFaultOnce -and (Get-PosWebRuntimeVersions $I).apache -ceq '2.4.72'){$script:labApacheFaultOnce=$false;throw 'Disposable post-swap Apache health failure.'}
            & $script:labApacheOriginal $I -Locked:$Locked
        }
        try{Invoke-PosWebRuntimeUpdate $I $manager $delivery}finally{Set-Item Function:script:Test-PosRuntimeHttp $original;Remove-Variable labApacheFaultOnce,labApacheOriginal -Scope Script -ErrorAction SilentlyContinue}
    } $installation (Join-Path $root 'management') $apacheDelivery|Out-Null
}catch{
    $apacheFailed=$_.Exception.Message -like '*safely reverted: Disposable post-swap Apache health failure.*'
    if(-not $apacheFailed){
        $safe=($_.Exception.Message -replace '(?i)[a-f0-9]{32,}','[redacted]' -replace '(?i)(password|secret|token|authorization|cookie|key)\s*[=:]\s*\S+','$1=[redacted]') -replace '([\x22\x27]).*?\1','[quoted]'
        Write-Host "Apache fault diagnostic: $safe"
    }
}
$apacheGate=Test-Path -LiteralPath $installation.gate
$apacheService=(Get-Service -Name $installation.state.apache_service).Status
Write-Host "Apache rollback checkpoint: injected=$apacheFailed gate=$apacheGate service=$apacheService"
if(-not $apacheFailed -or $apacheGate -or $apacheService -ne 'Running'){throw 'Actual disposable Apache post-swap fault was not recovered and verified.'}
if(-not $apacheFailed -or (Test-Path -LiteralPath (Join-Path $root 'control\runtime-pending.json')) -or (Get-FileHash -LiteralPath $descriptorPath).Hash -cne $apacheDescriptor -or (Get-FileHash -LiteralPath $installation.httpd).Hash -cne $apacheBinary -or (Get-PosRuntimeFinancialFingerprint $installation $installation.state.database).sha256 -cne $apacheBefore.sha256){throw 'Apache precommit rollback did not preserve original binary and financial data.'}
$apacheResult=& $launcher -InstallRoot $root -Action RuntimeApply -PackageDirectory $apacheDelivery -ConfirmMaintenance|ConvertFrom-Json
$apacheD=[IO.File]::ReadAllText($descriptorPath)|ConvertFrom-Json
if($apacheResult.state -cne 'committed' -or -not $apacheResult.traffic_ready -or $apacheD.runtime_sequence -ne 3 -or $apacheD.runtime_versions.apache -cne '2.4.72' -or $apacheD.runtime_versions.php -cne '8.4.29' -or (Get-PosRuntimeFinancialFingerprint $installation $installation.state.database).sha256 -cne $apacheBefore.sha256){throw 'Actual independent Apache runtime upgrade failed.'}
$denied=$false;try{& $launcher -InstallRoot $root -Action RuntimeApply -PackageDirectory $apacheDelivery -ConfirmMaintenance|Out-Null}catch{$denied=$true};if(-not $denied){throw 'Committed Apache runtime replay accepted.'}
& python (Join-Path $PSScriptRoot 'pos-native-runtime-sale.py') apache-after
if($LASTEXITCODE -ne 0){throw 'Actual post-Apache cash sale failed.'}
Write-Host 'PASS actual Apache 2.4.71 to 2.4.72 independent signed runtime upgrade, precommit rollback and real cash sale.'
[IO.File]::WriteAllText((Join-Path $Lab 'pos55-apache-runtime-evidence.json'),([ordered]@{component='apache';original='2.4.71';committed='2.4.72';runtime_sequence=3;actual_vendor_upgrade=$true;precommit_rollback=$true;finance=$true;cash_sales=3;cash_total=600;stock=2;commercial=$false}|ConvertTo-Json),[Text.UTF8Encoding]::new($false))
$mariaDelivery=Join-Path $delivery 'maria-runtime-4'
$mariaPreview=& $launcher -InstallRoot $root -Action RuntimePreview -PackageDirectory $mariaDelivery|ConvertFrom-Json
if($mariaPreview.state -cne 'runtime_offer' -or $mariaPreview.components.mariadb.from -cne '11.8.8' -or $mariaPreview.components.mariadb.to -cne '11.8.9' -or -not $mariaPreview.space.sufficient){throw 'Signed engine preview differs.'}
# Exercise root-client logical proof on the dedicated fixture only.
$env:POS_LOGICAL_DB_FIXTURE='yes'
& php (Join-Path $PSScriptRoot 'pos-db-logical-fingerprint.php') $installation.client $installation.root_client
if($LASTEXITCODE -ne 0){throw 'Native logical fingerprint fixture failed.'}
Remove-Item Env:POS_LOGICAL_DB_FIXTURE
$engineBefore=& $native {param($I) Get-PosMariaLogicalProof $I} $installation
$engineDescriptor=(Get-FileHash -LiteralPath $descriptorPath).Hash
$engineBinary=(Get-FileHash -LiteralPath (Join-Path $root 'runtime\mariadb\bin\mariadbd.exe')).Hash
$engineFailed=$false
try{
    & $native {
        param($I,$manager,$delivery)
        $original=(Get-Command Test-PosRuntimeHttp -CommandType Function).ScriptBlock
        $script:labEngineFaultOnce=$true;$script:labEngineOriginalHttp=$original
        function script:Test-PosRuntimeHttp([object]$I,[switch]$Locked){
            if($Locked -and $script:labEngineFaultOnce -and (Get-PosWebRuntimeVersions $I).mariadb -ceq '11.8.9'){
                $script:labEngineFaultOnce=$false;throw 'Disposable engine post-start precommit health failure.'
            }
            & $script:labEngineOriginalHttp $I -Locked:$Locked
        }
        try{Invoke-PosWebRuntimeUpdate $I $manager $delivery}finally{Set-Item Function:script:Test-PosRuntimeHttp $original;Remove-Variable labEngineFaultOnce,labEngineOriginalHttp -Scope Script -ErrorAction SilentlyContinue}
    } $installation (Join-Path $root 'management') $mariaDelivery|Out-Null
}catch{
    $engineFailed=$_.Exception.Message -like '*safely reverted: Disposable engine post-start precommit health failure.*'
    if(-not $engineFailed){
        $safe=($_.Exception.Message -replace '(?i)[a-f0-9]{32,}','[redacted]' -replace '(?i)(password|secret|token|authorization|cookie|key)\s*[=:]\s*\S+','$1=[redacted]') -replace '([\x22\x27]).*?\1','[quoted]'
        Write-Host "Engine fault diagnostic: $safe"
        if(Test-Path -LiteralPath $installation.log){
            Get-Content -LiteralPath $installation.log | Where-Object {$_ -match 'runtime failure phase=|runtime automatic recovery failure|Engine update safely reverted:|^POS runtime (transaction|package) rejected:|^php\.exe exit=[1-9]'} | Select-Object -Last 20 | ForEach-Object {
                Write-Host ('Engine log: '+(($_ -replace '(?i)[a-f0-9]{32,}','[redacted]' -replace '(?i)(password|secret|token|authorization|cookie|key)\s*[=:]\s*\S+','$1=[redacted]') -replace '([\x22\x27]).*?\1','[quoted]'))
            }
        }
    }
}
$engineGate=Test-Path -LiteralPath $installation.gate
$engineServices=@(Get-Service $installation.state.apache_service,$installation.state.mariadb_service|Where-Object{$_.Status -eq 'Running'}).Count
Write-Host "Engine rollback checkpoint: injected=$engineFailed gate=$engineGate runningServices=$engineServices"
if(-not $engineFailed -or $engineGate -or $engineServices -ne 2){throw 'Actual disposable post-start engine fault was not recovered and verified.'}
$engineRecovered=& $native {param($I) Get-PosMariaLogicalProof $I} $installation
if(-not $engineFailed -or (Test-Path -LiteralPath (Join-Path $root 'control\runtime-pending.json')) -or (Get-FileHash -LiteralPath $descriptorPath).Hash -cne $engineDescriptor -or (Get-FileHash -LiteralPath (Join-Path $root 'runtime\mariadb\bin\mariadbd.exe')).Hash -cne $engineBinary -or $engineRecovered.logical.sha256 -cne $engineBefore.logical.sha256 -or $engineRecovered.privileges.sha256 -cne $engineBefore.privileges.sha256){throw 'Engine post-start precommit rollback did not restore exact original data/grants/version.'}
Write-Host 'PASS actual MariaDB post-start precommit failure restored MariaDB 11.8.8 and verified logical data/schema/grants.'
$engineResult=& $launcher -InstallRoot $root -Action RuntimeApply -PackageDirectory $mariaDelivery -ConfirmMaintenance|ConvertFrom-Json
if($engineResult.state -cne 'committed' -or -not $engineResult.traffic_ready -or (Test-Path -LiteralPath (Join-Path $root 'control\runtime-pending.json'))){throw 'Actual MariaDB engine update did not commit and reopen.'}
$engineD=[IO.File]::ReadAllText($descriptorPath)|ConvertFrom-Json
$engineAfter=& $native {param($I) Get-PosMariaLogicalProof $I} $installation
if($engineD.runtime_sequence -ne 4 -or $engineD.runtime_versions.mariadb -cne '11.8.9' -or $engineD.runtime_versions.php -cne '8.4.29' -or $engineAfter.logical.sha256 -cne $engineBefore.logical.sha256 -or $engineAfter.privileges.sha256 -cne $engineBefore.privileges.sha256 -or (Get-FileHash -LiteralPath (Join-Path $root 'control\installed.json')).Hash -cne $appHash){throw 'Actual engine runtime update changed logical data, grants or app generation.'}
$denied=$false;try{& $launcher -InstallRoot $root -Action RuntimeApply -PackageDirectory $mariaDelivery -ConfirmMaintenance|Out-Null}catch{$denied=$true};if(-not $denied){throw 'Committed MariaDB engine replay accepted.'}
& python (Join-Path $PSScriptRoot 'pos-native-runtime-sale.py') engine-after
if($LASTEXITCODE -ne 0){throw 'Actual post-engine cash sale failed.'}
Remove-Item Env:POS55_FIXTURE_ROOT
[IO.File]::WriteAllText((Join-Path $Lab 'pos55-maria-runtime-evidence.json'),([ordered]@{component='mariadb';original='11.8.8';committed='11.8.9';runtime_sequence=4;actual_vendor_upgrade=$true;precommit_rollback=$true;logical_db_grants=$true;business_tables=$engineBefore.logical.tables;triggers=$engineBefore.logical.triggers;cash_sales=4;cash_total=800;stock=1;commercial=$false}|ConvertTo-Json),[Text.UTF8Encoding]::new($false))

[IO.File]::WriteAllText((Join-Path $Lab 'pos55-web-runtime-evidence.json'),([ordered]@{component='php';original='8.4.28';committed='8.4.29';runtime_sequence=2;application_sequence=2;actual_signed_runtime_only=$true;disk_preview=$true;isolated_application_db=$true;native_precommit_rollback=$true;business_tables=$beforeRuntime.tables;triggers=$beforeRuntime.triggers;original_url_unchanged=$true;replay_denied=$true;pre_and_post_sales=2;cash_total=400;remaining_stock=3;commercial=$false}|ConvertTo-Json),[Text.UTF8Encoding]::new($false))


# Actual compatible VC prerequisite must skip execution while the original
# POS services and financial state remain untouched. Restart state machine is
# exercised independently by the foundation; no claim of an OS downgrade.
$vcBefore=& $native {param($I) Get-PosMariaLogicalProof $I} $installation
$pids=@(Get-CimInstance Win32_Service|Where-Object{$_.Name -in @("$prefix-Apache","$prefix-MariaDB")}|Sort-Object Name|ForEach-Object{$_.ProcessId})
& (Join-Path $PSScriptRoot 'pos-native-vc-skip.ps1') -Lab $Lab
$vcDelivery=Join-Path $delivery 'vc-runtime-5'
$vcActualBefore=& $native {param($I) (Get-PosWebRuntimeVersions $I).vc} $installation
& php (Join-Path $PSScriptRoot 'pos-native-vc-recorded-drift.php') $root
if($LASTEXITCODE -ne 0){throw 'Disposable recorded VC drift fixture failed.'}
$vcRecordedHash=(Get-FileHash -LiteralPath $descriptorPath).Hash
$vcOffer=& $launcher -InstallRoot $root -Action RuntimePreview -PackageDirectory $vcDelivery|ConvertFrom-Json
if($vcOffer.state -cne 'runtime_offer' -or $vcOffer.components.vc.from -cne '14.51.0.0' -or $vcOffer.components.vc.to -cne '14.52.37025.0' -or -not $vcOffer.space.sufficient -or (Get-FileHash -LiteralPath $descriptorPath).Hash -cne $vcRecordedHash){throw 'Signed VC preview or read-only proof differs.'}
$vcCommit=& $launcher -InstallRoot $root -Action RuntimeApply -PackageDirectory $vcDelivery -ConfirmMaintenance|ConvertFrom-Json
$vcDescriptor=[IO.File]::ReadAllText($descriptorPath)|ConvertFrom-Json
if($vcCommit.state -cne 'committed' -or -not $vcCommit.active -or $vcCommit.shared_downgrade -or $vcDescriptor.runtime_sequence -ne 5 -or $vcDescriptor.runtime_versions.vc -cne $vcActualBefore -or $vcDescriptor.runtime_versions.apache -cne '2.4.72' -or $vcDescriptor.runtime_versions.php -cne '8.4.29' -or $vcDescriptor.runtime_versions.mariadb -cne '11.8.9' -or (Get-FileHash -LiteralPath (Join-Path $root 'control\installed.json')).Hash -cne $appHash -or (Test-Path -LiteralPath (Join-Path $root 'control\runtime-pending.json')) -or (Test-Path -LiteralPath $installation.gate)){throw 'Signed compatible VC launcher did not commit without downgrade or maintenance gate.'}
$vcWork=Join-Path $root ('control\runtime-work-'+$vcCommit.transaction)
if((Test-Path -LiteralPath (Join-Path $vcWork 'vc-installing.json')) -or @(Get-ChildItem -LiteralPath $vcWork -Directory -Filter 'vc-execution-*').Count -or -not(Test-Path -LiteralPath (Join-Path $vcWork 'vc-completed.json'))){throw 'Compatible VC candidate unexpectedly attempted shared runtime execution.'}
$vcReplayDenied=$false;try{& $launcher -InstallRoot $root -Action RuntimeApply -PackageDirectory $vcDelivery -ConfirmMaintenance|Out-Null}catch{$vcReplayDenied=$true}
if(-not $vcReplayDenied){throw 'Committed VC runtime replay accepted.'}
Write-Host 'PASS actual fixed launcher signed compatible VC package: simulated older descriptor updated, actual registry/DLL version unchanged, no installer invocation, replay denied.'
$vcAfter=& $native {param($I) Get-PosMariaLogicalProof $I} $installation
$pidsAfter=@(Get-CimInstance Win32_Service|Where-Object{$_.Name -in @("$prefix-Apache","$prefix-MariaDB")}|Sort-Object Name|ForEach-Object{$_.ProcessId})
if(($pids -join ',') -cne ($pidsAfter -join ',') -or $vcBefore.logical.sha256 -cne $vcAfter.logical.sha256 -or $vcBefore.privileges.sha256 -cne $vcAfter.privileges.sha256){throw 'Compatible VC verification disturbed live services or database.'}
$vcFixture=@(Get-ChildItem -LiteralPath (Join-Path $Lab 'runtime-package-fixtures') -Directory|Where-Object{(([IO.File]::ReadAllText((Join-Path $_.FullName 'manifest.json'))|ConvertFrom-Json).components.PSObject.Properties.Name -join ',') -ceq 'vc'})
if($vcFixture.Count -ne 1){throw 'Actual VC vendor package fixture missing.'}
foreach($entry in @(@('php',$runtimeDelivery),@('apache',$apacheDelivery),@('mariadb',$mariaDelivery),@('vc',$vcDelivery))){
    & (Join-Path $PSScriptRoot 'pos-native-runtime-review-artifact.ps1') -Lab $Lab -Delivery $entry[1] -Component $entry[0]
}
# Read-only retention on actual runtime history. Every component has only
# one accepted prior generation, so it stays protected regardless of age.
$retentionPointer=(Get-FileHash -LiteralPath $descriptorPath).Hash
$retention=& $launcher -InstallRoot $root -Action RuntimeRetentionPreview|ConvertFrom-Json
if($retention.active_changed -or @($retention.records).Count -ne 3 -or @($retention.records|Where-Object{$_.eligible -or $_.reason -cne 'latest_component_generation'}).Count){throw 'Current component recovery generations must all remain retained.'}
$denied=$false
try{& $launcher -InstallRoot $root -Action RuntimeRetentionPurge -RetentionTransaction $retention.records[0].transaction -RetentionBackupFile (Join-Path $root 'backups\not-a-backup.posbackup') -ConfirmRetentionPurge -ConfirmRetentionOfflineCopy|Out-Null}catch{$denied=$true}
if(-not $denied -or (Get-FileHash -LiteralPath $descriptorPath).Hash -cne $retentionPointer -or (Test-Path -LiteralPath (Join-Path $root 'control\runtime-pending.json'))){throw 'Protected native recovery generation retention failed.'}
Write-Host 'PASS actual native retention inventory protects all latest component generations and rejects explicit purge; no live pointer or services changed.'
# Exercise the complete native retirement adapter on a second, disposable
# protected workspace. Only the eligible inventory is synthetic; the exact
# encrypted backup/key, capacity check, native PHP verifier, lease, tree
# digests and deletion implementation are real. Never age or delete the
# latest protected recovery generation of the actual lab installation.
$safeFixture=Join-Path $root ('control\retention-fixture-'+[guid]::NewGuid().ToString('N'))
$selected=@($retention.records|Where-Object{$_.components -contains 'php'})
if($selected.Count -ne 1){throw 'Disposable PHP retention backup evidence missing.'}
$historyBackup=@(Get-ChildItem -LiteralPath (Join-Path $root 'backups') -File -Filter '*.posbackup'|Where-Object{(Get-FileHash -LiteralPath $_.FullName -Algorithm SHA256).Hash -ieq $selected[0].backup_sha256})
if($historyBackup.Count -ne 1){throw 'Exact actual encrypted pre-update backup for retention fixture missing.'}
$fixtureFinance=& $native {param($I) Get-PosMariaLogicalProof $I} $installation
$fixturePids=@(Get-CimInstance Win32_Service|Where-Object{$_.Name -in @("$prefix-Apache","$prefix-MariaDB")}|Sort-Object Name|ForEach-Object{$_.ProcessId})
try{
    & $native {
        param($I,$Manager,$Fixture,$OriginalBackup,$OriginalDigest)
        $tx='f987654321abcdef0123456789abcdef'
        $work=Join-Path $Fixture ('control\runtime-work-'+$tx)
        $retired=Join-Path $work 'native-retained\php'
        $recovery=Join-Path $work 'recovery-php'
        $backups=Join-Path $Fixture 'backups'
        foreach($directory in @($retired,$recovery,$backups)){[void][IO.Directory]::CreateDirectory($directory)}
        Assert-PosRuntimeAdminPath $work;Assert-PosRuntimeAdminPath $backups
        [IO.File]::WriteAllText((Join-Path $retired 'old.txt'),'disposable retired PHP')
        [IO.File]::WriteAllText((Join-Path $recovery 'old.txt'),'disposable old recovery PHP')
        $backup=Join-Path $backups 'verified-before-update.posbackup'
        [IO.File]::Copy($OriginalBackup,$backup,$false)
        if((Get-FileHash -LiteralPath $backup -Algorithm SHA256).Hash -ine $OriginalDigest){throw 'Encrypted fixture copy differs.'}
        $active=Join-Path $Fixture 'active-marker.txt';[IO.File]::WriteAllText($active,'never retire this')
        $record=[pscustomobject]@{transaction=$tx;sequence=2;eligible=$true;backup_sha256=$OriginalDigest;assets=@(
            [pscustomobject]@{relative='native-retained/php';sha256=(Get-PosRuntimeTreeDigest $retired);kind='web'}
            [pscustomobject]@{relative='recovery-php';sha256=(Get-PosRuntimeTreeDigest $recovery);kind='web'}
        )}
        $context=[pscustomobject]@{root=$Fixture;php=$I.php;php_ini=$I.php_ini;key=$I.key;log=$I.log}
        $original=(Get-Item Function:Invoke-PosRuntimeFixedPhp).ScriptBlock
        $script:labRetentionFixtureRoot=$Fixture
        $script:labRetentionFixtureRecord=$record
        function script:Invoke-PosRuntimeFixedPhp([object]$I,[string]$Transaction,[string]$Tool,[string[]]$Arguments,[string]$InputText='',[int]$Timeout=600){
            if($I.root -cne $script:labRetentionFixtureRoot -or $Tool -cne 'pos-runtime-control.php' -or $Transaction -or $Arguments.Count -ne 3 -or $Arguments[0] -cne 'retention' -or $Arguments[1] -cne $I.root -or $Arguments[2] -cne '30'){throw 'Unexpected fixture-only retention inventory call.'}
            [pscustomobject]@{records=@($script:labRetentionFixtureRecord);active_changed=$false}
        }
        try{
            $denied=$false
            try{Invoke-PosRuntimeRetention $context $Manager 30 $tx $backup -Confirmed|Out-Null}catch{$denied=$true}
            if(-not $denied -or -not(Test-Path -LiteralPath $retired)){throw 'Retirement without offline copy confirmation was allowed.'}
            $wrong=Join-Path $backups 'wrong.posbackup';[IO.File]::WriteAllText($wrong,'not this verified backup')
            $denied=$false
            try{Invoke-PosRuntimeRetention $context $Manager 30 $tx $wrong -Confirmed -OfflineCopyConfirmed|Out-Null}catch{$denied=$true}
            if(-not $denied -or -not(Test-Path -LiteralPath $retired) -or -not(Test-Path -LiteralPath $recovery)){throw 'Incorrect backup damaged the retirement fixture.'}
            $result=Invoke-PosRuntimeRetention $context $Manager 30 $tx $backup -Confirmed -OfflineCopyConfirmed
            if($result.state -cne 'removed_retired_generation' -or $result.active_changed -or (Test-Path -LiteralPath $retired) -or (Test-Path -LiteralPath $recovery) -or [IO.File]::ReadAllText($active) -cne 'never retire this' -or (Get-FileHash -LiteralPath $backup -Algorithm SHA256).Hash -ine $OriginalDigest -or @(Get-ChildItem -LiteralPath $work -Force -Directory -Filter '.retention-verify-*').Count){throw 'Native fixture retirement did not preserve exact backup or clean protected scratch.'}
            $retry=Invoke-PosRuntimeRetention $context $Manager 30 $tx $backup -Confirmed -OfflineCopyConfirmed
            if($retry.state -cne 'already_removed' -or $retry.active_changed){throw 'Native fixture retirement retry is not idempotent.'}
        }finally{
            Set-Item Function:script:Invoke-PosRuntimeFixedPhp $original
            Remove-Variable labRetentionFixtureRoot,labRetentionFixtureRecord -Scope Script -ErrorAction SilentlyContinue
        }
    } $installation (Join-Path $root 'management') $safeFixture $historyBackup[0].FullName $selected[0].backup_sha256
}finally{
    if(Test-Path -LiteralPath $safeFixture){Remove-Item -LiteralPath $safeFixture -Recurse -Force}
}
$fixtureAfter=& $native {param($I) Get-PosMariaLogicalProof $I} $installation
$fixturePidsAfter=@(Get-CimInstance Win32_Service|Where-Object{$_.Name -in @("$prefix-Apache","$prefix-MariaDB")}|Sort-Object Name|ForEach-Object{$_.ProcessId})
if(($fixturePids -join ',') -cne ($fixturePidsAfter -join ',') -or $fixtureFinance.logical.sha256 -cne $fixtureAfter.logical.sha256 -or $fixtureFinance.privileges.sha256 -cne $fixtureAfter.privileges.sha256 -or (Get-FileHash -LiteralPath $descriptorPath).Hash -cne $retentionPointer -or (Get-FileHash -LiteralPath $historyBackup[0].FullName -Algorithm SHA256).Hash -ine $selected[0].backup_sha256){throw 'Retirement fixture disturbed actual disposable store.'}
Write-Host 'PASS native isolated retirement with actual encrypted pre-update backup, synthetic eligible inventory, confirmation/backup denial, exact removal, idempotence and unchanged actual store services/data.'

& (Join-Path $PSScriptRoot 'pos-native-schema-acceptance.ps1') -Root $root -Lab $Lab -TargetSchema ([long]$metadata.schema_target)
& (Join-Path $dist 'deployment\windows\Remove-PosLab.ps1') -InstallRoot $root -ExpectedServicePrefix $prefix -ConfirmRemoveLab -DiscardTrialData|Out-Null
if(Test-Path -LiteralPath $root){throw 'Disposable manager installation not removed.'}
# Lab-only report; use a different name from production publisher candidates.
# Real review must use the exact independently approved previous manager,
# not two versions synthesized from this same source tree.
$managerBaseDir=Join-Path $delivery 'manager-1';$managerTargetDir=Join-Path $delivery 'manager-2'
$managerEvidence=[ordered]@{
    format=1; base_origin='lab_fixture'; commercial=$false; actual_https_manager_first=$true; commit=$env:GITHUB_SHA
    native_run_id=[long]$env:GITHUB_RUN_ID
    base_version='1.0.0';base_sequence=1
    base_manifest_sha256=(Get-FileHash -LiteralPath (Join-Path $managerBaseDir 'manifest.json')).Hash.ToLowerInvariant()
    base_archive_sha256=(Get-FileHash -LiteralPath (Join-Path $managerBaseDir 'release.zip')).Hash.ToLowerInvariant()
    target_version='2.0.0';target_sequence=2
    manifest_sha256=(Get-FileHash -LiteralPath (Join-Path $managerTargetDir 'manifest.json')).Hash.ToLowerInvariant()
    archive_sha256=(Get-FileHash -LiteralPath (Join-Path $managerTargetDir 'release.zip')).Hash.ToLowerInvariant()
    runtime_versions=$managerBefore.runtime;schema_version=$managerBefore.schema
    checks=[ordered]@{signed_update=$true;corrupt_denied=$true;interrupted_recovery=$true;replay_denied=$true;app_requires_target=$true;app_preserved=$true;runtime_preserved=$true;db_grants_preserved=$true;lan_preserved=$true;service_pids_preserved=$true;http_ready=$true}
}
[IO.File]::WriteAllText((Join-Path $Lab 'pos56-manager-lab-evidence.json'),($managerEvidence|ConvertTo-Json -Depth 5),[Text.UTF8Encoding]::new($false))

if(Test-Path -LiteralPath $centerLink){throw 'Owned maintenance shortcut not removed.'}
[IO.File]::WriteAllText((Join-Path $Lab 'pos50-evidence.json'),(@{initial_manager=1;updated_manager=2;manager_1_archive_bytes=$metadata.manager_1_bytes;manager_2_archive_bytes=$metadata.manager_2_bytes;manager_corrupt_denied=$true;interrupted_manager_retained=$true;application_requires_manager_2=$true;gateway_native_resume=$true;scheduled_backup_fixed_launcher=$true;isolated_uninstall=$true}|ConvertTo-Json),[Text.UTF8Encoding]::new($false))
