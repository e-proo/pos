#Requires -Version 5.1
#Requires -RunAsAdministrator
<# Trusted manager entry point for application updates. Reuses existing
   maintenance and LAN transactions; never generates or installs a new CA. #>
[CmdletBinding()]param([string]$InstallRoot='C:\ProgramData\POS',[string]$PackageDirectory,[ValidateRange(1024,65535)][int]$ProbePort=18123,[switch]$ConfirmMaintenance,[switch]$ResumeLan)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
if(-not $ConfirmMaintenance){throw 'Explicit closed-shift maintenance confirmation required.'}
foreach($module in @('PosNative.psm1','PosLanNative.psm1','PosMaintenanceNative.psm1','PosLanUpdateNative.psm1')){Import-Module (Join-Path $PSScriptRoot $module)}
$i=Get-PosLanInstall $InstallRoot
$descriptor=Join-Path $i.root 'control\update-trust.json'
if(-not(Test-Path -LiteralPath $descriptor -PathType Leaf)){throw 'Independent publisher trust is not provisioned; do not overwrite legacy trust.'}
$recordPath=Join-Path $i.root 'control\update-lan-continuation.json'
$lock=[IO.File]::Open((Join-Path $i.root 'control\.update-launch.lock'),[IO.FileMode]::OpenOrCreate,[IO.FileAccess]::ReadWrite,[IO.FileShare]::None)
$core=Join-Path $PSScriptRoot 'Update-PosWindows.ps1';$result=$null;$rec=$null
function Restore-RecordedLan([object]$Record){
    $current=Get-PosLanInstall $InstallRoot
    if(Test-Path -LiteralPath (Join-Path $current.root 'config\apache\update-block.flag')){throw 'Recover the application journal before reopening LAN.'}
    if(Test-Path -LiteralPath $current.pending){throw 'Recover the interrupted LAN transaction first; do not overwrite settings.'}
    $active=$null;if(Test-Path -LiteralPath $current.active){$active=Get-Content -LiteralPath $current.active -Raw|ConvertFrom-Json}
    Assert-PosLanUpdateContinuation $current.root $Record $current.state $active
    if(-not $active){
        # Same private adapter, subnet, port and already trusted CA. The original
        # Enable routine validates certificate/SAN/firewall and regenerates a
        # local-only backup for the NEW committed generation.
        [void](& (Join-Path $PSScriptRoot 'Enable-PosLanHttps.ps1') -InstallRoot $current.root -Ip $Record.ip -HttpsPort ([int]$Record.port) -CaFingerprint $Record.ca_fingerprint -ConfirmMaintenance -ConfirmTrustedDevices)
        $active=Get-Content -LiteralPath $current.active -Raw|ConvertFrom-Json
        Assert-PosLanUpdateContinuation $current.root $Record $current.state $active
    }
    if(-not(Test-Path -LiteralPath $current.gate)){throw 'Verified LAN gate not present.'}
    $probe=Invoke-WebRequest -UseBasicParsing -Uri ($Record.local_url+'login') -TimeoutSec 15
    if($probe.StatusCode -ne 200 -or $probe.Content -notmatch 'login-form'){throw 'Same-certificate HTTPS login did not recover.'}
    Move-Item -LiteralPath $recordPath -Destination (Join-Path $current.root ('control\lan-update-completed-'+$Record.transaction+'.json'))
}
try{
    if($ResumeLan){
        if(-not(Test-Path -LiteralPath $recordPath -PathType Leaf)){throw 'No pending LAN update continuation.'}
        $rec=Get-Content -LiteralPath $recordPath -Raw|ConvertFrom-Json;Restore-RecordedLan $rec
        [pscustomobject]@{state='lan_restored';lan_url=$rec.lan_url;certificate_unchanged=$true}|ConvertTo-Json;return
    }
    if(Test-Path -LiteralPath $recordPath){throw 'Resume previous LAN continuation before another update.'}
    if(-not $PackageDirectory){throw 'Approved signed application delivery required.'}
    $m=Get-PosMaintenanceInstall $InstallRoot
    $manager=Split-Path -Parent $PSScriptRoot
    [void](Assert-PosApplicationDeliveryCapacity $m $manager $PackageDirectory)
    if((Get-PosOpenShiftCount $m) -ne 0){throw 'Close all shifts before application maintenance.'}
    if(Test-Path -LiteralPath $i.pending){throw 'Recover unfinished LAN operation first.'}
    if(Test-Path -LiteralPath $i.active){
        $lan=Get-Content -LiteralPath $i.active -Raw|ConvertFrom-Json
        # Verify/stage while the configured network is still serving sales.
        # The core updater repeats authorization after acquiring its own lease.
        foreach($path in @($descriptor,(Join-Path $i.root 'control\update-trust'),(Join-Path $i.root 'control\update-candidates'))){
            $item=Get-Item -LiteralPath $path -Force
            if($item.Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'Unsafe protected update path.'}
            foreach($rule in (Get-Acl -LiteralPath $path).GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier])){
                if($rule.AccessControlType -eq 'Allow' -and $rule.IdentityReference.Value -notin @('S-1-5-18','S-1-5-32-544')){throw 'Unprotected local update metadata.'}
            }
        }
        $preLease=[IO.File]::Open((Join-Path $i.root 'control\.update-operation.lock'),[IO.FileMode]::OpenOrCreate,[IO.FileAccess]::ReadWrite,[IO.FileShare]::None)
        try{
            [void](Assert-PosApplicationDeliveryCapacity $m $manager $PackageDirectory)
            $tool=Join-Path (Split-Path -Parent $PSScriptRoot) 'pos-application-plan.php'
            $ledger=Invoke-PosSql $m 'SELECT version FROM ospos_migrations ORDER BY version;' '' $m.state.database 120
            $measured=(Invoke-PosNative -Exe $i.php -Arguments @('-c',$i.php_ini,$tool,'schema') -InputText ($ledger+"`n")).Output|ConvertFrom-Json
            [void](Invoke-PosNative -Exe $i.php -Arguments @('-c',$i.php_ini,$tool,'prepare',$i.root,$PackageDirectory,[string]$measured.schema_version) -TimeoutSeconds 600)
            [void](Assert-PosApplicationDeliveryCapacity $m $manager $PackageDirectory)
        }finally{$preLease.Dispose()}
        $network=Get-PosLanInterface $lan.ip
        $rec=New-PosLanUpdateContinuation $i.root $i.state $lan
        $subnetPrefix=([string]$rec.cidr).Split('/')[-1]
        if([int]$subnetPrefix -ne $network.prefix){throw 'Private network subnet changed; review before update.'}
        Write-PosLanRecord $recordPath $rec
        [void](& (Join-Path $PSScriptRoot 'Disable-PosLanHttps.ps1') -InstallRoot $i.root -ConfirmMaintenance)
    }
    $result=& $core -InstallRoot $i.root -PackageDirectory $PackageDirectory -ProbePort $ProbePort -ConfirmMaintenance
    if($rec){Restore-RecordedLan $rec}
    [pscustomobject]@{state='application_update_complete';update=($result|Out-String);lan_restored=[bool]$rec;lan_url=$(if($rec){$rec.lan_url}else{$null});certificate_unchanged=[bool]$rec}|ConvertTo-Json -Depth 6
}catch{
    if($rec -and (Test-Path -LiteralPath $recordPath)){
        try{Restore-RecordedLan $rec}catch{throw 'Application/LAN continuation is pending. Recover the application journal if necessary, then explicitly ResumeLan. No certificate or old database has been replaced.'}
    }
    throw
}finally{$lock.Dispose()}
