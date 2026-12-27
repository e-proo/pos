#Requires -Version 5.1
[CmdletBinding()]param([Parameter(Mandatory)][string]$Makensis)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
if($env:GITHUB_ACTIONS -cne 'true'){throw 'isolated CI fixture only'}
$tools=Split-Path -Parent (Split-Path -Parent (Split-Path -Parent $PSScriptRoot));$deployment=Join-Path $tools 'deployment\windows'
Import-Module (Join-Path $deployment 'PosInstallerInventory.psm1') -Force
Import-Module (Join-Path $deployment 'PosNative.psm1') -Force
$script:n=0
function Check([bool]$Condition,[string]$Name){if(-not $Condition){throw "FAIL $Name"};$script:n++;Write-Host "PASS ${script:n}: $Name"}
$identity=[Security.Principal.WindowsPrincipal]::new([Security.Principal.WindowsIdentity]::GetCurrent())
if(-not $identity.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)){throw 'Lab must already run elevated; no interactive UAC handoff.'}
$temp=Join-Path ([IO.Path]::GetTempPath()) ('pos-nsis-fixture-'+[guid]::NewGuid().ToString('N'))
[void](New-Item -ItemType Directory -Path $temp);$cert=$null
function Run-Lab([string]$File){
    $info=New-Object Diagnostics.ProcessStartInfo
    $info.FileName=$File;$info.UseShellExecute=$false
    $p=[Diagnostics.Process]::Start($info)
    try{
        if(-not $p.WaitForExit(90000)){$p.Kill();$p.WaitForExit();throw 'Isolated envelope process timed out after 90 seconds.'}
        $p.ExitCode
    }finally{$p.Dispose()}
}
try{
    $compilerVersion=(Invoke-PosNative -Exe $Makensis -Arguments @('/VERSION') -TimeoutSeconds 90).Output.Trim()
    Check ($compilerVersion -match '^v?3\.13$') 'exact official NSIS 3.13 compiler'
    $fixture=(& php (Join-Path $tools 'acceptance\pos-customer-payload-fixture.php') $temp)|ConvertFrom-Json
    if($LASTEXITCODE -ne 0){throw 'synthetic fixture failed'}
    $source=Join-Path $temp 'distribution';$sourceInventory=Join-Path $temp 'reviewed-distribution.json';$i=New-PosInstallerPayloadInventory $source $sourceInventory
    $container=Join-Path $temp 'prepared'
    $argsBase=@{
        DistributionRoot=$source;DistributionInventory=$sourceInventory;ExpectedDistributionInventorySha256=$i.manifest_sha256;ExpectedRelease=$fixture.release
        ExpectedRuntimeManifestSha256=$fixture.runtime_pin;ExpectedPublisherKeySha256=$fixture.publisher_pin
        TrustRootFile=(Join-Path $temp 'root.json');ExpectedRootSha256=$fixture.root_pin
        InitialContextFile=(Join-Path $temp 'context.json');ExpectedContextSha256=$fixture.context_pin
        ManagerPackageDirectory=(Join-Path $temp 'manager-delivery');OutputDirectory=$container
    }
    $prepared=& (Join-Path $deployment 'New-PosCustomerInstallerPayload.ps1') @argsBase|ConvertFrom-Json
    $profilePin=(Get-FileHash -LiteralPath (Join-Path $container 'payload\customer-payload.json')).Hash.ToLowerInvariant()
    Check ($prepared.state -ceq 'customer_payload_prepared' -and -not $prepared.commercial_approved) 'real prepared container from synthetic signed application and manager'
    Write-Host 'Creating ephemeral code-signing certificate in isolated runner machine store.'
    $cert=New-SelfSignedCertificate -Type CodeSigningCert -Subject 'CN=POS Envelope CI Lab Only' -CertStoreLocation 'Cert:\LocalMachine\My' -HashAlgorithm SHA256 -KeyLength 3072 -KeyExportPolicy NonExportable -NotAfter (Get-Date).AddDays(2)
    foreach($name in @('Root','TrustedPublisher')){
        Write-Host "Adding exact ephemeral certificate to runner LocalMachine $name (no user-store root prompt)."
        $store=[Security.Cryptography.X509Certificates.X509Store]::new($name,'LocalMachine')
        try{$store.Open('ReadWrite');$store.Add($cert)}finally{$store.Close()}
    }
    Write-Host 'Ephemeral trust in place; compiling the lab envelope.'
    $exe=Join-Path $temp 'POS-Prepared-Envelope-Lab.exe'
    if($exe.Contains("'")){throw 'unexpected lab executable path'}
    $guardScript=Join-Path $PSScriptRoot 'Test-PosProtectedEnvelopeGuard.ps1'
    $auditScript=Join-Path $PSScriptRoot 'Test-PosEnvelopeAudit.ps1'
    $module=Join-Path $deployment 'PosInstallerInventory.psm1'
    $compile=Invoke-PosNative -Exe $Makensis -Arguments @('/V3','/DPOS_LAB_ONLY=1',"/DPOS_OUTPUT=$exe","/DPOS_CONTAINER=$container","/DPOS_INVENTORY_MODULE=$module","/DPOS_AUDIT_SCRIPT=$auditScript","/DPOS_GUARD_SCRIPT=$guardScript","/DPOS_GUARD_SHA=$((Get-FileHash -LiteralPath $guardScript).Hash.ToLowerInvariant())","/DPOS_AUDIT_SHA=$((Get-FileHash -LiteralPath $auditScript).Hash.ToLowerInvariant())","/DPOS_MODULE_SHA=$((Get-FileHash -LiteralPath $module).Hash.ToLowerInvariant())","/DPOS_INVENTORY_SHA=$($prepared.inventory_sha256)","/DPOS_PROFILE_SHA=$profilePin","/DPOS_SIGNER=$($cert.Thumbprint)",(Join-Path $PSScriptRoot 'PosRuntimeEnvelopeLab.nsi')) -TimeoutSeconds 90
    Check ((Test-Path -LiteralPath $exe -PathType Leaf) -and (Get-AuthenticodeSignature -LiteralPath $exe).Status -eq 'NotSigned') 'created single unsigned fixture envelope'
    # Signing and trust exist only on the disposable CI host. No timestamp,
    # owner key, public CA, SmartScreen reputation or commercial approval.
    Write-Host 'Signing only the generated lab executable.'
    $signed=Set-AuthenticodeSignature -FilePath $exe -Certificate $cert -HashAlgorithm SHA256
    Check ($signed.Status -eq 'Valid' -and $signed.SignerCertificate.Thumbprint -ieq $cert.Thumbprint) 'fixture Authenticode signature actually validates'
    if(-not $env:POS_PREPARED_LAYOUT_EVIDENCE -or $env:GITHUB_ACTIONS -cne 'true'){throw 'CI screenshot destination required'}
    $e=$env:POS_PREPARED_LAYOUT_EVIDENCE
    [void](New-Item -ItemType Directory -Path $e -Force)
    if(@(Get-ChildItem -LiteralPath $e -Filter 'stage-proof-*.json' -File).Count){throw 'CI evidence directory must be new'}
    Write-Host 'Opening same signed file twice, including a renamed path with quotes, spaces, brackets, Arabic, and dollar.'
    $hash=(Get-FileHash -LiteralPath $exe -Algorithm SHA256).Hash.ToLowerInvariant()
    $code=Run-Lab $exe
    Check ($code -eq 0) "first signed envelope invocation (exit $code)"
    $special='[copy] POS user''s '+[char]0x2019+[char]0x0628+' $ demo.exe'
    $renamed=Join-Path $temp $special
    Copy-Item -LiteralPath $exe -Destination $renamed
    Check ((Get-AuthenticodeSignature -LiteralPath $renamed).Status -eq 'Valid' -and (Get-FileHash -LiteralPath $renamed -Algorithm SHA256).Hash -ieq $hash) 'renamed executable retains exact signature and bytes'
    $code=Run-Lab $renamed
    Check ($code -eq 0) "renamed file from same signed bytes opens protected GUI (exit $code)"
    $facts=@(Get-ChildItem -LiteralPath $e -Filter 'stage-proof-*.json' -File|ForEach-Object {Get-Content -LiteralPath $_.FullName -Raw|ConvertFrom-Json})
    Check ($facts.Count -eq 2 -and $facts[0].stage_name -cne $facts[1].stage_name -and $facts[0].lock_name -cne $facts[1].lock_name) 'two independent runtime staging identities; no previous path reused'
    foreach($f in $facts){
        Check ($f.state -ceq 'prepared_layout_ok' -and $f.envelope_sha256 -ceq $hash -and $f.stage_name -match '^POS-EnvelopeLab-[A-Za-z0-9][A-Za-z0-9_-]{1,31}\.tmp$' -and $f.lock_name -ceq $f.stage_name.Substring(16) -and -not(Test-Path -LiteralPath (Join-Path $env:ProgramFiles $f.stage_name)) -and -not(Test-Path -LiteralPath (Join-Path $env:ProgramFiles $f.lock_name))) 'exact reviewed run evidence and only its staging/lock cleaned'
    }
    $shot=Join-Path $e 'prepared-wizard.png'
    Check ((Test-Path -LiteralPath $shot -PathType Leaf) -and (Get-Item -LiteralPath $shot).Length -gt 1000) 'renamed envelope Arabic prepared wizard screenshot exists'
    Write-Host 'ENVELOPE_UNIQUE_RUNTIME_PATH_AND_REOPEN_LAB_OK'
    Check ((Get-PosInstallerPayloadInventory $source).sha256 -ceq $i.manifest_sha256) 'input distribution unchanged'
    Check ((Test-PosInstallerPayloadInventory (Join-Path $container 'payload') (Join-Path $container 'payload.inventory.json') $prepared.inventory_sha256).state -ceq 'payload_inventory_verified') 'prepared payload itself unchanged'
    Write-Host "Runtime-stage signed envelope laboratory: $script:n checks passed; actual customer installation was not started."
}finally{
    if($cert){
        foreach($name in @('Root','TrustedPublisher','My')){
            $path="Cert:\LocalMachine\$name\$($cert.Thumbprint)"
            if(Test-Path -LiteralPath $path){Remove-Item -LiteralPath $path -Force}
        }
    }
    Remove-Item -LiteralPath $temp -Recurse -Force
}
