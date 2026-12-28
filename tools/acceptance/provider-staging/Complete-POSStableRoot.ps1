#Requires -Version 5.1
<#
Trusted offline publisher workstation only. Independently recover/verify all
encrypted roles, then sign only root metadata with two distinct root keys.
No app or manager signing, release authorization, publication or Windows trust.
#>
[CmdletBinding()]
param(
    [Parameter(Mandatory)][string]$PhpExe,
    [Parameter(Mandatory)][string]$KeyDirectory,
    [Parameter(Mandatory)][string]$PublicDirectory,
    [Parameter(Mandatory)][string]$RecoveryDirectory,
    [Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{64}$')][string]$ExpectedPreparationSha256,
    [Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{64}$')][string]$ExpectedRootPayloadSha256,
    [switch]$ConfirmIndependentRecoveryStorage,
    [switch]$ConfirmStableRootOnly,
    [switch]$VerifyExistingRecovery,
    [SecureString]$FixturePassphrase
)
Set-StrictMode -Version Latest
$ErrorActionPreference='Stop'
if($env:OS -ne 'Windows_NT' -or -not $ConfirmStableRootOnly -or -not $ConfirmIndependentRecoveryStorage){throw 'Explicit offline Stable root-only authorization and independently protected recovery media required.'}
$repo=Split-Path -Parent (Split-Path -Parent (Split-Path -Parent $PSScriptRoot))
$deployment=Join-Path $repo 'tools\deployment'
$keyTool=Join-Path $deployment 'windows\New-PosPublisherKey.ps1'
$trustTool=Join-Path $deployment 'pos-update-trust.php'
$keys=[IO.Path]::GetFullPath($KeyDirectory).TrimEnd([char]'\')
$public=[IO.Path]::GetFullPath($PublicDirectory).TrimEnd([char]'\')
$recovery=[IO.Path]::GetFullPath($RecoveryDirectory).TrimEnd([char]'\')
$roles=@('root-a','root-b','root-c','catalog','package','reviewer','owner','app-publisher')
function Hash([string]$Path){return (Get-FileHash -LiteralPath $Path -Algorithm SHA256).Hash.ToLowerInvariant()}
function Assert-Path([string]$Path,[bool]$Existing){
    if($Path -cnotmatch '^[A-Za-z]:\\[^<>:"|?*]+$' -or ($Path.StartsWith($repo+'\',[StringComparison]::OrdinalIgnoreCase)) -or $Path -match '(?i)\\(?:POSFieldLocal|POSLabLocal|POSFieldBeta|POSClientTrial|POSFinalPilot|OneDrive|Dropbox|Google Drive)(?:\\|$)'){throw 'Use dedicated offline custody paths outside installations, repositories and synced folders.'}
    if((Test-Path -LiteralPath $Path) -ne $Existing){throw 'Expected new or existing dedicated directory only.'}
    $drive=[IO.DriveInfo]::new([IO.Path]::GetPathRoot($Path))
    if($drive.DriveType -notin @([IO.DriveType]::Fixed,[IO.DriveType]::Removable)){throw 'Network recovery media are not accepted.'}
    $parent=Get-Item -LiteralPath $(if($Existing){$Path}else{Split-Path -Parent $Path}) -Force
    while($parent){
        if($parent -isnot [IO.DirectoryInfo] -or ($parent.Attributes -band [IO.FileAttributes]::ReparsePoint) -or (Test-Path -LiteralPath (Join-Path $parent.FullName '.git')) -or (Test-Path -LiteralPath (Join-Path $parent.FullName 'control\installed.json'))){throw 'Unsafe directory or linked/repository/POS ancestor.'}
        $parent=$parent.Parent
    }
}
$all=@($keys,$public,$recovery)
for($i=0;$i -lt $all.Count;$i++){
    for($j=$i+1;$j -lt $all.Count;$j++){
        if($all[$i] -ieq $all[$j] -or $all[$i].StartsWith($all[$j]+'\',[StringComparison]::OrdinalIgnoreCase) -or $all[$j].StartsWith($all[$i]+'\',[StringComparison]::OrdinalIgnoreCase)){throw 'Separate non-nested primary, public and recovery directories required.'}
    }
}
Assert-Path $keys $true;Assert-Path $public $true;Assert-Path $recovery ([bool]$VerifyExistingRecovery)
if($FixturePassphrase){
    if($env:GITHUB_ACTIONS -cne 'true' -or -not $env:RUNNER_TEMP -or @($all|Where-Object {-not $_.StartsWith($env:RUNNER_TEMP+'\',[StringComparison]::OrdinalIgnoreCase)}).Count){throw 'Synthetic fixture mode restricted to hosted CI temporary directories.'}
}else{
    $primaryDrive=[IO.Path]::GetPathRoot($keys);$recoveryDrive=[IO.Path]::GetPathRoot($recovery)
    if($primaryDrive -ieq $recoveryDrive){throw 'Recovery copy must be on independent protected physical media.'}
    # Windows drive letters are not proof of physical separation; fail closed
    # if the underlying disk identities cannot independently be established.
    $primaryDisk=@(Get-Partition -DriveLetter $primaryDrive.Substring(0,1) -ErrorAction Stop)
    $recoveryDisk=@(Get-Partition -DriveLetter $recoveryDrive.Substring(0,1) -ErrorAction Stop)
    if($primaryDisk.Count -ne 1 -or $recoveryDisk.Count -ne 1 -or $primaryDisk[0].DiskNumber -eq $recoveryDisk[0].DiskNumber){throw 'Separate physical recovery disk not confirmed.'}
}
$php=(Resolve-Path -LiteralPath $PhpExe).ProviderPath
Import-Module (Join-Path $deployment 'windows\PosNative.psm1') -Force
$sid=[Security.Principal.WindowsIdentity]::GetCurrent().User
$system=[Security.Principal.SecurityIdentifier]::new('S-1-5-18')
$allowed=@($sid.Value,$system.Value)
$allowedOwners=@($allowed)+@('S-1-5-32-544')
function New-ProtectedDirectory([string]$Path){
    if(Test-Path -LiteralPath $Path){throw 'Never overwrite custody/recovery paths.'}
    [void](New-Item -ItemType Directory -Path $Path)
    $acl=[Security.AccessControl.DirectorySecurity]::new()
    $acl.SetOwner($sid);$acl.SetAccessRuleProtection($true,$false)
    foreach($id in @($sid,$system)){
        $ace=[Security.AccessControl.FileSystemAccessRule]::new($id,[Security.AccessControl.FileSystemRights]::FullControl,([Security.AccessControl.InheritanceFlags]::ContainerInherit -bor [Security.AccessControl.InheritanceFlags]::ObjectInherit),[Security.AccessControl.PropagationFlags]::None,[Security.AccessControl.AccessControlType]::Allow)
        $acl.AddAccessRule($ace)
    }
    Set-Acl -LiteralPath $Path -AclObject $acl
}
function Assert-Protected([string]$Path,[bool]$Directory){
    $item=Get-Item -LiteralPath $Path -Force
    if($item.PSIsContainer -ne $Directory -or ($item.Attributes -band [IO.FileAttributes]::ReparsePoint)){throw 'Unsafe protected custody entry.'}
    $acl=Get-Acl -LiteralPath $Path
    if($acl.GetOwner([Security.Principal.SecurityIdentifier]).Value -notin $allowedOwners -or ($Directory -and -not $acl.AreAccessRulesProtected)){throw 'Unprotected custody owner or directory DACL.'}
    $full=@()
    foreach($rule in $acl.GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier])){
        if($rule.AccessControlType -ne [Security.AccessControl.AccessControlType]::Allow -or $rule.IdentityReference.Value -notin $allowed){throw 'Unexpected custody ACL trustee or deny rule.'}
        if(($rule.FileSystemRights -band [Security.AccessControl.FileSystemRights]::FullControl) -eq [Security.AccessControl.FileSystemRights]::FullControl -and
            (-not $Directory -or (($rule.InheritanceFlags -band [Security.AccessControl.InheritanceFlags]::ObjectInherit) -and ($rule.InheritanceFlags -band [Security.AccessControl.InheritanceFlags]::ContainerInherit))) -and
            $rule.PropagationFlags -eq [Security.AccessControl.PropagationFlags]::None){$full+=$rule.IdentityReference.Value}
    }
    foreach($id in $allowed){if($id -notin $full){throw 'Required protected custody access missing.'}}
}
function Assert-PublicRegular([string]$Path){
    $item=Get-Item -LiteralPath $Path -Force
    if($item.PSIsContainer -or ($item.Attributes -band [IO.FileAttributes]::ReparsePoint)){throw 'Unsafe public custody file.'}
}
function Assert-OnlyNames([string]$Path,[string[]]$Expected){
    if((@(Get-ChildItem -LiteralPath $Path -Force|ForEach-Object Name|Sort-Object)-join '|') -cne (@($Expected|Sort-Object)-join '|')){throw 'Unexpected custody inventory.'}
}
Assert-Protected $keys $true
Assert-OnlyNames $keys $roles
$receiptPath=Join-Path $public 'custody-public.json';$payload=Join-Path $public 'root-payload.json';$rootOut=Join-Path $public 'root.json'
foreach($item in @($receiptPath,$payload)){Assert-PublicRegular $item}
foreach($name in @('root.json','root-sha.txt','stable-root-public.json')){if(Test-Path -LiteralPath (Join-Path $public $name)){throw 'Never overwrite Stable root output.'}}
if((Hash $receiptPath) -cne $ExpectedPreparationSha256 -or (Hash $payload) -cne $ExpectedRootPayloadSha256){throw 'Independent prepared custody pins mismatch.'}
$r=[IO.File]::ReadAllText($receiptPath)|ConvertFrom-Json
$ids=$r.public_key_ids
if($r.state -cne 'owner_stable_custody_prepared' -or $r.commercial_approved -ne $false -or $r.root_signed -ne $false -or $r.offline_copy_verified -ne $false -or $r.encrypted_keypairs_verified -ne 8 -or $r.root_threshold -ne 2 -or $r.root_key_count -ne 3 -or $r.root_payload_sha256 -cne $ExpectedRootPayloadSha256 -or @($ids.PSObject.Properties).Count -ne 8){throw 'Prepared custody receipt invalid.'}
$m=[IO.File]::ReadAllText($payload)|ConvertFrom-Json
$rootIds=@($ids.'root-a',$ids.'root-b',$ids.'root-c')
if($m.domain -cne 'stable' -or $m.version -ne 1 -or $m.roles.root.threshold -ne 2 -or @($m.roles.root.keyids).Count -ne 3 -or (@($m.roles.root.keyids|Sort-Object)-join '|') -cne (@($rootIds|Sort-Object)-join '|') -or $m.roles.catalog.threshold -ne 1 -or @($m.roles.catalog.keyids).Count -ne 1 -or $m.roles.catalog.keyids[0] -cne $ids.catalog -or $m.roles.package.threshold -ne 1 -or @($m.roles.package.keyids).Count -ne 1 -or $m.roles.package.keyids[0] -cne $ids.package){throw 'Stable 2-of-3 root blueprint mismatch.'}
$allIds=@()
foreach($role in $roles){
    if($ids.$role -cnotmatch '^[a-f0-9]{64}$' -or $ids.$role -in $allIds){throw 'Distinct Stable key identity required.'}
    $allIds+=$ids.$role
    $roleDir=Join-Path $keys $role;Assert-Protected $roleDir $true
    Assert-OnlyNames $roleDir @('private.pem','public.pem','key-id.txt')
    foreach($name in @('private.pem','public.pem','key-id.txt')){Assert-Protected (Join-Path $roleDir $name) $false}
    $pubFile=Join-Path $public "$role.pem";Assert-PublicRegular $pubFile
    if((Hash $pubFile) -cne $ids.$role -or (Hash (Join-Path $roleDir 'public.pem')) -cne $ids.$role){throw 'Custody public key fingerprint mismatch.'}
    if(-not [IO.File]::ReadAllText((Join-Path $roleDir 'key-id.txt')).Trim().Equals($ids.$role,[StringComparison]::Ordinal)){throw 'Custody key identity file mismatch.'}
}
$oldConf=$env:OPENSSL_CONF;$oldPass=$env:POS_UPDATE_SIGNING_PASSPHRASE
try{
    if(-not $env:OPENSSL_CONF){
        $conf=Join-Path (Split-Path -Parent $php) 'extras\ssl\openssl.cnf'
        if(Test-Path -LiteralPath $conf -PathType Leaf){$env:OPENSSL_CONF=$conf}
    }
    if($env:OPENSSL_CONF -and -not(Test-Path -LiteralPath $env:OPENSSL_CONF -PathType Leaf)){throw 'Configured OpenSSL configuration is missing.'}
    if(-not $VerifyExistingRecovery){New-ProtectedDirectory $recovery}
    Assert-Protected $recovery $true
    foreach($role in $roles){
        $origin=Join-Path $keys $role;$copy=Join-Path $recovery $role
        if(-not $VerifyExistingRecovery){
            New-ProtectedDirectory $copy
            foreach($name in @('private.pem','public.pem','key-id.txt')){[IO.File]::Copy((Join-Path $origin $name),(Join-Path $copy $name),$false)}
        }
        Assert-Protected $copy $true;Assert-OnlyNames $copy @('private.pem','public.pem','key-id.txt')
        foreach($name in @('private.pem','public.pem','key-id.txt')){
            $a=Join-Path $origin $name;$b=Join-Path $copy $name
            Assert-Protected $a $false;Assert-Protected $b $false
            if((Hash $a) -cne (Hash $b)){throw 'Independent recovery copy bytes differ.'}
        }
        Write-Host "Unlock and verify independent recovery copy of $role (not a new passphrase)."
        $keyArgs=@{PhpExe=$php;KeyDirectory=$copy;ConfirmOfflineProtectedStorage=$true;VerifyExisting=$true}
        if($FixturePassphrase){$keyArgs.FixturePassphrase=$FixturePassphrase}
        $verified=(& $keyTool @keyArgs|Out-String)|ConvertFrom-Json
        if($verified.state -cne 'encrypted_pair_verified' -or $verified.private_key_printed -or $verified.public_key_id -cne $ids.$role){throw 'Independent recovery role verification failed.'}
    }
    Assert-OnlyNames $recovery $roles
    # Only after all recovery key challenges passed, sign root metadata with
    # root-a and root-b. Root-c remains unused in this ceremony.
    if((Hash $payload) -cne $ExpectedRootPayloadSha256){throw 'Public root blueprint changed.'}
    $stage=Join-Path $public ('.root-sign-'+[guid]::NewGuid().ToString('N'))
    [void](New-Item -ItemType Directory -Path $stage)
    $first=Join-Path $stage 'one-signature.json';$final=Join-Path $stage 'two-signatures.json'
    foreach($role in @('root-a','root-b')){
        $keyFile=Join-Path (Join-Path $keys $role) 'private.pem'
        Assert-Protected $keyFile $false
        if((Hash $keyFile) -cne (Hash (Join-Path (Join-Path $recovery $role) 'private.pem'))){throw 'Root key changed since recovery verification.'}
        $secure=if($FixturePassphrase){$FixturePassphrase}else{Read-Host "Root signature $role passphrase" -AsSecureString}
        $plain=[Net.NetworkCredential]::new('',$secure).Password
        if([Text.Encoding]::UTF8.GetByteCount($plain) -lt 16 -or [Text.Encoding]::UTF8.GetByteCount($plain) -gt 128 -or $plain -match '[\x00-\x1f\x7f]'){throw 'Root passphrase invalid.'}
        try{
            $env:POS_UPDATE_SIGNING_PASSPHRASE=$plain
            $signArgs=if($role -ceq 'root-a'){@($trustTool,'sign',$payload,$first,$keyFile)}else{@($trustTool,'cosign',$first,$final,$keyFile)}
            $result=(Invoke-PosNative -Exe $php -Arguments $signArgs).Output|ConvertFrom-Json
            $created=if($role -ceq 'root-a'){$first}else{$final}
            if(-not $result.signed -or (Hash $created) -cne $result.sha256){throw 'Root signature output mismatch.'}
        }finally{$env:POS_UPDATE_SIGNING_PASSPHRASE=$oldPass;$plain=$null;$secure=$null}
    }
    $verifyCode='require $argv[1];try{$s=PosUpdateTrust::bootstrap(PosUpdateTrust::read($argv[2]),$argv[3],"stable",time());echo json_encode($s,JSON_THROW_ON_ERROR);}catch(Throwable $e){exit(55);}'
    $single=Invoke-PosNative -Exe $php -Arguments @('-r',$verifyCode,(Join-Path $deployment 'PosUpdateTrust.php'),$first,(Hash $first)) -AllowFailure
    if($single.ExitCode -ne 55){throw 'Single-signer Stable root was not rejected.'}
    $pin=Hash $final
    $bootstrap=(Invoke-PosNative -Exe $php -Arguments @('-r',$verifyCode,(Join-Path $deployment 'PosUpdateTrust.php'),$final,$pin)).Output|ConvertFrom-Json
    $envRoot=[IO.File]::ReadAllText($final)|ConvertFrom-Json
    $actualPayload=[Convert]::FromBase64String([string]$envRoot.payload)
    $digest=[Security.Cryptography.SHA256]::Create()
    try{$actualPin=([BitConverter]::ToString($digest.ComputeHash($actualPayload))).Replace('-','').ToLowerInvariant()}finally{$digest.Dispose()}
    $signatureIds=@($envRoot.signatures|ForEach-Object key_id|Sort-Object)
    $expectedSignerIds=@($ids.'root-a',$ids.'root-b')|Sort-Object
    if($bootstrap.domain -cne 'stable' -or $bootstrap.root_version -ne 1 -or $bootstrap.root_sha256 -cne $pin -or $actualPin -cne $ExpectedRootPayloadSha256 -or (@($signatureIds)-join '|') -cne (@($expectedSignerIds)-join '|') -or (Hash $receiptPath) -cne $ExpectedPreparationSha256){throw 'Independent Stable bootstrap proof mismatch.'}
    [IO.File]::Move($final,$rootOut)
    [IO.File]::WriteAllText((Join-Path $public 'root-sha.txt'),$pin+[Environment]::NewLine,[Text.UTF8Encoding]::new($false))
    $summary=[ordered]@{state=if($FixturePassphrase){'synthetic_stable_root_verified'}else{'owner_stable_root_custody_ready'};commercial_approved=$false;root_signed=$true;root_sha256=$pin;root_payload_sha256=$ExpectedRootPayloadSha256;preparation_receipt_sha256=$ExpectedPreparationSha256;root_threshold=2;root_key_count=3;single_signer_rejected=$true;public_key_ids=$ids;encrypted_recovery_pairs_verified=8;offline_copy_verified=(-not [bool]$FixturePassphrase);fixture_only=[bool]$FixturePassphrase;expires_at=$m.expires_at;publication_authorized=$false}
    $rootReceipt=Join-Path $public 'stable-root-public.json'
    [IO.File]::WriteAllText($rootReceipt,($summary|ConvertTo-Json -Depth 5),[Text.UTF8Encoding]::new($false))
    $summary['stable_root_receipt_sha256']=Hash $rootReceipt
    Remove-Item -LiteralPath $first -Force;Remove-Item -LiteralPath $stage -Force
    Write-Host 'Keep primary and independent protected recovery roles offline. Do not share any private PEM, passphrase or customer credentials. Root ready is NOT release approval.'
    $summary|ConvertTo-Json -Depth 5
}catch{
    throw 'Stable root custody not confirmed. Never retry by overwriting existing keys or trust; inspect the local state.'
}finally{
    $env:OPENSSL_CONF=$oldConf;$env:POS_UPDATE_SIGNING_PASSPHRASE=$oldPass;$plain=$null;$secure=$null
}
