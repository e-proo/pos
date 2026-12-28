#Requires -Version 5.1
<# Signs only the exact, reviewed branded initial manager for local fresh private
   Beta pilot bootstrap. No target signing, portal publish, or installed
   trust change. Passphrases are entered locally through a masked prompt
   and passed to the signer over its private stdin; never command line. #>
[CmdletBinding()]
param(
    [string]$PhpExe,
    [string]$KeyDirectory=(Join-Path $env:USERPROFILE 'POS-Beta-Custody'),
    [string]$PublicDirectory=(Join-Path $env:USERPROFILE 'POS-Beta-Public'),
    [Parameter(Mandatory)][string]$BaselineDirectory,
    [string]$OutputDirectory=(Join-Path $env:USERPROFILE 'POS-Beta-Branded-Initial-R5'),
    [Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{64}$')][string]$ExpectedRootSha256,
    [Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{64}$')][string]$ExpectedOwnerKeyId,
    [switch]$ConfirmInitialPrivateBetaPilot,
    [SecureString]$FixturePassphrase
)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
if($env:OS -ne 'Windows_NT' -or -not $ConfirmInitialPrivateBetaPilot){throw 'Explicit private Beta pilot approval on owner workstation required.'}
$keys=(Resolve-Path -LiteralPath $KeyDirectory).ProviderPath
$pub=(Resolve-Path -LiteralPath $PublicDirectory).ProviderPath
$base=(Resolve-Path -LiteralPath $BaselineDirectory).ProviderPath
$out=[IO.Path]::GetFullPath($OutputDirectory)
if(Test-Path -LiteralPath $out){throw 'Initial delivery output already exists; no overwrite.'}
if($out.StartsWith($keys+'\',[StringComparison]::OrdinalIgnoreCase) -or $out.StartsWith($pub+'\',[StringComparison]::OrdinalIgnoreCase) -or $out -match '(?i)\\(?:POSFieldLocal|POSLabLocal|POSFieldBeta)(?:\\|$)'){throw 'Select a separate new public-output directory.'}
if($FixturePassphrase -and ($env:GITHUB_ACTIONS -cne 'true' -or -not $env:RUNNER_TEMP -or -not $keys.StartsWith($env:RUNNER_TEMP+'\',[StringComparison]::OrdinalIgnoreCase) -or -not $pub.StartsWith($env:RUNNER_TEMP+'\',[StringComparison]::OrdinalIgnoreCase) -or -not $out.StartsWith($env:RUNNER_TEMP+'\',[StringComparison]::OrdinalIgnoreCase))){throw 'Fixture mode requires hosted CI disposable directories.'}
$repo=Split-Path -Parent (Split-Path -Parent (Split-Path -Parent $PSScriptRoot))
Import-Module (Join-Path $repo 'tools\deployment\windows\PosNative.psm1') -Force
if(-not $PhpExe){$PhpExe=(Get-Command php.exe -ErrorAction Stop).Source}
$php=(Resolve-Path -LiteralPath $PhpExe).ProviderPath;$node=(Get-Command node.exe -ErrorAction Stop).Source
$sid=[Security.Principal.WindowsIdentity]::GetCurrent().User.Value
function VerifyProtected([string]$Path){
    $item=Get-Item -LiteralPath $Path -Force
    if($item.Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'Private custody path must not be a link.'}
    $acl=Get-Acl -LiteralPath $Path
    if($acl.GetOwner([Security.Principal.SecurityIdentifier]).Value -notin @($sid,'S-1-5-18','S-1-5-32-544')){throw 'Unexpected custody owner.'}
    if($item.PSIsContainer -and -not $acl.AreAccessRulesProtected){throw 'Private role ACL must be protected.'}
    foreach($ace in $acl.GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier])){
        if($ace.AccessControlType -ne [Security.AccessControl.AccessControlType]::Allow -or $ace.IdentityReference.Value -notin @($sid,'S-1-5-18')){throw 'Unexpected private custody permission.'}
    }
}
foreach($dir in @($keys,(Join-Path $keys 'catalog'),(Join-Path $keys 'package'),(Join-Path $keys 'owner'))){VerifyProtected $dir}
foreach($role in @('catalog','package','owner')){foreach($file in @('private.pem','public.pem','key-id.txt')){VerifyProtected (Join-Path $keys "$role\$file")}}
if((Get-FileHash -LiteralPath (Join-Path $pub 'root.json') -Algorithm SHA256).Hash -ine $ExpectedRootSha256 -or (Get-FileHash -LiteralPath (Join-Path $pub 'owner.pem') -Algorithm SHA256).Hash -ine $ExpectedOwnerKeyId){throw 'Public owner trust pin mismatch.'}
$knownArchive='2fd2a77fd0a4a730186e8efe7f3311673fa87957754bc65995f5b856d7f005b1';$knownManifest='e50e1094e579c7706bbf0979b0877e91aded76db396e985ae24e915420e31751'
if((Get-FileHash -LiteralPath (Join-Path $base 'release.zip') -Algorithm SHA256).Hash -ine $knownArchive -or (Get-FileHash -LiteralPath (Join-Path $base 'manifest.json') -Algorithm SHA256).Hash -ine $knownManifest){throw 'Exact reviewed initial manager bytes required.'}
Write-Host 'Initial branded manager 3.2.0 generation 1 only, source 69ef5f26922b95f642e0c2c3403778cb3f3704cb. Private CI 52202191862 / 53 files.'
Write-Host "Archive SHA-256: $knownArchive"
Write-Host 'Local non-commercial initial Beta pilot only. No portal approval, no installation, no Stable.'
if(-not $FixturePassphrase -and (Read-Host 'Type BOOTSTRAP to approve these exact initial bytes') -cne 'BOOTSTRAP'){throw 'Initial pilot not approved.'}
$values=New-Object 'System.Collections.Generic.List[string]'
$secure=$null;$plain=$null;$inputText=$null
try{
    foreach($role in @('catalog','package','owner')){
        $secure=if($FixturePassphrase){$FixturePassphrase}else{Read-Host "$role key passphrase" -AsSecureString}
        $plain=[Net.NetworkCredential]::new('',$secure).Password
        $len=[Text.Encoding]::UTF8.GetByteCount($plain)
        if($len -lt 16 -or $len -gt 128 -or $plain -match '[\x00-\x1f\x7f]'){throw 'Passphrase outside local signer bounds.'}
        $values.Add($plain);$plain=$null;$secure=$null
    }
    $inputText=($values -join "`n")+"`n"
    $tool=Join-Path $PSScriptRoot 'owner-beta-fresh-branded.mjs'
    $result=Invoke-PosNative -Exe $node -Arguments @($tool,$php,$pub,$keys,$base,$out,$ExpectedRootSha256,$ExpectedOwnerKeyId,'--confirm-branded-initial-beta-pilot') -InputText $inputText -TimeoutSeconds 180
    $m=$result.Output|ConvertFrom-Json
    if($m.state -cne 'owner_beta_initial_delivery_ready' -or $m.commercial -or $m.portal_approval -or $m.root_sha256 -cne $ExpectedRootSha256 -or $m.archive_sha256 -cne $knownArchive -or $m.manifest_sha256 -cne $knownManifest -or $m.release_id -cne '3.2.0-69ef5f26922b95f642e0c2c3403778cb3f3704cb'){throw 'Initial Beta result mismatch.'}
    $result.Output
}finally{
    $inputText=$null;$plain=$null;$secure=$null;$values.Clear()
}
