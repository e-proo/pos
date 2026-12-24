#Requires -Version 5.1
#Requires -RunAsAdministrator
[CmdletBinding()]param([Parameter(Mandatory)][string]$Lab,[ValidateSet('Start','Check','Stop')][string]$Action)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
if($env:GITHUB_ACTIONS -ne 'true' -or -not $Lab.StartsWith($env:RUNNER_TEMP+'\')){throw 'Disposable runner fixture only.'}
$dir=Join-Path $Lab 'existing-apache-fixture';$record=Join-Path $dir 'fixture.json'
if($Action -eq 'Start'){
    $apache=Join-Path $Lab 'distribution\runtime\apache';$exe=Join-Path $apache 'bin\httpd.exe';$www=Join-Path $dir 'public'
    [void](New-Item -ItemType Directory -Path $www -Force)
    $marker=Join-Path $www 'marker.txt';[IO.File]::WriteAllText($marker,'Independent preexisting Apache fixture',[Text.UTF8Encoding]::new($false))
    $cfg=Join-Path $dir 'httpd.conf';$a=$apache.Replace('\','/');$d=$dir.Replace('\','/');$w=$www.Replace('\','/')
    $conf=@"
ServerRoot "$a"
Listen 127.0.0.1:18092
ServerName 127.0.0.1:18092
LoadModule authz_core_module modules/mod_authz_core.so
LoadModule authz_host_module modules/mod_authz_host.so
LoadModule mime_module modules/mod_mime.so
TypesConfig "$a/conf/mime.types"
ErrorLog "$d/error.log"
PidFile "$d/httpd.pid"
DocumentRoot "$w"
<Directory />
    Require all denied
</Directory>
<Directory "$w">
    Options -Indexes
    Require local
</Directory>
"@
    [IO.File]::WriteAllText($cfg,$conf,[Text.UTF8Encoding]::new($false))
    if(@(Get-NetTCPConnection -State Listen -LocalPort 18092 -ErrorAction SilentlyContinue).Count){throw 'Fixture port occupied.'}
    # Use an actual independent Windows service. A child console process may
    # be terminated between runner steps, which is not a POS service conflict.
    $name='POSExistingApache'+$env:GITHUB_RUN_ID
    if(Get-Service -Name $name -ErrorAction SilentlyContinue){throw 'Unexpected fixture service already exists.'}
    Import-Module (Join-Path $Lab 'distribution\deployment\windows\PosNative.psm1')
    [void](Invoke-PosNative -Exe $exe -Arguments @('-k','install','-n',$name,'-d',$apache,'-f',$cfg))
    [IO.File]::WriteAllText($record,(@{service=$name;exe=$exe;config=$cfg;config_sha=(Get-FileHash -LiteralPath $cfg).Hash;marker_sha=(Get-FileHash -LiteralPath $marker).Hash}|ConvertTo-Json),[Text.UTF8Encoding]::new($false))
    Set-Service -Name $name -StartupType Manual
    Start-Service -Name $name
    $service=Get-CimInstance Win32_Service -Filter "Name='$name'"
    if($service.State -ne 'Running' -or $service.PathName -notlike "*$exe*"){throw 'Independent fixture service did not start.'}
    $f=[IO.File]::ReadAllText($record)|ConvertFrom-Json
    $f|Add-Member -NotePropertyName pid -NotePropertyValue ([int]$service.ProcessId)
    [IO.File]::WriteAllText($record,($f|ConvertTo-Json),[Text.UTF8Encoding]::new($false))
    $ok=$false;for($n=0;$n -lt 20;$n++){try{$r=Invoke-WebRequest -UseBasicParsing -Uri 'http://127.0.0.1:18092/marker.txt' -TimeoutSec 2;if($r.StatusCode -eq 200 -and $r.Content -match 'Independent preexisting Apache fixture'){$ok=$true;break}}catch{};Start-Sleep 1}
    if(-not $ok){throw 'Independent Apache fixture did not start.'}
    $conflict='C:\POSLab'+$env:GITHUB_RUN_ID+'Conflict';$prefix='POSConflict'+$env:GITHUB_RUN_ID
    $password=ConvertTo-SecureString 'Fixture-Admin-Only-2026!' -AsPlainText -Force
    $runtime=((Get-Content (Join-Path $Lab 'runtime-sha.txt') -Raw).Trim());$publisher=(Get-FileHash (Join-Path $Lab 'lab-public.pem')).Hash
    $rejected=$false
    try{& (Join-Path $Lab 'distribution\Install-POS.ps1') -ExpectedRuntimeManifestSha256 $runtime -ExpectedPublisherKeySha256 $publisher -InstallRoot $conflict -ServicePrefix $prefix -HttpPort 18092 -DatabasePort 13308 -AdminPassword $password -ConfirmFreshInstall -ConfirmLabUse|Out-Null}catch{if($_.Exception.Message -notmatch 'TCP port 18092 is occupied'){throw};$rejected=$true}
    if(-not $rejected -or (Test-Path -LiteralPath $conflict) -or (Get-Service "$prefix-Apache" -ErrorAction SilentlyContinue)){throw 'Port conflict was not refused before changing installation.'}
    Write-Host 'PASS existing Apache port conflict refused without making changes.'
}
if($Action -eq 'Check'){
    $f=[IO.File]::ReadAllText($record)|ConvertFrom-Json
    $service=Get-CimInstance Win32_Service -Filter "Name='$($f.service)'"
    if($service.State -ne 'Running' -or $service.ProcessId -ne $f.pid -or $service.PathName -notlike "*$($f.exe)*" -or (Get-FileHash -LiteralPath $f.config).Hash -ine $f.config_sha -or (Get-FileHash -LiteralPath (Join-Path $dir 'public\marker.txt')).Hash -ine $f.marker_sha){throw 'Independent Apache service or site changed.'}
    $r=Invoke-WebRequest -UseBasicParsing -Uri 'http://127.0.0.1:18092/marker.txt' -TimeoutSec 5
    if($r.StatusCode -ne 200 -or $r.Content -notmatch 'Independent preexisting Apache fixture'){throw 'Independent Apache affected by POS install or update.'}
    Write-Host 'PASS preexisting Apache and its site remained unchanged while POS installed and updated separately.'
}
if($Action -eq 'Stop' -and (Test-Path -LiteralPath $record)){
    $f=[IO.File]::ReadAllText($record)|ConvertFrom-Json
    $service=Get-CimInstance Win32_Service -Filter "Name='$($f.service)'" -ErrorAction SilentlyContinue
    if($service -and $f.service -match '^POSExistingApache[0-9]+
}
 -and $service.PathName -like "*$($f.exe)*"){
        Stop-Service -Name $f.service -ErrorAction SilentlyContinue
        Import-Module (Join-Path $Lab 'distribution\deployment\windows\PosNative.psm1')
        [void](Invoke-PosNative -Exe $f.exe -Arguments @('-k','uninstall','-n',$f.service))
    }
}
