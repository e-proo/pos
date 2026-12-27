#Requires -Version 5.1
# Execute only in the signed, pinned, isolated fixture after the OS PowerShell
# preflight created the protected stage and sealed this exact script by SHA.
[CmdletBinding()]param(
 [Parameter(Mandatory)][ValidatePattern('^POS-EnvelopeLab-[a-f0-9]{32}$')][string]$StageName,
 [Parameter(Mandatory)][string]$EnvelopePath,
 [Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{64}$')][string]$ExpectedInventorySha256,
 [Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{64}$')][string]$ExpectedProfileSha256,
 [Parameter(Mandatory)][ValidatePattern('^[a-fA-F0-9]{40}$')][string]$ExpectedSignerThumbprint,
 [Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{64}$')][string]$ExpectedModuleSha256,
 [Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{64}$')][string]$ExpectedAuditSha256,
 [switch]$LaunchPreparedLayoutProbe
)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
if($env:GITHUB_ACTIONS -cne 'true' -or -not [Environment]::Is64BitProcess){exit 91}
$base=[Environment]::GetFolderPath('ProgramFiles');$stage=Join-Path $base $StageName;$lock=$stage+'.lock'
$admin='S-1-5-32-544';$trusted=@($admin,'S-1-5-18')
try{$trusted+=([Security.Principal.NTAccount]'NT SERVICE\TrustedInstaller').Translate([Security.Principal.SecurityIdentifier]).Value}catch{}
$danger=[int64]([Security.AccessControl.FileSystemRights]::Write -bor [Security.AccessControl.FileSystemRights]::Delete -bor [Security.AccessControl.FileSystemRights]::DeleteSubdirectoriesAndFiles -bor [Security.AccessControl.FileSystemRights]::ChangePermissions -bor [Security.AccessControl.FileSystemRights]::TakeOwnership)
function Assert-LabAcl([string]$Path,[switch]$ParentOnly){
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
function Seal-LabEntry([IO.FileSystemInfo]$Entry){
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
    [void](Assert-LabAcl $Entry.FullName)
}
$sealed=$false;$status=43
try{
    if($PSScriptRoot -ine $stage){throw 'guard path mismatch'}
    $sig=Get-AuthenticodeSignature -FilePath $EnvelopePath
    if($sig.Status -ne 'Valid' -or $sig.SignerCertificate.Thumbprint -ine $ExpectedSignerThumbprint){throw 'envelope signature mismatch'}
    $parent=Assert-LabAcl $base
    $p=$parent.Parent;while($p){[void](Assert-LabAcl $p.FullName -ParentOnly);$p=$p.Parent}
    $root=Assert-LabAcl $stage;$guardLock=Assert-LabAcl $lock
    if(-not $root.PSIsContainer -or $guardLock.PSIsContainer -or $guardLock.LinkType -or $guardLock.Length -ne 0 -or -not (Get-Acl -LiteralPath $stage).AreAccessRulesProtected){throw 'stage identity mismatch'}
    $top=@(Get-ChildItem -LiteralPath $stage -Force|ForEach-Object Name|Sort-Object)
    if(($top -join '|') -cne ((@('payload','payload.inventory.json','PosInstallerInventory.psm1','Test-PosEnvelopeAudit.ps1','Test-PosProtectedEnvelopeGuard.ps1')|Sort-Object) -join '|')){throw 'unexpected stage shape'}
    $stack=[Collections.Generic.Stack[string]]::new();$stack.Push($stage);$count=0
    while($stack.Count){
        $dir=$stack.Pop()
        foreach($entry in Get-ChildItem -LiteralPath $dir -Force){
            if(++$count -gt 65010){throw 'stage limit'}
            Seal-LabEntry $entry
            if($entry.PSIsContainer){$stack.Push($entry.FullName)}
        }
    }
    $module=Join-Path $stage 'PosInstallerInventory.psm1';$audit=Join-Path $stage 'Test-PosEnvelopeAudit.ps1';$inventory=Join-Path $stage 'payload.inventory.json';$payload=Join-Path $stage 'payload'
    if((Get-FileHash -LiteralPath $module -Algorithm SHA256).Hash -ine $ExpectedModuleSha256 -or (Get-FileHash -LiteralPath $audit -Algorithm SHA256).Hash -ine $ExpectedAuditSha256){throw 'embedded verifier hash mismatch'}
    Import-Module $module -Force
    $v=Test-PosInstallerPayloadInventory $payload $inventory $ExpectedInventorySha256
    if($v.state -cne 'payload_inventory_verified' -or $v.executed){throw 'payload not verified'}
    $sealed=$true
    $ps=Join-Path $env:SystemRoot 'System32\WindowsPowerShell\v1.0\powershell.exe'
    & $ps -NoProfile -NonInteractive -ExecutionPolicy RemoteSigned -File $audit -EnvelopePath $EnvelopePath -PayloadRoot $payload -InventoryPath $inventory -ExpectedInventorySha256 $ExpectedInventorySha256 -ExpectedProfileSha256 $ExpectedProfileSha256 -ExpectedSignerThumbprint $ExpectedSignerThumbprint
    $status=$LASTEXITCODE
    if($status -eq 0 -and $LaunchPreparedLayoutProbe){
        # Fixture only: launch the actual WinForms entry point from the
        # sealed verified inventory, no setup or credentials or user data.
        $gui=Join-Path $payload 'Install-POS-GUI.ps1'
        $out=@(& $ps -NoProfile -NonInteractive -ExecutionPolicy RemoteSigned -File $gui -LayoutProbe -PreparedInventoryPath $inventory -ExpectedPreparedInventorySha256 $ExpectedInventorySha256 -ExpectedPreparedProfileSha256 $ExpectedProfileSha256 -EnvelopePath $EnvelopePath -ExpectedEnvelopeSignerThumbprint $ExpectedSignerThumbprint)
        if($LASTEXITCODE -ne 0 -or ($out -join ' ') -notmatch 'PASS prepared trust layout' -or ($out -join ' ') -notmatch 'PASS graphical wizard'){$status=45}
    }
}catch{$status=43}
finally{
    if($sealed){
        try{
            # Verify the exact sealed tree contains no links or named streams
            # before removing this one isolated lab directory only.
            [void](Get-PosInstallerPayloadInventory $stage)
            [void](Assert-LabAcl $stage);[void](Assert-LabAcl $lock)
            Set-Location -LiteralPath $env:SystemRoot
            [Environment]::CurrentDirectory=$env:SystemRoot
            Remove-Item -LiteralPath $stage -Recurse -Force -ErrorAction Stop
            Remove-Item -LiteralPath $lock -Force -ErrorAction Stop
        }catch{$status=44}
    }
}
exit $status
