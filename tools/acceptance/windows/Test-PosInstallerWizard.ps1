#Requires -Version 5.1
Set-StrictMode -Version Latest
$ErrorActionPreference='Stop'
$repo=Split-Path -Parent (Split-Path -Parent (Split-Path -Parent $PSScriptRoot))
$dist=Join-Path $repo 'tools/deployment/windows/distribution'
Import-Module (Join-Path $dist 'PosInstallerWizard.psm1') -Force
$count=0
function Check([bool]$Ok,[string]$Name){if(-not $Ok){throw "FAIL $Name"};$script:count++;Write-Output "PASS $($script:count): $Name"}
function Deny([scriptblock]$Action,[string]$Reason){
    $actual=$null;try{& $Action | Out-Null}catch{$actual=$_.Exception.Message}
    Check ($actual -ceq $Reason) "rejects $Reason"
}
function Put([string]$Path,[string]$Content){[IO.File]::WriteAllText($Path,$Content,[Text.UTF8Encoding]::new($false))}
$base=Join-Path ([IO.Path]::GetTempPath()) ('pos-wizard-tests-'+[guid]::NewGuid().ToString('N'))
[void](New-Item -ItemType Directory -Path $base)
try{
    $runtime=Join-Path $base 'runtime';$manager=Join-Path $base 'manager'
    [void](New-Item -ItemType Directory -Path $runtime);[void](New-Item -ItemType Directory -Path $manager)
    Put (Join-Path $runtime 'runtime-manifest.json') '{"synthetic":"runtime"}'
    Put (Join-Path $base 'publisher-public.pem') 'synthetic public file only'
    Put (Join-Path $base 'root.json') '{"synthetic":"root"}'
    Put (Join-Path $base 'Install-POS.ps1') 'throw "DO NOT EXECUTE SYNTHETIC INSTALLER"'
    foreach($name in @('catalog.json','manifest.json','package.json','release.zip')){Put (Join-Path $manager $name) 'synthetic fixture only'}
    $k=(Get-FileHash -LiteralPath (Join-Path $base 'publisher-public.pem')).Hash.ToLowerInvariant()
    $r=(Get-FileHash -LiteralPath (Join-Path $runtime 'runtime-manifest.json')).Hash.ToLowerInvariant()
    $t=(Get-FileHash -LiteralPath (Join-Path $base 'root.json')).Hash.ToLowerInvariant()
    $meta=@{format=1;lab_only=$true;release=('3.4.5-native-lab-'+('a'*40));sequence=1;runtime_manifest_sha256=$r;publisher_key_sha256=$k}
    Put (Join-Path $base 'delivery.json') ($meta|ConvertTo-Json)
    $valid=Test-PosWizardTrust $base $r $k (Join-Path $base 'root.json') $t $manager
    Check ($valid.lab -and $valid.domain -ceq 'beta') 'preflight selects private Beta for lab without executing engine'
    Deny {Test-PosWizardTrust $base ('0'*64) $k (Join-Path $base 'root.json') $t $manager} 'pin_mismatch'
    Deny {Test-PosWizardTrust $base $r $k (Join-Path $base 'root.json') ('0'*64) $manager} 'pin_mismatch'
    Put (Join-Path $manager 'extra.txt') 'unexpected'
    Deny {Test-PosWizardTrust $base $r $k (Join-Path $base 'root.json') $t $manager} 'manager_invalid'
    Remove-Item -LiteralPath (Join-Path $manager 'extra.txt')
    Put (Join-Path $runtime 'runtime-manifest.json') '{"tampered":true}'
    Deny {Test-PosWizardTrust $base $r $k (Join-Path $base 'root.json') $t $manager} 'pin_mismatch'
    Put (Join-Path $runtime 'runtime-manifest.json') '{"synthetic":"runtime"}'
    $meta.lab_only=$false;Put (Join-Path $base 'delivery.json') ($meta|ConvertTo-Json)
    Deny {Get-PosWizardDelivery $base} 'delivery_invalid'
    $meta.lab_only=$true;$meta.sequence=2;Put (Join-Path $base 'delivery.json') ($meta|ConvertTo-Json)
    Deny {Get-PosWizardDelivery $base} 'delivery_invalid'
    $meta.sequence=1;Put (Join-Path $base 'delivery.json') ($meta|ConvertTo-Json)
    $pwd=New-PosWizardSecurePassword 'TestPassword123' 'TestPassword123'
    try{Check ($pwd -is [Security.SecureString] -and $pwd.Length -eq 15) 'password is returned only as SecureString'}finally{$pwd.Dispose()}
    Deny {New-PosWizardSecurePassword 'TestPassword123' 'AnotherPassword123'} 'password_match'
    Deny {New-PosWizardSecurePassword 'x' 'x'} 'password_length'
    Deny {New-PosWizardSecurePassword ('x'*73) ('x'*73)} 'password_length'
    Deny {New-PosWizardSecurePassword ("TestPassword123"+[char]10) ("TestPassword123"+[char]10)} 'password_length'
    $installArgs=@{ExpectedRuntimeManifestSha256=('0'*64);ExpectedPublisherKeySha256=$k;TrustRootFile=(Join-Path $base 'root.json');ExpectedRootSha256=$t;ManagerPackageDirectory=$manager}
    Deny {Invoke-PosWizardInstall $base $installArgs} 'pin_mismatch'
    if($env:OS -eq 'Windows_NT'){
        $root='C:\POSWizardProbe'+[guid]::NewGuid().ToString('N').Substring(0,10);$prefix='POSWizard'+[guid]::NewGuid().ToString('N').Substring(0,9)
        Deny {Test-PosWizardDestination $root $prefix 19092 19092} 'port_invalid'
        Deny {Test-PosWizardDestination $root 'Bad Service' 19092 19093} 'service_name'
        [void](New-Item -ItemType Directory -Path $root)
        try{Deny {Test-PosWizardDestination $root $prefix 19092 19093} 'destination_new'}finally{Remove-Item -LiteralPath $root}
        $listener=[Net.Sockets.TcpListener]::new([Net.IPAddress]::Loopback,0);$listener.Start()
        try{$port=([Net.IPEndPoint]$listener.LocalEndpoint).Port;Deny {Test-PosWizardDestination $root $prefix $port $(if($port -ne 19093){19093}else{19094})} 'port_in_use'}finally{$listener.Stop()}
        Check (-not (Test-Path -LiteralPath $root)) 'preflight never creates installation root'
    }
    Write-Output "Installer wizard preflight: $count checks passed."
}finally{Remove-Item -LiteralPath $base -Recurse -Force}
