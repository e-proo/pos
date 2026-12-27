#Requires -Version 5.1
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
$tool=Join-Path (Split-Path -Parent (Split-Path -Parent $PSScriptRoot)) 'deployment\windows'
Import-Module (Join-Path $tool 'PosInstallerInventory.psm1') -Force
$script:n=0
function Check([bool]$Condition,[string]$Name){if(-not $Condition){throw "FAIL $Name"};$script:n++;Write-Host "PASS ${script:n}: $Name"}
function Deny([scriptblock]$Action,[string]$Name){$refused=$false;try{& $Action|Out-Null}catch{$refused=$true};Check $refused $Name}
$homeDir=Join-Path ([IO.Path]::GetTempPath()) ('pos-inventory-fixture-'+[guid]::NewGuid().ToString('N'))
$root=Join-Path $homeDir 'payload';$manifest=Join-Path $homeDir 'inventory.json';$outside=Join-Path $homeDir 'outside';$alias=Join-Path $homeDir 'linked-payload'
[void](New-Item -ItemType Directory -Path $root,$outside);[void](New-Item -ItemType Directory -Path (Join-Path $root 'runtime'),(Join-Path $root 'empty'))
[IO.File]::WriteAllText((Join-Path $root 'delivery.json'),'fixture');[IO.File]::WriteAllText((Join-Path $root 'runtime\a.exe'),'not executable, synthetic fixture');[IO.File]::WriteAllText((Join-Path $outside 'kept.txt'),'keep')
try{
    $r=New-PosInstallerPayloadInventory $root $manifest
    Check ($r.files -eq 2 -and $r.directories -eq 2 -and $r.manifest_sha256 -cmatch '^[a-f0-9]{64}$' -and -not $r.commercial_approved) 'deterministic inventory of regular files and empty directories'
    $pin=$r.manifest_sha256;$facts=Test-PosInstallerPayloadInventory $root $manifest $pin
    Check ($facts.state -ceq 'payload_inventory_verified' -and -not $facts.executed -and -not $facts.changes_made) 'independent inventory matches; no execution or changes'
    Check ((Get-PosInstallerPayloadInventory $root).sha256 -ceq $pin) 'repeated build produces same inventory'
    Deny {New-PosInstallerPayloadInventory $root $manifest} 'existing manifest is never overwritten'
    Deny {New-PosInstallerPayloadInventory $root (Join-Path $root 'inside.json')} 'manifest inside payload rejected'
    Deny {Test-PosInstallerPayloadInventory $root $manifest ('0'*64)} 'wrong independent pin refused'
    $raw=[IO.File]::ReadAllBytes($manifest);[IO.File]::WriteAllText($manifest,'changed');Deny {Test-PosInstallerPayloadInventory $root $manifest $pin} 'changed manifest refused';[IO.File]::WriteAllBytes($manifest,$raw)
    $path=Join-Path $root 'runtime\a.exe';$original=[IO.File]::ReadAllBytes($path)
    [IO.File]::WriteAllBytes($path,([byte[]](@(0)*$original.Length)));Deny {Test-PosInstallerPayloadInventory $root $manifest $pin} 'same-size modified file refused';[IO.File]::WriteAllBytes($path,$original)
    Remove-Item -LiteralPath $path;Deny {Test-PosInstallerPayloadInventory $root $manifest $pin} 'missing file refused';[IO.File]::WriteAllBytes($path,$original)
    $extra=Join-Path $root 'extra.exe';[IO.File]::WriteAllText($extra,'unexpected');Deny {Test-PosInstallerPayloadInventory $root $manifest $pin} 'additional file refused';Remove-Item -LiteralPath $extra
    $extra=Join-Path $root 'extra-dir';[void](New-Item -ItemType Directory -Path $extra);Deny {Test-PosInstallerPayloadInventory $root $manifest $pin} 'additional empty directory refused';Remove-Item -LiteralPath $extra
    Remove-Item -LiteralPath (Join-Path $root 'empty');Deny {Test-PosInstallerPayloadInventory $root $manifest $pin} 'missing empty directory refused';[void](New-Item -ItemType Directory -Path (Join-Path $root 'empty'))
    Move-Item -LiteralPath $path -Destination (Join-Path $root 'runtime\different.exe');Deny {Test-PosInstallerPayloadInventory $root $manifest $pin} 'renamed file refused';Move-Item -LiteralPath (Join-Path $root 'runtime\different.exe') -Destination $path
    foreach($bad in @('../escape','/root','a//b','a/../b','a/./b','a\b','a:stream','a.','a ','COM1.txt','nested/NUL','a?b','a*b','a|b','a<b','a>b')){
        Deny {Assert-PosInstallerRelativePath $bad} "unsafe Windows path rejected: $bad"
    }
    Assert-PosInstallerRelativePath 'runtime/php/php.exe';Check $true 'normal nested payload path accepted'
    Set-Content -LiteralPath $path -Stream 'pos-fixture' -Value 'hidden alternate stream'
    try{Deny {Test-PosInstallerPayloadInventory $root $manifest $pin} 'named alternate data stream refused'}finally{Remove-Item -LiteralPath $path -Stream 'pos-fixture'}
    $hard=Join-Path $root 'hardlink.exe';[void](New-Item -ItemType HardLink -Path $hard -Target (Join-Path $outside 'kept.txt'))
    try{Deny {Get-PosInstallerPayloadInventory $root} 'hard link to another file refused'}finally{Remove-Item -LiteralPath $hard}
    $junction=Join-Path $root 'junction';[void](New-Item -ItemType Junction -Path $junction -Target $outside)
    try{Deny {Test-PosInstallerPayloadInventory $root $manifest $pin} 'nested junction refused without following target'}finally{[IO.Directory]::Delete($junction)}
    [void](New-Item -ItemType Junction -Path $alias -Target $root)
    try{Deny {Get-PosInstallerPayloadInventory $alias} 'linked payload root refused';Deny {New-PosInstallerPayloadInventory $root (Join-Path $alias 'bad.json')} 'linked manifest parent refused'}finally{[IO.Directory]::Delete($alias)}
    Check ((Get-Content -Raw -LiteralPath (Join-Path $outside 'kept.txt')) -ceq 'keep') 'unrelated sentinel unchanged'
    $cli=Join-Path $tool 'Invoke-PosInstallerInventory.ps1'
    $x=& $cli -Root $root -InventoryPath $manifest -ExpectedManifestSha256 $pin|ConvertFrom-Json
    Check ($x.state -ceq 'payload_inventory_verified' -and $x.manifest_sha256 -ceq $pin -and -not $x.commercial_approved) 'actual CLI returns matching proof only'
    Check ((Get-FileHash -LiteralPath $manifest).Hash.ToLowerInvariant() -ceq $pin) 'inventory bytes unchanged'
    Write-Host "Installer inventory acceptance: $script:n checks passed."
}finally{Remove-Item -LiteralPath $homeDir -Force -Recurse}
