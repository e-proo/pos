#Requires -Version 5.1
#Requires -RunAsAdministrator
[CmdletBinding(DefaultParameterSetName='Prepare')]
param(
    [Parameter(Mandatory,ParameterSetName='Prepare')][switch]$PrepareCertificate,
    [Parameter(Mandatory,ParameterSetName='Sign')][string]$CandidateDirectory,
    [Parameter(Mandatory,ParameterSetName='Sign')][string]$ExpectedCandidateReceiptSha256,
    [Parameter(Mandatory,ParameterSetName='Sign')][string]$ExpectedUnsignedExeSha256,
    [Parameter(Mandatory,ParameterSetName='Sign')][string]$PublicDerCertificate,
    [Parameter(Mandatory,ParameterSetName='Sign')][string]$ExpectedCertificateSha256,
    [Parameter(Mandatory,ParameterSetName='Sign')][string]$ExpectedThumbprint,
    [Parameter(Mandatory)][string]$OutputDirectory
)
. (Join-Path $PSScriptRoot 'PosSupervisedWindowsCommon.ps1')
$sid = Assert-SupervisedAccount
if ($PrepareCertificate) {
    if ((Read-Host 'Create one short-lived local non-exportable installer signing key? Type PREPARE') -cne 'PREPARE') { throw 'Not approved.' }
    $out = New-SupervisedDirectory $OutputDirectory $sid
    $cert = New-SelfSignedCertificate -Type CodeSigningCert -Subject $SupervisedSubject -CertStoreLocation 'Cert:\CurrentUser\My' -KeyAlgorithm RSA -KeyLength 3072 -HashAlgorithm SHA256 -KeyExportPolicy NonExportable -Provider 'Microsoft Software Key Storage Provider' -NotAfter (Get-Date).AddHours(47) -TextExtension @('2.5.29.19={critical}{text}ca=0')
    try {
        Assert-SupervisedCert $cert $cert.Thumbprint
        Assert-SupervisedTrustAbsent $cert.Thumbprint
        $cer = Join-Path $out 'epro-POS-Supervised-Public.cer'
        Export-Certificate -Cert $cert -FilePath $cer -Type CERT | Out-Null
        [ordered]@{state='supervised_public_certificate_ready';subject=$cert.Subject;thumbprint=$cert.Thumbprint;certificate_der_sha256=(Get-SupervisedHash $cer);not_after_utc=$cert.NotAfter.ToUniversalTime().ToString('o');public_der=$cer;windows_signing_completed=$false;commercial_approved=$false;public_publisher=$false}|ConvertTo-Json
    } catch {
        Remove-Item -LiteralPath "Cert:\CurrentUser\My\$($cert.Thumbprint)" -DeleteKey -Force
        throw
    }
    return
}
$receiptPath = Assert-SupervisedFile (Join-Path $CandidateDirectory 'candidate.json') $ExpectedCandidateReceiptSha256
$exe = Assert-SupervisedFile (Join-Path $CandidateDirectory 'POS-Customer-UNSIGNED.exe') $ExpectedUnsignedExeSha256
$r = Get-Content -LiteralPath $receiptPath -Raw | ConvertFrom-Json
if ($r.format -ne 1 -or $r.state -cne 'unsigned_customer_envelope_candidate' -or $r.domain -cne 'stable' -or $r.windows_signing_completed -ne $false -or $r.actual_machine_verified -ne $false -or $r.commercial_approved -ne $false -or $r.published -ne $false -or $r.unsigned_exe_sha256 -ine $ExpectedUnsignedExeSha256 -or $r.unsigned_exe_bytes -ne (Get-Item -LiteralPath $exe).Length -or $r.certificate_der_sha256 -ine $ExpectedCertificateSha256 -or $r.certificate_thumbprint -ine $ExpectedThumbprint) { throw 'Exact reviewed Stable candidate receipt mismatch.' }
$cer = Assert-SupervisedFile $PublicDerCertificate $ExpectedCertificateSha256
$public = Get-SupervisedPublicCert $cer $ExpectedCertificateSha256 $ExpectedThumbprint
Assert-SupervisedTrustAbsent $public.Thumbprint
$signer = Get-Item -LiteralPath "Cert:\CurrentUser\My\$($public.Thumbprint)"
Assert-SupervisedCert $signer $public.Thumbprint
if (-not $signer.HasPrivateKey -or [Convert]::ToBase64String($signer.RawData) -cne [Convert]::ToBase64String($public.RawData)) { throw 'Matching local signing key required.' }
$key = [Security.Cryptography.X509Certificates.RSACertificateExtensions]::GetRSAPrivateKey($signer)
try {
    if ($key -isnot [Security.Cryptography.RSACng] -or $key.Key.ExportPolicy -ne [Security.Cryptography.CngExportPolicies]::None) { throw 'Signing key must be non-exportable CNG key.' }
} finally { if ($key) { $key.Dispose() } }
Write-Host "Reviewed Stable release: $($r.release)"
Write-Host "Unsigned SHA256: $ExpectedUnsignedExeSha256"
Write-Host "Temporary signer: $($public.Subject) / $($public.Thumbprint)"
Write-Host 'Only this local signing copy; temporary trust in this Windows user profile will be removed. No POS signing keys are used.'
if ((Read-Host 'Type SIGN-STABLE to approve signing and temporary CurrentUser trust') -cne 'SIGN-STABLE') { throw 'Not approved.' }
$out = New-SupervisedDirectory $OutputDirectory $sid
$stage = New-SupervisedDirectory (Join-Path ([Environment]::GetFolderPath('ProgramFiles')) ('POS-Supervised-Sign-'+[guid]::NewGuid().ToString('N'))) $sid
try {
$signed = Join-Path $stage 'epro-POS-Setup.exe'
$outCer = Join-Path $stage 'epro-POS-Supervised-Public.cer'
Copy-Item -LiteralPath $exe -Destination $signed
Copy-Item -LiteralPath $cer -Destination $outCer
[void](Assert-SupervisedFile $signed $ExpectedUnsignedExeSha256)
[void](Assert-SupervisedFile $outCer $ExpectedCertificateSha256)
if ((Get-AuthenticodeSignature -LiteralPath $signed).Status -ne 'NotSigned') { throw 'Reviewed copy must be unsigned.' }
Assert-SupervisedTrustAbsent $public.Thumbprint
$verified = $false
try {
    Add-SupervisedTrust $outCer $public.Thumbprint
    Set-AuthenticodeSignature -LiteralPath $signed -Certificate $signer -HashAlgorithm SHA256 -IncludeChain Signer | Out-Null
    Assert-SupervisedSignature $signed $public.Thumbprint $ExpectedCertificateSha256 $true
    $verified = $true
} finally {
    $cleanup = Remove-SupervisedTrust $public.Thumbprint
    if ($verified) {
        Remove-Item -LiteralPath "Cert:\CurrentUser\My\$($public.Thumbprint)" -DeleteKey -Force
        if (Test-Path -LiteralPath "Cert:\CurrentUser\My\$($public.Thumbprint)") { throw 'Owner temporary private key cleanup not confirmed.' }
    }
}
$signedHash = Get-SupervisedHash $signed
Copy-Item -LiteralPath $signed -Destination (Join-Path $out 'epro-POS-Setup.exe')
Copy-Item -LiteralPath $outCer -Destination (Join-Path $out 'epro-POS-Supervised-Public.cer')
[void](Assert-SupervisedFile (Join-Path $out 'epro-POS-Setup.exe') $signedHash)
[void](Assert-SupervisedFile (Join-Path $out 'epro-POS-Supervised-Public.cer') $ExpectedCertificateSha256)
$proof = [ordered]@{state='supervised_stable_exe_signed';domain='stable';release=$r.release;candidate_receipt_sha256=$ExpectedCandidateReceiptSha256;unsigned_exe_sha256=$ExpectedUnsignedExeSha256;signed_exe_sha256=$signedHash;certificate_der_sha256=$ExpectedCertificateSha256;certificate_thumbprint=$public.Thumbprint;certificate_subject=$public.Subject;not_after_utc=$public.NotAfter.ToUniversalTime().ToString('o');root_trust=$cleanup.root_trust;publisher_trust=$cleanup.publisher_trust;machine_root_trust=$cleanup.machine_root_trust;machine_publisher_trust=$cleanup.machine_publisher_trust;temporary_private_key_removed=$true;windows_signing_completed=$true;actual_machine_verified=$false;commercial_approved=$false;published=$false;public_publisher=$false}
$proof | ConvertTo-Json | Set-Content -LiteralPath (Join-Path $out 'SUPERVISED-SIGNING-PUBLIC.json') -Encoding UTF8
$proof | ConvertTo-Json
} finally {
    foreach ($name in @('epro-POS-Setup.exe','epro-POS-Supervised-Public.cer')) {
        $entry = Join-Path $stage $name
        if (Test-Path -LiteralPath $entry) { Remove-Item -LiteralPath $entry -Force }
    }
    if (@(Get-ChildItem -LiteralPath $stage -Force).Count -ne 0) { throw 'Unexpected signing staging entry; retained for inspection.' }
    Remove-Item -LiteralPath $stage -Force
}
