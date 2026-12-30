#Requires -Version 5.1
#Requires -RunAsAdministrator
<# Local maintenance only. Root CA must already be trusted by the approved devices. #>
[CmdletBinding()]param([string]$InstallRoot='C:\ProgramData\POS',[Parameter(Mandatory)][string]$Ip,[ValidateRange(1024,65535)][int]$HttpsPort=8443,[Parameter(Mandatory)][ValidatePattern('^[a-fA-F0-9]{64}$')][string]$CaFingerprint,[switch]$ConfirmMaintenance,[switch]$ConfirmTrustedDevices)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
if(-not $ConfirmMaintenance -or -not $ConfirmTrustedDevices){throw 'Confirm a maintenance window and independently trusted shop CA on approved devices first.'}
Import-Module (Join-Path $PSScriptRoot 'PosNative.psm1') -Force
Import-Module (Join-Path $PSScriptRoot 'PosLanNative.psm1') -Force
$i=Get-PosLanInstall $InstallRoot
$lease=[IO.File]::Open((Join-Path $i.root 'control\.update-operation.lock'),[IO.FileMode]::OpenOrCreate,[IO.FileAccess]::ReadWrite,[IO.FileShare]::None)
$record=$null;$oldPath=$env:PATH;$oldEnv=$env:OSPOS_ENV_DIR;$step='private network preflight';$started=$false
try{
    $i=Get-PosLanInstall $InstallRoot
    if((Test-Path -LiteralPath $i.pending)-or(Test-Path -LiteralPath $i.active)-or(Test-Path -LiteralPath $i.gate)){throw 'LAN setup already exists or was interrupted; use recovery first.'}
    $adapter=Get-PosLanInterface $Ip
    if(@(Get-NetTCPConnection -State Listen -LocalPort $HttpsPort -ErrorAction SilentlyContinue).Count){throw 'HTTPS port already occupied.'}
    $certDir=Join-Path $i.root 'config\tls\active'
    foreach($dir in @($certDir,(Split-Path -Parent $certDir))){if((Get-Item -LiteralPath $dir -Force).Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'Unsafe certificate directory.'}}
    foreach($name in @('ca.pem','server.pem','server-key.pem')){ $p=Join-Path $certDir $name; if(-not(Test-Path -LiteralPath $p -PathType Leaf)-or((Get-Item -LiteralPath $p -Force).Attributes -band [IO.FileAttributes]::ReparsePoint)){throw 'Missing or unsafe protected certificate file.'} }
    foreach($file in Get-ChildItem -LiteralPath $certDir -Force){if($file.PSIsContainer -or (($file.Attributes -band [IO.FileAttributes]::ReparsePoint) -ne 0) -or $file.Name -notin @('ca.pem','ca.crt','server.pem','server-key.pem','server.csr')){throw 'Unexpected certificate file; never copy the CA private key to the cashier.'}}
    $step='verify pinned CA and stage HTTPS configuration'
    $env:PATH=(Join-Path $i.root 'runtime\php')+';'+(Join-Path $i.root 'runtime\apache\bin')+';'+$oldPath
    $env:OSPOS_ENV_DIR=Join-Path $i.root 'config\app'
    $manager=Split-Path -Parent $PSScriptRoot
    $request=@{root=$i.root;ip=$Ip;prefix=$adapter.prefix;port=$HttpsPort;ca_fingerprint=$CaFingerprint.ToLowerInvariant()}|ConvertTo-Json -Compress
    $candidate=(Invoke-PosNative -Exe $i.php -Arguments @('-c',$i.php_ini,(Join-Path $manager 'pos-lan-config.php')) -InputText $request -LogFile $i.log).Output|ConvertFrom-Json
    $candidateDir=(Resolve-Path -LiteralPath $candidate.candidate).ProviderPath
    if($candidateDir -notlike "$($i.root)\control\lan-candidate-*"){throw 'Unexpected candidate folder.'}
    $newApache=Join-Path $candidateDir 'httpd.conf';$newEnv=Join-Path $candidateDir '.env'
    [void](Invoke-PosNative -Exe $i.httpd -Arguments @('-f',$newApache,'-t') -LogFile $i.log)
    $step='preserve original local-only configuration'
    $id=[Guid]::NewGuid().ToString('N');$backup=Join-Path $i.root ('control\lan-backup-'+$id);[void](New-Item -ItemType Directory -Path $backup)
    Copy-Item -LiteralPath $i.apache_config -Destination (Join-Path $backup 'httpd.conf');Copy-Item -LiteralPath $i.env_file -Destination (Join-Path $backup '.env')
    $record=@{format=1;transaction=$id;rule='POS-LAN-'+$id;block_rule='POS-LAN-'+$id+'-block';apache_sha256=(Get-FileHash -LiteralPath (Join-Path $backup 'httpd.conf') -Algorithm SHA256).Hash;env_sha256=(Get-FileHash -LiteralPath (Join-Path $backup '.env') -Algorithm SHA256).Hash;candidate_apache_sha256=(Get-FileHash -LiteralPath $newApache -Algorithm SHA256).Hash;candidate_env_sha256=(Get-FileHash -LiteralPath $newEnv -Algorithm SHA256).Hash;certificate_expires_utc=$candidate.certificate.expires_utc;ip=$Ip;cidr=$candidate.cidr;port=$HttpsPort;ca_fingerprint=$CaFingerprint.ToLowerInvariant();local_url=$candidate.local_url;lan_url=$candidate.lan_url;created_utc=[DateTime]::UtcNow.ToString('o')}
    foreach($name in @($record.rule,$record.block_rule)){if(Get-NetFirewallRule -Name $name -ErrorAction SilentlyContinue){throw 'Conflicting firewall rule name.'}}
    Write-PosLanRecord $i.pending $record;$started=$true
    $step='grant read-only server-key access and change configuration while closed'
    $sid="NT SERVICE\$($i.state.apache_service)";$tlsParent=Split-Path -Parent $certDir
    [void](Invoke-PosNative -Exe "$env:SystemRoot\System32\icacls.exe" -Arguments @($tlsParent,'/grant:r',("{0}:(RX)" -f $sid)) -LogFile $i.log)
    [void](Invoke-PosNative -Exe "$env:SystemRoot\System32\icacls.exe" -Arguments @($certDir,'/grant:r',("{0}:(OI)(CI)(RX)" -f $sid)) -LogFile $i.log)
    Stop-Service -Name $i.state.apache_service
    Replace-PosLanFile $newApache $i.apache_config;Replace-PosLanFile $newEnv $i.env_file
    [void](Invoke-PosNative -Exe $i.httpd -Arguments @('-f',$i.apache_config,'-t') -LogFile $i.log)
    # Block the entire TLS port on Public/Domain before the wildcard listener starts.
    # Private access is opened only after the closed-gate loopback probe.
    [void](New-NetFirewallRule -Name $record.block_rule -DisplayName 'POS HTTPS block Public and Domain' -Direction Inbound -Action Block -Profile Public,Domain -Protocol TCP -LocalPort $HttpsPort -Program $i.httpd)
    Start-Service -Name $i.state.apache_service
    $step='verify actual loopback TLS and cookie protection without disabling validation'
    $probeArgs=@('-c',$i.php_ini,(Join-Path $manager 'pos-lan-probe.php'),($candidate.local_url+'login'),(Join-Path $certDir 'ca.pem'),$CaFingerprint)
    $ok=$false
    for($n=0;$n -lt 20;$n++){ $probe=Invoke-PosNative -Exe $i.php -Arguments $probeArgs -LogFile $i.log -AllowFailure -TimeoutSeconds 25;if($probe.ExitCode -eq 0){$ok=$true;break};Start-Sleep -Seconds 1 }
    if(-not $ok){throw 'Pinned CA TLS or secure-cookie probe failed.'}
    # The Windows certificate store must independently trust the CA; no silent trust installation or verification bypass.
    $trusted=Invoke-WebRequest -UseBasicParsing -Uri ($candidate.local_url+'login') -TimeoutSec 10
    if($trusted.StatusCode -ne 200 -or $trusted.Content -notmatch 'login-form'){throw 'Current Windows user does not trust the verified local HTTPS login.'}
    $listeners=@(Get-NetTCPConnection -State Listen -LocalPort $HttpsPort)
    if($listeners.Count -ne 1 -or $listeners[0].LocalAddress -cne '0.0.0.0'){throw 'Expected one IPv4 TLS listener independent of adapter state.'}
    $owner=Get-Process -Id $listeners[0].OwningProcess -ErrorAction Stop
    if($owner.Path -ine $i.httpd){throw 'Unexpected TLS listener owner.'}
    $localHttp=@(Get-NetTCPConnection -State Listen -LocalPort ([uri]$i.state.url).Port)
    if($localHttp.Count -ne 1 -or $localHttp[0].LocalAddress -ne '127.0.0.1'){throw 'HTTP must remain loopback-only.'}
    $step='add narrow private firewall rules while application LAN gate remains closed';[void](Get-PosLanInterface $Ip)
    [void](New-NetFirewallRule -Name $record.rule -DisplayName 'POS HTTPS private local subnet' -Direction Inbound -Action Allow -Profile Private -Protocol TCP -LocalPort $HttpsPort -LocalAddress $Ip -RemoteAddress $candidate.cidr -Program $i.httpd -InterfaceAlias $adapter.alias)
    $step='record accepted TLS then open LAN gate'
    Write-PosLanRecord $i.active $record
    Write-PosLanRecord $i.gate @{enabled=$true;transaction=$id}
    # Now test the exact LAN IP and its certificate SAN after the gate is opened.
    [void](Invoke-PosNative -Exe $i.php -Arguments @('-c',$i.php_ini,(Join-Path $manager 'pos-lan-probe.php'),($candidate.lan_url+'login'),(Join-Path $certDir 'ca.pem'),$CaFingerprint) -LogFile $i.log -TimeoutSeconds 25)
    Move-Item -LiteralPath $i.pending -Destination (Join-Path $backup 'committed.json')
    [pscustomobject]@{state='https_private_lan_ready';lan_url=$candidate.lan_url;local_url=$candidate.local_url;cidr=$candidate.cidr;ca_fingerprint=$record.ca_fingerprint;physical_mobile_acceptance_required=$true}|ConvertTo-Json
}catch{
    if($started -and $record){try{Close-PosLan $i $record}catch{throw "LAN setup failed during $step; automatic recovery not confirmed. LAN gate closed where possible; use Disable-PosLanHttps as administrator."}}
    throw "LAN setup stopped at $step. Original local configuration was retained or restored. No database data was changed."
}finally{$env:PATH=$oldPath;$env:OSPOS_ENV_DIR=$oldEnv;$lease.Dispose()}
