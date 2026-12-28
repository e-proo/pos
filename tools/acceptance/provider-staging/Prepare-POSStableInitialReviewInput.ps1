#Requires -Version 5.1
<# Prepare review inputs only. Verifies the original public runtime carrier and exact reviewed
unsigned artifacts. No signing, private keys, install, Windows trust or publication. #>
[CmdletBinding()]param(
 [Parameter(Mandatory)][string]$ApplicationArtifact,
 [Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{64}$')][string]$ExpectedApplicationArtifactSha256,
 [Parameter(Mandatory)][string]$ManagerArtifact,
 [Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{64}$')][string]$ExpectedManagerArtifactSha256,
 [Parameter(Mandatory)][string]$OriginalRuntimeZip,
 [Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{64}$')][string]$ExpectedOriginalRuntimeZipSha256,
 [Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{64}$')][string]$ExpectedRuntimeManifestSha256,
 [Parameter(Mandatory)][string]$ReviewEvidence,
 [Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{64}$')][string]$ExpectedReviewEvidenceSha256,
 [Parameter(Mandatory)][string]$InitialContext,
 [Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{64}$')][string]$ExpectedContextSha256,
 [Parameter(Mandatory)][string]$OutputDirectory
)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
Add-Type -AssemblyName System.IO.Compression
Add-Type -AssemblyName System.IO.Compression.FileSystem
function Hash([string]$p){(Get-FileHash -LiteralPath $p -Algorithm SHA256).Hash.ToLowerInvariant()}
function ExactFile([string]$p,[string]$pin){
 $i=Get-Item -LiteralPath $p -Force
 if($i -isnot [IO.FileInfo] -or ($i.Attributes -band [IO.FileAttributes]::ReparsePoint) -or (Hash $i.FullName) -cne $pin){throw 'Exact reviewed input mismatch.'}
 $parent=$i.Directory;while($parent){if($parent.Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'Linked review input ancestor.'};$parent=$parent.Parent}
 $i.FullName
}
function CopyEntry($Zip,[string]$Name,[string]$Destination,[long]$Max){
 $entries=@($Zip.Entries|Where-Object {$_.FullName -ceq $Name})
 if($entries.Count -ne 1 -or $entries[0].Length -lt 1 -or $entries[0].Length -gt $Max){throw 'Missing, repeated or oversized reviewed ZIP member.'}
 $input=$entries[0].Open()
 try{
  $output=[IO.File]::Open($Destination,[IO.FileMode]::CreateNew,[IO.FileAccess]::Write,[IO.FileShare]::None)
  try{$input.CopyTo($output);if($output.Length -ne $entries[0].Length){throw 'ZIP member length changed.'}}finally{$output.Dispose()}
 }finally{$input.Dispose()}
}
$app=ExactFile $ApplicationArtifact $ExpectedApplicationArtifactSha256
$manager=ExactFile $ManagerArtifact $ExpectedManagerArtifactSha256
$runtime=ExactFile $OriginalRuntimeZip $ExpectedOriginalRuntimeZipSha256
$evidence=ExactFile $ReviewEvidence $ExpectedReviewEvidenceSha256
$context=ExactFile $InitialContext $ExpectedContextSha256
$out=[IO.Path]::GetFullPath($OutputDirectory)
if(Test-Path -LiteralPath $out){throw 'Output must be a new review directory.'}
$parent=Get-Item -LiteralPath (Split-Path -Parent $out) -Force
while($parent){if($parent -isnot [IO.DirectoryInfo] -or ($parent.Attributes -band [IO.FileAttributes]::ReparsePoint)){throw 'Unsafe output ancestor.'};$parent=$parent.Parent}
[void](New-Item -ItemType Directory -Path $out)
foreach($spec in @(
 [pscustomobject]@{source=$app;file='application-artifact.zip';folder='application';required=@('release.zip','manifest.json','build-evidence.json','sbom.cdx.json');pin=$ExpectedApplicationArtifactSha256},
 [pscustomobject]@{source=$manager;file='manager-artifact.zip';folder='manager';required=@('release.zip','manifest.json');pin=$ExpectedManagerArtifactSha256}
)){
 $dest=Join-Path $out $spec.folder;[void](New-Item -ItemType Directory -Path $dest)
 $copy=Join-Path $out $spec.file;Copy-Item -LiteralPath $spec.source -Destination $copy
 [void](ExactFile $copy $spec.pin)
 $zip=[IO.Compression.ZipFile]::OpenRead($copy)
 try{
  $required=@($spec.required);$all=@($zip.Entries|ForEach-Object FullName)
  if(@($all|Select-Object -Unique).Count -ne $all.Count -or @($all|Where-Object {$_ -cnotin ($required+@('CANDIDATE-PUBLIC.json'))}).Count){throw 'Unexpected reviewed artifact member.'}
  foreach($name in $required){CopyEntry $zip $name (Join-Path $dest $name) 1GB}
 }finally{$zip.Dispose()}
}
$z=[IO.Compression.ZipFile]::OpenRead($runtime)
try{CopyEntry $z 'distribution/runtime/runtime-manifest.json' (Join-Path $out 'runtime-manifest.json') 20MB}finally{$z.Dispose()}
[void](ExactFile (Join-Path $out 'runtime-manifest.json') $ExpectedRuntimeManifestSha256)
Copy-Item -LiteralPath $evidence -Destination (Join-Path $out 'review-evidence.json')
Copy-Item -LiteralPath $context -Destination (Join-Path $out 'context.json')
[void](ExactFile (Join-Path $out 'review-evidence.json') $ExpectedReviewEvidenceSha256)
[void](ExactFile (Join-Path $out 'context.json') $ExpectedContextSha256)
[void](ExactFile $OriginalRuntimeZip $ExpectedOriginalRuntimeZipSha256)
[ordered]@{state='stable_initial_review_inputs_prepared';input_directory=$out;application_artifact_sha256=$ExpectedApplicationArtifactSha256;manager_artifact_sha256=$ExpectedManagerArtifactSha256;runtime_manifest_sha256=$ExpectedRuntimeManifestSha256;review_evidence_sha256=$ExpectedReviewEvidenceSha256;context_sha256=$ExpectedContextSha256;commercial_approved=$false;installed=$false;publication_authorized=$false}|ConvertTo-Json
