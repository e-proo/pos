#Requires -Version 5.1
#Requires -RunAsAdministrator
[CmdletBinding()]param()
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
function Json([string]$p){Get-Content -LiteralPath $p -Raw|ConvertFrom-Json}
function Sha([string]$p){(Get-FileHash -LiteralPath $p -Algorithm SHA256).Hash.ToLowerInvariant()}
$kit=Json (Join-Path $PSScriptRoot 'KIT-SHA256.json');foreach($e in $kit.PSObject.Properties){if((Sha (Join-Path $PSScriptRoot $e.Name)) -cne $e.Value){throw 'Exact application kit source differs.'}}
$plan=(& node (Join-Path $PSScriptRoot 'ReleasePlan.mjs') (Join-Path $PSScriptRoot 'PLAN.json')|Out-String)|ConvertFrom-Json
if($LASTEXITCODE -ne 0){throw 'Plan differs.'}
$f=Json (Join-Path $PSScriptRoot 'CI-PINS.json');$tag=$plan.version.Replace('.','')+'-'+$plan.source.Substring(0,7)
$r='C:\EproBetaR7Pilot';$launcher=Join-Path $r 'bootstrap\windows\Invoke-PosMaintenance.ps1'
$signed=Json (Join-Path (Join-Path $env:USERPROFILE ('epro-POS-beta-App'+$tag)) 'BETA-PUBLIC.json')
$operator=Join-Path (Join-Path $env:LOCALAPPDATA 'epro-POS-PrivatePilot-BetaRoles') ('operator-app-'+$tag+'-beta')
$published=Json (Join-Path $operator 'PUBLISHED-PUBLIC.json')
$release=$plan.version+'-'+$plan.source
if($signed.state -cne 'private_beta_application_signed_verified' -or $signed.source_commit -cne $plan.source -or $signed.application_sequence -ne $plan.sequence -or $published.state -cne 'published' -or -not $published.current_head -or $published.catalog_sha -cne $signed.catalog_sha256 -or $published.version -ne $plan.catalog){throw 'Exact published Beta not confirmed.'}
function ReadStatus{(& $launcher -InstallRoot $r -Action CenterStatus|Out-String)|ConvertFrom-Json}
function AssertHealth($s){
 if($s.domain -cne 'beta' -or $s.manager -cne '3.3.2' -or -not $s.http_ready -or $s.pending -or $s.runtime_pending -or -not $s.gateway_configured -or @($s.services|Where-Object {$_ -ne 'Running'}).Count){throw 'Isolated Beta maintenance state needs review.'}
}
$stat=ReadStatus;AssertHealth $stat
if($stat.application -cne $release){
 if($stat.application -cne $plan.beta_prior.application -or $stat.application_sequence -ne $plan.beta_prior.sequence){throw 'Unexpected Beta starting generation.'}
 # Download is read-only for the active installation; the protected updater checks compatibility again.
 $checked=(& $launcher -InstallRoot $r -Action Check|Out-String)|ConvertFrom-Json
 if($checked.state -cne 'verified_catalog' -or $checked.version -ne $plan.catalog){throw 'Catalog check differs.'}
 $offers=@($checked.offers|Where-Object {$_.package_type -eq 'application' -and $_.sequence -eq $plan.sequence -and $_.envelope_sha256 -ceq $signed.envelope_sha256})
 if($offers.Count -ne 1 -or -not $offers[0].compatible -or -not $offers[0].space.sufficient){throw 'Exact compatible application offer unavailable.'}
 $of=$offers[0]
 $download=(& $launcher -InstallRoot $r -Action Download -PackageIndex $of.index -ExpectedPackageSha256 $of.envelope_sha256|Out-String)|ConvertFrom-Json
 $expected=if($plan.migration -eq 'none'){'fast'}else{'comprehensive'}
 if($download.state -cne 'verified_download' -or $download.package_type -cne 'application' -or $download.id -cne $release -or $download.active -or $download.mode -cne $expected){throw 'Exact Beta delivery not confirmed.'}
 $delivery=(Resolve-Path -LiteralPath $download.delivery).ProviderPath
 if(-not $delivery.StartsWith($r+'\',[StringComparison]::OrdinalIgnoreCase)){throw 'Unexpected delivery path.'}
 foreach($pair in @(@('catalog.json',$signed.catalog_sha256),@('manifest.json',$f.manifestSha256),@('package.json',$signed.envelope_sha256),@('release.zip',$f.archiveSha256))){
   if((Sha (Join-Path $delivery $pair[0])) -cne $pair[1]){throw 'Verified delivery identity differs.'}
 }
 $stat=ReadStatus;AssertHealth $stat
 if($stat.open_shifts -ne 0){Write-Host 'Beta published and downloaded. Close its open shifts normally, then repeat the same command to finish installation.';return}
 if($stat.application -cne $plan.beta_prior.application){throw 'Beta changed before activation.'}
 Write-Host 'Installing only on isolated owner Beta; protected updater creates and verifies backup.'
 $applied=(& $launcher -InstallRoot $r -Action Apply -PackageDirectory $delivery -ConfirmMaintenance|Out-String)|ConvertFrom-Json
 if($applied.state -cne 'application_update_complete'){throw 'Installation not confirmed; review maintenance state before retry.'}
 $stat=ReadStatus;AssertHealth $stat
}
$i=Json (Join-Path $r 'control\installed.json')
if($stat.application -cne $release -or $stat.application_sequence -ne $plan.sequence -or (Sha (Join-Path $r ('releases\'+$i.release+'\.pos-file-manifest.json'))) -cne $f.manifestSha256 -or (Sha (Join-Path $r ('releases\'+$i.release+'\.pos-package-envelope.json'))) -cne $signed.envelope_sha256){throw 'Installed Beta readback differs.'}
[pscustomobject]@{state='private_beta_installed_verified';application=$stat.application;manager=$stat.manager;http_ready=$stat.http_ready;channel='beta';customer_deployment=$false}|ConvertTo-Json
Write-Host 'Open the isolated Beta and test the changed workflow. Then run the same publisher with -Mode stable.'
try{Start-Process 'http://127.0.0.1:8097/'}catch{Write-Host 'Open the local Beta URL: http://127.0.0.1:8097/'}
