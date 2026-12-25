#Requires -Version 5.1
#Requires -RunAsAdministrator
[CmdletBinding()]param([Parameter(Mandatory)][string]$Root,[Parameter(Mandatory)][string]$Lab,[switch]$ManagerFirst,[switch]$SchemaDelivery)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
if($env:GITHUB_ACTIONS -ne 'true' -or $env:GITHUB_RUN_ID -cnotmatch '^[0-9]+$' -or $Root -cne ('C:\POSLabMgr'+$env:GITHUB_RUN_ID)){throw 'Disposable manager runner only.'}
$launcher=Join-Path $Root 'bootstrap\windows\Invoke-PosMaintenance.ps1'
$work=Join-Path $Lab $(if($ManagerFirst){'gateway-manager-fixture'}elseif($SchemaDelivery){'gateway-schema-fixture'}else{'gateway-fixture'});[void](New-Item -ItemType Directory -Path $work)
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
    $fixture=Join-Path (Get-Location).Path 'update-gateway\test\windows-native-fixture.mjs'
    $argsList=@(('"' + $fixture + '"'),('"' + (Join-Path $Lab 'manager-fixtures') + '"'),('"' + $work + '"'));if($ManagerFirst){$argsList+=@('manager')}elseif($SchemaDelivery){$argsList+=@('schema')}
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
    # the already committed manager/runtime remain present, not offered again.
    if($SchemaDelivery){
        if($checked.state -cne 'verified_catalog' -or $checked.version -ne 8 -or @($checked.packages).Count -ne 3 -or @($checked.offers).Count -ne 1){throw 'Schema catalog aggregate or installed role filtering differs.'}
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
    if($checked.state -cne 'verified_catalog' -or @($checked.packages).Count -ne 2){throw 'Native verified catalog not offered.'}
    if($ManagerFirst){
        $application=@($checked.offers|Where-Object{$_.package_type -ceq 'application'})
        $manager=@($checked.offers|Where-Object{$_.package_type -ceq 'manager'})
        if($application.Count -ne 1 -or $application[0].compatible -or $manager.Count -ne 1 -or -not $manager[0].compatible -or -not $manager[0].space.sufficient -or $manager[0].version -cne '2.0.0'){throw 'Manager-first signed offer selection failed.'}
        $manager=$manager[0];$application=$application[0]
        $descriptorFile=Join-Path $Root 'control\update-trust.json';$oldDescriptor=(Get-FileHash -LiteralPath $descriptorFile).Hash
        $beforeCandidates=@(Get-ChildItem -LiteralPath (Join-Path $Root 'managers') -Force).Count
        function LabManagerObservation{
            $records=@(Get-ChildItem -LiteralPath (Join-Path $Root 'control\update-trust') -File|Where-Object{$_.Name -cmatch '^record-[0-9]{8}\.json$'}|Sort-Object Name)
            if(-not $records.Count){throw 'Missing protected trust journal in manager fixture.'}
            $s=([IO.File]::ReadAllText($records[-1].FullName)|ConvertFrom-Json).state
            if($s.observed.PSObject.Properties['manager']){return ($s.observed.manager|ConvertTo-Json -Compress)}
            return 'unobserved'
        }
        $beforeObservation=LabManagerObservation
        $managerBlob=Join-Path $Root ('control\gateway-cache\'+$manager.archive_sha256+'.blob')
        $appBlob=Join-Path $Root ('control\gateway-cache\'+$meta.archive_sha256+'.blob')
        if((Test-Path -LiteralPath $managerBlob) -or (Test-Path -LiteralPath $appBlob)){throw 'Payload fetched before explicit manager selection.'}
        $denied=$false;try{& $launcher -InstallRoot $Root -Action Download -PackageIndex $application.index -ExpectedPackageSha256 $application.envelope_sha256|Out-Null}catch{$denied=$true}
        if(-not $denied -or (Test-Path -LiteralPath $appBlob)){throw 'Application requiring manager 2 downloaded on manager 1.'}
        $gui=& $launcher -InstallRoot $Root -Action Center -CenterLayoutProbe
        if(-not $gui.manager_first_preview -or -not $gui.background_status -or $gui.offline_check -or $gui.online_resume){throw 'Actual manager-first center did not present and verify selected update.'}
        $download=$gui.verified_delivery
        if($download.state -cne 'verified_download' -or $download.package_type -cne 'manager' -or $download.active -or -not $download.payload_verified -or (Get-FileHash -LiteralPath (Join-Path $download.delivery 'release.zip')).Hash.ToLowerInvariant() -cne $manager.archive_sha256){throw 'Verified manager HTTPS transfer failed.'}
        $import=& $launcher -InstallRoot $Root -Action Import -PackageDirectory $download.delivery|ConvertFrom-Json
        if($import.state -cne 'verified_import' -or $import.package_type -cne 'manager' -or $import.active -or $import.envelope_sha256 -cne $manager.envelope_sha256 -or (Get-FileHash -LiteralPath $descriptorFile).Hash -cne $oldDescriptor -or (LabManagerObservation) -cne $beforeObservation -or @(Get-ChildItem -LiteralPath (Join-Path $Root 'managers') -Force).Count -ne $beforeCandidates -or (Test-Path -LiteralPath (Join-Path $Root 'control\manager-pending.json'))){throw 'Manager transfer/import changed observation, staged or activated candidate.'}
        $committed=& $launcher -InstallRoot $Root -Action ManagerUpdate -PackageDirectory $import.delivery|ConvertFrom-Json
        if($committed.state -cne 'committed' -or $committed.manager.version -cne '2.0.0'){throw 'Native HTTPS manager selection did not activate exact signed package.'}
        $after=& $launcher -InstallRoot $Root -Action Check|ConvertFrom-Json
        $appNow=@($after.offers|Where-Object{$_.package_type -ceq 'application'})
        if($appNow.Count -ne 1 -or -not $appNow[0].compatible -or @($after.offers|Where-Object{$_.package_type -ceq 'manager'}).Count -or (Test-Path -LiteralPath $appBlob)){throw 'New manager did not unlock application metadata without payload download.'}
        $pidsAfter=(Get-CimInstance Win32_Service|Where-Object {$_.Name -in @("$prefix-Apache","$prefix-MariaDB")}|Sort-Object Name|Select-Object Name,ProcessId|ConvertTo-Json -Compress)
        if($pidsBefore -cne $pidsAfter -or $stateBefore -cne (Get-FileHash -LiteralPath (Join-Path $Root 'control\installed.json')).Hash){throw 'Manager HTTPS upgrade disturbed application or services.'}
        # Revoke only disposable fixture identity before independent app/engine fixture.
        $revoke=Invoke-RestMethod -Uri ($meta.origin+'/v1/support/revoke') -TimeoutSec 15 -Method Post -Headers @{Authorization=('Bearer '+$meta.support)} -ContentType 'application/json' -Body (@{device=$meta.device}|ConvertTo-Json -Compress)
        if($revoke.state -cne 'revoked'){throw 'Manager fixture revoke failed.'}
        Remove-Item -LiteralPath $identity -Force
        Write-Host 'PASS actual HTTPS manager-first offer; blocked app archive, verified download/USB import inactive, actual manager update then app eligible without payload, services unchanged.'
        return
    }
    if(@($checked.offers).Count -ne 2 -or -not $checked.offers[0].compatible -or $checked.offers[0].notes -cne 'Disposable native manager fixture only' -or $checked.offers[0].archive_bytes -ne $meta.archive_bytes){throw 'Signed package preview failed.'}
    $runtimeOffer=@($checked.offers|Where-Object{$_.package_type -ceq 'runtime'})
    if($runtimeOffer.Count -ne 1 -or -not $runtimeOffer[0].compatible -or -not $runtimeOffer[0].space.sufficient -or $runtimeOffer[0].components.php.to -cne '8.4.29' -or $runtimeOffer[0].space.download_bytes -ne $runtimeOffer[0].archive_bytes){throw 'Signed runtime metadata offer or capacity preview failed.'}
    $runtimeOffer=$runtimeOffer[0]
    $runtimeDescriptor=(Get-FileHash -LiteralPath (Join-Path $Root 'control\update-trust.json')).Hash
    $runtimeCandidateCount=@(Get-ChildItem -LiteralPath (Join-Path $Root 'control\runtime-candidates') -Force).Count
    $blob=Join-Path $Root ('control\gateway-cache\'+$runtimeOffer.archive_sha256+'.blob')
    if(Test-Path -LiteralPath $blob){throw 'Runtime payload fetched before explicit selection.'}
    $wrongSelection=$false;try{& $launcher -InstallRoot $Root -Action Download -ExpectedPackageSha256 ('0'*64)|Out-Null}catch{$wrongSelection=$true}
    if(-not $wrongSelection){throw 'Changed selected package was not denied.'}
    # App metadata exposes the complete signed staging + transfer + DB/media budget.
    $appOffer=$checked.offers[0]
    if(-not $appOffer.space.sufficient -or $appOffer.space.download_bytes -ne $appOffer.archive_bytes -or $appOffer.space.required_bytes -le $appOffer.archive_bytes){throw 'Application full-operation capacity preview missing.'}
    $appBlob=Join-Path $Root ('control\gateway-cache\'+$appOffer.archive_sha256+'.blob')
    if(Test-Path -LiteralPath $appBlob){throw 'Application archive fetched before explicit capacity approval.'}
    $appCandidates=@(Get-ChildItem -LiteralPath (Join-Path $Root 'control\update-candidates') -Directory|ForEach-Object Name|Sort-Object)
    $appNative=Import-Module (Join-Path $Root 'management\windows\PosMaintenanceNative.psm1') -PassThru
    $blocked=$false;$appTls=[Net.ServicePointManager]::SecurityProtocol
    try{
        [Net.ServicePointManager]::SecurityProtocol=[Net.SecurityProtocolType]::Tls12
        & $appNative {
            param($root,$index,$digest)
            $original=(Get-Item Function:Get-PosReadOnlyApplicationOffer).ScriptBlock
            $script:labAppCapacityOriginal=$original
            function script:Get-PosReadOnlyApplicationOffer([object]$I,[string]$Manager,[string]$Catalog,[string]$Package,[string]$Manifest,[long]$RemainingDownload=0,[long]$DeliveryCopy=0){
                $real=& $script:labAppCapacityOriginal $I $Manager $Catalog $Package $Manifest $RemainingDownload $DeliveryCopy
                $real.space.available_bytes=[long]($real.space.required_bytes-1MB);$real.space.shortfall_bytes=1MB;$real.space.sufficient=$false
                $real
            }
            try{
                $i=Get-PosMaintenanceInstall $root;$manager=Join-Path $root 'management';$plan=Join-Path $manager 'pos-application-plan.php'
                $ledger=Invoke-PosSql $i 'SELECT version FROM ospos_migrations ORDER BY version;' '' $i.state.database
                $schema=(Invoke-PosNative -Exe $i.php -Arguments @('-c',$i.php_ini,$plan,'schema') -InputText ($ledger+"`n")).Output|ConvertFrom-Json
                Invoke-PosGatewayMaintenance $i $manager 'Download' $schema.schema_version '' $null $index $digest
            }finally{Set-Item Function:script:Get-PosReadOnlyApplicationOffer $original;Remove-Variable labAppCapacityOriginal -Scope Script -ErrorAction SilentlyContinue}
        } $Root $appOffer.index $appOffer.envelope_sha256 | Out-Null
    }catch{$blocked=$_.Exception.Message -like '*Insufficient disk space*'}finally{[Net.ServicePointManager]::SecurityProtocol=$appTls}
    $appNow=@(Get-ChildItem -LiteralPath (Join-Path $Root 'control\update-candidates') -Directory|ForEach-Object Name|Sort-Object)
    if(-not $blocked -or (Test-Path -LiteralPath $appBlob) -or (($appCandidates -join ',') -cne ($appNow -join ',')) -or (Get-FileHash -LiteralPath (Join-Path $Root 'control\installed.json')).Hash -cne $stateBefore){throw 'Application capacity denial did not preserve active installation and avoid archive/staging.'}
    Write-Host 'PASS actual signed application metadata with simulated insufficient peak capacity denies archive and staging.'
    Write-Host 'PASS verified release notes and compatibility, changed download selection denied.'
    Write-Host 'PASS HTTPS enrollment, DPAPI-backed identity, signed catalog verified by pinned root.'
    # Simulate lost/tampered local credential record without changing POS.
    Write-Host 'GATEWAY: checking tampered DPAPI identity rejection.'
    $damaged=[byte[]]$encrypted.Clone();$damaged[$damaged.Length-1]=$damaged[$damaged.Length-1] -bxor 1
    [IO.File]::WriteAllBytes($identity,$damaged)
    $rejected=$false;try{& $launcher -InstallRoot $Root -Action Check|Out-Null}catch{$rejected=$true}finally{[IO.File]::WriteAllBytes($identity,$encrypted)}
    if(-not $rejected){throw 'Tampered DPAPI record accepted.'}
    Write-Host 'GATEWAY: exercising real WinForms offer, interruption and resume.'
    $gui=& $launcher -InstallRoot $Root -Action Center -CenterLayoutProbe
    if(-not $gui.online_resume -or $gui.offline_check -or -not $gui.background_status -or -not $gui.busy_close_blocked){throw 'Live online WinForms acceptance failed.'}
    $partialBytes=$gui.partial_bytes
    $download=$gui.verified_delivery
    if($partialBytes -le 0 -or $download.state -cne 'verified_download' -or $download.active -or (Get-FileHash -LiteralPath (Join-Path $download.delivery 'release.zip')).Hash.ToLowerInvariant() -cne $meta.archive_sha256){throw 'Resumed native GUI download failed verification.'}
    $stats=Get-Content -LiteralPath (Join-Path $work 'stats.json') -Raw|ConvertFrom-Json
    if(-not $stats.cut -or $stats.ranges -lt 1){throw 'No actual resumed Range request.'}
    # Lab-only simulation of a shrinking disk measurement, using the
    # actual signed HTTPS offer and verified byte downloader. No OS volume
    # filling, no product environment switch and no change to the fixture DB.
    $native=Import-Module (Join-Path $Root 'management\windows\PosMaintenanceNative.psm1') -PassThru
    $descriptorFile=Join-Path $Root 'control\update-trust.json'
    function LabRuntimeObservation{
        $records=@(Get-ChildItem -LiteralPath (Join-Path $Root 'control\update-trust') -File -Filter 'record-????????.json'|Sort-Object Name)
        if(-not $records.Count){throw 'Missing protected trust journal in fixture.'}
        $state=([IO.File]::ReadAllText($records[-1].FullName)|ConvertFrom-Json).state
        if($state.observed.PSObject.Properties['runtime']){return ($state.observed.runtime|ConvertTo-Json -Compress)}
        return 'unobserved'
    }
    $stateDigest=LabRuntimeObservation
    $part=Join-Path $Root ('control\gateway-cache\'+$runtimeOffer.archive_sha256+'.part')
    # Compute the real selected delivery path using the signed catalog bytes.
    $catalogHash=(Get-FileHash -LiteralPath (Join-Path $download.delivery 'catalog.json')).Hash.ToLowerInvariant()
    $deliveryCache=Join-Path $Root ('control\gateway-cache\delivery-'+$runtimeOffer.envelope_sha256+'-'+$catalogHash)
    $tls=[Net.ServicePointManager]::SecurityProtocol
    try{
        [Net.ServicePointManager]::SecurityProtocol=[Net.SecurityProtocolType]::Tls12
        foreach($faultAt in @(1,2)){
            $blocked=$false
            try{
                & $native {
                    param($root,$index,$digest,$failAt)
                    $original=(Get-Command Get-PosReadOnlyRuntimeOffer -CommandType Function).ScriptBlock
                    $script:labCapacityOriginal=$original;$script:labCapacityCount=0;$script:labCapacityFailAt=$failAt
                    function script:Get-PosReadOnlyRuntimeOffer([object]$I,[string]$Catalog,[string]$Package,[string]$Manifest,[long]$RemainingDownload=0,[long]$DeliveryCopy=0){
                        $real=& $script:labCapacityOriginal $I $Catalog $Package $Manifest $RemainingDownload $DeliveryCopy
                        $script:labCapacityCount++
                        if($script:labCapacityCount -eq $script:labCapacityFailAt){
                            $real.space.available_bytes=[long]($real.space.required_bytes-1MB);$real.space.shortfall_bytes=1MB;$real.space.sufficient=$false
                        }
                        $real
                    }
                    try{
                        $i=Get-PosMaintenanceInstall $root
                        $dbSchema=Invoke-PosSql $i 'SELECT version FROM ospos_migrations ORDER BY version;' '' $i.state.database
                        $schema=(Invoke-PosNative -Exe $i.php -Arguments @('-c',$i.php_ini,(Join-Path $root 'bootstrap\pos-manager.php'),'schema') -InputText ($dbSchema+"`n")).Output|ConvertFrom-Json
                        Invoke-PosGatewayMaintenance $i (Join-Path $root 'management') 'Download' $schema.schema_version '' $null $index $digest
                    }finally{Set-Item Function:script:Get-PosReadOnlyRuntimeOffer $original;Remove-Variable labCapacityOriginal,labCapacityCount,labCapacityFailAt -Scope Script -ErrorAction SilentlyContinue}
                } $Root $runtimeOffer.index $runtimeOffer.envelope_sha256 $faultAt|Out-Null
            }catch{$blocked=$_.Exception.Message -like '*Insufficient disk space*'}
            if(-not $blocked -or (Test-Path -LiteralPath (Join-Path $deliveryCache 'release.zip')) -or (Test-Path -LiteralPath (Join-Path $Root 'control\runtime-pending.json')) -or $runtimeDescriptor -cne (Get-FileHash -LiteralPath $descriptorFile).Hash -or $stateDigest -cne (LabRuntimeObservation)){throw 'Low-space simulation did not preserve update state and block delivery copy.'}
            if($faultAt -eq 1 -and ((Test-Path -LiteralPath $blob) -or (Test-Path -LiteralPath $part))){throw 'Insufficient peak space downloaded runtime payload.'}
            if($faultAt -eq 2 -and -not(Test-Path -LiteralPath $blob)){throw 'Post-download capacity simulation did not retain verified payload for retry.'}
        }
    }finally{[Net.ServicePointManager]::SecurityProtocol=$tls}
    Write-Host 'PASS simulated insufficient peak capacity before payload and after real HTTPS payload, no observation/activation; cached bytes retained for retry.'
    $runtimeDownload=& $launcher -InstallRoot $Root -Action Download -PackageIndex $runtimeOffer.index -ExpectedPackageSha256 $runtimeOffer.envelope_sha256|ConvertFrom-Json
    if($runtimeDownload.state -cne 'verified_download' -or $runtimeDownload.package_type -cne 'runtime' -or $runtimeDownload.active -or (Get-FileHash -LiteralPath (Join-Path $runtimeDownload.delivery 'release.zip')).Hash.ToLowerInvariant() -cne $runtimeOffer.archive_sha256 -or $runtimeDescriptor -cne (Get-FileHash -LiteralPath (Join-Path $Root 'control\update-trust.json')).Hash -or @((Get-ChildItem -LiteralPath (Join-Path $Root 'control\runtime-candidates') -Force)).Count -ne $runtimeCandidateCount){throw 'Runtime download changed installed compatibility or staged/activated payload.'}
    if($stateDigest -cne (LabRuntimeObservation)){throw 'Verified runtime transfer unexpectedly observed package.'}
    Write-Host 'PASS actual HTTPS runtime metadata preview, full capacity budget, signed download independent of application, no runtime observation/activation.'
    Write-Host 'GATEWAY: rotating and revoking credential.'
    $rotated=& $launcher -InstallRoot $Root -Action RotateCredential|ConvertFrom-Json
    if($rotated.state -cne 'rotated' -or $rotated.device -cne $meta.device){throw 'Native credential rotation failed.'}
    $again=& $launcher -InstallRoot $Root -Action Check|ConvertFrom-Json
    if($again.state -cne 'verified_catalog'){throw 'Rotated credential cannot check.'}
    $revoke=Invoke-RestMethod -Uri ($meta.origin+'/v1/support/revoke') -TimeoutSec 15 -Method Post -Headers @{Authorization=('Bearer '+$meta.support)} -ContentType 'application/json' -Body (@{device=$meta.device}|ConvertTo-Json -Compress)
    if($revoke.state -cne 'revoked'){throw 'Fixture device revoke failed.'}
    $denied=$false;try{& $launcher -InstallRoot $Root -Action Check|Out-Null}catch{$denied=$true}
    if(-not $denied){throw 'Revoked native credential still authorized.'}
    $pidsAfter=(Get-CimInstance Win32_Service|Where-Object {$_.Name -in @("$prefix-Apache","$prefix-MariaDB")}|Sort-Object Name|Select-Object Name,ProcessId|ConvertTo-Json -Compress)
    if($pidsBefore -cne $pidsAfter -or $stateBefore -cne (Get-FileHash -LiteralPath (Join-Path $Root 'control\installed.json')).Hash){throw 'Gateway operation affected active POS.'}
    $login=Invoke-WebRequest -UseBasicParsing -Uri 'http://127.0.0.1:18091/login' -TimeoutSec 10
    if($login.StatusCode -ne 200){throw 'POS stopped after revoked credential.'}
    Write-Host 'PASS real HTTPS interrupted download resumed with Range, independently verified application, credential rotation/revocation and healthy offline POS.'
    [IO.File]::WriteAllText((Join-Path $Lab 'pos52-evidence.json'),(@{enrolled=$true;dpapi_tamper_denied=$true;archive_bytes=$meta.archive_bytes;partial_bytes=$partialBytes;range_requests=$stats.ranges;signed_verified=$true;real_gui_online_resume=$true;rotated=$true;revoked=$true;live_pids_preserved=$true;pos_login_ready=$true;runtime_metadata_only=$true;runtime_verified_inactive=$true;runtime_low_space_simulation=$true}|ConvertTo-Json),[Text.UTF8Encoding]::new($false))
    # Preserve only path to independently verified delivery for existing Apply.
    $download.delivery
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
