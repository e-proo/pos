#Requires -Version 5.1
<#
Owner workstation only, private NON-COMMERCIAL Beta pilot. No network calls.
Creates five independently encrypted keypairs with the existing verified
key-custody tool; emits only public root and public PEMs. Never call on POS
client hardware or use these Beta keys for Stable.
#>
[CmdletBinding()]
param(
    [string]$PhpExe,
    [string]$KeyDirectory=(Join-Path $env:USERPROFILE 'POS-Beta-Custody'),
    [string]$PublicDirectory=(Join-Path $env:USERPROFILE 'POS-Beta-Public'),
    [switch]$ConfirmPrivateBetaTrial,
    [SecureString]$FixturePassphrase
)
Set-StrictMode -Version Latest
$ErrorActionPreference='Stop'
if($env:OS -ne 'Windows_NT' -or -not $ConfirmPrivateBetaTrial){throw 'Explicit private Beta trial on the trusted Windows owner workstation required.'}
$repo=Split-Path -Parent (Split-Path -Parent (Split-Path -Parent $PSScriptRoot))
$deployment=Join-Path $repo 'tools\deployment'
$keyTool=Join-Path $deployment 'windows\New-PosPublisherKey.ps1'
$rootTool=Join-Path $PSScriptRoot 'owner-beta-root.mjs'
$trustTool=Join-Path $deployment 'pos-update-trust.php'
$keys=[IO.Path]::GetFullPath($KeyDirectory).TrimEnd([char]'\')
$public=[IO.Path]::GetFullPath($PublicDirectory).TrimEnd([char]'\')
if($keys -ieq $public -or $keys.StartsWith($public+'\',[StringComparison]::OrdinalIgnoreCase) -or $public.StartsWith($keys+'\',[StringComparison]::OrdinalIgnoreCase)){throw 'Separate private custody and public output directories required.'}
if($FixturePassphrase){
    if($env:GITHUB_ACTIONS -cne 'true' -or -not $env:RUNNER_TEMP -or -not $keys.StartsWith($env:RUNNER_TEMP+'\',[StringComparison]::OrdinalIgnoreCase) -or -not $public.StartsWith($env:RUNNER_TEMP+'\',[StringComparison]::OrdinalIgnoreCase)){throw 'Fixture mode is restricted to isolated hosted CI.'}
}
# Do not accidentally put private keys in any actual POS installation or
# repository checkout. Require dedicated, new local paths, not linked folders.
foreach($path in @($keys,$public)){
    if($path -cnotmatch '^[A-Za-z]:\\[^<>:"|?*]+$' -or (Test-Path -LiteralPath $path) -or $path.StartsWith($repo+'\',[StringComparison]::OrdinalIgnoreCase) -or $path -match '(?i)\\(?:POSFieldLocal|POSLabLocal|POSFieldBeta|OneDrive|Dropbox|Google Drive)(?:\\|$)'){throw 'Choose new standalone local paths outside synced folders, repository and POS installations.'}
    $drive=[IO.DriveInfo]::new([IO.Path]::GetPathRoot($path))
    if($drive.DriveType -notin @([IO.DriveType]::Fixed,[IO.DriveType]::Removable)){throw 'Network media is not accepted.'}
    $parent=Get-Item -LiteralPath (Split-Path -Parent $path) -Force
    while($parent){if($parent.Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'No linked output ancestors allowed.'};$parent=$parent.Parent}
}
if(-not $PhpExe){$PhpExe=(Get-Command php.exe -ErrorAction Stop).Source}
$php=(Resolve-Path -LiteralPath $PhpExe).ProviderPath
$node=(Get-Command node.exe -ErrorAction Stop).Source
Import-Module (Join-Path $deployment 'windows\PosNative.psm1') -Force
$oldConf=$env:OPENSSL_CONF
$oldPass=$env:POS_UPDATE_SIGNING_PASSPHRASE
$rootPass=$null;$plainPass=$null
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
    foreach($role in @('root','catalog','package','reviewer','owner')){
        Write-Host "Create encrypted Beta-only $role key. Keep its unique passphrase offline."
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
    $signed=Join-Path $public 'root.json'
    $prepare=(Invoke-PosNative -Exe $node -Arguments @($rootTool,(Join-Path $public 'root.pem'),(Join-Path $public 'catalog.pem'),(Join-Path $public 'package.pem'),$payload,'--confirm-private-beta-trial')).Output|ConvertFrom-Json
    if($prepare.state -cne 'unsigned_beta_root_prepared' -or $prepare.commercial -or $prepare.sha256 -cnotmatch '^[a-f0-9]{64}$' -or (Get-FileHash -LiteralPath $payload -Algorithm SHA256).Hash -ine $prepare.sha256){throw 'Expected unchanged unsigned private Beta root only.'}
    foreach($role in @('root','catalog','package')){if($prepare.public_key_ids.$role -cne $ids[$role]){throw 'Root blueprint role fingerprint differs.'}}
    Write-Host 'Sign the new Beta root using the ROOT key passphrase (not any other role).'
    $rootPass=if($FixturePassphrase){$FixturePassphrase}else{Read-Host 'Root key passphrase' -AsSecureString}
    $plainPass=[Net.NetworkCredential]::new('',$rootPass).Password
    if([Text.Encoding]::UTF8.GetByteCount($plainPass) -lt 16 -or [Text.Encoding]::UTF8.GetByteCount($plainPass) -gt 128 -or $plainPass -match '[\x00-\x1f\x7f]'){throw 'Root passphrase invalid.'}
    # The existing signer reads this process environment variable. Set only
    # across the synchronous local signer invocation; no argv or logs.
    $env:POS_UPDATE_SIGNING_PASSPHRASE=$plainPass
    try{$signedResult=(Invoke-PosNative -Exe $php -Arguments @($trustTool,'sign',$payload,$signed,(Join-Path $keys 'root\private.pem'))).Output|ConvertFrom-Json}
    finally{$env:POS_UPDATE_SIGNING_PASSPHRASE=$oldPass;$plainPass=$null;$rootPass=$null}
    $pin=(Get-FileHash -LiteralPath $signed -Algorithm SHA256).Hash.ToLowerInvariant()
    if(-not $signedResult.signed -or $pin -cne $signedResult.sha256 -or (Get-FileHash -LiteralPath $payload -Algorithm SHA256).Hash -ine $prepare.sha256){throw 'Signed root fingerprint mismatch.'}
    $envelope=([IO.File]::ReadAllText($signed)|ConvertFrom-Json)
    $rootBytes=[Convert]::FromBase64String([string]$envelope.payload)
    $digest=[Security.Cryptography.SHA256]::Create()
    try{$signedPayloadHash=([BitConverter]::ToString($digest.ComputeHash($rootBytes))).Replace('-','').ToLowerInvariant()}finally{$digest.Dispose()}
    if($signedPayloadHash -cne $prepare.sha256){throw 'Signed root did not bind the reviewed public blueprint.'}
    # Independently verify actual signed bytes under PHP trusted bootstrap.
    $verification=Join-Path $keys 'root-verification'
    [void](Invoke-PosNative -Exe $php -Arguments @($trustTool,'initialize',$verification,$signed,$pin,'beta'))
    [IO.File]::WriteAllText((Join-Path $public 'root-sha.txt'),$pin+[Environment]::NewLine,[Text.UTF8Encoding]::new($false))
    $summary=[ordered]@{state='owner_beta_custody_ready';commercial=$false;root_sha256=$pin;expires_at=$prepare.expires_at;public_key_ids=$ids;owner_keys_created=$true;encrypted_keypairs_verified=5;public_root_verified=$true;offline_copy_verified=$false}
    $json=$summary|ConvertTo-Json -Depth 5
    [IO.File]::WriteAllText((Join-Path $public 'custody-public.json'),$json,[Text.UTF8Encoding]::new($false))
    Write-Host 'Keep the custody directory private. Share only the public output directory or the JSON below.'
    $json
}catch{
    # Never delete or overwrite a partially created key directory; owner
    # remains in custody. No private data, raw exceptions or stack traces.
    throw 'Beta custody not confirmed. Do not retry into existing directories; inspect the local state with the maintainer.'
}finally{
    $plainPass=$null;$rootPass=$null
    $env:POS_UPDATE_SIGNING_PASSPHRASE=$oldPass
    $env:OPENSSL_CONF=$oldConf
}
