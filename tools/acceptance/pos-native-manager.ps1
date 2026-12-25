#Requires -Version 5.1
#Requires -RunAsAdministrator
[CmdletBinding()]param([Parameter(Mandatory)][string]$Lab)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
if($env:GITHUB_ACTIONS -ne 'true'){throw 'Disposable GitHub runner only.'}
$root='C:\POSLabMgr'+$env:GITHUB_RUN_ID;$prefix=Split-Path -Leaf $root
$epoch=(git show -s --format=%ct $env:GITHUB_SHA).Trim()
$fixture=(Join-Path $PSScriptRoot 'pos-native-manager-publisher.php')
$source=(Get-Location).Path
$metadata=& php $fixture $source $Lab $env:GITHUB_SHA $epoch|ConvertFrom-Json
if($LASTEXITCODE -ne 0){throw 'Manager publisher fixture failed.'}
$delivery=Join-Path $Lab 'manager-fixtures';$dist=Join-Path $Lab 'distribution'
$pass=ConvertTo-SecureString 'Fixture-Admin-Only-2026!' -AsPlainText -Force
& (Join-Path $dist 'Install-POS.ps1') -ExpectedRuntimeManifestSha256 ((Get-Content (Join-Path $Lab 'runtime-sha.txt') -Raw).Trim()) -ExpectedPublisherKeySha256 (Get-FileHash (Join-Path $Lab 'lab-public.pem')).Hash -InstallRoot $root -ServicePrefix $prefix -HttpPort 18091 -DatabasePort 13307 -AdminPassword $pass -ConfirmFreshInstall -ConfirmLabUse -TrustRootFile (Join-Path $delivery 'root.json') -ExpectedRootSha256 $metadata.root_sha256 -TrustDomain beta -ManagerPackageDirectory (Join-Path $delivery 'manager-1') -ConfirmInitializeManager |Out-Null
$launcher=Join-Path $root 'bootstrap\windows\Invoke-PosMaintenance.ps1'
function Status{& $launcher -InstallRoot $root -Action Status|ConvertFrom-Json}
$state=Status
if($state.manager -cne '1.0.0' -or $state.application_sequence -ne 1){throw 'Initial independently trusted manager not committed.'}
Write-Host 'PASS fresh installer provisions independently pinned Beta manager 1.'
$statePath=Join-Path $root 'control\installed.json'
$hashPaths=@($statePath,(Join-Path $root 'config\app\.env'),(Join-Path $root 'config\apache\httpd.conf'),(Join-Path $root 'runtime\php\php.exe'),(Join-Path $root 'runtime\apache\bin\httpd.exe'),(Join-Path $root 'runtime\mariadb\bin\mariadbd.exe'),(Join-Path $root 'trust\release-public.pem'))
$before=@($hashPaths|ForEach-Object{(Get-FileHash -LiteralPath $_).Hash})
$svc=@(Get-CimInstance Win32_Service|Where-Object {$_.Name -in @("$prefix-Apache","$prefix-MariaDB")}|Sort-Object Name|Select-Object Name,ProcessId|ConvertTo-Json -Compress)
$denied=$false;try{& $launcher -InstallRoot $root -Action Import -PackageDirectory (Join-Path $delivery 'app-2')|Out-Null}catch{$denied=$true};if(-not $denied){throw 'Manager 1 accepted application requiring 2.'}
Write-Host 'PASS application requiring manager 2 rejected by manager 1.'
$bad=Join-Path $delivery 'bad-manager';Copy-Item -LiteralPath (Join-Path $delivery 'manager-2') -Destination $bad -Recurse;[IO.File]::AppendAllText((Join-Path $bad 'release.zip'),'x')
$denied=$false;try{& $launcher -InstallRoot $root -Action ManagerUpdate -PackageDirectory $bad|Out-Null}catch{$denied=$true};if(-not $denied -or (Status).manager -cne '1.0.0'){throw 'Corrupt manager update accepted.'}
$php=Join-Path $root 'runtime\php\php.exe';$ini=Join-Path $root 'config\php\php.ini';$tool=Join-Path $root 'bootstrap\pos-manager.php'
& $php -c $ini $tool prepare $root (Join-Path $delivery 'manager-2') ([string]$metadata.schema)|Out-Null
if($LASTEXITCODE -ne 0){throw 'Preparation for interruption fixture failed.'}
& $launcher -InstallRoot $root -Action RecoverManager|Out-Null
if((Status).manager -cne '1.0.0'){throw 'Precommit interrupted manager pointer not retained.'}
Write-Host 'PASS interrupted manager preparation leaves committed version 1.'
& $launcher -InstallRoot $root -Action ManagerUpdate -PackageDirectory (Join-Path $delivery 'manager-2')|Out-Null
if((Status).manager -cne '2.0.0'){throw 'Manager 2 not committed.'}
$after=@($hashPaths|ForEach-Object{(Get-FileHash -LiteralPath $_).Hash})
$svcAfter=@(Get-CimInstance Win32_Service|Where-Object {$_.Name -in @("$prefix-Apache","$prefix-MariaDB")}|Sort-Object Name|Select-Object Name,ProcessId|ConvertTo-Json -Compress)
if(($before -join ',') -cne ($after -join ',') -or ($svc -join ',') -cne ($svcAfter -join ',')){throw 'Manager update changed app, database config, runtime or running service identity.'}
Write-Host 'PASS manager 1 to 2 independent update; application, database, runtime, service PIDs unchanged.'
$center= & $launcher -InstallRoot $root -Action CenterStatus|ConvertFrom-Json
if($center.state -cne 'center_status' -or $center.manager -cne '2.0.0' -or $center.application_sequence -ne 1 -or -not $center.http_ready -or $center.pending -or $center.open_shifts -ne 0 -or -not $center.runtime.php){throw 'Maintenance center read-only status mismatch.'}
$centerRecord=[IO.File]::ReadAllText((Join-Path $root 'control\center-shortcut.json'),[Text.Encoding]::UTF8)|ConvertFrom-Json
$centerLink=Join-Path ([Environment]::GetFolderPath([Environment+SpecialFolder]::CommonDesktopDirectory)) $centerRecord.name
if((Get-FileHash -LiteralPath $centerLink -Algorithm SHA256).Hash -ine $centerRecord.sha256){throw 'Desktop maintenance shortcut missing or changed.'}
# Verify the exact final link bytes under an ASCII inspection path: legacy WScript
# automation may fail to reopen an Arabic filename, though Explorer supports Unicode.
# This does not rewrite the desktop link or alter the bytes being inspected.
$inspectLink=Join-Path $Lab ('center-inspect-'+[Guid]::NewGuid().ToString('N')+'.lnk')
[IO.File]::Copy($centerLink,$inspectLink)
$shortcutShell=$null;$shortcutObject=$null
$expectedTarget=Join-Path $env:SystemRoot 'System32\WindowsPowerShell\v1.0\powershell.exe'
$actualRoot=(Resolve-Path -LiteralPath $root).ProviderPath
$actualLauncher=Join-Path $actualRoot 'bootstrap\windows\Invoke-PosMaintenance.ps1'
$expectedArguments="-NoProfile -STA -WindowStyle Hidden -ExecutionPolicy RemoteSigned -File $actualLauncher -InstallRoot $actualRoot -Action Center"
$header=[IO.File]::ReadAllBytes($centerLink)
try{
    if((Get-FileHash -LiteralPath $inspectLink).Hash -cne (Get-FileHash -LiteralPath $centerLink).Hash){throw 'Shortcut inspection copy differs.'}
    $shortcutShell=New-Object -ComObject WScript.Shell;$shortcutObject=$shortcutShell.CreateShortcut($inspectLink)
    if($shortcutObject.TargetPath -ine $expectedTarget -or $shortcutObject.Arguments -cne $expectedArguments){
        Write-Host "CENTER shortcut target='$($shortcutObject.TargetPath)' args='$($shortcutObject.Arguments)' expected='$expectedArguments'"
        throw 'Shortcut fixed launcher target/arguments differ after saving.'
    }
    if($header.Length -lt 76 -or [BitConverter]::ToUInt32($header,0) -ne 76 -or ([BitConverter]::ToUInt32($header,20) -band 0x2000) -eq 0){throw 'Shortcut lacks native Windows RunAsUser elevation flag.'}
}finally{
    if($shortcutObject){[void][Runtime.InteropServices.Marshal]::ReleaseComObject($shortcutObject)}
    if($shortcutShell){[void][Runtime.InteropServices.Marshal]::ReleaseComObject($shortcutShell)}
    Remove-Item -LiteralPath $inspectLink -Force
}
Write-Host 'PASS Arabic shortcut filename, ownership digest, exact persisted target/arguments and native RunAsUser flag.'
foreach($rule in (Get-Acl -LiteralPath $launcher).GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier])){
    if($rule.AccessControlType -eq 'Allow' -and $rule.IdentityReference.Value -notin @('S-1-5-18','S-1-5-32-544')){throw 'Fixed launcher accessible outside Windows administrative boundary.'}
}
# Prove the cashier OS boundary with a newly created standard Windows account,
# not merely an elevated-process ACL inspection. Disposable GitHub runner only.
$testUser='PosCash'+$env:GITHUB_RUN_ID.Substring([Math]::Max(0,$env:GITHUB_RUN_ID.Length-10))
$localUser=$null;$testProcess=$null
$publicProbe=Join-Path $env:PUBLIC ('pos-cashier-probe-'+[Guid]::NewGuid().ToString('N')+'.ps1')
try{
    if(Get-LocalUser -Name $testUser -ErrorAction SilentlyContinue){throw 'Unexpected existing cashier fixture account.'}
    $credentialText=[Guid]::NewGuid().ToString('N')+'Aa!9'
    $credentialPassword=ConvertTo-SecureString $credentialText -AsPlainText -Force
    $localUser=New-LocalUser -Name $testUser -Password $credentialPassword -AccountNeverExpires -PasswordNeverExpires
    $usersGroup=Get-LocalGroup -SID 'S-1-5-32-545'
    if(@(Get-LocalGroupMember -Group $usersGroup|Where-Object{$_.SID.Value -ceq $localUser.SID.Value}).Count -eq 0){Add-LocalGroupMember -Group $usersGroup -Member $localUser}
    @'
param([string]$Launcher,[string]$Root,[string]$ExpectedSid)
$ErrorActionPreference='Stop'
$identity=[Security.Principal.WindowsIdentity]::GetCurrent()
if(([Security.Principal.WindowsPrincipal]::new($identity)).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)){exit 10}
if($identity.User.Value -cne $ExpectedSid){exit 11}
$read=$false;try{Get-Content -LiteralPath $Launcher -ErrorAction Stop|Out-Null;$read=$true}catch{}
if($read){exit 12}
$ran=$false;try{& $Launcher -InstallRoot $Root -Action CenterStatus|Out-Null;$ran=$true}catch{}
if($ran){exit 13}
exit 0
'@ | Set-Content -LiteralPath $publicProbe -Encoding ASCII
    & icacls.exe $publicProbe /inheritance:r /grant:r '*S-1-5-18:F' '*S-1-5-32-544:F' ('*'+$localUser.SID.Value+':RX')|Out-Null
    if($LASTEXITCODE -ne 0){throw 'Could not grant standard cashier read-only probe access.'}
    $cred=[PSCredential]::new(($env:COMPUTERNAME+'\'+$testUser),$credentialPassword)
    $testProcess=Start-Process -FilePath $expectedTarget -ArgumentList @('-NoProfile','-NonInteractive','-ExecutionPolicy','RemoteSigned','-File',('"'+$publicProbe+'"'),'-Launcher',('"'+$actualLauncher+'"'),'-Root',('"'+$actualRoot+'"'),'-ExpectedSid',$localUser.SID.Value) -Credential $cred -WorkingDirectory $env:SystemRoot -PassThru
    if(-not $testProcess.WaitForExit(30000)){Stop-Process -Id $testProcess.Id -Force;throw 'Standard cashier probe timed out.'}
    if($testProcess.ExitCode -ne 0){throw ('Standard cashier boundary failed, exit '+$testProcess.ExitCode)}
    Write-Host 'PASS real standard Windows cashier cannot read or run protected maintenance launcher.'
}finally{
    if($testProcess){$testProcess.Dispose()}
    if(Test-Path -LiteralPath $publicProbe){Remove-Item -LiteralPath $publicProbe -Force}
    if($localUser){Remove-LocalUser -SID $localUser.SID}
}
$layout=& $launcher -InstallRoot $root -Action Center -CenterLayoutProbe
if(@($layout.layout).Count -ne 6 -or -not $layout.unverified_apply_denied -or -not $layout.open_shift_blocked -or -not $layout.busy_apply_blocked -or -not $layout.background_status -or -not $layout.offline_check -or -not $layout.busy_close_blocked){throw 'Maintenance center layout coverage missing.'}
Write-Host 'PASS maintenance shortcut UAC, read-only live status and six RTL simulated layouts.'
[IO.File]::WriteAllText((Join-Path $Lab 'pos54-evidence.json'),(@{shortcut_uac=$true;protected_launcher_acl=$true;standard_cashier_denied=$true;read_only_status=$true;layout=$layout.layout;unverified_apply_denied=$layout.unverified_apply_denied;open_shift_blocked=$layout.open_shift_blocked;busy_apply_blocked=$layout.busy_apply_blocked;background_status=$layout.background_status;offline_check=$layout.offline_check;busy_close_blocked=$layout.busy_close_blocked}|ConvertTo-Json -Depth 5),[Text.UTF8Encoding]::new($false))

Write-Host 'MANAGER: rejecting replay of old version.'
$denied=$false;try{& $launcher -InstallRoot $root -Action ManagerUpdate -PackageDirectory (Join-Path $delivery 'manager-1')|Out-Null}catch{$denied=$true};if(-not $denied){throw 'Old manager replay accepted.'}
Write-Host 'MANAGER: verifying independent offline application import.'
$import=& $launcher -InstallRoot $root -Action Import -PackageDirectory (Join-Path $delivery 'app-2')|ConvertFrom-Json
if($import.state -cne 'verified_import' -or $import.active){throw 'Manager 2 offline application import failed.'}
Write-Host 'PASS manager 2 offline application import verified without activation.'
$download=& (Join-Path $PSScriptRoot 'pos-native-gateway.ps1') -Root $root -Lab $Lab
if((Invoke-WebRequest -Uri 'http://127.0.0.1:18091/login' -UseBasicParsing -TimeoutSec 10).StatusCode -ne 200){throw 'POS stopped after gateway shutdown.'}
& $launcher -InstallRoot $root -Action Apply -PackageDirectory $download -ConfirmMaintenance|Out-Null
$state=Status
if($state.application_sequence -ne 2 -or $state.manager -cne '2.0.0'){throw 'Application requiring new manager not committed.'}
Write-Host 'PASS same fixed launcher imported and applied downloaded application requiring manager 2.'
& $launcher -InstallRoot $root -Action Backup -ConfirmMaintenance|Out-Null
$backup=Get-Content -LiteralPath (Join-Path $root 'control\last-backup.json') -Raw|ConvertFrom-Json
if(-not $backup.integrity_verified){throw 'Manager backup did not verify.'}
& $launcher -InstallRoot $root -Action ScheduleBackup -ConfirmOfflineRecoveryKey -ConfirmMaintenanceWindow -DailyTime '03:00'|Out-Null
$taskName="$prefix-Apache-FullBackup";$task=Get-ScheduledTask -TaskName $taskName
if($task.Actions.Arguments -notlike "*$launcher*"){throw 'Scheduled task does not use fixed bootstrap.'}
$started=[DateTime]::Now.AddSeconds(-2)
Start-ScheduledTask -TaskName $taskName
$ok=$false;$confirmed='';$lastState='unknown';$lastResult=-1
for($n=0;$n -lt 90;$n++){
    Start-Sleep -Seconds 2
    $firstState=(Get-ScheduledTask -TaskName $taskName).State
    $info=Get-ScheduledTaskInfo -TaskName $taskName
    $lastState=(Get-ScheduledTask -TaskName $taskName).State;$lastResult=$info.LastTaskResult
    if($firstState -ne 'Ready' -or $lastState -ne 'Ready' -or $info.LastRunTime -lt $started -or $lastResult -ne 0){$confirmed='';continue}
    try{$latest=Get-Content -LiteralPath (Join-Path $root 'control\last-backup.json') -Raw|ConvertFrom-Json}catch{$confirmed='';continue}
    if($latest.sha256 -eq $backup.sha256 -or -not $latest.integrity_verified){$confirmed='';continue}
    if($confirmed -cne $latest.sha256){$confirmed=$latest.sha256;continue}
    if((Get-FileHash -LiteralPath $latest.backup).Hash -ine $latest.sha256){throw 'Fixed launcher scheduled backup checksum differs.'}
    $ok=$true;break
}
if(-not $ok){throw "Fixed launcher scheduled backup failed (state $lastState, result $lastResult)."}
Write-Host 'PASS future scheduled backup follows committed manager through stable launcher.'
& (Join-Path $dist 'deployment\windows\Remove-PosLab.ps1') -InstallRoot $root -ExpectedServicePrefix $prefix -ConfirmRemoveLab -DiscardTrialData|Out-Null
if(Test-Path -LiteralPath $root){throw 'Disposable manager installation not removed.'}
if(Test-Path -LiteralPath $centerLink){throw 'Owned maintenance shortcut not removed.'}
[IO.File]::WriteAllText((Join-Path $Lab 'pos50-evidence.json'),(@{initial_manager=1;updated_manager=2;manager_1_archive_bytes=$metadata.manager_1_bytes;manager_2_archive_bytes=$metadata.manager_2_bytes;manager_corrupt_denied=$true;interrupted_manager_retained=$true;application_requires_manager_2=$true;gateway_native_resume=$true;scheduled_backup_fixed_launcher=$true;isolated_uninstall=$true}|ConvertTo-Json),[Text.UTF8Encoding]::new($false))
