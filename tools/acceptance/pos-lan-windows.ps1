#Requires -Version 5.1
<# Isolated Windows file/record primitives only; no firewall, services, registry or live database changes. #>
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
Import-Module (Join-Path (Split-Path -Parent $PSScriptRoot) 'deployment\windows\PosLanNative.psm1') -Force
$root=Join-Path ([IO.Path]::GetTempPath()) ('pos-lan-native-test-'+[Guid]::NewGuid().ToString('N'));[void](New-Item -ItemType Directory -Path $root);$count=0
function Check([bool]$Pass,[string]$Name){if(-not $Pass){throw "FAIL $Name"};$script:count++;Write-Host "PASS $($script:count): $Name"}
function Reject([scriptblock]$Operation,[string]$Name){$rejected=$false;try{&$Operation|Out-Null}catch{$rejected=$true};Check $rejected $Name}
try{
    $current=Join-Path $root 'httpd.conf';$backup=Join-Path $root 'original.conf';$candidate=Join-Path $root 'candidate.conf';$pending=Join-Path $root 'pending.json'
    [IO.File]::WriteAllText($current,'synthetic-local');[IO.File]::WriteAllText($backup,'synthetic-local');[IO.File]::WriteAllText($candidate,'synthetic-https')
    Write-PosLanRecord $pending @{state='prepared';original='local';next='https'}
    Check (([IO.File]::ReadAllText($pending)|ConvertFrom-Json).state -eq 'prepared') 'exclusive durable pending record created'
    Reject {Write-PosLanRecord $pending @{state='overwritten'}} 'pending record cannot be overwritten'
    Replace-PosLanFile $candidate $current
    Check ([IO.File]::ReadAllText($current) -ceq 'synthetic-https') 'Windows atomic replacement primitive applied candidate'
    Check ([IO.File]::ReadAllText($backup) -ceq 'synthetic-local') 'untouched independent rollback copy'
    Replace-PosLanFile $backup $current
    Check ([IO.File]::ReadAllText($current) -ceq 'synthetic-local') 'Windows atomic rollback primitive restored original'
    Check (@(Get-ChildItem -LiteralPath $root -Filter '.lan-temp-*' -Force).Count -eq 0) 'no staged temporary replacement files remain'
    Write-Host "Windows LAN native helper acceptance: $count checks passed."
}finally{Remove-Item -LiteralPath $root -Recurse -Force}
