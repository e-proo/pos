#Requires -Version 5.1
<# Assemble a standalone Windows distribution. Requires an independently trusted runtime manifest
and publisher public-key fingerprint, plus an already signed application package. No private key is copied. #>
[CmdletBinding()]param(
    [Parameter(Mandatory)][string]$RuntimeBundle,
    [Parameter(Mandatory)][ValidatePattern('^[a-fA-F0-9]{64}$')][string]$RuntimeManifestSha256,
    [Parameter(Mandatory)][string]$PackageDirectory,
    [Parameter(Mandatory)][string]$PublisherPublicKey,
    [Parameter(Mandatory)][ValidatePattern('^[a-fA-F0-9]{64}$')][string]$PublisherKeySha256,
    [Parameter(Mandatory)][string]$OutputDirectory,
    [switch]$LabOnly
)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
Import-Module (Join-Path $PSScriptRoot 'PosNative.psm1')
Import-Module (Join-Path $PSScriptRoot 'PosVcRuntime.psm1')
[void](Get-PosVcTrustedPrerequisite $RuntimeBundle $RuntimeManifestSha256)
[void](Get-PosVcSignedInstaller (Join-Path $RuntimeBundle 'prerequisites\vc_redist.x64.exe'))
$root=[IO.Path]::GetFullPath($OutputDirectory);$parent=Split-Path -Parent $root
if((Test-Path -LiteralPath $root) -or -not(Test-Path -LiteralPath $parent -PathType Container)){throw 'New distribution directory inside an existing parent is required.'}
if((Get-FileHash -LiteralPath $PublisherPublicKey).Hash -ine $PublisherKeySha256){throw 'Trusted publisher key fingerprint mismatch.'}
$php=(Get-Command php -ErrorAction Stop).Source;$deployment=Split-Path -Parent $PSScriptRoot;$verify=Join-Path $deployment 'pos-release.php'
$pkg=(Resolve-Path -LiteralPath $PackageDirectory).ProviderPath
$release=(Invoke-PosNative -Exe $php -Arguments @($verify,'verify',(Join-Path $pkg 'release.zip'),(Join-Path $pkg 'manifest.json'),(Join-Path $pkg 'manifest.sig'),$PublisherPublicKey)).Output|ConvertFrom-Json
if(($release.id -match '(?i)(?:^|-)lab(?:-|$)') -ne [bool]$LabOnly){throw 'Lab-only release and distribution label must match.'}
$stage=Join-Path $parent ('.pos-distribution-'+[Guid]::NewGuid().ToString('N'));[void](New-Item -ItemType Directory -Path $stage)
try{
    [void](Copy-PosVerifiedRuntime -Bundle $RuntimeBundle -Destination (Join-Path $stage 'runtime') -ExpectedManifestHash $RuntimeManifestSha256)
    Copy-Item -LiteralPath (Join-Path $RuntimeBundle 'runtime-manifest.json') -Destination (Join-Path $stage 'runtime\runtime-manifest.json')
    if((Get-FileHash -LiteralPath (Join-Path $stage 'runtime\runtime-manifest.json')).Hash -ine $RuntimeManifestSha256){throw 'Runtime manifest copy changed.'}
    $application=Join-Path $stage 'application';[void](New-Item -ItemType Directory -Path $application)
    foreach($file in @('release.zip','manifest.json','manifest.sig')){Copy-Item -LiteralPath (Join-Path $pkg $file) -Destination (Join-Path $application $file)}
    $key=Join-Path $stage 'publisher-public.pem';Copy-Item -LiteralPath $PublisherPublicKey -Destination $key
    if((Get-FileHash -LiteralPath $key).Hash -ine $PublisherKeySha256){throw 'Copied publisher key mismatch.'}
    $copy=(Invoke-PosNative -Exe $php -Arguments @($verify,'verify',(Join-Path $application 'release.zip'),(Join-Path $application 'manifest.json'),(Join-Path $application 'manifest.sig'),$key)).Output|ConvertFrom-Json
    if($copy.id -cne $release.id -or $copy.sequence -ne $release.sequence){throw 'Copied signed release differs.'}
    $dest=Join-Path $stage 'deployment';[void](New-Item -ItemType Directory -Path (Join-Path $dest 'windows') -Force)
    foreach($file in @('PosRelease.php','pos-release.php','PosDatabaseSnapshot.php','pos-backup.php','PosDatabaseLogicalFingerprint.php','pos-db-fingerprint.php','PosMariaRuntimeConfiguration.php','pos-maria-runtime-config.php','PosUpdateJournal.php','PosWindowsConfig.php','pos-windows-config.php','PosLanCertificate.php','pos-lan-cert.php','PosWindowsLanConfig.php','pos-lan-config.php','pos-lan-probe.php','PosFullBackup.php','pos-full-backup.php','PosCandidateDatabase.php','pos-candidate.php','pos-update-journal.php','PosUpdateTrust.php','PosUpdateTrustStore.php','PosApplicationPackage.php','PosApplicationPlan.php','pos-application-plan.php','pos-application-package.php','PosManagerRelease.php','PosManagerControl.php','pos-manager.php','PosRuntimePackage.php','PosRuntimePlan.php','pos-runtime-package.php','PosRuntimeControl.php','pos-runtime-control.php','PosVcRuntimeControl.php','pos-vc-runtime-control.php')){Copy-Item -LiteralPath (Join-Path $deployment $file) -Destination (Join-Path $dest $file)}
    foreach($file in @('PosVcRuntime.psm1','Install-PosWindows.ps1','Get-PosWindowsStatus.ps1','Invoke-PosRelease.ps1','Test-PosWindows.ps1','PosNative.psm1','PosRuntimeNative.psm1','PosMariaRuntimeNative.psm1','Prepare-PosLanCertificate.ps1','Enable-PosLanHttps.ps1','Disable-PosLanHttps.ps1','PosLanNative.psm1','PosMaintenanceNative.psm1','Invoke-PosFullBackup.ps1','Register-PosBackupSchedule.ps1','Update-PosWindows.ps1','Update-PosApplication.ps1','Invoke-PosMaintenance.ps1','Initialize-PosMaintenance.ps1','PosLanUpdateNative.psm1','Export-PosRecoveryKey.ps1','Remove-PosLab.ps1','pos-brand.ico')){Copy-Item -LiteralPath (Join-Path $PSScriptRoot $file) -Destination (Join-Path $dest ('windows\'+$file))}
    foreach($file in @('Install-POS.ps1','Install-POS-GUI.ps1','Install-POS-GUI.cmd','PosInstallerWizard.psm1')){Copy-Item -LiteralPath (Join-Path $PSScriptRoot ('distribution\'+$file)) -Destination (Join-Path $stage $file)}
    Copy-Item -LiteralPath (Join-Path $PSScriptRoot 'distribution\README-ar.md') -Destination (Join-Path $stage 'README-ar.md')
    $meta=@{format=1;lab_only=[bool]$LabOnly;release=$release.id;sequence=$release.sequence;runtime_manifest_sha256=$RuntimeManifestSha256.ToLowerInvariant();publisher_key_sha256=$PublisherKeySha256.ToLowerInvariant()}
    [IO.File]::WriteAllText((Join-Path $stage 'delivery.json'),($meta|ConvertTo-Json -Depth 3),[Text.UTF8Encoding]::new($false))
    Move-Item -LiteralPath $stage -Destination $root
    $meta|ConvertTo-Json -Depth 3
}finally{if(Test-Path -LiteralPath $stage){Remove-Item -LiteralPath $stage -Recurse -Force}}
