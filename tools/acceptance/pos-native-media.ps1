#Requires -Version 5.1
#Requires -RunAsAdministrator
[CmdletBinding()]param([Parameter(Mandatory)][string]$Root)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
if($env:GITHUB_ACTIONS -cne 'true' -or $Root -cne ('C:\POSLab'+$env:GITHUB_RUN_ID)){throw 'Disposable Windows CI only.'}
foreach($module in @('PosNative.psm1','PosLanNative.psm1','PosMaintenanceNative.psm1')){Import-Module (Join-Path $Root "management\windows\$module")}
$i=Get-PosMaintenanceInstall $Root
if($i.state.url -cne 'http://127.0.0.1:18091/' -or (Get-PosOpenShiftCount $i) -ne 0){throw 'Unexpected fresh lab state.'}
if(@(Get-NetTCPConnection -LocalPort 18092,18093 -State Listen -ErrorAction SilentlyContinue).Count){throw 'Fixture ports already occupied.'}
$db=[string]$i.state.database
$logo=Join-Path $Root 'media\pos-native-logo-fixture.png'
$cache=Join-Path $Root 'writable\cache\settings'
$work=Join-Path $Root ('control\media-lab-'+[Guid]::NewGuid().ToString('N'))
$rootPhp=$Root.Replace('\','/');$workPhp=$work.Replace('\','/')
$tool=Join-Path $PSScriptRoot 'pos-native-media.php'
$condition=' WHERE `key`="company_logo"'
if((Invoke-PosSql $i ('SELECT COUNT(*) FROM ospos_app_config'+$condition+' AND `value`="";') '' $db) -ne '1' -or (Test-Path -LiteralPath $logo)){throw 'Fixture requires a vacant logo setting and path.'}
$configHash=(Get-FileHash -LiteralPath $i.apache_config).Hash
$envHash=(Get-FileHash -LiteralPath $i.env_file).Hash
New-Item -ItemType Directory -Path $work|Out-Null
$process=$null;$changed=$false
function RunMedia([string]$Mode){Invoke-PosNative -Exe $i.php -Arguments @('-c',$i.php_ini,$tool,$Mode,$rootPhp,$workPhp,[string]$i.state.release) -LogFile $i.log -TimeoutSeconds 120}
try{
    RunMedia 'prepare'|Out-Null
    [void](Invoke-PosSql $i ('UPDATE ospos_app_config SET `value`="pos-native-logo-fixture.png"'+$condition+';') '' $db)
    $changed=$true
    if(Test-Path -LiteralPath $cache){Remove-Item -LiteralPath $cache -Force}
    (RunMedia 'http').Output
    $conf=Join-Path $work 'httpd.conf'
    [void](Invoke-PosNative -Exe $i.httpd -Arguments @('-f',$conf,'-t') -LogFile $i.log)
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
Write-Host 'PASS native HTTP and loopback-only LAN TLS template media smoke; not physical LAN acceptance.'
