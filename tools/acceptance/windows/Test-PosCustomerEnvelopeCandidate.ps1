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
function Reject([hashtable]$Settings,[string]$Name){
    $rejected=$false
    try{& (Join-Path $deployment 'New-PosCustomerEnvelopeCandidate.ps1') @Args|Out-Null}catch{$rejected=$true;Write-Host $_.Exception.Message}
    Check ($rejected -and -not(Test-Path -LiteralPath $Settings.OutputDirectory)) $Name
}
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
function Run-Rejected([string]$File){
    $info=New-Object Diagnostics.ProcessStartInfo;$info.FileName=$File;$info.Arguments='/S';$info.UseShellExecute=$false
    $p=[Diagnostics.Process]::Start($info)
    try{if(-not $p.WaitForExit(90000)){$p.Kill();$p.WaitForExit();throw 'unsigned/wrong-signer candidate did not stop'};$p.ExitCode}finally{$p.Dispose()}
}
function StageNames{(@(Get-ChildItem -LiteralPath $env:ProgramFiles -Force|Where-Object {$_.Name -like 'POS-Customer-Stage-*' -or $_.Name -like '*.tmp'}|ForEach-Object Name|Sort-Object) -join '|')}
try{
    $stable=Fixture 'stable' 'pos-customer-stable-candidate-fixture.php'
    $beta=Fixture 'beta' 'pos-customer-payload-fixture.php'
    Check ($stable.proof.domain -ceq 'stable' -and $beta.proof.domain -ceq 'beta' -and -not $stable.proof.commercial_approved) 'separate synthetic stable and beta payloads; no approval'
    $cert=New-SelfSignedCertificate -Type CodeSigningCert -Subject 'CN=POS CI Expected Candidate Publisher Only' -CertStoreLocation 'Cert:\LocalMachine\My' -HashAlgorithm SHA256 -KeyLength 3072 -KeyExportPolicy NonExportable -NotAfter (Get-Date).AddDays(2)
    $wrong=New-SelfSignedCertificate -Type CodeSigningCert -Subject 'CN=POS CI Wrong Publisher Only' -CertStoreLocation 'Cert:\LocalMachine\My' -HashAlgorithm SHA256 -KeyLength 3072 -KeyExportPolicy NonExportable -NotAfter (Get-Date).AddDays(2)
    $public=Join-Path $temp 'public.cer';[IO.File]::WriteAllBytes($public,$cert.RawData)
    $argsBuild=@{PreparedContainer=$stable.path;ExpectedInventorySha256=$stable.proof.inventory_sha256;ExpectedProfileSha256=$stable.proof.profile_sha256;PublisherPublicDerCertificate=$public;ExpectedCertificateSha256=(Hash $public);ExpectedSignerThumbprint=$cert.Thumbprint;NsisReleaseZip=$NsisZip;OutputDirectory=(Join-Path $temp 'candidate')}
    $bad=$argsBuild.Clone();$bad.ExpectedCertificateSha256='0'*64;Reject $bad 'incorrect independent certificate SHA rejected'
    $bad=$argsBuild.Clone();$bad.ExpectedSignerThumbprint=$wrong.Thumbprint;Reject $bad 'incorrect independent thumbprint rejected'
    $bad=$argsBuild.Clone();$bad.ExpectedInventorySha256='0'*64;Reject $bad 'incorrect independent inventory rejected'
    $bad=$argsBuild.Clone();$bad.ExpectedProfileSha256='0'*64;Reject $bad 'incorrect independent profile rejected'
    $bad=$argsBuild.Clone();$bad.PreparedContainer=$beta.path;$bad.ExpectedInventorySha256=$beta.proof.inventory_sha256;$bad.ExpectedProfileSha256=$beta.proof.profile_sha256;Reject $bad 'beta laboratory payload rejected from Stable-shaped build'
    $invalidZip=Join-Path $temp 'bad.zip';[IO.File]::WriteAllText($invalidZip,'not the pinned compiler')
    $bad=$argsBuild.Clone();$bad.NsisReleaseZip=$invalidZip;Reject $bad 'incorrect NSIS archive rejected before execution'
    $r=& (Join-Path $deployment 'New-PosCustomerEnvelopeCandidate.ps1') @argsBuild|ConvertFrom-Json
    $out=$argsBuild.OutputDirectory;$exe=Join-Path $out 'POS-Customer-UNSIGNED.exe';$receipt=Join-Path $out 'candidate.json'
    Check ($r.state -ceq 'unsigned_customer_envelope_candidate' -and $r.domain -ceq 'stable' -and -not $r.commercial_approved -and -not $r.windows_signing_completed -and -not $r.published -and -not $r.actual_machine_verified) 'build reports unsigned and unapproved'
    $metadata=[Diagnostics.FileVersionInfo]::GetVersionInfo($exe)
    Write-Host ("PE product={0}; description={1}; version={2}" -f $metadata.ProductName,$metadata.FileDescription,$metadata.FileVersion)
    Check ($metadata.ProductName -ceq 'epro POS' -and $metadata.FileDescription -ceq 'مثبت epro POS' -and $metadata.FileVersion -ceq $r.product_version) 'epro POS brand and verified product version embedded'
    $binary=[IO.File]::ReadAllBytes($exe)
    $actualHash=Hash $exe;$signatureStatus=(Get-AuthenticodeSignature -LiteralPath $exe).Status
    $stored=[IO.File]::ReadAllText($receipt)|ConvertFrom-Json
    Write-Host "Candidate bytes=$($binary.Length); signature=$signatureStatus; receipt matches=$($stored.unsigned_exe_sha256 -ceq $actualHash)"
    Check ($r.unsigned_exe_sha256 -ceq $actualHash -and $stored.unsigned_exe_sha256 -ceq $actualHash -and $signatureStatus -eq 'NotSigned' -and $binary.Length -eq $r.unsigned_exe_bytes -and $binary.Length -gt 4096 -and $binary[0] -eq 77 -and $binary[1] -eq 90) 'exact PE binary and candidate receipt produced'
    $before=StageNames;$code=Run-Rejected $exe
    Check ($code -eq 20 -and (StageNames) -ceq $before) "unsigned EXE stops before any extraction ($code)"
    $signedWrong=Join-Path $temp 'Wrong Publisher.exe';Copy-Item -LiteralPath $exe -Destination $signedWrong
    foreach($name in @('Root','TrustedPublisher')){
        $store=[Security.Cryptography.X509Certificates.X509Store]::new($name,'LocalMachine')
        try{$store.Open('ReadWrite');$store.Add($wrong)}finally{$store.Close()}
    }
    $signed=Set-AuthenticodeSignature -FilePath $signedWrong -Certificate $wrong -HashAlgorithm SHA256
    Check ($signed.Status -eq 'Valid' -and $signed.SignerCertificate.Thumbprint -ieq $wrong.Thumbprint) 'wrong named publisher is otherwise valid on isolated CI host'
    $code=Run-Rejected $signedWrong
    Check ($code -eq 20 -and (StageNames) -ceq $before) "valid but different signer stops before extraction ($code)"
    $bad=$argsBuild.Clone();$old=Hash $exe;$rejected=$false
    try{& (Join-Path $deployment 'New-PosCustomerEnvelopeCandidate.ps1') @bad|Out-Null}catch{$rejected=$true}
    Check ($rejected -and (Hash $exe) -ceq $old) 'no overwrite of existing candidate'
    Check ((Test-PosInstallerPayloadInventory (Join-Path $stable.path 'payload') (Join-Path $stable.path 'payload.inventory.json') $stable.proof.inventory_sha256).state -ceq 'payload_inventory_verified') 'reviewed input remains unchanged'
    Write-Host "Unsigned customer envelope candidate: $script:n checks; no actual installation, no approved signing or commercial publication."
}finally{
    foreach($c in @($cert,$wrong)){
        if($c){foreach($name in @('Root','TrustedPublisher','My')){$path="Cert:\LocalMachine\$name\$($c.Thumbprint)";if(Test-Path -LiteralPath $path){Remove-Item -LiteralPath $path -Force}}}
    }
    Remove-Item -LiteralPath $temp -Recurse -Force
}
