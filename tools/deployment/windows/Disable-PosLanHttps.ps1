#Requires -Version 5.1
#Requires -RunAsAdministrator
<# Restore the exact original local web configuration; no database restore or changes. #>
[CmdletBinding()]param([string]$InstallRoot='C:\ProgramData\POS',[switch]$ConfirmMaintenance)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
if(-not $ConfirmMaintenance){throw 'Confirm a maintenance window before removing LAN access.'}
Import-Module (Join-Path $PSScriptRoot 'PosNative.psm1') -Force
Import-Module (Join-Path $PSScriptRoot 'PosLanNative.psm1') -Force
$i=Get-PosLanInstall $InstallRoot
$lease=[IO.File]::Open((Join-Path $i.root 'control\.update-operation.lock'),[IO.FileMode]::OpenOrCreate,[IO.FileAccess]::ReadWrite,[IO.FileShare]::None)
$oldPath=$env:PATH
try{
    $i=Get-PosLanInstall $InstallRoot
    $recordPath=$(if(Test-Path -LiteralPath $i.pending){$i.pending}elseif(Test-Path -LiteralPath $i.active){$i.active}else{throw 'No recorded LAN setup or interrupted transaction.'})
    $record=[IO.File]::ReadAllText($recordPath)|ConvertFrom-Json
    $env:PATH=(Join-Path $i.root 'runtime\php')+';'+(Join-Path $i.root 'runtime\apache\bin')+';'+$oldPath
    Close-PosLan $i $record
    [pscustomobject]@{state='ready_local_only';url=$i.state.url;lan_enabled=$false;database_changed=$false}|ConvertTo-Json
}finally{$env:PATH=$oldPath;$lease.Dispose()}
