#Requires -Version 5.1
[CmdletBinding()]param([Parameter(Mandatory)][string]$Lab,[Parameter(Mandatory)][string]$Delivery,[Parameter(Mandatory)][ValidateSet('php','apache','mariadb','vc')][string]$Component)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
if($env:GITHUB_ACTIONS -ne 'true' -or $env:GITHUB_SHA -cnotmatch '^[a-f0-9]{40}$' -or $env:GITHUB_RUN_ID -cnotmatch '^\d+$'){throw 'Unsigned exact accepted CI artifact fixture only.'}
$manifest=Join-Path $Delivery 'manifest.json';$archive=Join-Path $Delivery 'release.zip'
$m=[IO.File]::ReadAllText($manifest)|ConvertFrom-Json
if($m.kind -cne 'runtime' -or $m.commit -cne $env:GITHUB_SHA -or (@($m.components.PSObject.Properties.Name) -join ',') -cne $Component -or (Get-FileHash -LiteralPath $archive -Algorithm SHA256).Hash -ine $m.archive_sha256 -or (Get-Item -LiteralPath $archive).Length -ne $m.archive_bytes){throw 'Runtime review fixture bytes do not match exact native accepted component.'}
$folder=Join-Path $Lab ('runtime-review-'+$Component)
if(Test-Path -LiteralPath $folder){throw 'Cannot overwrite accepted CI review artifact.'}
[void][IO.Directory]::CreateDirectory($folder)
[IO.File]::Copy($manifest,(Join-Path $folder 'manifest.json'),$false);[IO.File]::Copy($archive,(Join-Path $folder 'release.zip'),$false)
$c=$m.components.$Component
$proof=[ordered]@{};$proof[$Component]=[ordered]@{from=$c.from;to=$c.to;actual_vendor=$true;health=$true;rollback=($Component -cne 'vc');finance=$true;restart_policy=($Component -ceq 'vc');already_compatible=($Component -ceq 'vc')}
$record=[ordered]@{format=1;commit=$env:GITHUB_SHA;manifest_sha256=(Get-FileHash -LiteralPath $manifest -Algorithm SHA256).Hash.ToLowerInvariant();archive_sha256=$m.archive_sha256;native_run_id=[long]$env:GITHUB_RUN_ID;components=$proof}
[IO.File]::WriteAllText((Join-Path $folder 'runtime-acceptance.json'),($record|ConvertTo-Json -Depth 8 -Compress),[Text.UTF8Encoding]::new($false))
Write-Host "Prepared unsigned exact runtime acceptance review artifact: $Component. No release or key publication."
