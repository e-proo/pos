#Requires -Version 5.1
#Requires -RunAsAdministrator
[CmdletBinding()]param([Parameter(Mandatory)][string]$Root,[Parameter(Mandatory)][string]$Lab)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
if($env:GITHUB_ACTIONS -ne 'true' -or (Split-Path -Leaf $Root) -cnotmatch '^POSLabMgr[0-9]+$'){throw 'Disposable manager runner only.'}
$launcher=Join-Path $Root 'bootstrap\windows\Invoke-PosMaintenance.ps1'
$work=Join-Path $Lab 'gateway-fixture';[void](New-Item -ItemType Directory -Path $work)
& "$env:SystemRoot\System32\icacls.exe" $work '/inheritance:r' '/grant:r' '*S-1-5-18:(OI)(CI)(F)' '*S-1-5-32-544:(OI)(CI)(F)'|Out-Null
if($LASTEXITCODE -ne 0){throw 'Cannot protect gateway fixture.'}
$cert=$null;$process=$null
try{
    $offline=& $launcher -InstallRoot $Root -Action Check|ConvertFrom-Json
    if($offline.state -cne 'not_connected'){throw 'Offline check is not explicit.'}
    $cert=New-SelfSignedCertificate -DnsName 'localhost' -CertStoreLocation 'Cert:\CurrentUser\My' -KeyExportPolicy Exportable -NotAfter ([DateTime]::Now.AddHours(2))
    $pass=[guid]::NewGuid().ToString('N');$secure=ConvertTo-SecureString $pass -AsPlainText -Force
    [void](Export-PfxCertificate -Cert $cert -FilePath (Join-Path $work 'cert.pfx') -Password $secure)
    [IO.File]::WriteAllText((Join-Path $work 'pfx-pass.txt'),$pass,[Text.UTF8Encoding]::new($false))
    [void](Export-Certificate -Cert $cert -FilePath (Join-Path $work 'cert.cer'))
    [void](Import-Certificate -FilePath (Join-Path $work 'cert.cer') -CertStoreLocation 'Cert:\CurrentUser\Root')
    $fixture=Join-Path (Get-Location).Path 'update-gateway\test\windows-native-fixture.mjs'
    $process=Start-Process -FilePath (Get-Command node.exe).Source -ArgumentList @(('"' + $fixture + '"'),('"' + (Join-Path $Lab 'manager-fixtures') + '"'),('"' + $work + '"')) -PassThru -NoNewWindow -RedirectStandardOutput (Join-Path $work 'fixture.out') -RedirectStandardError (Join-Path $work 'fixture.err')
    $ready=Join-Path $work 'ready.json'
    for($n=0;$n -lt 90 -and -not(Test-Path -LiteralPath $ready);$n++){if($process.HasExited){throw 'Gateway fixture stopped.'};Start-Sleep -Seconds 1}
    $meta=Get-Content -LiteralPath $ready -Raw|ConvertFrom-Json
    $code=ConvertTo-SecureString $meta.activation -AsPlainText -Force
    $stateBefore=(Get-FileHash -LiteralPath (Join-Path $Root 'control\installed.json')).Hash
    $prefix=Split-Path -Leaf $Root
    $pidsBefore=(Get-CimInstance Win32_Service|Where-Object {$_.Name -in @("$prefix-Apache","$prefix-MariaDB")}|Sort-Object Name|Select-Object Name,ProcessId|ConvertTo-Json -Compress)
    $enrolled=& $launcher -InstallRoot $Root -Action Enroll -GatewayOrigin $meta.origin -ActivationCode $code|ConvertFrom-Json
    if($enrolled.state -cne 'enrolled' -or $enrolled.device -cne $meta.device){throw 'Native enrollment failed.'}
    $identity=Join-Path $Root 'control\gateway-identity.dpapi'
    $encrypted=[IO.File]::ReadAllBytes($identity)
    if([Text.Encoding]::ASCII.GetString($encrypted).Contains($meta.activation)){throw 'Credential exposed.'}
    $status=& $launcher -InstallRoot $Root -Action Status|ConvertFrom-Json;if(-not $status.gateway_configured){throw 'Gateway status not configured.'}
    $checked=& $launcher -InstallRoot $Root -Action Check|ConvertFrom-Json
    if($checked.state -cne 'verified_catalog' -or @($checked.packages).Count -ne 1){throw 'Native verified catalog not offered.'}
    Write-Host 'PASS HTTPS enrollment, DPAPI-backed identity, signed catalog verified by pinned root.'
    # Simulate lost/tampered local credential record without changing POS.
    $damaged=[byte[]]$encrypted.Clone();$damaged[$damaged.Length-1]=$damaged[$damaged.Length-1] -bxor 1
    [IO.File]::WriteAllBytes($identity,$damaged)
    $rejected=$false;try{& $launcher -InstallRoot $Root -Action Check|Out-Null}catch{$rejected=$true}finally{[IO.File]::WriteAllBytes($identity,$encrypted)}
    if(-not $rejected){throw 'Tampered DPAPI record accepted.'}
    $interrupted=$false;try{& $launcher -InstallRoot $Root -Action Download|Out-Null}catch{$interrupted=$true}
    if(-not $interrupted){throw 'Interrupted archive unexpectedly downloaded.'}
    $partial=Join-Path $Root ('control\gateway-cache\'+$meta.archive_sha256+'.part')
    if(-not(Test-Path -LiteralPath $partial) -or (Get-Item -LiteralPath $partial).Length -le 0){throw 'Interrupted download did not retain partial bytes.'}
    $partialBytes=(Get-Item -LiteralPath $partial).Length
    $download=& $launcher -InstallRoot $Root -Action Download|ConvertFrom-Json
    if($download.state -cne 'verified_download' -or $download.active -or (Get-FileHash -LiteralPath (Join-Path $download.delivery 'release.zip')).Hash.ToLowerInvariant() -cne $meta.archive_sha256){throw 'Resumed native download failed verification.'}
    $stats=Get-Content -LiteralPath (Join-Path $work 'stats.json') -Raw|ConvertFrom-Json
    if(-not $stats.cut -or $stats.ranges -lt 1){throw 'No actual resumed Range request.'}
    $rotated=& $launcher -InstallRoot $Root -Action RotateCredential|ConvertFrom-Json
    if($rotated.state -cne 'rotated' -or $rotated.device -cne $meta.device){throw 'Native credential rotation failed.'}
    $again=& $launcher -InstallRoot $Root -Action Check|ConvertFrom-Json
    if($again.state -cne 'verified_catalog'){throw 'Rotated credential cannot check.'}
    $revoke=Invoke-RestMethod -Uri ($meta.origin+'/v1/support/revoke') -Method Post -Headers @{Authorization=('Bearer '+$meta.support)} -ContentType 'application/json' -Body (@{device=$meta.device}|ConvertTo-Json -Compress)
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
    if($cert){foreach($store in @('Root','My')){$path='Cert:\CurrentUser\'+$store+'\'+$cert.Thumbprint;if(Test-Path $path){Remove-Item -LiteralPath $path -Force}}}
    if(Test-Path -LiteralPath $work){Remove-Item -LiteralPath $work -Recurse -Force}
}
