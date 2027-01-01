#Requires -Version 5.1
#Requires -RunAsAdministrator
[CmdletBinding()]param()
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
function Sha([string]$p){(Get-FileHash -LiteralPath $p -Algorithm SHA256).Hash.ToLowerInvariant()}
function Json([string]$p){Get-Content -LiteralPath $p -Raw|ConvertFrom-Json}
$kit=Json (Join-Path $PSScriptRoot 'KIT-SHA256.json');foreach($e in $kit.PSObject.Properties){if((Sha (Join-Path $PSScriptRoot $e.Name)) -cne $e.Value){throw 'Kit source differs.'}}
$f=Json (Join-Path $PSScriptRoot 'CI-PINS.json');$plan=(& node (Join-Path $PSScriptRoot 'ReleasePlan.mjs') (Join-Path $PSScriptRoot 'PLAN.json')|Out-String)|ConvertFrom-Json;if($LASTEXITCODE -ne 0 -or $f.source -cne $plan.source){throw 'Plan differs.'};$tag=$plan.version.Replace('.','')+'-'+$plan.source.Substring(0,7);$r='C:\EproBetaR7Pilot';$release=$plan.version+'-'+$plan.source;$manager='3.3.2-7f8582fcc282904f828c159cac21bc4561a76d32'
$stat=(& (Join-Path $r 'bootstrap\windows\Invoke-PosMaintenance.ps1') -InstallRoot $r -Action CenterStatus|Out-String)|ConvertFrom-Json
$t=Json (Join-Path $r 'control\update-trust.json');$i=Json (Join-Path $r 'control\installed.json')
$signed=Join-Path $env:USERPROFILE ('epro-POS-beta-App'+$tag);$sr=Json (Join-Path $signed 'BETA-PUBLIC.json');$app=Join-Path $r ('releases\'+$i.release)
if($stat.domain -cne 'beta' -or $stat.application -cne $release -or $stat.application_sequence -ne $plan.sequence -or $stat.manager -cne '3.3.2' -or -not $stat.http_ready -or $stat.pending -or $stat.runtime_pending -or -not $stat.gateway_configured -or @($stat.services|Where-Object {$_ -ne 'Running'}).Count -or $stat.runtime.apache -cne '2.4.72' -or $stat.runtime.mariadb -cne '11.8.9' -or $stat.runtime.php -cne '8.4.29' -or $stat.runtime.vc -cne '14.52.37025.0' -or $t.manager_release -cne $manager -or $t.manager_sequence -ne 4 -or $t.manager_manifest_sha256 -cne '328c8995c00ddd691d884d8fb34dcd47e0bd947fd5eba153bbe4b006fb37a3ed' -or $t.manager_package_sha256 -cne '55b7b52dc5c216ad73b164da8ab9417ebb63745514cac51989b54a055f26d129' -or $t.anchor_sha256 -cne 'a0da20230aa62ad02f08c9ac1dedc50b7f49c27f7a4047475e7d5e11e15060e4' -or (Sha (Join-Path $app '.pos-file-manifest.json')) -cne $f.manifestSha256 -or (Sha (Join-Path $app '.pos-package-envelope.json')) -cne $sr.envelope_sha256){throw 'Exact installed Beta application/manager/runtime differs.'}
$native=Import-Module (Join-Path $r 'bootstrap\windows\PosRuntimeNative.psm1') -Force -PassThru
$actual=& $native {param($root) $I=Get-PosMaintenanceInstall $root;Assert-PosRuntimeOwnedServices $I -Running;[pscustomobject]@{schema=(Get-PosRuntimeSchema $I);ready=(Test-PosRuntimeHttp $I)}} $r
if($actual.schema -ne $plan.schema_to -or -not $actual.ready){throw 'Actual migrated schema or health differs.'}
# Verify exact completed updater journal and actual pre-update encrypted backup, not an old manual backup record.
$control=Join-Path $r 'control';$dirs=@(Get-ChildItem -LiteralPath $control -Directory|Where-Object {$_.Name -cmatch '^[a-f0-9]{32}$'}|Where-Object { $a=Json (Join-Path $_.FullName '000001.json');$a.candidate.id -ceq $release -and $a.candidate.sequence -eq $plan.sequence })
if($dirs.Count -ne 1){throw 'Unique exact update transaction not found.'}
$tx=$dirs[0].Name;$work=Join-Path $control ('updatework-'+$tx)
$m=Join-Path $r ('managers\'+$manager)
$php=Join-Path $r 'runtime\php\php.exe'
$ini=Join-Path $PSScriptRoot 'php-cli.ini'
$j=(& $php -c $ini (Join-Path $m 'pos-update-journal.php') inspect $r $tx|Out-String)|ConvertFrom-Json
if($LASTEXITCODE -ne 0 -or $j.state -cne 'committed' -or $j.mode -cne $(if($plan.migration -eq 'none'){'fast'}else{'comprehensive'}) -or $j.original.sequence -ne $plan.beta_prior.sequence -or $j.original.id -cne $plan.beta_prior.application -or $j.candidate.id -cne $release -or $j.candidate.sequence -ne $plan.sequence -or $j.candidate.database -cne $i.database -or -not $j.may_reopen){throw 'Exact reviewed update journal not committed.'}
$events=@(Get-ChildItem -LiteralPath $dirs[0].FullName -File -Filter '??????.json'|ForEach-Object {Json $_.FullName})
$be=@($events|Where-Object state -eq 'backup_verified');$me=@($events|Where-Object state -eq 'candidate_migrated')
$bp=@(Get-ChildItem -LiteralPath $work -File -Filter 'proof-backup_verified-*.json'|Where-Object {(Sha $_.FullName) -ceq $be[0].evidence_sha256})
$mp=@(Get-ChildItem -LiteralPath $work -File -Filter 'proof-candidate_migrated-*.json'|Where-Object {(Sha $_.FullName) -ceq $me[0].evidence_sha256})
if($be.Count -ne 1 -or $me.Count -ne 1 -or $bp.Count -ne 1 -or $mp.Count -ne 1){throw 'Missing bound backup/migration evidence.'}
$b=Json $bp[0].FullName;$mig=Json $mp[0].FullName
if(-not $b.recovery_stage_verified -or $b.encrypted_sha256 -cnotmatch '^[a-f0-9]{64}$' -or $mig.migration_executed -ne ($plan.migration -ne 'none') -or -not $mig.protected_tables_verified -or -not $mig.source_unchanged){throw 'Backup or data preservation not verified.'}
$matched=@(Get-ChildItem -LiteralPath (Join-Path $r 'backups') -File -Filter '*.posbackup'|Where-Object {(Sha $_.FullName) -ceq $b.encrypted_sha256})
if($matched.Count -lt 1){throw 'Verified encrypted pre-update backup bytes not found.'}
$base=Join-Path $env:LOCALAPPDATA 'epro-POS-PrivatePilot-BetaRoles';$operator=Join-Path $base ('operator-app-'+$tag+'-beta')
$gw=Join-Path $operator 'update-gateway';$js=Join-Path $gw 'Confirm-AppBeta.mjs'
if(Test-Path -LiteralPath $js){if((Sha $js) -cne (Sha (Join-Path $PSScriptRoot 'Confirm-AppBeta.mjs'))){throw 'Existing verifier differs.'}}else{[IO.File]::Copy((Join-Path $PSScriptRoot 'Confirm-AppBeta.mjs'),$js,$false)}
$creds=Json (Join-Path $base 'CREDENTIALS-DPAPI.json');$names=@('D1_TOKEN','R2_ACCESS_KEY','R2_SECRET_KEY')
try{foreach($k in $names){$s=ConvertTo-SecureString $creds.$k;try{[Environment]::SetEnvironmentVariable('POS_PRIVATE_PILOT_'+$k,[Net.NetworkCredential]::new('',$s).Password,'Process')}finally{$s.Dispose()}}
 $remote=(& node $js (Join-Path $gw 'private-pilot.json') (Join-Path $operator 'PUBLISHED-PUBLIC.json') (Join-Path $signed 'BETA-PUBLIC.json') (Join-Path $PSScriptRoot 'PLAN.json')|Out-String)|ConvertFrom-Json
 if($LASTEXITCODE -ne 0 -or $remote.state -cne 'exact_application_beta_download_verified' -or $remote.envelope_sha256 -cne $sr.envelope_sha256 -or -not $remote.stable_preserved){throw 'Exact online download proof differs.'}
}finally{foreach($k in $names){[Environment]::SetEnvironmentVariable('POS_PRIVATE_PILOT_'+$k,$null,'Process')}}
Write-Host 'Exact installed application, journal, actual restored backup stage, protected data and online delivery verified.'
$accept='PUBLISH-STABLE-'+$plan.version.Replace('.','');Write-Host "Confirm the new Beta checkout and units were tested, and the cashier has installed prior $($plan.stable_prior.application).";if((Read-Host "Type $accept to promote exact tested bytes to the private cashier") -cne $accept){throw 'Owner test confirmation not provided.'}
$obs=[ordered]@{state='actual_beta_application_accepted';commercial=$false;source_commit=$f.source;application_sequence=$plan.sequence;manager_sequence=4;schema_version=[long]$actual.schema;app_manifest=$f.manifestSha256;app_envelope=$sr.envelope_sha256;http_ready=$true;backup_verified=$true;backup_hash_verified=$true;backup_sha256=$b.encrypted_sha256;owner_confirmed=$true;runtime=$stat.runtime;remote=$remote;observed_at=[DateTimeOffset]::UtcNow.ToUnixTimeSeconds()}
$out=Join-Path $PSScriptRoot ('BETA-ACCEPTANCE-'+[Guid]::NewGuid().ToString('N')+'.json')
[IO.File]::WriteAllText($out,($obs|ConvertTo-Json -Depth 8 -Compress),[Text.UTF8Encoding]::new($false));return $out
