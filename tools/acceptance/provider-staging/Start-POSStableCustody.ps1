#Requires -Version 5.1
<#
Trusted offline publisher workstation only. Prepare eight distinct encrypted
Stable-role keys and a public 2-of-3 root blueprint. No root signature or
release authorization. Finalize separately after verified independent recovery.
#>
[CmdletBinding()]
param(
    [string]$PhpExe,
    [Parameter(Mandatory)][string]$KeyDirectory,
    [Parameter(Mandatory)][string]$PublicDirectory,
    [switch]$ConfirmStableOfflineCustody,
    [SecureString]$FixturePassphrase
)
Set-StrictMode -Version Latest
$ErrorActionPreference='Stop'
if($env:OS -ne 'Windows_NT' -or -not $ConfirmStableOfflineCustody){throw 'Explicit Stable custody on the trusted offline Windows publisher workstation required.'}
$repo=Split-Path -Parent (Split-Path -Parent (Split-Path -Parent $PSScriptRoot))
$deployment=Join-Path $repo 'tools\deployment'
$keyTool=Join-Path $deployment 'windows\New-PosPublisherKey.ps1'
$rootTool=Join-Path $PSScriptRoot 'owner-stable-root.mjs'
$keys=[IO.Path]::GetFullPath($KeyDirectory).TrimEnd([char]'\')
$public=[IO.Path]::GetFullPath($PublicDirectory).TrimEnd([char]'\')
if($keys -ieq $public -or $keys.StartsWith($public+'\',[StringComparison]::OrdinalIgnoreCase) -or $public.StartsWith($keys+'\',[StringComparison]::OrdinalIgnoreCase)){throw 'Separate private custody and public output directories required.'}
if($FixturePassphrase){
    if($env:GITHUB_ACTIONS -cne 'true' -or -not $env:RUNNER_TEMP -or -not $keys.StartsWith($env:RUNNER_TEMP+'\',[StringComparison]::OrdinalIgnoreCase) -or -not $public.StartsWith($env:RUNNER_TEMP+'\',[StringComparison]::OrdinalIgnoreCase)){throw 'Fixture mode is restricted to isolated hosted CI.'}
}
# Do not accidentally put private keys in any actual POS installation or
# repository checkout. Require dedicated, new local paths, not linked folders.
foreach($path in @($keys,$public)){
    if($path -cnotmatch '^[A-Za-z]:\\[^<>:"|?*]+$' -or (Test-Path -LiteralPath $path) -or $path.StartsWith($repo+'\',[StringComparison]::OrdinalIgnoreCase) -or $path -match '(?i)\\(?:POSFieldLocal|POSLabLocal|POSFieldBeta|POSClientTrial|POSFinalPilot|OneDrive|Dropbox|Google Drive)(?:\\|$)'){throw 'Choose new standalone local paths outside synced folders, repository and POS installations.'}
    $drive=[IO.DriveInfo]::new([IO.Path]::GetPathRoot($path))
    if($drive.DriveType -notin @([IO.DriveType]::Fixed,[IO.DriveType]::Removable)){throw 'Network media is not accepted.'}
    $parent=Get-Item -LiteralPath (Split-Path -Parent $path) -Force
    while($parent){if($parent.Attributes -band [IO.FileAttributes]::ReparsePoint -or (Test-Path -LiteralPath (Join-Path $parent.FullName '.git')) -or (Test-Path -LiteralPath (Join-Path $parent.FullName 'control\installed.json'))){throw 'No linked, repository or installed POS ancestors allowed.'};$parent=$parent.Parent}
}
if(-not $PhpExe){$PhpExe=(Get-Command php.exe -ErrorAction Stop).Source}
$php=(Resolve-Path -LiteralPath $PhpExe).ProviderPath
$node=(Get-Command node.exe -ErrorAction Stop).Source
Import-Module (Join-Path $deployment 'windows\PosNative.psm1') -Force
$oldConf=$env:OPENSSL_CONF
try{
    if(-not $env:OPENSSL_CONF){
        $conf=Join-Path (Split-Path -Parent $php) 'extras\ssl\openssl.cnf'
        if(Test-Path -LiteralPath $conf -PathType Leaf){$env:OPENSSL_CONF=$conf}
    }
    if($env:OPENSSL_CONF -and -not(Test-Path -LiteralPath $env:OPENSSL_CONF -PathType Leaf)){throw 'Configured OpenSSL configuration is missing.'}
    $probe=Invoke-PosNative -Exe $php -Arguments @('-r','if (!extension_loaded("openssl") || PHP_VERSION_ID < 80400) exit(1); echo "ok";')
    if($probe.Output.Trim() -cne 'ok'){throw 'Trusted PHP 8.4 or later with OpenSSL required.'}
    $version=Invoke-PosNative -Exe $node -Arguments @('--version')
    if($version.Output.Trim() -notmatch '^v(?:2[4-9]|[3-9][0-9])\.') {throw 'Node 24 or later required.'}
    # Protected empty parent, with role directory ACLs set and independently
    # validated by New-PosPublisherKey.ps1. No permissions are changed elsewhere.
    $sid=[Security.Principal.WindowsIdentity]::GetCurrent().User
    $system=[Security.Principal.SecurityIdentifier]::new('S-1-5-18')
    [void](New-Item -ItemType Directory -Path $keys)
    $acl=[Security.AccessControl.DirectorySecurity]::new()
    $acl.SetOwner($sid)
    $acl.SetAccessRuleProtection($true,$false)
    foreach($id in @($sid,$system)){
        $ace=[Security.AccessControl.FileSystemAccessRule]::new($id,[Security.AccessControl.FileSystemRights]::FullControl,([Security.AccessControl.InheritanceFlags]::ContainerInherit -bor [Security.AccessControl.InheritanceFlags]::ObjectInherit),[Security.AccessControl.PropagationFlags]::None,[Security.AccessControl.AccessControlType]::Allow)
        $acl.AddAccessRule($ace)
    }
    Set-Acl -LiteralPath $keys -AclObject $acl
    [void](New-Item -ItemType Directory -Path $public)
    $ids=[ordered]@{}
    foreach($role in @('root-a','root-b','root-c','catalog','package','reviewer','owner','app-publisher')){
        Write-Host "Create encrypted Stable-only $role key. Keep its unique passphrase offline."
        $keyArgs=@{PhpExe=$php;KeyDirectory=(Join-Path $keys $role);ConfirmOfflineProtectedStorage=$true}
        if($FixturePassphrase){$keyArgs.FixturePassphrase=$FixturePassphrase}
        $result=(& $keyTool @keyArgs | Out-String)|ConvertFrom-Json
        if($result.state -cne 'encrypted_pair_created_and_verified' -or $result.private_key_printed -or $result.public_key_id -cnotmatch '^[a-f0-9]{64}$' -or $result.public_key_id -in @($ids.Values)){throw 'Distinct independently generated public fingerprint required.'}
        $ids[$role]=[string]$result.public_key_id
        # Only the explicitly named public PEM may leave the custody tree.
        $pem=Join-Path $keys "$role\public.pem"
        $dest=Join-Path $public "$role.pem"
        [IO.File]::Copy($pem,$dest,$false)
        if((Get-FileHash -LiteralPath $dest -Algorithm SHA256).Hash -ine $ids[$role]){throw 'Public PEM fingerprint verification failed.'}
    }
    $payload=Join-Path $public 'root-payload.json'
    $prepare=(Invoke-PosNative -Exe $node -Arguments @($rootTool,$public,$payload,'--confirm-stable-custody')).Output|ConvertFrom-Json
    if($prepare.state -cne 'unsigned_stable_root_prepared' -or $prepare.commercial_approved -or $prepare.root_signed -or $prepare.sha256 -cnotmatch '^[a-f0-9]{64}$' -or (Get-FileHash -LiteralPath $payload -Algorithm SHA256).Hash -ine $prepare.sha256){throw 'Expected unchanged unsigned Stable root blueprint only.'}
    foreach($role in $ids.Keys){if($prepare.public_key_ids.$role -cne $ids[$role]){throw 'Root blueprint role fingerprint differs.'}}
    $summary=[ordered]@{state='owner_stable_custody_prepared';commercial_approved=$false;root_signed=$false;root_payload_sha256=$prepare.sha256;expires_at=$prepare.expires_at;public_key_ids=$ids;encrypted_keypairs_verified=8;offline_copy_verified=$false;root_threshold=2;root_key_count=3}
    $receiptPath=Join-Path $public 'custody-public.json'
    [IO.File]::WriteAllText($receiptPath,($summary|ConvertTo-Json -Depth 5),[Text.UTF8Encoding]::new($false))
    $summary['preparation_receipt_sha256']=(Get-FileHash -LiteralPath $receiptPath -Algorithm SHA256).Hash.ToLowerInvariant()
    Write-Host 'Keep all private roles offline and protected. Keep root roles separately in protected custody. Share only this JSON and public output. No Stable root has been signed.'
    $summary|ConvertTo-Json -Depth 5
}catch{
    throw 'Stable custody preparation not confirmed. Do not retry into existing directories; inspect the local state with the maintainer.'
}finally{
    $env:OPENSSL_CONF=$oldConf
}
