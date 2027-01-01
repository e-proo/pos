#Requires -Version 5.1
#Requires -RunAsAdministrator
[CmdletBinding()]param(
    [Parameter(Mandatory)][string]$Base,
    [Parameter(Mandatory)][string]$Candidate,
    [Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{40}$')][string]$BaseCommit,
    [Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{40}$')][string]$HeadCommit
)
Set-StrictMode -Version Latest
$ErrorActionPreference='Stop'
if($env:GITHUB_ACTIONS -ne 'true' -or $env:GITHUB_RUN_ID -cnotmatch '^[0-9]+$'){throw 'Disposable hosted CI only.'}
$root='C:\POSLab'+$env:GITHUB_RUN_ID
$prefix='POSLab'+$env:GITHUB_RUN_ID
$lab=Join-Path $env:RUNNER_TEMP 'pos-private-fast-lab'
if((Test-Path -LiteralPath $root) -or (Test-Path -LiteralPath $lab)){throw 'Fresh lab directories required.'}
if((git rev-parse HEAD).Trim() -cne $env:GITHUB_SHA){throw 'Hosted harness checkout differs.'}
& git merge-base --is-ancestor $HeadCommit $env:GITHUB_SHA
if($LASTEXITCODE -ne 0){throw 'Candidate is not an ancestor of this reviewed rehearsal harness.'}
& git diff --quiet $HeadCommit $env:GITHUB_SHA -- tools/deployment
if($LASTEXITCODE -ne 0){throw 'Deployment sources changed after the tested candidate; use full acceptance.'}
[void](New-Item -ItemType Directory -Path $lab)
$fixture=Join-Path $PSScriptRoot 'pos-private-fast-fixture.php'
$windows=Join-Path (Split-Path -Parent $PSScriptRoot) 'deployment\windows'
$php=(Get-Command php).Source
$prep=(& $php $fixture stage-base $Base $Candidate $BaseCommit $HeadCommit $lab|Out-String)|ConvertFrom-Json
if($LASTEXITCODE -ne 0 -or -not $prep.protected_contract_unchanged){throw 'Exact pair preparation refused.'}
$runtime=Join-Path $lab 'runtime'
$bundle=& (Join-Path $windows 'Get-PosPinnedRuntime.ps1') -OutputDirectory $runtime | Out-String | ConvertFrom-Json
$public=Join-Path $lab 'base-lab-public.pem'
$publicHash=(Get-FileHash -LiteralPath $public -Algorithm SHA256).Hash.ToLowerInvariant()
$distribution=Join-Path $lab 'distribution'
& (Join-Path $windows 'New-PosOfflineInstaller.ps1') -RuntimeBundle $runtime -RuntimeManifestSha256 $bundle.manifest_sha256 -PackageDirectory (Join-Path $lab 'base-lab-package') -PublisherPublicKey $public -PublisherKeySha256 $publicHash -OutputDirectory $distribution -LabOnly
$password=ConvertTo-SecureString 'Fixture-Admin-Only-2026!' -AsPlainText -Force
& (Join-Path $distribution 'Install-POS.ps1') -ExpectedRuntimeManifestSha256 $bundle.manifest_sha256 -ExpectedPublisherKeySha256 $publicHash -InstallRoot $root -ServicePrefix $prefix -HttpPort 18091 -DatabasePort 13307 -AdminPassword $password -ConfirmFreshInstall -ConfirmLabUse
$deployment=Join-Path $root 'management'
$ownedWindows=Join-Path $deployment 'windows'
foreach($module in @('PosNative.psm1','PosLanNative.psm1','PosMaintenanceNative.psm1')){Import-Module (Join-Path $ownedWindows $module)}
$i=Get-PosMaintenanceInstall $root
if($i.state.sequence -ne $prep.prior_sequence -or $i.state.release -cne $prep.base_lab_id){throw 'Wrong disposable application baseline.'}
function Get-State{Get-Content -LiteralPath (Join-Path $root 'control\installed.json') -Raw|ConvertFrom-Json}
function Php([string[]]$Arguments,[string]$InputText='',[int]$Timeout=120){
    Invoke-PosNative -Exe $i.php -Arguments (@('-c',$i.php_ini)+$Arguments) -InputText $InputText -TimeoutSeconds $Timeout
}
function Hash([string]$Path){(Get-FileHash -LiteralPath $Path -Algorithm SHA256).Hash.ToLowerInvariant()}
function ChecksumMap([string]$Database){
    $map=@{}
    foreach($line in ((Invoke-PosSql $i 'SHOW FULL TABLES WHERE Table_type="BASE TABLE";' '' $Database) -split '\r?\n')){
        if(-not $line){continue}
        $t=($line -split '\t')[0]
        if($t -eq 'ospos_sessions'){continue}
        if($t -cnotmatch '^ospos_[A-Za-z0-9_]+$'){throw 'Unexpected table.'}
        $v=((Invoke-PosSql $i "CHECKSUM TABLE ``$t`` EXTENDED;" '' $Database 300) -split '\t')[-1]
        if($v -cnotmatch '^\d+$'){throw 'Incomplete table digest.'}
        $map[$t]=$v
    }
    if($map.Count -lt 20){throw 'Incomplete table inventory.'}
    return $map
}
function Check-Tables([hashtable]$Before,[hashtable]$After){
    if($Before.Count -ne $After.Count){throw 'Table count changed.'}
    foreach($t in $Before.Keys){if(-not $After.ContainsKey($t) -or $Before[$t] -cne $After[$t]){throw "Protected table changed: $t"}}
}
$schema=((Php @((Join-Path $deployment 'pos-application-plan.php'),'schema') ((Invoke-PosSql $i 'SELECT version FROM ospos_migrations ORDER BY version;' '' $i.state.database)+"`n")).Output|ConvertFrom-Json).schema_version
if([long]$schema -ne [long]$prep.schema){throw 'Unexpected installed schema.'}
$native=Import-Module (Join-Path $ownedWindows 'PosRuntimeNative.psm1') -Force -PassThru
$measured=& $native {param($I) Assert-PosRuntimeOwnedServices $I -Running;Get-PosWebRuntimeVersions $I} $i
$staged=(Php @($fixture,'stage-update',$Base,$Candidate,$BaseCommit,$HeadCommit,$lab,$root,[string]$schema) ($measured|ConvertTo-Json -Compress) 600).Output|ConvertFrom-Json
if($staged.candidate_manifest_sha256 -cne $prep.candidate_manifest_sha256){throw 'Candidate byte identity changed.'}
function Run-Ui([string]$Mode,[int]$Sequence){
    $live=Get-State
    $env:POS49_FIXTURE_ROOT=$root
    $env:POS49_FIXTURE_HTTP=$live.url
    $env:POS49_FIXTURE_DB=$live.database
    $env:POS_PRIVATE_FIXTURE_SEQUENCE=[string]$Sequence
    try{& python (Join-Path $PSScriptRoot 'pos-private-fast-ui.py') $Mode;if($LASTEXITCODE -ne 0){throw "Native application fixture $Mode failed."}}
    finally{Remove-Item Env:POS49_FIXTURE_ROOT,Env:POS49_FIXTURE_HTTP,Env:POS49_FIXTURE_DB,Env:POS_PRIVATE_FIXTURE_SEQUENCE -ErrorAction SilentlyContinue}
}
$updater=Join-Path $ownedWindows 'Update-PosApplication.ps1'
$delivery=Join-Path $lab 'fast-delivery'
$statePath=Join-Path $root 'control\installed.json'
Run-Ui 'open' $prep.prior_sequence
$stateHash=Hash $statePath
$denied=$false
try{& $updater -InstallRoot $root -PackageDirectory $delivery -ConfirmMaintenance|Out-Null}
catch{if($_.Exception.Message -notmatch 'Close all shifts|Close cash shifts'){throw};$denied=$true}
if(-not $denied -or (Hash $statePath) -cne $stateHash){throw 'Open-shift update not safely refused.'}
Run-Ui 'close' $prep.prior_sequence
$db=[string](Get-State).database
$before=ChecksumMap $db
$runtimePaths=@('apache\bin\httpd.exe','php\php.exe','mariadb\bin\mariadbd.exe')
$runtimeBefore=@(foreach($p in $runtimePaths){Hash (Join-Path $root ('runtime\'+$p))})
$watch=[Diagnostics.Stopwatch]::StartNew()
& $updater -InstallRoot $root -PackageDirectory $delivery -ConfirmMaintenance|Out-Null
$elapsed=$watch.Elapsed.TotalSeconds
$state=Get-State
if($state.sequence -ne $prep.candidate_sequence -or $state.database -cne $db -or [long]$state.schema_version -ne [long]$schema){throw 'Fast update altered DB or schema or activated wrong candidate.'}
if((Hash (Join-Path $root ('releases\'+$state.release+'\.pos-file-manifest.json'))) -cne $prep.candidate_manifest_sha256){throw 'Actual installed candidate file manifest differs.'}
Check-Tables $before (ChecksumMap $db)
$runtimeAfter=@(foreach($p in $runtimePaths){Hash (Join-Path $root ('runtime\'+$p))})
if(($runtimeBefore -join ',') -cne ($runtimeAfter -join ',')){throw 'Runtime bytes were altered by application update.'}
$control=Join-Path $root 'control'
$journal=Join-Path $deployment 'pos-update-journal.php'
$dirs=@(Get-ChildItem -LiteralPath $control -Directory|Where-Object {$_.Name -cmatch '^[0-9a-f]{32}$'}|Where-Object {
    $x=Get-Content -LiteralPath (Join-Path $_.FullName '000001.json') -Raw|ConvertFrom-Json
    $x.candidate.id -ceq $state.release -and $x.candidate.sequence -eq $prep.candidate_sequence
})
if($dirs.Count -ne 1){throw 'Exact update journal missing.'}
$tx=$dirs[0].Name
$work=Join-Path $control ('updatework-'+$tx)
$j=(Php @($journal,'inspect',$root,$tx)).Output|ConvertFrom-Json
if($j.state -cne 'committed' -or $j.mode -cne 'fast' -or -not $j.may_reopen){throw 'Fast journal not accepted.'}
$events=@(Get-ChildItem -LiteralPath $dirs[0].FullName -File -Filter '??????.json'|ForEach-Object {Get-Content -LiteralPath $_.FullName -Raw|ConvertFrom-Json})
$be=@($events|Where-Object state -eq 'backup_verified')
$me=@($events|Where-Object state -eq 'candidate_migrated')
if($be.Count -ne 1 -or $me.Count -ne 1){throw 'Required backup/data proof missing.'}
$b=@(Get-ChildItem -LiteralPath $work -File -Filter 'proof-backup_verified-*.json'|Where-Object {(Hash $_.FullName) -ceq $be[0].evidence_sha256})
$m=@(Get-ChildItem -LiteralPath $work -File -Filter 'proof-candidate_migrated-*.json'|Where-Object {(Hash $_.FullName) -ceq $me[0].evidence_sha256})
if($b.Count -ne 1 -or $m.Count -ne 1){throw 'Proof SHA mismatch.'}
$backup=Get-Content -LiteralPath $b[0].FullName -Raw|ConvertFrom-Json
$migration=Get-Content -LiteralPath $m[0].FullName -Raw|ConvertFrom-Json
if(-not $backup.recovery_stage_verified -or $migration.migration_executed -or -not $migration.protected_tables_verified -or -not $migration.source_unchanged){throw 'Backup or data preservation failed.'}
if(-not @(Get-ChildItem -LiteralPath (Join-Path $root 'backups') -File -Filter '*.posbackup'|Where-Object {(Hash $_.FullName) -ceq $backup.encrypted_sha256}).Count){throw 'Backup bytes missing.'}
Run-Ui 'sale' $prep.candidate_sequence
$proof=[ordered]@{format=1;state='private_fast_application_lab_passed_not_release_authority';base_commit=$BaseCommit;head_commit=$HeadCommit;prior_archive_sha256=$prep.prior_archive_sha256;candidate_archive_sha256=$prep.candidate_archive_sha256;prior_manifest_sha256=$prep.prior_manifest_sha256;candidate_manifest_sha256=$prep.candidate_manifest_sha256;schema=[long]$schema;runtime=$measured;open_shift_refused=$true;backup_verified=$true;no_migration=$true;protected_tables_verified=$true;runtime_unchanged=$true;post_update_sale_and_stock_verified=$true;elapsed_seconds=$elapsed;release_authorized=$false}
[IO.File]::WriteAllText((Join-Path $lab 'private-fast-proof.json'),($proof|ConvertTo-Json -Depth 7),[Text.UTF8Encoding]::new($false))
$proof|ConvertTo-Json -Depth 7
