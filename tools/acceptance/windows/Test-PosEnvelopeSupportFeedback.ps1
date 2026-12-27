#Requires -Version 5.1
[CmdletBinding()]param([Parameter(Mandatory)][string]$NsisZip)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
if($env:GITHUB_ACTIONS -cne 'true'){throw 'isolated CI fixture only'}
$tools=Split-Path -Parent (Split-Path -Parent $PSScriptRoot);$deployment=Join-Path $tools 'deployment\windows'
Import-Module (Join-Path $deployment 'PosInstallerInventory.psm1') -Force
$admin=[Security.Principal.WindowsPrincipal]::new([Security.Principal.WindowsIdentity]::GetCurrent())
if(-not $admin.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)){throw 'CI administrative runner required'}
$temp=Join-Path $env:RUNNER_TEMP ('pos-customer-candidate-'+[guid]::NewGuid().ToString('N'))
[void](New-Item -ItemType Directory -Path $temp)
$script:n=0;$cert=$null;$wrong=$null
function Check([bool]$Condition,[string]$Name){if(-not $Condition){throw "FAIL $Name"};$script:n++;Write-Host "PASS ${script:n}: $Name"}
function Hash([string]$Path){(Get-FileHash -LiteralPath $Path -Algorithm SHA256).Hash.ToLowerInvariant()}
function Fixture([string]$Name,[string]$Generator){
    $base=Join-Path $temp $Name;[void](New-Item -ItemType Directory -Path $base)
    $f=(& php (Join-Path $tools ('acceptance\'+$Generator)) $base)|ConvertFrom-Json
    if($LASTEXITCODE -ne 0){throw 'fixture failed'}
    $src=Join-Path $base 'distribution';$manifest=Join-Path $base 'distribution.json';$i=New-PosInstallerPayloadInventory $src $manifest
    $container=Join-Path $base 'prepared'
    $a=@{DistributionRoot=$src;DistributionInventory=$manifest;ExpectedDistributionInventorySha256=$i.manifest_sha256;ExpectedRelease=$f.release;ExpectedRuntimeManifestSha256=$f.runtime_pin;ExpectedPublisherKeySha256=$f.publisher_pin;TrustRootFile=(Join-Path $base 'root.json');ExpectedRootSha256=$f.root_pin;InitialContextFile=(Join-Path $base 'context.json');ExpectedContextSha256=$f.context_pin;ManagerPackageDirectory=(Join-Path $base 'manager-delivery');OutputDirectory=$container}
    $p=& (Join-Path $deployment 'New-PosCustomerInstallerPayload.ps1') @a|ConvertFrom-Json
    [pscustomobject]@{path=$container;proof=$p}
}
function StageNames{(@(Get-ChildItem -LiteralPath $env:ProgramFiles -Force|Where-Object {$_.Name -like 'POS-Customer-Stage-*' -or $_.Name -like '*.tmp'}|ForEach-Object Name|Sort-Object) -join '|')}
function Services{(@(Get-Service|ForEach-Object Name|Sort-Object) -join '|')}
Add-Type -AssemblyName UIAutomationClient
Add-Type -AssemblyName UIAutomationTypes
function Show-Rejection([string]$File){
    $info=[Diagnostics.ProcessStartInfo]::new();$info.FileName=$File;$info.UseShellExecute=$false
    $p=[Diagnostics.Process]::Start($info)
    try{
        $until=(Get-Date).AddSeconds(45)
        $dialog=$null;$labels=@()
        do{
            if($p.HasExited){throw "candidate exited before showing help: $($p.ExitCode)"}
            $condition=[Windows.Automation.PropertyCondition]::new([Windows.Automation.AutomationElement]::ProcessIdProperty,$p.Id)
            $windows=[Windows.Automation.AutomationElement]::RootElement.FindAll([Windows.Automation.TreeScope]::Children,$condition)
            foreach($w in $windows){
                $textCondition=[Windows.Automation.PropertyCondition]::new([Windows.Automation.AutomationElement]::ControlTypeProperty,[Windows.Automation.ControlType]::Text)
                $items=$w.FindAll([Windows.Automation.TreeScope]::Descendants,$textCondition)
                $labels=@($items|ForEach-Object {$_.Current.Name})
                $body=$labels -join ' '
                if($body -match 'رمز الدعم:\s*20' -and $body -match 'نسخة معتمدة' -and $body -match 'لا تغيّر حماية Windows'){$dialog=$w;break}
            }
            if(-not $dialog){Start-Sleep -Milliseconds 400}
        }while(-not $dialog -and (Get-Date) -lt $until)
        if(-not $dialog){throw 'localized support prompt was not found in actual message box'}
        # The matched modal window is owned by this exact launched process.
        # Normal window close avoids locale-specific OK/control IDs or the title bar button.
        $dialog.GetCurrentPattern([Windows.Automation.WindowPattern]::Pattern).Close()
        if(-not $p.WaitForExit(30000)){throw 'wrapper did not exit after message dismissal'}
        $p.ExitCode
    }finally{if(-not $p.HasExited){$p.Kill();$p.WaitForExit()};$p.Dispose()}
}
try{
    $stable=Fixture 'stable' 'pos-customer-stable-candidate-fixture.php'
    $cert=New-SelfSignedCertificate -Type CodeSigningCert -Subject 'CN=POS CI Expected Feedback Publisher Only' -CertStoreLocation 'Cert:\LocalMachine\My' -HashAlgorithm SHA256 -KeyLength 3072 -KeyExportPolicy NonExportable -NotAfter (Get-Date).AddDays(2)
    $wrong=New-SelfSignedCertificate -Type CodeSigningCert -Subject 'CN=POS CI Different Feedback Publisher Only' -CertStoreLocation 'Cert:\LocalMachine\My' -HashAlgorithm SHA256 -KeyLength 3072 -KeyExportPolicy NonExportable -NotAfter (Get-Date).AddDays(2)
    $public=Join-Path $temp 'public.cer';[IO.File]::WriteAllBytes($public,$cert.RawData)
    $buildArgs=@{PreparedContainer=$stable.path;ExpectedInventorySha256=$stable.proof.inventory_sha256;ExpectedProfileSha256=$stable.proof.profile_sha256;PublisherPublicDerCertificate=$public;ExpectedCertificateSha256=(Hash $public);ExpectedSignerThumbprint=$cert.Thumbprint;NsisReleaseZip=$NsisZip;OutputDirectory=(Join-Path $temp 'candidate')}
    $r=& (Join-Path $deployment 'New-PosCustomerEnvelopeCandidate.ps1') @buildArgs|ConvertFrom-Json
    $exe=Join-Path $buildArgs.OutputDirectory 'POS-Customer-UNSIGNED.exe'
    Check ($r.state -ceq 'unsigned_customer_envelope_candidate' -and (Get-AuthenticodeSignature -LiteralPath $exe).Status -eq 'NotSigned') 'build-only candidate stays unsigned'
    $before=StageNames;$services=Services
    $code=Show-Rejection $exe
    Check ($code -eq 20 -and (StageNames) -ceq $before -and (Services) -ceq $services) 'interactive unsigned rejection displays useful Arabic support code 20 before staging'
    $copy=Join-Path $temp 'POS CI Wrong Publisher Feedback Only.exe';Copy-Item -LiteralPath $exe -Destination $copy
    foreach($name in @('Root','TrustedPublisher')){
        $store=[Security.Cryptography.X509Certificates.X509Store]::new($name,'LocalMachine')
        try{$store.Open('ReadWrite');$store.Add($wrong)}finally{$store.Close()}
    }
    $signed=Set-AuthenticodeSignature -FilePath $copy -Certificate $wrong -HashAlgorithm SHA256
    Check ($signed.Status -eq 'Valid' -and $signed.SignerCertificate.Thumbprint -ieq $wrong.Thumbprint) 'different publisher otherwise valid on isolated runner'
    $code=Show-Rejection $copy
    Check ($code -eq 20 -and (StageNames) -ceq $before -and (Services) -ceq $services) 'interactive wrong-publisher rejection shows same safe localized guidance, no effects'
    Check ((Hash $exe) -ceq $r.unsigned_exe_sha256) 'unsigned candidate bytes unchanged'
    Write-Host "Envelope rejection feedback: $script:n checks. No installation, commercial signing or publication."
}finally{
    foreach($c in @($cert,$wrong)){
        if($c){foreach($name in @('Root','TrustedPublisher','My')){$path="Cert:\LocalMachine\$name\$($c.Thumbprint)";if(Test-Path -LiteralPath $path){Remove-Item -LiteralPath $path -Force}}}
    }
    Remove-Item -LiteralPath $temp -Recurse -Force
}
