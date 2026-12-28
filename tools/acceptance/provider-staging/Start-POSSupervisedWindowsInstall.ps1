#Requires -Version 5.1
#Requires -RunAsAdministrator
[CmdletBinding()]
param(
    [Parameter(Mandatory)][string]$SignedExe,
    [Parameter(Mandatory)][string]$ExpectedSignedExeSha256,
    [Parameter(Mandatory)][string]$PublicDerCertificate,
    [Parameter(Mandatory)][string]$ExpectedCertificateSha256,
    [Parameter(Mandatory)][string]$ExpectedThumbprint
)
. (Join-Path $PSScriptRoot 'PosSupervisedWindowsCommon.ps1')
$sid = Assert-SupervisedAccount
$path = Assert-SupervisedFile $SignedExe $ExpectedSignedExeSha256
$cerPath = Assert-SupervisedFile $PublicDerCertificate $ExpectedCertificateSha256
$cert = Get-SupervisedPublicCert $cerPath $ExpectedCertificateSha256 $ExpectedThumbprint
$thumb = $cert.Thumbprint
Assert-SupervisedTrustAbsent $thumb
# Copy into a unique protected Program Files directory; neither the original
# Downloads path nor a writable ancestor is used to start an elevated process.
$stage = New-SupervisedDirectory (Join-Path ([Environment]::GetFolderPath('ProgramFiles')) ('POS-Supervised-Verify-'+[guid]::NewGuid().ToString('N'))) $sid
try {
    Copy-Item -LiteralPath $path -Destination (Join-Path $stage 'epro-POS-Setup.exe')
    Copy-Item -LiteralPath $cerPath -Destination (Join-Path $stage 'epro-POS-Supervised-Public.cer')
    $path = Assert-SupervisedFile (Join-Path $stage 'epro-POS-Setup.exe') $ExpectedSignedExeSha256
    $cerPath = Assert-SupervisedFile (Join-Path $stage 'epro-POS-Supervised-Public.cer') $ExpectedCertificateSha256
# Prevent modification or replacement of the approved EXE and CER while trust is active.
$exeLock = [IO.File]::Open($path,[IO.FileMode]::Open,[IO.FileAccess]::Read,[IO.FileShare]::Read)
try {
    $cerLock = [IO.File]::Open($cerPath,[IO.FileMode]::Open,[IO.FileAccess]::Read,[IO.FileShare]::Read)
    try {
        [void](Assert-SupervisedFile $path $ExpectedSignedExeSha256)
        [void](Assert-SupervisedFile $cerPath $ExpectedCertificateSha256)
        Assert-SupervisedSignature $path $thumb $ExpectedCertificateSha256 $false
        Write-Host "Approved exact EXE SHA256: $ExpectedSignedExeSha256"
        Write-Host "Temporary certificate: $($cert.Subject) / $thumb"
        Write-Host 'This is NOT a publicly verified Windows publisher. Trust is temporary for this signed-in authorized administrator only. It will be removed after the ordinary installer wizard exits. Do not close this PowerShell window or sign out.'
        if ((Read-Host 'Authorized device owner: type INSTALL-SUPERVISED to grant this temporary trust and open the installer') -cne 'INSTALL-SUPERVISED') { throw 'Not approved.' }
        if ((Assert-SupervisedAccount) -cne $sid) { throw 'Windows account changed.' }
        Assert-SupervisedTrustAbsent $thumb
        try {
            Add-SupervisedTrust $cerPath $thumb
            Assert-SupervisedSignature $path $thumb $ExpectedCertificateSha256 $true
            $proc = Start-Process -FilePath $path -Wait -PassThru
            $status = $proc.ExitCode
        } finally {
            $cleanup = Remove-SupervisedTrust $thumb
        }
        [ordered]@{state='supervised_stable_wizard_exited';wizard_exit_code=$status;signed_exe_sha256=$ExpectedSignedExeSha256;certificate_der_sha256=$ExpectedCertificateSha256;certificate_thumbprint=$thumb;root_trust=$cleanup.root_trust;publisher_trust=$cleanup.publisher_trust;machine_root_trust=$cleanup.machine_root_trust;machine_publisher_trust=$cleanup.machine_publisher_trust;actual_install_verified=$false;commercial_approved=$false;public_publisher=$false}|ConvertTo-Json
        if ($status -ne 0) { throw 'Installer reported failure; trust cleanup completed. Inspect the installer outcome before retrying.' }
    } finally { $cerLock.Dispose() }
} finally { $exeLock.Dispose() }
} finally {
    foreach ($name in @('epro-POS-Setup.exe','epro-POS-Supervised-Public.cer')) {
        $entry = Join-Path $stage $name
        if (Test-Path -LiteralPath $entry) { Remove-Item -LiteralPath $entry -Force }
    }
    if (@(Get-ChildItem -LiteralPath $stage -Force).Count -ne 0) { throw 'Unexpected supervised staging entry; retained for inspection.' }
    Remove-Item -LiteralPath $stage -Force
}
