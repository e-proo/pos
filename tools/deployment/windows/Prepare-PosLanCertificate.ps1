#Requires -Version 5.1
#Requires -RunAsAdministrator
<# Generates a server key and public CSR only. No CA trust, network or service changes. #>
[CmdletBinding()]param([string]$InstallRoot='C:\ProgramData\POS',[Parameter(Mandatory)][string]$Ip,[Parameter(Mandatory)][ValidatePattern('^[A-Za-z0-9][A-Za-z0-9_-]{1,39}$')][string]$StoreId,[switch]$ArchivePrevious)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
Import-Module (Join-Path $PSScriptRoot 'PosNative.psm1') -Force
Import-Module (Join-Path $PSScriptRoot 'PosLanNative.psm1') -Force
$i=Get-PosLanInstall $InstallRoot
$lease=[IO.File]::Open((Join-Path $i.root 'control\.update-operation.lock'),[IO.FileMode]::OpenOrCreate,[IO.FileAccess]::ReadWrite,[IO.FileShare]::None)
try{
$i=Get-PosLanInstall $InstallRoot;[void](Get-PosLanInterface $Ip)
if((Test-Path -LiteralPath $i.pending)-or(Test-Path -LiteralPath $i.active)-or(Test-Path -LiteralPath $i.gate)){throw 'Existing LAN setup must be recovered or disabled before preparing a new certificate.'}
$tls=Join-Path $i.root 'config\tls';if(-not(Test-Path -LiteralPath $tls)){[void](New-Item -ItemType Directory -Path $tls)}
if((Get-Item -LiteralPath $tls -Force).Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'Unsafe certificate directory.'}
$target=Join-Path $tls 'active'
if(Test-Path -LiteralPath $target){if(-not $ArchivePrevious){throw 'Previous key exists; explicit ArchivePrevious required after LAN rollback.'};if((Get-Item -LiteralPath $target -Force).Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'Unsafe previous certificate directory.'};Move-Item -LiteralPath $target -Destination (Join-Path $tls ('archived-'+[Guid]::NewGuid().ToString('N')))}
$manager=Split-Path -Parent $PSScriptRoot
$r=Invoke-PosNative -Exe $i.php -Arguments @('-c',$i.php_ini,(Join-Path $manager 'pos-lan-cert.php'),'request',$target,$StoreId,$Ip) -LogFile $i.log
$r.Output
Write-Host 'Send only server.csr to the offline shop CA administrator; keep server-key.pem private on this computer.'

}finally{$lease.Dispose()}
