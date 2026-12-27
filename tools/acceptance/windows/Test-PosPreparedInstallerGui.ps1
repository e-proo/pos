#Requires -Version 5.1
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
if($env:GITHUB_ACTIONS -cne 'true'){throw 'CI-only protected lab fixture'}
$tools=Split-Path -Parent (Split-Path -Parent $PSScriptRoot);$deployment=Join-Path $tools 'deployment\windows'
Import-Module (Join-Path $deployment 'PosInstallerInventory.psm1') -Force
$script:n=0
function Check([bool]$Condition,[string]$Name){if(-not $Condition){throw "FAIL $Name"};$script:n++;Write-Host "PASS ${script:n}: $Name"}
function Deny([scriptblock]$Action,[string]$Name){$refused=$false;try{& $Action|Out-Null}catch{$refused=$true};Check $refused $Name}
$temp=Join-Path ([IO.Path]::GetTempPath()) ('pos-prepared-gui-'+[guid]::NewGuid().ToString('N'))
$protected=Join-Path $env:ProgramFiles ('POS-PreparedGui-Lab-'+[guid]::NewGuid().ToString('N'))
[void](New-Item -ItemType Directory -Path $temp);$cert=$null
$admins=[Security.Principal.SecurityIdentifier]::new('S-1-5-32-544')
$system=[Security.Principal.SecurityIdentifier]::new('S-1-5-18')
function New-PosGuiProtectedDirectory([string]$Path){
    if(Test-Path -LiteralPath $Path){throw 'fixture directory collision'}
    $sec=[Security.AccessControl.DirectorySecurity]::new()
    $sec.SetAccessRuleProtection($true,$false);$sec.SetOwner($admins)
    foreach($sid in @($admins,$system)){
        $rule=[Security.AccessControl.FileSystemAccessRule]::new($sid,[Security.AccessControl.FileSystemRights]::FullControl,[Security.AccessControl.InheritanceFlags]'ContainerInherit,ObjectInherit',[Security.AccessControl.PropagationFlags]::None,[Security.AccessControl.AccessControlType]::Allow)
        $sec.AddAccessRule($rule)
    }
    [void][IO.Directory]::CreateDirectory($Path,$sec)
}
function Set-FixtureOwners([string]$Root){
    foreach($item in @((Get-Item -LiteralPath $Root -Force))+@(Get-ChildItem -LiteralPath $Root -Force -Recurse)){
        if($item.Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'unexpected link'}
        $acl=Get-Acl -LiteralPath $item.FullName;$acl.SetOwner($admins);Set-Acl -LiteralPath $item.FullName -AclObject $acl
    }
}
try{
    New-PosGuiProtectedDirectory $protected
    $fixture=(& php (Join-Path $tools 'acceptance\pos-customer-payload-fixture.php') $temp)|ConvertFrom-Json
    if($LASTEXITCODE -ne 0){throw 'fixture failed'}
    $source=Join-Path $temp 'distribution';$sourceInventory=Join-Path $temp 'reviewed-distribution.json';$i=New-PosInstallerPayloadInventory $source $sourceInventory
    $container=Join-Path $protected 'prepared'
    $argsBase=@{
        DistributionRoot=$source;DistributionInventory=$sourceInventory;ExpectedDistributionInventorySha256=$i.manifest_sha256;ExpectedRelease=$fixture.release
        ExpectedRuntimeManifestSha256=$fixture.runtime_pin;ExpectedPublisherKeySha256=$fixture.publisher_pin
        TrustRootFile=(Join-Path $temp 'root.json');ExpectedRootSha256=$fixture.root_pin
        InitialContextFile=(Join-Path $temp 'context.json');ExpectedContextSha256=$fixture.context_pin
        ManagerPackageDirectory=(Join-Path $temp 'manager-delivery');OutputDirectory=$container
    }
    $prepared=& (Join-Path $deployment 'New-PosCustomerInstallerPayload.ps1') @argsBase|ConvertFrom-Json
    Set-FixtureOwners $protected
    $payload=Join-Path $container 'payload';$inventory=Join-Path $container 'payload.inventory.json'
    Check ((Test-PosInstallerPayloadInventory $payload $inventory $prepared.inventory_sha256).state -ceq 'payload_inventory_verified') 'protected prepared distribution exact'
    $exe=Join-Path $temp 'POS-Prepared-Stub.exe'
    Add-Type -TypeDefinition 'public static class PosPreparedStub { public static void Main() {} }' -OutputAssembly $exe -OutputType ConsoleApplication
    $unsigned=Join-Path $temp 'POS-Unsigned-Stub.exe';Copy-Item -LiteralPath $exe -Destination $unsigned
    Write-Host 'Creating ephemeral lab certificate in isolated runner machine store.'
    $cert=New-SelfSignedCertificate -Type CodeSigningCert -Subject 'CN=POS Prepared Gui CI Lab Only' -CertStoreLocation 'Cert:\LocalMachine\My' -HashAlgorithm SHA256 -KeyLength 3072 -KeyExportPolicy NonExportable -NotAfter (Get-Date).AddDays(2)
    foreach($name in @('Root','TrustedPublisher')){
        Write-Host "Adding exact fixture certificate to runner LocalMachine $name."
        $store=[Security.Cryptography.X509Certificates.X509Store]::new($name,'LocalMachine')
        try{$store.Open('ReadWrite');$store.Add($cert)}finally{$store.Close()}
    }
    $signature=Set-AuthenticodeSignature -FilePath $exe -Certificate $cert -HashAlgorithm SHA256
    Check ($signature.Status -eq 'Valid') 'real lab Authenticode signature, stub never executed'
    Import-Module (Join-Path $payload 'PosPreparedInstaller.psm1') -Force
    $argsProof=@{Bundle=$payload;Inventory=$inventory;InventorySha256=$prepared.inventory_sha256;ProfileSha256=$prepared.profile_sha256;EnvelopePath=$exe;EnvelopeSignerThumbprint=$cert.Thumbprint}
    function With([hashtable]$Changes){$a=$argsProof.Clone();foreach($k in $Changes.Keys){$a[$k]=$Changes[$k]};Get-PosPreparedInstallerTrust @a}
    $r=With @{}
    Check ($r.state -ceq 'prepared_trust_verified' -and $r.release -ceq $fixture.release -and $r.root_pin -ceq $fixture.root_pin -and $r.runtime_pin -ceq $fixture.runtime_pin -and $r.publisher_pin -ceq $fixture.publisher_pin -and -not $r.actual_machine_verified -and -not $r.commercial_approved) 'all pins obtained from independently verified profile, no manual input'
    Deny {With @{EnvelopePath=$unsigned}} 'unsigned envelope refused'
    Deny {With @{EnvelopeSignerThumbprint=('0'*40)}} 'wrong signer refused'
    Deny {With @{ProfileSha256=('0'*64)}} 'wrong profile digest refused'
    Deny {With @{InventorySha256=('0'*64)}} 'wrong full inventory digest refused'
    $mutable=Join-Path $temp 'mutable';Copy-Item -LiteralPath $container -Destination $mutable -Recurse
    Deny {With @{Bundle=(Join-Path $mutable 'payload');Inventory=(Join-Path $mutable 'payload.inventory.json')}} 'user-writable extraction refused even with original bytes'
    Deny {& (Join-Path $payload 'Install-POS-GUI.ps1') -LayoutProbe -PreparedInventoryPath $inventory} 'partial prepared arguments cannot fall back to manual mode'
    $gui=@{LayoutProbe=$true;PreparedInventoryPath=$inventory;ExpectedPreparedInventorySha256=$prepared.inventory_sha256;ExpectedPreparedProfileSha256=$prepared.profile_sha256;EnvelopePath=$exe;ExpectedEnvelopeSignerThumbprint=$cert.Thumbprint}
    $result=@(& (Join-Path $payload 'Install-POS-GUI.ps1') @gui)
    Check (($result -join ' ') -match 'PASS prepared trust layout' -and ($result -join ' ') -match 'PASS graphical wizard') 'prepared Arabic wizard shows verified summary without editable pins or setup'
    $manual=@(& (Join-Path (Join-Path $deployment 'distribution') 'Install-POS-GUI.ps1') -LayoutProbe)
    Check (($manual -join ' ') -match 'PASS graphical wizard') 'existing manual engineering wizard still available in layout probe'
    Check ((Test-PosInstallerPayloadInventory $payload $inventory $prepared.inventory_sha256).state -ceq 'payload_inventory_verified') 'no payload mutation by UI'
    Write-Host "Prepared installer GUI: $script:n checks passed."
}finally{
    if($cert){foreach($name in @('Root','TrustedPublisher','My')){$path="Cert:\LocalMachine\$name\$($cert.Thumbprint)";if(Test-Path -LiteralPath $path){Remove-Item -LiteralPath $path -Force}}}
    if(Test-Path -LiteralPath $protected){Remove-Item -LiteralPath $protected -Recurse -Force}
    Remove-Item -LiteralPath $temp -Recurse -Force
}
