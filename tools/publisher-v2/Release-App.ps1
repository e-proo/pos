#Requires -Version 5.1
#Requires -RunAsAdministrator
[CmdletBinding()]param([Parameter(Mandatory)][ValidateSet('beta','stable')][string]$Mode,[string]$ArtifactZip='')
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
function Sha([string]$p){(Get-FileHash -LiteralPath $p -Algorithm SHA256).Hash.ToLowerInvariant()}
function Json([string]$p){Get-Content -LiteralPath $p -Raw|ConvertFrom-Json}
$manifest=Json (Join-Path $PSScriptRoot 'KIT-SHA256.json')
foreach($e in $manifest.PSObject.Properties){if((Sha (Join-Path $PSScriptRoot $e.Name)) -cne $e.Value){throw 'Exact application kit source differs.'}}
$f=Json (Join-Path $PSScriptRoot 'CI-PINS.json');$plan=(& node (Join-Path $PSScriptRoot 'ReleasePlan.mjs') (Join-Path $PSScriptRoot 'PLAN.json')|Out-String)|ConvertFrom-Json
if($LASTEXITCODE -ne 0 -or $f.source -cne $plan.source){throw 'Release plan or candidate differs.'}
$tag=$plan.version.Replace('.','')+'-'+$plan.source.Substring(0,7);$prior=$plan.beta_prior
$artifact=Join-Path $PSScriptRoot 'candidate.zip';if($ArtifactZip -and (Resolve-Path -LiteralPath $ArtifactZip).ProviderPath -cne $artifact){throw 'Use bundled exact artifact.'}
if((Sha $artifact) -cne $f.artifact.sha256){throw 'Exact candidate artifact SHA differs.'}
$build=Join-Path $PSScriptRoot 'exact-candidate'
if(-not(Test-Path -LiteralPath $build)){Expand-Archive -LiteralPath $artifact -DestinationPath $build}
foreach($pair in @(@('manifest.json',$f.manifestSha256),@('release.zip',$f.archiveSha256),@('build-evidence.json',$f.buildEvidenceSha256),@('sbom.cdx.json',$f.sbomSha256))){if((Sha (Join-Path $build $pair[0])) -cne $pair[1]){throw 'Exact extracted candidate bytes differ.'}}
$stableKeys=Join-Path $env:USERPROFILE 'epro-POS-Stable-Custody';$stablePub=Join-Path $env:USERPROFILE 'epro-POS-Stable-Public'
$betaKeys=Join-Path $env:USERPROFILE 'POS-Beta-Custody-R2';$betaPub=Join-Path $env:USERPROFILE 'POS-Beta-Public-R2'
$betaSigned=Join-Path $env:USERPROFILE ('epro-POS-beta-App'+$tag)
$out=Join-Path $env:USERPROFILE ('epro-POS-'+$Mode+'-App'+$tag)
$php='C:\EproBetaR7Pilot\runtime\php\php.exe';$ini=Join-Path $PSScriptRoot 'php-cli.ini';[IO.File]::WriteAllLines($ini,@('extension_dir="C:\EproBetaR7Pilot\runtime\php\ext"','extension=openssl','extension=zip','extension=sodium','extension=mbstring','extension=fileinfo'))
Write-Host "Exact application $($plan.version), sequence $($plan.sequence), catalog $($plan.catalog), migration $($plan.migration), protected backup, private $Mode seat only."
$approval='APPROVE-PUBLISH-'+$Mode.ToUpperInvariant()+'-'+$plan.version.Replace('.','')
if($Mode -eq 'beta' -or (Test-Path -LiteralPath $out)){if((Read-Host "Type $approval to publish$(if($Mode -eq 'beta'){' and install on isolated Beta when shifts are closed'})") -cne $approval){throw 'Approval declined.'}}
if(Test-Path -LiteralPath $out){Write-Host 'Signed output exists. Inspect exact remote state without re-signing.'; & (Join-Path $PSScriptRoot 'Publish-AppRelease.ps1') -Mode $Mode -ConfirmedByOwner;return}
if($Mode -eq 'stable'){$obs=& (Join-Path $PSScriptRoot 'Collect-AppBetaAcceptance.ps1')}else{
 $root='C:\EproBetaR7Pilot';$stat=(& (Join-Path $root 'bootstrap\windows\Invoke-PosMaintenance.ps1') -InstallRoot $root -Action CenterStatus|Out-String)|ConvertFrom-Json
 $i=Json (Join-Path $root 'control\installed.json');$t=Json (Join-Path $root 'control\update-trust.json')
 if($stat.application -cne $prior.application -or $stat.application_sequence -ne $prior.sequence -or $stat.domain -cne 'beta' -or $stat.manager -cne '3.3.2' -or -not $stat.http_ready -or $stat.pending -or $stat.runtime_pending -or -not $stat.gateway_configured -or @($stat.services|Where-Object {$_ -ne 'Running'}).Count -or $stat.runtime.apache -cne '2.4.72' -or $stat.runtime.mariadb -cne '11.8.9' -or $stat.runtime.php -cne '8.4.29' -or $stat.runtime.vc -cne '14.52.37025.0' -or $t.manager_sequence -ne 4 -or $t.manager_manifest_sha256 -cne '328c8995c00ddd691d884d8fb34dcd47e0bd947fd5eba153bbe4b006fb37a3ed' -or $t.manager_package_sha256 -cne '55b7b52dc5c216ad73b164da8ab9417ebb63745514cac51989b54a055f26d129' -or (Sha (Join-Path $root ('releases\'+$i.release+'\.pos-file-manifest.json'))) -cne $prior.manifest -or (Sha (Join-Path $root ('releases\'+$i.release+'\.pos-package-envelope.json'))) -cne $prior.envelope){throw 'Exact prior Beta base differs.'}
 $native=Import-Module (Join-Path $root 'bootstrap\windows\PosRuntimeNative.psm1') -Force -PassThru
 $schema=& $native {param($r) $I=Get-PosMaintenanceInstall $r;Get-PosRuntimeSchema $I} $root
 if($schema -ne $prior.schema){throw 'Prior Beta schema differs.'}
 & node (Join-Path $PSScriptRoot 'Verify-FastContract.mjs') (Join-Path $PSScriptRoot 'PLAN.json') (Join-Path $root ('releases\'+$i.release+'\.pos-file-manifest.json')) (Join-Path $build 'manifest.json')|Out-Host;if($LASTEXITCODE -ne 0){throw 'Release contract verification failed; no signing.'}
 $obs='-'
}
$sid=[Security.Principal.WindowsIdentity]::GetCurrent().User.Value
function VerifyProtected([string]$path){$item=Get-Item -LiteralPath $path -Force;if($item.Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'Linked custody path.'};$acl=Get-Acl -LiteralPath $path;if($acl.GetOwner([Security.Principal.SecurityIdentifier]).Value -notin @($sid,'S-1-5-18','S-1-5-32-544') -or ($item.PSIsContainer -and -not $acl.AreAccessRulesProtected)){throw 'Unprotected custody.'};foreach($ace in $acl.GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier])){if($ace.AccessControlType -ne [Security.AccessControl.AccessControlType]::Allow -or $ace.IdentityReference.Value -notin @($sid,'S-1-5-18')){throw 'Unexpected custody permission.'}}}
$roles=if($Mode -eq 'beta'){@('reviewer','owner','package','catalog')}else{@('owner','package','catalog')}
foreach($role in $roles){$k=if($role -in @('reviewer','owner') -or $Mode -eq 'stable'){$stableKeys}else{$betaKeys};VerifyProtected $k;$dir=Join-Path $k $role;VerifyProtected $dir;foreach($n in @('private.pem','public.pem','key-id.txt')){VerifyProtected (Join-Path $dir $n)}}
$mods=& $php -c $ini -m;if($LASTEXITCODE -ne 0 -or 'openssl' -notin $mods -or 'zip' -notin $mods){throw 'PHP verifier unavailable.'}
Import-Module (Join-Path $PSScriptRoot 'PosNative.psm1') -Force
$values=New-Object 'System.Collections.Generic.List[string]';$inputText=$null;$plain=$null
try{foreach($role in $roles){$label=if($role -in @('reviewer','owner') -or $Mode -eq 'stable'){"Stable $role"}else{"Beta $role"};$secure=Read-Host "$label passphrase (hidden locally)" -AsSecureString;try{$plain=[Net.NetworkCredential]::new('',$secure).Password;$len=[Text.Encoding]::UTF8.GetByteCount($plain);if($len -lt 16 -or $len -gt 128 -or $plain -match '[\x00-\x1f\x7f]'){throw 'Passphrase outside bounds.'};$values.Add($plain)}finally{$secure.Dispose();$plain=$null}}
 $inputText=($values -join "`n")+"`n"
 $r=Invoke-PosNative -Exe (Get-Command node.exe).Source -Arguments @((Join-Path $PSScriptRoot 'Sign-AppRelease.mjs'),$Mode,$php,$ini,$stableKeys,$stablePub,$betaKeys,$betaPub,$artifact,$build,$betaSigned,$obs,$out,'--confirm-private-app-release') -InputText $inputText -TimeoutSeconds 600 -LogFile (Join-Path $PSScriptRoot 'SIGNING-DIAGNOSTIC.log') -AllowFailure
 if($r.ExitCode -ne 0){Get-Content -LiteralPath (Join-Path $PSScriptRoot 'SIGNING-DIAGNOSTIC.log') -Tail 5;throw 'Exact application signing failed.'}
 $receipt=$r.Output|ConvertFrom-Json
 if($receipt.state -cne ('private_'+$Mode+'_application_signed_verified') -or $receipt.commercial -or $receipt.publication -or $receipt.application_sequence -ne $plan.sequence){throw 'Exact signing response differs.'};$r.Output
}finally{$inputText=$null;$plain=$null;$values.Clear()}

& (Join-Path $PSScriptRoot 'Publish-AppRelease.ps1') -Mode $Mode -ConfirmedByOwner
