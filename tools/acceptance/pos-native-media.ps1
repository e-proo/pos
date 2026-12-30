#Requires -Version 5.1
#Requires -RunAsAdministrator
[CmdletBinding()]param([Parameter(Mandatory)][string]$Root)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
if($env:GITHUB_ACTIONS -cne 'true' -or $Root -cne ('C:\POSLab'+$env:GITHUB_RUN_ID)){throw 'Disposable Windows CI only.'}
foreach($module in @('PosNative.psm1','PosLanNative.psm1','PosMaintenanceNative.psm1')){Import-Module (Join-Path $Root "management\windows\$module")}
$i=Get-PosMaintenanceInstall $Root
if($i.state.url -cne 'http://127.0.0.1:18091/' -or (Get-PosOpenShiftCount $i) -ne 0){throw 'Unexpected fresh lab state.'}
# Reserve two distinct ephemeral loopback ports rather than assuming hosted CI owns fixed ports.
$listeners=@()
try{
    foreach($n in 1..2){
        $listener=[Net.Sockets.TcpListener]::new([Net.IPAddress]::Loopback,0)
        $listeners+=@($listener)
        $listener.ExclusiveAddressUse=$true
        $listener.Start()
    }
    $tlsPort=[int]$listeners[0].LocalEndpoint.Port
    $httpPort=[int]$listeners[1].LocalEndpoint.Port
}finally{foreach($listener in $listeners){$listener.Stop()}}
if($tlsPort -eq $httpPort -or $tlsPort -eq 18091 -or $httpPort -eq 18091){throw 'Invalid fixture ports.'}
$db=[string]$i.state.database
$logo=Join-Path $Root 'media\pos-native-logo-fixture.png'
$cache=Join-Path $Root 'writable\cache\settings'
$work=Join-Path $Root ('control\media-lab-'+[Guid]::NewGuid().ToString('N'))
$rootPhp=$Root.Replace('\','/');$workPhp=$work.Replace('\','/')
$tool=Join-Path $PSScriptRoot 'pos-native-media.php'
$addresses=@(Get-NetIPAddress -AddressFamily IPv4|Where-Object{$_.AddressState -eq 'Preferred'})
if(@($addresses|Where-Object{$_.IPAddress -eq '192.168.77.2'}).Count){throw 'Approved fixture IP must be absent for the offline startup regression.'}
$alternate=@($addresses|Where-Object{$_.IPAddress -ne '127.0.0.1' -and $_.IPAddress -notlike '169.254.*'}|Select-Object -First 1)
if($alternate.Count -ne 1){throw 'Real unapproved runner IPv4 required for negative destination probe.'}
$alternateIp=[string]$alternate[0].IPAddress
$condition=' WHERE `key`="company_logo"'
if((Invoke-PosSql $i ('SELECT COUNT(*) FROM ospos_app_config'+$condition+' AND `value`="";') '' $db) -ne '1' -or (Test-Path -LiteralPath $logo)){throw 'Fixture requires a vacant logo setting and path.'}
$configHash=(Get-FileHash -LiteralPath $i.apache_config).Hash
$envHash=(Get-FileHash -LiteralPath $i.env_file).Hash
New-Item -ItemType Directory -Path $work|Out-Null
$process=$null;$changed=$false
function RunMedia([string]$Mode){Invoke-PosNative -Exe $i.php -Arguments @('-c',$i.php_ini,$tool,$Mode,$rootPhp,$workPhp,[string]$i.state.release,[string]$httpPort,[string]$tlsPort,$alternateIp) -LogFile $i.log -TimeoutSeconds 120}
try{
    RunMedia 'prepare'|Out-Null
    [void](Invoke-PosSql $i ('UPDATE ospos_app_config SET `value`="pos-native-logo-fixture.png"'+$condition+';') '' $db)
    $changed=$true
    if(Test-Path -LiteralPath $cache){Remove-Item -LiteralPath $cache -Force}
    (RunMedia 'http').Output
    $conf=Join-Path $work 'httpd.conf'
    [void](Invoke-PosNative -Exe $i.httpd -Arguments @('-f',$conf,'-t') -LogFile $i.log)
    if(@(Get-NetTCPConnection -LocalPort $httpPort,$tlsPort -State Listen -ErrorAction SilentlyContinue|Where-Object{$_ -and $_.State -eq 'Listen'}).Count){throw 'A reserved fixture port was acquired by another listener.'}
    $process=Start-Process -FilePath $i.httpd -ArgumentList @('-f',$conf) -PassThru -WindowStyle Hidden
    (RunMedia 'tls').Output
}finally{
    if($null -ne $process -and -not $process.HasExited){
        & taskkill.exe /PID $process.Id /T /F|Out-Null
        if($LASTEXITCODE -ne 0){throw 'Fixture Apache process tree did not stop.'}
        $process.WaitForExit()
    }
    if($changed){
        [void](Invoke-PosSql $i ('UPDATE ospos_app_config SET `value`=""'+$condition+' AND `value`="pos-native-logo-fixture.png";') '' $db)
        if(Test-Path -LiteralPath $cache){Remove-Item -LiteralPath $cache -Force}
    }
    if(Test-Path -LiteralPath $logo){Remove-Item -LiteralPath $logo -Force}
    Remove-Item -LiteralPath $work -Recurse -Force
}
if((Get-FileHash -LiteralPath $i.apache_config).Hash -cne $configHash -or (Get-FileHash -LiteralPath $i.env_file).Hash -cne $envHash -or (Get-Service $i.state.apache_service).Status -ne 'Running'){throw 'Original lab service or config changed.'}
Write-Host 'PASS native HTTP and network-independent TLS with absent approved address; not physical phone acceptance.'
