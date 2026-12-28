#Requires -Version 5.1
[CmdletBinding()]param([Parameter(Mandatory)][string]$NsisZip)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
if($env:GITHUB_ACTIONS -cne 'true'){throw 'isolated CI fixture only'}
$tools=Split-Path -Parent (Split-Path -Parent $PSScriptRoot);$deployment=Join-Path $tools 'deployment\windows'
Import-Module (Join-Path $deployment 'PosInstallerInventory.psm1') -Force
$admin=[Security.Principal.WindowsPrincipal]::new([Security.Principal.WindowsIdentity]::GetCurrent())
if(-not $admin.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)){throw 'CI administrative runner required'}
$temp=Join-Path $env:RUNNER_TEMP ('pos-owner-beta-candidate-'+[guid]::NewGuid().ToString('N'))
[void](New-Item -ItemType Directory -Path $temp)
$script:n=0;$cert=$null;$wrong=$null
function Check([bool]$Condition,[string]$Name){if(-not $Condition){throw "FAIL $Name"};$script:n++;Write-Host "PASS ${script:n}: $Name"}
function Hash([string]$Path){(Get-FileHash -LiteralPath $Path -Algorithm SHA256).Hash.ToLowerInvariant()}
function Fixture([string]$Name,[string]$Generator){
    $base=Join-Path $temp $Name;[void](New-Item -ItemType Directory -Path $base)
    $f=(& php (Join-Path $tools ('acceptance\'+$Generator)) $base)|ConvertFrom-Json
    if($LASTEXITCODE -ne 0){throw 'fixture failed'}
    $src=Join-Path $base 'distribution';[IO.File]::WriteAllText((Join-Path $src 'Install-POS.ps1'), '[IO.File]::WriteAllText($env:POS_CI_INSTALL_SENTINEL,''unexpected synthetic engine invocation'');throw ''CI synthetic engine must not run''');$manifest=Join-Path $base 'distribution.json';$i=New-PosInstallerPayloadInventory $src $manifest
    $container=Join-Path $base 'prepared'
    $a=@{DistributionRoot=$src;DistributionInventory=$manifest;ExpectedDistributionInventorySha256=$i.manifest_sha256;ExpectedRelease=$f.release;ExpectedRuntimeManifestSha256=$f.runtime_pin;ExpectedPublisherKeySha256=$f.publisher_pin;TrustRootFile=(Join-Path $base 'root.json');ExpectedRootSha256=$f.root_pin;InitialContextFile=(Join-Path $base 'context.json');ExpectedContextSha256=$f.context_pin;ManagerPackageDirectory=(Join-Path $base 'manager-delivery');OutputDirectory=$container}
    $p=& (Join-Path $deployment 'New-PosCustomerInstallerPayload.ps1') @a|ConvertFrom-Json
    [pscustomobject]@{path=$container;proof=$p;root_pin=$f.root_pin}
}
function StageNames{(@(Get-ChildItem -LiteralPath $env:ProgramFiles -Force|Where-Object {$_.Name -like 'POS-OwnerBeta-Stage-*' -or $_.Name -like '*.tmp'}|ForEach-Object Name|Sort-Object) -join '|')}
function Services{(@(Get-Service|ForEach-Object Name|Sort-Object) -join '|')}
function Descendants([int]$Parent){
    $all=@(Get-CimInstance Win32_Process);$seen=[Collections.Generic.HashSet[int]]::new();[void]$seen.Add($Parent)
    do{$changed=$false;foreach($q in $all){if($seen.Contains([int]$q.ParentProcessId) -and $seen.Add([int]$q.ProcessId)){$changed=$true}}}while($changed)
    @($all|Where-Object {$_.ProcessId -ne $Parent -and $seen.Contains([int]$_.ProcessId)})
}
$marker=Join-Path $env:RUNNER_TEMP ('pos-synthetic-install-never-'+[guid]::NewGuid().ToString('N')+'.txt')
$env:POS_CI_INSTALL_SENTINEL=$marker
$process=$null;$guiId=0
try{
    $beta=Fixture 'beta' 'pos-customer-payload-fixture.php'
    $stable=Fixture 'stable' 'pos-customer-stable-candidate-fixture.php'
    Check ($beta.proof.domain -ceq 'beta' -and $stable.proof.domain -ceq 'stable' -and -not $beta.proof.commercial_approved) 'separate synthetic Beta and Stable inputs only'
    $cert=New-SelfSignedCertificate -Type CodeSigningCert -Subject 'CN=POS Owner Beta Test Only' -CertStoreLocation 'Cert:\LocalMachine\My' -HashAlgorithm SHA256 -KeyLength 3072 -KeyExportPolicy NonExportable -NotAfter (Get-Date).AddDays(2)
    $public=Join-Path $temp 'public.cer';[IO.File]::WriteAllBytes($public,$cert.RawData)
    $buildArgs=@{PreparedContainer=$beta.path;ExpectedInventorySha256=$beta.proof.inventory_sha256;ExpectedProfileSha256=$beta.proof.profile_sha256;ExpectedBetaRootSha256=$beta.root_pin;ConfirmOwnerBetaOnly=$true;PublisherPublicDerCertificate=$public;ExpectedCertificateSha256=(Hash $public);ExpectedSignerThumbprint=$cert.Thumbprint;NsisReleaseZip=$NsisZip;OutputDirectory=(Join-Path $temp 'candidate')}
    function DenyOwner([hashtable]$settings,[string]$expected){
        $message='';try{& (Join-Path $deployment 'New-PosOwnerBetaEnvelopeCandidate.ps1') @settings | Out-Null}catch{$message=$_.Exception.Message}
        Check ($message -ceq $expected -and -not(Test-Path -LiteralPath $settings.OutputDirectory)) "owner-only guard $expected"
    }
    $bad=$buildArgs.Clone();$bad.ConfirmOwnerBetaOnly=$false
    DenyOwner $bad 'owner_beta_explicit_test_confirmation_required'
    $bad=$buildArgs.Clone();$bad.ExpectedBetaRootSha256='0'*64
    DenyOwner $bad 'owner_beta_exact_noncommercial_inputs_required'
    $bad=$buildArgs.Clone();$bad.PreparedContainer=$stable.path;$bad.ExpectedInventorySha256=$stable.proof.inventory_sha256;$bad.ExpectedProfileSha256=$stable.proof.profile_sha256;$bad.ExpectedBetaRootSha256=$stable.root_pin
    DenyOwner $bad 'owner_beta_exact_noncommercial_inputs_required'
    $bad=$buildArgs.Clone();$bad.Remove('ExpectedBetaRootSha256');$bad.Remove('ConfirmOwnerBetaOnly');$msg=''
    try{& (Join-Path $deployment 'New-PosCustomerEnvelopeCandidate.ps1') @bad|Out-Null}catch{$msg=$_.Exception.Message}
    Check ($msg -ceq 'customer_envelope_stable_inputs_required' -and -not(Test-Path -LiteralPath $bad.OutputDirectory)) 'unchanged production builder still rejects reviewed Beta payload'
    $r=& (Join-Path $deployment 'New-PosOwnerBetaEnvelopeCandidate.ps1') @buildArgs|ConvertFrom-Json
    $exe=Join-Path $buildArgs.OutputDirectory 'POS-Owner-Beta-UNSIGNED.exe'
    Check ($r.state -ceq 'unsigned_owner_beta_envelope_candidate' -and $r.owner_test_only -eq $true -and $r.domain -ceq 'beta' -and -not $r.commercial_approved -and (Get-AuthenticodeSignature -LiteralPath $exe).Status -eq 'NotSigned') 'builder still outputs only unsigned draft'
    $metadata=[Diagnostics.FileVersionInfo]::GetVersionInfo($exe)
    Check ($metadata.ProductName -ceq 'نظام نقاط البيع | POS' -and $metadata.FileDescription -ceq 'مثبت POS التجريبي للمالك فقط' -and $metadata.FileVersion -ceq $r.product_version) 'Arabic product metadata and numeric release version embedded'
    Check ((Hash (Join-Path $beta.path 'payload\pos-brand.ico')) -ceq '0defc05d61a8f26bf19493656bf33be727daa52a74184aebc979cf44367902b0' -and $r.brand_icon_sha256 -ceq '0defc05d61a8f26bf19493656bf33be727daa52a74184aebc979cf44367902b0') 'same exact shop icon in reviewed payload and executable build'
    Add-Type -AssemblyName System.Drawing
    $ico=[Drawing.Icon]::ExtractAssociatedIcon($exe);try{Check ($null -ne $ico -and $ico.Handle -ne [IntPtr]::Zero) 'EXE has an extractable icon'}finally{if($ico){$ico.Dispose()}}
    $beforeUnsigned=StageNames
    $pi=New-Object Diagnostics.ProcessStartInfo;$pi.FileName=$exe;$pi.Arguments='/S';$pi.UseShellExecute=$false
    $unsigned=[Diagnostics.Process]::Start($pi)
    try{if(-not $unsigned.WaitForExit(90000)){$unsigned.Kill();$unsigned.WaitForExit();throw 'unsigned owner pilot did not stop'};Check ($unsigned.ExitCode -eq 20 -and (StageNames) -ceq $beforeUnsigned) 'unsigned owner Beta cannot extract or launch'}finally{$unsigned.Dispose()}
    # Never sign the draft itself. The separate non-distributable synthetic
    # copy is trusted only on this disposable CI host, then destroyed.
    $copy=Join-Path $temp 'POS Owner Beta CI Cancel Only.exe';Copy-Item -LiteralPath $exe -Destination $copy
    foreach($name in @('Root','TrustedPublisher')){
        $store=[Security.Cryptography.X509Certificates.X509Store]::new($name,'LocalMachine')
        try{$store.Open('ReadWrite');$store.Add($cert)}finally{$store.Close()}
    }
    $s=Set-AuthenticodeSignature -FilePath $copy -Certificate $cert -HashAlgorithm SHA256
    Check ($s.Status -eq 'Valid' -and $s.SignerCertificate.Thumbprint -ieq $cert.Thumbprint) 'synthetic CI-only signed copy'
    $stages=StageNames;$services=Services
    $info=New-Object Diagnostics.ProcessStartInfo;$info.FileName=$copy;$info.UseShellExecute=$false
    $process=[Diagnostics.Process]::Start($info)
    $until=(Get-Date).AddSeconds(90);$gui=$null;$command=''
    do{
        if($process.HasExited){throw "synthetic wrapper exited early: $($process.ExitCode)"}
        foreach($q in Descendants $process.Id){
            if($q.Name -ieq 'powershell.exe' -and $q.CommandLine -match '\\payload\\Install-POS-GUI\.ps1"' -and $q.CommandLine -match '-PreparedInventoryPath' -and $q.CommandLine -notmatch '-LayoutProbe'){
                $p=Get-Process -Id $q.ProcessId -ErrorAction SilentlyContinue
                if($p -and $p.MainWindowHandle -ne 0 -and $p.MainWindowTitle -ceq 'معالج تثبيت نظام نقاط البيع'){$gui=$p;$guiId=$p.Id;$command=$q.CommandLine;break}
            }
        }
        if(-not $gui){Start-Sleep -Milliseconds 700}
    }while(-not $gui -and (Get-Date) -lt $until)
    Check ($null -ne $gui -and $command -match '-STA' -and $command -notmatch 'LayoutProbe|ConfirmFreshInstall|AdminPassword') 'ordinary interactive Arabic wizard opened from verified signed envelope'
    $stage=@(Get-ChildItem -LiteralPath $env:ProgramFiles -Directory -Filter 'POS-OwnerBeta-Stage-*'|Where-Object {$command.Contains($_.FullName)})
    Check ($stage.Count -eq 1 -and (Test-Path -LiteralPath (Join-Path $stage[0].FullName 'payload\customer-payload.json'))) 'exact protected staging parent of interactive wizard'
    # Cancel the exact idle wizard only, without clicking any install action.
    Check ($gui.CloseMainWindow()) 'requested normal close of initial wizard'
    if(-not $process.WaitForExit(90000)){throw 'wrapper did not return after closing idle wizard'}
    Check ($process.ExitCode -eq 0 -and (StageNames) -ceq $stages) 'normal close returns and cleans only unique staging and lock'
    Check (-not(Test-Path -LiteralPath $marker) -and (Services) -ceq $services) 'synthetic install engine never ran and no service created'
    Check ((Hash $exe) -ceq $r.unsigned_exe_sha256 -and (Get-AuthenticodeSignature -LiteralPath $exe).Status -eq 'NotSigned') 'independent candidate stays unchanged, unsigned and not published'
    Write-Host "Interactive owner-only Beta wizard cancel: $script:n checks; no install or commercial signing."
}finally{
    if($guiId){$q=Get-Process -Id $guiId -ErrorAction SilentlyContinue;if($q -and -not $q.HasExited){$q.CloseMainWindow()|Out-Null;if(-not $q.WaitForExit(10000)){$q.Kill()}}}
    if($process){if(-not $process.HasExited){foreach($q in Descendants $process.Id){Stop-Process -Id $q.ProcessId -Force -ErrorAction SilentlyContinue};$process.Kill()};$process.Dispose()}
    if($cert){foreach($name in @('Root','TrustedPublisher','My')){$path="Cert:\LocalMachine\$name\$($cert.Thumbprint)";if(Test-Path -LiteralPath $path){Remove-Item -LiteralPath $path -Force}}}
    Remove-Item Env:\POS_CI_INSTALL_SENTINEL -ErrorAction SilentlyContinue
    if(Test-Path -LiteralPath $marker){Remove-Item -LiteralPath $marker -Force}
    Remove-Item -LiteralPath $temp -Recurse -Force
}
