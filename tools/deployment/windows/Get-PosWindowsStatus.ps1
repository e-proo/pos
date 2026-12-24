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
if(Test-Path -LiteralPath (Join-Path $root 'config\apache\update-block.flag')){[pscustomobject]@{state='maintenance_closed';action='Inspect protected update or backup journal; never clear gate manually.'}|ConvertTo-Json;exit 1}
$lastBackup=Join-Path $root 'control\last-backup.json';$backupUtc=$null;$backupStale=$true;if(Test-Path -LiteralPath $lastBackup){try{$lb=[IO.File]::ReadAllText($lastBackup)|ConvertFrom-Json;$backupUtc=$lb.created_utc;$backupStale=([DateTimeOffset]::UtcNow-[DateTimeOffset]::Parse($backupUtc)).TotalHours -gt 48}catch{}}
$pending=Join-Path $root 'control\lan-pending.json';$lan=Join-Path $root 'control\lan-state.json';$gate=Join-Path $root 'config\apache\lan-enabled.flag'
if(Test-Path -LiteralPath $pending){[pscustomobject]@{state='lan_maintenance_pending';action='Keep LAN closed; recover the interrupted LAN change with the administrator.'}|ConvertTo-Json;exit 1}
$lanEnabled=(Test-Path -LiteralPath $lan);$localUrl=$state.url;$lanUrl=$null;$expires=$null;$renewal=$false
if($lanEnabled){$l=[IO.File]::ReadAllText($lan)|ConvertFrom-Json;if(-not(Test-Path -LiteralPath $gate)){[pscustomobject]@{state='lan_gate_closed';action='Inspect the LAN recovery record before opening the gate.'}|ConvertTo-Json;exit 1};$localUrl=$l.local_url;$lanUrl=$l.lan_url;$expires=$l.certificate_expires_utc;$renewal=([DateTimeOffset]::Parse($expires)-[DateTimeOffset]::UtcNow).TotalDays -le 30}
$httpReady=$false;try{$url=[uri]$localUrl;if($url.Scheme -in @('http','https') -and $url.Host -eq '127.0.0.1'){$r=Invoke-WebRequest -UseBasicParsing -Uri ($localUrl+'login') -TimeoutSec 5;$httpReady=$r.StatusCode -eq 200 -and $r.Content -match 'login-form'}}catch{}
$ready=$httpReady -and @($services|Where-Object{$_.status -ne 'Running'}).Count -eq 0
[pscustomobject]@{state=$(if($ready -and $lanEnabled){'ready_https_private_lan'}elseif($ready){'ready_local_only'}else{'unavailable'});services=$services;http_ready=$httpReady;url=$localUrl;lan_url=$lanUrl;release=$state.release;lan_enabled=$lanEnabled;certificate_expires_utc=$expires;renewal_due=$renewal;last_backup_utc=$backupUtc;backup_stale=$backupStale;action=$(if($renewal){'Arrange certificate renewal with administrator.'}elseif($ready){'Open POS'}else{'Contact support; private log: logs/installer/install.log and service logs.'})}|ConvertTo-Json -Depth 4
if(-not $ready){exit 1}
exit 0
