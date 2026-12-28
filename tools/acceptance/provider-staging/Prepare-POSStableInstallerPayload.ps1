#Requires -Version 5.1
<# Build-only owner technician tool. It uses already signed Stable product inputs and only
   the previously reviewed runtime from the original distribution. Never install or trust Windows. #>
[CmdletBinding()]param(
 [Parameter(Mandatory)][string]$OriginalRuntimeZip,
 [Parameter(Mandatory)][string]$SignedApplicationDirectory,
 [Parameter(Mandatory)][string]$ExpectedApplicationId,
 [Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{64}$')][string]$ExpectedApplicationArchiveSha256,
 [Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{64}$')][string]$ExpectedApplicationManifestSha256,
 [Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{64}$')][string]$ExpectedApplicationSignatureSha256,
 [Parameter(Mandatory)][string]$PublisherPublicKey,
 [Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{64}$')][string]$ExpectedPublisherKeySha256,
 [Parameter(Mandatory)][string]$TrustRootFile,
 [Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{64}$')][string]$ExpectedRootSha256,
 [Parameter(Mandatory)][string]$ManagerPackageDirectory,
 [Parameter(Mandatory)][string]$ExpectedManagerRelease,
 [Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{64}$')][string]$ExpectedManagerArchiveSha256,
 [Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{64}$')][string]$ExpectedManagerManifestSha256,
 [Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{64}$')][string]$ExpectedManagerPackageSha256,
 [Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{64}$')][string]$ExpectedManagerCatalogSha256,
 [Parameter(Mandatory)][string]$InitialContextFile,
 [Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{64}$')][string]$ExpectedContextSha256,
 [Parameter(Mandatory)][string]$OutputDirectory
)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
$repo=Split-Path -Parent (Split-Path -Parent (Split-Path -Parent $PSScriptRoot))
$source=Join-Path $repo 'tools\deployment'
function Hash([string]$p){(Get-FileHash -LiteralPath $p -Algorithm SHA256).Hash.ToLowerInvariant()}
function AssertFile([string]$p,[string]$pin){
 $i=Get-Item -LiteralPath $p -Force
 if($i -isnot [IO.FileInfo] -or $i.Attributes -band [IO.FileAttributes]::ReparsePoint -or (Hash $p) -cne $pin){throw 'Exact reviewed input differs.'}
 $parent=$i.Directory
 while($parent){if($parent.Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'Linked input ancestor.'};$parent=$parent.Parent}
}
$kit=Get-Content -LiteralPath (Join-Path $repo 'KIT-MANIFEST.json') -Raw|ConvertFrom-Json
foreach($entry in $kit.files){
 if($entry.path -notmatch '^[a-zA-Z0-9_.\-/]+$' -or @($entry.path.Split('/')|Where-Object {$_ -in @('','.','..')}).Count){throw 'Unsafe kit path.'}
 AssertFile (Join-Path $repo ($entry.path.Replace('/','\'))) $entry.sha256
}
$originalPin='c122808bbf249b42c879e286921550e36e4f285d13327f8dcad116c6c516ffd1'
$runtimePin='b8f225585cf7cb93f4bef9ba6bd2f04fb5c87a7e3e3defa60e468ffda8f3c63d'
AssertFile $OriginalRuntimeZip $originalPin
AssertFile $PublisherPublicKey $ExpectedPublisherKeySha256
AssertFile $TrustRootFile $ExpectedRootSha256
AssertFile $InitialContextFile $ExpectedContextSha256
AssertFile (Join-Path $SignedApplicationDirectory 'release.zip') $ExpectedApplicationArchiveSha256
AssertFile (Join-Path $SignedApplicationDirectory 'manifest.json') $ExpectedApplicationManifestSha256
AssertFile (Join-Path $SignedApplicationDirectory 'manifest.sig') $ExpectedApplicationSignatureSha256
AssertFile (Join-Path $ManagerPackageDirectory 'release.zip') $ExpectedManagerArchiveSha256
AssertFile (Join-Path $ManagerPackageDirectory 'manifest.json') $ExpectedManagerManifestSha256
AssertFile (Join-Path $ManagerPackageDirectory 'package.json') $ExpectedManagerPackageSha256
AssertFile (Join-Path $ManagerPackageDirectory 'catalog.json') $ExpectedManagerCatalogSha256
$app=Get-Content -LiteralPath (Join-Path $SignedApplicationDirectory 'manifest.json') -Raw|ConvertFrom-Json
$mgr=Get-Content -LiteralPath (Join-Path $ManagerPackageDirectory 'manifest.json') -Raw|ConvertFrom-Json
if($app.id -cne $ExpectedApplicationId -or $app.sequence -ne 1 -or $app.id -match '(?i)(?:^|-)(?:beta|lab)(?:-|\.|$)' -or $mgr.id -cne $ExpectedManagerRelease -or $mgr.sequence -ne 1){throw 'Only reviewed neutral initial-generation candidates are accepted.'}
Import-Module (Join-Path $source 'windows\PosInstallerInventory.psm1') -Force
if(Test-Path -LiteralPath $OutputDirectory){throw 'Choose a new output directory.'}
$work=Join-Path $env:USERPROFILE ('epro-POS-Stable-Inputs-'+[guid]::NewGuid().ToString('N'))
[void](New-Item -ItemType Directory -Path $work)
if([IO.Path]::GetFullPath($OutputDirectory).StartsWith($work+'\',[StringComparison]::OrdinalIgnoreCase)){throw 'Output must remain outside the temporary review directory.'}
$origin=Join-Path $work 'original-extract'
Expand-Archive -LiteralPath $OriginalRuntimeZip -DestinationPath $origin
$runtime=Join-Path $origin 'distribution\runtime'
[void](Get-PosInstallerPayloadInventory $runtime)
AssertFile (Join-Path $runtime 'runtime-manifest.json') $runtimePin
# Do not use the old Beta application, key, manager or installer from this ZIP.
$dist=Join-Path $work 'reviewed-stable-distribution'
$meta=& (Join-Path $source 'windows\New-PosOfflineInstaller.ps1') -RuntimeBundle $runtime -RuntimeManifestSha256 $runtimePin -PackageDirectory $SignedApplicationDirectory -PublisherPublicKey $PublisherPublicKey -PublisherKeySha256 $ExpectedPublisherKeySha256 -OutputDirectory $dist|ConvertFrom-Json
if($meta.lab_only -ne $false -or $meta.release -cne $ExpectedApplicationId -or $meta.sequence -ne 1){throw 'Stable distribution identity mismatch.'}
$inventory=Join-Path $work 'distribution.inventory.json'
$created=New-PosInstallerPayloadInventory $dist $inventory
$proof=& (Join-Path $source 'windows\New-PosCustomerInstallerPayload.ps1') -DistributionRoot $dist -DistributionInventory $inventory -ExpectedDistributionInventorySha256 $created.manifest_sha256 -ExpectedRelease $ExpectedApplicationId -ExpectedRuntimeManifestSha256 $runtimePin -ExpectedPublisherKeySha256 $ExpectedPublisherKeySha256 -TrustRootFile $TrustRootFile -ExpectedRootSha256 $ExpectedRootSha256 -InitialContextFile $InitialContextFile -ExpectedContextSha256 $ExpectedContextSha256 -ManagerPackageDirectory $ManagerPackageDirectory -OutputDirectory $OutputDirectory|ConvertFrom-Json
if($proof.domain -cne 'stable' -or $proof.release -cne $ExpectedApplicationId -or $proof.manager_release -cne $ExpectedManagerRelease -or $proof.commercial_approved -or $proof.installed -or $proof.windows_signing_completed){throw 'Stable prepared payload not confirmed.'}
AssertFile $OriginalRuntimeZip $originalPin
try{[void](Get-PosInstallerPayloadInventory $work);Remove-Item -LiteralPath $work -Recurse -Force}catch{Write-Warning 'Prepared payload verified; unique temporary review folder retained for inspection.'}
[ordered]@{state='epro_stable_payload_prepared';domain='stable';commercial_approved=$false;installed=$false;windows_signing_completed=$false;prepared_container=$OutputDirectory;inventory_sha256=$proof.inventory_sha256;profile_sha256=$proof.profile_sha256;manager_release=$proof.manager_release;release=$proof.release;runtime_original_sha256=$originalPin;temporary_review_removed=(-not(Test-Path -LiteralPath $work))}|ConvertTo-Json
