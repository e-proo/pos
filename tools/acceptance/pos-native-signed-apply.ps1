#Requires -Version 5.1
#Requires -RunAsAdministrator
[CmdletBinding()]param([Parameter(Mandatory)][string]$Root,[Parameter(Mandatory)][string]$Lab)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
if($env:GITHUB_ACTIONS -ne 'true' -or $Root -cne ('C:\POSLab'+$env:GITHUB_RUN_ID)){throw 'Disposable Windows CI only.'}
$deployment=Join-Path $Root 'management';$windows=Join-Path $deployment 'windows'
foreach($module in @('PosNative.psm1','PosLanNative.psm1','PosMaintenanceNative.psm1')){Import-Module (Join-Path $windows $module)}
$i=Get-PosMaintenanceInstall $Root
if($i.state.sequence -ne 2){throw 'Expected legacy lab generation 2.'}
function Get-State{Get-Content -LiteralPath (Join-Path $Root 'control\installed.json') -Raw|ConvertFrom-Json}
function Php([string[]]$Arg,[string]$InputText='', [int]$Timeout=120){Invoke-PosNative -Exe $i.php -Arguments (@('-c',$i.php_ini)+$Arg) -InputText $InputText -TimeoutSeconds $Timeout}
function ChecksumMap([string]$Database){
    $map=@{};foreach($line in ((Invoke-PosSql $i 'SHOW FULL TABLES WHERE Table_type="BASE TABLE";' '' $Database) -split '\r?\n')){
        if(-not $line){continue};$t=($line -split '\t')[0];if($t -eq 'ospos_sessions' -or $t -eq 'ospos_migrations'){continue}
        if($t -cnotmatch '^ospos_[A-Za-z0-9_]+$'){throw 'Unexpected table.'}
        $map[$t]=((Invoke-PosSql $i "CHECKSUM TABLE ``$t`` EXTENDED;" '' $Database 300) -split '\t')[-1]
    };return $map
}
function CheckTables([hashtable]$Before,[hashtable]$After){foreach($t in $Before.Keys){if(-not $After.ContainsKey($t) -or $Before[$t] -cne $After[$t]){throw "Lost or changed table $t"}}}
$schema=((Php @((Join-Path $deployment 'pos-application-plan.php'),'schema') ((Invoke-PosSql $i 'SELECT version FROM ospos_migrations ORDER BY version;' '' $i.state.database)+"`n")).Output|ConvertFrom-Json).schema_version
$epoch=(git show -s --format=%ct $env:GITHUB_SHA).Trim()
$publisher=Join-Path $PSScriptRoot 'pos-native-update-publisher.php'
# Shared Microsoft VC++ can already be newer than the pinned offline installer.
# Read the actual owned runtime binaries and registry before minting a lab-only
# compatibility descriptor and signing fixture packages. Do not weaken the
# production measured-runtime equality check or downgrade a shared runtime.
$native=Import-Module (Join-Path $windows 'PosRuntimeNative.psm1') -PassThru
$measured=& $native {param($I) Assert-PosRuntimeOwnedServices $I -Running;Get-PosWebRuntimeVersions $I} $i
Write-Host ('Measured signed-apply lab runtime: Apache '+$measured.apache+', PHP '+$measured.php+', MariaDB '+$measured.mariadb+', VC '+$measured.vc)
$result=(Php @($publisher,(Get-Location).Path,$Root,$Lab,$env:GITHUB_SHA,$epoch,[string]$schema) ($measured|ConvertTo-Json -Compress) 600).Output|ConvertFrom-Json
$newSchema=[long]$result.new_schema
$updater=Join-Path $windows 'Update-PosApplication.ps1';$db=[string]$i.state.database
function Run-UiFixture([string]$Mode){
    $live=Get-State;$env:POS49_FIXTURE_ROOT=$Root;$env:POS49_FIXTURE_HTTP=$live.url;$env:POS49_FIXTURE_DB=$live.database
    try{& python (Join-Path $PSScriptRoot 'pos-native-postcommit-sale.py') $Mode;if($LASTEXITCODE -ne 0){throw "Native UI fixture $Mode failed."}}
    finally{Remove-Item Env:POS49_FIXTURE_ROOT,Env:POS49_FIXTURE_HTTP,Env:POS49_FIXTURE_DB -ErrorAction SilentlyContinue}
}
Run-UiFixture 'open'
$beforeRefuse=(Get-FileHash (Join-Path $Root 'control\installed.json')).Hash;$denied=$false
try{& $updater -InstallRoot $Root -PackageDirectory (Join-Path $Lab 'v2-apply\delivery-3') -ProbePort 18123 -ConfirmMaintenance|Out-Null}catch{if($_.Exception.Message -notmatch 'Close all shifts|Close cash shifts|Close all shifts'){throw};$denied=$true}
if(-not $denied -or (Get-FileHash (Join-Path $Root 'control\installed.json')).Hash -cne $beforeRefuse){throw 'Open shift was not safely denied.'}
Run-UiFixture 'close'
$before=ChecksumMap $db
Write-Host 'PASS update refused during actual open cash shift.'
$runtime=@(foreach($p in @('apache\bin\httpd.exe','php\php.exe','mariadb\bin\mariadbd.exe')){(Get-FileHash (Join-Path $Root "runtime\$p")).Hash})
$watch=[Diagnostics.Stopwatch]::StartNew()
& $updater -InstallRoot $Root -PackageDirectory (Join-Path $Lab 'v2-apply\delivery-3') -ProbePort 18123 -ConfirmMaintenance|Out-Null
$fastTime=$watch.Elapsed.TotalSeconds
$state=Get-State
if($state.sequence -ne 3 -or $state.database -cne $db -or [long]$state.schema_version -ne [long]$schema){throw 'Fast path changed the live database or wrong release.'}
CheckTables $before (ChecksumMap $db)
Write-Host 'PASS signed fast update committed while retaining live DB and financial tables.'
$watch.Restart()
& $updater -InstallRoot $Root -PackageDirectory (Join-Path $Lab 'v2-apply\delivery-4') -ProbePort 18123 -ConfirmMaintenance|Out-Null
$fullTime=$watch.Elapsed.TotalSeconds
$state=Get-State
if($state.sequence -ne 4 -or $state.database -ceq $db -or [long]$state.schema_version -ne $newSchema){throw 'Schema update did not activate isolated migrated DB.'}
CheckTables $before (ChecksumMap $state.database);CheckTables $before (ChecksumMap $db)
if((Invoke-PosSql $i 'SELECT COUNT(*) FROM ospos_pos49_lab_only;' '' $state.database) -ne '0'){throw 'New additive fixture migration not present.'}
Write-Host 'PASS signed comprehensive update: new schema isolated, protected tables and old DB retained.'
# Exercise a real authenticated post-commit cash sale over the loopback UI.
Run-UiFixture 'sale'
$posted=ChecksumMap $state.database
if((Invoke-PosSql $i 'SELECT COUNT(*) FROM ospos_sales;' '' $state.database) -ne '1'){throw 'Expected one committed fixture sale.'}
$oldState=(Get-FileHash (Join-Path $Root 'control\installed.json')).Hash
$failed=$false
try{& $updater -InstallRoot $Root -PackageDirectory (Join-Path $Lab 'v2-apply\delivery-5') -ProbePort 18123 -ConfirmMaintenance|Out-Null}catch{if($_.Exception.Message -notmatch 'Isolated candidate HTTP startup failed'){throw};$failed=$true}
if(-not $failed -or (Get-FileHash (Join-Path $Root 'control\installed.json')).Hash -cne $oldState){throw 'Failure recovery altered committed generation.'}
CheckTables $posted (ChecksumMap $state.database)
$after=@(foreach($p in @('apache\bin\httpd.exe','php\php.exe','mariadb\bin\mariadbd.exe')){(Get-FileHash (Join-Path $Root "runtime\$p")).Hash})
if(($runtime -join ',') -cne ($after -join ',')){throw 'Runtime binaries changed.'}
$j=@(foreach($dir in Get-ChildItem (Join-Path $Root 'control') -Directory|Where-Object {$_.Name -match '^[a-f0-9]{32}$'}){(Php @((Join-Path $deployment 'pos-update-journal.php'),'inspect',$Root,$dir.Name)).Output|ConvertFrom-Json})
foreach($seq in @(3,4,5)){$expected=if($seq -eq 5){'aborted'}else{'committed'};if(-not($j|Where-Object {$_.candidate.sequence -eq $seq -and $_.candidate.id -match 'beta-lab-' -and $_.state -eq $expected})){throw "Missing accepted journal $seq"}}
Write-Host 'PASS signed precommit failure retained post-commit sale and runtime.'
[IO.File]::WriteAllText((Join-Path $Lab 'pos49-evidence.json'),(@{fast=$true;comprehensive=$true;post_commit_sale=$true;failed_update_recovered=$true;fast_elapsed_seconds=$fastTime;comprehensive_elapsed_seconds=$fullTime;runtime_unchanged=$true;active_sequence=4}|ConvertTo-Json),[Text.UTF8Encoding]::new($false))
