#Requires -Version 5.1
#Requires -RunAsAdministrator
<# Explicit offline key export; never send the recovery key through chat/email. #>
[CmdletBinding()]param([string]$InstallRoot='C:\ProgramData\POS',[Parameter(Mandatory)][string]$ProtectedOfflineDirectory,[switch]$ConfirmProtectedOfflineMedia)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
if(-not $ConfirmProtectedOfflineMedia){throw 'Use a separately protected encrypted offline destination and explicitly confirm.'}
$root=(Resolve-Path -LiteralPath $InstallRoot).ProviderPath;$destination=(Resolve-Path -LiteralPath $ProtectedOfflineDirectory).ProviderPath
if([IO.Path]::GetPathRoot($root) -eq [IO.Path]::GetPathRoot($destination)){throw 'Recovery key must be stored separately from the installation drive.'}
$key=Join-Path $root 'config\admin\backup.key';if(-not(Test-Path -LiteralPath $key -PathType Leaf) -or (Get-Item -LiteralPath $key).Length -ne 32){throw 'Recovery key is missing or invalid.'}
$file=Join-Path $destination ('POS-recovery-key-'+(Get-FileHash -LiteralPath $key -Algorithm SHA256).Hash.Substring(0,16)+'.bin')
if(Test-Path -LiteralPath $file){throw 'Recovery key export already exists.'};Copy-Item -LiteralPath $key -Destination $file
$hash=(Get-FileHash -LiteralPath $key -Algorithm SHA256).Hash;if((Get-FileHash -LiteralPath $file -Algorithm SHA256).Hash -ne $hash){throw 'Recovery key export checksum mismatch.'}
[pscustomobject]@{verified=$true;key_fingerprint_sha256=$hash;offline_destination=$file}|ConvertTo-Json
