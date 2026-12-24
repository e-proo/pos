#Requires -Version 5.1
Set-StrictMode -Version Latest
$ErrorActionPreference='Stop'
Import-Module (Join-Path $PSScriptRoot 'PosLanNative.psm1')
function Get-PosUpdateCertificateIdentity([string]$Root){
    $dir=Join-Path $Root 'config\tls\active'
    $p=Get-Item -LiteralPath $dir -Force
    if(-not $p.PSIsContainer -or ($p.Attributes -band [IO.FileAttributes]::ReparsePoint)){throw 'Unsafe TLS directory.'}
    $hashes=[ordered]@{}
    foreach($name in @('ca.pem','server.pem','server-key.pem')){
        $path=Join-Path $dir $name;$file=Get-Item -LiteralPath $path -Force
        if($file.PSIsContainer -or ($file.Attributes -band [IO.FileAttributes]::ReparsePoint)){throw 'Invalid pinned TLS file.'}
        $hashes[$name]=(Get-FileHash -LiteralPath $path -Algorithm SHA256).Hash.ToLowerInvariant()
    }
    [pscustomobject]$hashes
}
function New-PosLanUpdateContinuation([string]$Root,[object]$State,[object]$Lan){
    if($Lan.format -ne 1 -or $Lan.transaction -cnotmatch '^[a-f0-9]{32}$' -or $Lan.rule -cne ('POS-LAN-'+$Lan.transaction) -or $Lan.block_rule -cne ('POS-LAN-'+$Lan.transaction+'-block') -or $Lan.ca_fingerprint -cnotmatch '^[a-f0-9]{64}$'){throw 'Invalid accepted LAN record.'}
    $port=[int]$Lan.port
    if($port -lt 1024 -or $port -gt 65535 -or $Lan.ip -notmatch '^\d{1,3}(?:\.\d{1,3}){3}$' -or $Lan.local_url -cne "https://127.0.0.1:${port}/" -or $Lan.lan_url -cne "https://$($Lan.ip):${port}/"){throw 'Invalid approved LAN endpoint.'}
    $hash=Get-PosUpdateCertificateIdentity $Root
    [pscustomobject]@{format=1;transaction=[Guid]::NewGuid().ToString('N');original_sequence=[int]$State.sequence;original_release=[string]$State.release;ip=[string]$Lan.ip;port=$port;cidr=[string]$Lan.cidr;ca_fingerprint=[string]$Lan.ca_fingerprint;local_url=[string]$Lan.local_url;lan_url=[string]$Lan.lan_url;certificate_identity=$hash;created_utc=[DateTime]::UtcNow.ToString('o')}
}
function Assert-PosLanUpdateContinuation([string]$Root,[object]$Record,[object]$Installed,[object]$ActiveLan=$null){
    if($Record.format -ne 1 -or $Record.transaction -cnotmatch '^[a-f0-9]{32}$' -or $Record.ca_fingerprint -cnotmatch '^[a-f0-9]{64}$' -or $Record.original_sequence -lt 1 -or [int]$Installed.sequence -lt [int]$Record.original_sequence){throw 'Unsafe LAN continuation or older installed generation.'}
    if([int]$Installed.sequence -eq [int]$Record.original_sequence -and $Installed.release -cne $Record.original_release){throw 'Original generation identity changed.'}
    $cert=Get-PosUpdateCertificateIdentity $Root
    foreach($name in @('ca.pem','server.pem','server-key.pem')){
        if($Record.certificate_identity.($name) -cnotmatch '^[a-f0-9]{64}$' -or $cert.($name) -cne $Record.certificate_identity.($name)){throw 'TLS material changed during update; no automatic enablement.'}
    }
    if($ActiveLan){
        foreach($field in @('ip','port','cidr','ca_fingerprint','local_url','lan_url')){
            if([string]$ActiveLan.$field -cne [string]$Record.$field){throw 'LAN endpoint or certificate identity differs from pre-update record.'}
        }
    }
}
Export-ModuleMember -Function Get-PosUpdateCertificateIdentity,New-PosLanUpdateContinuation,Assert-PosLanUpdateContinuation
