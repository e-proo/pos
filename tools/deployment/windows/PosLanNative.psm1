#Requires -Version 5.1
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
Import-Module (Join-Path $PSScriptRoot 'PosNative.psm1')
function Get-PosLanInterface([string]$Ip){
    if($Ip -notmatch '^\d{1,3}(?:\.\d{1,3}){3}$'){throw 'Explicit IPv4 address required.'}
    $parts=@($Ip.Split('.')|ForEach-Object{[int]$_});if(@($parts|Where-Object{$_ -lt 0 -or $_ -gt 255}).Count -or -not ($parts[0] -eq 10 -or ($parts[0] -eq 172 -and $parts[1] -ge 16 -and $parts[1] -le 31) -or ($parts[0] -eq 192 -and $parts[1] -eq 168))){throw 'RFC1918 private IPv4 required.'}
    $addresses=@(Get-NetIPAddress -AddressFamily IPv4 -IPAddress $Ip -ErrorAction SilentlyContinue|Where-Object{$_.AddressState -eq 'Preferred'})
    if($addresses.Count -ne 1){throw 'A single preferred local IPv4 interface is required.'};$address=$addresses[0]
    if($address.PrefixLength -lt 16 -or $address.PrefixLength -gt 30){throw 'Private subnet must be /16 to /30.'}
    $profile=@(Get-NetConnectionProfile -InterfaceIndex $address.InterfaceIndex -ErrorAction SilentlyContinue)
    if($profile.Count -ne 1 -or $profile[0].NetworkCategory -ne 'Private'){throw 'The selected local adapter must be classified as Private; it was not changed.'}
    foreach($firewall in Get-NetFirewallProfile -PolicyStore ActiveStore){if([string]$firewall.Enabled -ne 'True' -or [string]$firewall.DefaultInboundAction -ne 'Block'){throw 'All Windows Firewall profiles must be enabled with default inbound Block. No setting was changed.'}}
    [pscustomobject]@{ip=$Ip;prefix=[int]$address.PrefixLength;alias=[string]$address.InterfaceAlias}
}
function Get-PosLanInstall([string]$Root,[switch]$AllowPendingUpdate,[switch]$AllowRuntimePending){
    $path=(Resolve-Path -LiteralPath $Root).ProviderPath
    if((Get-Item -LiteralPath $path -Force).Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'Unsafe installation root.'}
    if(Test-Path -LiteralPath (Join-Path $path 'control\FAILED.json')){throw 'Installation failure marker exists; recover first.'}
    if(-not $AllowRuntimePending -and (Test-Path -LiteralPath (Join-Path $path 'control\runtime-pending.json'))){throw 'Runtime maintenance pending; recover it before any other operation.'}
    $state=[IO.File]::ReadAllText((Join-Path $path 'control\installed.json'))|ConvertFrom-Json
    if($state.state -ne 'ready_local_only' -or [string]$state.apache_service -notmatch '^[A-Za-z][A-Za-z0-9_-]{0,24}-Apache$'){throw 'Expected a completed local POS installation.'}
    $httpd=Join-Path $path 'runtime\apache\bin\httpd.exe';$service=Get-CimInstance Win32_Service -Filter "Name='$($state.apache_service)'"
    if(-not $service -or $service.PathName -notlike "*$httpd*" -or $service.StartName -ine "NT SERVICE\$($state.apache_service)"){throw 'Apache service does not belong to this installation.'}
    # Do not change web configuration during an unfinished release maintenance transaction.
    foreach($dir in Get-ChildItem -LiteralPath (Join-Path $path 'control') -Directory -Force){
        if($dir.Name -match '^[a-f0-9]{32}$'){$events=@(Get-ChildItem -LiteralPath $dir.FullName -Filter '??????.json' -File|Sort-Object Name);if(-not $events.Count){throw 'Incomplete update journal.'};$last=[IO.File]::ReadAllText($events[-1].FullName)|ConvertFrom-Json;if(-not $AllowPendingUpdate -and $last.state -notin @('committed','aborted')){throw 'Update is in progress; finish or recover it first.'}}
    }
    return [pscustomobject]@{root=$path;state=$state;httpd=$httpd;php=(Join-Path $path 'runtime\php\php.exe');php_ini=(Join-Path $path 'config\php\php.ini');apache_config=(Join-Path $path 'config\apache\httpd.conf');env_file=(Join-Path $path 'config\app\.env');gate=(Join-Path $path 'config\apache\lan-enabled.flag');pending=(Join-Path $path 'control\lan-pending.json');active=(Join-Path $path 'control\lan-state.json');log=(Join-Path $path 'logs\installer\lan.log')}
}
function Write-PosLanRecord([string]$Path,[object]$Record){
    $f=[IO.File]::Open($Path,[IO.FileMode]::CreateNew,[IO.FileAccess]::Write,[IO.FileShare]::None)
    try{$bytes=[Text.Encoding]::UTF8.GetBytes(($Record|ConvertTo-Json -Depth 8));$f.Write($bytes,0,$bytes.Length);$f.Flush($true)}finally{$f.Dispose()}
}
function Replace-PosLanFile([string]$Source,[string]$Target){
    $temp=Join-Path (Split-Path -Parent $Target) ('.lan-temp-'+[Guid]::NewGuid().ToString('N'))
    try{Copy-Item -LiteralPath $Source -Destination $temp;[IO.File]::Replace($temp,$Target,[NullString]::Value)}finally{if(Test-Path -LiteralPath $temp){Remove-Item -LiteralPath $temp -Force}}
}
function Close-PosLan([object]$Install,[object]$Record){
    if($Record.transaction -notmatch '^[a-f0-9]{32}$' -or $Record.rule -cne ('POS-LAN-'+$Record.transaction) -or $Record.block_rule -cne ('POS-LAN-'+$Record.transaction+'-block')){throw 'Invalid LAN recovery identity; keep closed.'}
    # Gate first: never expose LAN while reverting.
    if(Test-Path -LiteralPath $Install.gate -PathType Leaf){Remove-Item -LiteralPath $Install.gate -Force}
    foreach($name in @($Record.rule,$Record.block_rule)){$rule=Get-NetFirewallRule -Name $name -ErrorAction SilentlyContinue;if($rule){Remove-NetFirewallRule -Name $name}}
    $backup=Join-Path $Install.root ('control\lan-backup-'+$Record.transaction)
    $apache=Join-Path $backup 'httpd.conf';$env=Join-Path $backup '.env'
    if((Get-FileHash -LiteralPath $apache -Algorithm SHA256).Hash -ine $Record.apache_sha256 -or (Get-FileHash -LiteralPath $env -Algorithm SHA256).Hash -ine $Record.env_sha256){Stop-Service -Name $Install.state.apache_service -ErrorAction SilentlyContinue;throw 'Original configuration checksum mismatch; web service kept closed.'}
    # Do not silently overwrite configuration modified after activation (e.g. a rotated database credential).
    $currentApache=(Get-FileHash -LiteralPath $Install.apache_config -Algorithm SHA256).Hash
    $currentEnv=(Get-FileHash -LiteralPath $Install.env_file -Algorithm SHA256).Hash
    if($currentApache -notin @($Record.apache_sha256,$Record.candidate_apache_sha256) -or $currentEnv -notin @($Record.env_sha256,$Record.candidate_env_sha256)){Stop-Service -Name $Install.state.apache_service -ErrorAction SilentlyContinue;throw 'Live configuration changed after LAN activation. Keep closed and reconcile changes instead of overwriting them.'}
    Stop-Service -Name $Install.state.apache_service -ErrorAction Stop
    try{
        Replace-PosLanFile $apache $Install.apache_config;Replace-PosLanFile $env $Install.env_file
        [void](Invoke-PosNative -Exe $Install.httpd -Arguments @('-f',$Install.apache_config,'-t') -LogFile $Install.log)
        Start-Service -Name $Install.state.apache_service
        $response=Invoke-WebRequest -UseBasicParsing -Uri ($Install.state.url+'login') -TimeoutSec 15
        if($response.StatusCode -ne 200 -or $response.Content -notmatch 'login-form'){throw 'Original local login did not recover.'}
        foreach($recordPath in @($Install.active,$Install.pending)){if(Test-Path -LiteralPath $recordPath){Move-Item -LiteralPath $recordPath -Destination (Join-Path $backup ([IO.Path]::GetFileName($recordPath)+'.reverted'))}}
    }catch{Stop-Service -Name $Install.state.apache_service -ErrorAction SilentlyContinue;throw 'LAN recovery failed; service kept closed. Verify original settings with administrator.'}
}
Export-ModuleMember -Function Get-PosLanInterface,Get-PosLanInstall,Write-PosLanRecord,Replace-PosLanFile,Close-PosLan
