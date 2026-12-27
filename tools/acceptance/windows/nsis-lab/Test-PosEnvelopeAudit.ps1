#Requires -Version 5.1
# Lab fixture only. No installer/script from the payload is executed.
[CmdletBinding()]param(
    [Parameter(Mandatory)][string]$EnvelopePath,
    [Parameter(Mandatory)][string]$PayloadRoot,
    [Parameter(Mandatory)][string]$InventoryPath,
    [Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{64}$')][string]$ExpectedInventorySha256,
    [Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{64}$')][string]$ExpectedProfileSha256,
    [Parameter(Mandatory)][ValidatePattern('^[a-fA-F0-9]{40}$')][string]$ExpectedSignerThumbprint
)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
if($env:GITHUB_ACTIONS -cne 'true' -or -not [Environment]::Is64BitProcess){exit 91}
try{
    $signature=Get-AuthenticodeSignature -LiteralPath $EnvelopePath
    if($signature.Status -ne 'Valid' -or -not $signature.SignerCertificate -or $signature.SignerCertificate.Thumbprint -ine $ExpectedSignerThumbprint){exit 20}
}catch{exit 20}
try{
    $plugin=Get-Item -LiteralPath $PSScriptRoot -Force
    $root=Get-Item -LiteralPath $PayloadRoot -Force
    if($plugin.Attributes -band [IO.FileAttributes]::ReparsePoint -or $root.Attributes -band [IO.FileAttributes]::ReparsePoint -or $root.Parent.FullName -ine $plugin.FullName){exit 21}
    Import-Module (Join-Path $PSScriptRoot 'PosInstallerInventory.psm1') -Force
    $v=Test-PosInstallerPayloadInventory $root.FullName $InventoryPath $ExpectedInventorySha256
    if($v.state -cne 'payload_inventory_verified' -or $v.executed -or $v.commercial_approved){exit 22}
    $profile=Join-Path $root.FullName 'customer-payload.json'
    if((Get-FileHash -LiteralPath $profile -Algorithm SHA256).Hash -ine $ExpectedProfileSha256){exit 23}
    $p=Get-Content -LiteralPath $profile -Raw|ConvertFrom-Json
    if($p.kind -cne 'pos-customer-installer-inputs' -or $p.review.domain -cne 'beta' -or $p.commercial_approved -or $p.windows_signing_completed -or $p.review.installed -or $p.review.actual_machine_verified){exit 23}
}catch{exit 22}
# Distinct output codes: successful signature + byte proof does not establish
# that the extraction parent and child protect elevated execution. A real
# customer launcher must establish this BEFORE executing a payload script.
try{
    $trusted=@('S-1-5-18','S-1-5-32-544')
    try{$trusted+=([Security.Principal.NTAccount]::new('NT SERVICE','TrustedInstaller')).Translate([Security.Principal.SecurityIdentifier]).Value}catch{}
    $danger=[int64]([Security.AccessControl.FileSystemRights]::Write -bor [Security.AccessControl.FileSystemRights]::Delete -bor [Security.AccessControl.FileSystemRights]::DeleteSubdirectoriesAndFiles -bor [Security.AccessControl.FileSystemRights]::ChangePermissions -bor [Security.AccessControl.FileSystemRights]::TakeOwnership)
    foreach($path in @($plugin.FullName,$root.FullName)){
        $acl=Get-Acl -LiteralPath $path
        if($acl.GetOwner([Security.Principal.SecurityIdentifier]).Value -notin $trusted){exit 31}
        foreach($rule in $acl.GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier])){
            if($rule.AccessControlType -eq 'Allow' -and -not ($rule.PropagationFlags -band [Security.AccessControl.PropagationFlags]::InheritOnly) -and $rule.IdentityReference.Value -notin $trusted -and ([int64]$rule.FileSystemRights -band $danger)){exit 31}
        }
    }
    # Parent delete-child rights can undermine a protected temporary child.
    $acl=Get-Acl -LiteralPath $plugin.Parent.FullName
    if($acl.GetOwner([Security.Principal.SecurityIdentifier]).Value -notin $trusted){exit 32}
    foreach($rule in $acl.GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier])){
        if($rule.AccessControlType -eq 'Allow' -and -not ($rule.PropagationFlags -band [Security.AccessControl.PropagationFlags]::InheritOnly) -and $rule.IdentityReference.Value -notin $trusted -and ([int64]$rule.FileSystemRights -band [int64]([Security.AccessControl.FileSystemRights]::DeleteSubdirectoriesAndFiles -bor [Security.AccessControl.FileSystemRights]::ChangePermissions -bor [Security.AccessControl.FileSystemRights]::TakeOwnership))){exit 32}
    }
}catch{exit 33}
exit 0
