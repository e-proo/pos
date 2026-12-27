#Requires -Version 5.1
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
$tools=Split-Path -Parent (Split-Path -Parent $PSScriptRoot);$deployment=Join-Path $tools 'deployment\windows'
Import-Module (Join-Path $deployment 'PosInstallerInventory.psm1') -Force
$script:n=0
function Check([bool]$Condition,[string]$Name){if(-not $Condition){throw "FAIL $Name"};$script:n++;Write-Host "PASS ${script:n}: $Name"}
function Deny([scriptblock]$Action,[string]$Name){$refused=$false;try{& $Action|Out-Null}catch{$refused=$true};Check $refused $Name}
$temp=Join-Path ([IO.Path]::GetTempPath()) ('pos-payload-fixture-'+[guid]::NewGuid().ToString('N'))
[void](New-Item -ItemType Directory -Path $temp)
try{
    $fixture=(& php (Join-Path $tools 'acceptance\pos-customer-payload-fixture.php') $temp)|ConvertFrom-Json
    if($LASTEXITCODE -ne 0){throw 'fixture failed'}
    $root=Join-Path $temp 'distribution';$sourceInventory=Join-Path $temp 'reviewed-distribution.json'
    $i=New-PosInstallerPayloadInventory $root $sourceInventory
    $argsBase=@{
        DistributionRoot=$root;DistributionInventory=$sourceInventory;ExpectedDistributionInventorySha256=$i.manifest_sha256;ExpectedRelease=$fixture.release
        ExpectedRuntimeManifestSha256=$fixture.runtime_pin;ExpectedPublisherKeySha256=$fixture.publisher_pin
        TrustRootFile=(Join-Path $temp 'root.json');ExpectedRootSha256=$fixture.root_pin
        InitialContextFile=(Join-Path $temp 'context.json');ExpectedContextSha256=$fixture.context_pin
        ManagerPackageDirectory=(Join-Path $temp 'manager-delivery');OutputDirectory=(Join-Path $temp 'prepared')
    }
    $builder=Join-Path $deployment 'New-PosCustomerInstallerPayload.ps1'
    function With([hashtable]$Changes){$a=$argsBase.Clone();foreach($k in $Changes.Keys){$a[$k]=$Changes[$k]};& $builder @a}
    $before=(Get-PosInstallerPayloadInventory $root).sha256
    $r=With @{}|ConvertFrom-Json
    $payload=Join-Path $argsBase.OutputDirectory 'payload';$manifest=Join-Path $argsBase.OutputDirectory 'payload.inventory.json'
    Check ($r.state -ceq 'customer_payload_prepared' -and $r.release -ceq $fixture.release -and $r.domain -ceq 'beta' -and $r.expected_schema -eq $fixture.expected_schema -and $r.manager_release -ceq $fixture.manager_release) 'successful exact signed app/manager review and expected schema bound'
    Check (-not $r.installed -and -not $r.commercial_approved -and -not $r.windows_signing_completed) 'unsigned engineering input only'
    $v=Test-PosInstallerPayloadInventory $payload $manifest $r.inventory_sha256
    Check ($v.state -ceq 'payload_inventory_verified' -and -not $v.executed) 'published payload and sibling inventory verify independently'
    Check ((Get-FileHash -LiteralPath (Join-Path $payload 'customer-payload.json')).Hash.ToLowerInvariant() -ceq $r.profile_sha256 -and (Test-Path -LiteralPath (Join-Path $payload 'PosPreparedInstaller.psm1')) -and (Test-Path -LiteralPath (Join-Path $payload 'PosInstallerInventory.psm1'))) 'prepared profile pin and fixed verifier modules included'
    $profile=Get-Content -Raw -LiteralPath (Join-Path $payload 'customer-payload.json')|ConvertFrom-Json
    Check ($profile.review.context_sha256 -ceq $fixture.context_pin -and $profile.review.root_sha256 -ceq $fixture.root_pin -and $profile.source_inventory_sha256 -ceq $i.manifest_sha256 -and -not $profile.review.actual_machine_verified) 'review profile binds all independently reviewed inputs, not actual machine'
    Check (-not (Test-Path -LiteralPath (Join-Path $payload 'test-private.pem')) -and @(Get-ChildItem -LiteralPath (Join-Path $payload 'initial-manager') -Force).Count -eq 4 -and @(Get-ChildItem -LiteralPath (Join-Path $payload 'initial-trust') -Force).Count -eq 2) 'no private key in payload; exact public trust and manager entries'
    Check ((Get-PosInstallerPayloadInventory $root).sha256 -ceq $before) 'source payload unchanged'
    Deny {With @{}} 'existing output is not overwritten'
    Deny {With @{OutputDirectory=(Join-Path $root 'new')}} 'output within source refused'
    Deny {With @{OutputDirectory=(Join-Path $argsBase.ManagerPackageDirectory 'new')}} 'output within manager delivery refused'
    $failed=Join-Path $temp 'failed'
    Deny {With @{OutputDirectory=$failed;ExpectedDistributionInventorySha256=('0'*64)}} 'wrong source pin refused'
    Deny {With @{OutputDirectory=$failed;ExpectedRuntimeManifestSha256=('0'*64)}} 'wrong independent runtime pin refused'
    Deny {With @{OutputDirectory=$failed;ExpectedPublisherKeySha256=('0'*64)}} 'wrong independent publisher pin refused'
    Deny {With @{OutputDirectory=$failed;ExpectedRootSha256=('0'*64)}} 'wrong root pin refused'
    Deny {With @{OutputDirectory=$failed;ExpectedContextSha256=('0'*64)}} 'wrong expected context refused'
    $contextOriginal=[IO.File]::ReadAllText($argsBase.InitialContextFile)
    $badContext=Join-Path $temp 'new-context.json'
    [IO.File]::WriteAllText($badContext,($contextOriginal.Replace([string]$fixture.expected_schema,[string]($fixture.expected_schema+1))),[Text.UTF8Encoding]::new($false))
    Deny {With @{OutputDirectory=$failed;InitialContextFile=$badContext;ExpectedContextSha256=(Get-FileHash -LiteralPath $badContext).Hash.ToLowerInvariant()}} 'repinned but incorrect schema rejected against signed migration inventory'
    $manager=Join-Path $argsBase.ManagerPackageDirectory 'release.zip';$raw=[IO.File]::ReadAllBytes($manager)
    [IO.File]::WriteAllText($manager,'tampered')
    Deny {With @{OutputDirectory=$failed}} 'changed signed manager refused'
    [IO.File]::WriteAllBytes($manager,$raw)
    $app=Join-Path $root 'application\release.zip';$raw=[IO.File]::ReadAllBytes($app);[IO.File]::WriteAllText($app,'tampered')
    $badInventory=Join-Path $temp 'repinned-bad.json';$bad=New-PosInstallerPayloadInventory $root $badInventory
    Deny {With @{OutputDirectory=$failed;DistributionInventory=$badInventory;ExpectedDistributionInventorySha256=$bad.manifest_sha256}} 'repinned distribution does not authorize tampered signed application'
    [IO.File]::WriteAllBytes($app,$raw)
    Check (-not (Test-Path -LiteralPath $failed) -and (Get-PosInstallerPayloadInventory $root).sha256 -ceq $before) 'all failed cases publish no output and original input remains exact'
    Check ((Test-PosInstallerPayloadInventory $payload $manifest $r.inventory_sha256).state -ceq 'payload_inventory_verified') 'original published unsigned payload remains exact after rejections'
    Write-Host "Customer installer payload assembly: $script:n checks passed."
}finally{Remove-Item -LiteralPath $temp -Recurse -Force}
