#Requires -Version 5.1
<# Run only on the technician's trusted OFFLINE computer. Never run this CA tool on the cashier. #>
[CmdletBinding()]param(
    [Parameter(Mandatory)][ValidateSet('Create','Sign')][string]$Action,
    [Parameter(Mandatory)][string]$PhpExe,
    [Parameter(Mandatory)][string]$OfflineCaDirectory,
    [Parameter(Mandatory)][ValidatePattern('^[A-Za-z0-9][A-Za-z0-9_-]{1,39}$')][string]$StoreId,
    [string]$CsrPath,[string]$PrivateIp,[string]$OutputCertificate,
    [Security.SecureString]$CaPassword,[switch]$ConfirmOfflineCa
)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
if(-not $ConfirmOfflineCa){throw 'Explicit confirmation of trusted offline CA storage required.'}
Import-Module (Join-Path $PSScriptRoot 'PosNative.psm1') -Force
$interactive=(-not $CaPassword)
if($interactive){$CaPassword=Read-Host 'Offline shop CA passphrase (at least 16 bytes)' -AsSecureString}
$plain=[Net.NetworkCredential]::new('', $CaPassword).Password
try{
    if($interactive -and $Action -eq 'Create'){$confirm=Read-Host 'Confirm offline CA passphrase' -AsSecureString;$second=[Net.NetworkCredential]::new('', $confirm).Password;if($plain -cne $second){throw 'CA passwords do not match.'};$second=$null;$confirm=$null}
    $php=(Resolve-Path -LiteralPath $PhpExe).ProviderPath;$manager=Join-Path (Split-Path -Parent $PSScriptRoot) 'pos-lan-cert.php'
    if($Action -eq 'Create'){$arguments=@($manager,'create-ca',$OfflineCaDirectory,$StoreId)}
    else{if([string]::IsNullOrWhiteSpace($CsrPath) -or [string]::IsNullOrWhiteSpace($PrivateIp) -or [string]::IsNullOrWhiteSpace($OutputCertificate)){throw 'CSR path, approved private IP and output certificate required.'};$arguments=@($manager,'sign',$OfflineCaDirectory,$CsrPath,$StoreId,$PrivateIp,$OutputCertificate)}
    $r=Invoke-PosNative -Exe $php -Arguments $arguments -InputText ($plain+"`n") -TimeoutSeconds 120
    $r.Output
}finally{$plain=$null;$second=$null;$CaPassword=$null}
