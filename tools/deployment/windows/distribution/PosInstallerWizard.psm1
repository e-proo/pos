#Requires -Version 5.1
# Read-only preflight and the single reviewed setup engine. No service or
# database mutation takes place except through Install-POS.ps1.
Set-StrictMode -Version Latest
$ErrorActionPreference='Stop'
function Assert-PosWizardFile([string]$Path,[long]$Max=1073741824){
    if(-not (Test-Path -LiteralPath $Path -PathType Leaf)){throw 'file_missing'}
    $item=Get-Item -LiteralPath $Path -Force
    if($item.Length -lt 1 -or $item.Length -gt $Max -or ($item.Attributes -band [IO.FileAttributes]::ReparsePoint)){throw 'file_invalid'}
    $parent=$item.Directory
    while($parent){if($parent.Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'path_link'};$parent=$parent.Parent}
    $item
}
function Assert-PosWizardPin([string]$Path,[string]$Pin,[long]$Max){
    if($Pin -cnotmatch '^[a-fA-F0-9]{64}$'){throw 'pin_required'}
    $item=Assert-PosWizardFile $Path $Max
    if((Get-FileHash -LiteralPath $item.FullName -Algorithm SHA256).Hash -ine $Pin){throw 'pin_mismatch'}
}
function Get-PosWizardDelivery([string]$Bundle){
    $file=Assert-PosWizardFile (Join-Path $Bundle 'delivery.json') 16384
    $m=[IO.File]::ReadAllText($file.FullName)|ConvertFrom-Json
    if($m.format -ne 1 -or $m.lab_only -isnot [bool] -or $m.sequence -ne 1 -or
       $m.release -cnotmatch '^[0-9]+\.[0-9]+\.[0-9]+(?:-[a-z0-9]+(?:[.-][a-z0-9]+)*)?-[a-f0-9]{40}$' -or
       $m.runtime_manifest_sha256 -cnotmatch '^[a-fA-F0-9]{64}$' -or $m.publisher_key_sha256 -cnotmatch '^[a-fA-F0-9]{64}$' -or
       (($m.release -match '(?i)(?:^|-)lab(?:-|$)') -ne $m.lab_only)){throw 'delivery_invalid'}
    $m
}
function Test-PosWizardTrust([string]$Bundle,[string]$RuntimePin,[string]$PublisherPin,[string]$RootFile,[string]$RootPin,[string]$ManagerFolder){
    $m=Get-PosWizardDelivery $Bundle
    if($RuntimePin -ine $m.runtime_manifest_sha256 -or $PublisherPin -ine $m.publisher_key_sha256){throw 'pin_mismatch'}
    Assert-PosWizardPin (Join-Path $Bundle 'runtime\runtime-manifest.json') $RuntimePin 20MB
    Assert-PosWizardPin (Join-Path $Bundle 'publisher-public.pem') $PublisherPin 65536
    Assert-PosWizardPin $RootFile $RootPin 1MB
    if(-not (Test-Path -LiteralPath $ManagerFolder -PathType Container)){throw 'manager_missing'}
    $names=@(Get-ChildItem -LiteralPath $ManagerFolder -Force | ForEach-Object Name | Sort-Object)
    if(($names -join ',') -cne 'catalog.json,manifest.json,package.json,release.zip'){throw 'manager_invalid'}
    foreach($name in $names){[void](Assert-PosWizardFile (Join-Path $ManagerFolder $name) $(if($name -eq 'release.zip'){64MB}else{8MB}))}
    [void](Assert-PosWizardFile (Join-Path $Bundle 'Install-POS.ps1') 65536)
    [pscustomobject]@{release=$m.release;lab=[bool]$m.lab_only;domain=$(if($m.lab_only){'beta'}else{'stable'});root_file=(Get-Item -LiteralPath $RootFile).FullName;manager_folder=(Get-Item -LiteralPath $ManagerFolder).FullName}
}
function Test-PosWizardDestination([string]$Root,[string]$Prefix,[int]$HttpPort,[int]$DatabasePort){
    if($env:OS -ne 'Windows_NT' -or -not [Environment]::Is64BitOperatingSystem -or -not [Environment]::Is64BitProcess){throw 'windows_x64'}
    if([string]::IsNullOrWhiteSpace($Root) -or $Root -cnotmatch '^[A-Za-z]:\\[A-Za-z0-9_-]+(?:\\[A-Za-z0-9_-]+)*\\?$'){throw 'destination_new'}
    try{$path=[IO.Path]::GetFullPath($Root).TrimEnd([char]'\')}catch{throw 'destination_new'}
    if($path -cnotmatch '^[A-Za-z]:\\[A-Za-z0-9_-]+(?:\\[A-Za-z0-9_-]+)*$' -or $path.Length -gt 90 -or (Test-Path -LiteralPath $path)){throw 'destination_new'}
    $parentPath=Split-Path -Parent $path
    if(-not(Test-Path -LiteralPath $parentPath -PathType Container)){throw 'destination_parent'}
    $parent=Get-Item -LiteralPath $parentPath -Force
    while($parent){if($parent.Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'path_link'};$parent=$parent.Parent}
    $drive=[IO.DriveInfo]::new([IO.Path]::GetPathRoot($path))
    if($drive.DriveType -ne [IO.DriveType]::Fixed -or $drive.AvailableFreeSpace -lt 10GB){throw 'disk_space'}
    if($Prefix -cnotmatch '^[A-Za-z][A-Za-z0-9_-]{0,24}$'){throw 'service_name'}
    if($HttpPort -lt 1024 -or $HttpPort -gt 65535 -or $DatabasePort -lt 1024 -or $DatabasePort -gt 65535 -or $HttpPort -eq $DatabasePort){throw 'port_invalid'}
    foreach($name in @("$Prefix-Apache","$Prefix-MariaDB")){if(Get-Service -Name $name -ErrorAction SilentlyContinue){throw 'service_in_use'}}
    foreach($port in @($HttpPort,$DatabasePort)){if(@(Get-NetTCPConnection -LocalPort $port -State Listen -ErrorAction SilentlyContinue).Count){throw 'port_in_use'}}
    $desktop=[Environment]::GetFolderPath([Environment+SpecialFolder]::CommonDesktopDirectory)
    foreach($name in @("$Prefix.url","$Prefix - إدارة وصيانة.lnk")){if(Test-Path -LiteralPath (Join-Path $desktop $name)){throw 'shortcut_in_use'}}
    [pscustomobject]@{root=$path;prefix=$Prefix;http=$HttpPort;database=$DatabasePort;free_gib=[Math]::Round($drive.AvailableFreeSpace/1GB,1)}
}
function New-PosWizardSecurePassword([string]$First,[string]$Second){
    if($First -cne $Second){throw 'password_match'}
    if($First.Length -lt 12 -or [Text.Encoding]::UTF8.GetByteCount($First) -gt 72 -or $First -match '[\x00-\x1f\x7f]' -or $First.Trim().Length -eq 0){throw 'password_length'}
    ConvertTo-SecureString $First -AsPlainText -Force
}
function Invoke-PosWizardInstall([string]$Bundle,[hashtable]$Parameters){
    $ErrorActionPreference='Stop'
    # Recheck immediately before side effects. No metadata pin is self-trusted.
    $t=Test-PosWizardTrust $Bundle $Parameters.ExpectedRuntimeManifestSha256 $Parameters.ExpectedPublisherKeySha256 $Parameters.TrustRootFile $Parameters.ExpectedRootSha256 $Parameters.ManagerPackageDirectory
    $p=Test-PosWizardDestination $Parameters.InstallRoot $Parameters.ServicePrefix $Parameters.HttpPort $Parameters.DatabasePort
    if($t.domain -cne $Parameters.TrustDomain -or $t.lab -ne [bool]$Parameters.ConfirmLabUse -or
       -not $Parameters.ConfirmFreshInstall -or -not $Parameters.ConfirmInitializeManager){throw 'confirmation_required'}
    if($Parameters.AdminPassword -isnot [Security.SecureString]){throw 'password_length'}
    $script=Join-Path $Bundle 'Install-POS.ps1'
    Write-Progress -Activity 'POS' -Status 'install_engine' -PercentComplete -1
    # The secure password stays in this in-process worker; neither stdout,
    # a generated command line nor a temporary script carries it.
    & $script @Parameters | Out-Null
    Write-Progress -Activity 'POS' -Status 'verify_center' -PercentComplete -1
    $fixed=Join-Path $p.root 'bootstrap\windows\Invoke-PosMaintenance.ps1'
    $center=(& $fixed -InstallRoot $p.root -Action CenterStatus | Out-String)|ConvertFrom-Json
    $shortcut=Join-Path ([Environment]::GetFolderPath([Environment+SpecialFolder]::CommonDesktopDirectory)) "$($p.prefix) - إدارة وصيانة.lnk"
    if($center.state -cne 'center_status' -or $center.application -cne $t.release -or $center.application_sequence -ne 1 -or $center.manager -cnotmatch '^[0-9]+\.[0-9]+\.[0-9]+' -or $center.domain -cne $t.domain -or
       -not $center.http_ready -or $center.pending -or @($center.services|Where-Object{$_ -ne 'Running'}).Count -or -not(Test-Path -LiteralPath $shortcut -PathType Leaf)){throw 'center_not_ready'}
    [pscustomobject]@{state='ready_verified';url="http://127.0.0.1:$($p.http)/";manager=[string]$center.manager;center=$true}
}

# Existing-install workflow is independent of fresh-install trust pins. The
# user must have independently verified this installer bundle before opening it.
# Never execute an arbitrary path or an existing desktop shortcut.
function Assert-PosWizardOwned([string]$Path,[switch]$Directory,[switch]$AllowReadOnlyServices){
    $item=Get-Item -LiteralPath $Path -Force -ErrorAction Stop
    if(($item.Attributes -band [IO.FileAttributes]::ReparsePoint) -or $item.PSIsContainer -ne [bool]$Directory){throw 'existing_untrusted'}
    $acl=Get-Acl -LiteralPath $item.FullName
    $owner=$acl.GetOwner([Security.Principal.SecurityIdentifier]).Value
    $me=[Security.Principal.WindowsIdentity]::GetCurrent().User.Value
    if($owner -notin @('S-1-5-18','S-1-5-32-544',$me)){throw 'existing_untrusted'}
    $danger=[int64]([Security.AccessControl.FileSystemRights]::Write -bor [Security.AccessControl.FileSystemRights]::Delete -bor [Security.AccessControl.FileSystemRights]::DeleteSubdirectoriesAndFiles -bor [Security.AccessControl.FileSystemRights]::ChangePermissions -bor [Security.AccessControl.FileSystemRights]::TakeOwnership)
    foreach($rule in $acl.GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier])){
        if($rule.AccessControlType -eq 'Allow' -and $rule.IdentityReference.Value -notin @('S-1-5-18','S-1-5-32-544')){
            if(-not $AllowReadOnlyServices -or ([int64]$rule.FileSystemRights -band $danger)){throw 'existing_untrusted'}
        }
    }
}
function ConvertTo-PosWizardExistingIdentity([string]$Root,[object]$State){
    try{
        if($State.format -ne 1 -or $State.state -cne 'ready_local_only' -or ($State.sequence -isnot [int] -and $State.sequence -isnot [long]) -or $State.sequence -lt 1 -or $State.release -cnotmatch '^[0-9]+\.[0-9]+\.[0-9]+(?:-[a-z0-9]+(?:[.-][a-z0-9]+)*)?-[a-f0-9]{40}$'){throw 'existing_invalid'}
        if([string]$State.apache_service -cnotmatch '^([A-Za-z][A-Za-z0-9_-]{0,24})-Apache$'){throw 'existing_invalid'}
        $prefix=$Matches[1]
        if($State.mariadb_service -cne "$prefix-MariaDB" -or [string]$State.url -cnotmatch '^http://127\.0\.0\.1:([0-9]{1,5})/$'){throw 'existing_invalid'}
        $port=[int]$Matches[1];if($port -lt 1024 -or $port -gt 65535){throw 'existing_invalid'}
        [pscustomobject]@{root=$Root;prefix=$prefix;release=[string]$State.release;sequence=[long]$State.sequence;http=$port;url=[string]$State.url;lab_eligible=($Root -cmatch '^[A-Za-z]:\\POSLab[A-Za-z0-9_-]{1,19}$' -and (Split-Path -Leaf $Root) -ceq $prefix -and $State.release -cmatch '(?:^|-)lab(?:-|$)')}
    }catch{throw 'existing_invalid'}
}
function Get-PosWizardExistingIdentity([string]$Root){
    if($Root -cnotmatch '^[A-Za-z]:\\[A-Za-z0-9_-]+(?:\\[A-Za-z0-9_-]+)*\\?$'){throw 'existing_invalid'}
    $path=[IO.Path]::GetFullPath($Root).TrimEnd([char]'\')
    if($path.Length -gt 90 -or [IO.DriveInfo]::new([IO.Path]::GetPathRoot($path)).DriveType -ne [IO.DriveType]::Fixed){throw 'existing_invalid'}
    try{
        # Assert-PosWizardFile also rejects links anywhere in the ancestor chain.
        $file=Assert-PosWizardFile (Join-Path $path 'control\installed.json') 65536
        Assert-PosWizardOwned $path -Directory -AllowReadOnlyServices
        Assert-PosWizardOwned (Join-Path $path 'control') -Directory
        Assert-PosWizardOwned $file.FullName
        $state=[IO.File]::ReadAllText($file.FullName)|ConvertFrom-Json
    }catch{throw 'existing_untrusted'}
    ConvertTo-PosWizardExistingIdentity $path $state
}
function Get-PosWizardExistingServices([object]$I){
    $result=@()
    foreach($pair in @(@("$($I.prefix)-Apache",'runtime\apache\bin\httpd.exe'),@("$($I.prefix)-MariaDB",'runtime\mariadb\bin\mariadbd.exe'))){
        $name=$pair[0];$expected=Join-Path $I.root $pair[1]
        $svc=Get-CimInstance Win32_Service -Filter "Name='$name'"
        if(-not $svc){$result+=,[pscustomobject]@{name=$name;state='Missing';owned=$false};continue}
        $image=([string]$svc.PathName).Trim()
        $matchesImage=$image.StartsWith('"'+$expected+'"',[StringComparison]::OrdinalIgnoreCase) -or $image.Equals($expected,[StringComparison]::OrdinalIgnoreCase) -or $image.StartsWith($expected+' ',[StringComparison]::OrdinalIgnoreCase)
        $owned=$matchesImage -and $svc.StartName -ieq "NT SERVICE\$name" -and ($name -notlike '*-MariaDB' -or $image -like "*$($I.root)\config\db\my.ini*")
        $state=if($owned -and $svc.State -cin @('Running','Stopped','Start Pending','Stop Pending','Paused')){[string]$svc.State}else{'Unverified'}
        $result+=,[pscustomobject]@{name=$name;state=$state;owned=[bool]$owned}
    }
    $result
}
function Test-PosWizardFixedCenter([object]$I){
    try{
        $bootstrap=Join-Path $I.root 'bootstrap';$windows=Join-Path $bootstrap 'windows'
        Assert-PosWizardOwned $bootstrap -Directory;Assert-PosWizardOwned $windows -Directory
        foreach($folder in @($bootstrap,$windows)){
            foreach($item in @(Get-ChildItem -LiteralPath $folder -Force)){
                if($item.PSIsContainer){if($item.FullName -cne $windows){throw 'existing_untrusted'};continue}
                Assert-PosWizardOwned $item.FullName
            }
        }
        [void](Assert-PosWizardFile (Join-Path $windows 'Invoke-PosMaintenance.ps1') 1MB)
        Assert-PosWizardOwned (Join-Path $I.root 'runtime') -Directory -AllowReadOnlyServices
        Assert-PosWizardOwned (Join-Path $I.root 'runtime\php') -Directory -AllowReadOnlyServices
        Assert-PosWizardOwned (Join-Path $I.root 'runtime\php\php.exe') -AllowReadOnlyServices
        Assert-PosWizardOwned (Join-Path $I.root 'config') -Directory -AllowReadOnlyServices
        Assert-PosWizardOwned (Join-Path $I.root 'config\php') -Directory -AllowReadOnlyServices
        [void](Assert-PosWizardFile (Join-Path $I.root 'config\php\php.ini') 1MB)
        Assert-PosWizardOwned (Join-Path $I.root 'config\php\php.ini') -AllowReadOnlyServices
        Assert-PosWizardOwned (Join-Path $I.root 'control\update-trust.json')
        return $true
    }catch{return $false}
}
function Get-PosWizardExistingInspection([string]$Root){
    $i=Get-PosWizardExistingIdentity $Root
    $services=@(Get-PosWizardExistingServices $i)
    $allOwned=$services.Count -eq 2 -and @($services|Where-Object{-not $_.owned}).Count -eq 0
    $center=$allOwned -and -not(Test-Path -LiteralPath (Join-Path $i.root 'control\lab-removal.json')) -and (Test-PosWizardFixedCenter $i)
    $pending=$false
    foreach($flag in @('control\FAILED.json','control\runtime-pending.json','control\manager-pending.json','control\lan-pending.json','control\update-lan-continuation.json','control\backup-pending.json','control\lab-removal.json','config\apache\update-block.flag')){
        if(Test-Path -LiteralPath (Join-Path $i.root $flag)){$pending=$true}
    }
    $lan=(Test-Path -LiteralPath (Join-Path $i.root 'control\lan-state.json')) -or (Test-Path -LiteralPath (Join-Path $i.root 'config\apache\lan-enabled.flag'))
    # The removal engine separately verifies every journal, service, task,
    # shortcut and junction. A partial result here cannot authorize removal.
    [pscustomobject]@{state='inspected';root=$i.root;prefix=$i.prefix;release=$i.release;sequence=$i.sequence;http=$i.http;services=$services;center_available=[bool]$center;pending=[bool]$pending;lab_preview=($i.lab_eligible -and $allOwned -and -not $pending -and -not $lan);changes_made=$false}
}
function Start-PosWizardExistingCenter([string]$Root,[string]$ExpectedRelease,[long]$ExpectedSequence){
    $i=Get-PosWizardExistingInspection $Root
    if(-not $i.center_available -or $i.release -cne $ExpectedRelease -or $i.sequence -ne $ExpectedSequence){throw 'existing_changed'}
    $fixed=Join-Path $i.root 'bootstrap\windows\Invoke-PosMaintenance.ps1'
    $ps=Join-Path $env:SystemRoot 'System32\WindowsPowerShell\v1.0\powershell.exe'
    Start-Process -FilePath $ps -ArgumentList @('-NoProfile','-STA','-WindowStyle','Hidden','-ExecutionPolicy','RemoteSigned','-File',('"'+$fixed+'"'),'-InstallRoot',('"'+$i.root+'"'),'-Action','Center') -WorkingDirectory $env:SystemRoot
    [pscustomobject]@{state='center_started'}
}
function Get-PosWizardLabRemovalPreview([string]$Bundle,[string]$Root){
    $i=Get-PosWizardExistingInspection $Root
    if(-not $i.lab_preview){throw 'lab_removal_denied'}
    $tool=Assert-PosWizardFile (Join-Path $Bundle 'deployment\windows\Remove-PosLab.ps1') 1MB
    $plan=(& $tool.FullName -InstallRoot $i.root -ExpectedServicePrefix $i.prefix | Out-String)|ConvertFrom-Json
    if($plan.state -cne 'plan_only' -or $plan.root -cne $i.root -or $plan.data_will_be_deleted -ne $false -or $plan.shared_vc_runtime_retained -ne $true -or @($plan.services).Count -ne 2){throw 'lab_removal_denied'}
    [pscustomobject]@{state='lab_plan';root=$i.root;prefix=$i.prefix;release=$i.release;sequence=$i.sequence;services=@($plan.services);scheduled_tasks=@($plan.scheduled_tasks);estimated_bytes=[long]$plan.estimated_bytes;shared_vc_runtime_retained=$true;changes_made=$false}
}
# Drive letters can be aliases or different partitions of the same disk.
# Require distinct Windows storage disk identities; never infer physical
# independence from a path or from a second drive letter alone.
# Lab deletion is distinct from protection against failure of a physical disk.
# The matching archive and key must survive deletion of the exact lab tree.
function Assert-PosWizardRecoveryPaths([string]$InstallRoot,[string]$BackupFile,[string]$KeyFile){
    try{
        $root=[IO.Path]::GetFullPath($InstallRoot).TrimEnd([char]'\')+'\'
        $paths=@([IO.Path]::GetFullPath($BackupFile),[IO.Path]::GetFullPath($KeyFile))
        foreach($p in $paths){
            if($p -cnotmatch '^[A-Za-z]:\\[^:]+$' -or $p.StartsWith($root,[StringComparison]::OrdinalIgnoreCase)){throw 'backup_outside_install'}
        }
        if($paths[0] -ieq $paths[1] -or [IO.Path]::GetDirectoryName($paths[0]) -ieq [IO.Path]::GetDirectoryName($paths[1])){throw 'backup_outside_install'}
    }catch{throw 'backup_outside_install'}
}
function Assert-PosWizardExternalBackup([object]$I,[string]$BackupFile,[string]$KeyFile){
    try{
        $record=Assert-PosWizardFile (Join-Path $I.root 'control\last-backup.json') 65536
        Assert-PosWizardOwned $record.FullName
        $last=[IO.File]::ReadAllText($record.FullName)|ConvertFrom-Json
        if($last.integrity_verified -isnot [bool] -or -not $last.integrity_verified -or [string]$last.sha256 -cnotmatch '^[a-fA-F0-9]{64}$'){throw 'backup_unverified'}
        $archive=Assert-PosWizardFile $BackupFile ([long]1TB)
        $key=Assert-PosWizardFile $KeyFile 32
        Assert-PosWizardRecoveryPaths $I.root $archive.FullName $key.FullName
        foreach($d in @([IO.Path]::GetPathRoot($archive.FullName),[IO.Path]::GetPathRoot($key.FullName))){
            if([IO.DriveInfo]::new($d).DriveType -notin @([IO.DriveType]::Fixed,[IO.DriveType]::Removable)){throw 'backup_outside_install'}
        }
        $original=Assert-PosWizardFile (Join-Path $I.root 'config\admin\backup.key') 32
        Assert-PosWizardOwned $original.FullName
        if($original.Length -ne 32 -or $key.Length -ne 32 -or (Get-FileHash -LiteralPath $key.FullName -Algorithm SHA256).Hash -ine (Get-FileHash -LiteralPath $original.FullName -Algorithm SHA256).Hash -or (Get-FileHash -LiteralPath $archive.FullName -Algorithm SHA256).Hash -ine $last.sha256){throw 'backup_unverified'}
        [pscustomobject]@{verified=$true;created_utc=[DateTimeOffset]::Parse([string]$last.created_utc).UtcDateTime.ToString('o')}
    }catch{if($_.Exception.Message -ceq 'backup_outside_install'){throw};throw 'backup_unverified'}
}
# Save one verified recovery pair to a new protected folder on any local disk.
# This prepares recovery only; it never modifies or deletes the installation.
function Copy-PosWizardLabRecovery([object]$Plan,[string]$Destination){
    try{
        $record=Assert-PosWizardFile (Join-Path $Plan.root 'control\last-backup.json') 65536
        Assert-PosWizardOwned $record.FullName
        $last=[IO.File]::ReadAllText($record.FullName)|ConvertFrom-Json
        if($last.integrity_verified -isnot [bool] -or -not $last.integrity_verified -or [string]$last.sha256 -cnotmatch '^[a-fA-F0-9]{64}$'){throw 'backup_unverified'}
        $archive=Assert-PosWizardFile ([string]$last.backup) ([long]1TB)
        $sourceRoot=(Join-Path $Plan.root 'backups').TrimEnd([char]'\')+'\'
        if(-not $archive.FullName.StartsWith($sourceRoot,[StringComparison]::OrdinalIgnoreCase) -or (Get-FileHash -LiteralPath $archive.FullName -Algorithm SHA256).Hash -ine $last.sha256){throw 'backup_unverified'}
        $original=Assert-PosWizardFile (Join-Path $Plan.root 'config\admin\backup.key') 32
        Assert-PosWizardOwned $original.FullName
        if($original.Length -ne 32){throw 'backup_unverified'}
    }catch{throw 'backup_unverified'}
    $dest=Get-Item -LiteralPath $Destination -Force
    if(-not $dest.PSIsContainer -or $dest.FullName -cnotmatch '^[A-Za-z]:\\' -or [IO.DriveInfo]::new([IO.Path]::GetPathRoot($dest.FullName)).DriveType -notin @([IO.DriveType]::Fixed,[IO.DriveType]::Removable)){throw 'backup_outside_install'}
    $parent=$dest
    while($parent){if($parent.Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'backup_outside_install'};$parent=$parent.Parent}
    $folder=Join-Path $dest.FullName ('POS-Recovery-'+$Plan.prefix+'-'+[guid]::NewGuid().ToString('N').Substring(0,10))
    $backupDir=Join-Path $folder 'Archive';$keyDir=Join-Path $folder 'Key'
    $backupFile=Join-Path $backupDir $archive.Name;$keyFile=Join-Path $keyDir 'backup.key'
    Assert-PosWizardRecoveryPaths $Plan.root $backupFile $keyFile
    if(Test-Path -LiteralPath $folder){throw 'backup_outside_install'}
    try{
        $acl=New-Object Security.AccessControl.DirectorySecurity
        $acl.SetAccessRuleProtection($true,$false)
        foreach($sid in @('S-1-5-18','S-1-5-32-544')){
            $rule=[Security.AccessControl.FileSystemAccessRule]::new([Security.Principal.SecurityIdentifier]::new($sid),'FullControl','ContainerInherit,ObjectInherit','None','Allow')
            $acl.AddAccessRule($rule)
        }
        [void][IO.Directory]::CreateDirectory($folder,$acl)
        Assert-PosWizardOwned $folder -Directory
        [void][IO.Directory]::CreateDirectory($backupDir);[void][IO.Directory]::CreateDirectory($keyDir)
        Assert-PosWizardOwned $backupDir -Directory;Assert-PosWizardOwned $keyDir -Directory
        Copy-Item -LiteralPath $archive.FullName -Destination $backupFile
        Copy-Item -LiteralPath $original.FullName -Destination $keyFile
        Assert-PosWizardOwned $backupFile;Assert-PosWizardOwned $keyFile
        [void](Assert-PosWizardExternalBackup $Plan $backupFile $keyFile)
    }catch{throw 'backup_copy_failed'}
    [pscustomobject]@{state='lab_recovery_copy_verified';backup_file=$backupFile;key_file=$keyFile;recovery_directory=$folder;external_backup_verified=$true;changes_made=$false}
}
function Save-PosWizardLabRecoveryCopy([string]$Bundle,[string]$Root,[string]$ExpectedRelease,[long]$ExpectedSequence,[string]$Destination){
    $plan=Get-PosWizardLabRemovalPreview $Bundle $Root
    if($plan.release -cne $ExpectedRelease -or $plan.sequence -ne $ExpectedSequence){throw 'existing_changed'}
    Copy-PosWizardLabRecovery $plan $Destination
}
function Invoke-PosWizardLabRemoval([string]$Bundle,[string]$Root,[string]$ExpectedRelease,[long]$ExpectedSequence,[string]$TypedPrefix,[string]$BackupFile,[string]$KeyFile,[switch]$ConfirmDiscardTrialData){
    # Not a commercial uninstall. Fresh preview and exact typed identity are
    # mandatory, then the reviewed lab engine repeats its protected checks.
    if(-not $ConfirmDiscardTrialData){throw 'lab_confirmation_required'}
    $plan=Get-PosWizardLabRemovalPreview $Bundle $Root
    if($plan.prefix -cne $TypedPrefix -or $plan.release -cne $ExpectedRelease -or $plan.sequence -ne $ExpectedSequence){throw 'existing_changed'}
    [void](Assert-PosWizardExternalBackup $plan $BackupFile $KeyFile)
    $current=Get-PosWizardExistingInspection $Root
    if(-not $current.lab_preview -or $current.release -cne $ExpectedRelease -or $current.sequence -ne $ExpectedSequence -or $current.prefix -cne $TypedPrefix){throw 'existing_changed'}
    $tool=Assert-PosWizardFile (Join-Path $Bundle 'deployment\windows\Remove-PosLab.ps1') 1MB
    $answer=(& $tool.FullName -InstallRoot $plan.root -ExpectedServicePrefix $plan.prefix -ExpectedRelease $ExpectedRelease -ExpectedSequence $ExpectedSequence -ConfirmRemoveLab -DiscardTrialData | Out-String)|ConvertFrom-Json
    if($answer.state -cne 'lab_removed' -or $answer.root -cne $plan.root -or $answer.shared_vc_runtime_retained -ne $true -or $answer.data_discarded -ne $true -or (Test-Path -LiteralPath $plan.root)){throw 'lab_removal_unconfirmed'}
    [pscustomobject]@{state='lab_removed';root=$plan.root;shared_vc_runtime_retained=$true;external_backup_verified=$true}
}
function Get-PosWizardError([string]$Code){
    switch -Regex ($Code){
        '^existing_invalid$|^existing_untrusted$'{'تعذر التحقق من التركيب الموجود أو صلاحياته. لا تفتح ملفاته ولا تعِد التثبيت فوقه؛ راجع الدعم.';break}
        '^existing_changed$'{'تغيرت هوية التركيب منذ الفحص. أعد الفحص قبل أي إجراء.';break}
        '^lab_removal_denied$'{'الإزالة متاحة فقط لنسخة مختبر POSLab مكتملة ومعزولة؛ لا توجد إزالة تلقائية لنسخة عميل.';break}
        '^lab_confirmation_required$'{'يلزم تأكيد صريح لحذف بيانات التجربة وكتابة اسم النسخة.';break}
        '^backup_outside_install$'{'اختر نسخة مشفرة ومفتاحًا في مجلدين مختلفين خارج مجلد التركيب؛ يمكن استخدام القرص نفسه.';break}
         '^backup_copy_failed$'{'تعذر تجهيز نسخة ومفتاح محميين. اختر مجلدًا محليًا آخر أو حدد نسخة ومفتاحًا صحيحين يدويًا. لم تبدأ الإزالة.';break}
        '^backup_unverified$'{'تعذر مطابقة النسخة المشفرة ومفتاح الاسترداد مع آخر نسخة موثقة. لم تبدأ الإزالة.';break}
        '^lab_removal_unconfirmed$'{'لم يتم تأكيد الإزالة. احفظ ملفاتك الخارجية وراجع الدعم؛ لا تكرر الحذف يدويًا.';break}
        '^prepared_profile_invalid$|^preflight_invalid$'{'تعذر تأكيد بيانات الحزمة أو نتيجة الفحص. أعد فحص الحزمة من مصدر معتمد.';break}
        '^center_not_ready$'{'لم يتم تأكيد جاهزية النظام ومركز الصيانة. لا تعِد التثبيت فوق المسار الحالي؛ راجع الدعم.';break}
        '^pin_required$|^pin_mismatch$'{'البصمة غير صحيحة أو غير متطابقة. استخدم البصمة المعتمدة من المطور، وليس من الحزمة نفسها.';break}
        '^file_missing$|^file_invalid$|^delivery_invalid$|^manager_missing$|^manager_invalid$'{'ملفات التثبيت أو حزمة مركز الصيانة ناقصة أو غير صالحة.';break}
        '^destination_new$|^destination_parent$|^path_link$'{'اختر مسارًا محليًا قصيرًا وجديدًا داخل مجلد أب موجود، دون روابط أو مجلد سابق.';break}
        '^disk_space$'{'يتطلب التثبيت قرصًا محليًا ثابتًا ومساحة فارغة 10 غيغابايت على الأقل.';break}
        '^service_name$|^service_in_use$|^shortcut_in_use$'{'اسم الخدمة غير صالح أو مستخدم. اختر اسمًا مستقلًا؛ لن نغيّر الخدمات القديمة.';break}
        '^port_invalid$|^port_in_use$'{'اختر منفذين مختلفين ومتاحين بين 1024 و65535.';break}
        '^password_match$'{'كلمتا المرور غير متطابقتين.';break}
        '^password_length$'{'اختر كلمة مرور من 12 حرفًا على الأقل وحتى 72 بايت UTF-8 دون محارف تحكم.';break}
        'Windows restart \(exit (3010|1641)\)'{'يتطلب Microsoft VC++ إعادة تشغيل Windows. لم تُنشأ خدمات POS. أعد فتح المثبت بعد إعادة التشغيل.';break}
        '^windows_x64$'{'يتطلب النظام Windows بنواة 64 بت وPowerShell بنواة 64 بت.';break}
        default{'تعذرت العملية بأمان. لا تحذف الملفات أو تعِد التثبيت فوق أي مسار موجود؛ راجع الدعم وسجل التثبيت الخاص.'}
    }
}
Export-ModuleMember -Function Get-PosWizardDelivery,Test-PosWizardTrust,Test-PosWizardDestination,New-PosWizardSecurePassword,Invoke-PosWizardInstall,Get-PosWizardError,Get-PosWizardExistingInspection,Start-PosWizardExistingCenter,Get-PosWizardLabRemovalPreview,Save-PosWizardLabRecoveryCopy,Invoke-PosWizardLabRemoval
