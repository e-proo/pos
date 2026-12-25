#Requires -Version 5.1
#Requires -RunAsAdministrator
[CmdletBinding()]param([Parameter(Mandatory)][string]$Root,[Parameter(Mandatory)][string]$Lab)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
if($env:GITHUB_ACTIONS -ne 'true' -or $env:GITHUB_RUN_ID -cnotmatch '^[0-9]+$' -or $Root -cne ('C:\POSLabMgr'+$env:GITHUB_RUN_ID)){throw 'Disposable manager runner only.'}
$launcher=Join-Path $Root 'bootstrap\windows\Invoke-PosMaintenance.ps1'
$work=Join-Path $Lab 'gateway-schema-focused-fixture';[void](New-Item -ItemType Directory -Path $work)
& "$env:SystemRoot\System32\icacls.exe" $work '/inheritance:r' '/grant:r' '*S-1-5-18:(OI)(CI)(F)' '*S-1-5-32-544:(OI)(CI)(F)'|Out-Null
if($LASTEXITCODE -ne 0){throw 'Cannot protect gateway fixture.'}
$cert=$null;$process=$null;$publicCert=$null;$rootStore=$null
try{
    Write-Host 'GATEWAY: checking disconnected manager.'
    $offline=& $launcher -InstallRoot $Root -Action Check|ConvertFrom-Json
    if($offline.state -cne 'not_connected'){throw 'Offline check is not explicit.'}
    Write-Host 'GATEWAY: generating disposable localhost TLS certificate.'
    $cert=New-SelfSignedCertificate -DnsName 'localhost' -CertStoreLocation 'Cert:\CurrentUser\My' -KeyExportPolicy Exportable -NotAfter ([DateTime]::Now.AddHours(2))
    $pass=[guid]::NewGuid().ToString('N');$secure=ConvertTo-SecureString $pass -AsPlainText -Force
    [void](Export-PfxCertificate -Cert $cert -FilePath (Join-Path $work 'cert.pfx') -Password $secure)
    [IO.File]::WriteAllText((Join-Path $work 'pfx-pass.txt'),$pass,[Text.UTF8Encoding]::new($false))
    [void](Export-Certificate -Cert $cert -FilePath (Join-Path $work 'cert.cer'))
    # Adding to CurrentUser\Root can display an interactive Windows trust dialog on CI.
    # Trust only this fresh public certificate in the disposable elevated runner's machine store.
    # The production HTTP client still performs normal hostname and chain verification.
    Write-Host 'GATEWAY: installing temporary test trust anchor without interactive UI.'
    $publicCert=[Security.Cryptography.X509Certificates.X509Certificate2]::new((Join-Path $work 'cert.cer'))
    $rootStore=[Security.Cryptography.X509Certificates.X509Store]::new('Root','LocalMachine')
    $rootStore.Open([Security.Cryptography.X509Certificates.OpenFlags]::ReadWrite)
    try{$rootStore.Add($publicCert)}finally{$rootStore.Close()}
    if(-not(Test-Path ('Cert:\LocalMachine\Root\'+$cert.Thumbprint))){throw 'Temporary TLS trust anchor not installed.'}
    Write-Host 'GATEWAY: starting isolated HTTPS fixture.'
    $fixture=Join-Path (Get-Location).Path 'tools\acceptance\pos-native-schema-focused-gateway.mjs'
    $argsList=@(('"' + $fixture + '"'),('"' + (Join-Path $Lab 'manager-fixtures') + '"'),('"' + $work + '"'))
    $process=Start-Process -FilePath (Get-Command node.exe).Source -ArgumentList $argsList -PassThru -NoNewWindow -RedirectStandardOutput (Join-Path $work 'fixture.out') -RedirectStandardError (Join-Path $work 'fixture.err')
    $ready=Join-Path $work 'ready.json'
    for($n=0;$n -lt 90 -and -not(Test-Path -LiteralPath $ready);$n++){if($process.HasExited){throw 'Gateway fixture stopped.'};Start-Sleep -Seconds 1}
    if(-not(Test-Path -LiteralPath $ready)){throw 'Gateway fixture readiness timed out.'}
    $meta=Get-Content -LiteralPath $ready -Raw|ConvertFrom-Json
    $code=ConvertTo-SecureString $meta.activation -AsPlainText -Force
    $stateBefore=(Get-FileHash -LiteralPath (Join-Path $Root 'control\installed.json')).Hash
    $prefix=Split-Path -Leaf $Root
    $pidsBefore=(Get-CimInstance Win32_Service|Where-Object {$_.Name -in @("$prefix-Apache","$prefix-MariaDB")}|Sort-Object Name|Select-Object Name,ProcessId|ConvertTo-Json -Compress)
    Write-Host 'GATEWAY: enrolling device via validated HTTPS.'
    $enrolled=& $launcher -InstallRoot $Root -Action Enroll -GatewayOrigin $meta.origin -ActivationCode $code|ConvertFrom-Json
    if($enrolled.state -cne 'enrolled' -or $enrolled.device -cne $meta.device){throw 'Native enrollment failed.'}
    $identity=Join-Path $Root 'control\gateway-identity.dpapi'
    $encrypted=[IO.File]::ReadAllBytes($identity)
    if([Text.Encoding]::ASCII.GetString($encrypted).Contains($meta.activation)){throw 'Credential exposed.'}
    $status=& $launcher -InstallRoot $Root -Action Status|ConvertFrom-Json;if(-not $status.gateway_configured){throw 'Gateway status not configured.'}
    Write-Host 'GATEWAY: verifying signed catalog.'
    $checked=& $launcher -InstallRoot $Root -Action Check|ConvertFrom-Json
    # Schema delivery uses the same pinned root and a later aggregate catalog;
    # The committed manager remains present; runtime upgrades are not part of focused coverage.
    & {
        if($checked.state -cne 'verified_catalog' -or $checked.version -ne 8 -or @($checked.packages).Count -ne 2 -or @($checked.offers).Count -ne 1){throw 'Schema catalog aggregate or installed role filtering differs.'}
        $schemaOffer=$checked.offers[0]
        if($schemaOffer.package_type -cne 'application' -or $schemaOffer.sequence -ne 3 -or $schemaOffer.migration -cne 'schema' -or -not $schemaOffer.compatible -or -not $schemaOffer.space.sufficient){throw 'Signed schema offer not compatible.'}
        $blob=Join-Path $Root ('control\gateway-cache\'+$schemaOffer.archive_sha256+'.blob')
        if(Test-Path -LiteralPath $blob){throw 'Schema archive fetched before explicit selection.'}
        # Simulate one low-space measurement AFTER a real complete HTTPS
        # transfer. The actual product has no capacity override; this is
        # scoped inside the test module, removed immediately after denial.
        $appNative=Import-Module (Join-Path $Root 'management\windows\PosMaintenanceNative.psm1') -PassThru
        $beforeCandidates=@(Get-ChildItem -LiteralPath (Join-Path $Root 'control\update-candidates') -Directory|ForEach-Object Name|Sort-Object)
        $cut=$false;$schemaTls=[Net.ServicePointManager]::SecurityProtocol
        try{
            [Net.ServicePointManager]::SecurityProtocol=[Net.SecurityProtocolType]::Tls12
            & $appNative {
                param($root,$index,$digest)
                $original=(Get-Item Function:Get-PosReadOnlyApplicationOffer).ScriptBlock
                $script:schemaCapacityOriginal=$original;$script:schemaCapacityCount=0
                function script:Get-PosReadOnlyApplicationOffer([object]$I,[string]$Manager,[string]$Catalog,[string]$Package,[string]$Manifest,[long]$RemainingDownload=0,[long]$DeliveryCopy=0){
                    $real=& $script:schemaCapacityOriginal $I $Manager $Catalog $Package $Manifest $RemainingDownload $DeliveryCopy
                    $script:schemaCapacityCount++
                    if($script:schemaCapacityCount -eq 2){$real.space.available_bytes=[long]($real.space.required_bytes-1MB);$real.space.shortfall_bytes=1MB;$real.space.sufficient=$false}
                    $real
                }
                try{
                    $i=Get-PosMaintenanceInstall $root;$manager=Join-Path $root 'management';$plan=Join-Path $manager 'pos-application-plan.php'
                    $ledger=Invoke-PosSql $i 'SELECT version FROM ospos_migrations ORDER BY version;' '' $i.state.database
                    $schema=(Invoke-PosNative -Exe $i.php -Arguments @('-c',$i.php_ini,$plan,'schema') -InputText ($ledger+"`n")).Output|ConvertFrom-Json
                    Invoke-PosGatewayMaintenance $i $manager 'Download' $schema.schema_version '' $null $index $digest
                }finally{Set-Item Function:script:Get-PosReadOnlyApplicationOffer $original;Remove-Variable schemaCapacityOriginal,schemaCapacityCount -Scope Script -ErrorAction SilentlyContinue}
            } $Root $schemaOffer.index $schemaOffer.envelope_sha256 | Out-Null
        }catch{$cut=$_.Exception.Message -like '*Insufficient disk space*'}finally{[Net.ServicePointManager]::SecurityProtocol=$schemaTls}
        $afterCandidates=@(Get-ChildItem -LiteralPath (Join-Path $Root 'control\update-candidates') -Directory|ForEach-Object Name|Sort-Object)
        if(-not $cut -or -not(Test-Path -LiteralPath $blob) -or (Get-FileHash -LiteralPath $blob -Algorithm SHA256).Hash.ToLowerInvariant() -cne $schemaOffer.archive_sha256 -or ($beforeCandidates -join ',') -cne ($afterCandidates -join ',') -or (Get-FileHash -LiteralPath (Join-Path $Root 'control\installed.json')).Hash -cne $stateBefore){throw 'Schema low-space denial lost verified payload or staged/activated application.'}
        $download=& $launcher -InstallRoot $Root -Action Download -PackageIndex $schemaOffer.index -ExpectedPackageSha256 $schemaOffer.envelope_sha256|ConvertFrom-Json
        if($download.state -cne 'verified_download' -or $download.package_type -cne 'application' -or $download.mode -cne 'comprehensive' -or $download.active -or (Get-FileHash -LiteralPath (Join-Path $download.delivery 'release.zip')).Hash.ToLowerInvariant() -cne $schemaOffer.archive_sha256){throw 'Actual online schema delivery verification failed.'}
        $revoke=Invoke-RestMethod -Uri ($meta.origin+'/v1/support/revoke') -TimeoutSec 15 -Method Post -Headers @{Authorization=('Bearer '+$meta.support)} -ContentType 'application/json' -Body (@{device=$meta.device}|ConvertTo-Json -Compress)
        if($revoke.state -cne 'revoked'){throw 'Schema fixture revocation failed.'}
        $pidsAfter=(Get-CimInstance Win32_Service|Where-Object {$_.Name -in @("$prefix-Apache","$prefix-MariaDB")}|Sort-Object Name|Select-Object Name,ProcessId|ConvertTo-Json -Compress)
        if($pidsBefore -cne $pidsAfter -or $stateBefore -cne (Get-FileHash -LiteralPath (Join-Path $Root 'control\installed.json')).Hash){throw 'Schema delivery affected live services or active generation.'}
        Write-Host 'PASS actual signed schema app archive over HTTPS; simulated post-transfer low-space denial retained verified cache, safe retry, no activation before maintenance.'
        return $download.delivery
    }
}finally{
    if($process -and -not $process.HasExited){Stop-Process -Id $process.Id -Force;[void]$process.WaitForExit(10000)}
    if($rootStore -and $publicCert){
        $rootStore.Open([Security.Cryptography.X509Certificates.OpenFlags]::ReadWrite)
        try{$rootStore.Remove($publicCert)}finally{$rootStore.Close();$publicCert.Dispose()}
    }
    if($cert){$path='Cert:\CurrentUser\My\'+$cert.Thumbprint;if(Test-Path $path){Remove-Item -LiteralPath $path -Force}}
    Write-Host 'GATEWAY: removed temporary TLS trust anchor and fixture.'
    if(Test-Path -LiteralPath $work){Remove-Item -LiteralPath $work -Recurse -Force}
}
