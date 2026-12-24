#Requires -Version 5.1
#Requires -RunAsAdministrator
[CmdletBinding()]param([Parameter(Mandatory)][string]$InstallRoot,[Parameter(Mandatory)][string]$TrustRootFile,[Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{64}$')][string]$ExpectedRootSha256,[Parameter(Mandatory)][ValidateSet('beta','stable')][string]$TrustDomain,[Parameter(Mandatory)][string]$ManagerPackageDirectory,[switch]$ConfirmInitialize)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
if(-not $ConfirmInitialize){throw 'Explicit fresh independent trust initialization required.'}
Import-Module (Join-Path $PSScriptRoot 'PosLanNative.psm1')
$i=Get-PosLanInstall $InstallRoot
if($i.state.sequence -ne 1 -or (Test-Path -LiteralPath (Join-Path $i.root 'control\update-trust.json'))){throw 'Initialize only fresh POS; do not replace established trust.'}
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
foreach($name in @('PosManagerRelease.php','PosManagerControl.php','pos-manager.php','PosApplicationPackage.php','PosApplicationPlan.php','PosRelease.php','PosUpdateTrust.php','PosUpdateTrustStore.php')){
    CopyFixed (Join-Path $source $name) (Join-Path $bootstrap $name)
}
foreach($name in @('Invoke-PosMaintenance.ps1','PosNative.psm1','PosLanNative.psm1','PosMaintenanceNative.psm1','PosVcRuntime.psm1')){
    CopyFixed (Join-Path $PSScriptRoot $name) (Join-Path $dest $name)
}
& (Join-Path $dest 'Invoke-PosMaintenance.ps1') -InstallRoot $i.root -Action Initialize -TrustRootFile $TrustRootFile -ExpectedRootSha256 $ExpectedRootSha256 -TrustDomain $TrustDomain -PackageDirectory $ManagerPackageDirectory -ConfirmInitialize
