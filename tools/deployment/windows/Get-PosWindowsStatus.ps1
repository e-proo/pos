#Requires -Version 5.1
<# Diagnostic read-only status; does not restart, uninstall, or restore anything. #>
[CmdletBinding()]param([string]$InstallRoot='C:\ProgramData\POS')
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
$root=(Resolve-Path -LiteralPath $InstallRoot).ProviderPath
$failed=Join-Path $root 'control\FAILED.json';$statePath=Join-Path $root 'control\installed.json'
if(Test-Path -LiteralPath $failed -PathType Leaf){$f=[IO.File]::ReadAllText($failed)|ConvertFrom-Json;[pscustomobject]@{state='failed_closed';step=$f.step;created_services=@($f.created_services);action='Contact the administrator; do not start disabled services or reinstall over this root.'}|ConvertTo-Json -Depth 4;exit 1}
if(-not(Test-Path -LiteralPath $statePath -PathType Leaf)){[pscustomobject]@{state='incomplete';action='Keep closed; installation completion not recorded.'}|ConvertTo-Json;exit 1}
$state=[IO.File]::ReadAllText($statePath)|ConvertFrom-Json
$services=@(foreach($name in @($state.apache_service,$state.mariadb_service)){$s=Get-Service -Name $name -ErrorAction SilentlyContinue;[pscustomobject]@{name=$name;status=$(if($s){[string]$s.Status}else{'Missing'})}})
$httpReady=$false;try{$url=[uri]$state.url;if($url.Scheme -eq 'http' -and $url.Host -eq '127.0.0.1'){$r=Invoke-WebRequest -UseBasicParsing -Uri ($state.url+'login') -TimeoutSec 5;$httpReady=$r.StatusCode -eq 200 -and $r.Content -match 'login-form'}}catch{}
$ready=$httpReady -and @($services|Where-Object{$_.status -ne 'Running'}).Count -eq 0
[pscustomobject]@{state=$(if($ready){'ready_local_only'}else{'unavailable'});services=$services;http_ready=$httpReady;url=$state.url;release=$state.release;lan_enabled=$false;action=$(if($ready){'Open POS'}else{'Contact support; private log: logs/installer/install.log and service logs.'})}|ConvertTo-Json -Depth 4
if(-not $ready){exit 1}
