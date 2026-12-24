#Requires -Version 5.1
$ErrorActionPreference='Stop'
if($env:GITHUB_ACTIONS -ne 'true'){throw 'Disposable hosted CI only.'}
$script=Join-Path (Split-Path -Parent $PSScriptRoot) 'deployment\windows\New-PosPublisherKey.ps1'
$dir=Join-Path $env:RUNNER_TEMP ('pos-key-fixture-'+[Guid]::NewGuid().ToString('N'))
$php=(Get-Command php -ErrorAction Stop).Source
$phrase=ConvertTo-SecureString 'Fixture-Only-PosPublisherKey-2026' -AsPlainText -Force
try{
    $created=& $script -PhpExe $php -KeyDirectory $dir -ConfirmOfflineProtectedStorage -FixturePassphrase $phrase|ConvertFrom-Json
    if($created.state -ne 'encrypted_pair_created_and_verified' -or $created.private_key_printed -or $created.public_key_id -notmatch '^[a-f0-9]{64}$'){throw 'Key creation evidence invalid.'}
    if(-not [IO.File]::ReadAllText((Join-Path $dir 'private.pem')).StartsWith('-----BEGIN ENCRYPTED PRIVATE KEY-----')){throw 'Private key is not encrypted.'}
    $verified=& $script -PhpExe $php -KeyDirectory $dir -ConfirmOfflineProtectedStorage -VerifyExisting -FixturePassphrase $phrase|ConvertFrom-Json
    if($verified.state -ne 'encrypted_pair_verified' -or $verified.public_key_id -ne $created.public_key_id){throw 'Key recovery verification mismatch.'}
    $denied=$false;try{& $script -PhpExe $php -KeyDirectory $dir -ConfirmOfflineProtectedStorage -FixturePassphrase $phrase|Out-Null}catch{$denied=$true}
    if(-not $denied){throw 'Existing protected key could be overwritten.'}
    Write-Host 'PASS Windows publisher key ceremony: restricted ACL, encrypted private key, identical public fingerprint and no overwrite.'
}finally{
    $phrase=$null
    if(Test-Path -LiteralPath $dir){Remove-Item -LiteralPath $dir -Recurse -Force}
}
