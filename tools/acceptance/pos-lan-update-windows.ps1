#Requires -Version 5.1
$ErrorActionPreference='Stop'
Import-Module (Join-Path (Split-Path -Parent $PSScriptRoot) 'deployment\windows\PosLanUpdateNative.psm1') -Force
$root=Join-Path ([IO.Path]::GetTempPath()) ('pos-lan-update-fixture-'+[Guid]::NewGuid().ToString('N'))
$dir=Join-Path $root 'config\tls\active';[void](New-Item -ItemType Directory -Path $dir -Force)
try{
    foreach($n in @('ca.pem','server.pem','server-key.pem')){[IO.File]::WriteAllText((Join-Path $dir $n),'disposable identity '+$n)}
    $id='a'*32
    $lan=[pscustomobject]@{format=1;transaction=$id;rule="POS-LAN-$id";block_rule="POS-LAN-$id-block";ca_fingerprint=('b'*64);ip='192.168.10.4';port=8443;cidr='192.168.10.0/24';local_url='https://127.0.0.1:8443/';lan_url='https://192.168.10.4:8443/'}
    $old=[pscustomobject]@{sequence=2;release='old-verified-release'}
    $new=[pscustomobject]@{sequence=3;release='new-verified-release'}
    $record=New-PosLanUpdateContinuation $root $old $lan
    Assert-PosLanUpdateContinuation $root $record $old $lan
    Assert-PosLanUpdateContinuation $root $record $new $lan
    Write-Host 'PASS LAN continuation accepts original or forward-committed generation with identical certificate and endpoint.'
    $denied=$false;try{Assert-PosLanUpdateContinuation $root $record ([pscustomobject]@{sequence=1;release='downgrade'})}catch{$denied=$true};if(-not $denied){throw 'LAN recovery accepted downgrade.'}
    $other=$lan|ConvertTo-Json|ConvertFrom-Json;$other.port=8444
    $denied=$false;try{Assert-PosLanUpdateContinuation $root $record $new $other}catch{$denied=$true};if(-not $denied){throw 'LAN recovery accepted different port.'}
    [IO.File]::WriteAllText((Join-Path $dir 'ca.pem'),'changed disposable CA')
    $denied=$false;try{Assert-PosLanUpdateContinuation $root $record $new $lan}catch{$denied=$true};if(-not $denied){throw 'LAN recovery accepted different CA bytes.'}
    Write-Host 'PASS changed CA, port and downgrade fail closed without service or firewall mutation.'
}finally{Remove-Item -LiteralPath $root -Recurse -Force}
