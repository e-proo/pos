#Requires -Version 5.1
#Requires -RunAsAdministrator
[CmdletBinding()]param([Parameter(Mandatory)][string]$Root,[Parameter(Mandatory)][string]$Lab,[Parameter(Mandatory)][long]$TargetSchema,[switch]$Focused)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
if($env:GITHUB_ACTIONS -ne 'true' -or $env:GITHUB_RUN_ID -cnotmatch '^[0-9]+$' -or $Root -cne ('C:\POSLabMgr'+$env:GITHUB_RUN_ID)){throw 'Disposable native schema fixture only.'}
$launcher=Join-Path $Root 'bootstrap\windows\Invoke-PosMaintenance.ps1'
$manager=Join-Path $Root 'management'
foreach($m in @('PosNative.psm1','PosLanNative.psm1','PosMaintenanceNative.psm1')){Import-Module (Join-Path $manager ('windows\'+$m))}
$i=Get-PosMaintenanceInstall $Root
if($i.state.sequence -ne 2 -or (Invoke-PosSql $i 'SELECT COUNT(*) FROM ospos_sales;' '' $i.state.database) -ne '4'){throw 'Expected actual previously reconciled runtime test generation.'}
# Require precisely the disposable next timestamp derived by the hosted
# publisher, not an arbitrary migration target. Verify the installed
# descriptor against the actual current database ledger before any mutation.
$ledgerSchema=Invoke-PosSql $i 'SELECT MAX(version) FROM ospos_migrations;' '' $i.state.database
if($ledgerSchema -cnotmatch '^\d{14}$' -or [long]$ledgerSchema -ne [long]$i.state.schema_version){throw 'Unexpected installed schema ledger.'}
try{
    $schemaTime=[DateTime]::ParseExact($ledgerSchema,'yyyyMMddHHmmss',[Globalization.CultureInfo]::InvariantCulture,[Globalization.DateTimeStyles]::None)
    $expectedSchema=[long]$schemaTime.AddSeconds(1).ToString('yyyyMMddHHmmss',[Globalization.CultureInfo]::InvariantCulture)
}catch{throw 'Invalid disposable schema timestamp.'}
if($TargetSchema -ne $expectedSchema -or $TargetSchema -le [long]$ledgerSchema){throw 'Unexpected disposable schema target.'}
function State{[IO.File]::ReadAllText((Join-Path $Root 'control\installed.json'))|ConvertFrom-Json}
function BusinessChecksums([string]$database){
    $map=@{}
    foreach($line in ((Invoke-PosSql $i 'SHOW FULL TABLES WHERE Table_type="BASE TABLE";' '' $database) -split '\r?\n')){
        if(-not $line){continue};$table=($line -split '\t')[0]
        if($table -in @('ospos_migrations','ospos_sessions')){continue}
        if($table -cnotmatch '^ospos_[a-zA-Z0-9_]+$'){throw 'Unexpected business table identity.'}
        $r=Invoke-PosSql $i "CHECKSUM TABLE ``$table`` EXTENDED;" '' $database 300
        $value=($r -split '\t')[-1];if($value -notmatch '^\d+$'){throw 'Unable to verify business table checksum.'}
        $map[$table]=$value
    }
    if($map.Count -lt 20){throw 'Incomplete business table inventory.'}
    $map
}
function Same-Business([hashtable]$Before,[hashtable]$After){
    foreach($table in $Before.Keys){if(-not $After.ContainsKey($table) -or $Before[$table] -cne $After[$table]){throw "Lost or changed protected table $table"}}
}
function Run-Finance([string]$Mode){
    $env:POS56_SCHEMA_FIXTURE_ROOT=$Root
    try{& python (Join-Path $PSScriptRoot 'pos56-financial-rehearsal.py') $Mode;if($LASTEXITCODE -ne 0){throw "POS56 financial fixture $Mode failed: $LASTEXITCODE"}}
    finally{Remove-Item Env:POS56_SCHEMA_FIXTURE_ROOT -ErrorAction SilentlyContinue}
}
Run-Finance 'before'
$original=State;$oldDb=[string]$original.database
$before=BusinessChecksums $oldDb
$oldRuntime=@(foreach($path in @('runtime\apache\bin\httpd.exe','runtime\php\php.exe','runtime\mariadb\bin\mariadbd.exe')){
    (Get-FileHash -LiteralPath (Join-Path $Root $path) -Algorithm SHA256).Hash
})
# The previous disposable HTTPS fixture explicitly revoked its identity.
# This cleanup is scoped to the exact CI-owned fresh installation only.
$identity=Join-Path $Root 'control\gateway-identity.dpapi'
if($Focused){
    if(Test-Path -LiteralPath $identity){throw 'Focused fresh installation must have no prior identity.'}
    $delivery=& (Join-Path $PSScriptRoot 'pos-native-schema-focused-gateway.ps1') -Root $Root -Lab $Lab
}else{
    if(-not(Test-Path -LiteralPath $identity -PathType Leaf)){throw 'Expected previous revoked disposable gateway identity.'}
    Remove-Item -LiteralPath $identity -Force
    $delivery=& (Join-Path $PSScriptRoot 'pos-native-gateway.ps1') -Root $Root -Lab $Lab -SchemaDelivery
}
if(-not $delivery -or (Get-FileHash -LiteralPath (Join-Path $delivery 'release.zip') -Algorithm SHA256).Hash -cne (Get-FileHash -LiteralPath (Join-Path $Lab 'manager-fixtures\app-schema-3\release.zip') -Algorithm SHA256).Hash){throw 'Schema HTTPS delivery differs from signed source bytes.'}
Same-Business $before (BusinessChecksums $oldDb)
$result=& $launcher -InstallRoot $Root -Action Apply -PackageDirectory $delivery -ConfirmMaintenance|ConvertFrom-Json
$new=State
if($result.state -cne 'application_update_complete' -or $new.sequence -ne 3 -or [long]$new.schema_version -ne $TargetSchema -or $new.database -ceq $oldDb -or $new.url -cne $original.url -or (Test-Path -LiteralPath $i.gate)){throw 'Actual comprehensive schema update failed to commit new isolated DB.'}
Same-Business $before (BusinessChecksums $oldDb)
Same-Business $before (BusinessChecksums $new.database)
if((Invoke-PosSql $i 'SELECT COUNT(*) FROM ospos_pos56_lab_only;' '' $new.database) -ne '0'){throw 'Additive fixture migration not present.'}
Write-Host 'PASS actual HTTPS schema update committed isolated migrated database; historical business tables and original database match exact checksums.'
Run-Finance 'after'
Same-Business $before (BusinessChecksums $oldDb)
$runtimeAfter=@(foreach($path in @('runtime\apache\bin\httpd.exe','runtime\php\php.exe','runtime\mariadb\bin\mariadbd.exe')){
    (Get-FileHash -LiteralPath (Join-Path $Root $path) -Algorithm SHA256).Hash
})
if(($oldRuntime -join ',') -cne ($runtimeAfter -join ',') -or (Invoke-PosSql $i 'SELECT COUNT(*) FROM ospos_sales;' '' $new.database) -ne '8' -or (Get-PosOpenShiftCount (Get-PosMaintenanceInstall $Root)) -ne 0){throw 'Updated app disturbed runtime or financial completion.'}
Write-Host 'PASS new post-schema customer collections, linked return, sale and closed shift; old database unchanged, runtime bytes preserved.'
[IO.File]::WriteAllText((Join-Path $Lab 'pos56-schema-finance-evidence.json'),([ordered]@{
    commercial=$false;focused=[bool]$Focused;fixture='synthetic_additive_migration';commit=$env:GITHUB_SHA;native_run_id=[long]$env:GITHUB_RUN_ID
    from_sequence=2;to_sequence=3;target_schema=$TargetSchema;archive_sha256=(Get-FileHash -LiteralPath (Join-Path $delivery 'release.zip') -Algorithm SHA256).Hash.ToLowerInvariant()
    actual_https_download=$true;post_transfer_low_space_simulated=$true;historical_table_count=$before.Count
    old_database_unchanged=$true;runtime_unchanged=$true;before_customer_debt=400;before_cash_counted=9200;after_customer_debt=0;after_cash_counted=1400;remaining_supplier_sar=6
}|ConvertTo-Json),[Text.UTF8Encoding]::new($false))
