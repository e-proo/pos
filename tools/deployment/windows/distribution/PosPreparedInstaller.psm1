#Requires -Version 5.1
# The verified signed launcher is responsible for protecting/extracting the
# payload before this script is invoked. This is an additional fail-closed
# check, not authority to execute an untrusted PowerShell script.
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
function Get-PosPreparedTrustedSids{
    $s=@('S-1-5-18','S-1-5-32-544')
    try{$s+=([Security.Principal.NTAccount]::new('NT SERVICE','TrustedInstaller')).Translate([Security.Principal.SecurityIdentifier]).Value}catch{}
    $s
}
function Assert-PosPreparedAcl([string]$Path,[switch]$ParentOnly){
    $item=Get-Item -LiteralPath $Path -Force
    if($item.Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'prepared_path_unsafe'}
    $acl=Get-Acl -LiteralPath $item.FullName;$trusted=Get-PosPreparedTrustedSids
    if($acl.GetOwner([Security.Principal.SecurityIdentifier]).Value -notin $trusted){throw 'prepared_path_unsafe'}
    $danger=[int64]([Security.AccessControl.FileSystemRights]::Delete -bor [Security.AccessControl.FileSystemRights]::DeleteSubdirectoriesAndFiles -bor [Security.AccessControl.FileSystemRights]::ChangePermissions -bor [Security.AccessControl.FileSystemRights]::TakeOwnership)
    if(-not $ParentOnly){$danger=$danger -bor [int64][Security.AccessControl.FileSystemRights]::Write}
    foreach($rule in $acl.GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier])){
        if($rule.AccessControlType -eq 'Allow' -and -not ($rule.PropagationFlags -band [Security.AccessControl.PropagationFlags]::InheritOnly) -and $rule.IdentityReference.Value -notin $trusted -and ([int64]$rule.FileSystemRights -band $danger)){throw 'prepared_path_unsafe'}
    }
    $item
}
function Assert-PosPreparedTree([string]$Bundle,[string]$Inventory){
    $r=Assert-PosPreparedAcl $Bundle
    if(-not $r.PSIsContainer -or $r.Name -cne 'payload' -or -not $r.Parent -or -not $r.Parent.Parent){throw 'prepared_path_unsafe'}
    $container=Assert-PosPreparedAcl $r.Parent.FullName
    $ancestor=$container.Parent
    while($ancestor){[void](Assert-PosPreparedAcl $ancestor.FullName -ParentOnly);$ancestor=$ancestor.Parent}
    $manifest=Assert-PosPreparedAcl $Inventory
    if($manifest.PSIsContainer -or $manifest.Name -cne 'payload.inventory.json' -or $manifest.Directory.FullName -ine $container.FullName){throw 'prepared_path_unsafe'}
    $stack=[Collections.Generic.Stack[string]]::new();$stack.Push($r.FullName);$count=0
    while($stack.Count){
        $dir=$stack.Pop()
        foreach($entry in Get-ChildItem -LiteralPath $dir -Force){
            $count++;if($count -gt 65000){throw 'prepared_path_unsafe'}
            [void](Assert-PosPreparedAcl $entry.FullName)
            if($entry.PSIsContainer){$stack.Push($entry.FullName)}
        }
    }
    $r.FullName
}
function Get-PosPreparedInstallerTrust(
 [string]$Bundle,[string]$Inventory,[string]$InventorySha256,[string]$ProfileSha256,[string]$EnvelopePath,[string]$EnvelopeSignerThumbprint
){
    if($InventorySha256 -cnotmatch '^[a-f0-9]{64}$' -or $ProfileSha256 -cnotmatch '^[a-f0-9]{64}$' -or $EnvelopeSignerThumbprint -notmatch '^[a-f0-9]{40}$'){throw 'prepared_pin_required'}
    $principal=[Security.Principal.WindowsPrincipal]::new([Security.Principal.WindowsIdentity]::GetCurrent())
    if(-not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator) -or -not [Environment]::Is64BitProcess){throw 'prepared_path_unsafe'}
    $sig=Get-AuthenticodeSignature -LiteralPath $EnvelopePath
    if($sig.Status -ne 'Valid' -or -not $sig.SignerCertificate -or $sig.SignerCertificate.Thumbprint -ine $EnvelopeSignerThumbprint){throw 'prepared_envelope_untrusted'}
    $root=Assert-PosPreparedTree $Bundle $Inventory
    $module=Join-Path $root 'PosInstallerInventory.psm1'
    [void](Assert-PosPreparedAcl $module)
    Import-Module $module -Force
    $proof=Test-PosInstallerPayloadInventory $root $Inventory $InventorySha256
    if($proof.state -cne 'payload_inventory_verified' -or $proof.executed -or $proof.commercial_approved){throw 'prepared_inventory_invalid'}
    $profile=Join-Path $root 'customer-payload.json'
    if((Get-Item -LiteralPath $profile).Length -gt 65536 -or (Get-FileHash -LiteralPath $profile -Algorithm SHA256).Hash -ine $ProfileSha256){throw 'prepared_profile_invalid'}
    $p=[IO.File]::ReadAllText($profile)|ConvertFrom-Json;$v=$p.review;$m=$v.manager
    if($p.format -ne 1 -or $p.kind -cne 'pos-customer-installer-inputs' -or $p.windows_signing_completed -ne $false -or $p.commercial_approved -ne $false -or
       $v.state -cne 'fresh_installer_inputs_verified' -or $v.application_sequence -ne 1 -or $v.domain -cnotin @('beta','stable') -or $v.installed -ne $false -or $v.actual_machine_verified -ne $false -or $v.commercial_approved -ne $false -or
       $m.state -cne 'initial_manager_preflight' -or $m.domain -cne $v.domain -or $m.root_sha256 -cne $v.root_sha256 -or $m.context_sha256 -cne $v.context_sha256 -or $m.payload_verified -ne $true -or $m.installed -ne $false -or $m.commercial_approved -ne $false){throw 'prepared_profile_invalid'}
    $manager=Join-Path $root 'initial-manager';$rootFile=Join-Path $root 'initial-trust\root.json';$context=Join-Path $root 'initial-trust\context.json'
    $pairs=@(
        @((Join-Path $root 'runtime\runtime-manifest.json'),$v.runtime_manifest_sha256),
        @((Join-Path $root 'publisher-public.pem'),$v.publisher_key_sha256),
        @($rootFile,$v.root_sha256),@($context,$v.context_sha256),
        @((Join-Path $root 'application\manifest.json'),$v.application_manifest_sha256),
        @((Join-Path $root 'application\release.zip'),$v.application_archive_sha256),
        @((Join-Path $manager 'catalog.json'),$m.catalog_sha256),
        @((Join-Path $manager 'package.json'),$m.package_sha256),
        @((Join-Path $manager 'manifest.json'),$m.manifest_sha256),
        @((Join-Path $manager 'release.zip'),$m.archive_sha256)
    )
    foreach($pair in $pairs){
        if($pair[1] -cnotmatch '^[a-f0-9]{64}$' -or (Get-FileHash -LiteralPath $pair[0] -Algorithm SHA256).Hash -ine $pair[1]){throw 'prepared_profile_invalid'}
    }
    [pscustomobject]@{state='prepared_trust_verified';release=[string]$v.release;domain=[string]$v.domain;runtime_pin=[string]$v.runtime_manifest_sha256;publisher_pin=[string]$v.publisher_key_sha256;root_pin=[string]$v.root_sha256;root_file=$rootFile;manager_folder=$manager;manager_version=[string]$m.manager_version;expected_schema=[long]$v.expected_schema;inventory_sha256=$InventorySha256;actual_machine_verified=$false;commercial_approved=$false}
}
Export-ModuleMember -Function Get-PosPreparedInstallerTrust
