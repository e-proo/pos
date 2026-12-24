#Requires -Version 5.1
#Requires -RunAsAdministrator
<# Launch a fresh, verified offline POS installation. Existing stores use their management updater. #>
[CmdletBinding()]param(
    [Parameter(Mandatory)][ValidatePattern('^[a-fA-F0-9]{64}$')][string]$ExpectedRuntimeManifestSha256,
    [Parameter(Mandatory)][ValidatePattern('^[a-fA-F0-9]{64}$')][string]$ExpectedPublisherKeySha256,
    [string]$InstallRoot='',
    [ValidateRange(1024,65535)][int]$HttpPort=8091,
    [ValidateRange(1024,65535)][int]$DatabasePort=3307,
    [string]$ServicePrefix='',
    [Security.SecureString]$AdminPassword,
    [switch]$ConfirmFreshInstall,
    [switch]$ConfirmLabUse
)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
if(-not $ConfirmFreshInstall){throw 'Fresh installation must be explicitly confirmed. Existing installations are never overwritten.'}
$meta=[IO.File]::ReadAllText((Join-Path $PSScriptRoot 'delivery.json'))|ConvertFrom-Json
if($meta.format -ne 1 -or $meta.runtime_manifest_sha256 -ine $ExpectedRuntimeManifestSha256 -or $meta.publisher_key_sha256 -ine $ExpectedPublisherKeySha256){throw 'Bundle identity does not match trusted fingerprints.'}
if($meta.lab_only -eq $true){
    if(-not $ConfirmLabUse){throw 'This is a LAB-ONLY package, not a commercial release. Explicit -ConfirmLabUse is required.'}
    if(-not $InstallRoot){$InstallRoot='C:\POSLabLocal'}
    if(-not $ServicePrefix){$ServicePrefix='POSLabLocal'}
}else{
    if($ConfirmLabUse -or $meta.release -match '(?i)(?:^|-)lab(?:-|$)'){throw 'Commercial bundle identity is inconsistent.'}
    if(-not $InstallRoot){$InstallRoot='C:\ProgramData\POS'}
    if(-not $ServicePrefix){$ServicePrefix='POS'}
}
$runtime=Join-Path $PSScriptRoot 'runtime';$package=Join-Path $PSScriptRoot 'application';$key=Join-Path $PSScriptRoot 'publisher-public.pem';$install=Join-Path $PSScriptRoot 'deployment\windows\Install-PosWindows.ps1'
$params=@{RuntimeBundle=$runtime;RuntimeManifestSha256=$ExpectedRuntimeManifestSha256;PackageDirectory=$package;PublisherPublicKey=$key;PublisherKeySha256=$ExpectedPublisherKeySha256;InstallRoot=$InstallRoot;HttpPort=$HttpPort;DatabasePort=$DatabasePort;ServicePrefix=$ServicePrefix;ConfirmFreshInstall=$true}
if($AdminPassword){$params.AdminPassword=$AdminPassword}
& $install @params
