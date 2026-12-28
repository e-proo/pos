#Requires -Version 5.1
#Requires -RunAsAdministrator
[CmdletBinding()]param()
Set-StrictMode -Version Latest
$ErrorActionPreference='Stop'
if($env:GITHUB_ACTIONS -cne 'true'){throw 'CI-only disposable branding check'}
$dep=Join-Path (Split-Path -Parent (Split-Path -Parent $PSScriptRoot)) 'deployment\windows'
$work=Join-Path $env:RUNNER_TEMP ('pos-brand-'+[guid]::NewGuid().ToString('N'))
function Check([bool]$ok,[string]$name){if(-not $ok){throw $name};Write-Host "PASS $name"}
function ReadFunction([string]$file,[string]$name){
    $tokens=$null;$errors=$null;$ast=[Management.Automation.Language.Parser]::ParseFile($file,[ref]$tokens,[ref]$errors)
    if($errors.Count){throw 'Native parser rejected source'}
    $node=$ast.Find({param($n) $n -is [Management.Automation.Language.FunctionDefinitionAst] -and $n.Name -ceq $name},$true)
    if(-not $node){throw 'Exact function not found'}
    [scriptblock]::Create($node.Extent.Text)
}
function Grant-Pos([string]$Path,[string]$Account,[string]$Rights){
    & icacls.exe $Path /grant:r ("${Account}:$Rights") | Out-Null
    if($LASTEXITCODE -ne 0){throw 'Icon ACL grant failed'}
}
try{
    New-Item -ItemType Directory -Path $work | Out-Null
    & icacls.exe $work /inheritance:r /grant:r '*S-1-5-18:(OI)(CI)F' '*S-1-5-32-544:(OI)(CI)F' | Out-Null
    if($LASTEXITCODE -ne 0){throw 'Temporary root ACL failed'}
    $root=Join-Path $work 'POSLabBrand';$app=Join-Path $root 'app';$images=Join-Path $app 'public\images'
    New-Item -ItemType Directory -Path $images,(Join-Path $root 'config') -Force | Out-Null
    . (ReadFunction (Join-Path $dep 'Install-PosWindows.ps1') 'New-PosDesktopBrand')
    Check ($null -eq (New-PosDesktopBrand $app $root)) 'missing legacy icon is safe'
    $iconSource=Join-Path $images 'favicon.ico';[IO.File]::WriteAllText($iconSource,'wrong logo')
    Check ($null -eq (New-PosDesktopBrand $app $root)) 'unreviewed icon omitted'
    Copy-Item -LiteralPath (Join-Path $dep 'pos-brand.ico') -Destination $iconSource -Force
    $icon=New-PosDesktopBrand $app $root
    Check ((Get-FileHash -LiteralPath $icon).Hash -ieq '0defc05d61a8f26bf19493656bf33be727daa52a74184aebc979cf44367902b0') 'exact pinned shop icon'
    $users='S-1-5-32-545';$acl=Get-Acl -LiteralPath $icon
    $rules=@($acl.GetAccessRules($true,$false,[Security.Principal.SecurityIdentifier])|Where-Object {$_.IdentityReference.Value -ceq $users -and $_.AccessControlType -eq 'Allow'})
    $danger=[Security.AccessControl.FileSystemRights]::Write -bor [Security.AccessControl.FileSystemRights]::Delete -bor [Security.AccessControl.FileSystemRights]::ChangePermissions -bor [Security.AccessControl.FileSystemRights]::TakeOwnership
    Check ($rules.Count -eq 1 -and ($rules[0].FileSystemRights -band [Security.AccessControl.FileSystemRights]::ReadData) -and -not($rules[0].FileSystemRights -band $danger)) 'only icon read access'
    foreach($p in @($root,(Join-Path $root 'config'),(Split-Path -Parent $icon))){
        Check (@((Get-Acl -LiteralPath $p).GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier])|Where-Object {$_.IdentityReference.Value -ceq $users -and $_.AccessControlType -eq 'Allow'}).Count -eq 0) 'private directories keep protected ACL'
    }
    Add-Type -AssemblyName System.Drawing
    $loaded=[Drawing.Icon]::new($icon);try{Check ($loaded.Handle -ne [IntPtr]::Zero) 'WinForms can load real shop icon'}finally{$loaded.Dispose()}
    $shortcut=Join-Path $work 'POSLabBrand.url';$state=[pscustomobject]@{url='http://127.0.0.1:19084/'}
    . (ReadFunction (Join-Path $dep 'Remove-PosLab.ps1') 'Test-OwnedShortcut')
    $legacy="[InternetShortcut]`r`nURL=$($state.url)"
    [IO.File]::WriteAllText($shortcut,$legacy);Check (Test-OwnedShortcut) 'legacy shortcut remains recognized'
    [IO.File]::WriteAllText($shortcut,"$legacy`r`nIconFile=$icon`r`nIconIndex=0");Check (Test-OwnedShortcut) 'new shortcut exactly recognized'
    [IO.File]::WriteAllText($shortcut,"$legacy`r`nIconFile=C:\other.ico`r`nIconIndex=0")
    $rejected=$false;try{[void](Test-OwnedShortcut)}catch{$rejected=$true};Check $rejected 'foreign altered desktop shortcut still rejected'
}finally{if(Test-Path -LiteralPath $work){Remove-Item -LiteralPath $work -Recurse -Force}}
