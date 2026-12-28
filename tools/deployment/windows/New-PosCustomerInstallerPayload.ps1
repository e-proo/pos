#Requires -Version 5.1
<# Developer packager only. Creates an unsigned, verified payload container.
   The eventual Windows-signed envelope must bind the independent inventory.
   Never install POS, create services, activate trust or modify the input tree. #>
[CmdletBinding()]param(
 [Parameter(Mandatory)][string]$DistributionRoot,
 [Parameter(Mandatory)][string]$DistributionInventory,
 [Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{64}$')][string]$ExpectedDistributionInventorySha256,
 [Parameter(Mandatory)][string]$ExpectedRelease,
 [Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{64}$')][string]$ExpectedRuntimeManifestSha256,
 [Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{64}$')][string]$ExpectedPublisherKeySha256,
 [Parameter(Mandatory)][string]$TrustRootFile,
 [Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{64}$')][string]$ExpectedRootSha256,
 [Parameter(Mandatory)][string]$InitialContextFile,
 [Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{64}$')][string]$ExpectedContextSha256,
 [Parameter(Mandatory)][string]$ManagerPackageDirectory,
 [Parameter(Mandatory)][string]$OutputDirectory
)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
Import-Module (Join-Path $PSScriptRoot 'PosInstallerInventory.psm1') -Force
Import-Module (Join-Path $PSScriptRoot 'PosNative.psm1') -Force
$source=(Get-Item -LiteralPath $DistributionRoot -Force).FullName.TrimEnd([char]'\')
[void](Test-PosInstallerPayloadInventory $source $DistributionInventory $ExpectedDistributionInventorySha256)
$expected=@('application','delivery.json','deployment','Install-POS-GUI.cmd','Install-POS-GUI.ps1','Install-POS.ps1','PosInstallerWizard.psm1','publisher-public.pem','README-ar.md','runtime')
$actual=@(Get-ChildItem -LiteralPath $source -Force|ForEach-Object Name|Sort-Object)
if(($actual -join '|') -cne (($expected|Sort-Object) -join '|')){throw 'customer_payload_distribution_shape'}
foreach($dir in @('application','deployment','runtime')){if(-not(Test-Path -LiteralPath (Join-Path $source $dir) -PathType Container)){throw 'customer_payload_distribution_shape'}}
foreach($name in ($expected|Where-Object {$_ -notin @('application','deployment','runtime')})){if(-not(Test-Path -LiteralPath (Join-Path $source $name) -PathType Leaf)){throw 'customer_payload_distribution_shape'}}
foreach($name in @('Install-POS-GUI.ps1','PosInstallerWizard.psm1')){
    $current=Join-Path (Join-Path $PSScriptRoot 'distribution') $name
    if((Get-FileHash -LiteralPath (Join-Path $source $name) -Algorithm SHA256).Hash -cne (Get-FileHash -LiteralPath $current -Algorithm SHA256).Hash){throw 'customer_payload_gui_version_mismatch'}
}
$out=[IO.Path]::GetFullPath($OutputDirectory)
if((Test-Path -LiteralPath $out) -or $out.Equals($source,[StringComparison]::OrdinalIgnoreCase) -or $out.StartsWith($source+'\',[StringComparison]::OrdinalIgnoreCase)){throw 'customer_payload_output_must_be_new'}
$managerSource=(Get-Item -LiteralPath $ManagerPackageDirectory -Force).FullName.TrimEnd([char]'\')
if($out.Equals($managerSource,[StringComparison]::OrdinalIgnoreCase) -or $out.StartsWith($managerSource+'\',[StringComparison]::OrdinalIgnoreCase)){throw 'customer_payload_output_must_be_external'}
$parent=Get-Item -LiteralPath (Split-Path -Parent $out) -Force
if(-not $parent.PSIsContainer){throw 'customer_payload_parent'}
$ancestor=$parent;while($ancestor){if($ancestor.Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'customer_payload_parent'};$ancestor=$ancestor.Parent}
$drive=[IO.DriveInfo]::new([IO.Path]::GetPathRoot($out));if($drive.DriveType -ne [IO.DriveType]::Fixed -or $drive.DriveFormat -ine 'NTFS'){throw 'customer_payload_parent'}
$php=(Get-Command php -CommandType Application -ErrorAction Stop|Select-Object -First 1).Source
$reviewTool=Join-Path (Split-Path -Parent $PSScriptRoot) 'pos-fresh-installer-review.php'
function Review([string]$Dist,[string]$Root,[string]$Context,[string]$Manager){
    $r=(Invoke-PosNative -Exe $php -Arguments @($reviewTool,$Dist,$ExpectedRelease,$ExpectedRuntimeManifestSha256,$ExpectedPublisherKeySha256,$Root,$ExpectedRootSha256,$Context,$ExpectedContextSha256,$Manager)).Output|ConvertFrom-Json
    if($r.state -cne 'fresh_installer_inputs_verified' -or $r.release -cne $ExpectedRelease -or $r.root_sha256 -cne $ExpectedRootSha256 -or $r.context_sha256 -cne $ExpectedContextSha256 -or -not $r.manager.payload_verified -or $r.commercial_approved -ne $false){throw 'customer_payload_review_failed'}
    $r
}
$before=Review $source $TrustRootFile $InitialContextFile $ManagerPackageDirectory
$stage=Join-Path $parent.FullName ('.pos-customer-payload-'+[guid]::NewGuid().ToString('N'))
[void](New-Item -ItemType Directory -Path $stage -ErrorAction Stop)
$payload=Join-Path $stage 'payload'
try{
    [void](New-Item -ItemType Directory -Path $payload)
    foreach($item in Get-ChildItem -LiteralPath $source -Force){Copy-Item -LiteralPath $item.FullName -Destination $payload -Recurse -Force}
    # Before adding anything, insist the copied ordinary distribution matches
    # the same separately reviewed inventory exactly.
    [void](Test-PosInstallerPayloadInventory $payload $DistributionInventory $ExpectedDistributionInventorySha256)
    $brand=Join-Path $PSScriptRoot 'pos-brand.ico'
    if((Get-FileHash -LiteralPath $brand -Algorithm SHA256).Hash -ine '0defc05d61a8f26bf19493656bf33be727daa52a74184aebc979cf44367902b0'){throw 'customer_payload_brand_icon_invalid'}
    Copy-Item -LiteralPath $brand -Destination (Join-Path $payload 'pos-brand.ico')
    $trust=Join-Path $payload 'initial-trust';$manager=Join-Path $payload 'initial-manager'
    [void](New-Item -ItemType Directory -Path $trust,$manager)
    Copy-Item -LiteralPath $TrustRootFile -Destination (Join-Path $trust 'root.json')
    Copy-Item -LiteralPath $InitialContextFile -Destination (Join-Path $trust 'context.json')
    foreach($name in @('catalog.json','package.json','manifest.json','release.zip')){Copy-Item -LiteralPath (Join-Path $ManagerPackageDirectory $name) -Destination (Join-Path $manager $name)}
    $after=Review $payload (Join-Path $trust 'root.json') (Join-Path $trust 'context.json') $manager
    if(($before|ConvertTo-Json -Depth 10 -Compress) -cne ($after|ConvertTo-Json -Depth 10 -Compress)){throw 'customer_payload_review_changed'}
    foreach($name in @('PosFreshManagerPreflight.php','pos-fresh-manager-preflight.php','PosFreshInstallerReview.php','pos-fresh-installer-review.php')){
        $target=Join-Path (Join-Path $payload 'deployment') $name
        if(Test-Path -LiteralPath $target){throw 'customer_payload_reviewer_collision'}
        Copy-Item -LiteralPath (Join-Path (Split-Path -Parent $PSScriptRoot) $name) -Destination $target
    }
    foreach($pair in @(@((Join-Path (Join-Path $PSScriptRoot 'distribution') 'PosPreparedInstaller.psm1'),'PosPreparedInstaller.psm1'),@((Join-Path $PSScriptRoot 'PosInstallerInventory.psm1'),'PosInstallerInventory.psm1'))){
        $target=Join-Path $payload $pair[1]
        if(Test-Path -LiteralPath $target){throw 'customer_payload_reviewer_collision'}
        Copy-Item -LiteralPath $pair[0] -Destination $target
    }
    $profile=[ordered]@{format=1;kind='pos-customer-installer-inputs';source_inventory_sha256=$ExpectedDistributionInventorySha256;review=$after;windows_signing_completed=$false;commercial_approved=$false}
    [IO.File]::WriteAllText((Join-Path $payload 'customer-payload.json'),($profile|ConvertTo-Json -Depth 12 -Compress),[Text.UTF8Encoding]::new($false))
    $profilePin=(Get-FileHash -LiteralPath (Join-Path $payload 'customer-payload.json') -Algorithm SHA256).Hash.ToLowerInvariant()
    $finalInventory=Join-Path $stage 'payload.inventory.json'
    $final=New-PosInstallerPayloadInventory $payload $finalInventory
    [void](Test-PosInstallerPayloadInventory $payload $finalInventory $final.manifest_sha256)
    [void](Test-PosInstallerPayloadInventory $source $DistributionInventory $ExpectedDistributionInventorySha256)
    # A single no-overwrite rename publishes both payload and inventory.
    [IO.Directory]::Move($stage,$out)
    [void](Test-PosInstallerPayloadInventory (Join-Path $out 'payload') (Join-Path $out 'payload.inventory.json') $final.manifest_sha256)
    [pscustomobject]@{state='customer_payload_prepared';release=$ExpectedRelease;domain=$after.domain;expected_schema=$after.expected_schema;manager_release=$after.manager.manager_id;inventory_sha256=$final.manifest_sha256;profile_sha256=$profilePin;files=$final.files;total_bytes=$final.total_bytes;windows_signing_completed=$false;installed=$false;commercial_approved=$false}|ConvertTo-Json -Compress
}finally{
    if(Test-Path -LiteralPath $stage){
        # Never recursively clean a staging tree unless a complete safe path
        # walk succeeds. If abnormal links/streams exist, retain for review.
        try{[void](Get-PosInstallerPayloadInventory $stage);Remove-Item -LiteralPath $stage -Recurse -Force}catch{Write-Warning 'Isolated unconfirmed payload retained for inspection.'}
    }
}
