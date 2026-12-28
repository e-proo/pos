#Requires -Version 5.1
<# Technician-only local CA custody. No live network, service, or trust-store changes.
   Run exclusively on the owner's offline signing computer, never on the customer's cashier. #>
[CmdletBinding(DefaultParameterSetName='Create')]
param(
    [Parameter(Mandatory,ParameterSetName='Create')][switch]$Create,
    [Parameter(Mandatory,ParameterSetName='Sign')][switch]$Sign,
    [Parameter(Mandatory)][string]$PhpExe,
    [string]$PhpIni,
    [string]$VaultRoot=(Join-Path $env:LOCALAPPDATA 'POS-Offline-Shop-CA'),
    [Parameter(Mandatory)][ValidatePattern('^[A-Za-z0-9][A-Za-z0-9_-]{1,39}$')][string]$StoreId,
    [Parameter(Mandatory,ParameterSetName='Sign')][string]$Csr,
    [Parameter(Mandatory,ParameterSetName='Sign')][ValidatePattern('^[a-fA-F0-9]{64}$')][string]$ExpectedCsrSha256,
    [Parameter(Mandatory,ParameterSetName='Sign')][ValidatePattern('^[a-fA-F0-9]{64}$')][string]$ExpectedCaSha256,
    [Parameter(Mandatory,ParameterSetName='Sign')][string]$Ip,
    [Parameter(Mandatory,ParameterSetName='Sign')][string]$OutputDirectory,
    [Parameter(Mandatory)][switch]$ConfirmOfflineCAHost,
    [Parameter(Mandatory)][switch]$ConfirmCustomerApproval,
    [Security.SecureString]$Passphrase
)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
if(-not($Create -or $Sign) -or -not $ConfirmOfflineCAHost -or -not $ConfirmCustomerApproval){throw 'Explicit offline CA custody and shop-owner approval required.'}
$sid=[Security.Principal.WindowsIdentity]::GetCurrent().User
$system=[Security.Principal.SecurityIdentifier]::new('S-1-5-18')
function LocalPath([string]$Path){
    $full=[IO.Path]::GetFullPath($Path)
    if($full -notmatch '^[A-Za-z]:\\'){throw 'Use a local NTFS path.'}
    $drive=[IO.DriveInfo]::new([IO.Path]::GetPathRoot($full))
    if($drive.DriveFormat -ne 'NTFS' -or $drive.DriveType -notin @([IO.DriveType]::Fixed,[IO.DriveType]::Removable)){throw 'An offline local NTFS volume is required.'}
    $probe=$full
    while($probe){
        if(Test-Path -LiteralPath $probe){
            if((Get-Item -LiteralPath $probe -Force).Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'Refusing a link or junction in the custody path.'}
        }
        $parent=Split-Path -Parent $probe
        if(-not $parent -or $parent -eq $probe){break};$probe=$parent
    }
    $full
}
function PlainFile([string]$Path){
    $full=LocalPath $Path;$item=Get-Item -LiteralPath $full -Force
    if($item.PSIsContainer -or $item.LinkType){throw 'Expected an ordinary file.'}
    $full
}
function Hash([string]$Path){(Get-FileHash -LiteralPath (PlainFile $Path) -Algorithm SHA256).Hash.ToLowerInvariant()}
function AssertPrivate([string]$Path){
    $acl=Get-Acl -LiteralPath (LocalPath $Path)
    if($acl.GetOwner([Security.Principal.SecurityIdentifier]).Value -notin @($sid.Value,$system.Value,'S-1-5-32-544')){throw 'Unexpected CA custody owner.'}
    foreach($rule in $acl.GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier])){
        if($rule.AccessControlType -ne 'Allow' -or $rule.IdentityReference.Value -notin @($sid.Value,$system.Value)){throw 'CA custody ACL is not restricted to this operator and SYSTEM.'}
    }
}
function AssertOutsideVault([string]$Path,[string]$Vault){
    if($Path.Equals($Vault,[StringComparison]::OrdinalIgnoreCase) -or $Path.StartsWith($Vault.TrimEnd('\')+'\',[StringComparison]::OrdinalIgnoreCase)){throw 'Public transfer files must be outside the private CA vault.'}
}
$vault=LocalPath $VaultRoot
# A vault is private data, never a folder of a POS installation, even in an administrator session.
$probe=$vault
while($probe){
    if(Test-Path -LiteralPath (Join-Path $probe 'control\installed.json')){throw 'Do not retain CA custody inside a POS installation.'}
    $parent=Split-Path -Parent $probe;if(-not $parent -or $parent -eq $probe){break};$probe=$parent
}
if(-not(Test-Path -LiteralPath $vault)){
    if(-not $Create){throw 'Existing offline CA vault required for signing.'}
    if(-not(Test-Path -LiteralPath (Split-Path -Parent $vault) -PathType Container)){throw 'CA vault parent must already exist.'}
    [void](New-Item -ItemType Directory -Path $vault)
    $acl=[Security.AccessControl.DirectorySecurity]::new();$acl.SetAccessRuleProtection($true,$false);$acl.SetOwner($sid)
    foreach($identity in @($sid,$system)){
        $acl.AddAccessRule([Security.AccessControl.FileSystemAccessRule]::new($identity,'FullControl','ContainerInherit,ObjectInherit','None','Allow'))
    }
    Set-Acl -LiteralPath $vault -AclObject $acl
}
if(-not(Test-Path -LiteralPath $vault -PathType Container)){throw 'Invalid CA vault.'}
if(-not(Get-Acl -LiteralPath $vault).AreAccessRulesProtected){throw 'CA vault inheritance must be protected.'}
AssertPrivate $vault
$ca=Join-Path $vault $StoreId
$windows=Split-Path -Parent $PSScriptRoot;$deployment=Split-Path -Parent $windows
$module=Join-Path $windows 'PosNative.psm1';$cli=Join-Path $deployment 'pos-lan-cert.php';$class=Join-Path $deployment 'PosLanCertificate.php'
# Independently reviewed exact source bytes; do not import a neighboring replacement.
$reviewed=@(
    @($module,'44a30a32176718f45feb006b7260d8f37654c0228edb4708c2c9f9e6c5be4da6'),
    @($cli,'6874aa4f4a5c30d10c3a5d35fe5352c40a40f223f5a012656ebd125e6de0ab8f'),
    @($class,'191348cd4096b3ef849a33b2db57a38baeb03c951402b849c668911db963c365')
)
foreach($entry in $reviewed){if((Hash $entry[0]) -cne $entry[1]){throw 'Offline CA helper source differs from reviewed bytes.'}}
Import-Module $module -Force
$php=PlainFile $PhpExe;$prefix=@()
if($PhpIni){$prefix=@('-c',(PlainFile $PhpIni))}
if($Create){
    if(Test-Path -LiteralPath $ca){throw 'Existing shop CA must not be replaced.'}
    $arguments=$prefix+@($cli,'create-ca',$ca,$StoreId)
}else{
    if(-not(Test-Path -LiteralPath $ca -PathType Container)){throw 'Shop CA not found in offline custody.'}
    AssertPrivate $ca
    foreach($name in @('ca.pem','ca.crt','ca-key.pem')){[void](PlainFile (Join-Path $ca $name));AssertPrivate (Join-Path $ca $name)}
    $publicDer=Join-Path $ca 'ca.crt';$publicPem=Join-Path $ca 'ca.pem'
    $fingerprint=(Hash $publicDer)
    if($fingerprint -ine $ExpectedCaSha256){throw 'Offline shop CA differs from independently recorded fingerprint.'}
    $der=[Convert]::FromBase64String(([IO.File]::ReadAllText($publicPem) -replace '-----BEGIN CERTIFICATE-----|-----END CERTIFICATE-----|\s',''))
    $hasher=[Security.Cryptography.SHA256]::Create()
    try{$pemHash=[BitConverter]::ToString($hasher.ComputeHash($der)).Replace('-','').ToLowerInvariant()}finally{$hasher.Dispose()}
    if($pemHash -cne $fingerprint){throw 'Offline CA PEM and public DER differ.'}
    $csrPath=PlainFile $Csr;AssertOutsideVault $csrPath $vault
    if((Hash $csrPath) -ine $ExpectedCsrSha256){throw 'CSR differs from independently recorded fingerprint.'}
    $octets=@($Ip.Split('.'));if($Ip -notmatch '^\d{1,3}(?:\.\d{1,3}){3}$' -or $octets.Count -ne 4){throw 'Explicit private IPv4 is required.'}
    $octets=@($octets|ForEach-Object{[int]$_})
    if(@($octets|Where-Object{$_ -lt 0 -or $_ -gt 255}).Count -or -not ($octets[0] -eq 10 -or ($octets[0] -eq 172 -and $octets[1] -ge 16 -and $octets[1] -le 31) -or ($octets[0] -eq 192 -and $octets[1] -eq 168))){throw 'Only private IPv4 can be certified.'}
    $out=LocalPath $OutputDirectory;AssertOutsideVault $out $vault
    if(Test-Path -LiteralPath $out){throw 'Public certificate output must be a new folder.'}
    if(-not(Test-Path -LiteralPath (Split-Path -Parent $out) -PathType Container)){throw 'Public output parent must already exist.'}
    [void](New-Item -ItemType Directory -Path $out)
    $serverPem=Join-Path $out 'server.pem'
    $arguments=$prefix+@($cli,'sign',$ca,$csrPath,$StoreId,$Ip,$serverPem)
}
$ownPassphrase=$false;$plain=$null;$pointer=[IntPtr]::Zero
try{
    if($null -eq $Passphrase){$Passphrase=Read-Host 'Offline shop CA passphrase (16+ bytes)' -AsSecureString;$ownPassphrase=$true}
    $pointer=[Runtime.InteropServices.Marshal]::SecureStringToBSTR($Passphrase)
    $plain=[Runtime.InteropServices.Marshal]::PtrToStringBSTR($pointer)
    $result=(Invoke-PosNative -Exe $php -Arguments $arguments -InputText ($plain+[Environment]::NewLine) -TimeoutSeconds 120).Output|ConvertFrom-Json
}finally{
    if($pointer -ne [IntPtr]::Zero){[Runtime.InteropServices.Marshal]::ZeroFreeBSTR($pointer)}
    $plain=$null
    if($ownPassphrase){$Passphrase.Dispose()}
}
if($Create){
    AssertPrivate $ca
    foreach($name in @('ca.pem','ca.crt','ca-key.pem')){AssertPrivate (Join-Path $ca $name)}
    if($result.private_key_offline -ne $true -or (Hash (Join-Path $ca 'ca.crt')) -ine $result.ca_fingerprint_sha256){throw 'CA creation confirmation failed.'}
    [pscustomobject]@{state='offline_shop_ca_ready';store=$StoreId;ca_fingerprint_sha256=$result.ca_fingerprint_sha256;private_key_offline=$true}|ConvertTo-Json
}else{
    if($result.ip -cne $Ip -or -not(Test-Path -LiteralPath $serverPem -PathType Leaf)){throw 'Server certificate confirmation failed.'}
    Copy-Item -LiteralPath $publicPem -Destination (Join-Path $out 'ca.pem')
    Copy-Item -LiteralPath $publicDer -Destination (Join-Path $out 'ca.crt')
    if((Hash (Join-Path $out 'ca.crt')) -ine $fingerprint -or (Hash $csrPath) -ine $ExpectedCsrSha256){throw 'Public transfer verification failed.'}
    $names=@(Get-ChildItem -LiteralPath $out -Force|ForEach-Object{$_.Name}|Sort-Object)
    if(($names -join ',') -cne 'ca.crt,ca.pem,server.pem'){throw 'Unexpected public certificate output inventory.'}
    [pscustomobject]@{state='public_shop_certificates_ready';store=$StoreId;ip=$Ip;ca_fingerprint_sha256=$fingerprint;csr_sha256=$ExpectedCsrSha256.ToLowerInvariant();server_pem_sha256=(Hash $serverPem);public_directory=$out;private_key_offline=$true}|ConvertTo-Json
}
