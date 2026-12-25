#Requires -Version 5.1
<# Runtime integrity/argument tests only. No services, credentials or SQL are installed. #>
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
$repo=Split-Path -Parent (Split-Path -Parent $PSScriptRoot)
Import-Module (Join-Path (Split-Path -Parent $PSScriptRoot) 'deployment\windows\PosNative.psm1') -Force
$root=Join-Path ([IO.Path]::GetTempPath()) ('pos-native-test-'+[Guid]::NewGuid().ToString('N'))
[void](New-Item -ItemType Directory -Path $root);$count=0
function Check([bool]$Pass,[string]$Name){if(-not $Pass){throw "FAIL $Name"};$script:count++;Write-Host "PASS $($script:count): $Name"}
function Reject([scriptblock]$Operation,[string]$Name){$rejected=$false;try{&$Operation|Out-Null}catch{$rejected=$true};Check $rejected $Name}
try{
    $deployment=Join-Path (Split-Path -Parent $PSScriptRoot) 'deployment\windows'
    Import-Module (Join-Path $deployment 'PosLanNative.psm1')
    Import-Module (Join-Path $deployment 'PosMaintenanceNative.psm1')
    $proof=Join-Path $root 'scope-proof.json'
    Write-PosLanRecord $proof @{fixture='module-scope'}
    Check ((([IO.File]::ReadAllText($proof)|ConvertFrom-Json).fixture -eq 'module-scope') -and [bool](Get-Command Invoke-PosNative -ErrorAction SilentlyContinue) -and [bool](Get-Command Get-PosOpenShiftCount -ErrorAction SilentlyContinue)) 'native, LAN and maintenance commands remain visible together'
    Import-Module (Join-Path $deployment 'PosVcRuntime.psm1')
    $schemaParameter=(Get-Command Invoke-PosGatewayMaintenance -ErrorAction Stop).Parameters['Schema']
    Check ($schemaParameter.ParameterType -eq [long] -and [string][long]'20261224030000' -ceq '20261224030000') 'gateway schema parameter preserves full 14-digit migration timestamp'
    $required=[version]'14.50.12345.0'
    Check ((Get-PosVcAction $null $required $false) -eq 'install') 'missing VC++ schedules install'
    Check ((Get-PosVcAction ([version]'14.44.0.0') $required $true) -eq 'install') 'older VC++ schedules in-place upgrade'
    Check ((Get-PosVcAction $required $required $true) -eq 'skip') 'matching usable VC++ skipped'
    Check ((Get-PosVcAction ([version]'14.99.0.0') $required $true) -eq 'skip') 'newer usable VC++ never downgraded'
    Check ((Get-PosVcAction $required $required $false) -eq 'repair') 'same version incomplete DLLs schedules repair'
    Check ((Get-PosVcAction ([version]'14.99.0.0') $required $false) -eq 'newer_repair_required') 'newer broken runtime not downgraded'
    Check ((ConvertTo-PosVcVersion 'v14.50.12345.00') -eq $required) 'native registry version parses'
    $php=(Get-Command php -ErrorAction Stop).Source
    $arg=@('a b','','C:\some folder\','quote"inside')
    $probe=Invoke-PosNative -Exe $php -Arguments (@('-r','echo json_encode(array_slice($argv,1), JSON_THROW_ON_ERROR);','--')+$arg)
    $returned=ConvertFrom-Json -InputObject $probe.Output
    Write-Host ("Synthetic argument check expected={0} actual={1}" -f (ConvertTo-Json -InputObject $arg -Compress),$probe.Output)
    Check (($returned.Count -eq $arg.Count) -and (($returned -join '|') -ceq ($arg -join '|'))) 'native arguments preserve spaces, quotes, trailing slash and empty argument'
    $stream=Join-Path $root 'stdin-fixture.txt';[IO.File]::WriteAllText($stream,('synthetic-payload-'*90000),[Text.UTF8Encoding]::new($false))
    $streamResult=Invoke-PosNative -Exe $php -Arguments @('-r','echo hash_file("sha256","php://stdin");') -InputFile $stream
    Write-Host ("Synthetic stdin expected={0} actual={1}" -f (Get-FileHash -LiteralPath $stream).Hash,$streamResult.Output)
    Check ($streamResult.Output.Trim() -ieq (Get-FileHash -LiteralPath $stream).Hash) 'native stdin file streamed without command-line contents'

    $bundle=Join-Path $root 'bundle';[void](New-Item -ItemType Directory -Path $bundle)
    foreach($name in @('apache/bin/httpd.exe','apache/conf/mime.types','php/php.exe','php/php8ts.dll','php/php8apache2_4.dll','mariadb/bin/mariadbd.exe','mariadb/bin/mariadb.exe','mariadb/bin/mariadb-admin.exe','mariadb/bin/mariadb-install-db.exe','mariadb/bin/mariadb-dump.exe')){
        $path=Join-Path $bundle $name;[void](New-Item -ItemType Directory -Path (Split-Path -Parent $path) -Force);[IO.File]::WriteAllText($path,'synthetic-not-executable')
    }
    $files=@(Get-PosRuntimeEntries -Root $bundle|ForEach-Object{@{path=$_.Path;bytes=$_.Bytes;sha256=$_.Sha256}})
    $manifest=Join-Path $bundle 'runtime-manifest.json';[IO.File]::WriteAllText($manifest,(@{format=1;files=$files}|ConvertTo-Json -Depth 5),[Text.UTF8Encoding]::new($false));$hash=(Get-FileHash -LiteralPath $manifest -Algorithm SHA256).Hash
    $dest=Join-Path $root 'installed';$result=Copy-PosVerifiedRuntime -Bundle $bundle -Destination $dest -ExpectedManifestHash $hash
    Check ($result.files -eq 10 -and (Test-Path -LiteralPath (Join-Path $dest 'php\php.exe'))) 'verified native runtime copied to new folder'
    Reject {Copy-PosVerifiedRuntime -Bundle $bundle -Destination $dest -ExpectedManifestHash $hash} 'existing runtime folder not overwritten'
    Reject {Copy-PosVerifiedRuntime -Bundle $bundle -Destination (Join-Path $root 'wrong-hash') -ExpectedManifestHash ('0'*64)} 'wrong publisher runtime manifest hash refused'
    [IO.File]::AppendAllText((Join-Path $bundle 'php\php.exe'),'tampered')
    Reject {Copy-PosVerifiedRuntime -Bundle $bundle -Destination (Join-Path $root 'tampered') -ExpectedManifestHash $hash} 'tampered runtime file refused before copy'
    Check (-not(Test-Path -LiteralPath (Join-Path $root 'tampered'))) 'invalid bundle never creates destination'
    [IO.File]::WriteAllText((Join-Path $bundle 'php\php.exe'),'synthetic-not-executable')
    [IO.File]::WriteAllText((Join-Path $bundle 'php\unexpected.dll'),'unexpected')
    Reject {Copy-PosVerifiedRuntime -Bundle $bundle -Destination (Join-Path $root 'extra') -ExpectedManifestHash $hash} 'unsigned extra runtime file refused'
    Write-Host "Windows-native helper acceptance: $count checks passed."
}finally{Remove-Item -LiteralPath $root -Recurse -Force}
