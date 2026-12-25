#Requires -Version 5.1
#Requires -RunAsAdministrator
[CmdletBinding()]param([Parameter(Mandatory)][string]$Root,[Parameter(Mandatory)][string]$Launcher)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
if($env:GITHUB_ACTIONS -ne 'true' -or $env:GITHUB_RUN_ID -cnotmatch '^[0-9]+$' -or $Root -cne ('C:\POSLabMgr'+$env:GITHUB_RUN_ID)){throw 'Disposable isolated cashier probe only.'}
$actualRoot=(Resolve-Path -LiteralPath $Root).ProviderPath
$actualLauncher=(Resolve-Path -LiteralPath $Launcher).ProviderPath
if(-not $actualLauncher.StartsWith($actualRoot+'\',[StringComparison]::OrdinalIgnoreCase)){throw 'Probe launcher must be inside disposable root.'}
$testUser='PosCash'+$env:GITHUB_RUN_ID.Substring([Math]::Max(0,$env:GITHUB_RUN_ID.Length-10))
$localUser=$null;$testProcess=$null
$publicProbe=Join-Path $env:PUBLIC ('pos-cashier-probe-'+[Guid]::NewGuid().ToString('N')+'.ps1')
$resultPath=Join-Path $env:PUBLIC ('pos-cashier-result-'+[Guid]::NewGuid().ToString('N')+'.json')
try{
    if(Get-LocalUser -Name $testUser -ErrorAction SilentlyContinue){throw 'Unexpected existing cashier fixture account.'}
    $credentialPassword=ConvertTo-SecureString ([Guid]::NewGuid().ToString('N')+'Aa!9') -AsPlainText -Force
    $localUser=New-LocalUser -Name $testUser -Password $credentialPassword -AccountNeverExpires -PasswordNeverExpires
    $usersGroup=Get-LocalGroup -SID 'S-1-5-32-545'
    if(@(Get-LocalGroupMember -Group $usersGroup|Where-Object{$_.SID.Value -ceq $localUser.SID.Value}).Count -eq 0){Add-LocalGroupMember -Group $usersGroup -Member $localUser}
    @'
param([string]$Launcher,[string]$Root,[string]$ExpectedSid,[string]$Result)
$ErrorActionPreference='Stop'
$identity=[Security.Principal.WindowsIdentity]::GetCurrent()
$record=[ordered]@{sid=$identity.User.Value;admin=([Security.Principal.WindowsPrincipal]::new($identity)).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator);read_denied=$false;run_denied=$false;completed=$false}
try{
    if($record.admin -or $record.sid -cne $ExpectedSid){throw 'Wrong or elevated identity.'}
    try{Get-Content -LiteralPath $Launcher -ErrorAction Stop|Out-Null}catch{$record.read_denied=$true}
    try{& $Launcher -InstallRoot $Root -Action CenterStatus|Out-Null}catch{$record.run_denied=$true}
    $record.completed=$true
}finally{
    [IO.File]::WriteAllText($Result,($record|ConvertTo-Json -Compress),[Text.UTF8Encoding]::new($false))
}
'@ | Set-Content -LiteralPath $publicProbe -Encoding ASCII
    [IO.File]::WriteAllText($resultPath,'pending',[Text.UTF8Encoding]::new($false))
    & icacls.exe $publicProbe /inheritance:r /grant:r '*S-1-5-18:F' '*S-1-5-32-544:F' ('*'+$localUser.SID.Value+':RX')|Out-Null
    if($LASTEXITCODE -ne 0){throw 'Could not grant standard cashier read-only probe access.'}
    & icacls.exe $resultPath /inheritance:r /grant:r '*S-1-5-18:F' '*S-1-5-32-544:F' ('*'+$localUser.SID.Value+':M')|Out-Null
    if($LASTEXITCODE -ne 0){throw 'Could not grant standard cashier result access.'}
    $cred=[PSCredential]::new(($env:COMPUTERNAME+'\'+$testUser),$credentialPassword)
    $powerShellExe=Join-Path $env:SystemRoot 'System32\WindowsPowerShell\v1.0\powershell.exe'
    $testProcess=Start-Process -FilePath $powerShellExe -ArgumentList @('-NoProfile','-NonInteractive','-ExecutionPolicy','RemoteSigned','-File',('"'+$publicProbe+'"'),'-Launcher',('"'+$actualLauncher+'"'),'-Root',('"'+$actualRoot+'"'),'-ExpectedSid',$localUser.SID.Value,'-Result',('"'+$resultPath+'"')) -Credential $cred -WorkingDirectory $env:SystemRoot -PassThru
    if(-not $testProcess.WaitForExit(30000)){Stop-Process -Id $testProcess.Id -Force;throw 'Standard cashier probe timed out.'}
    # Process.ExitCode can be unavailable across credential boundaries; the
    # specific temporary user writes a protected, identity-bound result instead.
    $proof=$null
    $raw=[IO.File]::ReadAllText($resultPath,[Text.Encoding]::UTF8)
    if($raw -ne 'pending'){$proof=$raw|ConvertFrom-Json}
    if(-not $proof){throw 'Standard cashier process did not write its protected result.'}
    if($proof.sid -cne $localUser.SID.Value -or $proof.admin -or -not $proof.completed -or -not $proof.read_denied -or -not $proof.run_denied){throw 'Standard cashier boundary proof rejected.'}
    Write-Host 'PASS real standard Windows cashier cannot read or run protected maintenance launcher.'
}finally{
    if($testProcess){$testProcess.Dispose()}
    if(Test-Path -LiteralPath $publicProbe){Remove-Item -LiteralPath $publicProbe -Force}
    if(Test-Path -LiteralPath $resultPath){Remove-Item -LiteralPath $resultPath -Force}
    if($localUser){Remove-LocalUser -SID $localUser.SID}
}
