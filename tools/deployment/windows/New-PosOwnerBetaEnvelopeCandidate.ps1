#Requires -Version 5.1
# Developer build-only: OWNER BETA TEST ONLY. Never signs, publishes,
# installs or authorizes commercial deployment. Stable builder is separate.
[CmdletBinding()]param(
 [Parameter(Mandatory)][string]$PreparedContainer,
 [Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{64}$')][string]$ExpectedInventorySha256,
 [Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{64}$')][string]$ExpectedProfileSha256,
 [Parameter(Mandatory)][string]$PublisherPublicDerCertificate,
 [Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{64}$')][string]$ExpectedCertificateSha256,
 [Parameter(Mandatory)][ValidatePattern('^[a-fA-F0-9]{40}$')][string]$ExpectedSignerThumbprint,
 [Parameter(Mandatory)][string]$NsisReleaseZip,
 [Parameter(Mandatory)][string]$OutputDirectory,
 [Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{64}$')][string]$ExpectedBetaRootSha256,
 [switch]$ConfirmOwnerBetaOnly
)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
if(-not $ConfirmOwnerBetaOnly){throw 'owner_beta_explicit_test_confirmation_required'}
Import-Module (Join-Path $PSScriptRoot 'PosInstallerInventory.psm1') -Force
Import-Module (Join-Path $PSScriptRoot 'PosNative.psm1') -Force
function Hash([string]$Path){(Get-FileHash -LiteralPath $Path -Algorithm SHA256).Hash.ToLowerInvariant()}
function Assert-RegularInput([string]$Path,[long]$Max){
    $i=Get-Item -LiteralPath $Path -Force
    if($i.PSIsContainer -or $i.Attributes -band [IO.FileAttributes]::ReparsePoint -or $i.LinkType -or $i.Length -lt 1 -or $i.Length -gt $Max -or @(Get-Item -LiteralPath $i.FullName -Stream *).Count -ne 1){throw 'customer_envelope_input_unsafe'}
    $p=$i.Directory;while($p){if($p.Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'customer_envelope_input_unsafe'};$p=$p.Parent}
    $i.FullName
}
$zip=Assert-RegularInput $NsisReleaseZip 100MB
$nsisPin='ba63dffc4410ee89193e1cb5a41989991bd77c61068da17e3156d136b7b0b3d8'
if((Hash $zip) -cne $nsisPin){throw 'customer_envelope_compiler_pin'}
$certFile=Assert-RegularInput $PublisherPublicDerCertificate 65536
$bytes=[IO.File]::ReadAllBytes($certFile)
$sha=[Security.Cryptography.SHA256]::Create()
try{$derHash=[BitConverter]::ToString($sha.ComputeHash($bytes)).Replace('-','').ToLowerInvariant()}finally{$sha.Dispose()}
if($derHash -cne $ExpectedCertificateSha256 -or [Security.Cryptography.X509Certificates.X509Certificate2]::GetCertContentType($bytes) -ne [Security.Cryptography.X509Certificates.X509ContentType]::Cert){throw 'customer_envelope_certificate_pin'}
$cert=[Security.Cryptography.X509Certificates.X509Certificate2]::new($bytes)
try{
    if($cert.HasPrivateKey -or [Convert]::ToBase64String($cert.RawData) -cne [Convert]::ToBase64String($bytes) -or $cert.Thumbprint -ine $ExpectedSignerThumbprint -or $cert.NotBefore -gt (Get-Date) -or $cert.NotAfter -le (Get-Date)){throw 'customer_envelope_certificate_pin'}
    if($cert.Subject -cne 'CN=POS Owner Beta Test Only' -or $cert.Issuer -cne $cert.Subject -or $cert.NotAfter -gt (Get-Date).AddDays(7)){throw 'owner_beta_short_lived_self_issued_test_certificate_required'}
    $eku=@($cert.Extensions|Where-Object {$_.Oid.Value -eq '2.5.29.37'})
    if($eku.Count -ne 1 -or @($eku[0].EnhancedKeyUsages|Where-Object {$_.Value -eq '1.3.6.1.5.5.7.3.3'}).Count -ne 1){throw 'customer_envelope_certificate_usage'}
}finally{$cert.Dispose()}
$container=(Get-Item -LiteralPath $PreparedContainer -Force).FullName
[void](Get-PosInstallerPayloadInventory $container)
if(((@(Get-ChildItem -LiteralPath $container -Force|ForEach-Object Name|Sort-Object)) -join '|') -cne 'payload|payload.inventory.json'){throw 'customer_envelope_container_shape'}
$payload=Join-Path $container 'payload';$inventory=Join-Path $container 'payload.inventory.json'
function Verify-Payload([string]$Root,[string]$Manifest){
    $v=Test-PosInstallerPayloadInventory $Root $Manifest $ExpectedInventorySha256
    if($v.state -cne 'payload_inventory_verified' -or $v.executed -or $v.commercial_approved){throw 'customer_envelope_inventory'}
    $profile=Assert-RegularInput (Join-Path $Root 'customer-payload.json') 65536
    $raw=[IO.File]::ReadAllBytes($profile)
    $h=[Security.Cryptography.SHA256]::Create()
    try{$pin=[BitConverter]::ToString($h.ComputeHash($raw)).Replace('-','').ToLowerInvariant()}finally{$h.Dispose()}
    if($pin -cne $ExpectedProfileSha256){throw 'customer_envelope_profile_pin'}
    $p=[Text.Encoding]::UTF8.GetString($raw)|ConvertFrom-Json
    $d=[IO.File]::ReadAllText((Join-Path $Root 'delivery.json'))|ConvertFrom-Json
    if($p.format -ne 1 -or $p.kind -cne 'pos-customer-installer-inputs' -or $p.windows_signing_completed -ne $false -or $p.commercial_approved -ne $false -or $p.review.state -cne 'fresh_installer_inputs_verified' -or $p.review.domain -cne 'beta' -or $p.review.manager.domain -cne 'beta' -or $p.review.root_sha256 -cne $ExpectedBetaRootSha256 -or $p.review.manager.root_sha256 -cne $ExpectedBetaRootSha256 -or $p.review.manager.payload_verified -ne $true -or $p.review.application_sequence -ne 1 -or $p.review.actual_machine_verified -ne $false -or $p.review.installed -ne $false -or $p.review.commercial_approved -ne $false -or $d.lab_only -ne $true -or $d.sequence -ne 1 -or $d.release -cne $p.review.release){throw 'owner_beta_exact_noncommercial_inputs_required'}
    foreach($f in @('Install-POS-GUI.ps1','PosInstallerWizard.psm1','PosPreparedInstaller.psm1')){
        if((Hash (Join-Path $Root $f)) -cne (Hash (Join-Path (Join-Path $PSScriptRoot 'distribution') $f))){throw 'customer_envelope_gui_source_mismatch'}
    }
    if((Hash (Join-Path $Root 'PosInstallerInventory.psm1')) -cne (Hash (Join-Path $PSScriptRoot 'PosInstallerInventory.psm1'))){throw 'customer_envelope_inventory_source_mismatch'}
    if((Hash (Join-Path $Root 'pos-brand.ico')) -cne '0defc05d61a8f26bf19493656bf33be727daa52a74184aebc979cf44367902b0'){throw 'customer_envelope_brand_icon_invalid'}
    $p.review.release
}
$release=Verify-Payload $payload $inventory
if($release -cnotmatch '^([0-9]{1,5})\.([0-9]{1,5})\.([0-9]{1,5})(?:[-.]|$)'){throw 'customer_envelope_product_version_invalid'}
$parts=@([int]$Matches[1],[int]$Matches[2],[int]$Matches[3])
if(@($parts|Where-Object {$_ -gt 65535}).Count){throw 'customer_envelope_product_version_invalid'}
$productVersion=($parts -join '.')+'.1'
$out=[IO.Path]::GetFullPath($OutputDirectory)
if(Test-Path -LiteralPath $out){throw 'customer_envelope_output_must_be_new'}
$parent=Get-Item -LiteralPath (Split-Path -Parent $out) -Force
if(-not $parent.PSIsContainer -or $out.StartsWith($container.TrimEnd([char]'\')+'\',[StringComparison]::OrdinalIgnoreCase)){throw 'customer_envelope_output_parent'}
$p=$parent;while($p){if($p.Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'customer_envelope_output_parent'};$p=$p.Parent}
$drive=[IO.DriveInfo]::new([IO.Path]::GetPathRoot($out));if($drive.DriveType -ne [IO.DriveType]::Fixed -or $drive.DriveFormat -ine 'NTFS'){throw 'customer_envelope_output_parent'}
$work=Join-Path $parent.FullName ('.pos-envelope-build-'+[guid]::NewGuid().ToString('N'))
[void](New-Item -ItemType Directory -Path $work)
try{
    $copy=Join-Path $work 'container';[void](New-Item -ItemType Directory -Path $copy)
    Copy-Item -LiteralPath $payload -Destination (Join-Path $copy 'payload') -Recurse -Force
    Copy-Item -LiteralPath $inventory -Destination (Join-Path $copy 'payload.inventory.json')
    if((Verify-Payload (Join-Path $copy 'payload') (Join-Path $copy 'payload.inventory.json')) -cne $release){throw 'customer_envelope_payload_changed'}
    $compilerZip=Join-Path $work 'compiler.zip';Copy-Item -LiteralPath $zip -Destination $compilerZip
    if((Hash $compilerZip) -cne $nsisPin){throw 'customer_envelope_compiler_pin'}
    $compilerDir=Join-Path $work 'compiler'
    Expand-Archive -LiteralPath $compilerZip -DestinationPath $compilerDir
    $exes=@(Get-ChildItem -LiteralPath $compilerDir -Filter makensis.exe -File -Recurse|Where-Object {$_.Directory.Name -ieq 'bin'})
    if($exes.Count -ne 1){throw 'customer_envelope_compiler_shape'}
    $exe=$exes[0].FullName
    if((Invoke-PosNative -Exe $exe -Arguments @('/VERSION') -TimeoutSeconds 30).Output.Trim() -notmatch '^v?3\.13$'){throw 'customer_envelope_compiler_version'}
    $src=Join-Path $PSScriptRoot 'owner-beta-envelope'
    Copy-Item -LiteralPath (Join-Path $src 'PosOwnerBetaEnvelope.nsi') -Destination (Join-Path $work 'PosOwnerBetaEnvelope.nsi')
    Copy-Item -LiteralPath (Join-Path $src 'Start-PosOwnerBetaEnvelopeGuard.ps1') -Destination (Join-Path $work 'Start-PosOwnerBetaEnvelopeGuard.ps1')
    Copy-Item -LiteralPath (Join-Path $PSScriptRoot 'PosInstallerInventory.psm1') -Destination (Join-Path $work 'PosInstallerInventory.psm1')
    $guardPin=Hash (Join-Path $work 'Start-PosOwnerBetaEnvelopeGuard.ps1');$modulePin=Hash (Join-Path $work 'PosInstallerInventory.psm1')
    Copy-Item -LiteralPath (Join-Path $copy 'payload\pos-brand.ico') -Destination (Join-Path $work 'pos-brand.ico')
    if((Hash (Join-Path $work 'pos-brand.ico')) -cne '0defc05d61a8f26bf19493656bf33be727daa52a74184aebc979cf44367902b0'){throw 'customer_envelope_brand_icon_invalid'}
    $templatePin=Hash (Join-Path $work 'PosOwnerBetaEnvelope.nsi')
    $result=Join-Path $work 'result';[void](New-Item -ItemType Directory -Path $result)
    # The compiler only receives fixed relative paths and validated hex pins,
    # never a caller path interpolated into PowerShell or NSIS source.
    $argsCompile=@('/NOCONFIG','/V3',"/DPOS_PRODUCT_VERSION=$productVersion",'/DPOS_UNSIGNED_OWNER_BETA=1','/DPOS_OUTPUT=result\POS-Owner-Beta-UNSIGNED.exe','/DPOS_CONTAINER=container','/DPOS_INVENTORY_MODULE=PosInstallerInventory.psm1','/DPOS_GUARD_SCRIPT=Start-PosOwnerBetaEnvelopeGuard.ps1',"/DPOS_GUARD_SHA=$guardPin","/DPOS_MODULE_SHA=$modulePin","/DPOS_INVENTORY_SHA=$ExpectedInventorySha256","/DPOS_PROFILE_SHA=$ExpectedProfileSha256","/DPOS_SIGNER=$ExpectedSignerThumbprint","/DPOS_CERT_SHA=$ExpectedCertificateSha256",'PosOwnerBetaEnvelope.nsi')
    $build=Invoke-PosNative -Exe $exe -Arguments $argsCompile -WorkingDirectory $work -TimeoutSeconds 900 -AllowFailure
    if($build.ExitCode -ne 0){throw ('customer_envelope_compile_failed: '+$build.Output)}
    $candidate=Join-Path $result 'POS-Owner-Beta-UNSIGNED.exe'
    if((Get-AuthenticodeSignature -LiteralPath $candidate).Status -ne 'NotSigned'){throw 'customer_envelope_must_be_unsigned'}
    [void](Verify-Payload (Join-Path $copy 'payload') (Join-Path $copy 'payload.inventory.json'))
    [void](Verify-Payload $payload $inventory)
    $proof=[ordered]@{format=1;state='unsigned_owner_beta_envelope_candidate';domain='beta';owner_test_only=$true;beta_root_sha256=$ExpectedBetaRootSha256;release=$release;unsigned_exe_sha256=(Hash $candidate);unsigned_exe_bytes=(Get-Item -LiteralPath $candidate).Length;inventory_sha256=$ExpectedInventorySha256;profile_sha256=$ExpectedProfileSha256;certificate_der_sha256=$derHash;certificate_thumbprint=$ExpectedSignerThumbprint.ToUpperInvariant();nsis_zip_sha256=$nsisPin;template_sha256=$templatePin;brand_icon_sha256='0defc05d61a8f26bf19493656bf33be727daa52a74184aebc979cf44367902b0';product_version=$productVersion;guard_sha256=$guardPin;inventory_module_sha256=$modulePin;windows_signing_completed=$false;actual_machine_verified=$false;commercial_approved=$false;published=$false}
    $json=$proof|ConvertTo-Json -Compress
    [IO.File]::WriteAllText((Join-Path $result 'candidate.json'),$json,[Text.UTF8Encoding]::new($false))
    [IO.Directory]::Move($result,$out)
    $json
}finally{
    # The build owns this one unique work tree, never the input or output.
    if(Test-Path -LiteralPath $work){try{[void](Get-PosInstallerPayloadInventory $work);Remove-Item -LiteralPath $work -Force -Recurse}catch{Write-Warning 'Isolated build work retained for inspection.'}}
}
