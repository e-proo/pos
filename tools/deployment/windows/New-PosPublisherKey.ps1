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
$ownerSid=[Security.Principal.WindowsIdentity]::GetCurrent().User
$systemSid=[Security.Principal.SecurityIdentifier]::new('S-1-5-18')
$allowed=@($ownerSid.Value,$systemSid.Value)
# Elevated Windows processes can assign BUILTIN Administrators as the owner
# of child files. Ownership is not a read grant; local administrators are
# already outside the threat boundary. Never allow it as an ACL trustee.
$allowedOwners=@($allowed)+@('S-1-5-32-544')
$script=Join-Path (Split-Path -Parent $PSScriptRoot) 'pos-update-key.php'
if($VerifyExisting){
    $item=Get-Item -LiteralPath $dir -Force
    if(-not $item.PSIsContainer -or ($item.Attributes -band [IO.FileAttributes]::ReparsePoint)){throw 'Unsafe key directory.'}
}else{
    if(Test-Path -LiteralPath $dir){throw 'Select a new key directory; existing key files are never overwritten.'}
    [void](New-Item -ItemType Directory -Path $dir)
    # Replace the whole DACL on this newly created, still empty directory.
    # icacls /grant:r replaces grants only for the named trustees, not
    # other explicit ACEs supplied by a host or inherited creator policy.
    $security=[Security.AccessControl.DirectorySecurity]::new()
    $security.SetOwner($ownerSid)
    $security.SetAccessRuleProtection($true,$false)
    foreach($identity in @($ownerSid,$systemSid)){
        $rule=[Security.AccessControl.FileSystemAccessRule]::new(
            $identity,[Security.AccessControl.FileSystemRights]::FullControl,
            ([Security.AccessControl.InheritanceFlags]::ContainerInherit -bor [Security.AccessControl.InheritanceFlags]::ObjectInherit),
            [Security.AccessControl.PropagationFlags]::None,[Security.AccessControl.AccessControlType]::Allow)
        $security.AddAccessRule($rule)
    }
    Set-Acl -LiteralPath $dir -AclObject $security
}
function Assert-Protected([string]$Path){
    $item=Get-Item -LiteralPath $Path -Force
    if($item.Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'Unsafe key path.'}
    $acl=Get-Acl -LiteralPath $Path
    if($acl.GetOwner([Security.Principal.SecurityIdentifier]).Value -notin $allowedOwners){throw 'Unexpected owner on protected key path.'}
    if($item.PSIsContainer -and -not $acl.AreAccessRulesProtected){throw 'Key directory must have an independent protected DACL.'}
    $rights=@($acl.GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier]))
    $full=@()
    foreach($rule in $rights){
        $sid=$rule.IdentityReference.Value
        if($rule.AccessControlType -ne [Security.AccessControl.AccessControlType]::Allow -or $sid -notin $allowed){
            throw "Unexpected ACL trustee or deny rule on $($item.Name): $sid."
        }
        if(($rule.FileSystemRights -band [Security.AccessControl.FileSystemRights]::FullControl) -eq [Security.AccessControl.FileSystemRights]::FullControl -and
           (-not $item.PSIsContainer -or (($rule.InheritanceFlags -band [Security.AccessControl.InheritanceFlags]::ObjectInherit) -and ($rule.InheritanceFlags -band [Security.AccessControl.InheritanceFlags]::ContainerInherit))) -and
           $rule.PropagationFlags -eq [Security.AccessControl.PropagationFlags]::None){$full+=$sid}
    }
    foreach($sid in $allowed){if($sid -notin $full){throw 'Required owner/SYSTEM full control is missing.'}}
}
Assert-Protected $dir
if($VerifyExisting){
    foreach($name in @('private.pem','public.pem','key-id.txt')){Assert-Protected (Join-Path $dir $name)}
}else{
    # Confirm NTFS child ACL inheritance before generating any private material.
    $probe=Join-Path $dir ('acl-probe-'+[Guid]::NewGuid().ToString('N'))
    try{
        $stream=[IO.File]::Open($probe,[IO.FileMode]::CreateNew,[IO.FileAccess]::Write,[IO.FileShare]::None)
        $stream.Dispose()
        Assert-Protected $probe
    }finally{if(Test-Path -LiteralPath $probe){Remove-Item -LiteralPath $probe -Force}}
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
    # Diagnostics are confined to disposable hosted CI; no publisher material
    # or passphrase is ever logged during a real key ceremony.
    if($FixturePassphrase){
        $fixtureLog=Join-Path $env:RUNNER_TEMP ('pos-key-fixture-log-'+[Guid]::NewGuid().ToString('N')+'.txt')
        try{
            $result=Invoke-PosNative -Exe $php -Arguments $arguments -InputText ($first+"\n"+$second+"\n") -TimeoutSeconds 120 -AllowFailure -LogFile $fixtureLog
            if($result.ExitCode -ne 0){
                $diagnostic=Get-Content -LiteralPath $fixtureLog | Where-Object {$_ -match '^POS signing key operation rejected: [A-Za-z0-9 .,;:()_/-]+
    foreach($name in @('private.pem','public.pem','key-id.txt')){Assert-Protected (Join-Path $dir $name)}
    $result.Output
}finally{$first=$null;$second=$null;$one=$null;$two=$null;$env:POS_UPDATE_KEY_WIN_ACL_VERIFIED=$old}
} | Select-Object -First 1
                if($diagnostic){throw $diagnostic}
                throw "Disposable publisher key command failed (exit $($result.ExitCode)); no safe diagnostic."
            }
        }finally{if(Test-Path -LiteralPath $fixtureLog){Remove-Item -LiteralPath $fixtureLog -Force}}
    }else{
        $result=Invoke-PosNative -Exe $php -Arguments $arguments -InputText ($first+"\n"+$second+"\n") -TimeoutSeconds 120
    }
    foreach($name in @('private.pem','public.pem','key-id.txt')){Assert-Protected (Join-Path $dir $name)}
    $result.Output
}finally{$first=$null;$second=$null;$one=$null;$two=$null;$env:POS_UPDATE_KEY_WIN_ACL_VERIFIED=$old}
