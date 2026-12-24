#Requires -Version 5.1
<#
Offline publisher station only; never run on a customer's POS. The caller
chooses protected media and accepts custody; no internet or GitHub needed.
#>
[CmdletBinding()]
param(
    [Parameter(Mandatory)][string]$PhpExe,
    [Parameter(Mandatory)][string]$KeyDirectory,
    [ValidateSet('3072','4096')][int]$Bits=3072,
    [switch]$ConfirmOfflineProtectedStorage,
    [switch]$VerifyExisting,
    [SecureString]$FixturePassphrase
)
$ErrorActionPreference='Stop'
Set-StrictMode -Version Latest
if($env:OS -ne 'Windows_NT' -or -not $ConfirmOfflineProtectedStorage){throw 'Use a trusted offline Windows publisher station and confirm protected storage.'}
if($FixturePassphrase -and $env:GITHUB_ACTIONS -ne 'true'){throw 'Fixture passphrase is only for disposable CI acceptance.'}
Import-Module (Join-Path $PSScriptRoot 'PosNative.psm1') -Force
$php=(Resolve-Path -LiteralPath $PhpExe).ProviderPath
if([IO.Path]::GetFileName($php) -ine 'php.exe' -or ((Get-Item -LiteralPath $php).Attributes -band [IO.FileAttributes]::ReparsePoint)){throw 'Select the trusted publisher PHP executable.'}
$dir=[IO.Path]::GetFullPath($KeyDirectory).TrimEnd([char]'\')
if($dir -notmatch '^[A-Za-z]:\\[^<>:"|?*]+$'){throw 'Use a dedicated directory on protected local media.'}
$drive=[IO.DriveInfo]::new([IO.Path]::GetPathRoot($dir))
if($drive.DriveType -notin @([IO.DriveType]::Fixed,[IO.DriveType]::Removable)){throw 'Network storage is not accepted.'}
$parent=Get-Item -LiteralPath (Split-Path -Parent $dir) -Force
while($parent){if($parent.Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'Key directory cannot traverse a reparse point.'};$parent=$parent.Parent}
$user=[Security.Principal.WindowsIdentity]::GetCurrent().User.Value
$script=Join-Path (Split-Path -Parent $PSScriptRoot) 'pos-update-key.php'
if($VerifyExisting){
    $item=Get-Item -LiteralPath $dir -Force
    if(-not $item.PSIsContainer -or ($item.Attributes -band [IO.FileAttributes]::ReparsePoint)){throw 'Unsafe key directory.'}
}else{
    if(Test-Path -LiteralPath $dir){throw 'Select a new key directory; existing key files are never overwritten.'}
    [void](New-Item -ItemType Directory -Path $dir)
    [void](Invoke-PosNative -Exe "$env:SystemRoot\System32\icacls.exe" -Arguments @($dir,'/inheritance:r','/grant:r',("*{0}:(OI)(CI)(F)" -f $user),'*S-1-5-18:(OI)(CI)(F)'))
}
function Assert-Protected([string]$Path){
    $acl=Get-Acl -LiteralPath $Path
    $rights=@($acl.Access | Where-Object {$_.AccessControlType -eq 'Allow'})
    $allowed=@($user,'S-1-5-18')
    foreach($rule in $rights){
        $sid=$rule.IdentityReference.Translate([Security.Principal.SecurityIdentifier]).Value
        if($sid -notin $allowed){throw 'Key directory or file has an unexpected allow ACL.'}
    }
    if(-not $rights.Count){throw 'Cannot confirm protected storage permissions.'}
    if((Get-Item -LiteralPath $Path -Force).Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'Unsafe key path.'}
}
Assert-Protected $dir
if($VerifyExisting){
    foreach($name in @('private.pem','public.pem','key-id.txt')){Assert-Protected (Join-Path $dir $name)}
}
if($FixturePassphrase){$one=$FixturePassphrase;$two=$FixturePassphrase}
else{$one=Read-Host 'Publisher key passphrase (at least 16 UTF-8 bytes)' -AsSecureString;$two=Read-Host 'Confirm publisher key passphrase' -AsSecureString}
$first=[Net.NetworkCredential]::new('',$one).Password
$second=[Net.NetworkCredential]::new('',$two).Password
if($first -cne $second -or $first -match '[\x00-\x1f\x7f]' -or [Text.Encoding]::UTF8.GetByteCount($first) -lt 16 -or [Text.Encoding]::UTF8.GetByteCount($first) -gt 128){$first=$null;$second=$null;throw 'Passphrase confirmation failed.'}
$old=$env:POS_UPDATE_KEY_WIN_ACL_VERIFIED
try{
    $env:POS_UPDATE_KEY_WIN_ACL_VERIFIED='1'
    $arguments=if($VerifyExisting){@($script,'verify',$dir)}else{@($script,'generate',$dir,[string]$Bits)}
    $result=Invoke-PosNative -Exe $php -Arguments $arguments -InputText ($first+"\n"+$second+"\n") -TimeoutSeconds 120
    foreach($name in @('private.pem','public.pem','key-id.txt')){Assert-Protected (Join-Path $dir $name)}
    $result.Output
}finally{$first=$null;$second=$null;$one=$null;$two=$null;$env:POS_UPDATE_KEY_WIN_ACL_VERIFIED=$old}
