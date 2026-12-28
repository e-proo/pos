Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
$SupervisedSubject = 'CN=epro POS Supervised Installation Only'
function Get-SupervisedHash([string]$Path) {
    (Get-FileHash -LiteralPath $Path -Algorithm SHA256).Hash.ToUpperInvariant()
}
function Assert-SupervisedFile([string]$Path,[string]$Hash) {
    if ($Hash -notmatch '^[0-9a-fA-F]{64}$') { throw 'Expected SHA256 is invalid.' }
    $item = Get-Item -LiteralPath $Path -Force
    if ($item -isnot [IO.FileInfo] -or ($item.Attributes -band [IO.FileAttributes]::ReparsePoint)) { throw 'Expected regular file.' }
    if ((Get-SupervisedHash $item.FullName) -cne $Hash.ToUpperInvariant()) { throw 'Expected file SHA256 mismatch.' }
    $p = $item.Directory
    while ($p) {
        if ($p.Attributes -band [IO.FileAttributes]::ReparsePoint) { throw 'Linked file ancestor.' }
        $p = $p.Parent
    }
    $item.FullName
}
function Assert-SupervisedAccount {
    $id = [Security.Principal.WindowsIdentity]::GetCurrent()
    $principal = New-Object Security.Principal.WindowsPrincipal($id)
    if (-not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) { throw 'Open elevated Windows PowerShell under the same signed-in administrator account.' }
    $sid = $id.User.Value
    $sessionId = [Diagnostics.Process]::GetCurrentProcess().SessionId
    if ($sessionId -eq 0) { throw 'Interactive desktop required.' }
    $shells = @(Get-CimInstance Win32_Process -Filter "Name='explorer.exe' AND SessionId=$sessionId")
    if ($shells.Count -eq 0) { throw 'Cannot establish the interactive desktop owner.' }
    foreach ($shell in $shells) {
        $owner = Invoke-CimMethod -InputObject $shell -MethodName GetOwnerSid
        if ($owner.ReturnValue -ne 0 -or $owner.Sid -cne $sid) { throw 'Alternate administrator credentials are not accepted; sign in to the authorized administrator desktop.' }
    }
    $sid
}
function Assert-SupervisedCert($Cert,[string]$ExpectedThumbprint) {
    if ($ExpectedThumbprint -notmatch '^[0-9a-fA-F]{40}$' -or $Cert.Thumbprint -cne $ExpectedThumbprint.ToUpperInvariant() -or $Cert.Subject -cne $SupervisedSubject -or $Cert.Issuer -cne $SupervisedSubject) { throw 'Temporary certificate identity mismatch.' }
    if ($Cert.NotBefore.ToUniversalTime() -gt [DateTime]::UtcNow -or $Cert.NotAfter.ToUniversalTime() -le [DateTime]::UtcNow -or ($Cert.NotAfter - $Cert.NotBefore).TotalHours -gt 49) { throw 'Temporary certificate validity mismatch.' }
    $eku = @($Cert.Extensions | Where-Object {$_.Oid.Value -eq '2.5.29.37'})
    if ($eku.Count -ne 1 -or $eku[0] -isnot [Security.Cryptography.X509Certificates.X509EnhancedKeyUsageExtension]) { throw 'Missing code signing EKU.' }
    $purposes = @($eku[0].EnhancedKeyUsages | ForEach-Object {$_.Value})
    if ($purposes.Count -ne 1 -or $purposes[0] -cne '1.3.6.1.5.5.7.3.3') { throw 'Certificate must be code-signing-only.' }
    $basic = @($Cert.Extensions | Where-Object {$_.Oid.Value -eq '2.5.29.19'})
    if ($basic.Count -ne 1 -or $basic[0] -isnot [Security.Cryptography.X509Certificates.X509BasicConstraintsExtension] -or $basic[0].CertificateAuthority) { throw 'Temporary signer must not be a CA.' }
}
function Get-SupervisedTrust([string]$Thumbprint) {
    [ordered]@{root_trust=(Test-Path -LiteralPath "Cert:\CurrentUser\Root\$Thumbprint");publisher_trust=(Test-Path -LiteralPath "Cert:\CurrentUser\TrustedPublisher\$Thumbprint");machine_root_trust=(Test-Path -LiteralPath "Cert:\LocalMachine\Root\$Thumbprint");machine_publisher_trust=(Test-Path -LiteralPath "Cert:\LocalMachine\TrustedPublisher\$Thumbprint")}
}
function Assert-SupervisedTrustAbsent([string]$Thumbprint) {
    $state = Get-SupervisedTrust $Thumbprint
    if ($state.Values -contains $true) { throw 'Certificate trust already exists; no trust was changed.' }
}
function Add-SupervisedTrust([string]$CerPath,[string]$Thumbprint) {
    foreach ($name in @('Root','TrustedPublisher')) {
        Import-Certificate -FilePath $CerPath -CertStoreLocation "Cert:\CurrentUser\$name" | Out-Null
        if (-not (Test-Path -LiteralPath "Cert:\CurrentUser\$name\$Thumbprint")) { throw 'Temporary trust could not be confirmed.' }
    }
}
function Remove-SupervisedTrust([string]$Thumbprint) {
    foreach ($name in @('TrustedPublisher','Root')) {
        $path = "Cert:\CurrentUser\$name\$Thumbprint"
        if (Test-Path -LiteralPath $path) {
            try { Remove-Item -LiteralPath $path -Force -ErrorAction Stop } catch { Write-Warning "Cleanup failed for $name. Remove exactly $Thumbprint under CurrentUser before leaving this device." }
        }
    }
    $state = Get-SupervisedTrust $Thumbprint
    if ($state.Values -contains $true) { throw 'Temporary trust cleanup not confirmed.' }
    $state
}
function Assert-SupervisedSignature([string]$Path,[string]$Thumbprint,[string]$CerHash,[bool]$RequireTrusted) {
    $signature = Get-AuthenticodeSignature -LiteralPath $Path
    if ($null -eq $signature.SignerCertificate -or $signature.SignerCertificate.Thumbprint -cne $Thumbprint.ToUpperInvariant()) { throw 'Authenticode signer mismatch.' }
    $sha = [Security.Cryptography.SHA256]::Create()
    try { $actual = [BitConverter]::ToString($sha.ComputeHash($signature.SignerCertificate.RawData)).Replace('-','') } finally {$sha.Dispose()}
    if ($actual -cne $CerHash.ToUpperInvariant()) { throw 'Embedded certificate SHA256 mismatch.' }
    if ($signature.Status -eq 'HashMismatch' -or ($RequireTrusted -and $signature.Status -ne 'Valid')) { throw 'EXE signature validation failed.' }
}

