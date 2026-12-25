#Requires -Version 5.1
Set-StrictMode -Version Latest
$ErrorActionPreference='Stop'
# Visual Studio 2026 / MSVC v14.50 or later is needed by the selected VS18 Apache build.
$script:MinimumVs18=[version]'14.50.0.0'
function ConvertTo-PosVcVersion([string]$Text){
    if($Text -notmatch '^v?(\d+)\.(\d+)\.(\d+)(?:\.(\d+))?$'){throw 'Invalid Microsoft VC++ version.'}
    $last=if($Matches[4]){$Matches[4]}else{'0'}
    [version]::new([int]$Matches[1],[int]$Matches[2],[int]$Matches[3],[int]$last)
}
function Get-PosVcSignedInstaller([string]$Path){
    $file=Get-Item -LiteralPath $Path -Force
    if($file.PSIsContainer -or ($file.Attributes -band [IO.FileAttributes]::ReparsePoint) -or $file.Length -lt 1MB -or $file.Length -gt 100MB){throw 'Invalid Microsoft prerequisite file.'}
    $sig=Get-AuthenticodeSignature -LiteralPath $file.FullName
    if($sig.Status -ne 'Valid' -or -not $sig.SignerCertificate -or $sig.SignerCertificate.Subject -notmatch '(?i)(?:^|,\s*)O=Microsoft Corporation(?:,|$)' -or $sig.SignerCertificate.Subject -notmatch '(?i)(?:^|,\s*)CN=Microsoft Corporation(?:,|$)'){throw 'Microsoft Authenticode signature could not be verified. Do not execute this prerequisite.'}
    $v=$file.VersionInfo
    $version=[version]::new($v.FileMajorPart,$v.FileMinorPart,$v.FileBuildPart,$v.FilePrivatePart)
    $description=$v.ProductName+' '+$v.FileDescription+' '+$v.OriginalFilename
    if($version -lt $script:MinimumVs18 -or $version.Major -ne 14 -or $description -notmatch '(?i)Visual C\+\+.*Redistributable' -or $description -notmatch '(?i)x64'){throw 'Not a supported Microsoft Visual C++ v14 x64 installer.'}
    [pscustomobject]@{version=$version.ToString();sha256=(Get-FileHash -LiteralPath $file.FullName -Algorithm SHA256).Hash.ToLowerInvariant();signer=$sig.SignerCertificate.Subject;thumbprint=$sig.SignerCertificate.Thumbprint}
}
function Get-PosVcInstalledVersion {
    $best=$null
    foreach($view in @([Microsoft.Win32.RegistryView]::Registry64,[Microsoft.Win32.RegistryView]::Registry32)){
        $h=[Microsoft.Win32.RegistryKey]::OpenBaseKey([Microsoft.Win32.RegistryHive]::LocalMachine,$view)
        try{
            $key=$h.OpenSubKey('SOFTWARE\Microsoft\VisualStudio\14.0\VC\Runtimes\x64')
            if($key){try{if([int]$key.GetValue('Installed',0) -eq 1){try{$v=ConvertTo-PosVcVersion ([string]$key.GetValue('Version',''));if($v.Major -eq 14 -and ($null -eq $best -or $v -gt $best)){$best=$v}}catch{}}}finally{$key.Dispose()}}
        }finally{$h.Dispose()}
    }
    $best
}
function Test-PosVcDlls([version]$Required){
    # PowerShell process must be x64 so System32 refers to the native DLLs.
    foreach($name in @('vcruntime140.dll','vcruntime140_1.dll','msvcp140.dll')){
        $path=Join-Path $env:SystemRoot ('System32\'+$name)
        if(-not(Test-Path -LiteralPath $path -PathType Leaf)){return $false}
        $v=(Get-Item -LiteralPath $path).VersionInfo
        if([version]::new($v.FileMajorPart,$v.FileMinorPart,$v.FileBuildPart,$v.FilePrivatePart) -lt $Required){return $false}
    }
    $true
}
function Get-PosVcAction([AllowNull()][version]$Installed,[version]$Required,[bool]$DllsReady){
    if($Required.Major -ne 14 -or $Required -lt $script:MinimumVs18){throw 'Unsupported VC++ requirement.'}
    if($null -eq $Installed -or $Installed -lt $Required){return 'install'}
    if($DllsReady){return 'skip'}
    if($Installed -eq $Required){return 'repair'}
    # Never run an older installer to repair a newer installation.
    'newer_repair_required'
}
function Get-PosVcTrustedPrerequisite([string]$Bundle,[string]$ExpectedManifestHash,[switch]$RuntimeCandidate){
    $root=(Resolve-Path -LiteralPath $Bundle).ProviderPath
    $manifestName=if($RuntimeCandidate){'.runtime-manifest.json'}else{'runtime-manifest.json'}
    foreach($path in @($root,(Join-Path $root 'prerequisites'),(Join-Path $root $manifestName),(Join-Path $root 'prerequisites\vc-redist.json'),(Join-Path $root 'prerequisites\vc_redist.x64.exe'))){
        if(-not(Test-Path -LiteralPath $path) -or ((Get-Item -LiteralPath $path -Force).Attributes -band [IO.FileAttributes]::ReparsePoint)){throw 'Trusted offline VC++ prerequisite missing or unsafe. Rebuild the offline bundle.'}
    }
    $manifestFile=Join-Path $root $manifestName;if((Get-Item -LiteralPath $manifestFile).Length -gt 20MB){throw 'Runtime manifest oversized.'}
    $raw=[IO.File]::ReadAllBytes($manifestFile)
    $hash=[Security.Cryptography.SHA256]::Create();try{$digest=([BitConverter]::ToString($hash.ComputeHash($raw))).Replace('-','')}finally{$hash.Dispose()}
    if($digest -ine $ExpectedManifestHash){throw 'Runtime manifest fingerprint differs; prerequisite refused.'}
    $manifest=[Text.Encoding]::UTF8.GetString($raw)|ConvertFrom-Json
    if($manifest.format -ne 1){throw 'Invalid runtime manifest.'}
    $expected=@{}
    foreach($name in @('vc-redist.json','vc_redist.x64.exe')){
        $entry=@($manifest.files|Where-Object {$_.path -ceq ('prerequisites/'+$name)})
        if($entry.Count -ne 1 -or $entry[0].sha256 -cnotmatch '^[a-f0-9]{64}$'){throw 'Missing or duplicate trusted prerequisite entry.'}
        $path=Join-Path $root ('prerequisites\'+$name)
        if((Get-Item -LiteralPath $path).Length -ne [long]$entry[0].bytes -or (Get-FileHash -LiteralPath $path).Hash -ine $entry[0].sha256){throw 'Microsoft prerequisite digest differs.'}
        $expected[$name]=$entry[0]
    }
    $metaFile=Join-Path $root 'prerequisites\vc-redist.json'
    if((Get-Item -LiteralPath $metaFile).Length -gt 16KB){throw 'Prerequisite metadata oversized.'}
    $meta=[IO.File]::ReadAllText($metaFile)|ConvertFrom-Json
    $required=ConvertTo-PosVcVersion $meta.version
    if($meta.format -ne 1 -or $meta.architecture -cne 'x64' -or $required.Major -ne 14 -or $required -lt $script:MinimumVs18 -or $meta.sha256 -ine $expected['vc_redist.x64.exe'].sha256 -or $meta.thumbprint -notmatch '^[a-fA-F0-9]{40}$'){throw 'Invalid Microsoft prerequisite metadata.'}
    if($RuntimeCandidate -and ($manifest.kind -cne 'runtime' -or (@($manifest.components.PSObject.Properties.Name) -join ',') -cne 'vc' -or $manifest.components.vc.to -cne $required.ToString() -or $manifest.components.vc.vendor_sha256 -cne $meta.sha256)){throw 'Signed runtime VC component metadata differs from publisher prerequisite.'}
    [pscustomobject]@{source=(Join-Path $root 'prerequisites\vc_redist.x64.exe');required=$required;sha256=$meta.sha256;thumbprint=$meta.thumbprint}
}
function Ensure-PosVcRuntime([string]$Bundle,[string]$ExpectedManifestHash,[string]$PrivateParent){
    if(-not [Environment]::Is64BitOperatingSystem -or -not [Environment]::Is64BitProcess){throw 'Use 64-bit Windows PowerShell.'}
    $prereq=Get-PosVcTrustedPrerequisite $Bundle $ExpectedManifestHash
    $installed=Get-PosVcInstalledVersion
    $action=Get-PosVcAction $installed $prereq.required (Test-PosVcDlls $prereq.required)
    if($action -eq 'skip'){return [pscustomobject]@{state='already_compatible';installed=$installed.ToString();required=$prereq.required.ToString()}}
    if($action -eq 'newer_repair_required'){throw 'A newer VC++ runtime is registered but required DLLs are missing/older. Repair the newer Microsoft runtime; POS will not downgrade it.'}
    $stage=Join-Path $PrivateParent ('POS-prerequisite-'+[Guid]::NewGuid().ToString('N'));[void](New-Item -ItemType Directory -Path $stage)
    $success=$false
    try{
        # Stage verified executable in new administrator/SYSTEM-only directory to avoid TOCTOU.
        & "$env:SystemRoot\System32\icacls.exe" $stage '/inheritance:r' '/grant:r' '*S-1-5-18:(OI)(CI)(F)' '*S-1-5-32-544:(OI)(CI)(F)'|Out-Null
        if($LASTEXITCODE -ne 0){throw 'Could not protect prerequisite staging.'}
        $exe=Join-Path $stage 'vc_redist.x64.exe';Copy-Item -LiteralPath $prereq.source -Destination $exe
        $sig=Get-PosVcSignedInstaller $exe
        if($sig.sha256 -ine $prereq.sha256 -or $sig.thumbprint -ine $prereq.thumbprint -or (ConvertTo-PosVcVersion $sig.version) -ne $prereq.required){throw 'Prerequisite signature, version or digest differs from reviewed payload.'}
        $log=Join-Path $stage 'vc-redist.log'
        $process=Start-Process -FilePath $exe -ArgumentList @("/$action",'/quiet','/norestart','/log',('"'+$log+'"')) -Wait -PassThru
        if($process.ExitCode -in @(3010,1641)){throw "Microsoft VC++ requires a Windows restart (exit $($process.ExitCode)). Restart manually, then rerun the same POS installer. No store services were created. Private log: $stage"}
        $after=Get-PosVcInstalledVersion
        if($process.ExitCode -notin @(0,1638) -or $null -eq $after -or $after -lt $prereq.required -or -not(Test-PosVcDlls $prereq.required)){throw "Microsoft VC++ prerequisite failed or is not usable (exit $($process.ExitCode)). POS installation has not started. Private log: $stage"}
        $success=$true
        [pscustomobject]@{state=if($action -eq 'repair'){'repaired'}else{'installed_or_upgraded'};installed=$after.ToString();required=$prereq.required.ToString()}
    }finally{if($success -and (Test-Path -LiteralPath $stage)){Remove-Item -LiteralPath $stage -Recurse -Force}}
}
# Used only by the protected runtime adapter after signed package verification
# and durable installer intent. The merchant never has to reinstall POS.
function Invoke-PosVcVerifiedUpgrade([object]$Prerequisite,[string]$PrivateWork){
    if(-not [Environment]::Is64BitOperatingSystem -or -not [Environment]::Is64BitProcess){throw 'Use 64-bit Windows PowerShell.'}
    $installed=Get-PosVcInstalledVersion
    $action=Get-PosVcAction $installed $Prerequisite.required (Test-PosVcDlls $Prerequisite.required)
    if($action -eq 'skip'){return [pscustomobject]@{state='already_compatible';exit_code=0;installed=$installed.ToString();required=$Prerequisite.required.ToString()}}
    if($action -eq 'newer_repair_required'){throw 'A newer Microsoft VC version needs repair; POS will never downgrade it.'}
    $stage=Join-Path $PrivateWork ('vc-execution-'+[guid]::NewGuid().ToString('N'))
    [void][IO.Directory]::CreateDirectory($stage)
    & "$env:SystemRoot\System32\icacls.exe" $stage '/inheritance:r' '/grant:r' '*S-1-5-18:(OI)(CI)(F)' '*S-1-5-32-544:(OI)(CI)(F)'|Out-Null
    if($LASTEXITCODE -ne 0){throw 'Could not protect VC prerequisite execution.'}
    $exe=Join-Path $stage 'vc_redist.x64.exe';[IO.File]::Copy($Prerequisite.source,$exe,$false)
    $sig=Get-PosVcSignedInstaller $exe
    if($sig.sha256 -ine $Prerequisite.sha256 -or $sig.thumbprint -ine $Prerequisite.thumbprint -or (ConvertTo-PosVcVersion $sig.version) -ne $Prerequisite.required){throw 'VC candidate publisher signature, version or digest differs.'}
    # Re-sample after copying, just before execution. A Windows servicing
    # update may have made the prerequisite unnecessary while staging.
    $installed=Get-PosVcInstalledVersion
    $action=Get-PosVcAction $installed $Prerequisite.required (Test-PosVcDlls $Prerequisite.required)
    if($action -eq 'skip'){return [pscustomobject]@{state='already_compatible';exit_code=0;installed=$installed.ToString();required=$Prerequisite.required.ToString()}}
    if($action -eq 'newer_repair_required'){throw 'Newer VC runtime requires repair; older installer not executed.'}
    $log=Join-Path $stage 'vc-redist.log'
    $process=Start-Process -FilePath $exe -ArgumentList @("/$action",'/quiet','/norestart','/log',('"'+$log+'"')) -Wait -PassThru
    if($process.ExitCode -in @(3010,1641)){return [pscustomobject]@{state='restart_required';exit_code=$process.ExitCode;required=$Prerequisite.required.ToString()}}
    $after=Get-PosVcInstalledVersion
    if($process.ExitCode -notin @(0,1638) -or $null -eq $after -or $after -lt $Prerequisite.required -or -not(Test-PosVcDlls $Prerequisite.required)){throw "VC prerequisite update failed or is not usable (exit $($process.ExitCode)); private execution log retained."}
    [pscustomobject]@{state='installed_or_upgraded';exit_code=$process.ExitCode;installed=$after.ToString();required=$Prerequisite.required.ToString()}
}
Export-ModuleMember -Function ConvertTo-PosVcVersion,Get-PosVcSignedInstaller,Get-PosVcInstalledVersion,Test-PosVcDlls,Get-PosVcAction,Get-PosVcTrustedPrerequisite,Ensure-PosVcRuntime,Invoke-PosVcVerifiedUpgrade
