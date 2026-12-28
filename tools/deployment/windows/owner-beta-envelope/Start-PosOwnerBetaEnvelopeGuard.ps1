#Requires -Version 5.1
# Owner-only Beta pilot. Start only from the signed, pinned test envelope after OS PowerShell
# created an administrator-owned protected stage and verified this exact guard.
[CmdletBinding()]param(
 [Parameter(Mandatory)][ValidatePattern('^POS-OwnerBeta-Stage-[A-Za-z0-9][A-Za-z0-9_-]{1,31}\.tmp$')][string]$StageName,
 [Parameter(Mandatory)][string]$EnvelopePath,
 [Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{64}$')][string]$ExpectedInventorySha256,
 [Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{64}$')][string]$ExpectedProfileSha256,
 [Parameter(Mandatory)][ValidatePattern('^[a-fA-F0-9]{40}$')][string]$ExpectedSignerThumbprint,
 [Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{64}$')][string]$ExpectedModuleSha256,
 [Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{64}$')][string]$ExpectedCertificateSha256
)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
if(-not [Environment]::Is64BitProcess){exit 91}
$base=[Environment]::GetFolderPath('ProgramFiles');$stage=Join-Path $base $StageName;$lockName=$StageName.Substring(20);$lock=Join-Path $base $lockName
$admin='S-1-5-32-544';$trusted=@($admin,'S-1-5-18')
try{$trusted+=([Security.Principal.NTAccount]'NT SERVICE\TrustedInstaller').Translate([Security.Principal.SecurityIdentifier]).Value}catch{}
$danger=[int64]([Security.AccessControl.FileSystemRights]::Write -bor [Security.AccessControl.FileSystemRights]::Delete -bor [Security.AccessControl.FileSystemRights]::DeleteSubdirectoriesAndFiles -bor [Security.AccessControl.FileSystemRights]::ChangePermissions -bor [Security.AccessControl.FileSystemRights]::TakeOwnership)
function Assert-EnvelopeAcl([string]$Path,[switch]$ParentOnly){
    $i=Get-Item -LiteralPath $Path -Force
    if($i.Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'linked stage entry'}
    $a=Get-Acl -LiteralPath $i.FullName;$d=$danger
    if($ParentOnly){$d=$d -band (-bnot [int64][Security.AccessControl.FileSystemRights]::Write)}
    if($a.GetOwner([Security.Principal.SecurityIdentifier]).Value -notin $trusted){throw 'stage owner is not protected'}
    foreach($r in $a.GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier])){
        if($r.AccessControlType -eq 'Allow' -and -not ($r.PropagationFlags -band [Security.AccessControl.PropagationFlags]::InheritOnly) -and $r.IdentityReference.Value -notin $trusted -and ([int64]$r.FileSystemRights -band $d)){throw 'untrusted write access'}
    }
    $i
}
function Seal-EnvelopeEntry([IO.FileSystemInfo]$Entry){
    if($Entry.Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'linked stage entry'}
    if(-not $Entry.PSIsContainer){
        if($Entry -isnot [IO.FileInfo] -or $Entry.LinkType -or @(Get-Item -LiteralPath $Entry.FullName -Stream *).Count -ne 1){throw 'linked or streamed stage file'}
        $a=[Security.AccessControl.FileSecurity]::new()
        $a.SetSecurityDescriptorSddlForm('O:BAD:P(A;;FA;;;SY)(A;;FA;;;BA)')
    }else{
        $a=[Security.AccessControl.DirectorySecurity]::new()
        $a.SetSecurityDescriptorSddlForm('O:BAD:P(A;OICI;FA;;;SY)(A;OICI;FA;;;BA)')
    }
    # Only preflight-owned stage entries, with no links or ADS, are sealed.
    Set-Acl -LiteralPath $Entry.FullName -AclObject $a
    [void](Assert-EnvelopeAcl $Entry.FullName)
}
$sealed=$false;$status=43
try{
    if($PSScriptRoot -ine $stage){throw 'guard path mismatch'}
    $sig=Get-AuthenticodeSignature -LiteralPath $EnvelopePath
    if($sig.Status -ne 'Valid' -or -not $sig.SignerCertificate -or $sig.SignerCertificate.Thumbprint -ine $ExpectedSignerThumbprint){throw 'envelope signature mismatch'}
    $hasher=[Security.Cryptography.SHA256]::Create()
    try{if([BitConverter]::ToString($hasher.ComputeHash($sig.SignerCertificate.RawData)).Replace('-','') -ine $ExpectedCertificateSha256){throw 'envelope certificate hash mismatch'}}finally{$hasher.Dispose()}
    $parent=Assert-EnvelopeAcl $base
    $p=$parent.Parent;while($p){[void](Assert-EnvelopeAcl $p.FullName -ParentOnly);$p=$p.Parent}
    $root=Assert-EnvelopeAcl $stage;$guardLock=Assert-EnvelopeAcl $lock
    if(-not $root.PSIsContainer -or $guardLock.PSIsContainer -or $guardLock.LinkType -or $guardLock.Length -ne 0 -or -not (Get-Acl -LiteralPath $stage).AreAccessRulesProtected){throw 'stage identity mismatch'}
    $top=@(Get-ChildItem -LiteralPath $stage -Force|ForEach-Object Name|Sort-Object)
    if(($top -join '|') -cne ((@('payload','payload.inventory.json','PosInstallerInventory.psm1','Start-PosOwnerBetaEnvelopeGuard.ps1')|Sort-Object) -join '|')){throw 'unexpected stage shape'}
    $stack=[Collections.Generic.Stack[string]]::new();$stack.Push($stage);$count=0
    while($stack.Count){
        $dir=$stack.Pop()
        foreach($entry in Get-ChildItem -LiteralPath $dir -Force){
            if(++$count -gt 65010){throw 'stage limit'}
            Seal-EnvelopeEntry $entry
            if($entry.PSIsContainer){$stack.Push($entry.FullName)}
        }
    }
    $module=Join-Path $stage 'PosInstallerInventory.psm1';$inventory=Join-Path $stage 'payload.inventory.json';$payload=Join-Path $stage 'payload'
    if((Get-FileHash -LiteralPath $module -Algorithm SHA256).Hash -ine $ExpectedModuleSha256){throw 'embedded verifier hash mismatch'}
    Import-Module $module -Force
    $v=Test-PosInstallerPayloadInventory $payload $inventory $ExpectedInventorySha256
    if($v.state -cne 'payload_inventory_verified' -or $v.executed){throw 'payload not verified'}
    $sealed=$true
    $ps=Join-Path $env:SystemRoot 'System32\WindowsPowerShell\v1.0\powershell.exe'
    # This is the ordinary interactive wizard. There is no automated
    # password, install switch or release authorization here.
    Import-Module (Join-Path $payload 'PosPreparedInstaller.psm1') -Force
    $trust=Get-PosPreparedInstallerTrust $payload $inventory $ExpectedInventorySha256 $ExpectedProfileSha256 $EnvelopePath $ExpectedSignerThumbprint
    $delivery=[IO.File]::ReadAllText((Join-Path $payload 'delivery.json'))|ConvertFrom-Json
    if($trust.domain -cne 'beta' -or $trust.commercial_approved -or $delivery.lab_only -ne $true -or $sig.SignerCertificate.Subject -cne 'CN=POS Owner Beta Test Only' -or $sig.SignerCertificate.Issuer -cne $sig.SignerCertificate.Subject){throw 'not a reviewed owner-only Beta input'}
    Set-Location -LiteralPath $payload
    $gui=Join-Path $payload 'Install-POS-GUI.ps1'
    & $ps -NoProfile -STA -WindowStyle Hidden -ExecutionPolicy RemoteSigned -File $gui -PreparedInventoryPath $inventory -ExpectedPreparedInventorySha256 $ExpectedInventorySha256 -ExpectedPreparedProfileSha256 $ExpectedProfileSha256 -EnvelopePath $EnvelopePath -ExpectedEnvelopeSignerThumbprint $ExpectedSignerThumbprint
    # 0 means only that the wizard process exited normally; it does not
    # prove that the user proceeded with installation or that POS is ready.
    $status=$LASTEXITCODE
}catch{$status=43}
finally{
    if($sealed){
        try{
            # Verify the exact sealed tree contains no links or named streams
            # before removing this one isolated customer staging directory only.
            [void](Get-PosInstallerPayloadInventory $stage)
            [void](Assert-EnvelopeAcl $stage);[void](Assert-EnvelopeAcl $lock)
            Set-Location -LiteralPath $env:SystemRoot
            [Environment]::CurrentDirectory=$env:SystemRoot
            Remove-Item -LiteralPath $stage -Recurse -Force -ErrorAction Stop
            Remove-Item -LiteralPath $lock -Force -ErrorAction Stop
        }catch{$status=44}
    }
}
exit $status