function New-SupervisedDirectory([string]$Path,[string]$Sid) {
    $full = [IO.Path]::GetFullPath($Path)
    if (Test-Path -LiteralPath $full) { throw 'Output directory must be new.' }
    $parent = Get-Item -LiteralPath (Split-Path -Parent $full) -Force
    $p = $parent
    while ($p) {
        if ($p -isnot [IO.DirectoryInfo] -or ($p.Attributes -band [IO.FileAttributes]::ReparsePoint)) { throw 'Unsafe output ancestor.' }
        $p = $p.Parent
    }
    $drive = [IO.DriveInfo]::new([IO.Path]::GetPathRoot($full))
    if ($drive.DriveType -ne [IO.DriveType]::Fixed -or $drive.DriveFormat -ine 'NTFS') { throw 'A fixed local NTFS directory is required.' }
    [void](New-Item -ItemType Directory -Path $full)
    $acl = New-Object Security.AccessControl.DirectorySecurity
    $acl.SetSecurityDescriptorSddlForm("O:BAG:BAD:P(A;OICI;FA;;;SY)(A;OICI;FA;;;BA)(A;OICI;GRGX;;;$Sid)")
    Set-Acl -LiteralPath $full -AclObject $acl
    $full
}
function Get-SupervisedPublicCert([string]$Path,[string]$Hash,[string]$Thumbprint) {
    [void](Assert-SupervisedFile $Path $Hash)
    $raw = [IO.File]::ReadAllBytes($Path)
    if ([Security.Cryptography.X509Certificates.X509Certificate2]::GetCertContentType($raw) -ne [Security.Cryptography.X509Certificates.X509ContentType]::Cert) { throw 'Only a public DER certificate is accepted.' }
    $cert = [Security.Cryptography.X509Certificates.X509Certificate2]::new($raw)
    if ($cert.HasPrivateKey -or [Convert]::ToBase64String($cert.RawData) -cne [Convert]::ToBase64String($raw)) { $cert.Dispose(); throw 'Only exact public DER is accepted.' }
    Assert-SupervisedCert $cert $Thumbprint
    $cert
}
