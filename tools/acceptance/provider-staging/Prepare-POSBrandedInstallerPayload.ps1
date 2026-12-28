#Requires -Version 5.1
<# Prepare exact reviewed fresh payload only. No install, sign, certificate trust or service changes. #>
[CmdletBinding()]param(
 [Parameter(Mandatory)][string]$InitialDeliveryDirectory,
 [Parameter(Mandatory)][string]$TrustRootFile,
 [Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{64}$')][string]$ExpectedRootSha256,
 [string]$OriginalZip=(Join-Path (Join-Path $env:USERPROFILE 'Downloads') 'pos-field-installer.zip'),
 [string]$OutputDirectory=(Join-Path $env:USERPROFILE ('POS-Branded-Prepared-'+(Get-Date -Format yyyyMMdd-HHmmss)))
)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
function Hash([string]$p){(Get-FileHash -LiteralPath $p -Algorithm SHA256).Hash.ToLowerInvariant()}
function AssertFile([string]$p,[string]$pin){
 $i=Get-Item -LiteralPath $p -Force
 if($i.PSIsContainer -or $i.Attributes -band [IO.FileAttributes]::ReparsePoint -or (Hash $p) -cne $pin){throw 'Reviewed input file differs.'}
}
$manifest=Get-Content -LiteralPath (Join-Path $PSScriptRoot 'KIT-MANIFEST.json') -Raw|ConvertFrom-Json
foreach($f in $manifest.files){
 if($f.path -notmatch '^[a-zA-Z0-9_.\-/]+$' -or @($f.path.Split('/')|Where-Object {$_ -in @('','.','..')}).Count){throw 'Unsafe kit manifest path.'}
 AssertFile (Join-Path $PSScriptRoot ($f.path.Replace('/','\'))) $f.sha256
}
$zipPin='c122808bbf249b42c879e286921550e36e4f285d13327f8dcad116c6c516ffd1'
$rootPin=$ExpectedRootSha256
$archivePin='2fd2a77fd0a4a730186e8efe7f3311673fa87957754bc65995f5b856d7f005b1'
$managerManifestPin='e50e1094e579c7706bbf0979b0877e91aded76db396e985ae24e915420e31751'
$runtimePin='b8f225585cf7cb93f4bef9ba6bd2f04fb5c87a7e3e3defa60e468ffda8f3c63d'
$publisherPin='0643c7a4708b5a6843389599652b05135f92bdb073e49ccf46eeeb48fd28d0a6'
$release='3.4.5-native-lab-7211bdf108cf3510237f00b70efc01dae921e9d3'
$rootFile=$TrustRootFile
$manager=Join-Path $InitialDeliveryDirectory 'manager-1'
AssertFile $OriginalZip $zipPin;AssertFile $rootFile $rootPin
AssertFile (Join-Path $manager 'release.zip') $archivePin;AssertFile (Join-Path $manager 'manifest.json') $managerManifestPin
$source=Join-Path $PSScriptRoot 'tools\deployment'
Import-Module (Join-Path $source 'windows\PosInstallerInventory.psm1') -Force
$work=Join-Path $env:USERPROFILE ('POS-Branded-Inputs-'+[guid]::NewGuid().ToString('N'))
if(Test-Path -LiteralPath $OutputDirectory){throw 'Choose a new output directory.'}
[void](New-Item -ItemType Directory -Path $work)
if([IO.Path]::GetFullPath($OutputDirectory).StartsWith($work+'\',[StringComparison]::OrdinalIgnoreCase)){throw 'Output must remain outside temporary review directory.'}
$original=Join-Path $work 'original-extract'
# Exact previously reviewed ZIP; never modify or unpack over a preexisting installation.
Expand-Archive -LiteralPath $OriginalZip -DestinationPath $original
$dist=Join-Path $original 'distribution'
[void](Get-PosInstallerPayloadInventory $dist)
$delivery=Get-Content -LiteralPath (Join-Path $dist 'delivery.json') -Raw|ConvertFrom-Json
if($delivery.lab_only -ne $true -or $delivery.release -cne $release -or $delivery.sequence -ne 1 -or $delivery.runtime_manifest_sha256 -cne $runtimePin -or $delivery.publisher_key_sha256 -cne $publisherPin){throw 'Original Beta distribution identity mismatch.'}
# Overlay only protected source paths from reviewed candidate as well as
# its independently pinned bootstrap and installer control plane.
$mgrManifest=Get-Content -LiteralPath (Join-Path $PSScriptRoot 'review-inputs\initial-manager\manifest.json') -Raw|ConvertFrom-Json
foreach($entry in $mgrManifest.files.PSObject.Properties){
 $name=$entry.Name
 Assert-PosInstallerRelativePath $name
 $relative=$name.Replace('/','\')
 $from=Join-Path $source $relative;AssertFile $from $entry.Value.sha256
 $to=Join-Path (Join-Path $dist 'deployment') $relative
 $parent=Split-Path -Parent $to
 if(-not(Test-Path -LiteralPath $parent -PathType Container)){[void](New-Item -ItemType Directory -Path $parent -Force)}
 Copy-Item -LiteralPath $from -Destination $to -Force
}
foreach($name in @('PosManagerRelease.php','PosManagerControl.php','pos-manager.php','windows\Install-PosWindows.ps1','windows\Initialize-PosMaintenance.ps1','windows\Invoke-PosMaintenance.ps1')){
 Copy-Item -LiteralPath (Join-Path $source $name) -Destination (Join-Path (Join-Path $dist 'deployment') $name) -Force
}
foreach($name in @('Install-POS-GUI.ps1','PosInstallerWizard.psm1','Install-POS.ps1','Install-POS-GUI.cmd')){
 Copy-Item -LiteralPath (Join-Path (Join-Path $source 'windows\distribution') $name) -Destination (Join-Path $dist $name) -Force
}
# Canonical compatibility values independently recorded in the actual field review.
$context='{"application_sequence":1,"domain":"beta","format":1,"runtime_versions":{"apache":"2.4.72","mariadb":"11.8.9","php":"8.4.29","vc":"14.52.37025.0"},"schema_version":20261224030000}'
$contextPath=Join-Path $work 'context.json';[IO.File]::WriteAllText($contextPath,$context,[Text.UTF8Encoding]::new($false))
$contextPin=Hash $contextPath;if($contextPin -cne '054259f2f1e1d44414c551f120adbe0a88bbad8edd78943e3e5707148a1a9213'){throw 'Independent initial context mismatch.'}
$inventory=Join-Path $work 'distribution.inventory.json'
$created=New-PosInstallerPayloadInventory $dist $inventory
$proof=& (Join-Path $source 'windows\New-PosCustomerInstallerPayload.ps1') -DistributionRoot $dist -DistributionInventory $inventory -ExpectedDistributionInventorySha256 $created.manifest_sha256 -ExpectedRelease $release -ExpectedRuntimeManifestSha256 $runtimePin -ExpectedPublisherKeySha256 $publisherPin -TrustRootFile $rootFile -ExpectedRootSha256 $rootPin -InitialContextFile $contextPath -ExpectedContextSha256 $contextPin -ManagerPackageDirectory $manager -OutputDirectory $OutputDirectory|ConvertFrom-Json
if($proof.domain -cne 'beta' -or $proof.manager_release -cne '3.2.0-69ef5f26922b95f642e0c2c3403778cb3f3704cb' -or $proof.commercial_approved -or $proof.installed -or $proof.windows_signing_completed){throw 'Exact prepared Beta payload not confirmed.'}
AssertFile $OriginalZip $zipPin
# Delete only the new private review tree created by this invocation,
# after its inventory confirms ordinary non-reparse files and the prepared payload passed.
try{[void](Get-PosInstallerPayloadInventory $work);Remove-Item -LiteralPath $work -Recurse -Force}catch{Write-Warning 'Prepared payload verified; unique temporary review folder retained for inspection.'}
[ordered]@{state='owner_branded_payload_prepared';commercial=$false;installed=$false;windows_signing_completed=$false;prepared_container=$OutputDirectory;inventory_sha256=$proof.inventory_sha256;profile_sha256=$proof.profile_sha256;manager_release=$proof.manager_release;release=$proof.release;source_original_sha256=$zipPin;temporary_review_removed=(-not(Test-Path -LiteralPath $work))}|ConvertTo-Json
