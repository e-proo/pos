#Requires -Version 5.1
#Requires -RunAsAdministrator
[CmdletBinding()]param([Parameter(Mandatory)][string]$Root,[Parameter(Mandatory)][string]$Lab)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
if($env:GITHUB_ACTIONS -ne 'true' -or $env:GITHUB_RUN_ID -cnotmatch '^[0-9]+$' -or $Root -cne ('C:\POSLabMgr'+$env:GITHUB_RUN_ID)){throw 'Disposable manager runner only.'}
$launcher=Join-Path $Root 'bootstrap\windows\Invoke-PosMaintenance.ps1'
$work=Join-Path $Lab 'gateway-fixture';[void](New-Item -ItemType Directory -Path $work)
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
    $process=Start-Process -FilePath (Get-Command node.exe).Source -ArgumentList @(('"' + $fixture + '"'),('"' + (Join-Path $Lab 'manager-fixtures') + '"'),('"' + $work + '"')) -PassThru -NoNewWindow -RedirectStandardOutput (Join-Path $work 'fixture.out') -RedirectStandardError (Join-Path $work 'fixture.err')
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
    if($checked.state -cne 'verified_catalog' -or @($checked.packages).Count -ne 1){throw 'Native verified catalog not offered.'}
    if(@($checked.offers).Count -ne 1 -or -not $checked.offers[0].compatible -or $checked.offers[0].notes -cne 'Disposable native manager fixture only' -or $checked.offers[0].archive_bytes -ne $meta.archive_bytes){throw 'Signed package preview failed.'}
    $wrongSelection=$false;try{& $launcher -InstallRoot $Root -Action Download -ExpectedPackageSha256 ('0'*64)|Out-Null}catch{$wrongSelection=$true}
    if(-not $wrongSelection){throw 'Changed selected package was not denied.'}
    Write-Host 'PASS verified release notes and compatibility, changed download selection denied.'
    Write-Host 'PASS HTTPS enrollment, DPAPI-backed identity, signed catalog verified by pinned root.'
    # Simulate lost/tampered local credential record without changing POS.
    Write-Host 'GATEWAY: checking tampered DPAPI identity rejection.'
    $damaged=[byte[]]$encrypted.Clone();$damaged[$damaged.Length-1]=$damaged[$damaged.Length-1] -bxor 1
    [IO.File]::WriteAllBytes($identity,$damaged)
    $rejected=$false;try{& $launcher -InstallRoot $Root -Action Check|Out-Null}catch{$rejected=$true}finally{[IO.File]::WriteAllBytes($identity,$encrypted)}
    if(-not $rejected){throw 'Tampered DPAPI record accepted.'}
    Write-Host 'GATEWAY: interrupting first archive download.'
    $interrupted=$false;try{& $launcher -InstallRoot $Root -Action Download -ExpectedPackageSha256 $checked.offers[0].envelope_sha256|Out-Null}catch{$interrupted=$true}
    if(-not $interrupted){throw 'Interrupted archive unexpectedly downloaded.'}
    $partial=Join-Path $Root ('control\gateway-cache\'+$meta.archive_sha256+'.part')
    if(-not(Test-Path -LiteralPath $partial) -or (Get-Item -LiteralPath $partial).Length -le 0){throw 'Interrupted download did not retain partial bytes.'}
    $partialBytes=(Get-Item -LiteralPath $partial).Length
    Write-Host 'GATEWAY: resuming partial archive and verifying delivery.'
    $download=& $launcher -InstallRoot $Root -Action Download -ExpectedPackageSha256 $checked.offers[0].envelope_sha256|ConvertFrom-Json
    if($download.state -cne 'verified_download' -or $download.active -or (Get-FileHash -LiteralPath (Join-Path $download.delivery 'release.zip')).Hash.ToLowerInvariant() -cne $meta.archive_sha256){throw 'Resumed native download failed verification.'}
    $stats=Get-Content -LiteralPath (Join-Path $work 'stats.json') -Raw|ConvertFrom-Json
    if(-not $stats.cut -or $stats.ranges -lt 1){throw 'No actual resumed Range request.'}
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
    [IO.File]::WriteAllText((Join-Path $Lab 'pos52-evidence.json'),(@{enrolled=$true;dpapi_tamper_denied=$true;archive_bytes=$meta.archive_bytes;partial_bytes=$partialBytes;range_requests=$stats.ranges;signed_verified=$true;rotated=$true;revoked=$true;live_pids_preserved=$true;pos_login_ready=$true}|ConvertTo-Json),[Text.UTF8Encoding]::new($false))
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
