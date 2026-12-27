#Requires -Version 5.1
[CmdletBinding(DefaultParameterSetName='Verify')]
param([Parameter(Mandatory)][string]$Root,[Parameter(Mandatory)][string]$InventoryPath,
      [Parameter(Mandatory,ParameterSetName='Create')][switch]$Create,
      [Parameter(Mandatory,ParameterSetName='Verify')][ValidatePattern('^[a-f0-9]{64}$')][string]$ExpectedManifestSha256)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
Import-Module (Join-Path $PSScriptRoot 'PosInstallerInventory.psm1') -Force
if($Create){New-PosInstallerPayloadInventory $Root $InventoryPath|ConvertTo-Json -Compress}
else{Test-PosInstallerPayloadInventory $Root $InventoryPath $ExpectedManifestSha256|ConvertTo-Json -Compress}
