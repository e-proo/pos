#Requires -Version 5.1
#Requires -RunAsAdministrator
[CmdletBinding()]param([Parameter(Mandatory)][string]$InstallRoot,[Parameter(Mandatory)][string]$TrustRootFile,[Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{64}$')][string]$ExpectedRootSha256,[Parameter(Mandatory)][ValidateSet('beta','stable')][string]$TrustDomain,[Parameter(Mandatory)][string]$ManagerPackageDirectory,[switch]$ConfirmInitialize)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
if(-not $ConfirmInitialize){throw 'Explicit fresh independent trust initialization required.'}
Import-Module (Join-Path $PSScriptRoot 'PosLanNative.psm1')
$i=Get-PosLanInstall $InstallRoot
if($i.state.sequence -ne 1 -or (Test-Path -LiteralPath (Join-Path $i.root 'control\update-trust.json'))){throw 'Initialize only fresh POS; do not replace established trust.'}
$prefix=([string]$i.state.apache_service) -replace '-Apache$',''
$desktop=[Environment]::GetFolderPath([Environment+SpecialFolder]::CommonDesktopDirectory)
$shortcutName="$prefix - إدارة وصيانة.lnk";$shortcut=Join-Path $desktop $shortcutName
if(Test-Path -LiteralPath $shortcut){throw 'Maintenance shortcut already exists; refusing to overwrite it.'}
$bootstrap=Join-Path $i.root 'bootstrap';$dest=Join-Path $bootstrap 'windows'
$source=Split-Path -Parent $PSScriptRoot
if(-not (Test-Path -LiteralPath $bootstrap)){[void](New-Item -ItemType Directory -Path $dest -Force)}
foreach($path in @($bootstrap,$dest)){
    $item=Get-Item -LiteralPath $path -Force
    if($item.Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'Unsafe bootstrap path.'}
    foreach($rule in (Get-Acl -LiteralPath $path).GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier])){
        if($rule.AccessControlType -eq 'Allow' -and $rule.IdentityReference.Value -notin @('S-1-5-18','S-1-5-32-544')){throw 'Bootstrap directory is not protected.'}
    }
}
function CopyFixed([string]$From,[string]$To){
    if(Test-Path -LiteralPath $To){if((Get-Item -LiteralPath $To -Force).Attributes -band [IO.FileAttributes]::ReparsePoint -or (Get-FileHash -LiteralPath $From).Hash -cne (Get-FileHash -LiteralPath $To).Hash){throw 'Fixed bootstrap already exists with different bytes; standalone upgrade required.'}}
    else{Copy-Item -LiteralPath $From -Destination $To}
}
foreach($name in @('PosManagerRelease.php','PosManagerControl.php','pos-manager.php','PosApplicationPackage.php','PosApplicationPlan.php','PosRelease.php','PosUpdateTrust.php','PosUpdateTrustStore.php','PosRuntimePackage.php','PosRuntimePlan.php','PosRuntimeControl.php','pos-runtime-control.php','pos-runtime-package.php','PosVcRuntimeControl.php','pos-vc-runtime-control.php','PosDatabaseLogicalFingerprint.php','pos-db-fingerprint.php')){
    CopyFixed (Join-Path $source $name) (Join-Path $bootstrap $name)
}
foreach($name in @('Invoke-PosMaintenance.ps1','PosNative.psm1','PosRuntimeNative.psm1','PosMariaRuntimeNative.psm1','PosLanNative.psm1','PosMaintenanceNative.psm1','PosVcRuntime.psm1')){
    CopyFixed (Join-Path $PSScriptRoot $name) (Join-Path $dest $name)
}
& (Join-Path $dest 'Invoke-PosMaintenance.ps1') -InstallRoot $i.root -Action Initialize -TrustRootFile $TrustRootFile -ExpectedRootSha256 $ExpectedRootSha256 -TrustDomain $TrustDomain -PackageDirectory $ManagerPackageDirectory -ConfirmInitialize

# Only installations with an independently verified manager get a maintenance shortcut.
# The visible link requests Windows administrator approval; it grants no right to the web app.
$ps=Join-Path $env:SystemRoot 'System32\WindowsPowerShell\v1.0\powershell.exe'
$fixed=Join-Path $dest 'Invoke-PosMaintenance.ps1'
foreach($path in @($i.root,$ps,$fixed)){if($path -cnotmatch '^[A-Za-z]:\\[A-Za-z0-9_.\\-]+$'){throw 'Unsafe maintenance shortcut target.'}}
$launchArgs="-NoProfile -STA -WindowStyle Hidden -ExecutionPolicy RemoteSigned -File $fixed -InstallRoot $($i.root) -Action Center"
$link=$null;$shell=$null;$tmp=Join-Path $desktop ('.POS-center-'+[guid]::NewGuid().ToString('N')+'.lnk')
try{
    $shell=New-Object -ComObject WScript.Shell;$link=$shell.CreateShortcut($tmp)
    $link.TargetPath=$ps;$link.Arguments=$launchArgs
    $link.Description='إدارة وصيانة نظام نقاط البيع';$link.WorkingDirectory=$env:SystemRoot
    $brand=Join-Path $i.root 'config\branding\pos.ico'
    if((Test-Path -LiteralPath $brand -PathType Leaf) -and -not((Get-Item -LiteralPath $brand -Force).Attributes -band [IO.FileAttributes]::ReparsePoint) -and (Get-FileHash -LiteralPath $brand -Algorithm SHA256).Hash -ieq '0defc05d61a8f26bf19493656bf33be727daa52a74184aebc979cf44367902b0'){$link.IconLocation="$brand,0"}
    $link.Save()
    # MS-SHLLINK ShellLinkHeader: LinkFlags at offset 20; SLDF_RUNAS_USER=0x2000.
    # Use the native shell elevation flag instead of a long nested -Command argument.
    # WScript shortcut arguments must round-trip exactly before publication.
    [void][Runtime.InteropServices.Marshal]::ReleaseComObject($link);$link=$null
    $link=$shell.CreateShortcut($tmp)
    if($link.TargetPath -ine $ps -or $link.Arguments -cne $launchArgs){throw 'Maintenance shortcut target/argument round-trip failed.'}
    [void][Runtime.InteropServices.Marshal]::ReleaseComObject($link);$link=$null
    $bytes=[IO.File]::ReadAllBytes($tmp)
    if($bytes.Length -lt 76 -or [BitConverter]::ToUInt32($bytes,0) -ne 76 -or [Guid]::new([byte[]]($bytes[4..19])) -ne [Guid]'00021401-0000-0000-c000-000000000046'){throw 'Invalid shell link header.'}
    $flags=[BitConverter]::ToUInt32($bytes,20) -bor [uint32]0x2000
    [Array]::Copy([BitConverter]::GetBytes([uint32]$flags),0,$bytes,20,4)
    [IO.File]::WriteAllBytes($tmp,$bytes)
    [IO.File]::Move($tmp,$shortcut)
    Write-PosLanRecord (Join-Path $i.root 'control\center-shortcut.json') @{name=$shortcutName;sha256=(Get-FileHash -LiteralPath $shortcut -Algorithm SHA256).Hash.ToLowerInvariant()}
}finally{if($link){[void][Runtime.InteropServices.Marshal]::ReleaseComObject($link)};if($shell){[void][Runtime.InteropServices.Marshal]::ReleaseComObject($shell)};if(Test-Path -LiteralPath $tmp){Remove-Item -LiteralPath $tmp -Force}}
