#Requires -Version 5.1
[CmdletBinding()]param([Parameter(Mandatory)][ValidateSet('beta','stable')][string]$Mode,[switch]$ConfirmedByOwner)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop';if(-not $ConfirmedByOwner){throw 'Explicit owner private publication confirmation required.'}
function Sha([string]$p){(Get-FileHash -LiteralPath $p -Algorithm SHA256).Hash.ToLowerInvariant()}
function Json([string]$p){Get-Content -LiteralPath $p -Raw|ConvertFrom-Json}
$km=Json (Join-Path $PSScriptRoot 'KIT-SHA256.json');foreach($e in $km.PSObject.Properties){if((Sha (Join-Path $PSScriptRoot $e.Name)) -cne $e.Value){throw 'Kit source differs.'}}
$plan=(& node (Join-Path $PSScriptRoot 'ReleasePlan.mjs') (Join-Path $PSScriptRoot 'PLAN.json')|Out-String)|ConvertFrom-Json;if($LASTEXITCODE -ne 0){throw 'Release plan differs.'};$tag=$plan.version.Replace('.','')+'-'+$plan.source.Substring(0,7)
$original=(Get-ChildItem "$env:USERPROFILE" -Directory -Filter 'POS-Beta-Operator-*'|Sort-Object LastWriteTime -Descending|Select-Object -First 1).FullName
$orig=Json (Join-Path $original 'SOURCE-SHA256.json');foreach($e in $orig.PSObject.Properties){if((Sha (Join-Path $original $e.Name)) -cne $e.Value){throw 'Original reviewed operator differs.'}}
$base=Join-Path $env:LOCALAPPDATA 'epro-POS-PrivatePilot-BetaRoles';$stableRoles=Join-Path $env:LOCALAPPDATA 'epro-POS-PrivatePilot-StableRoles'
$public=Join-Path $env:LOCALAPPDATA 'epro-POS-PrivatePilot-Preflight-8ba469e1eb174661b2a1a5fc340bacfe\public'
$signed=Join-Path $env:USERPROFILE ('epro-POS-'+$Mode+'-App'+$tag);$bundle=Join-Path $signed 'bundle';$receipt=Json (Join-Path $signed ($Mode.ToUpperInvariant()+'-PUBLIC.json'))
$seat=if($Mode -eq 'beta'){'stg-pilot-fbb0a9a3055a464a'}else{'cashier-7050-01'}
if($receipt.state -cne ('private_'+$Mode+'_application_signed_verified') -or $receipt.commercial -or $receipt.publication -or @($receipt.scope).Count -ne 1 -or $receipt.scope[0] -cne $seat -or $receipt.application_sequence -ne $plan.sequence -or $receipt.source_commit -cne $plan.source -or (Sha (Join-Path $bundle 'catalog.json')) -cne $receipt.catalog_sha256){throw 'Exact signed private application required.'}
$roleRoot=if($Mode -eq 'beta'){$base}else{$stableRoles};$providerCreds=Json (Join-Path $base 'CREDENTIALS-DPAPI.json')
$new=Join-Path $roleRoot ('operator-app-'+$tag+'-'+$Mode)
if(-not(Test-Path -LiteralPath $new)){[void](New-Item -ItemType Directory -Path $new)}
if((Get-Item -LiteralPath $new).Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'Linked operator directory refused.'}
# Preserve the original v1 operator and keys; construct a separate new operator.
# Only these explicitly reviewed v2 files are copied from the hash-pinned kit.
$upgrade=@('tools/deployment/PosPublisherReview.php','tools/deployment/PosPrivateAppReview.php','tools/deployment/pos-private-app-scope-policy.json')
$context='tools/deployment/pos-private-app-reviewed-context.json'
if(Test-Path -LiteralPath (Join-Path $PSScriptRoot $context)){$upgrade+= $context}
$norm=@($upgrade|ForEach-Object {$_.Replace('\','/')})
foreach($e in $orig.PSObject.Properties){
 $n=$e.Name.Replace('\','/');if($n -in $norm){continue}
 $dst=Join-Path $new $e.Name
 if(-not(Test-Path -LiteralPath $dst)){[void](New-Item -ItemType Directory -Path (Split-Path -Parent $dst) -Force);[IO.File]::Copy((Join-Path $original $e.Name),$dst,$false)}
 if((Sha $dst) -cne $e.Value){throw 'Operator copy differs.'}
}
foreach($n in $upgrade){
 $src=Join-Path $PSScriptRoot $n;$dst=Join-Path $new $n
 $h=$km.$n;if(-not $h -or (Sha $src) -cne $h){throw 'Reviewed v2 operator source differs.'}
 if(-not(Test-Path -LiteralPath $dst)){[void](New-Item -ItemType Directory -Path (Split-Path -Parent $dst) -Force);[IO.File]::Copy($src,$dst,$false)}
 if((Sha $dst) -cne $h){throw 'Existing operator differs; never overwrite an old reviewed operator.'}
}
foreach($name in @('PosPublisherReview.php','PosApplicationPackage.php','PosRelease.php','PosUpdateTrust.php','PosUpdateTrustStore.php')){if((Sha (Join-Path $new ('tools\deployment\'+$name))) -cne (Sha (Join-Path $PSScriptRoot ('tools\deployment\'+$name)))){throw 'Independent application policy differs.'}}

$gw=Join-Path $new 'update-gateway'
Push-Location -LiteralPath $gw;try{& npm.cmd ci --ignore-scripts --omit=dev --no-audit --no-fund;if($LASTEXITCODE -ne 0){throw 'Locked production dependency install failed.'}}finally{Pop-Location}
$envNames=@('D1_TOKEN','R2_ACCESS_KEY','R2_SECRET_KEY',($Mode.ToUpperInvariant()+'_BUILDER_TOKEN'),($Mode.ToUpperInvariant()+'_APPROVER_TOKEN'),($Mode.ToUpperInvariant()+'_PUBLISHER_TOKEN'))
$oldPath=$env:PATH;$oldPhprc=$env:PHPRC;$env:PATH='C:\EproBetaR7Pilot\runtime\php;'+$env:PATH;$env:PHPRC=Join-Path $PSScriptRoot 'php-cli.ini'
$cfg=Join-Path $gw 'private-pilot.json';$cli=Join-Path $gw 'provider-private-pilot-cli.mjs'
function InvokeOperator([string[]]$a){$raw=(& node $cli $cfg $public @a|Out-String);if($LASTEXITCODE -ne 0){throw 'Provider state uncertain; inspect exact remote state before retry.'};$raw|ConvertFrom-Json}
function SaveReceipt([string]$n,$o){[IO.File]::WriteAllText((Join-Path $new $n),($o|ConvertTo-Json -Depth 6 -Compress),[Text.UTF8Encoding]::new($false))}
try{
 . (Join-Path $PSScriptRoot 'Get-ReleaseRoleFolder.ps1')
 $activeRoleFolder=Get-ReleaseRoleFolder $Mode $roleRoot $base $gw $public (Join-Path $PSScriptRoot 'Renew-ReleaseRoles.mjs')
 $roleCreds=Json (Join-Path $activeRoleFolder 'CREDENTIALS-DPAPI.json')
 foreach($k in $envNames){$source=if($k -in @('D1_TOKEN','R2_ACCESS_KEY','R2_SECRET_KEY')){$providerCreds}else{$roleCreds};$s=ConvertTo-SecureString $source.$k;try{[Environment]::SetEnvironmentVariable('POS_PRIVATE_PILOT_'+$k,[Net.NetworkCredential]::new('',$s).Password,'Process')}finally{$s.Dispose()}}
 $pre=InvokeOperator @('preflight');if($pre.state -cne 'private_pilot_resource_identity_confirmed' -or $pre.commercial){throw 'Dedicated preflight failed.'}
 $old=if($Mode -eq 'beta'){$plan.beta_prior}else{$plan.stable_prior};$oldRelease=$old.release
 $oldCatalog=$old.catalog
 # Safe re-entry always inspect by exact signed catalog first, never repeat an uncertain mutation.
 $current=InvokeOperator @('status-catalog',$Mode,$receipt.catalog_sha256,'builder')
 if($current.state -cne 'published'){
  $prior=InvokeOperator @('status',$Mode,$oldRelease,'publisher')
  if($prior.state -cne 'published' -or -not $prior.current_head -or $prior.catalog_sha -cne $oldCatalog -or $prior.commercial -or $prior.version -ne $plan.catalog_prior){throw 'Expected exact prior channel head differs; stop.'}
  if($current.state -ceq 'not_found'){
   $d=InvokeOperator @('draft',$Mode,$bundle,'--confirm-private-pilot')
   if($d.state -cne 'drafted' -or $d.channel -cne $Mode -or $d.commercial){throw 'Draft receipt differs.'}
   SaveReceipt 'DRAFT-PUBLIC.json' $d
   $current=InvokeOperator @('status',$Mode,$d.release,'builder')
  }
  if($current.catalog_sha -cne $receipt.catalog_sha256 -or $current.version -ne $plan.catalog -or $current.expired -or $current.commercial){throw 'Exact new catalog identity differs.'}
  if($current.state -ceq 'draft'){
   $a=InvokeOperator @('approve',$Mode,$current.release,$current.digest,'--confirm-private-pilot')
   if($a.state -cne 'approved' -or $a.release -cne $current.release -or $a.commercial){throw 'Approval receipt differs.'}
   SaveReceipt 'APPROVED-PUBLIC.json' $a
  }elseif($current.state -cne 'approved'){throw 'Unexpected draft state.'}
  $before=InvokeOperator @('status',$Mode,$oldRelease,'publisher');$next=InvokeOperator @('status',$Mode,$current.release,'publisher')
  if($before.state -cne 'published' -or -not $before.current_head -or $before.catalog_sha -cne $oldCatalog -or $before.commercial -or $next.state -cne 'approved' -or $next.version -ne $plan.catalog -or $next.expired -or $next.catalog_sha -cne $receipt.catalog_sha256 -or $next.commercial){throw 'Exact approved publication state differs.'}
  # The authority atomically replaces only an exact compatible application head; other roles/scopes remain protected.
  $x=InvokeOperator @('publish',$Mode,$current.release,'--confirm-private-pilot');if($x.state -cne 'published_private_pilot_only' -or $x.release -cne $current.release -or $x.commercial){throw 'Publication response differs.'}
 }
 $v=InvokeOperator @('status-catalog',$Mode,$receipt.catalog_sha256,'publisher')
 if($v.state -cne 'published' -or -not $v.current_head -or $v.version -ne $plan.catalog -or $v.catalog_sha -cne $receipt.catalog_sha256 -or $v.commercial -or $v.expired){throw 'Exact application published head readback failed.'}
 SaveReceipt 'PUBLISHED-PUBLIC.json' $v
 [pscustomobject]@{state=('private_'+$Mode+'_application_published_verified');commercial=$false;scope=@($seat);application=$plan.version;release=$v.release;catalog_sha256=$v.catalog_sha;local_receipt=(Join-Path $new 'PUBLISHED-PUBLIC.json');expires_at=$v.expires}|ConvertTo-Json
}finally{foreach($k in $envNames){[Environment]::SetEnvironmentVariable('POS_PRIVATE_PILOT_'+$k,$null,'Process')};$env:PATH=$oldPath;$env:PHPRC=$oldPhprc}
