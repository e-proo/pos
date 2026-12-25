#Requires -Version 5.1
#Requires -RunAsAdministrator
<# Fixed protected bootstrap entry point. The app cannot replace this launcher. #>
[CmdletBinding()]param(
    [string]$InstallRoot='C:\ProgramData\POS',
    [ValidateSet('Status','CenterStatus','Center','Check','Download','Enroll','RotateCredential','Inspect','Import','Apply','Recover','ResumeLan','Backup','ScheduleBackup','ManagerUpdate','RecoverManager','Initialize','RemoveLab','RuntimePreview','RuntimeApply','RuntimeRecover','RuntimeRetentionPreview','RuntimeRetentionPurge')][string]$Action='Status',
    [string]$PackageDirectory,
    [string]$GatewayOrigin,[Security.SecureString]$ActivationCode,[ValidateRange(0,15)][int]$PackageIndex=0,[ValidatePattern('^[a-f0-9]{64}$')][string]$ExpectedPackageSha256,
    [string]$TrustRootFile,
    [ValidatePattern('^[a-f0-9]{64}$')][string]$ExpectedRootSha256,
    [ValidateSet('beta','stable')][string]$TrustDomain='beta',
    [ValidatePattern('^[a-f0-9]{32}$')][string]$RecoverTransaction,
    [switch]$ResumeCommitted,[switch]$ConfirmMaintenance,[switch]$ConfirmInitialize,[switch]$Scheduled,
    [switch]$CenterLayoutProbe,[switch]$ConfirmOfflineRecoveryKey,[switch]$ConfirmMaintenanceWindow,[string]$DailyTime='03:00',
    [ValidateRange(30,365)][int]$RuntimeRetentionDays=30,[ValidatePattern('^[a-f0-9]{32}$')][string]$RetentionTransaction,[string]$RetentionBackupFile,[switch]$ConfirmRetentionPurge,[switch]$ConfirmRetentionOfflineCopy,
    [switch]$ConfirmRemoveLab,[switch]$DiscardTrialData,[string]$ExpectedServicePrefix
)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
if($CenterLayoutProbe -and $Action -ne 'Center'){throw 'Layout probe is only valid for the maintenance center.'}
$bootstrap=Split-Path -Parent $PSScriptRoot
foreach($module in @('PosNative.psm1','PosLanNative.psm1','PosMaintenanceNative.psm1','PosVcRuntime.psm1','PosRuntimeNative.psm1')){Import-Module (Join-Path $PSScriptRoot $module)}
$i=Get-PosMaintenanceInstall $InstallRoot -AllowPendingUpdate:$($Action -in @('Recover','Status','Center','CenterStatus')) -AllowRuntimePending:$($Action -in @('Status','Center','CenterStatus','RuntimeRecover'))
if((Resolve-Path -LiteralPath $bootstrap).ProviderPath -cne (Join-Path $i.root 'bootstrap')){throw 'Run fixed launcher from the protected installation bootstrap.'}
function Assert-Protected([string]$Path){
    $item=Get-Item -LiteralPath $Path -Force
    if($item.Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'Protected manager path is a link or junction.'}
    foreach($rule in (Get-Acl -LiteralPath $item.FullName).GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier])){
        if($rule.AccessControlType -eq 'Allow' -and $rule.IdentityReference.Value -notin @('S-1-5-18','S-1-5-32-544')){throw 'Manager/bootstrap writes are not restricted to administrators and SYSTEM.'}
    }
}
foreach($path in @($i.root,(Join-Path $i.root 'control'),$bootstrap,$PSScriptRoot)){if($path -cne $i.root){Assert-Protected $path}}
$tool=Join-Path $bootstrap 'pos-manager.php'
$lock=[IO.File]::Open((Join-Path $i.root 'control\.manager-launch.lock'),[IO.FileMode]::OpenOrCreate,[IO.FileAccess]::ReadWrite,[IO.FileShare]::None)
$maintenance=$null
$oldPath=$env:PATH;$env:PATH=(Join-Path $i.root 'runtime\php')+';'+(Join-Path $i.root 'runtime\apache\bin')+';'+$oldPath
function Php([string[]]$ArgsList,[string]$InputText='', [int]$Timeout=120){
    (Invoke-PosNative -Exe $i.php -Arguments (@('-c',$i.php_ini,$tool)+$ArgsList) -InputText $InputText -TimeoutSeconds $Timeout).Output|ConvertFrom-Json
}
function Schema{
    $live=Get-Content -LiteralPath (Join-Path $i.root 'control\installed.json') -Raw|ConvertFrom-Json
    $versions=Invoke-PosSql $i 'SELECT version FROM ospos_migrations ORDER BY version;' '' $live.database 120
    [string](Php @('schema') ($versions+"`n")).schema_version
}
function HealthProof([object]$Prepared){
    $path=[string]$Prepared.candidate.path;Assert-Protected $path
    foreach($entry in Get-ChildItem -LiteralPath $path -Recurse -Force){
        Assert-Protected $entry.FullName
        if($entry.PSIsContainer){continue}
        if($entry.Extension -eq '.php'){[void](Invoke-PosNative -Exe $i.php -Arguments @('-c',$i.php_ini,'-l',$entry.FullName))}
        elseif($entry.Extension -in @('.ps1','.psm1')){
            $tokens=$null;$errors=$null;[void][System.Management.Automation.Language.Parser]::ParseFile($entry.FullName,[ref]$tokens,[ref]$errors)
            if($errors.Count){throw 'Candidate manager PowerShell syntax validation failed.'}
        }
    }
    $statusScript=Join-Path $path 'windows\Get-PosWindowsStatus.ps1'
    $ps=Join-Path $env:SystemRoot 'System32\WindowsPowerShell\v1.0\powershell.exe'
    $result=Invoke-PosNative -Exe $ps -Arguments @('-NoProfile','-NonInteractive','-ExecutionPolicy','RemoteSigned','-File',$statusScript,'-InstallRoot',$i.root) -TimeoutSeconds 30
    $status=$result.Output|ConvertFrom-Json
    if(-not $status.http_ready){throw 'Candidate manager failed read-only installed POS health probe.'}
    $work=Join-Path $i.root ('control\manager-work-'+$Prepared.transaction)
    Assert-Protected $work
    # Canonical keys in sorted order. Fixed bootstrap checks exact hash and
    # signed candidate tree again before atomic pointer commit.
    $proof='{"manifest_sha256":"'+$Prepared.candidate.manifest_sha256+'","verified":true}'
    $file=[IO.File]::Open((Join-Path $work 'health.json'),[IO.FileMode]::CreateNew,[IO.FileAccess]::Write,[IO.FileShare]::None)
    try{$bytes=[Text.UTF8Encoding]::new($false).GetBytes($proof);$file.Write($bytes,0,$bytes.Length);$file.Flush($true)}finally{$file.Dispose()}
}
function ProtectedRuntimeContext{
    $apache=(Invoke-PosNative -Exe $i.httpd -Arguments @('-v')).Output
    $php=(Invoke-PosNative -Exe $i.php -Arguments @('-v')).Output
    $db=(Invoke-PosNative -Exe $i.client -Arguments @('--version')).Output
    $av=[regex]::Match($apache,'Apache/(\d+\.\d+\.\d+)').Groups[1].Value
    $pv=[regex]::Match($php,'PHP (\d+\.\d+\.\d+)').Groups[1].Value
    $dv=[regex]::Match($db,'Distrib (\d+\.\d+\.\d+)-MariaDB').Groups[1].Value
    if(-not $dv){$dv=[regex]::Match($db,'from (\d+\.\d+\.\d+)-MariaDB').Groups[1].Value}
    $vc=Get-PosVcInstalledVersion
    if(-not $av -or -not $pv -or -not $dv -or -not $vc){throw 'Cannot measure actual native runtime versions.'}
    [ordered]@{apache=$av;mariadb=$dv;php=$pv;vc=$vc.ToString()}
}
try{
    $descriptor=Join-Path $i.root 'control\update-trust.json'
    if($Action -in @('Initialize','ManagerUpdate','RecoverManager')){
        $maintenance=[IO.File]::Open((Join-Path $i.root 'control\.update-operation.lock'),[IO.FileMode]::OpenOrCreate,[IO.FileAccess]::ReadWrite,[IO.FileShare]::None)
        if($Action -eq 'RecoverManager'){Php @('recover',$i.root)|ConvertTo-Json -Depth 6;return}
        if(-not $PackageDirectory){throw 'A signed manager delivery folder is required.'}
        $schema=Schema
        if($Action -eq 'Initialize'){
            if(-not $ConfirmInitialize -or -not $TrustRootFile -or -not $ExpectedRootSha256){throw 'Initial root independently pinned and explicitly confirmed required.'}
            $ctx=Join-Path $i.root 'control\manager-runtime-context.json'
            $raw=(ProtectedRuntimeContext)|ConvertTo-Json -Compress
            if(Test-Path -LiteralPath $ctx){if([IO.File]::ReadAllText($ctx) -cne $raw){throw 'Interrupted initial runtime context changed.'}}
            else{[IO.File]::WriteAllText($ctx,$raw,[Text.UTF8Encoding]::new($false))}
            $prepared=Php @('bootstrap',$i.root,$TrustRootFile,$ExpectedRootSha256,$TrustDomain,$ctx,$schema,$PackageDirectory) '' 600
        }else{
            Assert-Protected $descriptor
            $candidate=Get-PosManagerNativeOffer $i (Join-Path $PackageDirectory 'catalog.json') (Join-Path $PackageDirectory 'package.json') (Join-Path $PackageDirectory 'manifest.json') 0 0 $PackageDirectory
            if(-not $candidate.payload_verified -or -not $candidate.space.sufficient){throw 'Verified manager candidate or disk capacity insufficient.'}
            $prepared=Php @('prepare',$i.root,$PackageDirectory,$schema) '' 600
        }
        try{HealthProof $prepared;Php @('commit',$i.root,$prepared.transaction,$schema) '' 600|ConvertTo-Json -Depth 8}
        catch{try{[void](Php @('recover',$i.root))}catch{};throw}
        return
    }
    Assert-Protected $descriptor
    # Recovery must not load the dynamic manager with the possibly damaged
    # active PHP. The protected fixed adapter resolves retained recovery PHP.
    if($Action -eq 'RuntimeRecover'){
        if(-not $ConfirmMaintenance){throw 'Explicit runtime maintenance recovery confirmation required.'}
        Invoke-PosWebRuntimeUpdate $i '' '' -Recover|ConvertTo-Json -Depth 8
        return
    }
    $current=Php @('current',$i.root)
    Assert-Protected $current.path
    $managerWindows=Join-Path $current.path 'windows'
    function ManagerScript([string]$Name,[hashtable]$Arguments){$script=Join-Path $managerWindows $Name;& $script @Arguments}
    switch($Action){
        'Status'{
            [pscustomobject]@{manager=$current.version;manager_sequence=$current.sequence;application_sequence=$i.state.sequence;domain=$current.domain;gateway_configured=(Test-Path -LiteralPath (Join-Path $i.root 'control\gateway-identity.dpapi'));manager_pending=(Test-Path (Join-Path $i.root 'control\manager-pending.json'));runtime_pending=(Test-Path (Join-Path $i.root 'control\runtime-pending.json'));lan_continuation_pending=(Test-Path (Join-Path $i.root 'control\update-lan-continuation.json'))}|ConvertTo-Json
        }
        'CenterStatus'{
            $services=@(foreach($name in @($i.state.apache_service,$i.state.mariadb_service)){$svc=Get-Service -Name $name -ErrorAction SilentlyContinue;if($svc){[string]$svc.Status}else{'Missing'}})
            $pending=(Test-Path -LiteralPath $i.gate) -or (Test-Path -LiteralPath (Join-Path $i.root 'control\manager-pending.json')) -or (Test-Path -LiteralPath (Join-Path $i.root 'control\update-lan-continuation.json'))
            if((Test-Path -LiteralPath (Join-Path $i.root 'control\lan-pending.json')) -or (Test-Path -LiteralPath (Join-Path $i.root 'control\runtime-pending.json'))){$pending=$true}
            foreach($dir in Get-ChildItem -LiteralPath (Join-Path $i.root 'control') -Directory -Force){
                if($dir.Name -match '^[a-f0-9]{32}$'){$events=@(Get-ChildItem -LiteralPath $dir.FullName -Filter '??????.json' -File|Sort-Object Name);if(-not $events.Count -or (Get-Content -LiteralPath $events[-1].FullName -Raw|ConvertFrom-Json).state -notin @('committed','aborted')){$pending=$true}}
            }
            $backup=$null;$checked=$null;$openShifts=$null;$runtime=$null;$httpReady=$false
            try{
                $ps=Join-Path $env:SystemRoot 'System32\WindowsPowerShell\v1.0\powershell.exe'
                $probe=(Invoke-PosNative -Exe $ps -Arguments @('-NoProfile','-NonInteractive','-ExecutionPolicy','RemoteSigned','-File',(Join-Path $managerWindows 'Get-PosWindowsStatus.ps1'),'-InstallRoot',$i.root) -TimeoutSeconds 30 -AllowFailure).Output|ConvertFrom-Json
                if($probe.PSObject.Properties['http_ready']){$httpReady=[bool]$probe.http_ready}
            }catch{}

            try{$path=Join-Path $i.root 'control\last-backup.json';if(Test-Path -LiteralPath $path){Assert-Protected $path;$b=Get-Content -LiteralPath $path -Raw|ConvertFrom-Json;if($b.integrity_verified){$backup=([DateTimeOffset]::Parse($b.created_utc)).UtcDateTime.ToString('o')}}}catch{}
            try{$path=Join-Path $i.root 'control\last-update-check.json';if(Test-Path -LiteralPath $path){Assert-Protected $path;$checked=([DateTimeOffset]::Parse((Get-Content -LiteralPath $path -Raw|ConvertFrom-Json).checked_utc)).UtcDateTime.ToString('o')}}catch{}
            try{$openShifts=Get-PosOpenShiftCount $i}catch{}
            try{$runtime=ProtectedRuntimeContext}catch{}
            [pscustomobject]@{state='center_status';application=$i.state.release;application_sequence=$i.state.sequence;manager=$current.version;domain=$current.domain;runtime=$runtime;services=$services;http_ready=$httpReady;last_backup_utc=$backup;last_check_utc=$checked;open_shifts=$openShifts;pending=$pending;runtime_pending=(Test-Path -LiteralPath (Join-Path $i.root 'control\runtime-pending.json'));gateway_configured=(Test-Path -LiteralPath (Join-Path $i.root 'control\gateway-identity.dpapi'))}|ConvertTo-Json -Depth 5
        }
        'Center'{
            # Do not hold the command lock while the interactive manager launches child operations.
            $mod=Import-Module (Join-Path $managerWindows 'PosMaintenanceNative.psm1') -Force -PassThru
            $show=$mod.ExportedCommands['Show-PosMaintenanceCenter']
            if(-not $show){throw 'This manager does not yet provide the maintenance center.'}
            $lock.Dispose();$lock=$null
            if($CenterLayoutProbe){& $show -InstallRoot $i.root -Launcher (Join-Path $PSScriptRoot 'Invoke-PosMaintenance.ps1') -LayoutProbe}else{& $show -InstallRoot $i.root -Launcher (Join-Path $PSScriptRoot 'Invoke-PosMaintenance.ps1')}
        }
        {$_ -in @('Check','Download','Enroll','RotateCredential')}{
            if($Action -eq 'Check' -and $PackageDirectory){& $i.php -c $i.php_ini (Join-Path $current.path 'pos-application-package.php') inspect $PackageDirectory;if($LASTEXITCODE -ne 0){throw 'Local inspection failed.'};return}
            # Only dispatch a fixed command from the independently verified
            # current manager generation. No arbitrary script path or URL from a reply.
            $mod=Import-Module (Join-Path $managerWindows 'PosMaintenanceNative.psm1') -Force -PassThru
            $command=$mod.ExportedCommands['Invoke-PosGatewayMaintenance']
            if(-not $command){if($Action -eq 'Check'){[pscustomobject]@{state='not_connected';message='Manager update required for online check.'}|ConvertTo-Json;return};throw 'Manager update required for gateway operations.'}
            $tls=[Net.ServicePointManager]::SecurityProtocol
            try{[Net.ServicePointManager]::SecurityProtocol=[Net.SecurityProtocolType]::Tls12
                $call=@{I=$i;Manager=$current.path;Action=$Action;Schema=(Schema);Origin=$GatewayOrigin;Code=$ActivationCode;PackageIndex=$PackageIndex}
                if($ExpectedPackageSha256){
                    if(-not $command.Parameters.ContainsKey('ExpectedPackageSha256')){throw 'Manager update required for exact selected package.'}
                    $call.ExpectedPackageSha256=$ExpectedPackageSha256
                }
                $answer=& $command @call
                if($Action -eq 'Check'){
                    $last=Join-Path $i.root 'control\last-update-check.json';$tmp=Join-Path $i.root ('control\.check-'+[guid]::NewGuid().ToString('N'))
                    try{Write-PosLanRecord $tmp @{checked_utc=[DateTime]::UtcNow.ToString('o');state=$answer.state};Assert-Protected $tmp;if(Test-Path -LiteralPath $last){Assert-Protected $last;[IO.File]::Replace($tmp,$last,[NullString]::Value)}else{[IO.File]::Move($tmp,$last)}}finally{if(Test-Path -LiteralPath $tmp){Remove-Item -LiteralPath $tmp -Force}}
                }
                $answer|ConvertTo-Json -Depth 12
            }finally{[Net.ServicePointManager]::SecurityProtocol=$tls}
        }
        'Inspect'{
            if(-not $PackageDirectory){throw 'Provide delivery folder.'}
            & $i.php -c $i.php_ini (Join-Path $current.path 'pos-application-package.php') inspect $PackageDirectory;if($LASTEXITCODE -ne 0){throw 'Inspection failed.'}
        }
        'Import'{
            if(-not $PackageDirectory){throw 'Provide approved signed delivery folder.'}
            $manifest=Get-Item -LiteralPath (Join-Path $PackageDirectory 'manifest.json') -Force
            if($manifest.PSIsContainer -or ($manifest.Attributes -band [IO.FileAttributes]::ReparsePoint) -or $manifest.Length -gt 16MB){throw 'Unsafe delivery manifest.'}
            $header=[IO.File]::ReadAllText($manifest.FullName)|ConvertFrom-Json
            # The claimed kind selects only a verifier. It never authorizes
            # a payload and runtime import cannot activate it.
            if($header.PSObject.Properties['kind'] -and $header.kind -ceq 'runtime'){
                $mod=Import-Module (Join-Path $managerWindows 'PosMaintenanceNative.psm1') -Force -PassThru
                $cmd=$mod.ExportedCommands['Import-PosRuntimeDelivery'];if(-not $cmd){throw 'Manager does not support runtime import.'}
                & $cmd $i $current.path $PackageDirectory | ConvertTo-Json -Depth 10
                return
            }
            if($header.PSObject.Properties['kind'] -and $header.kind -ceq 'manager'){
                $mod=Import-Module (Join-Path $managerWindows 'PosMaintenanceNative.psm1') -Force -PassThru
                $cmd=$mod.ExportedCommands['Import-PosManagerDelivery'];if(-not $cmd){throw 'Manager does not support verified manager import.'}
                & $cmd $i $PackageDirectory | ConvertTo-Json -Depth 10
                return
            }
            $mod=Import-Module (Join-Path $managerWindows 'PosMaintenanceNative.psm1') -Force -PassThru
            $capacity=$mod.ExportedCommands['Assert-PosApplicationDeliveryCapacity']
            if(-not $capacity){throw 'Manager update required for application capacity verification.'}
            $sourceArchive=Join-Path $PackageDirectory 'release.zip'
            $sourceOffer=& $capacity $i $current.path $PackageDirectory
            $cacheRoot=Join-Path $i.root 'control\delivery-cache';if(-not(Test-Path -LiteralPath $cacheRoot)){[void](New-Item -ItemType Directory -Path $cacheRoot)}
            Assert-Protected $cacheRoot
            $target=Join-Path $cacheRoot $sourceOffer.id
            if(-not(Test-Path -LiteralPath $target)){$sourceOffer=& $capacity $i $current.path $PackageDirectory ([long](Get-Item -LiteralPath $sourceArchive).Length)}

            $schema=Schema;$plan=Join-Path $current.path 'pos-application-plan.php'
            $result=(Invoke-PosNative -Exe $i.php -Arguments @('-c',$i.php_ini,$plan,'prepare',$i.root,$PackageDirectory,$schema) -TimeoutSeconds 600).Output|ConvertFrom-Json
            if($result.id -cne $sourceOffer.id -or $result.package_sha256 -cne $sourceOffer.envelope_sha256){throw 'Application delivery changed during preparation.'}
            if(-not(Test-Path -LiteralPath $target)){
                [void](& $capacity $i $current.path $PackageDirectory ([long](Get-Item -LiteralPath $sourceArchive).Length))
                $tmp=Join-Path $cacheRoot ('.copy-'+[Guid]::NewGuid().ToString('N'));[void](New-Item -ItemType Directory -Path $tmp)
                try{
                    foreach($name in @('release.zip','manifest.json','package.json','catalog.json')){Copy-Item -LiteralPath (Join-Path $PackageDirectory $name) -Destination $tmp}
                    [void](& $capacity $i $current.path $tmp)
                    $again=(Invoke-PosNative -Exe $i.php -Arguments @('-c',$i.php_ini,$plan,'prepare',$i.root,$tmp,$schema) -TimeoutSeconds 600).Output|ConvertFrom-Json
                    if($again.package_sha256 -cne $result.package_sha256){throw 'Delivery changed during import.'}
                    Move-Item -LiteralPath $tmp -Destination $target
                }finally{if(Test-Path -LiteralPath $tmp){Remove-Item -LiteralPath $tmp -Recurse -Force}}
            }else{
                $cached=& $capacity $i $current.path $target
                if($cached.envelope_sha256 -cne $sourceOffer.envelope_sha256){throw 'Cached application delivery differs.'}
                $again=(Invoke-PosNative -Exe $i.php -Arguments @('-c',$i.php_ini,$plan,'prepare',$i.root,$target,$schema) -TimeoutSeconds 600).Output|ConvertFrom-Json
                if($again.package_sha256 -cne $result.package_sha256){throw 'Cached application identity changed.'}
            }
            [pscustomobject]@{state='verified_import';package_type='application';delivery=$target;id=$result.id;version=$result.version;notes=$result.notes;archive_bytes=$result.archive_bytes;mode=$result.mode;space=$sourceOffer.space;active=$false}|ConvertTo-Json
        }
        'RuntimeRetentionPreview'{Invoke-PosRuntimeRetention $i $current.path $RuntimeRetentionDays|ConvertTo-Json -Depth 10}
        'RuntimeRetentionPurge'{
            if(-not $ConfirmRetentionPurge -or -not $ConfirmRetentionOfflineCopy -or -not $RetentionTransaction -or -not $RetentionBackupFile){throw 'Explicit retention selection, backup and independent recovery confirmation required.'}
            Invoke-PosRuntimeRetention $i $current.path $RuntimeRetentionDays $RetentionTransaction $RetentionBackupFile -Confirmed -OfflineCopyConfirmed|ConvertTo-Json -Depth 10
        }
        'RuntimePreview'{Invoke-PosWebRuntimeUpdate $i $current.path $PackageDirectory -Preview|ConvertTo-Json -Depth 8}
        'RuntimeApply'{
            if(-not $ConfirmMaintenance){throw 'Confirm runtime maintenance first.'}
            Invoke-PosWebRuntimeUpdate $i $current.path $PackageDirectory|ConvertTo-Json -Depth 8
        }
        'Apply'{ManagerScript 'Update-PosApplication.ps1' @{InstallRoot=$i.root;PackageDirectory=$PackageDirectory;ConfirmMaintenance=$ConfirmMaintenance}}
        'Recover'{if(-not $RecoverTransaction){throw 'Provide exact recovery transaction.'};ManagerScript 'Update-PosWindows.ps1' @{InstallRoot=$i.root;RecoverTransaction=$RecoverTransaction;ResumeCommitted=$ResumeCommitted;ConfirmMaintenance=$ConfirmMaintenance}}
        'ResumeLan'{ManagerScript 'Update-PosApplication.ps1' @{InstallRoot=$i.root;ResumeLan=$true;ConfirmMaintenance=$ConfirmMaintenance}}
        'Backup'{ManagerScript 'Invoke-PosFullBackup.ps1' @{InstallRoot=$i.root;ConfirmMaintenance=$ConfirmMaintenance;Scheduled=$Scheduled}}
        'ScheduleBackup'{ManagerScript 'Register-PosBackupSchedule.ps1' @{InstallRoot=$i.root;DailyTime=$DailyTime;ConfirmOfflineRecoveryKey=$ConfirmOfflineRecoveryKey;ConfirmMaintenanceWindow=$ConfirmMaintenanceWindow}}
        'RemoveLab'{ $lock.Dispose();$lock=$null;ManagerScript 'Remove-PosLab.ps1' @{InstallRoot=$i.root;ExpectedServicePrefix=$ExpectedServicePrefix;ConfirmRemoveLab=$ConfirmRemoveLab;DiscardTrialData=$DiscardTrialData}}
    }
}finally{if($maintenance){$maintenance.Dispose()};$env:PATH=$oldPath;if($lock){$lock.Dispose()}}
