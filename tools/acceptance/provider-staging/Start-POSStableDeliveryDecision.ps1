#Requires -Version 5.1
#Requires -RunAsAdministrator
[CmdletBinding()]
param(
 [Parameter(Mandatory)][string]$PhpExe,
 [Parameter(Mandatory)][string]$InitialDirectory,
 [Parameter(Mandatory)][string]$PublicDirectory,
 [Parameter(Mandatory)][string]$PayloadDirectory,
 [Parameter(Mandatory)][string]$CandidateDirectory,
 [Parameter(Mandatory)][string]$SignedDirectory,
 [Parameter(Mandatory)][string]$AcceptanceFile,
 [Parameter(Mandatory)][string]$PinsFile,
 [Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{64}$')][string]$ExpectedPinsSha256,
 [Parameter(Mandatory)][ValidatePattern('^[a-z][a-z0-9-]{7,39}$')][string]$CustomerDeviceRef,
 [Parameter(Mandatory)][string]$PlanFile,
 [string]$ExpectedPlanSha256,
 [string]$KeyDirectory,
 [string]$OutputRecord,
 [switch]$ConfirmOneSupervisedDevice
)
Set-StrictMode -Version Latest
$ErrorActionPreference='Stop'
$repo=Split-Path -Parent (Split-Path -Parent (Split-Path -Parent $PSScriptRoot))
$deployment=Join-Path $repo 'tools\deployment'
$tool=Join-Path $deployment 'pos-stable-delivery-decision.php'
Import-Module (Join-Path $deployment 'windows\PosNative.psm1') -Force
. (Join-Path $PSScriptRoot 'PosSupervisedWindowsCommon.ps1')
[void](Assert-SupervisedAccount)
$php=(Resolve-Path -LiteralPath $PhpExe).ProviderPath
function Check-Path([string]$Path,[bool]$Exists,[bool]$Directory){
    $full=[IO.Path]::GetFullPath($Path).TrimEnd([char]'\')
    if($full -cnotmatch '^[A-Za-z]:\\[^<>:"|?*]+$' -or $full.StartsWith($repo+'\',[StringComparison]::OrdinalIgnoreCase) -or $full -match '(?i)\\(?:POSFieldLocal|POSLabLocal|POSFieldBeta|POSClientTrial|POSFinalPilot|OneDrive|Dropbox|Google Drive)(?:\\|$)'){throw 'Use local dedicated offline candidate paths outside installations/repositories and synced folders.'}
    $drive=[IO.DriveInfo]::new([IO.Path]::GetPathRoot($full))
    if($drive.DriveType -notin @([IO.DriveType]::Fixed,[IO.DriveType]::Removable)){throw 'Network custody paths are not accepted.'}
    if((Test-Path -LiteralPath $full) -ne $Exists){throw 'Expected existing input/new output path.'}
    $item=Get-Item -LiteralPath $(if($Exists){$full}else{Split-Path -Parent $full}) -Force
    if($item.PSIsContainer -ne $(if($Exists){$Directory}else{$true}) -or ($item.Attributes -band [IO.FileAttributes]::ReparsePoint)){throw 'Unexpected or linked local candidate path.'}
    $parent=if($item.PSIsContainer){$item}else{$item.Directory}
    while($parent){
        if($parent -isnot [IO.DirectoryInfo] -or ($parent.Attributes -band [IO.FileAttributes]::ReparsePoint) -or (Test-Path -LiteralPath (Join-Path $parent.FullName '.git')) -or (Test-Path -LiteralPath (Join-Path $parent.FullName 'control\installed.json'))){throw 'Unsafe candidate ancestor.'}
        $parent=$parent.Parent
    }
    return $full
}

$initial=Check-Path $InitialDirectory $true $true
$pub=Check-Path $PublicDirectory $true $true
$payload=Check-Path $PayloadDirectory $true $true
$candidate=Check-Path $CandidateDirectory $true $true
$signed=Check-Path $SignedDirectory $true $true
$acceptance=Check-Path $AcceptanceFile $true $false
$pinFile=Check-Path $PinsFile $true $false
[void](Assert-SupervisedFile $pinFile $ExpectedPinsSha256)
$plan=Check-Path $PlanFile ([bool]$ConfirmOneSupervisedDevice) $false
$pins=Get-Content -LiteralPath $pinFile -Raw|ConvertFrom-Json
$publicReceipt=Assert-SupervisedFile (Join-Path $signed 'SUPERVISED-SIGNING-PUBLIC.json') $pins.signing
$w=Get-Content -LiteralPath $publicReceipt -Raw|ConvertFrom-Json
$exe=Assert-SupervisedFile (Join-Path $signed 'epro-POS-Setup.exe') $w.signed_exe_sha256
$cer=Assert-SupervisedFile (Join-Path $signed 'epro-POS-Supervised-Public.cer') $w.certificate_der_sha256
$cert=Get-SupervisedPublicCert $cer $w.certificate_der_sha256 $w.certificate_thumbprint
try{Assert-SupervisedTrustAbsent $cert.Thumbprint;Assert-SupervisedSignature $exe $cert.Thumbprint $w.certificate_der_sha256 $false}finally{$cert.Dispose()}
$common=@($initial,$pub,$payload,$candidate,$signed,$acceptance,$pinFile,$ExpectedPinsSha256)
if(-not $ConfirmOneSupervisedDevice){
    if($ExpectedPlanSha256 -or $KeyDirectory -or $OutputRecord){throw 'Prepare separately; no signing keys or output record for review plan creation.'}
    (Invoke-PosNative -Exe $php -Arguments (@($tool,'prepare')+$common+@($CustomerDeviceRef,$plan)) -TimeoutSeconds 240).Output
    return
}
if($ExpectedPlanSha256 -cnotmatch '^[a-f0-9]{64}$' -or -not $KeyDirectory -or -not $OutputRecord){throw 'Exact independently reviewed plan and distinct custody/output required.'}
$keys=Check-Path $KeyDirectory $true $true
$out=Check-Path $OutputRecord $false $false
foreach($p in @($initial,$pub,$payload,$candidate,$signed,(Split-Path -Parent $plan),(Split-Path -Parent $out))){
 if($p -ieq $keys -or $p.StartsWith($keys+'\',[StringComparison]::OrdinalIgnoreCase) -or $keys.StartsWith($p+'\',[StringComparison]::OrdinalIgnoreCase)){throw 'Private custody must remain separate.'}
}
$sid=[Security.Principal.WindowsIdentity]::GetCurrent().User.Value
function VerifyProtected([string]$Path,[bool]$Directory){
    $item=Get-Item -LiteralPath $Path -Force
    if($item.PSIsContainer -ne $Directory -or ($item.Attributes -band [IO.FileAttributes]::ReparsePoint)){throw 'Private custody entry is unsafe.'}
    $acl=Get-Acl -LiteralPath $Path
    if($acl.GetOwner([Security.Principal.SecurityIdentifier]).Value -notin @($sid,'S-1-5-18','S-1-5-32-544') -or ($Directory -and -not $acl.AreAccessRulesProtected)){throw 'Unexpected private custody owner or DACL.'}
    $full=@()
    foreach($ace in $acl.GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier])){
        if($ace.AccessControlType -ne [Security.AccessControl.AccessControlType]::Allow -or $ace.IdentityReference.Value -notin @($sid,'S-1-5-18')){throw 'Unexpected private custody permission.'}
        if(($ace.FileSystemRights -band [Security.AccessControl.FileSystemRights]::FullControl) -eq [Security.AccessControl.FileSystemRights]::FullControl -and
            (-not $Directory -or (($ace.InheritanceFlags -band [Security.AccessControl.InheritanceFlags]::ObjectInherit) -and ($ace.InheritanceFlags -band [Security.AccessControl.InheritanceFlags]::ContainerInherit))) -and
            $ace.PropagationFlags -eq [Security.AccessControl.PropagationFlags]::None){$full+=$ace.IdentityReference.Value}
    }
    foreach($id in @($sid,'S-1-5-18')){if($id -notin $full){throw 'Missing protected role access.'}}
}
VerifyProtected $keys $true
$roles=@('reviewer','owner')
foreach($role in $roles){
    VerifyProtected (Join-Path $keys $role) $true
    foreach($name in @('private.pem','public.pem','key-id.txt')){VerifyProtected (Join-Path $keys "$role\$name") $false}
}

[void](Assert-SupervisedFile $plan $ExpectedPlanSha256)
$v=Get-Content -LiteralPath $plan -Raw|ConvertFrom-Json
if($v.customer_device_ref -cne $CustomerDeviceRef -or $v.scope -cne 'one-supervised-customer-device' -or $v.facts.signed_exe_sha256 -ine $w.signed_exe_sha256 -or $v.public_publisher -or $v.publication_authorized){throw 'Exact local approval plan does not match requested one-device scope.'}
Write-Host ($v|ConvertTo-Json -Depth 15)
if((Read-Host 'Reviewer: type REVIEW-DELIVERY to attest exact physical acceptance evidence') -cne 'REVIEW-DELIVERY'){throw 'Reviewer did not approve.'}
if((Read-Host 'Owner: type ONE-SUPERVISED-DEVICE to approve only this exact signed EXE on this one referenced customer device') -cne 'ONE-SUPERVISED-DEVICE'){throw 'Owner did not approve.'}
$values=New-Object 'System.Collections.Generic.List[string]'
try{
 foreach($role in $roles){
   $secure=Read-Host "$role independent local passphrase" -AsSecureString
   $plain=[Net.NetworkCredential]::new('',$secure).Password
   $len=[Text.Encoding]::UTF8.GetByteCount($plain)
   if($len -lt 16 -or $len -gt 128 -or $plain -match '[\x00-\x1f\x7f]'){throw 'Invalid local signing passphrase.'}
   $values.Add($plain);$plain=$null;$secure=$null
 }
 $inputText=($values -join "`n")+"`n"
 $result=(Invoke-PosNative -Exe $php -Arguments (@($tool,'sign')+$common+@($plan,$ExpectedPlanSha256,$keys,$out,'--confirm-one-supervised-device')) -InputText $inputText -TimeoutSeconds 300).Output
 $p=$result|ConvertFrom-Json
 if($p.state -cne 'one_supervised_customer_delivery_record_verified' -or $p.customer_device_ref -cne $CustomerDeviceRef -or $p.signed_exe_sha256 -ine $w.signed_exe_sha256 -or $p.public_publisher -or $p.publication_authorized -or -not $p.approved_for_one_supervised_install){throw 'Local delivery approval not confirmed.'}
 [void](Assert-SupervisedFile $out $p.record_sha256)
 $result
}finally{$inputText=$null;$plain=$null;$secure=$null;$values.Clear()}
