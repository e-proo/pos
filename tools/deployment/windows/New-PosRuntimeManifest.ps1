#Requires -Version 5.1
<# Publisher tool only. Use clean, vendor-verified extracted native distributions. #>
[CmdletBinding()]param([Parameter(Mandatory)][string]$RuntimeBundle)
Set-StrictMode -Version Latest; $ErrorActionPreference='Stop'
Import-Module (Join-Path $PSScriptRoot 'PosNative.psm1') -Force
$path=Join-Path $RuntimeBundle 'runtime-manifest.json'
if (Test-Path -LiteralPath $path) { throw 'Manifest already exists; do not overwrite a published runtime bundle.' }
$files=@(Get-PosRuntimeEntries -Root $RuntimeBundle | Sort-Object Path | ForEach-Object { @{path=$_.Path;bytes=$_.Bytes;sha256=$_.Sha256} })
if (-not $files.Count) { throw 'Runtime bundle is empty.' }
$manifest=@{format=1;files=$files}|ConvertTo-Json -Depth 5
[IO.File]::WriteAllText([IO.Path]::GetFullPath($path),$manifest,[Text.UTF8Encoding]::new($false))
[pscustomobject]@{manifest=$path;files=$files.Count;sha256=(Get-FileHash -LiteralPath $path -Algorithm SHA256).Hash.ToLowerInvariant()}|ConvertTo-Json
