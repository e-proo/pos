#Requires -Version 5.1
Set-StrictMode -Version Latest
$ErrorActionPreference='Stop'
$repo=Split-Path -Parent (Split-Path -Parent (Split-Path -Parent $PSScriptRoot))
$dist=Join-Path $repo 'tools/deployment/windows/distribution'
Import-Module (Join-Path $dist 'PosInstallerWizard.psm1') -Force
$count=0
function Check([bool]$Ok,[string]$Name){if(-not $Ok){throw "FAIL $Name"};$script:count++;Write-Output "PASS $($script:count): $Name"}
function Deny([scriptblock]$Action,[string]$Reason){
    $actual=$null;try{& $Action | Out-Null}catch{$actual=$_.Exception.Message}
    Check ($actual -ceq $Reason) "rejects $Reason"
}
function Put([string]$Path,[string]$Content){[IO.File]::WriteAllText($Path,$Content,[Text.UTF8Encoding]::new($false))}
$base=Join-Path ([IO.Path]::GetTempPath()) ('pos-wizard-tests-'+[guid]::NewGuid().ToString('N'))
[void](New-Item -ItemType Directory -Path $base)
try{
    $runtime=Join-Path $base 'runtime';$manager=Join-Path $base 'manager'
    [void](New-Item -ItemType Directory -Path $runtime);[void](New-Item -ItemType Directory -Path $manager)
    Put (Join-Path $runtime 'runtime-manifest.json') '{"synthetic":"runtime"}'
    Put (Join-Path $base 'publisher-public.pem') 'synthetic public file only'
    Put (Join-Path $base 'root.json') '{"synthetic":"root"}'
    Put (Join-Path $base 'Install-POS.ps1') 'throw "DO NOT EXECUTE SYNTHETIC INSTALLER"'
    foreach($name in @('catalog.json','manifest.json','package.json','release.zip')){Put (Join-Path $manager $name) 'synthetic fixture only'}
    $k=(Get-FileHash -LiteralPath (Join-Path $base 'publisher-public.pem')).Hash.ToLowerInvariant()
    $r=(Get-FileHash -LiteralPath (Join-Path $runtime 'runtime-manifest.json')).Hash.ToLowerInvariant()
    $t=(Get-FileHash -LiteralPath (Join-Path $base 'root.json')).Hash.ToLowerInvariant()
    $meta=@{format=1;lab_only=$true;release=('3.4.5-native-lab-'+('a'*40));sequence=1;runtime_manifest_sha256=$r;publisher_key_sha256=$k}
    Put (Join-Path $base 'delivery.json') ($meta|ConvertTo-Json)
    $valid=Test-PosWizardTrust $base $r $k (Join-Path $base 'root.json') $t $manager
    Check ($valid.lab -and $valid.domain -ceq 'beta') 'preflight selects private Beta for lab without executing engine'
    Deny {Test-PosWizardTrust $base ('0'*64) $k (Join-Path $base 'root.json') $t $manager} 'pin_mismatch'
    Deny {Test-PosWizardTrust $base $r $k (Join-Path $base 'root.json') ('0'*64) $manager} 'pin_mismatch'
    Put (Join-Path $manager 'extra.txt') 'unexpected'
    Deny {Test-PosWizardTrust $base $r $k (Join-Path $base 'root.json') $t $manager} 'manager_invalid'
    Remove-Item -LiteralPath (Join-Path $manager 'extra.txt')
    Put (Join-Path $runtime 'runtime-manifest.json') '{"tampered":true}'
    Deny {Test-PosWizardTrust $base $r $k (Join-Path $base 'root.json') $t $manager} 'pin_mismatch'
    Put (Join-Path $runtime 'runtime-manifest.json') '{"synthetic":"runtime"}'
    $meta.lab_only=$false;Put (Join-Path $base 'delivery.json') ($meta|ConvertTo-Json)
    Deny {Get-PosWizardDelivery $base} 'delivery_invalid'
    $meta.lab_only=$true;$meta.sequence=2;Put (Join-Path $base 'delivery.json') ($meta|ConvertTo-Json)
    Deny {Get-PosWizardDelivery $base} 'delivery_invalid'
    $meta.sequence=1;Put (Join-Path $base 'delivery.json') ($meta|ConvertTo-Json)
    $pwd=New-PosWizardSecurePassword 'TestPassword123' 'TestPassword123'
    try{Check ($pwd -is [Security.SecureString] -and $pwd.Length -eq 15) 'password is returned only as SecureString'}finally{$pwd.Dispose()}
    Deny {New-PosWizardSecurePassword 'TestPassword123' 'AnotherPassword123'} 'password_match'
    Deny {New-PosWizardSecurePassword 'x' 'x'} 'password_length'
    Deny {New-PosWizardSecurePassword ('x'*73) ('x'*73)} 'password_length'
    Deny {New-PosWizardSecurePassword ("TestPassword123"+[char]10) ("TestPassword123"+[char]10)} 'password_length'
    $installArgs=@{ExpectedRuntimeManifestSha256=('0'*64);ExpectedPublisherKeySha256=$k;TrustRootFile=(Join-Path $base 'root.json');ExpectedRootSha256=$t;ManagerPackageDirectory=$manager}
    Deny {Invoke-PosWizardInstall $base $installArgs} 'pin_mismatch'
    if($env:OS -eq 'Windows_NT'){
        $root='C:\POSWizardProbe'+[guid]::NewGuid().ToString('N').Substring(0,10);$prefix='POSWizard'+[guid]::NewGuid().ToString('N').Substring(0,9)
        Deny {Test-PosWizardDestination $root $prefix 19092 19092} 'port_invalid'
        Deny {Test-PosWizardDestination $root 'Bad Service' 19092 19093} 'service_name'
        [void](New-Item -ItemType Directory -Path $root)
        try{Deny {Test-PosWizardDestination $root $prefix 19092 19093} 'destination_new'}finally{Remove-Item -LiteralPath $root}
        $listener=[Net.Sockets.TcpListener]::new([Net.IPAddress]::Loopback,0);$listener.Start()
        try{$port=([Net.IPEndPoint]$listener.LocalEndpoint).Port;Deny {Test-PosWizardDestination $root $prefix $port $(if($port -ne 19093){19093}else{19094})} 'port_in_use'}finally{$listener.Stop()}
        Check (-not (Test-Path -LiteralPath $root)) 'preflight never creates installation root'

        # Disposable metadata fixture, no services or customer data. The
        # protected-root inspection and removal refusal never call an engine.
        $labPrefix='POSLabWizard'+[guid]::NewGuid().ToString('N').Substring(0,8)
        $labRoot='C:\'+$labPrefix
        [void](New-Item -ItemType Directory -Path $labRoot)
        try{
            & icacls.exe $labRoot /inheritance:r /grant:r '*S-1-5-32-544:(OI)(CI)F' '*S-1-5-18:(OI)(CI)F'|Out-Null
            if($LASTEXITCODE -ne 0){throw 'Protected fixture ACL failed.'}
            $control=Join-Path $labRoot 'control';[void](New-Item -ItemType Directory -Path $control)
            $installed=Join-Path $control 'installed.json'
            $descriptor=@{format=1;state='ready_local_only';sequence=1;release=('3.4.5-native-lab-'+('a'*40));url='http://127.0.0.1:19092/';apache_service=($labPrefix+'-Apache');mariadb_service=($labPrefix+'-MariaDB')}
            Put $installed ($descriptor|ConvertTo-Json)
            $before=(Get-FileHash -LiteralPath $installed).Hash
            $info=Get-PosWizardExistingInspection $labRoot
            Check ($info.state -ceq 'inspected' -and $info.prefix -ceq $labPrefix -and -not $info.center_available -and -not $info.lab_preview -and $info.changes_made -eq $false) 'missing services refuse center launch and removal'
            Check ((Get-FileHash -LiteralPath $installed).Hash -ceq $before) 'inspection does not modify descriptor'
            Deny {Start-PosWizardExistingCenter $labRoot $descriptor.release 1} 'existing_changed'
            Deny {Get-PosWizardLabRemovalPreview $base $labRoot} 'lab_removal_denied'
            Deny {Invoke-PosWizardLabRemoval $base $labRoot $descriptor.release 1 $labPrefix '' ''} 'lab_confirmation_required'
            Deny {Invoke-PosWizardLabRemoval $base $labRoot $descriptor.release 1 $labPrefix '' '' -ConfirmDiscardTrialData} 'lab_removal_denied'
            $mod=Get-Module PosInstallerWizard
            $identity=& $mod {param($r,$s) ConvertTo-PosWizardExistingIdentity $r $s} $labRoot ([pscustomobject]$descriptor)
            Check ($identity.lab_eligible -and $identity.http -eq 19092) 'exact lab identity recognized without touching services'
            $bad=[pscustomobject]($descriptor.Clone());$bad.url='http://example.com:19092/'
            Deny {& $mod {param($r,$s) ConvertTo-PosWizardExistingIdentity $r $s} $labRoot $bad} 'existing_invalid'
            $bad=[pscustomobject]($descriptor.Clone());$bad.mariadb_service='Other-MariaDB'
            Deny {& $mod {param($r,$s) ConvertTo-PosWizardExistingIdentity $r $s} $labRoot $bad} 'existing_invalid'
            $bad=[pscustomobject]($descriptor.Clone());$bad.release='3.4.5-stable-'+('a'*40)
            $ci=& $mod {param($r,$s) ConvertTo-PosWizardExistingIdentity $r $s} $labRoot $bad
            Check (-not $ci.lab_eligible) 'commercial descriptor never eligible for lab removal'
            Deny {& $mod {param($i) Assert-PosWizardExternalBackup $i 'missing' 'missing'} $identity} 'backup_unverified'
            & $mod {
                Assert-PosWizardRecoveryPaths 'C:\POSLabTest' 'C:\POSRecovery\Archive\copy.pos' 'C:\POSRecovery\Key\backup.key'
                Assert-PosWizardRecoveryPaths 'C:\POSLabTest' 'D:\POSRecovery\Archive\copy.pos' 'D:\POSRecovery\Key\backup.key'
            }
            Check $true 'same-disk or second-disk paths pass logical separation (physical disaster recovery remains advisory)'
            Deny {& $mod {Assert-PosWizardRecoveryPaths 'C:\POSLabTest' 'C:\POSLabTest\backups\copy.pos' 'D:\Key\backup.key'}} 'backup_outside_install'
            Deny {& $mod {Assert-PosWizardRecoveryPaths 'C:\POSLabTest' 'D:\Archive\copy.pos' 'c:\poslabtest\key\backup.key'}} 'backup_outside_install'
            Deny {& $mod {Assert-PosWizardRecoveryPaths 'C:\POSLabTest' 'D:\Recover\copy.pos' 'D:\Recover\backup.key'}} 'backup_outside_install'
            Deny {& $mod {Assert-PosWizardRecoveryPaths 'C:\POSLabTest' 'D:\Recover\copy.pos' 'D:\Recover\copy.pos'}} 'backup_outside_install'
            Deny {& $mod {Assert-PosWizardRecoveryPaths 'C:\POSLabTest' 'D:\Archive\copy.pos:stream' 'D:\Key\backup.key'}} 'backup_outside_install'
            $backupDir=Join-Path $labRoot 'backups';$keyDir=Join-Path $labRoot 'config\admin'
            [void](New-Item -ItemType Directory -Path $backupDir,$keyDir -Force)
            $archive=Join-Path $backupDir 'synthetic.posbackup';$key=Join-Path $keyDir 'backup.key'
            Put $archive 'synthetic archive fixture only; never a customer backup'
            [IO.File]::WriteAllBytes($key,[byte[]](0..31))
            $archiveSha=(Get-FileHash -LiteralPath $archive).Hash.ToLowerInvariant()
            $keySha=(Get-FileHash -LiteralPath $key).Hash
            Put (Join-Path $control 'last-backup.json') (@{backup=$archive;sha256=$archiveSha;created_utc='2026-12-28T00:00:00Z';integrity_verified=$true}|ConvertTo-Json)
            Deny {& $mod {param($i,$r) Copy-PosWizardLabRecovery $i $r} $identity $labRoot} 'backup_outside_install'
            $copied=& $mod {param($i,$dst) Copy-PosWizardLabRecovery $i $dst} $identity $base
            Check ($copied.state -ceq 'lab_recovery_copy_verified' -and $copied.external_backup_verified -eq $true -and $copied.changes_made -eq $false) 'one local disk protected recovery pair auto-copied and verified'
            Check ((Get-FileHash -LiteralPath $archive).Hash -ieq $archiveSha -and (Get-FileHash -LiteralPath $key).Hash -ieq $keySha -and (Get-FileHash -LiteralPath $copied.backup_file).Hash -ieq $archiveSha -and (Get-FileHash -LiteralPath $copied.key_file).Hash -ieq $keySha) 'source and copied bytes preserved; no deletion'
            Check ((Split-Path -Parent $copied.backup_file) -ine (Split-Path -Parent $copied.key_file)) 'archive and key are stored in different directories'
            Deny {& $mod {param($i,$a,$k) Assert-PosWizardExternalBackup $i $a $k} $identity $archive $copied.key_file} 'backup_outside_install'
            [IO.File]::WriteAllBytes($copied.key_file,[byte[]](31..0))
            Deny {& $mod {param($i,$a,$k) Assert-PosWizardExternalBackup $i $a $k} $identity $copied.backup_file $copied.key_file} 'backup_unverified'
            Check (-not (Test-Path -LiteralPath (Join-Path $control 'lab-removal.json'))) 'external media check is read-only'
            $removeTool=Join-Path $repo 'tools/deployment/windows/Remove-PosLab.ps1'
            # Reproduce the actual legacy no-scheduled-task preview under module strict mode.
            $parseTokens=$null;$parseErrors=$null
            $removeAst=[Management.Automation.Language.Parser]::ParseFile($removeTool,[ref]$parseTokens,[ref]$parseErrors)
            Check (@($parseErrors).Count -eq 0) 'removal tool parses'
            $taskFn=@($removeAst.FindAll({param($n) $n -is [Management.Automation.Language.FunctionDefinitionAst] -and $n.Name -ceq 'Get-PosLabScheduledTaskNames'},$true))
            Check ($taskFn.Count -eq 1) 'exact task projection function exists'
            . ([scriptblock]::Create($taskFn[0].Extent.Text))
            Check (@(Get-PosLabScheduledTaskNames -Tasks @()).Count -eq 0) 'strict-mode legacy empty task inventory returns empty array'
            $projected=@(Get-PosLabScheduledTaskNames -Tasks @([pscustomobject]@{TaskName='POSLabFixture-FullBackup'}))
            Check ($projected.Count -eq 1 -and $projected[0] -ceq 'POSLabFixture-FullBackup') 'owned scheduled task is still projected exactly'
            $deniedRelease=$false;try{& $removeTool -InstallRoot $labRoot -ExpectedServicePrefix $labPrefix -ExpectedRelease $descriptor.release -ExpectedSequence 2|Out-Null}catch{$deniedRelease=$_.Exception.Message -match 'Installation differs from exact preview'}
            Check ($deniedRelease -and (Test-Path -LiteralPath $installed)) 'changed sequence denied before service operations'
            $deniedPair=$false;try{& $removeTool -InstallRoot $labRoot -ExpectedServicePrefix $labPrefix -ExpectedRelease $descriptor.release|Out-Null}catch{$deniedPair=$_.Exception.Message -match 'Both exact preview release'}
            Check $deniedPair 'release and sequence must be supplied together'

            $pending=Join-Path $control 'runtime-pending.json';Put $pending '{"transaction":"synthetic"}'
            $removeTool=Join-Path $repo 'tools/deployment/windows/Remove-PosLab.ps1'
            $refused=$false;try{& $removeTool -InstallRoot $labRoot -ExpectedServicePrefix $labPrefix|Out-Null}catch{$refused=$_.Exception.Message -match 'Finish or recover pending maintenance'}
            Check ($refused -and (Test-Path -LiteralPath $installed)) 'runtime pending refusal occurs before any service or tree operation'
        }finally{Remove-Item -LiteralPath $labRoot -Recurse -Force}

    }
    Write-Output "Installer wizard preflight: $count checks passed."
}finally{Remove-Item -LiteralPath $base -Recurse -Force}
