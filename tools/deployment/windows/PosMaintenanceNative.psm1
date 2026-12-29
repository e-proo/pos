#Requires -Version 5.1
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
Import-Module (Join-Path $PSScriptRoot 'PosNative.psm1')
Import-Module (Join-Path $PSScriptRoot 'PosLanNative.psm1')
function Get-PosMaintenanceInstall([string]$InstallRoot,[switch]$AllowPendingUpdate,[switch]$AllowRuntimePending){
    $i=Get-PosLanInstall $InstallRoot -AllowPendingUpdate:$AllowPendingUpdate -AllowRuntimePending:$AllowRuntimePending
    # Gate is admin-writable, read-only to Apache. Never restart an interrupted update blindly.
    [pscustomobject]@{root=$i.root;state=$i.state;httpd=$i.httpd;php=$i.php;php_ini=$i.php_ini;apache_config=$i.apache_config;env_file=$i.env_file;gate=(Join-Path $i.root 'config\apache\update-block.flag');log=(Join-Path $i.root 'logs\installer\maintenance.log');client=(Join-Path $i.root 'runtime\mariadb\bin\mariadb.exe');dump=(Join-Path $i.root 'runtime\mariadb\bin\mariadb-dump.exe');root_client=(Join-Path $i.root 'config\admin\root-client.ini');key=(Join-Path $i.root 'config\admin\backup.key')}
}
function Invoke-PosSql([object]$I,[string]$Sql,[string]$Options='',[string]$Database='',[int]$Timeout=120){
    if(-not $Options){$Options=$I.root_client};$a=@("--defaults-file=$Options",'--batch','--skip-column-names','--connect-timeout=7');if($Database){if($Database -cnotmatch '^pos_[a-z0-9_]{1,55}$'){throw 'Invalid isolated database name.'};$a+=@("--database=$Database")}
    (Invoke-PosNative -Exe $I.client -Arguments $a -InputText $Sql -TimeoutSeconds $Timeout -LogFile $I.log).Output.Trim()
}
function Get-PosOpenShiftCount([object]$I){
    $db=[string]$I.state.database;if($db -cnotmatch '^pos_[a-z0-9_]{1,55}$'){throw 'Invalid installed database name.'}
    [int](Invoke-PosSql $I 'SELECT COUNT(*) FROM ospos_pos_cash_shifts WHERE closed_at IS NULL;' '' $db)
}
function Close-PosForMaintenance([object]$I,[string]$Transaction){
    if(Test-Path -LiteralPath $I.gate){throw 'Existing maintenance gate: recover the previous operation first.'}
    $conf=[IO.File]::ReadAllText($I.apache_config)
    if($conf -notmatch 'update-block\.flag'){throw 'This installation has no verified maintenance gate. Upgrade its installer/configuration first.'}
    if((Get-PosOpenShiftCount $I) -ne 0){throw 'Cash shifts are open; close them before maintenance.'}
    Write-PosLanRecord $I.gate @{transaction=$Transaction;since=[DateTime]::UtcNow.ToString('o')}
    Set-Service -Name $I.state.apache_service -StartupType Manual
    Stop-Service -Name $I.state.apache_service
    if((Get-Service -Name $I.state.apache_service).Status -ne 'Stopped'){throw 'Apache did not stop.'}
    if((Get-PosOpenShiftCount $I) -ne 0){throw 'A shift opened during shutdown; do not copy inconsistent business data.'}
}
function Open-PosAfterMaintenance([object]$I){
    # Service starts with the maintenance marker still present. A failed restart must not reopen traffic.
    Start-Service -Name $I.state.apache_service
    if((Get-Service -Name $I.state.apache_service).Status -ne 'Running'){throw 'Apache could not restart after maintenance.'}
    Set-Service -Name $I.state.apache_service -StartupType Automatic
    if(Test-Path -LiteralPath $I.gate){Remove-Item -LiteralPath $I.gate -Force}
}
function New-PosMaintenanceBackup([object]$I,[string]$Work,[string]$Manager,[switch]$KeepRestoreStage){
    if(-not(Test-Path -LiteralPath $I.key -PathType Leaf)){throw 'Recovery key missing; initialize and store offline copy first.'}
    if((Get-Service -Name $I.state.apache_service).Status -ne 'Stopped'){throw 'Web writes must be stopped for the full snapshot.'}
    $dbOut=Join-Path $Work 'database-snapshots';[void](New-Item -ItemType Directory -Path $dbOut)
    $db=(Invoke-PosNative -Exe $I.php -Arguments @('-c',$I.php_ini,(Join-Path $Manager 'pos-backup.php'),'capture',$I.dump,$I.root_client,$I.state.database,$dbOut) -LogFile $I.log -TimeoutSeconds 1800).Output|ConvertFrom-Json
    $backup=(Invoke-PosNative -Exe $I.php -Arguments @('-c',$I.php_ini,(Join-Path $Manager 'pos-full-backup.php'),'capture',$I.root,$db.snapshot,(Join-Path $I.root 'backups'),$I.key) -LogFile $I.log -TimeoutSeconds 1800).Output|ConvertFrom-Json
    if(-not $backup.integrity_verified){throw 'Encrypted backup did not verify.'}
    $restore=$null
    if($KeepRestoreStage){$path=Join-Path $Work 'recovery';$restore=(Invoke-PosNative -Exe $I.php -Arguments @('-c',$I.php_ini,(Join-Path $Manager 'pos-full-backup.php'),'restore-stage',$backup.backup,$I.key,$path) -LogFile $I.log -TimeoutSeconds 1800).Output|ConvertFrom-Json}
    # Delete only the staging snapshot created inside this transaction; encrypted backup remains.
    if($db.snapshot -like "$dbOut\*"){Remove-Item -LiteralPath $db.snapshot -Recurse -Force}
    [pscustomobject]@{ backup=$backup; restore=$restore }
}
Export-ModuleMember -Function Get-PosMaintenanceInstall,Invoke-PosSql,Get-PosOpenShiftCount,Close-PosForMaintenance,Open-PosAfterMaintenance,New-PosMaintenanceBackup
# Gateway credentials are machine-protected, never in POS .env, arguments,
# backups, logs or sales requests. Caller is the verified administrative launcher.
function Assert-PosGatewayPath([string]$Path){
    if(-not ([Security.Principal.WindowsPrincipal]::new([Security.Principal.WindowsIdentity]::GetCurrent())).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)){throw 'Gateway maintenance requires administrator rights.'}
    $item=Get-Item -LiteralPath $Path -Force
    if($item.Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'Gateway protected path is a link.'}
    $acl=Get-Acl -LiteralPath $item.FullName
    $owner=$acl.GetOwner([Security.Principal.SecurityIdentifier]).Value
    $current=[Security.Principal.WindowsIdentity]::GetCurrent()
    if($owner -notin @('S-1-5-18','S-1-5-32-544',$current.User.Value)){throw 'Untrusted owner of gateway path.'}
    foreach($rule in $acl.GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier])){
        if($rule.AccessControlType -eq 'Allow' -and $rule.IdentityReference.Value -notin @('S-1-5-18','S-1-5-32-544')){throw 'Gateway credentials require Administrators/SYSTEM-only ACL.'}
    }
}
# Backward-compatible transport through the fixed R7 ScheduleBackup action.
# A plain HH:mm remains legacy create-only. Explicit forms never evaluate text.
function ConvertTo-PosBackupSchedule([string]$Value){
    $days=@('Sunday','Monday','Tuesday','Wednesday','Thursday','Friday','Saturday')
    $timePattern='(?:[01][0-9]|2[0-3]):[0-5][0-9]'
    if($Value -ceq 'disable'){return [pscustomobject]@{mode='disable';time='';days=@();replace=$true}}
    if($Value -cmatch ('^'+$timePattern+'$')){return [pscustomobject]@{mode='daily';time=$Value;days=@();replace=$false}}
    if($Value -cmatch ('^daily:('+$timePattern+')$')){return [pscustomobject]@{mode='daily';time=$Matches[1];days=@();replace=$true}}
    if($Value -cmatch ('^(weekly|custom):('+$timePattern+'):([A-Za-z,]+)$')){
        $mode=$Matches[1];$time=$Matches[2];$selected=@($Matches[3].Split(','))
        if(@($selected|Where-Object{$_ -cnotin $days}).Count -or @($selected|Select-Object -Unique).Count -ne $selected.Count -or ($mode -ceq 'weekly' -and $selected.Count -ne 1) -or ($mode -ceq 'custom' -and ($selected.Count -lt 2 -or $selected.Count -gt 7))){throw 'Invalid backup schedule weekdays.'}
        return [pscustomobject]@{mode=$mode;time=$time;days=@($days|Where-Object{$_ -cin $selected});replace=$true}
    }
    throw 'Invalid backup schedule specification.'
}
function Get-PosBackupTaskDefinition([object]$I){
    $script=Join-Path $I.root 'management\windows\Invoke-PosFullBackup.ps1';$backupAction=''
    $descriptor=Join-Path $I.root 'control\update-trust.json'
    if(Test-Path -LiteralPath $descriptor){
        Assert-PosGatewayPath $descriptor
        $d=[IO.File]::ReadAllText($descriptor)|ConvertFrom-Json
        if($d.PSObject.Properties['manager_release']){$script=Join-Path $I.root 'bootstrap\windows\Invoke-PosMaintenance.ps1';$backupAction=' -Action Backup'}
    }
    Assert-PosGatewayPath $script
    [pscustomobject]@{name=$I.state.apache_service+'-FullBackup';execute="$env:SystemRoot\System32\WindowsPowerShell\v1.0\powershell.exe";arguments=('-NoProfile -NonInteractive -ExecutionPolicy RemoteSigned -File "'+$script+'" -InstallRoot "'+$I.root+'"'+$backupAction+' -Scheduled')}
}
function Get-PosBackupOwnedTask([object]$Definition){
    $tasks=@(Get-ScheduledTask -TaskPath '\' -ErrorAction Stop|Where-Object{$_.TaskName -ceq $Definition.name})
    if(-not $tasks.Count){return $null}
    if($tasks.Count -ne 1){throw 'Ambiguous scheduled backup task.'}
    $task=$tasks[0];$actions=@($task.Actions)
    if($task.TaskPath -cne '\' -or $actions.Count -ne 1 -or -not $actions[0].PSObject.Properties['Execute'] -or -not $actions[0].PSObject.Properties['Arguments'] -or $actions[0].Execute -ine $Definition.execute -or $actions[0].Arguments -cne $Definition.arguments -or ($actions[0].PSObject.Properties['WorkingDirectory'] -and $actions[0].WorkingDirectory) -or $task.Principal.UserId -notin @('SYSTEM','NT AUTHORITY\SYSTEM','S-1-5-18') -or [string]$task.Principal.RunLevel -ne 'Highest' -or [string]$task.Settings.MultipleInstances -ne 'IgnoreNew'){
        throw 'Existing scheduled task is not the approved POS backup. Do not overwrite it.'
    }
    $task
}
function Get-PosBackupTaskPattern([object]$Task){
    $triggers=@($Task.Triggers)
    if($triggers.Count -ne 1){throw 'Unsupported existing backup trigger.'}
    $trigger=$triggers[0];$kind=[string]$trigger.CimClass.CimClassName
    $time=([DateTime]::Parse([string]$trigger.StartBoundary,[Globalization.CultureInfo]::InvariantCulture)).ToString('HH:mm',[Globalization.CultureInfo]::InvariantCulture)
    if($kind -ceq 'MSFT_TaskDailyTrigger' -and $trigger.DaysInterval -eq 1){return [pscustomobject]@{mode='daily';time=$time;days=@()}}
    if($kind -ceq 'MSFT_TaskWeeklyTrigger' -and $trigger.WeeksInterval -eq 1){
        $mask=[int]$trigger.DaysOfWeek
        if($mask -lt 1 -or $mask -gt 127){throw 'Invalid existing weekly backup trigger.'}
        $days=@('Sunday','Monday','Tuesday','Wednesday','Thursday','Friday','Saturday');$selected=@(for($n=0;$n -lt 7;$n++){if($mask -band (1 -shl $n)){$days[$n]}})
        return [pscustomobject]@{mode=$(if($selected.Count -eq 1){'weekly'}else{'custom'});time=$time;days=$selected}
    }
    throw 'Unsupported existing backup trigger.'
}
function Get-PosBackupScheduleStatus([object]$I){
    $definition=Get-PosBackupTaskDefinition $I
    $task=Get-PosBackupOwnedTask $definition
    $result=[ordered]@{state='backup_schedule_status';configured=$false;enabled=$false;mode='';time='';days=@();next_run_utc=$null;last_run_utc=$null;last_outcome='not_run'}
    if(-not $task){return [pscustomobject]$result}
    $pattern=Get-PosBackupTaskPattern $task;$info=Get-ScheduledTaskInfo -TaskName $definition.name -TaskPath '\'
    # Scheduler properties are separate reads; never interpret Ready/0 alone as a verified backup.
    $again=Get-PosBackupOwnedTask $definition
    if(-not $again){throw 'Scheduled backup changed during inspection.'}
    $result.configured=$true;$result.enabled=[bool]$again.Settings.Enabled
    $result.mode=$pattern.mode;$result.time=$pattern.time;$result.days=@($pattern.days)
    if($result.enabled -and $info.NextRunTime -gt [DateTime]::Now.AddMinutes(-1)){$result.next_run_utc=$info.NextRunTime.ToUniversalTime().ToString('o')}
    if($info.LastRunTime.Year -ge 2000){
        $result.last_run_utc=$info.LastRunTime.ToUniversalTime().ToString('o');$result.last_outcome='unconfirmed'
        if([string]$task.State -in @('Running','Queued') -or [string]$again.State -in @('Running','Queued')){$result.last_outcome='running'}
        else{
            try{
                $path=Join-Path $I.root 'control\last-scheduled-backup.json';Assert-PosGatewayPath $path
                $file=Get-Item -LiteralPath $path -Force
                if($file.PSIsContainer -or $file.Length -gt 1024){throw 'Invalid schedule receipt.'}
                $receipt=[IO.File]::ReadAllText($path)|ConvertFrom-Json
                $start=[DateTimeOffset]::Parse([string]$receipt.started_utc);$end=[DateTimeOffset]::Parse([string]$receipt.completed_utc)
                if($receipt.format -eq 1 -and $receipt.state -cin @('verified','deferred_open_shift','deferred_busy','failed') -and $end -ge $start -and $start.UtcDateTime -ge $info.LastRunTime.ToUniversalTime().AddSeconds(-3) -and $start.UtcDateTime -le $info.LastRunTime.ToUniversalTime().AddMinutes(2) -and $end.UtcDateTime -le [DateTime]::UtcNow.AddSeconds(3)){$result.last_outcome=if($receipt.state -ceq 'verified' -and $info.LastTaskResult -ne 0){'unconfirmed'}else{[string]$receipt.state}}
            }catch{}
        }
    }
    [pscustomobject]$result
}
function Write-PosScheduledBackupReceipt([string]$Root,[DateTime]$Started,[ValidateSet('verified','deferred_open_shift','deferred_busy','failed')][string]$State){
    $control=Join-Path $Root 'control';Assert-PosGatewayPath $control
    $path=Join-Path $control 'last-scheduled-backup.json';$tmp=Join-Path $control ('.schedule-'+[guid]::NewGuid().ToString('N'))
    try{
        Write-PosLanRecord $tmp @{format=1;started_utc=$Started.ToUniversalTime().ToString('o');completed_utc=[DateTime]::UtcNow.ToString('o');state=$State};Assert-PosGatewayPath $tmp
        if(Test-Path -LiteralPath $path){Assert-PosGatewayPath $path;[IO.File]::Replace($tmp,$path,[NullString]::Value)}else{[IO.File]::Move($tmp,$path)}
    }finally{if(Test-Path -LiteralPath $tmp){Remove-Item -LiteralPath $tmp -Force}}
}
Export-ModuleMember -Function ConvertTo-PosBackupSchedule,Get-PosBackupTaskDefinition,Get-PosBackupOwnedTask,Get-PosBackupTaskPattern,Get-PosBackupScheduleStatus,Write-PosScheduledBackupReceipt
function Test-PosOnlineBackupSupported([object]$I,[string]$Manager){
    $release=Join-Path (Join-Path $I.root 'releases') $I.state.release
    $marker=Join-Path $release 'app\Config\PosOnlineBackupContract.json'
    if(-not(Test-Path -LiteralPath $marker -PathType Leaf) -or -not(Test-Path -LiteralPath (Join-Path $release '.pos-package-envelope.json') -PathType Leaf)){return $false}
    # The app can read these inputs, but only administrators/SYSTEM may
    # mutate them. The PHP verifier additionally checks the journal, signed
    # manifest and exact protocol files. Never execute application PHP as admin.
    $writeMask=[Security.AccessControl.FileSystemRights]::WriteData -bor [Security.AccessControl.FileSystemRights]::AppendData -bor [Security.AccessControl.FileSystemRights]::WriteExtendedAttributes -bor [Security.AccessControl.FileSystemRights]::WriteAttributes -bor [Security.AccessControl.FileSystemRights]::Delete -bor [Security.AccessControl.FileSystemRights]::DeleteSubdirectoriesAndFiles -bor [Security.AccessControl.FileSystemRights]::ChangePermissions -bor [Security.AccessControl.FileSystemRights]::TakeOwnership
    foreach($path in @($release,(Join-Path $release 'app'),(Join-Path $release 'app\Config'),(Join-Path $release 'app\Controllers'),(Join-Path $release 'app\Libraries'),(Join-Path $release '.pos-package-envelope.json'),(Join-Path $release '.pos-file-manifest.json'),$marker,(Join-Path $release 'app\Controllers\Items.php'),(Join-Path $release 'app\Controllers\Config.php'),(Join-Path $release 'app\Libraries\SafeMedia.php'),(Join-Path $release 'app\Libraries\OnlineBackupMediaLock.php'),(Split-Path -Parent $I.env_file),$I.env_file)){
        $item=Get-Item -LiteralPath $path -Force
        if($item.Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'Online backup protected path is a link.'}
        foreach($rule in (Get-Acl -LiteralPath $item.FullName).GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier])){
            if($rule.AccessControlType -eq 'Allow' -and $rule.IdentityReference.Value -notin @('S-1-5-18','S-1-5-32-544') -and ($rule.FileSystemRights -band $writeMask)){throw 'Online backup contract path is writable by the application.'}
        }
    }
    $proof=(Invoke-PosNative -Exe $I.php -Arguments @('-c',$I.php_ini,(Join-Path $Manager 'pos-full-backup.php'),'online-contract',$I.root) -TimeoutSeconds 30).Output|ConvertFrom-Json
    if($proof.supported -isnot [bool] -or -not $proof.supported){throw 'Online backup contract not confirmed.'}
    $true
}
Export-ModuleMember -Function Test-PosOnlineBackupSupported
# Persistent, bounded, administrator-only diagnostic records. Never serialize raw
# exceptions, command arguments, URLs, paths, credentials or financial data.
function Get-PosCenterSupportCode([Exception]$ErrorObject){
    $rules=[ordered]@{
        archive_range_length='Invalid download range or length\.'; archive_digest='Download digest mismatch|Cached gateway bytes do not match';
        archive_interrupted='Download interrupted|Download time limit'; archive_size='Download exceeds declared size|Invalid partial download size';
        delivery_inventory='Exact regular application delivery files required|Exact runtime delivery inventory|Exact manager delivery inventory';
        delivery_copy='Delivery copy changed|Previously downloaded delivery changed|Existing delivery differs';
        native_php_failed='php\.exe failed \(exit [0-9]+\)'; native_timeout='Native program timed out';
        gateway_access_denied='Update gateway authorization denied'; gateway_authorization='Download authorization unavailable|Grant differs from requested artifact|Invalid grant path';
        compatibility='compatible|schema|catalog|replay|manager version'; capacity='space|disk';
        permission='administrator|access|lock|being used'; pending='maintenance|recover|pending';
        network='timeout|unavailable|connection'; open_shift='shift|وردية'
    }
    for($e=$ErrorObject;$e;$e=$e.InnerException){foreach($k in $rules.Keys){if($e.Message -match $rules[$k]){return [string]$k}}}
    'unknown_failure'
}
function Get-PosCenterActionErrorText([string]$Message,[string]$Code=''){
    if($Code -ceq 'gateway_access_denied'){return 'صلاحية التحديث عبر الإنترنت غير متاحة لهذا الجهاز. تواصل مع الدعم؛ البيع المحلي مستمر دون تأثر.'}
    switch -Regex ($Message){
        'shift|وردية'{'أغلق جميع الورديات أولًا ثم حدّث الحالة.';break}
        'space|disk'{'المساحة غير كافية للتحديث. حرّر مساحة ثم أعد المحاولة.';break}
        'changed|catalog|replay|compatib|schema|manager version'{'الإصدار غير متاح أو غير متوافق. أعد الفحص وتواصل مع الدعم عند استمرار المشكلة.';break}
        'interrupted|timeout|unavailable|connection'{'انقطع الاتصال أو لم يستجب الخادم. يمكنك إعادة المحاولة أو متابعة التنزيل من حيث توقف.';break}
        'maintenance|recover|pending'{'تحتاج العملية إلى مراجعة أو استرداد من المسؤول. لا تعِد التثبيت يدويًا.';break}
        'access|administrator|lock|being used'{'العملية غير متاحة الآن. تأكد من صلاحيات المسؤول وعدم وجود صيانة أخرى.';break}
        default{'تعذر إكمال العملية بأمان. حدّث الحالة أو أرسل تقرير الدعم.'}
    }
}
function Set-PosCenterGatewayDenial([hashtable]$State){
    # Clear only the in-memory online selection; no package, credential,
    # backup or store data is removed and USB import remains available.
    $State.gatewayDenied=$true;$State.offer=$null;$State.delivery=$null;$State.verify=$null;$State.offers=@()
}
function Get-PosCenterSupportDirectory([string]$Root,[switch]$Create){
    $control=Join-Path $Root 'control';Assert-PosGatewayPath $control
    $dir=Join-Path $control 'support-events'
    if(-not(Test-Path -LiteralPath $dir)){if(-not $Create){return $null};[void](New-Item -ItemType Directory -Path $dir -ErrorAction Stop)}
    Assert-PosGatewayPath $dir
    if(-not (Get-Item -LiteralPath $dir -Force).PSIsContainer){throw 'Protected support directory invalid.'}
    $dir
}
function Write-PosCenterSupportEvent([string]$Root,[string]$Id,[string]$Operation,[string]$State,[string]$Code){
    try{
        if($Id -cnotmatch '^[a-f0-9]{32}$' -or $Operation -cnotin @('CenterStatus','Check','Download','Import','Apply','RuntimeApply','RuntimeRecover','RecoverManager','ResumeLan','ManagerUpdate','Enroll','RotateCredential','Backup','ScheduleBackup') -or $State -cnotin @('started','done','failed','cancelled','attention') -or $Code -cnotin @('none','archive_range_length','archive_digest','archive_interrupted','archive_size','delivery_inventory','delivery_copy','native_php_failed','native_timeout','gateway_access_denied','gateway_authorization','compatibility','capacity','permission','pending','network','open_shift','unknown_failure','start_failed','unconfirmed_result','not_connected','aborted','restart_required')){return $false}
        $dir=Get-PosCenterSupportDirectory $Root -Create
        $time=[DateTime]::UtcNow
        $name=$time.ToString('yyyyMMddHHmmssfffffff',[Globalization.CultureInfo]::InvariantCulture)+'-'+[guid]::NewGuid().ToString('N')+'.json'
        $path=Join-Path $dir $name;$tmp=Join-Path $dir ('.new-'+[guid]::NewGuid().ToString('N'))
        $record=[ordered]@{format=1;time_utc=$time.ToString('o');operation_id=$Id;operation=$Operation;state=$State;code=$Code}
        $bytes=[Text.Encoding]::UTF8.GetBytes(($record|ConvertTo-Json -Compress))
        try{
            $f=[IO.File]::Open($tmp,[IO.FileMode]::CreateNew,[IO.FileAccess]::Write,[IO.FileShare]::None)
            try{$f.Write($bytes,0,$bytes.Length);$f.Flush($true)}finally{$f.Dispose()}
            Assert-PosGatewayPath $tmp;[IO.File]::Move($tmp,$path);Assert-PosGatewayPath $path
        }finally{if(Test-Path -LiteralPath $tmp){Remove-Item -LiteralPath $tmp -Force}}
        # Bound disk use. Only files matching our exact diagnostic naming pattern
        # inside the verified ACL are eligible; never touch other control data.
        $all=@(Get-ChildItem -LiteralPath $dir -File -Force|Where-Object{$_.Name -cmatch '^[0-9]{21}-[a-f0-9]{32}\.json$'}|Sort-Object Name -Descending)
        foreach($old in @($all|Select-Object -Skip 256)){Assert-PosGatewayPath $old.FullName;Remove-Item -LiteralPath $old.FullName -Force}
        $true
    }catch{$false}
}
function Read-PosCenterSupportEvents([string]$Root,[ValidateRange(1,256)][int]$Limit=128){
    try{
        $dir=Get-PosCenterSupportDirectory $Root;if(-not $dir){return}
        foreach($f in @(Get-ChildItem -LiteralPath $dir -File -Force|Where-Object{$_.Name -cmatch '^[0-9]{21}-[a-f0-9]{32}\.json$' -and $_.Length -ge 40 -and $_.Length -le 1024}|Sort-Object Name -Descending|Select-Object -First $Limit)){
            try{
                Assert-PosGatewayPath $f.FullName;$v=[IO.File]::ReadAllText($f.FullName)|ConvertFrom-Json
                if($v.format -ne 1 -or $v.operation_id -cnotmatch '^[a-f0-9]{32}$' -or $v.time_utc -cnotmatch '^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{7}Z$' -or $v.operation -cnotin @('CenterStatus','Check','Download','Import','Apply','RuntimeApply','RuntimeRecover','RecoverManager','ResumeLan','ManagerUpdate','Enroll','RotateCredential','Backup','ScheduleBackup') -or $v.state -cnotin @('started','done','failed','cancelled','attention') -or $v.code -cnotin @('none','archive_range_length','archive_digest','archive_interrupted','archive_size','delivery_inventory','delivery_copy','native_php_failed','native_timeout','gateway_access_denied','gateway_authorization','compatibility','capacity','permission','pending','network','open_shift','unknown_failure','start_failed','unconfirmed_result','not_connected','aborted','restart_required')){continue}
                [pscustomobject]@{format=1;time_utc=[string]$v.time_utc;operation_id=[string]$v.operation_id;operation=[string]$v.operation;state=[string]$v.state;code=[string]$v.code}
            }catch{}
        }
    }catch{}
}

# Preserve the most recent sanitized failure even if ordinary status refreshes
# have pushed it out of the shorter recent-events list. Disk retention remains
# bounded to 256 approved event files; no raw message or private details added.
function Get-PosCenterSupportSnapshot([string]$Root){
    $retained=@(Read-PosCenterSupportEvents $Root -Limit 256)
    $failure=@($retained|Where-Object{$_.state -ceq 'failed'}|Select-Object -First 1)
    $lastFailure=$null;if($failure.Count){$lastFailure=$failure[0]}
    [pscustomobject]@{last_failure=$lastFailure;recent_events=@($retained|Select-Object -First 128)}
}

function New-PosGatewayToken{
    $bytes=New-Object byte[] 32;$rng=[Security.Cryptography.RandomNumberGenerator]::Create()
    try{$rng.GetBytes($bytes);([BitConverter]::ToString($bytes)).Replace('-','').ToLowerInvariant()}finally{$rng.Dispose();[Array]::Clear($bytes,0,$bytes.Length)}
}
function Get-PosGatewayDigest([string]$Value){
    $sha=[Security.Cryptography.SHA256]::Create();$bytes=[Text.Encoding]::UTF8.GetBytes($Value)
    try{([BitConverter]::ToString($sha.ComputeHash($bytes))).Replace('-','').ToLowerInvariant()}finally{$sha.Dispose();[Array]::Clear($bytes,0,$bytes.Length)}
}
function Test-PosGatewayOrigin([string]$Origin){
    $u=$null
    if(-not [Uri]::TryCreate($Origin,[UriKind]::Absolute,[ref]$u) -or $u.Scheme -cne 'https' -or $u.UserInfo -or $u.Query -or $u.Fragment -or $u.AbsolutePath -cne '/' -or $Origin -cne $u.GetLeftPart([UriPartial]::Authority)){throw 'An exact HTTPS update origin is required.'}
    $u.GetLeftPart([UriPartial]::Authority)
}
function Write-PosGatewayIdentity([string]$Root,[object]$Identity){
    Add-Type -AssemblyName System.Security
    $control=Join-Path $Root 'control';Assert-PosGatewayPath $control
    $path=Join-Path $control 'gateway-identity.dpapi';if(Test-Path -LiteralPath $path){Assert-PosGatewayPath $path}
    $plain=[Text.Encoding]::UTF8.GetBytes(($Identity|ConvertTo-Json -Compress -Depth 4))
    $tmp=Join-Path $control ('.gateway-'+[guid]::NewGuid().ToString('N'))
    try{
        $blob=[Security.Cryptography.ProtectedData]::Protect($plain,[Text.Encoding]::UTF8.GetBytes('POS gateway identity v1'),[Security.Cryptography.DataProtectionScope]::LocalMachine)
        $f=[IO.File]::Open($tmp,[IO.FileMode]::CreateNew,[IO.FileAccess]::Write,[IO.FileShare]::None)
        try{$f.Write($blob,0,$blob.Length);$f.Flush($true)}finally{$f.Dispose()}
        Assert-PosGatewayPath $tmp
        if(Test-Path -LiteralPath $path){[IO.File]::Replace($tmp,$path,[NullString]::Value)}else{[IO.File]::Move($tmp,$path)}
        Assert-PosGatewayPath $path
    }finally{[Array]::Clear($plain,0,$plain.Length);if(Test-Path -LiteralPath $tmp){Remove-Item -LiteralPath $tmp -Force}}
}
function Read-PosGatewayIdentity([string]$Root){
    Add-Type -AssemblyName System.Security
    $control=Join-Path $Root 'control';Assert-PosGatewayPath $control
    $path=Join-Path $control 'gateway-identity.dpapi';if(-not(Test-Path -LiteralPath $path)){return $null}
    Assert-PosGatewayPath $path
    if((Get-Item -LiteralPath $path).Length -gt 65536){throw 'Gateway identity unreadable.'}
    $plain=[Security.Cryptography.ProtectedData]::Unprotect([IO.File]::ReadAllBytes($path),[Text.Encoding]::UTF8.GetBytes('POS gateway identity v1'),[Security.Cryptography.DataProtectionScope]::LocalMachine)
    try{
        $v=[Text.Encoding]::UTF8.GetString($plain)|ConvertFrom-Json
        [void](Test-PosGatewayOrigin $v.origin)
        if($v.format -ne 1 -or ($v.token -and $v.token -cnotmatch '^[a-f0-9]{64}$') -or ($v.pending -and $v.pending -cnotmatch '^[a-f0-9]{64}$') -or (-not $v.token -and -not $v.pending)){throw 'Gateway credential record invalid.'}
        $v
    }finally{[Array]::Clear($plain,0,$plain.Length)}
}
function New-PosGatewayRequest([string]$Origin,[string]$Path,[string]$Method,[string]$Token){
    $origin=Test-PosGatewayOrigin $Origin
    if($Path -cnotmatch '^/v1/private/(check|grants|enroll|rotate|download/[a-f0-9]{64})$'){throw 'Unapproved gateway path.'}
    $request=[Net.HttpWebRequest]::Create($origin+$Path)
    $request.Method=$Method;$request.AllowAutoRedirect=$false;$request.Timeout=30000;$request.ReadWriteTimeout=30000
    $request.UseDefaultCredentials=$false;$request.PreAuthenticate=$false;$request.AutomaticDecompression=[Net.DecompressionMethods]::None
    $request.Proxy=$null
    if($Token){if($Token -cnotmatch '^[a-f0-9]{64}$'){throw 'Invalid gateway credential.'};$request.Headers['Authorization']='Bearer '+$Token}
    $request
}
function Invoke-PosGatewayJson([string]$Origin,[string]$Path,[string]$Token,[object]$Body){
    $request=New-PosGatewayRequest $Origin $Path 'POST' $Token
    $bytes=[Text.Encoding]::UTF8.GetBytes(($Body|ConvertTo-Json -Compress -Depth 5))
    $request.ContentType='application/json';$request.ContentLength=$bytes.Length
    $resp=$null
    try{
        $stream=$request.GetRequestStream()
        try{$stream.Write($bytes,0,$bytes.Length)}finally{$stream.Dispose()}
        $resp=$request.GetResponse()
        if([int]$resp.StatusCode -notin @(200,201)){throw 'Unexpected gateway status.'}
        if($resp.ContentLength -gt 1048576){throw 'Gateway metadata too large.'}
        $inStream=$resp.GetResponseStream();$buffer=New-Object byte[] 8192;$output=New-Object IO.MemoryStream
        try{
            while(($n=$inStream.Read($buffer,0,$buffer.Length)) -gt 0){if($output.Length+$n -gt 1048576){throw 'Gateway metadata too large.'};$output.Write($buffer,0,$n)}
            [pscustomobject]@{status=[int]$resp.StatusCode;data=([Text.Encoding]::UTF8.GetString($output.ToArray())|ConvertFrom-Json)}
        }finally{$inStream.Dispose();$output.Dispose()}
    }catch [Net.WebException]{
        if($_.Exception.Response){$status=[int]$_.Exception.Response.StatusCode;$_.Exception.Response.Dispose();if($status -in @(400,401,403,404,409,429,503)){return [pscustomobject]@{status=$status;data=$null}}}
        throw 'Update gateway connection unavailable; POS remains local.'
    }catch{throw 'Invalid or unavailable gateway response.'}finally{[Array]::Clear($bytes,0,$bytes.Length);if($resp){$resp.Dispose()}}
}
# HTTP denial is not a transport outage: never disclose provider details,
# change the local credential, or affect sale/runtime service availability.
function Assert-PosGatewayAuthorizationStatus([int]$Status,[int]$Expected){
    if($Status -eq $Expected){return}
    if($Status -in @(401,403)){throw 'Update gateway authorization denied; POS remains local.'}
    throw 'Update gateway response unavailable; POS remains local.'
}
function Resolve-PosGatewayIdentity([string]$Root,[object]$Identity){
    if(-not $Identity){return $null}
    if($Identity.pending){
        $r=Invoke-PosGatewayJson $Identity.origin '/v1/private/check' $Identity.pending @{}
        if($r.status -eq 200){
            $Identity.token=$Identity.pending;$Identity.pending='';$Identity.device=[string]$r.data.device
            Write-PosGatewayIdentity $Root $Identity
            return $Identity
        }
        if($r.status -ne 401){throw 'Pending credential could not be checked; retry when online.'}
    }
    if($Identity.token){return $Identity}
    $null
}
function Invoke-PosGatewayEnrollment([string]$Root,[string]$Origin,[Security.SecureString]$Code){
    $origin=Test-PosGatewayOrigin $Origin
    $old=Read-PosGatewayIdentity $Root
    if($old -and $old.origin -cne $origin){throw 'Existing gateway origin cannot be changed by enrollment.'}
    $current=Resolve-PosGatewayIdentity $Root $old
    if($current){$r=Invoke-PosGatewayJson $origin '/v1/private/check' $current.token @{};if($r.status -eq 200){return [pscustomobject]@{state='already_enrolled';device=$r.data.device}};if($r.status -ne 401){throw 'Could not check existing device.'}}
    if(-not $Code){$Code=Read-Host 'Activation code' -AsSecureString}
    $bstr=[Runtime.InteropServices.Marshal]::SecureStringToBSTR($Code)
    try{
        $plain=[Runtime.InteropServices.Marshal]::PtrToStringBSTR($bstr)
        if($plain -cnotmatch '^[a-f0-9]{64}$'){throw 'Invalid activation code.'}
        $token=if($old -and $old.pending){$old.pending}else{New-PosGatewayToken}
        $record=[pscustomobject]@{format=1;origin=$origin;token='';pending=$token;device=''}
        Write-PosGatewayIdentity $Root $record
        $r=Invoke-PosGatewayJson $origin '/v1/private/enroll' '' @{code=$plain;credential_sha256=(Get-PosGatewayDigest $token)}
        if($r.status -ne 201){throw 'Activation unavailable; retry or request a new code from support.'}
        $record.token=$token;$record.pending='';$record.device=[string]$r.data.device
        Write-PosGatewayIdentity $Root $record
        [pscustomobject]@{state='enrolled';device=$record.device;channel=$r.data.channel;expires=$r.data.expires}
    }finally{[Runtime.InteropServices.Marshal]::ZeroFreeBSTR($bstr);$plain=$null}
}
function Invoke-PosGatewayRotation([string]$Root){
    $i=Resolve-PosGatewayIdentity $Root (Read-PosGatewayIdentity $Root)
    if(-not $i){throw 'Device is not enrolled.'}
    $i.pending=New-PosGatewayToken;Write-PosGatewayIdentity $Root $i
    $r=Invoke-PosGatewayJson $i.origin '/v1/private/rotate' $i.token @{credential_sha256=(Get-PosGatewayDigest $i.pending)}
    if($r.status -in @(401,403)){Assert-PosGatewayAuthorizationStatus $r.status 200};if($r.status -ne 200){throw 'Credential rotation incomplete; retry check or contact support.'}
    $i.token=$i.pending;$i.pending='';$i.device=[string]$r.data.device;Write-PosGatewayIdentity $Root $i
    [pscustomobject]@{state='rotated';device=$i.device;expires=$r.data.expires}
}
function Receive-PosGatewayFile([string]$Root,[object]$Identity,[string]$Release,[object]$File){
    if($Release -cnotmatch '^[a-zA-Z0-9_-]{1,100}$' -or $File.name -cnotmatch '^(catalog\.json|p[0-9]{1,2}\.(package\.json|manifest\.json|zip))$' -or $File.sha -cnotmatch '^[a-f0-9]{64}$' -or ($File.bytes -isnot [int] -and $File.bytes -isnot [long]) -or [long]$File.bytes -lt 1 -or [long]$File.bytes -gt 1073741824){throw 'Invalid gateway file descriptor.'}
    $size=[long]$File.bytes;$sha=[string]$File.sha;$etag='"sha256-'+$sha+'"'
    $cache=Join-Path $Root 'control\gateway-cache';if(-not(Test-Path -LiteralPath $cache)){[void](New-Item -ItemType Directory -Path $cache)}
    Assert-PosGatewayPath $cache
    $target=Join-Path $cache ($sha+'.blob');$part=Join-Path $cache ($sha+'.part')
    if(Test-Path -LiteralPath $target){Assert-PosGatewayPath $target;if((Get-Item -LiteralPath $target).Length -ne $size -or (Get-FileHash -LiteralPath $target -Algorithm SHA256).Hash.ToLowerInvariant() -cne $sha){throw 'Cached gateway bytes do not match the digest.'};return $target}
    $offset=0
    if(Test-Path -LiteralPath $part){Assert-PosGatewayPath $part;$offset=(Get-Item -LiteralPath $part).Length;if($offset -gt $size){throw 'Invalid partial download size.'}}
    if($offset -lt $size){
        $drive=[IO.DriveInfo]::new([IO.Path]::GetPathRoot($cache));if($drive.AvailableFreeSpace -lt ($size-$offset+10485760)){throw 'Insufficient space for update download.'}
        $g=Invoke-PosGatewayJson $Identity.origin '/v1/private/grants' $Identity.token @{release=$Release;name=$File.name}
        Assert-PosGatewayAuthorizationStatus $g.status 201
        $grant=$g.data
        if($grant.sha256 -cne $sha -or [long]$grant.bytes -ne $size -or $grant.authorization -cnotmatch '^Bearer [a-f0-9]{64}$'){throw 'Grant differs from requested artifact.'}
        $origin=Test-PosGatewayOrigin $Identity.origin
        if(-not ([string]$grant.url).StartsWith($origin+'/',[StringComparison]::Ordinal)){throw 'Cross-origin download denied.'}
        $path=([string]$grant.url).Substring($origin.Length)
        if($path -cnotmatch '^/v1/private/download/[a-f0-9]{64}$'){throw 'Invalid grant path.'}
        $req=New-PosGatewayRequest $origin $path 'GET' (([string]$grant.authorization).Substring(7))
        if($offset){$req.AddRange($offset);$req.Headers['If-Range']=$etag}
        $resp=$null
        try{
            $resp=$req.GetResponse()
            $expected=$size-$offset
            if($resp.Headers['ETag'] -cne $etag -or $resp.ContentLength -ne $expected -or ($offset -and ([int]$resp.StatusCode -ne 206 -or $resp.Headers['Content-Range'] -cne ('bytes '+$offset+'-'+($size-1)+'/'+$size))) -or (-not $offset -and [int]$resp.StatusCode -ne 200)){throw 'Invalid download range or length.'}
            $stream=$resp.GetResponseStream();$f=[IO.File]::Open($part,[IO.FileMode]::OpenOrCreate,[IO.FileAccess]::Write,[IO.FileShare]::None)
            try{
                if($f.Length -ne $offset){throw 'Partial bytes changed.'};$f.Position=$offset
                $buf=New-Object byte[] 65536;$received=0L;$deadline=[DateTime]::UtcNow.AddMinutes(30)
                while(($n=$stream.Read($buf,0,$buf.Length)) -gt 0){if([DateTime]::UtcNow -gt $deadline){throw 'Download time limit; retry to resume.'};if($received+$n -gt $expected){throw 'Download exceeds declared size.'};$f.Write($buf,0,$n);$received+=$n}
                $f.Flush($true);if($received -ne $expected){throw 'Download interrupted; retry to resume.'}
            }finally{$f.Dispose();$stream.Dispose()}
        }catch [Net.WebException]{if($_.Exception.Response){$responseStatus=[int]$_.Exception.Response.StatusCode;$_.Exception.Response.Dispose();if($responseStatus -in @(401,403)){Assert-PosGatewayAuthorizationStatus $responseStatus 200}};throw 'Download interrupted; retry to resume.'}
        finally{if($resp){$resp.Dispose()}}
    }
    Assert-PosGatewayPath $part
    if((Get-Item -LiteralPath $part).Length -ne $size -or (Get-FileHash -LiteralPath $part -Algorithm SHA256).Hash.ToLowerInvariant() -cne $sha){Remove-Item -LiteralPath $part -Force;throw 'Download digest mismatch; retry from the beginning.'}
    [IO.File]::Move($part,$target);Assert-PosGatewayPath $target;$target
}
# Only byte counts are taken from partial files. The complete archive
# must still match its signed digest and every manifest entry before use.
function Get-PosGatewayRemainingBytes([string]$Root,[object]$File){
    $cache=Join-Path $Root 'control\gateway-cache';$sha=[string]$File.sha;$size=[long]$File.bytes
    if($sha -cnotmatch '^[a-f0-9]{64}$' -or $size -lt 1 -or $size -gt 1GB){throw 'Invalid signed download budget.'}
    $blob=Join-Path $cache ($sha+'.blob');$part=Join-Path $cache ($sha+'.part')
    if(Test-Path -LiteralPath $blob){Assert-PosGatewayPath $blob;if((Get-Item -LiteralPath $blob).Length -ne $size -or (Get-FileHash -LiteralPath $blob -Algorithm SHA256).Hash.ToLowerInvariant() -cne $sha){throw 'Cached gateway bytes do not match the signed digest.'};return 0L}
    if(Test-Path -LiteralPath $part){Assert-PosGatewayPath $part;$offset=[long](Get-Item -LiteralPath $part).Length;if($offset -gt $size){throw 'Invalid partial download size.'};return ($size-$offset)}
    return $size
}
function Get-PosGatewayDeliveryCopyBytes([string]$Root,[string]$EnvelopeSha,[string]$CatalogSha,[object]$File){
    if($EnvelopeSha -cnotmatch '^[a-f0-9]{64}$' -or $CatalogSha -cnotmatch '^[a-f0-9]{64}$' -or $File.sha -cnotmatch '^[a-f0-9]{64}$' -or [long]$File.bytes -lt 1 -or [long]$File.bytes -gt 1GB){throw 'Invalid signed delivery copy budget.'}
    $folder=Join-Path $Root ('control\gateway-cache\delivery-'+$EnvelopeSha+'-'+$CatalogSha)
    $zip=Join-Path $folder 'release.zip'
    if(Test-Path -LiteralPath $zip){
        Assert-PosGatewayPath $folder;Assert-PosGatewayPath $zip
        if((Get-Item -LiteralPath $zip).Length -ne $File.bytes -or (Get-FileHash -LiteralPath $zip -Algorithm SHA256).Hash.ToLowerInvariant() -cne $File.sha){throw 'Existing delivery differs from signed bytes.'}
        return 0L
    }
    [long]$File.bytes
}
function Get-PosReadOnlyRuntimeOffer([object]$I,[string]$Catalog,[string]$Package,[string]$Manifest,[long]$RemainingDownload=0,[long]$DeliveryCopy=0){
    # Fixed protected bootstrap, not a runtime supplied by a delivery.
    $modulePath=Join-Path $I.root 'bootstrap\windows\PosRuntimeNative.psm1';Assert-PosGatewayPath $modulePath
    $mod=Import-Module -Name $modulePath -PassThru
    $command=$mod.ExportedCommands['Get-PosRuntimeMetadataOffer']
    if(-not $command){throw 'Fixed maintenance bootstrap does not support signed runtime metadata.'}
    & $command $I $Catalog $Package $Manifest $RemainingDownload $DeliveryCopy
}
function Assert-PosRuntimeOfferCapacity([object]$Offer){
    if(-not $Offer.space.sufficient){throw "Insufficient disk space: required $($Offer.space.required_bytes), available $($Offer.space.available_bytes), shortfall $($Offer.space.shortfall_bytes) bytes. Free space and retry; no changes applied."}
}
function Confirm-PosRuntimeDelivery([object]$I,[string]$Manager,[string]$Folder){
    Assert-PosGatewayPath $Folder
    $names=@(Get-ChildItem -LiteralPath $Folder -Force|ForEach-Object Name|Sort-Object)
    if(($names -join ',') -cne 'catalog.json,manifest.json,package.json,release.zip'){throw 'Exact runtime delivery inventory required.'}
    $cat=Join-Path $Folder 'catalog.json';$pkg=Join-Path $Folder 'package.json';$man=Join-Path $Folder 'manifest.json';$zip=Join-Path $Folder 'release.zip'
    foreach($path in @($cat,$pkg,$man,$zip)){Assert-PosGatewayPath $path}
    $offer=Get-PosReadOnlyRuntimeOffer $I $cat $pkg $man
    Assert-PosRuntimeOfferCapacity $offer
    $m=(Invoke-PosNative -Exe $I.php -Arguments @('-c',$I.php_ini,(Join-Path $Manager 'pos-runtime-package.php'),'inspect',$zip,$man) -TimeoutSeconds 600).Output|ConvertFrom-Json
    if($m.id -cne $offer.id -or $m.sequence -ne $offer.sequence -or $m.archive_bytes -ne $offer.archive_bytes){throw 'Verified runtime payload differs from signed metadata.'}
    # Inspect checks archive and all file digests, but does not observe the
    # package or activate it. RuntimeApply independently stages and rechecks.
    $offer
}
function Import-PosRuntimeDelivery([object]$I,[string]$Manager,[string]$Folder){
    $source=Get-Item -LiteralPath $Folder -Force
    if(-not $source.PSIsContainer -or ($source.Attributes -band [IO.FileAttributes]::ReparsePoint)){throw 'Unsafe runtime delivery source.'}
    $items=@(Get-ChildItem -LiteralPath $Folder -Force|Sort-Object Name)
    if(($items.Name -join ',') -cne 'catalog.json,manifest.json,package.json,release.zip' -or @($items|Where-Object{$_.PSIsContainer -or ($_.Attributes -band [IO.FileAttributes]::ReparsePoint)}).Count){throw 'Exact regular runtime delivery files required.'}
    $cat=Join-Path $Folder 'catalog.json';$pkg=Join-Path $Folder 'package.json';$man=Join-Path $Folder 'manifest.json';$zip=Join-Path $Folder 'release.zip'
    $offer=Get-PosReadOnlyRuntimeOffer $I $cat $pkg $man 0 ([long](Get-Item -LiteralPath $zip).Length)
    if((Get-Item -LiteralPath $zip).Length -ne $offer.archive_bytes){throw 'Runtime archive differs from signed size.'}
    Assert-PosRuntimeOfferCapacity $offer
    $cache=Join-Path $I.root 'control\delivery-cache';if(-not(Test-Path -LiteralPath $cache)){[void](New-Item -ItemType Directory -Path $cache)}
    Assert-PosGatewayPath $cache
    $target=Join-Path $cache ('runtime-'+(Get-FileHash -LiteralPath $pkg -Algorithm SHA256).Hash.ToLowerInvariant()+'-'+(Get-FileHash -LiteralPath $cat -Algorithm SHA256).Hash.ToLowerInvariant())
    if(-not(Test-Path -LiteralPath $target)){
        $tmp=Join-Path $cache ('.runtime-copy-'+[guid]::NewGuid().ToString('N'));[void](New-Item -ItemType Directory -Path $tmp)
        try{
            foreach($name in @('catalog.json','package.json','manifest.json','release.zip')){Copy-Item -LiteralPath (Join-Path $Folder $name) -Destination $tmp}
            $verified=Confirm-PosRuntimeDelivery $I $Manager $tmp
            Move-Item -LiteralPath $tmp -Destination $target
        }finally{if(Test-Path -LiteralPath $tmp){Remove-Item -LiteralPath $tmp -Recurse -Force}}
    }
    $verified=Confirm-PosRuntimeDelivery $I $Manager $target
    [pscustomobject]@{state='verified_import';package_type='runtime';delivery=$target;id=$verified.id;version=$verified.version;notes=$verified.notes;components=$verified.components;archive_bytes=$verified.archive_bytes;space=$verified.space;active=$false}
}
# Use the independently verified current manager module. This capacity
# implementation can advance with the manager without replacing the fixed bootstrap.
function Get-PosReadOnlyApplicationOffer([object]$I,[string]$Manager,[string]$Catalog,[string]$Package,[string]$Manifest,[long]$RemainingDownload=0,[long]$DeliveryCopy=0){
    $modulePath=Join-Path $Manager 'windows\PosRuntimeNative.psm1';Assert-PosGatewayPath $modulePath
    $mod=Import-Module -Name $modulePath -PassThru
    $cmd=$mod.ExportedCommands['Get-PosApplicationNativeOffer']
    if(-not $cmd){throw 'Manager update required for verified application capacity.'}
    & $cmd $I $Manager $Catalog $Package $Manifest $RemainingDownload $DeliveryCopy
}
function Assert-PosApplicationDeliveryCapacity([object]$I,[string]$Manager,[string]$Folder,[long]$Copy=0){
    $source=Get-Item -LiteralPath $Folder -Force
    $items=@(Get-ChildItem -LiteralPath $Folder -Force|Sort-Object Name)
    if(-not $source.PSIsContainer -or ($source.Attributes -band [IO.FileAttributes]::ReparsePoint) -or ($items.Name -join ',') -cne 'catalog.json,manifest.json,package.json,release.zip' -or @($items|Where-Object{$_.PSIsContainer -or ($_.Attributes -band [IO.FileAttributes]::ReparsePoint)}).Count){throw 'Exact regular application delivery files required.'}
    $offer=Get-PosReadOnlyApplicationOffer $I $Manager (Join-Path $Folder 'catalog.json') (Join-Path $Folder 'package.json') (Join-Path $Folder 'manifest.json') 0 $Copy
    if((Get-Item -LiteralPath (Join-Path $Folder 'release.zip')).Length -ne $offer.archive_bytes){throw 'Application archive differs from signed size.'}
    Assert-PosRuntimeOfferCapacity $offer
    $offer
}
function Get-PosReadOnlyManagerOffer([object]$I,[string]$Catalog,[string]$Package,[string]$Manifest,[long]$RemainingDownload=0,[long]$DeliveryCopy=0,[string]$Delivery=''){
    $modulePath=Join-Path $I.root 'bootstrap\windows\PosRuntimeNative.psm1';Assert-PosGatewayPath $modulePath
    $mod=Import-Module -Name $modulePath -PassThru
    $command=$mod.ExportedCommands['Get-PosManagerNativeOffer']
    if(-not $command){throw 'Fixed bootstrap update required for manager verification.'}
    & $command $I $Catalog $Package $Manifest $RemainingDownload $DeliveryCopy $Delivery
}
function Confirm-PosManagerDelivery([object]$I,[string]$Folder){
    Assert-PosGatewayPath $Folder
    $names=@(Get-ChildItem -LiteralPath $Folder -Force|ForEach-Object Name|Sort-Object)
    if(($names -join ',') -cne 'catalog.json,manifest.json,package.json,release.zip'){throw 'Exact manager delivery inventory required.'}
    $cat=Join-Path $Folder 'catalog.json';$pkg=Join-Path $Folder 'package.json';$man=Join-Path $Folder 'manifest.json';$zip=Join-Path $Folder 'release.zip'
    foreach($path in @($cat,$pkg,$man,$zip)){Assert-PosGatewayPath $path}
    $offer=Get-PosReadOnlyManagerOffer $I $cat $pkg $man 0 0 $Folder
    Assert-PosRuntimeOfferCapacity $offer
    $offer
}
function Import-PosManagerDelivery([object]$I,[string]$Folder){
    $source=Get-Item -LiteralPath $Folder -Force
    if(-not $source.PSIsContainer -or ($source.Attributes -band [IO.FileAttributes]::ReparsePoint)){throw 'Unsafe manager delivery source.'}
    $items=@(Get-ChildItem -LiteralPath $Folder -Force|Sort-Object Name)
    if(($items.Name -join ',') -cne 'catalog.json,manifest.json,package.json,release.zip' -or @($items|Where-Object{$_.PSIsContainer -or ($_.Attributes -band [IO.FileAttributes]::ReparsePoint)}).Count){throw 'Exact regular manager delivery files required.'}
    $cat=Join-Path $Folder 'catalog.json';$pkg=Join-Path $Folder 'package.json';$man=Join-Path $Folder 'manifest.json';$zip=Join-Path $Folder 'release.zip'
    $offer=Get-PosReadOnlyManagerOffer $I $cat $pkg $man
    if((Get-Item -LiteralPath $zip).Length -ne $offer.archive_bytes){throw 'Manager archive differs from signed size.'}
    $cache=Join-Path $I.root 'control\delivery-cache';if(-not(Test-Path -LiteralPath $cache)){[void](New-Item -ItemType Directory -Path $cache)}
    Assert-PosGatewayPath $cache
    $target=Join-Path $cache ('manager-'+$offer.envelope_sha256+'-'+(Get-FileHash -LiteralPath $cat -Algorithm SHA256).Hash.ToLowerInvariant())
    if(-not(Test-Path -LiteralPath $target)){
        $offer=Get-PosReadOnlyManagerOffer $I $cat $pkg $man 0 ([long]$offer.archive_bytes)
        Assert-PosRuntimeOfferCapacity $offer
        $tmp=Join-Path $cache ('.manager-copy-'+[guid]::NewGuid().ToString('N'));[void](New-Item -ItemType Directory -Path $tmp)
        try{
            foreach($name in @('catalog.json','package.json','manifest.json','release.zip')){Copy-Item -LiteralPath (Join-Path $Folder $name) -Destination $tmp}
            $verified=Confirm-PosManagerDelivery $I $tmp
            if($verified.envelope_sha256 -cne $offer.envelope_sha256){throw 'Manager delivery changed during copy.'}
            Move-Item -LiteralPath $tmp -Destination $target
        }finally{if(Test-Path -LiteralPath $tmp){Remove-Item -LiteralPath $tmp -Recurse -Force}}
    }
    $verified=Confirm-PosManagerDelivery $I $target
    $verified.state='verified_import'
    $verified|Add-Member -NotePropertyName delivery -NotePropertyValue $target
    $verified
}
function Invoke-PosGatewayMaintenance([object]$I,[string]$Manager,[string]$Action,[long]$Schema,[string]$Origin,[Security.SecureString]$Code,[int]$PackageIndex=0,[string]$ExpectedPackageSha256){
    if($Action -eq 'Enroll'){return Invoke-PosGatewayEnrollment $I.root $Origin $Code}
    if($Action -eq 'RotateCredential'){return Invoke-PosGatewayRotation $I.root}
    $identity=Resolve-PosGatewayIdentity $I.root (Read-PosGatewayIdentity $I.root)
    if(-not $identity){return [pscustomobject]@{state='not_connected';message='Update gateway is not configured. Import an approved signed package from offline media.'}}
    $result=Invoke-PosGatewayJson $identity.origin '/v1/private/check' $identity.token @{}
    Assert-PosGatewayAuthorizationStatus $result.status 200
    $offer=$result.data
    if($offer.state -eq 'no_eligible_release'){return [pscustomobject]@{state='no_eligible_release'}}
    if($offer.state -cne 'available' -or $offer.visibility -cne 'private' -or @($offer.files).Count -lt 4 -or @($offer.files).Count -gt 49){throw 'Invalid gateway catalog offer.'}
    $files=@{};foreach($entry in @($offer.files)){if($files.ContainsKey([string]$entry.name)){throw 'Duplicate gateway file.'};$files[[string]$entry.name]=$entry}
    if(-not $files.ContainsKey('catalog.json') -or $files['catalog.json'].bytes -gt 1048576){throw 'Invalid catalog descriptor.'}
    $catalog=Receive-PosGatewayFile $I.root $identity ([string]$offer.release) $files['catalog.json']
    $plan=Join-Path $Manager 'pos-application-plan.php'
    $answer=(Invoke-PosNative -Exe $I.php -Arguments @('-c',$I.php_ini,$plan,'accept-catalog',$I.root,$catalog,[string]$Schema) -TimeoutSeconds 120).Output|ConvertFrom-Json
    $signed=$answer.catalog
    if($signed.version -ne $offer.version -or $signed.domain -cne $offer.channel -or @($signed.packages).Count*3+1 -ne $files.Count){throw 'Gateway offer differs from signed catalog.'}
    for($n=0;$n -lt @($signed.packages).Count;$n++){
        $p=@($signed.packages)[$n];$e=$files["p$n.package.json"];$z=$files["p$n.zip"]
        if(-not $e -or $e.bytes -gt 1MB -or -not $z -or -not $files["p$n.manifest.json"] -or $files["p$n.manifest.json"].bytes -gt 16MB -or $p.visibility -cne 'private' -or $e.sha -cne $p.envelope_sha256 -or $z.sha -cne $p.archive_sha256 -or $z.bytes -ne $p.archive_bytes){throw 'Gateway files differ from signed catalog.'}
    }
    if($Action -eq 'Check'){
        $descriptor=Join-Path $I.root 'control\update-trust.json';Assert-PosGatewayPath $descriptor
        $installedTrust=[IO.File]::ReadAllText($descriptor)|ConvertFrom-Json
        if(-not $installedTrust.PSObject.Properties['runtime_sequence'] -or -not $installedTrust.PSObject.Properties['manager_sequence']){throw 'Installed runtime sequence unavailable.'}
        $offers=@(for($n=0;$n -lt @($signed.packages).Count;$n++){
            $entry=@($signed.packages)[$n]
            if($entry.package_type -cnotin @('application','runtime','manager') -or ($entry.package_type -ceq 'application' -and $entry.sequence -le $I.state.sequence) -or ($entry.package_type -ceq 'runtime' -and $entry.sequence -le $installedTrust.runtime_sequence) -or ($entry.package_type -ceq 'manager' -and $entry.sequence -le $installedTrust.manager_sequence)){continue}
            # Fetch only signed metadata; never treat an unsigned gateway description as release notes.
            $envelope=Receive-PosGatewayFile $I.root $identity ([string]$offer.release) $files["p$n.package.json"]
            try{
                if($entry.package_type -ceq 'runtime'){
                    $manifest=Receive-PosGatewayFile $I.root $identity ([string]$offer.release) $files["p$n.manifest.json"]
                    $remaining=Get-PosGatewayRemainingBytes $I.root $files["p$n.zip"]
                    $copy=Get-PosGatewayDeliveryCopyBytes $I.root $entry.envelope_sha256 $files['catalog.json'].sha $files["p$n.zip"]
                    $preview=Get-PosReadOnlyRuntimeOffer $I $catalog $envelope $manifest $remaining $copy
                    [pscustomobject]@{index=$n;package_type='runtime';id=$preview.id;sequence=$preview.sequence;version=$preview.version;notes=$preview.notes;components=$preview.components;archive_bytes=$preview.archive_bytes;archive_sha256=$entry.archive_sha256;envelope_sha256=$entry.envelope_sha256;space=$preview.space;compatible=$true}
                }elseif($entry.package_type -ceq 'manager'){
                    $manifest=Receive-PosGatewayFile $I.root $identity ([string]$offer.release) $files["p$n.manifest.json"]
                    $remaining=Get-PosGatewayRemainingBytes $I.root $files["p$n.zip"]
                    $copy=Get-PosGatewayDeliveryCopyBytes $I.root $entry.envelope_sha256 $files['catalog.json'].sha $files["p$n.zip"]
                    $preview=Get-PosReadOnlyManagerOffer $I $catalog $envelope $manifest $remaining $copy
                    [pscustomobject]@{index=$n;package_type='manager';id=$preview.id;sequence=$preview.sequence;version=$preview.version;notes=$preview.notes;archive_bytes=$preview.archive_bytes;archive_sha256=$entry.archive_sha256;envelope_sha256=$entry.envelope_sha256;space=$preview.space;compatible=$true}
                }else{
                    $manifest=Receive-PosGatewayFile $I.root $identity ([string]$offer.release) $files["p$n.manifest.json"]
                    $remaining=Get-PosGatewayRemainingBytes $I.root $files["p$n.zip"]
                    $copy=Get-PosGatewayDeliveryCopyBytes $I.root $entry.envelope_sha256 $files['catalog.json'].sha $files["p$n.zip"]
                    $preview=Get-PosReadOnlyApplicationOffer $I $Manager $catalog $envelope $manifest $remaining $copy
                    [pscustomobject]@{index=$n;package_type='application';id=$preview.id;sequence=$preview.sequence;version=$preview.version;notes=$preview.notes;archive_bytes=$preview.archive_bytes;archive_sha256=$preview.archive_sha256;envelope_sha256=$preview.envelope_sha256;migration=$preview.migration;space=$preview.space;compatible=$true}
                }
            }catch{
                [pscustomobject]@{index=$n;package_type=$entry.package_type;id=$entry.release_id;sequence=$entry.sequence;archive_bytes=$entry.archive_bytes;envelope_sha256=$entry.envelope_sha256;compatible=$false}
            }
        })
        return [pscustomobject]@{state='verified_catalog';version=$signed.version;packages=$signed.packages;offers=$offers}
    }
    if($Action -ne 'Download' -or $PackageIndex -lt 0 -or $PackageIndex -ge @($signed.packages).Count){throw 'Invalid package selection.'}
    $p=@($signed.packages)[$PackageIndex]
    if($ExpectedPackageSha256 -and ($ExpectedPackageSha256 -cnotmatch '^[a-f0-9]{64}$' -or $ExpectedPackageSha256 -cne $p.envelope_sha256)){throw 'Selected update changed; check again before downloading.'}
    if($p.package_type -cnotin @('application','runtime','manager')){throw 'Select a supported application, manager or runtime update.'}
    if($p.package_type -cin @('runtime','manager') -and -not $ExpectedPackageSha256){throw 'Explicit signed component selection required; check again.'}
    $folder=Join-Path $I.root ('control\gateway-cache\delivery-'+$p.envelope_sha256+'-'+$files['catalog.json'].sha)
    if(-not(Test-Path -LiteralPath $folder)){[void](New-Item -ItemType Directory -Path $folder)};Assert-PosGatewayPath $folder
    $map=@{'catalog.json'=$catalog}
    foreach($name in @('package.json','manifest.json')){$map[$name]=Receive-PosGatewayFile $I.root $identity ([string]$offer.release) $files[('p'+$PackageIndex+'.'+$name)]}
    $archiveFile=$files[('p'+$PackageIndex+'.zip')]
    if($p.package_type -ceq 'runtime'){
        $remaining=Get-PosGatewayRemainingBytes $I.root $archiveFile
        $copy=Get-PosGatewayDeliveryCopyBytes $I.root $p.envelope_sha256 $files['catalog.json'].sha $archiveFile
        $before=Get-PosReadOnlyRuntimeOffer $I $catalog $map['package.json'] $map['manifest.json'] $remaining $copy
        Assert-PosRuntimeOfferCapacity $before
    }elseif($p.package_type -ceq 'manager'){
        $remaining=Get-PosGatewayRemainingBytes $I.root $archiveFile
        $copy=Get-PosGatewayDeliveryCopyBytes $I.root $p.envelope_sha256 $files['catalog.json'].sha $archiveFile
        $before=Get-PosReadOnlyManagerOffer $I $catalog $map['package.json'] $map['manifest.json'] $remaining $copy
        Assert-PosRuntimeOfferCapacity $before
    }else{
        $remaining=Get-PosGatewayRemainingBytes $I.root $archiveFile
        $copy=Get-PosGatewayDeliveryCopyBytes $I.root $p.envelope_sha256 $files['catalog.json'].sha $archiveFile
        $before=Get-PosReadOnlyApplicationOffer $I $Manager $catalog $map['package.json'] $map['manifest.json'] $remaining $copy
        Assert-PosRuntimeOfferCapacity $before
    }
    $map['release.zip']=Receive-PosGatewayFile $I.root $identity ([string]$offer.release) $archiveFile
    if($p.package_type -ceq 'runtime'){
        $copy=Get-PosGatewayDeliveryCopyBytes $I.root $p.envelope_sha256 $files['catalog.json'].sha $archiveFile
        $after=Get-PosReadOnlyRuntimeOffer $I $catalog $map['package.json'] $map['manifest.json'] 0 $copy
        Assert-PosRuntimeOfferCapacity $after
    }elseif($p.package_type -ceq 'manager'){
        $copy=Get-PosGatewayDeliveryCopyBytes $I.root $p.envelope_sha256 $files['catalog.json'].sha $archiveFile
        $after=Get-PosReadOnlyManagerOffer $I $catalog $map['package.json'] $map['manifest.json'] 0 $copy
        Assert-PosRuntimeOfferCapacity $after
    }else{
        $copy=Get-PosGatewayDeliveryCopyBytes $I.root $p.envelope_sha256 $files['catalog.json'].sha $archiveFile
        $after=Get-PosReadOnlyApplicationOffer $I $Manager $catalog $map['package.json'] $map['manifest.json'] 0 $copy
        Assert-PosRuntimeOfferCapacity $after
    }
    foreach($name in @('catalog.json','package.json','manifest.json','release.zip')){
        $dest=Join-Path $folder $name
        if(Test-Path -LiteralPath $dest){Assert-PosGatewayPath $dest;if((Get-FileHash -LiteralPath $dest).Hash -cne (Get-FileHash -LiteralPath $map[$name]).Hash){throw 'Previously downloaded delivery changed.'}}
        else{$tmp=Join-Path $folder ('.copy-'+[guid]::NewGuid().ToString('N'));try{[IO.File]::Copy($map[$name],$tmp,$false);Assert-PosGatewayPath $tmp;if((Get-FileHash -LiteralPath $tmp).Hash -cne (Get-FileHash -LiteralPath $map[$name]).Hash){throw 'Delivery copy changed.'};[IO.File]::Move($tmp,$dest);Assert-PosGatewayPath $dest}finally{if(Test-Path -LiteralPath $tmp){Remove-Item -LiteralPath $tmp -Force}}}
    }
    if($p.package_type -ceq 'runtime'){
        $verified=Confirm-PosRuntimeDelivery $I $Manager $folder
        return [pscustomobject]@{state='verified_download';package_type='runtime';delivery=$folder;id=$verified.id;version=$verified.version;notes=$verified.notes;archive_bytes=$verified.archive_bytes;components=$verified.components;space=$verified.space;active=$false}
    }
    if($p.package_type -ceq 'manager'){
        $verified=Confirm-PosManagerDelivery $I $folder
        $verified|Add-Member -NotePropertyName delivery -NotePropertyValue $folder
        return $verified
    }
    $ready=Assert-PosApplicationDeliveryCapacity $I $Manager $folder
    $prepared=(Invoke-PosNative -Exe $I.php -Arguments @('-c',$I.php_ini,$plan,'prepare',$I.root,$folder,[string]$Schema) -TimeoutSeconds 600).Output|ConvertFrom-Json
    [pscustomobject]@{state='verified_download';package_type='application';delivery=$folder;id=$prepared.id;version=$prepared.version;notes=$prepared.notes;archive_bytes=$prepared.archive_bytes;mode=$prepared.mode;space=$ready.space;active=$false}
}
Export-ModuleMember -Function Assert-PosApplicationDeliveryCapacity,Assert-PosGatewayPath,New-PosGatewayToken,Get-PosGatewayDigest,Test-PosGatewayOrigin,Write-PosGatewayIdentity,Read-PosGatewayIdentity,Invoke-PosGatewayEnrollment,Invoke-PosGatewayRotation,Receive-PosGatewayFile,Invoke-PosGatewayMaintenance,Import-PosRuntimeDelivery,Import-PosManagerDelivery,Get-PosGatewayRemainingBytes,Get-PosGatewayDeliveryCopyBytes

# Read only the protected local installation identity. This is presentation
# metadata, not a replacement for the fixed launcher's trust or status checks.
function ConvertTo-PosCenterInstance([object]$State){
    if(-not $State -or $State.format -ne 1 -or $State.state -cne 'ready_local_only'){throw 'Installation identity is not ready.'}
    $apache=[string]$State.apache_service;$db=[string]$State.mariadb_service
    if($apache -cnotmatch '^([A-Za-z][A-Za-z0-9_-]{0,24})-Apache$'){throw 'Invalid local service identity.'}
    $prefix=$Matches[1]
    if($db -cne ($prefix+'-MariaDB')){throw 'Local service prefix differs.'}
    $url=[string]$State.url
    if($url -cnotmatch '^http://127\.0\.0\.1:([1-9][0-9]{0,4})/$'){throw 'Invalid local POS endpoint.'}
    $port=[int]$Matches[1];if($port -lt 1 -or $port -gt 65535){throw 'Invalid local POS port.'}
    [pscustomobject]@{name=$prefix;http_port=$port}
}
function Get-PosCenterInstance([string]$InstallRoot){
    $record=Join-Path $InstallRoot 'control\installed.json'
    try{
        Assert-PosGatewayPath $record
        $file=Get-Item -LiteralPath $record -Force
        if($file.PSIsContainer -or $file.Length -lt 1 -or $file.Length -gt 65536){throw 'Invalid installed record.'}
        ConvertTo-PosCenterInstance ([IO.File]::ReadAllText($file.FullName)|ConvertFrom-Json)
    }catch{ $null } # Never guess another port or expose a private path.
}

# Only a confirmed, exact manager commit may request an automatic restart.
# This excludes application/runtime updates and the distinct Windows reboot state.
function Test-PosCenterManagerCommit([object]$Result,[object]$Expected){
    try{
        return [bool]($Expected.package_type -ceq 'manager' -and $Expected.payload_verified -eq $true -and
            [string]$Expected.id -cmatch '^[0-9]+\.[0-9]+\.[0-9]+-[a-f0-9]{40}$' -and
            $Result.state -ceq 'committed' -and $Result.manager.active -eq $true -and
            $Result.manager.id -ceq $Expected.id -and $Result.manager.version -ceq $Expected.version -and
            [int]$Result.manager.sequence -eq [int]$Expected.sequence)
    }catch{return $false}
}
function Start-PosCenterReplacement([string]$InstallRoot,[string]$Launcher){
    $root=(Resolve-Path -LiteralPath $InstallRoot).ProviderPath
    $fixed=Join-Path $root 'bootstrap\windows\Invoke-PosMaintenance.ps1'
    $actual=(Resolve-Path -LiteralPath $Launcher).ProviderPath
    $ps=Join-Path $env:SystemRoot 'System32\WindowsPowerShell\v1.0\powershell.exe'
    if($actual -ine $fixed -or -not(Test-Path -LiteralPath $ps -PathType Leaf)){throw 'Verified fixed center launcher unavailable.'}
    foreach($path in @($root,$fixed,$ps)){if($path -cnotmatch '^[A-Za-z]:\\[A-Za-z0-9_.\\-]+$'){throw 'Unsafe center replacement path.'}}
    Assert-PosGatewayPath (Join-Path $root 'bootstrap')
    Assert-PosGatewayPath (Split-Path -Parent $fixed)
    Assert-PosGatewayPath $fixed
    # This is called only AFTER the old form, worker and exclusive center
    # lease have been disposed. Inherit the current administrator token.
    # Never invoke a candidate-supplied executable, shell command, or URL.
    $args="-NoProfile -STA -WindowStyle Hidden -ExecutionPolicy RemoteSigned -File $fixed -InstallRoot $root -Action Center"
    $child=Start-Process -FilePath $ps -ArgumentList $args -WorkingDirectory $env:SystemRoot -WindowStyle Hidden -PassThru
    if(-not $child){throw 'Replacement center process did not start.'}
    try{if($child.WaitForExit(1500)){throw 'Replacement center ended before opening.'}}finally{$child.Dispose()}
}

# Read-only presentation from the protected transaction journal. These
# observations neither authorize nor advance any maintenance transition.
function Get-PosCenterMilestone([string]$State){
    switch -CaseSensitive ($State){
        'prepared'{@{key=$State;text='تم تجهيز خطة التحديث.';kind='done'}}
        'maintenance_closed'{@{key=$State;text='تم تأمين عمليات البيع خلال الصيانة.';kind='done'}}
        'backup_verified'{@{key=$State;text='تم إنشاء النسخة الاحتياطية والتحقق من سلامتها.';kind='done'}}
        'candidate_restored'{@{key=$State;text='تم تجهيز نسخة البيانات المعزولة.';kind='done'}}
        'candidate_migrated'{@{key=$State;text='تم تجهيز بيانات الإصدار المرشح.';kind='done'}}
        'candidate_healthy'{@{key=$State;text='اجتاز الإصدار المرشح فحص السلامة.';kind='done'}}
        'probe_verified'{@{key=$State;text='اجتاز مكوّن التشغيل فحص التوافق.';kind='done'}}
        'switching'{@{key=$State;text='جارٍ تبديل الإصدار بعد الفحص.';kind='working'}}
        'switched_locked'{@{key=$State;text='تم تبديل الإصدار؛ جارٍ التحقق النهائي.';kind='working'}}
        'committed'{@{key=$State;text='سُجل اعتماد الإصدار؛ جارٍ تأكيد النتيجة.';kind='working'}}
        'rollback_pending'{@{key=$State;text='جارٍ استعادة الإصدار السابق بأمان.';kind='warning'}}
        'rolled_back_locked'{@{key=$State;text='استعيد الإصدار السابق؛ جارٍ فحص التشغيل.';kind='warning'}}
        'aborted'{@{key=$State;text='سُجل التراجع؛ جارٍ تأكيد حالة النظام.';kind='warning'}}
    }
}
function Read-PosCenterSmallRecord([string]$Path){
    Assert-PosGatewayPath $Path
    $f=Get-Item -LiteralPath $Path -Force
    if($f.PSIsContainer -or $f.Length -lt 1 -or $f.Length -gt 65536){throw 'Unexpected progress record.'}
    [IO.File]::ReadAllText($f.FullName)|ConvertFrom-Json
}
function Get-PosCenterObservedMilestones([string]$Root,[string]$Action,[string]$Expected,[string[]]$Existing,[DateTimeOffset]$Started){
    $control=Join-Path $Root 'control'
    try{
        Assert-PosGatewayPath $control
        if($Action -ceq 'ManagerUpdate'){
            $path=Join-Path $control 'manager-pending.json'
            if(Test-Path -LiteralPath $path){$p=Read-PosCenterSmallRecord $path;if($Expected -and $p.next.manager_release -ceq $Expected){return @{key='manager_prepared';text='تم تجهيز ملفات مدير الصيانة؛ جارٍ فحص الإصدار.';kind='done'}}}
            return
        }
        if($Action -ceq 'Backup'){
            $path=Join-Path $control 'backup-pending.json'
            if(Test-Path -LiteralPath $path){$p=Read-PosCenterSmallRecord $path;if([DateTimeOffset]::Parse($p.started_utc) -ge $Started.AddSeconds(-2)){return @{key='backup_started';text='بدأت عملية النسخ المحمية للنسخة الحالية.';kind='working'}}}
            return
        }
        if($Action -ceq 'Apply'){
            if(-not $Expected){return}
            $dirs=@(Get-ChildItem -LiteralPath $control -Directory -Force|Where-Object{$_.Name -cmatch '^[a-f0-9]{32}$' -and $_.Name -cnotin $Existing}|Select-Object -First 2)
            if($dirs.Count -ne 1){return}
            $dir=$dirs[0].FullName
        }elseif($Action -cin @('RuntimeApply','RuntimeRecover')){
            $p=Read-PosCenterSmallRecord (Join-Path $control 'runtime-pending.json')
            if([string]$p.transaction -cnotmatch '^[a-f0-9]{32}$' -or ($Action -ceq 'RuntimeApply' -and (-not $Expected -or $p.candidate_id -cne $Expected))){return}
            $dir=Join-Path $control ('runtime-work-'+$p.transaction)
        }else{return}
        Assert-PosGatewayPath $dir
        $files=@(Get-ChildItem -LiteralPath $dir -File -Force|Where-Object{$_.Name -cmatch '^[0-9]{6}\.json$'}|Sort-Object Name|Select-Object -First 32)
        if($files.Count -lt 1 -or $files.Count -ge 32){return}
        $events=@()
        foreach($file in $files){
            $e=Read-PosCenterSmallRecord $file.FullName
            if($Action -ceq 'Apply'){
                if($e.candidate.id -cne $Expected -or [DateTimeOffset]::Parse($e.time_utc) -lt $Started.AddSeconds(-2)){return}
            }elseif($e.transaction -cne $p.transaction){return}
            $events+=@(Get-PosCenterMilestone ([string]$e.state))
        }
        $events
    }catch{} # Missing/uncertain progress must never block maintenance.
}

# Read-only recovery routing. Unknown or overlapping maintenance stays closed;
# the protected launcher remains the authority for every actual recovery.
function Get-PosCenterRecoveryPlan([string]$Root,[object]$Status){
    $blocked=[pscustomobject]@{mode='support';action='';transaction=''}
    try{
        if(-not $Status -or -not $Status.PSObject.Properties['pending'] -or $Status.pending -isnot [bool]){return $blocked}
        $control=Join-Path $Root 'control';Assert-PosGatewayPath $control
        $kinds=@()
        foreach($pair in @(@('runtime','runtime-pending.json'),@('manager','manager-pending.json'),@('lan','update-lan-continuation.json'),@('support','lan-pending.json'),@('support','backup-pending.json'),@('support','FAILED.json'))){
            $path=Join-Path $control $pair[1]
            if(Test-Path -LiteralPath $path){
                $r=Read-PosCenterSmallRecord $path
                if($pair[0] -ceq 'support' -or [string]$r.transaction -cnotmatch '^[a-f0-9]{32}$'){return $blocked}
                $kinds+=,[pscustomobject]@{mode=$pair[0];transaction=[string]$r.transaction}
            }
        }
        $gate=Test-Path -LiteralPath (Join-Path $Root 'config\apache\update-block.flag')
        foreach($dir in @(Get-ChildItem -LiteralPath $control -Directory -Force|Where-Object{$_.Name -cmatch '^[a-f0-9]{32}$'})){
            Assert-PosGatewayPath $dir.FullName
            $last=@(Get-ChildItem -LiteralPath $dir.FullName -File -Force|Where-Object{$_.Name -cmatch '^[0-9]{6}\.json$'}|Sort-Object Name -Descending|Select-Object -First 1)
            if($last.Count -ne 1){return $blocked}
            $event=Read-PosCenterSmallRecord $last[0].FullName
            # The UI does not choose an application rollback or reopen a
            # committed database. This requires the full protected journal.
            if($event.state -cnotin @('committed','aborted')){return $blocked}
        }
        $runtimeReported=$Status.PSObject.Properties['runtime_pending'] -and $Status.runtime_pending -eq $true
        if($kinds.Count -eq 0 -and -not $Status.pending -and -not $gate -and -not $runtimeReported){return [pscustomobject]@{mode='none';action='';transaction=''}}
        if($kinds.Count -ne 1 -or -not $Status.pending){return $blocked}
        $k=$kinds[0]
        if($k.mode -ceq 'runtime' -and $runtimeReported){return [pscustomobject]@{mode='runtime';action='RuntimeRecover';transaction=$k.transaction}}
        if($gate -or $runtimeReported){return $blocked}
        if($k.mode -ceq 'manager'){return [pscustomobject]@{mode='manager';action='RecoverManager';transaction=$k.transaction}}
        if($k.mode -ceq 'lan' -and $Status.PSObject.Properties['open_shifts'] -and $null -ne $Status.open_shifts -and $Status.open_shifts -eq 0){return [pscustomobject]@{mode='lan';action='ResumeLan';transaction=$k.transaction}}
        return $blocked
    }catch{return $blocked}
}
# The desktop owns presentation only; the fixed protected CLI remains the sole operation boundary.
function Show-PosMaintenanceCenter([string]$InstallRoot,[string]$Launcher,[switch]$LayoutProbe){
    Assert-PosGatewayPath (Join-Path $InstallRoot 'control')
    Assert-PosGatewayPath $Launcher
    if($LayoutProbe -and ($env:GITHUB_ACTIONS -ne 'true' -or $InstallRoot -cne ('C:\POSLabMgr'+$env:GITHUB_RUN_ID))){throw 'Layout probe is restricted to the disposable Windows lab.'}
    $instance=Get-PosCenterInstance $InstallRoot
    Add-Type -AssemblyName System.Windows.Forms
    Add-Type -AssemblyName System.Drawing
    $lease=[IO.File]::Open((Join-Path $InstallRoot 'control\.center-window.lock'),[IO.FileMode]::OpenOrCreate,[IO.FileAccess]::ReadWrite,[IO.FileShare]::None)
    $form=$null;$timer=$null;$brandIcon=$null
    try{
        [Windows.Forms.Application]::EnableVisualStyles()
        $u=@{onlineBackup=$false;schedule=$null;worker=$null;async=$null;stop=$null;cancelled=$false;action='';status=$null;offer=$null;delivery=$null;verify=$null;error='';last_result='';last_success='';busy=$false;offers=@();restartRequested=$false;timeline=@();timelineAction='';timelinePage='';timelineDetails='';timelineText='';updateDetails='افحص التحديثات أو استورد حزمة موقعة لعرض معلوماتها هنا.';timelineExpected='';timelineExisting=@();timelineStarted=[DateTimeOffset]::MinValue;timelineNextRead=[DateTimeOffset]::MinValue;supportId='';lastAttempt='';supportLogHealthy=$true;gatewayDenied=$false;recoveryPlan=$null;recoveryExpected=''}
        $form=New-Object Windows.Forms.Form
        $brand=Join-Path $InstallRoot 'config\branding\pos.ico'
        if((Test-Path -LiteralPath $brand -PathType Leaf) -and -not((Get-Item -LiteralPath $brand -Force).Attributes -band [IO.FileAttributes]::ReparsePoint) -and (Get-FileHash -LiteralPath $brand -Algorithm SHA256).Hash -ieq '0defc05d61a8f26bf19493656bf33be727daa52a74184aebc979cf44367902b0'){
            try{$brandIcon=[Drawing.Icon]::new($brand);$form.Icon=$brandIcon}catch{if($brandIcon){$brandIcon.Dispose();$brandIcon=$null}}
        }
        $form.Text=if($instance){'إدارة وصيانة epro POS | '+$instance.name+' : '+$instance.http_port}else{'إدارة وصيانة epro POS'};$form.RightToLeft='Yes';$form.RightToLeftLayout=$true
        $form.StartPosition='CenterScreen';$form.AutoScaleMode='Dpi';$form.Font=[Drawing.Font]::new('Segoe UI',11)
        $form.BackColor=[Drawing.Color]::FromArgb(241,245,243)
        $screen=[Windows.Forms.Screen]::PrimaryScreen;$area=if($screen){$screen.WorkingArea}else{[Drawing.Rectangle]::new(0,0,1024,768)}
        $form.Width=[Math]::Min(940,$area.Width-32);$form.Height=[Math]::Min(730,$area.Height-36)
        $form.MinimumSize=[Drawing.Size]::new([Math]::Min(640,$area.Width-16),[Math]::Min(480,$area.Height-16))
        $form.AutoScroll=$true
        $layout=New-Object Windows.Forms.TableLayoutPanel
        $layout.Dock='Top';$layout.AutoSize=$true;$layout.AutoSizeMode='GrowAndShrink';$layout.ColumnCount=1;[void]$layout.ColumnStyles.Add([Windows.Forms.ColumnStyle]::new('Percent',100));$layout.Padding=[Windows.Forms.Padding]::new(20)
        $layout.BackColor=$form.BackColor;$form.Controls.Add($layout)
        function Label([string]$Text,[int]$Size,[Drawing.Color]$Color){
            $label=New-Object Windows.Forms.Label;$label.Text=$Text;$label.Font=[Drawing.Font]::new('Segoe UI',$Size);$label.ForeColor=$Color
            $label.AutoSize=$true;$label.Dock='Top';$label.Padding=[Windows.Forms.Padding]::new(4,6,4,6);$label.RightToLeft='Yes';$label.TextAlign='MiddleLeft';$label
        }
        $green=[Drawing.Color]::FromArgb(15,100,76);$dark=[Drawing.Color]::FromArgb(27,51,43);$muted=[Drawing.Color]::FromArgb(77,99,91);$warning=[Drawing.Color]::FromArgb(133,75,20);$disabled=[Drawing.Color]::FromArgb(230,235,232)
        [void]$layout.Controls.Add((Label 'مركز صيانة وتحديث epro POS' 20 $green))
        $identityHeader=Label $(if($instance){'النسخة: '+$instance.name+'  |  المنفذ: '+$instance.http_port}else{'نظام نقاط البيع المحلي'}) 10 $muted
        [void]$layout.Controls.Add($identityHeader)
        # The global banner and timeline remain visible for all operations;
        # commands are organized by intent into five independent workspaces.
        $banner=Label 'جارٍ قراءة حالة النظام…' 11 $green;[void]$layout.Controls.Add($banner)
        $progress=New-Object Windows.Forms.ProgressBar;$progress.Style='Marquee';$progress.MarqueeAnimationSpeed=0;$progress.Dock='Top';$progress.Height=10;[void]$layout.Controls.Add($progress)
        $tabs=New-Object Windows.Forms.TabControl;$tabs.Dock='Top';$tabs.Height=285;$tabs.RightToLeft='Yes';$tabs.RightToLeftLayout=$true;$tabs.Multiline=$true;$tabs.Padding=[Drawing.Point]::new(12,7)
        [void]$layout.Controls.Add($tabs)
        function NewCenterPage([string]$Name){
            $page=New-Object Windows.Forms.TabPage;$page.Text=$Name;$page.AutoScroll=$true;$page.Padding=[Windows.Forms.Padding]::new(8);$page.BackColor=[Drawing.Color]::White
            $body=New-Object Windows.Forms.TableLayoutPanel;$body.Dock='Top';$body.AutoSize=$true;$body.AutoSizeMode='GrowAndShrink';$body.ColumnCount=1
            [void]$body.ColumnStyles.Add([Windows.Forms.ColumnStyle]::new('Percent',100));$body.Padding=[Windows.Forms.Padding]::new(8)
            $page.Controls.Add($body);[void]$tabs.TabPages.Add($page)
            [pscustomobject]@{page=$page;body=$body}
        }
        $overviewPage=NewCenterPage 'الحالة'
        $updatePage=NewCenterPage 'التحديثات'
        $backupPage=NewCenterPage 'النسخ الاحتياطي'
        $devicePage=NewCenterPage 'الجهاز'
        $supportPage=NewCenterPage 'الدعم'
        $pages=@($overviewPage,$updatePage,$backupPage,$devicePage,$supportPage)
        [void]$overviewPage.body.Controls.Add((Label 'ملخص حالة النظام' 14 $green))
        $initialStatus=if($instance){"النسخة: $($instance.name) | المنفذ المحلي: $($instance.http_port)"}else{'جارٍ قراءة حالة النظام…'}
        $healthState=Label 'الخدمات والورديات: جارٍ القراءة…' 12 $green;$healthState.Font=[Drawing.Font]::new('Segoe UI',12,[Drawing.FontStyle]::Bold);$healthState.BackColor=[Drawing.Color]::FromArgb(230,245,237);$healthState.Padding=[Windows.Forms.Padding]::new(10);[void]$overviewPage.body.Controls.Add($healthState)
        $status=Label $initialStatus 11 $dark;$status.BackColor=[Drawing.Color]::FromArgb(247,250,248);$status.Padding=[Windows.Forms.Padding]::new(12);[void]$overviewPage.body.Controls.Add($status)
        $lastTimes=Label 'آخر نسخة وآخر فحص مؤكد: جارٍ القراءة…' 10 $muted;[void]$overviewPage.body.Controls.Add($lastTimes)
        [void]$updatePage.body.Controls.Add((Label 'فحص وتثبيت التحديثات الموقعة' 14 $green))
        [void]$updatePage.body.Controls.Add((Label 'افحص عبر الإنترنت أو استورد حزمة USB موثوقة. لا يبدأ التثبيت قبل التحقق وموافقتك.' 10 $muted))
        $updateGuide=Label 'جارٍ قراءة الحالة اللازمة للتحديث…' 11 $dark;$updateGuide.BackColor=[Drawing.Color]::FromArgb(247,250,248);$updateGuide.Padding=[Windows.Forms.Padding]::new(8);[void]$updatePage.body.Controls.Add($updateGuide)
        $selector=New-Object Windows.Forms.ComboBox;$selector.DropDownStyle='DropDownList';$selector.Dock='Top';$selector.RightToLeft='Yes';$selector.Visible=$false;$selector.DisplayMember='label'
        [void]$updatePage.body.Controls.Add($selector)
        [void]$backupPage.body.Controls.Add((Label 'النسخ الاحتياطي للبيانات' 14 $green))
        $backupState=Label 'آخر نسخة موثقة: جارٍ الفحص…' 11 $dark;[void]$backupPage.body.Controls.Add($backupState)
        $scheduleState=Label 'النسخ التلقائي: جارٍ الفحص…' 11 $dark;$scheduleState.BackColor=[Drawing.Color]::FromArgb(247,250,248);$scheduleState.Padding=[Windows.Forms.Padding]::new(8);[void]$backupPage.body.Controls.Add($scheduleState)
        [void]$backupPage.body.Controls.Add((Label 'احفظ النسخة المشفرة ومفتاح الاسترداد في مكانين منفصلين. النسخ أثناء البيع متاح مع الإصدار المتوافق.' 10 $muted))
        $backupGuide=Label 'جارٍ التحقق من حالة الورديات…' 11 $dark;$backupGuide.BackColor=[Drawing.Color]::FromArgb(247,250,248);$backupGuide.Padding=[Windows.Forms.Padding]::new(8);[void]$backupPage.body.Controls.Add($backupGuide)
        [void]$devicePage.body.Controls.Add((Label 'تسجيل هذا الجهاز' 14 $green))
        $deviceState=Label 'حالة التسجيل: جارٍ الفحص…' 11 $dark;[void]$devicePage.body.Controls.Add($deviceState)
        [void]$devicePage.body.Controls.Add((Label 'التسجيل مطلوب للتحديث عبر الإنترنت فقط. البيع المحلي يستمر دون اتصال.' 10 $muted))
        $deviceGuide=Label 'جارٍ التحقق من حالة تسجيل الجهاز…' 11 $dark;$deviceGuide.BackColor=[Drawing.Color]::FromArgb(247,250,248);$deviceGuide.Padding=[Windows.Forms.Padding]::new(8);[void]$devicePage.body.Controls.Add($deviceGuide)
        [void]$supportPage.body.Controls.Add((Label 'الدعم والتشخيص' 14 $green))
        [void]$supportPage.body.Controls.Add((Label 'احفظ تقريرًا مختصرًا وآمنًا يتضمن الحالة وآخر عطل ومراحل العمليات دون كلمات مرور أو بيانات مالية.' 11 $muted))
        $supportState=Label 'آخر عطل مسجل: جارٍ القراءة…' 11 $dark;$supportState.BackColor=[Drawing.Color]::FromArgb(247,250,248);$supportState.Padding=[Windows.Forms.Padding]::new(8);[void]$supportPage.body.Controls.Add($supportState)
        function ActionRow([object]$Parent){
            $panel=New-Object Windows.Forms.FlowLayoutPanel;$panel.Dock='Top';$panel.AutoSize=$true;$panel.AutoSizeMode='GrowAndShrink';$panel.WrapContents=$true
            $panel.RightToLeft='Yes';$panel.FlowDirection='LeftToRight'
            [void]$Parent.Controls.Add($panel);$panel
        }
        $systemRow=ActionRow $overviewPage.body;$row=ActionRow $updatePage.body;$backupRow=ActionRow $backupPage.body;$deviceRow=ActionRow $devicePage.body;$supportRow=ActionRow $supportPage.body
        function Button([Windows.Forms.FlowLayoutPanel]$Panel,[string]$Text,[bool]$Primary){
            $b=New-Object Windows.Forms.Button;$b.Text=$Text;$b.AutoSize=$true;$b.MinimumSize=[Drawing.Size]::new(120,44)
            $b.Padding=[Windows.Forms.Padding]::new(10,4,10,4);$b.Margin=[Windows.Forms.Padding]::new(5);$b.FlatStyle='Flat';$b.RightToLeft='Yes'
            $b.Tag=$Primary
            $b.BackColor=if($Primary){$green}else{[Drawing.Color]::White};$b.ForeColor=if($Primary){[Drawing.Color]::White}else{$dark}
            [void]$Panel.Controls.Add($b);$b
        }
        $refresh=Button $systemRow 'تحديث حالة النظام' $false
        $check=Button $row 'فحص التحديثات' $true;$import=Button $row 'استيراد حزمة محلية (USB)' $false;$download=Button $row 'تنزيل / استئناف' $false
        $apply=Button $row 'تثبيت التحديث' $true;$cancel=Button $row 'إيقاف التنزيل' $false
        $backupButton=Button $backupRow 'نسخ الآن' $true;$scheduleButton=Button $backupRow 'إدارة الجدولة' $false;$enroll=Button $deviceRow 'تسجيل / تجديد الجهاز' $true;$support=Button $supportRow 'حفظ تقرير الدعم' $true
        $rows=@($systemRow,$row,$backupRow,$deviceRow,$supportRow)
        $detailHeading=Label 'آخر إجراء أو إجراء جارٍ — التفاصيل ومراحل العمل' 11 $muted;[void]$layout.Controls.Add($detailHeading)
        $detail=New-Object Windows.Forms.RichTextBox;$detail.Multiline=$true;$detail.ReadOnly=$true;$detail.ScrollBars='Vertical';$detail.Dock='Top';$detail.Height=134;$detail.RightToLeft='Yes';$detail.DetectUrls=$false
        $detail.BackColor=[Drawing.Color]::White;$detail.ForeColor=$dark;$detail.BorderStyle='FixedSingle';$detail.TabStop=$false;$detail.Text='تظهر هنا تفاصيل الإجراء الجاري أو نتيجة آخر عملية.'
        [void]$layout.Controls.Add($detail)
        function Ltr([string]$Text){
            # Legacy native WinForms/GDI renders LRI/PDI as visible glyphs on
            # some Windows versions. Use the older invisible LTR mark.
            return ([string][char]0x200e)+$Text+([string][char]0x200e)
        }
        function RenderBackupSchedule{
            try{$installation=Get-PosMaintenanceInstall $InstallRoot -AllowPendingUpdate -AllowRuntimePending;$u.onlineBackup=Test-PosOnlineBackupSupported $installation (Split-Path -Parent $PSScriptRoot)}catch{$u.onlineBackup=$false;$installation=$null}
            try{
                if(-not $installation){throw 'Installation status not confirmed.'}
                $u.schedule=Get-PosBackupScheduleStatus $installation
                $sc=$u.schedule
                $names=@{Sunday='الأحد';Monday='الاثنين';Tuesday='الثلاثاء';Wednesday='الأربعاء';Thursday='الخميس';Friday='الجمعة';Saturday='السبت'}
                $period=switch($sc.mode){'daily'{'يوميًا'} 'weekly'{'أسبوعيًا'} 'custom'{'مخصص'} default{''}}
                $days=@($sc.days|ForEach-Object{$names[$_]}) -join '، '
                $next=if($sc.next_run_utc){Ltr (([DateTimeOffset]::Parse($sc.next_run_utc)).ToLocalTime().ToString('yyyy-MM-dd HH:mm'))}else{'غير مجدول'}
                $run=if($sc.last_run_utc){Ltr (([DateTimeOffset]::Parse($sc.last_run_utc)).ToLocalTime().ToString('yyyy-MM-dd HH:mm'))}else{'لم يُنفذ بعد'}
                $outcome=switch($sc.last_outcome){'verified'{'نسخة مشفرة متحققة'} 'deferred_open_shift'{'مؤجل — النسخة القديمة تتطلب إغلاق الوردية'} 'deferred_busy'{'مؤجل — عملية أخرى جارية'} 'failed'{'تعذر النسخ؛ راجع الدعم'} 'running'{'جارٍ التنفيذ'} 'unconfirmed'{'النتيجة غير مؤكدة'} default{''}}
                $plan=if($sc.enabled){"$period $days — $(Ltr $sc.time)"}else{'متوقف'}
                $scheduleState.Text="النسخ التلقائي: $plan`r`nالموعد القادم: $next`r`nآخر محاولة: $run $outcome"
                $scheduleState.ForeColor=if($sc.last_outcome -in @('failed','deferred_open_shift','deferred_busy','unconfirmed')){$warning}else{$dark}
            }catch{$u.schedule=$null;$scheduleState.Text='تعذر تأكيد الجدولة الحالية. حدّث الحالة أو راجع الدعم.';$scheduleState.ForeColor=$warning}
        }
        function RenderStatus{
            $r=$u.status;if(-not $r){return}
            $app=([string]$r.application) -replace '-[a-f0-9]{40}$',''
            $services=if(-not $r.http_ready -or @($r.services).Count -lt 2 -or @($r.services|Where-Object{$_ -ne 'Running'}).Count){'تحتاج مراجعة'}else{'تعمل'}
            $backup=if($r.last_backup_utc){Ltr (([DateTimeOffset]::Parse($r.last_backup_utc)).ToLocalTime().ToString('yyyy-MM-dd HH:mm'))}else{'لا توجد نسخة موثقة'}
            $last=if($r.last_check_utc){Ltr (([DateTimeOffset]::Parse($r.last_check_utc)).ToLocalTime().ToString('yyyy-MM-dd HH:mm'))}else{'لم يتم الفحص'}
            $channel=switch -CaseSensitive ([string]$r.domain){'beta'{'تجريبية (Beta)'} 'stable'{'مستقرة (Stable)'} default{'غير معروفة'}}
            $rt=if($r.runtime){Ltr "PHP $($r.runtime.php)  •  Apache $($r.runtime.apache)  •  MariaDB $($r.runtime.mariadb)  •  VC++ $($r.runtime.vc)"}else{'غير متاحة'}
            $shift=if($null -eq $r.open_shifts){'غير متاح'}else{Ltr ([string]$r.open_shifts)}
            $identityLine=if($instance){"النسخة: $(Ltr ([string]$instance.name))     |     المنفذ المحلي: $(Ltr ([string]$instance.http_port))"}else{'النسخة والمنفذ المحلي: غير متاحين'}
            $backupState.Text="آخر نسخة موثقة: $backup";$deviceState.Text=if($u.gatewayDenied){'الجهاز مسجل محليًا — صلاحية التحديث غير متاحة'}elseif($r.gateway_configured){'حالة التسجيل: الجهاز مسجل محليًا'}else{'حالة التسجيل: الجهاز غير مسجل'}
            $healthState.Text="الخدمات: $services     |     الورديات المفتوحة: $shift"
            $healthState.ForeColor=if($services -ceq 'تعمل'){$green}else{$warning}
            $healthState.BackColor=if($services -ceq 'تعمل'){[Drawing.Color]::FromArgb(230,245,237)}else{[Drawing.Color]::FromArgb(255,243,226)}
            $status.Text="$identityLine`r`nإصدار التطبيق: $(Ltr $app)     |     مدير الصيانة: $(Ltr ([string]$r.manager))`r`nقناة التحديث: $channel`r`nبيئة التشغيل: $rt"
            $lastTimes.Text="آخر نسخة احتياطية: $backup     |     آخر فحص مؤكد: $last"
            RenderBackupSchedule
        }
        function SetStatusUnknown{
            $u.status=$null;$u.onlineBackup=$false
            $healthState.Text='حالة الخدمات والورديات غير مؤكدة — حدّث الحالة مجددًا.'
            $healthState.ForeColor=$warning;$healthState.BackColor=[Drawing.Color]::FromArgb(255,243,226)
            $status.Text=$initialStatus+"`r`n"+'الإصدار وبيئة التشغيل: لم يتم التأكد من الحالة الحالية.'
            $backupState.Text='آخر نسخة موثقة: تعذر التحقق من الحالة الحالية';$u.schedule=$null;$scheduleState.Text='تعذر التحقق من الجدولة التلقائية.'
            $deviceState.Text='حالة التسجيل: تعذر التحقق'
            $lastTimes.Text='آخر نسخة وآخر فحص مؤكد: تعذر التحقق'
        }
        function RenderSupportStatus{
            try{
                $f=(Get-PosCenterSupportSnapshot $InstallRoot).last_failure
                if(-not $f){$supportState.Text='آخر عطل مسجل: لا يوجد عطل محفوظ.';$supportState.ForeColor=$muted;return}
                $operation=switch -CaseSensitive ($f.operation){
                    'CenterStatus'{'قراءة الحالة'} 'Check'{'فحص التحديثات'} 'Download'{'التنزيل'} 'Import'{'الاستيراد'} 'Backup'{'النسخ الاحتياطي'} 'ScheduleBackup'{'جدولة النسخ'} 'Enroll'{'تسجيل الجهاز'} 'RotateCredential'{'تجديد الاعتماد'} 'ManagerUpdate'{'تحديث مدير الصيانة'} default{'الصيانة أو الاسترداد'}
                }
                $when=Ltr (([DateTimeOffset]::Parse([string]$f.time_utc)).ToLocalTime().ToString('yyyy-MM-dd HH:mm'))
                $reason=switch -CaseSensitive ([string]$f.code){
                    'not_connected'{'لم يُسجل الجهاز للتحديث عبر الإنترنت. يمكنك الاستيراد من USB.';break}
                    {$_ -cin @('network','archive_interrupted','native_timeout')}{'تعذر الاتصال أو انقطع تنزيل الحزمة. أعد المحاولة عند توفر الاتصال.';break}
                    'capacity'{'المساحة غير كافية. حرّر مساحة آمنة ثم أعد الفحص.';break}
                    'open_shift'{'أغلق الورديات ثم حدّث الحالة قبل التثبيت أو النسخ.';break}
                    'gateway_access_denied'{'رفضت البوابة صلاحية التحديث؛ البيع المحلي مستمر. راجع الدعم.';break}
                     'gateway_authorization'{'تعذر تأكيد صلاحية تنزيل التحديث. راجع الدعم.';break}
                    'compatibility'{'الإصدار لا يتوافق مع حالة الجهاز الحالية. أعد الفحص.';break}
                    'permission'{'العملية تحتاج مسؤولًا مخولًا أو انتظار صيانة قائمة.';break}
                    {$_ -cin @('archive_digest','archive_size','archive_range_length','delivery_inventory','delivery_copy')}{'تعذر التحقق من سلامة الحزمة. استورد أو نزّل نسخة معتمدة.';break}
                    'pending'{'الصيانة تحتاج استردادًا أو مراجعة. لا تحذف الملفات يدويًا.';break}
                    default{'تعذر تأكيد اكتمال العملية. احفظ تقرير الدعم للمراجعة.'}
                }
                $supportState.Text="آخر عطل محفوظ: $operation — $when"+[Environment]::NewLine+$reason+[Environment]::NewLine+"رمز الدعم: $(Ltr ([string]$f.code))"
                $supportState.ForeColor=$warning
            }catch{$supportState.Text='تعذر قراءة سجل الدعم. يمكنك حفظ تقرير أو إعادة المحاولة.';$supportState.ForeColor=$warning}
        }
        function CapacityReady([object]$Offer){
            if(-not $Offer){return $false}
            if($Offer.PSObject.Properties['space']){return [bool]$Offer.space.sufficient}
            return $true
        }
        function RuntimeLabel([object]$Result){
            if($Result.PSObject.Properties['package_type'] -and $Result.package_type -eq 'manager'){return 'تحديث مدير الصيانة'}
            if(-not $Result.PSObject.Properties['package_type'] -or $Result.package_type -ne 'runtime'){return 'تحديث التطبيق'}
            return 'مكونات التشغيل: '+(@($Result.components.PSObject.Properties.Name) -join ' / ')
        }
        function SpaceText([object]$Result){
            if(-not $Result.PSObject.Properties['space']){return ''}
            $s=$Result.space
            function MB([long]$Bytes){[Math]::Round($Bytes/1MB,1)}
            $txt="المساحة المطلوبة: $(MB $s.required_bytes) ميغابايت | المتاحة: $(MB $s.available_bytes) | النقص: $(MB $s.shortfall_bytes)"
            if($s.PSObject.Properties['download_bytes']){$txt+="`r`nمتبقي للتنزيل: $(MB $s.download_bytes) ميغابايت"}
            if($s.PSObject.Properties['system_required_bytes'] -and $s.system_required_bytes -gt 0){$txt+="`r`nقرص Windows: المطلوب $(MB $s.system_required_bytes)، المتاح $(MB $s.system_available_bytes)، النقص $(MB $s.system_shortfall_bytes) ميغابايت"}
            return $txt
        }
        function DisplaySelectedOffer{
            if(-not $u.offer){return}
            $o=$u.offer;$componentText=if($o.PSObject.Properties['components']){(@($o.components.PSObject.Properties|ForEach-Object{"$($_.Name): $($_.Value.from) ← $($_.Value.to)"}) -join "`r`n")}else{''}
            $banner.Text=if(CapacityReady $o){'تحديث متاح ومعلوماته موقعة.'}else{'المساحة غير كافية. حرّر مساحة ثم أعد الفحص؛ البيع مستمر.'}
            $detail.Text="$(RuntimeLabel $o) — الإصدار: $($o.version)`r`nالحجم: $([Math]::Round($o.archive_bytes/1MB,2)) ميغابايت`r`n$componentText`r`n$(SpaceText $o)`r`n$($o.notes)"
            $u.updateDetails=$detail.Text
        }
        $selector.Add_SelectedIndexChanged({
            if($u.busy -or $selector.SelectedIndex -lt 0 -or $selector.SelectedIndex -ge @($u.offers).Count){return}
            $u.offer=@($u.offers)[$selector.SelectedIndex];$u.delivery=$null;$u.verify=$null
            # A newly selected offer is not the previous operation's result.
            if($u.timelineAction -cne 'Check'){$u.timeline=@();$u.timelineAction='';$u.timelinePage='';$u.timelineDetails='';$u.timelineText=''}
            DisplaySelectedOffer;RefreshControls
        })
        function UpdateDetailVisibility{
            # A running operation stays visible across workspaces. After it
            # finishes, retain details only in its own workspace. The update
            # tab exposes actual offer or operation information, not an empty panel.
            $selected=[string]$tabs.SelectedTab.Text
            $updateResult=$selected -ceq 'التحديثات' -and ($null -ne $u.offer -or (VerifiedDelivery $u.verify $u.delivery))
            $show=$u.busy -or $updateResult -or ($u.timeline.Count -gt 0 -and $u.timelinePage -ceq $selected)
            $detailHeading.Text=if($u.busy){'الإجراء الجاري — المراحل والتفاصيل'}elseif($u.timeline.Count -gt 0 -and $u.timelinePage -ceq $selected){'نتيجة آخر إجراء — المراحل والتفاصيل'}else{'معلومات التحديث'}
            if(-not $u.busy -and $selected -ceq 'التحديثات' -and $u.timelinePage -cne $selected){$detail.Text=$u.updateDetails}
            elseif(-not $u.busy -and $u.timeline.Count -gt 0 -and $u.timelinePage -ceq $selected -and $detail.Text -cne $u.timelineText){RenderCenterTimeline}
            $detailHeading.Visible=$show;$detail.Visible=$show;$progress.Visible=$u.busy
        }
        function VerifiedDelivery([object]$Result,[string]$Directory){
            try{
                if(-not $Result -or -not $Directory -or $Result.state -cnotin @('verified_download','verified_import') -or $Result.active -isnot [bool] -or $Result.active -or $Result.delivery -cne $Directory -or $Result.package_type -cnotin @('application','runtime','manager')){return $false}
                if($Result.package_type -ceq 'manager' -and (-not $Result.PSObject.Properties['payload_verified'] -or $Result.payload_verified -ne $true)){return $false}
                return $true
            }catch{return $false}
        }
        function RefreshControls{
            UpdateDetailVisibility
            $ready=-not $u.busy
            $u.recoveryPlan=Get-PosCenterRecoveryPlan $InstallRoot $u.status
            $normal=$ready -and $u.recoveryPlan.mode -ceq 'none'
            $check.Enabled=$normal;$import.Enabled=$normal;$refresh.Enabled=$ready;$support.Enabled=$ready;$selector.Enabled=$normal
            $enroll.Enabled=$normal
            $backupButton.Enabled=$normal -and ($u.onlineBackup -or ($null -ne $u.status.open_shifts -and $u.status.open_shifts -eq 0))
            $scheduleButton.Enabled=$normal -and $null -ne $u.schedule
            $verifiedDelivery=VerifiedDelivery $u.verify $u.delivery
            $download.Enabled=$normal -and $null -ne $u.offer -and $u.offer.compatible -and (CapacityReady $u.offer) -and -not $verifiedDelivery
            $apply.Text=if($u.recoveryPlan.action){'استكمال الاسترداد'}else{'تثبيت التحديث'}
            $verifiedManager=$verifiedDelivery -and $u.verify.PSObject.Properties['package_type'] -and $u.verify.package_type -ceq 'manager' -and $u.verify.PSObject.Properties['payload_verified'] -and $u.verify.payload_verified
            $apply.Enabled=$ready -and (($u.recoveryPlan.action -ne '') -or ($normal -and $verifiedDelivery -and ($verifiedManager -or ($null -ne $u.status.open_shifts -and $u.status.open_shifts -eq 0)) -and (CapacityReady $u.verify)))
            $cancel.Enabled=$u.busy -and $u.action -eq 'Download' -and -not $u.cancelled
            if($u.busy){$progress.Style='Marquee';$progress.MarqueeAnimationSpeed=30}else{$progress.MarqueeAnimationSpeed=0;$progress.Style='Continuous';$progress.Value=0}
            $form.UseWaitCursor=$u.busy
            foreach($panel in $rows){foreach($b in @($panel.Controls|Where-Object{$_ -is [Windows.Forms.Button]})){
                $b.BackColor=if(-not $b.Enabled){$disabled}elseif([bool]$b.Tag){$green}else{[Drawing.Color]::White}
                $b.ForeColor=if(-not $b.Enabled){$muted}elseif([bool]$b.Tag){[Drawing.Color]::White}else{$dark}
                $b.FlatAppearance.BorderColor=if($b.Enabled){$green}else{$disabled}
            }}
            $banner.ForeColor=if($u.error -or ($u.status -and $u.status.pending)){$warning}else{$green}
            RenderGuidance $verifiedManager
            if($tabs.SelectedTab -eq $supportPage.page -and -not $u.busy){RenderSupportStatus}
        }
        function RenderGuidance([bool]$VerifiedManager){
            $unavailable=if($u.busy){'انتظر اكتمال الإجراء الجاري.'}elseif(-not $u.status){'انتقل إلى الحالة ثم اختر تحديث حالة النظام.'}elseif($u.recoveryPlan.mode -ne 'none'){'يلزم استكمال الصيانة أو مراجعة الدعم قبل إجراء جديد.'}else{''}
            $closed=$u.status -and $null -ne $u.status.open_shifts -and $u.status.open_shifts -eq 0
            $updateGuide.Text=if($u.busy){$unavailable}elseif($u.recoveryPlan.action){'الخطوة التالية: استكمال الاسترداد من السجل المحمي، ثم التحقق من الحالة.'}elseif($unavailable){$unavailable}elseif(VerifiedDelivery $u.verify $u.delivery){
                if(-not(CapacityReady $u.verify)){'الحزمة متحقق منها، لكن المساحة لا تكفي للتثبيت.'}
                elseif($VerifiedManager){'الحزمة جاهزة. الخطوة التالية: اعتماد تحديث مدير الصيانة. لا يتوقف البيع.'}
                elseif(-not $closed){'الحزمة جاهزة. أغلق جميع الورديات ثم حدّث الحالة قبل التثبيت.'}
                else{'الحزمة جاهزة. الخطوة التالية: مراجعة وتأكيد التثبيت.'}
            }elseif($u.gatewayDenied){'صلاحية التحديث غير متاحة. تواصل مع الدعم أو استورد حزمة USB موقعة.'}elseif($u.offer -and -not(CapacityReady $u.offer)){'حرّر مساحة التخزين ثم أعد الفحص.'}elseif($u.offer -and $u.offer.compatible){'الخطوة التالية: تنزيل الحزمة أو استئنافها؛ لا يتغير النظام المحلي.'}elseif(-not $u.status.gateway_configured){'الجهاز غير مسجل للتحديث عبر الإنترنت. يمكنك استيراد حزمة USB موقعة.'}else{'الخطوة التالية: فحص التحديثات أو استيراد حزمة محلية موقعة.'}
            $backupGuide.Text=if($unavailable){$unavailable}elseif($u.onlineBackup){'جاهز للنسخ المشفر دون إغلاق الورديات أو إيقاف البيع. قد يؤجل النسخ عند تعارض عملية أخرى.'}elseif(-not $closed){'النسخة الحالية تحتاج تحديثًا لدعم النسخ أثناء البيع؛ أغلق الورديات للنسخ بالنمط القديم.'}else{'جاهز للنسخ المشفر بالنمط القديم بعد تأكيدك.'}
            $deviceGuide.Text=if($unavailable){$unavailable}elseif($u.gatewayDenied){'آخر فحص لم يقبل صلاحية التحديث. راجع الدعم لاستعادة الوصول؛ البيع المحلي مستمر.'}elseif($u.status.gateway_configured){'الاعتماد محفوظ محليًا؛ افحص التحديثات للتحقق من الوصول.'}else{'استخدم عنوان التحديث ورمز التفعيل من الدعم للتسجيل؛ لا يلزم للبيع المحلي.'}
            $updateGuide.ForeColor=if($unavailable -or $u.gatewayDenied -or ($u.delivery -and -not $VerifiedManager -and -not $closed)){$warning}else{$dark}
            $backupGuide.ForeColor=if($unavailable -or -not $closed){$warning}else{$dark}
            $deviceGuide.ForeColor=if($unavailable -or $u.gatewayDenied){$warning}else{$dark}
        }
        function RenderCenterTimeline{
            if(-not $u.timeline.Count){return}
            $detail.Clear()
            foreach($entry in $u.timeline){
                $detail.SelectionStart=$detail.TextLength
                $detail.SelectionColor=switch($entry.kind){'done'{$green} 'warning'{$warning} 'error'{[Drawing.Color]::Firebrick} default{$muted}}
                $tag=switch($entry.kind){'done'{'تم'} 'warning'{'تنبيه'} 'error'{'تعثر'} default{'جارٍ'}}
                $detail.AppendText("[$tag] $($entry.text)`r`n")
            }
            if($u.timelineDetails){
                $detail.SelectionStart=$detail.TextLength;$detail.SelectionColor=$dark
                $detail.AppendText("`r`nالتفاصيل:`r`n$($u.timelineDetails)")
            }
            $u.timelineText=$detail.Text
            $detail.SelectionStart=$detail.TextLength;$detail.ScrollToCaret()
        }
        function AddCenterTimeline([string]$Key,[string]$Text,[string]$Kind){
            if(-not $u.timelineAction -or @($u.timeline|Where-Object{$_.key -ceq $Key}).Count){return}
            $u.timeline+=@([pscustomobject]@{key=$Key;text=$Text;kind=$Kind})
            RenderCenterTimeline
        }
        function BeginCenterTimeline([string]$Action,[string]$Message){
            if($Action -ceq 'CenterStatus'){return}
            $u.timeline=@();$u.timelineAction=$Action;$u.timelinePage=switch($Action){'Backup'{'النسخ الاحتياطي'} 'ScheduleBackup'{'النسخ الاحتياطي'} 'Enroll'{'الجهاز'} 'RotateCredential'{'الجهاز'} default{'التحديثات'}};$u.timelineDetails='';$u.timelineText='';$u.timelineExpected=''
            if($u.verify -and $u.verify.PSObject.Properties['id']){$u.timelineExpected=[string]$u.verify.id}
            $u.timelineStarted=[DateTimeOffset]::UtcNow;$u.timelineNextRead=$u.timelineStarted
            $u.timelineExisting=@()
            if($Action -ceq 'Apply'){try{$u.timelineExisting=@(Get-ChildItem -LiteralPath (Join-Path $InstallRoot 'control') -Directory -Force|Where-Object{$_.Name -cmatch '^[a-f0-9]{32}$'}|ForEach-Object Name)}catch{}}
            AddCenterTimeline 'started' $Message 'working'
        }
        function ObserveCenterTimeline([switch]$Final){
            if(-not $u.timelineAction -or $u.timelineAction -cnotin @('Apply','RuntimeApply','RuntimeRecover','ManagerUpdate','Backup')){return}
            if(-not $Final -and [DateTimeOffset]::UtcNow -lt $u.timelineNextRead){return}
            $u.timelineNextRead=[DateTimeOffset]::UtcNow.AddMilliseconds(750)
            foreach($e in @(Get-PosCenterObservedMilestones $InstallRoot $u.timelineAction $u.timelineExpected $u.timelineExisting $u.timelineStarted)){if($e){AddCenterTimeline ([string]$e.key) ([string]$e.text) ([string]$e.kind)}}
        }
        function FinishCenterTimeline([string]$Message,[string]$Kind,[switch]$KeepDetails){
            if(-not $u.timelineAction){return}
            if($KeepDetails -and $detail.Text -cne $u.timelineText){$u.timelineDetails=$detail.Text}
            AddCenterTimeline 'result' $Message $Kind
            $detail.SelectionStart=0;$detail.ScrollToCaret()
            $u.timelineAction=''
        }
        function StartCenter([string]$Action,[hashtable]$Parameters,[string]$Message){
            if($u.busy){return}
            if($Action -notin @('CenterStatus','Check','Download','Import','Apply','RuntimeApply','RuntimeRecover','RecoverManager','ResumeLan','ManagerUpdate','Enroll','RotateCredential','Backup','ScheduleBackup')){throw 'Unsupported desktop action.'}
            $u.supportId=[guid]::NewGuid().ToString('N');$u.lastAttempt=$Action
            if(-not(Write-PosCenterSupportEvent $InstallRoot $u.supportId $Action 'started' 'none')){$u.supportLogHealthy=$false}
            $u.busy=$true;$u.cancelled=$false;$u.stop=$null;$u.action=$Action;$banner.Text=$Message;BeginCenterTimeline $Action $Message;RefreshControls
            $u.worker=[PowerShell]::Create()
            [void]$u.worker.AddScript({
                param($FixedLauncher,$Root,$Mode,$Parameters)
                $ErrorActionPreference='Stop';$WarningPreference='SilentlyContinue'
                & $FixedLauncher -InstallRoot $Root -Action $Mode @Parameters
            }.ToString()).AddArgument($Launcher).AddArgument($InstallRoot).AddArgument($Action).AddArgument($Parameters)
            try{$u.async=$u.worker.BeginInvoke()}catch{$u.worker.Dispose();$u.worker=$null;$u.busy=$false;$banner.Text='تعذر بدء العملية.';if(-not(Write-PosCenterSupportEvent $InstallRoot $u.supportId $Action 'failed' 'start_failed')){$u.supportLogHealthy=$false};RefreshControls}
        }
        $timer=New-Object Windows.Forms.Timer;$timer.Interval=250
        $timer.Add_Tick({
            if(-not $u.async){return}
            if(-not $u.async.IsCompleted){
                ObserveCenterTimeline
                if($u.action -eq 'Download' -and $u.offer -and $u.offer.archive_sha256 -cmatch '^[a-f0-9]{64}$'){
                    try{
                        $part=Join-Path $InstallRoot ('control\gateway-cache\'+$u.offer.archive_sha256+'.part')
                        if(Test-Path -LiteralPath $part){
                            Assert-PosGatewayPath $part
                            $progress.Style='Continuous';$progress.Value=[Math]::Min(100,[int](100*(Get-Item -LiteralPath $part).Length/$u.offer.archive_bytes))
                            if(-not $u.cancelled){$banner.Text="تنزيل الحزمة: $($progress.Value)% — يمكنك متابعة المبيعات.";if($progress.Value -gt 0){AddCenterTimeline 'download_bytes' 'بدأ استلام بيانات الحزمة؛ النسبة المعروضة من الحجم الفعلي.' 'working'}}
                        }
                    }catch{}
                }
                return
            }
            if($u.stop -and -not $u.stop.IsCompleted){return}
            ObserveCenterTimeline -Final
            $action=$u.action;$supportId=$u.supportId;$result=$null;$failure=$null;$failureCode='unknown_failure'
            try{
                $out=$u.worker.EndInvoke($u.async)
                if($u.worker.HadErrors){throw $u.worker.Streams.Error[0]}
                $result=($out|Out-String)|ConvertFrom-Json -ErrorAction Stop
            }catch{if($LayoutProbe){Write-Host ('CENTER background failure: '+$action+' id='+$_.FullyQualifiedErrorId)};$failureCode=Get-PosCenterSupportCode $_.Exception;$failure=Get-PosCenterActionErrorText $_.Exception.Message $failureCode}
            finally{if($u.stop){try{$u.worker.EndStop($u.stop)}catch{};$u.stop=$null};$u.worker.Dispose();$u.worker=$null;$u.async=$null;$u.busy=$false}
            if($u.cancelled){if(-not(Write-PosCenterSupportEvent $InstallRoot $supportId $action 'cancelled' 'none')){$u.supportLogHealthy=$false};$u.cancelled=$false;$u.delivery=$null;$u.verify=$null;$banner.Text='توقف التنزيل. اختر تنزيل / استئناف للمتابعة.';FinishCenterTimeline $banner.Text 'warning';RefreshControls;return}
            if($failure){if($failureCode -ceq 'gateway_access_denied'){Set-PosCenterGatewayDenial $u;$selector.Items.Clear();$selector.Visible=$false;$deviceState.Text='الجهاز مسجل محليًا — صلاحية التحديث غير متاحة';$u.updateDetails=$failure};if($action -ceq 'CenterStatus'){SetStatusUnknown};if($action -ceq 'ScheduleBackup'){RenderBackupSchedule};if(-not(Write-PosCenterSupportEvent $InstallRoot $supportId $action 'failed' $failureCode)){$u.supportLogHealthy=$false};$u.error=$failure;$banner.Text=$failure;if($action -in @('Apply','RuntimeApply','RuntimeRecover','RecoverManager','ResumeLan','ManagerUpdate')){$u.delivery=$null;$u.verify=$null;$u.status=$null};FinishCenterTimeline $failure 'error';RefreshControls;return}
            $u.error='';$u.last_result=$action
            $recordState='attention';$recordCode='unconfirmed_result'
            $rs=if($result -and $result.PSObject.Properties['state']){[string]$result.state}else{''}
            if($rs -in @('aborted','restart_required','not_connected')){$recordCode=$rs}
            $ack=switch($action){
                'CenterStatus'{$rs -ceq 'center_status'}
                'Check'{$rs -ceq 'verified_catalog'}
                {$_ -in @('Download','Import')}{if($result -and $result.PSObject.Properties['delivery']){VerifiedDelivery $result ([string]$result.delivery)}else{$false}}
                'ManagerUpdate'{Test-PosCenterManagerCommit $result $u.verify}
                'RecoverManager'{$rs -cin @('committed','aborted') -and $result.PSObject.Properties['transaction'] -and $result.transaction -ceq $u.recoveryExpected -and -not(Test-Path -LiteralPath (Join-Path $InstallRoot 'control\manager-pending.json'))}
                'ResumeLan'{$rs -ceq 'lan_restored' -and $result.PSObject.Properties['certificate_unchanged'] -and $result.certificate_unchanged -eq $true -and -not(Test-Path -LiteralPath (Join-Path $InstallRoot 'control\update-lan-continuation.json'))}
                {$_ -in @('Apply','RuntimeApply','RuntimeRecover')}{$rs -cin @('application_update_complete','committed')}
                'Backup'{$result -and $result.PSObject.Properties['sha256'] -and [string]$result.sha256 -cmatch '^[a-f0-9]{64}$'}
                'ScheduleBackup'{$rs -ceq 'backup_schedule_status' -and $result.PSObject.Properties['enabled'] -and $result.enabled -is [bool]}
                'Enroll'{$rs -cin @('enrolled','already_enrolled')}
                'RotateCredential'{$rs -ceq 'rotated'}
                default{$false}
            }
            if($ack){$recordState='done';$recordCode='none';$u.last_success=$action}
            if(-not(Write-PosCenterSupportEvent $InstallRoot $supportId $action $recordState $recordCode)){$u.supportLogHealthy=$false}
            switch($action){
                'CenterStatus'{
                    if(-not $ack){SetStatusUnknown;$u.error='لم يتم تأكيد حالة النظام. حدّث الحالة مجددًا.';$banner.Text=$u.error;RefreshControls;return}
                    $u.status=$result
                    RenderStatus
                    $plan=Get-PosCenterRecoveryPlan $InstallRoot $result
                    if($plan.action -and $tabs.SelectedTab -eq $overviewPage.page){$tabs.SelectedTab=$updatePage.page}
                    $banner.Text=switch($plan.mode){
                        'runtime'{'يوجد استرداد لمكونات التشغيل؛ اختر استكمال الاسترداد.'}
                        'manager'{'يوجد استرداد لمدير الصيانة؛ اختر استكمال الاسترداد.'}
                        'lan'{'يوجد استكمال لاستعادة الشبكة السابقة؛ اختر استكمال الاسترداد.'}
                        'support'{'حالة الصيانة غير مكتملة أو غير مؤكدة. احفظ تقرير الدعم؛ لا تعِد التثبيت أو تحذف البيانات.'}
                        default{if($result.open_shifts -gt 0){'يمكن الفحص والتنزيل الآن. أغلق الورديات قبل التثبيت.'}else{'حالة النظام محدّثة.'}}
                    }
                }
                'Check'{
                    $u.offer=$null;$u.delivery=$null;$u.verify=$null;$u.offers=@();$selector.Items.Clear();$selector.Visible=$false
                    if($result.state -in @('not_connected','verified_catalog','no_eligible_release')){$u.gatewayDenied=$false;if($u.status){RenderStatus}}
                     if($result.state -eq 'not_connected'){$banner.Text='الجهاز غير مسجل. يمكنك استخدام حزمة USB الموقعة.';$detail.Text='سجل الجهاز لتفعيل التحديثات عبر الإنترنت.'}
                    elseif($result.state -eq 'verified_catalog'){
                        $appOffers=@($result.offers|Where-Object{$_.compatible -and $_.package_type -eq 'application'}|Sort-Object sequence -Descending)
                        $runtimeOffers=@($result.offers|Where-Object{$_.compatible -and $_.package_type -eq 'runtime'}|Sort-Object sequence)
                        $managerOffers=@($result.offers|Where-Object{$_.compatible -and $_.package_type -eq 'manager'}|Sort-Object sequence)
                        $eligible=@($appOffers)+@($managerOffers)+@($runtimeOffers)
                        if($eligible.Count){
                            $u.offers=$eligible
                            foreach($o in $eligible){[void]$selector.Items.Add([pscustomobject]@{label="$(RuntimeLabel $o) — $($o.version)"})}
                            $selector.Visible=$eligible.Count -gt 1;$selector.SelectedIndex=0;$u.offer=$eligible[0];DisplaySelectedOffer
                        }
                        elseif(@($result.offers).Count){$banner.Text='يوجد تحديث غير متوافق مع هذا الجهاز.';$detail.Text='تواصل مع الدعم لمراجعة متطلبات مدير الصيانة أو بيئة التشغيل.'}
                        else{$banner.Text='لا يوجد تحديث متوافق أحدث متاح.';$detail.Text='الإصدار المثبت هو المتاح لجهازك.'}
                    }else{$banner.Text='لا يوجد إصدار متاح لجهازك.';$detail.Text='يمكنك التحقق لاحقًا دون التأثير على المبيعات.'}
                    if($ack -and $u.status){$u.status.last_check_utc=[DateTime]::UtcNow.ToString('o');RenderStatus}
                    $u.updateDetails=$detail.Text
                }
                {$_ -in @('Download','Import')}{
                    if(-not $ack){$banner.Text='لم يتم التحقق من الحزمة.';break}
                    $u.delivery=[string]$result.delivery;$u.verify=$result;$banner.Text='الحزمة جاهزة ومتحقق منها. لم يتغير النظام المحلي.'
                    $instruction=if($result.PSObject.Properties['package_type'] -and $result.package_type -ceq 'manager'){'تحديث المدير مستقل ولا يوقف البيع. بعد اكتمال التحديث سيعيد مركز الصيانة فتح نفسه تلقائيًا.'}else{'يلزم إغلاق الورديات والتأكيد قبل التثبيت.'}
                    $detail.Text="$(RuntimeLabel $result) — الإصدار: $($result.version)`r`nالحجم: $([Math]::Round($result.archive_bytes/1MB,2)) ميغابايت`r`n$(SpaceText $result)`r`n$($result.notes)`r`n$instruction"
                    $u.updateDetails=$detail.Text
                }
                'ManagerUpdate'{
                    $expected=$u.verify
                    $u.delivery=$null;$u.verify=$null;$u.offer=$null;$u.offers=@();$selector.Items.Clear();$selector.Visible=$false;$u.updateDetails='افحص التحديثات مجددًا لعرض معلومات الحزم المتاحة.'
                    if(-not(Test-PosCenterManagerCommit $result $expected)){$banner.Text='لم يتأكد اكتمال تحديث مدير الصيانة. راجع الحالة أو تواصل مع الدعم.';$detail.Text=$banner.Text;break}
                    $banner.Text='تم التحديث بنجاح. جارٍ إعادة فتح مركز الصيانة تلقائيًا…';$detail.Text=$banner.Text
                    FinishCenterTimeline $banner.Text 'done'
                    $u.restartRequested=$true
                    $form.Close();return
                }
                {$_ -in @('RecoverManager','ResumeLan')}{
                    $u.delivery=$null;$u.verify=$null;$u.offer=$null;$u.offers=@();$selector.Items.Clear();$selector.Visible=$false;$u.updateDetails='افحص التحديثات مجددًا لعرض معلومات الحزم المتاحة.'
                    if(-not $ack){$u.status=$null;$banner.Text='لم يتم تأكيد الاسترداد. حدّث الحالة واحفظ تقرير الدعم.';$detail.Text=$banner.Text;break}
                    $banner.Text=if($action -ceq 'ResumeLan'){'تم استعادة الشبكة المحلية بالشهادة السابقة.'}elseif($rs -ceq 'committed'){'تم تأكيد المدير الحالي. جارٍ إعادة فتح مركز الصيانة.'}else{'تم إغلاق عملية تحديث المدير دون تغيير النسخة السابقة.'}
                    FinishCenterTimeline $banner.Text 'done'
                    if($action -ceq 'RecoverManager' -and $rs -ceq 'committed'){$u.restartRequested=$true;$form.Close();return}
                    $detail.Text=$banner.Text;StartCenter 'CenterStatus' @{} 'جارٍ تأكيد حالة النظام بعد الاسترداد…'
                }
                {$_ -in @('Apply','RuntimeApply','RuntimeRecover')}{
                    $u.delivery=$null;$u.verify=$null;$u.offer=$null;$u.offers=@();$selector.Items.Clear();$selector.Visible=$false;$u.updateDetails='افحص التحديثات مجددًا لعرض معلومات الحزم المتاحة.'
                    if($result.state -eq 'restart_required'){$banner.Text='أعد تشغيل Windows ثم افتح مركز الصيانة واختر استكمال الاسترداد. لا تعد تثبيت النظام.'}
                    elseif($result.state -eq 'aborted'){$banner.Text='استعيد الإصدار السابق. يمكنك إعادة الفحص والمحاولة.'}
                    elseif($result.state -notin @('application_update_complete','committed')){$banner.Text='راجع نتيجة التحديث مع المسؤول.'}
                    else{$banner.Text='تم تثبيت التحديث بنجاح.'}
                    $detail.Text=$banner.Text
                    StartCenter 'CenterStatus' @{} 'جارٍ التأكد من حالة النظام بعد التحديث…'
                }
                'Backup'{if($rs -ceq 'deferred_busy'){$banner.Text='تأجل النسخ لأن عملية أخرى قيد التنفيذ. حاول بعد قليل؛ البيع مستمر.';$detail.Text=$banner.Text}elseif($ack){$detail.Text='تم إنشاء النسخة الاحتياطية المشفرة والتحقق منها.';StartCenter 'CenterStatus' @{} 'جارٍ تأكيد حالة النسخ الاحتياطي…'}else{$banner.Text='لم يتم تأكيد النسخة الاحتياطية. حدّث الحالة واحفظ تقرير الدعم.';$detail.Text=$banner.Text}}
                'ScheduleBackup'{RenderBackupSchedule;$banner.Text=if($ack -and $u.schedule){'تم تأكيد إعداد الجدولة.'}else{'تعذر تأكيد إعداد الجدولة. حدّث الحالة.'};$detail.Text=$banner.Text}
                'RotateCredential'{if($ack){$u.gatewayDenied=$false;$detail.Text='تم تجديد اعتماد الجهاز بأمان.';StartCenter 'CenterStatus' @{} 'جارٍ تحديث حالة التسجيل…'}else{$banner.Text='لم يتم تأكيد تجديد الاعتماد؛ حدّث الحالة قبل المحاولة.';$detail.Text=$banner.Text}}
                'Enroll'{if($ack){$u.gatewayDenied=$false;$banner.Text='تم تسجيل الجهاز. يمكنك فحص التحديثات.';StartCenter 'CenterStatus' @{} 'جارٍ تحديث حالة التسجيل…'}else{$banner.Text='لم يتم تأكيد تسجيل الجهاز؛ حدّث الحالة قبل المحاولة.';$detail.Text=$banner.Text}}
            }
            if($action -ne 'CenterStatus' -and $u.timelineAction){
                $outcomeKind='warning';$outcomeText=$banner.Text
                switch($action){
                    'Check'{if($result.state -ceq 'verified_catalog'){$outcomeKind='done';$outcomeText='تم التحقق من بيان الإصدارات الموقّع.'}}
                    {$_ -cin @('Download','Import')}{if($ack){$outcomeKind='done';$outcomeText='الحزمة جاهزة بعد التحقق؛ لم يتغير التثبيت المحلي.'}}
                    {$_ -cin @('Apply','RuntimeApply','RuntimeRecover')}{if($result.state -cin @('application_update_complete','committed')){$outcomeKind='done';$outcomeText='اكتملت عملية التحديث وتأكيد النتيجة.'}elseif($result.state -ceq 'aborted'){$outcomeText='تمت استعادة الإصدار السابق.'}elseif($result.state -ceq 'restart_required'){$outcomeText='يلزم إعادة تشغيل Windows يدويًا لاستكمال الاسترداد.'}}
                    'Backup'{if($result.PSObject.Properties['sha256'] -and [string]$result.sha256 -cmatch '^[a-f0-9]{64}$'){$outcomeKind='done';$outcomeText='تم إنشاء النسخة المشفرة والتحقق منها.'}}
                    'ScheduleBackup'{if($ack -and $u.schedule){$outcomeKind='done';$outcomeText='تم تأكيد إعداد الجدولة.'}}
                    'Enroll'{if($ack){$outcomeKind='done';$outcomeText='تم تسجيل الجهاز بنجاح.'}}
                    'RotateCredential'{if($ack){$outcomeKind='done';$outcomeText='تم تجديد اعتماد الجهاز بنجاح.'}}
                }
                FinishCenterTimeline $outcomeText $outcomeKind -KeepDetails
            }
            RefreshControls
        })
        $check.Add_Click({$u.offer=$null;$u.delivery=$null;$u.verify=$null;StartCenter 'Check' @{} 'جارٍ فحص التحديثات والتحقق من معلومات الإصدار…'})
        $cancel.Add_Click({if($cancel.Enabled -and $u.worker){$u.cancelled=$true;$cancel.Enabled=$false;$banner.Text='جارٍ إيقاف التنزيل بأمان…';try{$u.stop=$u.worker.BeginStop($null,$null)}catch{$u.cancelled=$false;RefreshControls}}})
        $download.Add_Click({if($u.offer){StartCenter 'Download' @{PackageIndex=[int]$u.offer.index;ExpectedPackageSha256=[string]$u.offer.envelope_sha256} 'جارٍ تنزيل الحزمة أو استئنافها والتحقق من الملفات…'}})
        $import.Add_Click({
            $dialog=New-Object Windows.Forms.FolderBrowserDialog;$dialog.Description='اختر مجلد الحزمة الموقعة';$dialog.ShowNewFolderButton=$false
            try{if($dialog.ShowDialog($form) -eq 'OK'){$u.delivery=$null;$u.verify=$null;StartCenter 'Import' @{PackageDirectory=$dialog.SelectedPath} 'جارٍ التحقق من الحزمة واستيرادها…'}}finally{$dialog.Dispose()}
        })
        $apply.Add_Click({
            if(-not $apply.Enabled){return}
            $observed=Get-PosCenterRecoveryPlan $InstallRoot $u.status
            if($observed.mode -cne $u.recoveryPlan.mode -or $observed.transaction -cne $u.recoveryPlan.transaction){$banner.Text='تغيرت حالة الصيانة. حدّث الحالة قبل المتابعة.';RefreshControls;return}
            if($observed.action){
                $question=switch($observed.mode){'manager'{'سيتم استكمال استرداد مدير الصيانة وفق السجل المحمي، دون استعادة قاعدة البيانات.'};'lan'{'سيتم استعادة اتصال الشبكة المحلي السابق بالشهادة نفسها بعد التحقق، دون استعادة قاعدة البيانات.'};'runtime'{'سيستكمل النظام استرداد مكونات التشغيل طبقًا للسجل المحمي.'}}
                if([Windows.Forms.MessageBox]::Show($form,($question+' هل تعتمد المتابعة؟'),'استكمال الاسترداد','YesNo','Warning','Button2','RightAlign,RtlReading') -eq 'Yes'){
                    $fresh=Get-PosCenterRecoveryPlan $InstallRoot $u.status
                    if($fresh.action -cne $observed.action -or $fresh.transaction -cne $observed.transaction){$banner.Text='تغيرت حالة الصيانة. حدّث الحالة قبل المتابعة.';RefreshControls;return}
                    $u.recoveryExpected=$fresh.transaction
                    StartCenter $fresh.action @{ConfirmMaintenance=$true} 'جارٍ استكمال الاسترداد الآمن…'
                }
                return
            }
            if($observed.mode -cne 'none'){RefreshControls;return}
            if(-not(VerifiedDelivery $u.verify $u.delivery)){$banner.Text='الحزمة غير مؤكدة. أعد الفحص أو الاستيراد.';RefreshControls;return}
            if($u.verify.PSObject.Properties['package_type'] -and $u.verify.package_type -eq 'manager'){
                if([Windows.Forms.MessageBox]::Show($form,"سيتم تحديث مدير الصيانة إلى $($u.verify.version) فقط. بعد اكتماله سيغلق المركز ويعيد فتح نفسه تلقائيًا. لا يتم تغيير التطبيق أو قاعدة البيانات. هل تعتمد التحديث؟",'تأكيد تحديث مدير الصيانة','YesNo','Question','Button2','RightAlign,RtlReading') -eq 'Yes'){StartCenter 'ManagerUpdate' @{PackageDirectory=$u.delivery} 'جارٍ تحديث مدير الصيانة…'}
                return
            }
            $ok=[Windows.Forms.MessageBox]::Show($form,"سيتم تثبيت الإصدار $($u.verify.version) بعد النسخ الاحتياطي والفحص. تأكد من إغلاق الورديات؛ قد يتوقف البيع مؤقتًا. هل تعتمد التثبيت؟",'تأكيد إدارة الصيانة','YesNo','Warning','Button2','RightAlign,RtlReading')
            if($ok -eq 'Yes'){$mode=if($u.verify.PSObject.Properties['package_type'] -and $u.verify.package_type -eq 'runtime'){'RuntimeApply'}else{'Apply'};StartCenter $mode @{PackageDirectory=$u.delivery;ConfirmMaintenance=$true} 'جارٍ تنفيذ التحديث الآمن. لا تغلق النافذة.'}
        })
        $backupButton.Add_Click({
            if(-not $backupButton.Enabled){return}
            $message=if($u.onlineBackup){'سيتم إنشاء نسخة مشفرة دون إغلاق الوردية أو توقف البيع. قد يتأجل النسخ إذا كان رفع صورة أو صيانة قيد التنفيذ. هل تعتمد النسخ الآن؟'}else{'سيتم إنشاء نسخة مشفرة مع توقف مؤقت للبيع. هل تعتمد النسخ الآن؟'}
            if([Windows.Forms.MessageBox]::Show($form,$message,'تأكيد النسخ الاحتياطي','YesNo','Question','Button2','RightAlign,RtlReading') -eq 'Yes'){StartCenter 'Backup' @{ConfirmMaintenance=$true} 'جارٍ إنشاء نسخة احتياطية مشفرة…'}
        })
        function ShowScheduleDialog([switch]$Probe){
            # Do not mirror the scroll host: WinForms RTL + unconstrained
            # AutoSize can make the preferred content wider than its viewport.
            # Mirror each Arabic control; keep the clock itself explicitly LTR.
            $d=New-Object Windows.Forms.Form;$d.Text='جدولة النسخ الاحتياطي';$d.StartPosition='CenterParent';$d.AutoScaleMode='Dpi';$d.Font=if($Probe){[Drawing.Font]::new('Segoe UI',11)}else{$form.Font}
            $d.RightToLeft='No';$d.RightToLeftLayout=$false;$d.BackColor=$form.BackColor
            $d.Width=[Math]::Min(700,$area.Width-28);$d.Height=[Math]::Min(660,$area.Height-30)
            $d.MinimumSize=[Drawing.Size]::new([Math]::Min(420,$area.Width-16),[Math]::Min(330,$area.Height-16));if($brandIcon){$d.Icon=$brandIcon}
            $scroll=New-Object Windows.Forms.Panel;$scroll.Dock='Fill';$scroll.AutoScroll=$true;$scroll.BackColor=[Drawing.Color]::White;$d.Controls.Add($scroll)
            $t=New-Object Windows.Forms.TableLayoutPanel;$t.Dock='Top';$t.AutoSize=$true;$t.AutoSizeMode='GrowAndShrink';$t.ColumnCount=1
            [void]$t.ColumnStyles.Add([Windows.Forms.ColumnStyle]::new('Percent',100));$t.Padding=[Windows.Forms.Padding]::new(18);$scroll.Controls.Add($t)
            [void]$t.Controls.Add((Label 'جدولة النسخ التلقائي' 16 $green))
            [void]$t.Controls.Add((Label 'التكرار' 11 $dark))
            $mode=New-Object Windows.Forms.ComboBox;$mode.Dock='Top';$mode.RightToLeft='Yes';$mode.DropDownStyle='DropDownList';$mode.Margin=[Windows.Forms.Padding]::new(4,3,4,10)
            [void]$mode.Items.AddRange(@('متوقفة','يوميًا','أسبوعيًا (يوم واحد)','مخصص (عدة أيام)'));[void]$t.Controls.Add($mode)
            $timeLabel=Label 'وقت النسخ (حسب توقيت Windows)' 11 $dark;[void]$t.Controls.Add($timeLabel)
            $at=New-Object Windows.Forms.DateTimePicker;$at.Anchor='Right';$at.Width=180;$at.RightToLeft='No';$at.Format='Custom';$at.CustomFormat='HH:mm';$at.ShowUpDown=$true;$at.Value=[DateTime]::Today.AddHours(3);$at.Margin=[Windows.Forms.Padding]::new(4,3,4,10);[void]$t.Controls.Add($at)
            $daysLabel=Label 'أيام التنفيذ' 11 $dark;[void]$t.Controls.Add($daysLabel)
            $week=New-Object Windows.Forms.CheckedListBox;$week.Dock='Top';$week.Height=160;$week.RightToLeft='Yes';$week.CheckOnClick=$true;$week.Margin=[Windows.Forms.Padding]::new(4,3,4,8)
            [void]$week.Items.AddRange(@('الأحد','الاثنين','الثلاثاء','الأربعاء','الخميس','الجمعة','السبت'));[void]$t.Controls.Add($week)
            $dayIds=@('Sunday','Monday','Tuesday','Wednesday','Thursday','Friday','Saturday')
            $note=Label $(if($u.onlineBackup -or $Probe){'يُنشئ النظام نسخة مشفرة دون إغلاق الورديات أو إيقاف البيع. إذا فات الموعد، يحاول Windows تنفيذ النسخ عند تشغيل الجهاز؛ وقد يؤجل عند انشغال النظام.'}else{'اختر موعدًا خارج ساعات البيع. النسخة الحالية تحتاج تحديثًا لدعم النسخ أثناء البيع؛ بالنمط القديم يؤجل النسخ عند وجود وردية مفتوحة.'}) 10 $muted;$note.BackColor=[Drawing.Color]::FromArgb(241,245,243);$note.Padding=[Windows.Forms.Padding]::new(10);[void]$t.Controls.Add($note)
            $keyHint=Label 'احتفظ بنسخة مستقلة ومحميّة من مفتاح الاسترداد قبل تفعيل الجدولة.' 10 $muted;[void]$t.Controls.Add($keyHint)
            $confirm=New-Object Windows.Forms.CheckBox;$confirm.Text='أؤكد حماية مفتاح الاسترداد واعتماد الموعد';$confirm.Dock='Top';$confirm.AutoSize=$true;$confirm.RightToLeft='Yes';$confirm.Margin=[Windows.Forms.Padding]::new(4,10,4,10);[void]$t.Controls.Add($confirm)
            $dialogError=Label '' 10 $warning;[void]$t.Controls.Add($dialogError)
            $dialogRow=ActionRow $t;$save=Button $dialogRow 'حفظ الجدولة' $true;$cancelDialog=Button $dialogRow 'إلغاء' $false;$cancelDialog.DialogResult='Cancel';$d.CancelButton=$cancelDialog
            $d.AcceptButton=$save
            $sizeState=@{busy=$false}
            function SizeScheduleDialog{
                if($sizeState.busy){return};$sizeState.busy=$true
                try{
                $viewport=[Math]::Max(180,$scroll.ClientSize.Width-[Windows.Forms.SystemInformation]::VerticalScrollBarWidth-4)
                $t.MinimumSize=[Drawing.Size]::Empty;$t.MaximumSize=[Drawing.Size]::new($viewport,0);$t.Width=$viewport
                $cell=[Math]::Max(120,$viewport-$t.Padding.Horizontal)
                foreach($control in @($t.Controls|Where-Object{$_ -is [Windows.Forms.Label] -or $_ -is [Windows.Forms.CheckBox]})){
                    $control.MaximumSize=[Drawing.Size]::new([Math]::Max(80,$cell-$control.Margin.Horizontal),0)
                }
                $at.Width=[Math]::Min([Math]::Max(150,[int]($save.MinimumSize.Width*1.5)),$cell-$at.Margin.Horizontal)
                $dialogRow.MinimumSize=[Drawing.Size]::Empty;$dialogRow.MaximumSize=[Drawing.Size]::new([Math]::Max(100,$cell-$dialogRow.Margin.Horizontal),0);$dialogRow.Width=$dialogRow.MaximumSize.Width
                $t.PerformLayout();$dialogRow.PerformLayout();$scroll.PerformLayout()
                }finally{$sizeState.busy=$false}
            }
            $scroll.Add_Resize({SizeScheduleDialog});$d.Add_Shown({RefreshScheduleDialog})
            $schedule=if($Probe){[pscustomobject]@{enabled=$true;mode='daily';time='03:00';days=@()}}else{$u.schedule}
            $mode.SelectedIndex=if(-not $schedule.enabled){0}elseif($schedule.mode -ceq 'daily'){1}elseif($schedule.mode -ceq 'weekly'){2}else{3}
            if($schedule.time){$at.Value=[DateTime]::Today.Add([TimeSpan]::ParseExact($schedule.time,'hh\:mm',[Globalization.CultureInfo]::InvariantCulture))}
            for($n=0;$n -lt 7;$n++){if($dayIds[$n] -cin @($schedule.days)){$week.SetItemChecked($n,$true)}}
            function RefreshScheduleDialog{
                $showTime=$mode.SelectedIndex -ne 0;$showDays=$mode.SelectedIndex -in @(2,3)
                $at.Visible=$showTime;$timeLabel.Visible=$showTime;$week.Visible=$showDays;$daysLabel.Visible=$showDays;$confirm.Visible=$showTime;$keyHint.Visible=$showTime
                $save.Text=if($mode.SelectedIndex -eq 0){'إيقاف الجدولة'}else{'حفظ الجدولة'}
                SizeScheduleDialog
            }
            $mode.Add_SelectedIndexChanged({$dialogError.Text='';RefreshScheduleDialog});RefreshScheduleDialog
            $specification=@{value=''}
            $save.Add_Click({
                $choice=$mode.SelectedIndex;$selected=@(foreach($index in $week.CheckedIndices){$dayIds[$index]})
                if($choice -ne 0 -and -not $confirm.Checked){$dialogError.Text='أكد حماية مفتاح الاسترداد وموعد الصيانة أولًا.';return}
                if(($choice -eq 2 -and $selected.Count -ne 1) -or ($choice -eq 3 -and $selected.Count -lt 2)){$dialogError.Text=if($choice -eq 2){'اختر يومًا واحدًا للجدولة الأسبوعية.'}else{'اختر يومين أو أكثر للجدولة المخصصة.'};return}
                $clock=$at.Value.ToString('HH:mm',[Globalization.CultureInfo]::InvariantCulture)
                $specification.value=switch($choice){0{'disable'} 1{'daily:'+$clock} 2{'weekly:'+$clock+':'+($selected -join ',')} 3{'custom:'+$clock+':'+($selected -join ',')}}
                try{[void](ConvertTo-PosBackupSchedule $specification.value)}catch{$dialogError.Text='الجدولة غير صالحة.';return}
                $d.DialogResult='OK';$d.Close()
            })
            try{
                if($Probe){
                    # Exercise the same dialog without scheduling anything.
                    $d.StartPosition='Manual';$d.Show();[Windows.Forms.Application]::DoEvents()
                    $tested=0
                    foreach($factor in @(1,2)){
                        if($factor -eq 2){$d.Scale([Drawing.SizeF]::new(2,2))}
                        foreach($width in @(440,680)){
                            $d.ClientSize=[Drawing.Size]::new([int]($width*$factor),[int](520*$factor))
                            foreach($choice in @(0,1,2,3)){
                                $mode.SelectedIndex=$choice;RefreshScheduleDialog;$d.PerformLayout();[Windows.Forms.Application]::DoEvents();SizeScheduleDialog
                                $visible=@($t.Controls|Where-Object{$_.Visible})
                                if($t.Width -gt $scroll.ClientSize.Width -or @($visible|Where-Object{$_.Left -lt 0 -or $_.Right -gt ($t.ClientSize.Width+2)}).Count -or @($dialogRow.Controls|Where-Object{$_.Left -lt 0 -or $_.Right -gt ($dialogRow.ClientSize.Width+2)}).Count){throw "Schedule dialog horizontal overflow: width=$width scale=$factor mode=$choice"}
                                if(($at.Visible -ne ($choice -ne 0)) -or ($week.Visible -ne ($choice -in @(2,3))) -or (($choice -ne 0) -and ($at.RightToLeft -ne 'No' -or $at.Value.ToString('HH:mm') -ne '03:00'))){throw 'Schedule dialog mode or clock visibility failed.'}
                                if($save.Height -lt 44 -or $cancelDialog.Height -lt 44){throw 'Schedule action touch target too small.'}
                                $tested++
                            }
                        }
                    }
                    Write-Host "PASS backup schedule dialog: $tested actual RTL layout/mode combinations; LTR clock, reachable actions, no horizontal overflow."
                    return
                }
                if($d.ShowDialog($form) -eq 'OK'){
                    $description=if($specification.value -ceq 'disable'){'هل تريد إيقاف النسخ التلقائي؟ تبقى النسخ السابقة والنسخ اليدوي متاحين.'}elseif($u.onlineBackup){'هل تعتمد موعد النسخ التلقائي دون إغلاق الورديات أو إيقاف البيع؟'}else{'هل تعتمد موعد النسخ التلقائي بالنمط القديم؟ قد يتوقف البيع مؤقتًا بعد إغلاق كل الورديات.'}
                    if([Windows.Forms.MessageBox]::Show($form,$description,'تأكيد الجدولة','YesNo','Question','Button2','RightAlign,RtlReading') -eq 'Yes'){
                        StartCenter 'ScheduleBackup' @{DailyTime=$specification.value;ConfirmMaintenanceWindow=$true;ConfirmOfflineRecoveryKey=($specification.value -cne 'disable')} 'جارٍ تحديث جدول النسخ الاحتياطي…'
                    }
                }
            }finally{$d.Dispose()}
        }
        $scheduleButton.Add_Click({if($scheduleButton.Enabled){ShowScheduleDialog}})
        $refresh.Add_Click({StartCenter 'CenterStatus' @{} 'جارٍ قراءة حالة النظام…'})
        $enroll.Add_Click({
            if($u.status.gateway_configured){
                $choice=[Windows.Forms.MessageBox]::Show($form,'هل تريد تجديد الاعتماد الحالي؟ اختر لا إذا استلمت رمز تفعيل جديدًا من الدعم.','تجديد تسجيل الجهاز','YesNoCancel','Question','Button1','RightAlign,RtlReading')
                if($choice -eq 'Cancel'){return}
                if($choice -eq 'Yes'){StartCenter 'RotateCredential' @{} 'جارٍ تجديد اعتماد الجهاز…';return}
            }
            $d=New-Object Windows.Forms.Form;$d.Text='تسجيل الجهاز';$d.RightToLeft='Yes';$d.RightToLeftLayout=$true;$d.StartPosition='CenterParent';$d.Width=530;$d.Height=260;$d.Font=$form.Font;if($brandIcon){$d.Icon=$brandIcon}
            $t=New-Object Windows.Forms.TableLayoutPanel;$t.Dock='Fill';$t.ColumnCount=1;$t.Padding=[Windows.Forms.Padding]::new(12);$d.Controls.Add($t)
            [void]$t.Controls.Add((Label 'عنوان HTTPS المعتمد من الدعم' 11 $dark));$origin=New-Object Windows.Forms.TextBox;$origin.Dock='Top';$origin.RightToLeft='No';[void]$t.Controls.Add($origin)
            [void]$t.Controls.Add((Label 'رمز التفعيل لمرة واحدة' 11 $dark));$code=New-Object Windows.Forms.TextBox;$code.Dock='Top';$code.UseSystemPasswordChar=$true;$code.MaxLength=64;$code.RightToLeft='No';[void]$t.Controls.Add($code)
            $b=New-Object Windows.Forms.Button;$b.Text='تسجيل';$b.Dock='Top';$b.DialogResult='OK';[void]$t.Controls.Add($b);$d.AcceptButton=$b
            try{if($d.ShowDialog($form) -eq 'OK'){if($code.Text -cnotmatch '^[a-f0-9]{64}$'){$banner.Text='رمز التفعيل غير صالح.'}else{$secure=ConvertTo-SecureString $code.Text -AsPlainText -Force;$code.Clear();StartCenter 'Enroll' @{GatewayOrigin=$origin.Text;ActivationCode=$secure} 'جارٍ تسجيل الجهاز…'}}}finally{$code.Clear();$d.Dispose()}
        })
        $support.Add_Click({
            $d=New-Object Windows.Forms.SaveFileDialog;$d.Filter='JSON (*.json)|*.json';$d.FileName='POS-support-summary.json';$d.OverwritePrompt=$true
            try{if($d.ShowDialog($form) -eq 'OK'){
                if([IO.Path]::GetFullPath($d.FileName).StartsWith($InstallRoot+'\',[StringComparison]::OrdinalIgnoreCase)){$banner.Text='اختر مكانًا خارج مجلد تثبيت النظام.';return}
                # Explicit allowlist: never raw exception, paths, credentials, URLs, SQL or financial records.
                $snapshot=Get-PosCenterSupportSnapshot $InstallRoot
                $report=[ordered]@{format=2;time_utc=[DateTime]::UtcNow.ToString('o');last_operation=$u.lastAttempt;last_success=$u.last_success;last_failure=$snapshot.last_failure;recovery_mode=(Get-PosCenterRecoveryPlan $InstallRoot $u.status).mode;message=$u.error;status=$u.status;automatic_log_healthy=$u.supportLogHealthy;recent_events=$snapshot.recent_events}
                [IO.File]::WriteAllText($d.FileName,($report|ConvertTo-Json -Depth 6),[Text.UTF8Encoding]::new($false));$banner.Text='تم حفظ تقرير الدعم المختصر دون بيانات مالية أو رموز.'
            }}finally{$d.Dispose()}
        })
        function SizeCenterLayout{
            # Constrain each independent scrollable page to the actual viewport
            # so RTL action groups wrap rather than overflowing at high DPI.
            $viewport=[Math]::Max(240,$form.ClientSize.Width-[Windows.Forms.SystemInformation]::VerticalScrollBarWidth-4)
            $layout.MaximumSize=[Drawing.Size]::new($viewport,0);$layout.MinimumSize=[Drawing.Size]::new($viewport,0);$layout.Width=$viewport
            $contentWidth=[Math]::Max(200,$viewport-$layout.Padding.Horizontal)
            $tabs.Width=[Math]::Max(200,$contentWidth-$tabs.Margin.Horizontal)
            $factor=[Math]::Max(1,$check.MinimumSize.Height/44.0)
            $tabs.Height=[Math]::Min([int](340*$factor),[Math]::Max([int](180*$factor),[int]($form.ClientSize.Height*0.55)))
            $tabs.PerformLayout()
            $pageWidth=[Math]::Max(180,$tabs.DisplayRectangle.Width-24-[Windows.Forms.SystemInformation]::VerticalScrollBarWidth)
            foreach($pg in $pages){
                $pg.body.MaximumSize=[Drawing.Size]::new($pageWidth,0);$pg.body.MinimumSize=[Drawing.Size]::new($pageWidth,0);$pg.body.Width=$pageWidth
                foreach($l in @($pg.body.Controls|Where-Object{$_ -is [Windows.Forms.Label]})){$l.MaximumSize=[Drawing.Size]::new([Math]::Max(160,$pageWidth-$pg.body.Padding.Horizontal-$l.Margin.Horizontal),0)}
                $pg.body.PerformLayout()
            }
            $actionWidth=[Math]::Max(160,$pageWidth-30)
            foreach($panel in $rows){$panel.MaximumSize=[Drawing.Size]::new($actionWidth,0);$panel.MinimumSize=[Drawing.Size]::new($actionWidth,0);$panel.Width=$actionWidth;$panel.PerformLayout()}
            foreach($l in @($layout.Controls|Where-Object{$_ -is [Windows.Forms.Label]})){$l.MaximumSize=[Drawing.Size]::new([Math]::Max(180,$contentWidth-$l.Margin.Horizontal),0)}
            # Size to the active workspace, not to the longest tab. The
            # content still scrolls naturally when the display is too small.
            $active=@($pages|Where-Object{$_.page -eq $tabs.SelectedTab}|Select-Object -First 1)
            if($active.Count -eq 1){
                $headerHeight=[Math]::Max(35,$tabs.Height-$tabs.DisplayRectangle.Height)
                $desired=$active[0].body.PreferredSize.Height+$headerHeight+$active[0].page.Padding.Vertical+12
                $maxHeight=[Math]::Min([int](350*$factor),[Math]::Max([int](165*$factor),[int]($form.ClientSize.Height*0.60)))
                $tabs.Height=[Math]::Min($maxHeight,[Math]::Max([int](140*$factor),$desired))
            }
            UpdateDetailVisibility
            $layout.PerformLayout()
        }
        $form.Add_Resize({SizeCenterLayout})
        $tabs.Add_SelectedIndexChanged({if($tabs.SelectedTab -eq $supportPage.page){RenderSupportStatus};SizeCenterLayout})
        SizeCenterLayout
        $form.Add_FormClosing({param($sender,$e);if($u.busy){$e.Cancel=$true;$banner.Text='انتظر انتهاء العملية الحالية قبل إغلاق المركز.'}})
        $form.Add_Shown({$form.ActiveControl=$refresh;StartCenter 'CenterStatus' @{} 'جارٍ قراءة حالة النظام…'})
        RefreshControls
        if($LayoutProbe){
            # Construct the real controls and exercise their layout at six simulated screen/DPI combinations.
            # No operations or interactive dialogs run in this fixture.
            $form.CreateControl();$form.MinimumSize=[Drawing.Size]::Empty;$probes=@()
            foreach($factor in @(1,2)){
                if($factor -eq 2){$form.Scale([Drawing.SizeF]::new(2,2))}
                foreach($width in @(1024,1366,1920)){
                    $form.ClientSize=[Drawing.Size]::new($width-48,680);foreach($pg in $pages){$tabs.SelectedTab=$pg.page;SizeCenterLayout;$form.PerformLayout();$layout.PerformLayout();$pg.body.PerformLayout()};$tabs.SelectedTab=$overviewPage.page;foreach($panel in $rows){$panel.PerformLayout()}
                    $buttons=@($rows|ForEach-Object{$_.Controls|Where-Object{$_ -is [Windows.Forms.Button]}})
                    $overflow=@($buttons|Where-Object{$_.Left -lt 0 -or $_.Right -gt ($_.Parent.ClientSize.Width+2) -or $_.Top -lt 0 -or $_.Bottom -gt ($_.Parent.ClientSize.Height+2)}).Count
                    $minHeight=($buttons|Measure-Object Height -Minimum).Minimum
                    Write-Host "CENTER: width=$width scale=$factor panel=$($row.ClientSize.Width)x$($row.ClientSize.Height) buttons=$($buttons.Count) minHeight=$minHeight overflow=$overflow"
                    if(-not $form.RightToLeftLayout -or $buttons.Count -ne 10 -or $row.ClientSize.Width -gt ($width-46) -or $overflow -or @($buttons|Where-Object{$_.Height -lt (44*$factor-2)}).Count){throw "Maintenance center layout failed at width $width scale $factor."}
                    if($apply.Enabled -or $download.Enabled){throw 'Unverified update controls must be disabled.'}
                    if($apply.BackColor -ne $disabled -or $download.BackColor -ne $disabled){throw 'Disabled action styling is misleading.'}
                    if($tabs.TabPages.Count -ne 5 -or $row.Controls.Count -ne 5 -or $systemRow.Controls.Count -ne 1 -or $backupRow.Controls.Count -ne 2 -or $deviceRow.Controls.Count -ne 1 -or $supportRow.Controls.Count -ne 1 -or $check.Parent -ne $row -or $backupButton.Parent -ne $backupRow -or $enroll.Parent -ne $deviceRow -or $support.Parent -ne $supportRow -or $status.Parent -ne $overviewPage.body -or $status.TextAlign -ne 'MiddleLeft'){throw 'Independent Arabic workspaces or mirrored status missing.'}
                    $probes+=@{width=$width;scale=$factor;buttons=$buttons.Count;rtl=$true;horizontal_overflow=$false;workspaces=5}
                }
            }
            ShowScheduleDialog -Probe
            $u.status=[pscustomobject]@{gateway_configured=$true;pending=$false;open_shifts=2};$u.offer=[pscustomobject]@{compatible=$true};$u.delivery='verified-lab-delivery'
            RefreshControls;if($apply.Enabled -or $backupButton.Enabled -or $backupGuide.Text -notmatch 'أغلق الورديات'){throw 'Open shifts did not disable destructive maintenance controls with explanation.'}
            $u.onlineBackup=$true;RefreshControls
            if(-not $backupButton.Enabled -or $apply.Enabled -or $backupGuide.Text -notmatch 'دون إغلاق الورديات'){throw 'Compatible online backup should remain available without bypassing update gates.'}
            $u.onlineBackup=$false
            $u.verify=[pscustomobject]@{state='verified_download';active=$false;delivery=$u.delivery;package_type='manager';payload_verified=$true}
            RefreshControls;if(-not $apply.Enabled -or $backupButton.Enabled -or $updateGuide.Text -notmatch 'لا يتوقف البيع'){throw 'Independent verified manager update should not block an open sales shift.'}
            $u.status.pending=$true;RefreshControls;if($apply.Enabled -or $check.Enabled -or $import.Enabled -or $download.Enabled -or $enroll.Enabled){throw 'Unknown pending maintenance must block new operations.'}
            $u.status.pending=$false;$u.verify=$null
            $u.status.open_shifts=0;RefreshControls;if($apply.Enabled){throw 'Missing verification must not enable apply even with closed shifts.'}
            $u.verify=[pscustomobject]@{state='verified_import';active=$false;delivery=$u.delivery;package_type='application'}
            RefreshControls;if(-not $apply.Enabled){throw 'Verified package with closed shift should offer explicit confirmation.'}
            $u.busy=$true;$u.action='Apply';RefreshControls;if($apply.Enabled -or $check.Enabled -or $cancel.Enabled){throw 'Busy apply does not block duplicate or cancellation.'}
            # Exercise the actual WinForms event loop, not merely synthetic control state.
            # Runs before enrollment and against the isolated HTTPS fixture only.
            $u.busy=$false;$u.status=$null;$u.delivery=$null;$u.verify=$null;$u.offer=$null;$u.last_result='';RefreshControls
            $timer.Start();$form.Show()
            [Windows.Forms.Application]::DoEvents()
            if(-not $u.busy -or -not $u.async){throw 'Center did not start its real background status request.'}
            $form.Close()
            if($form.IsDisposed -or -not $form.Visible){throw 'Active maintenance window could be closed prematurely.'}
            function WaitCenterIdle([int]$Seconds=90){
                $deadline=[DateTime]::UtcNow.AddSeconds($Seconds)
                while($u.busy -and [DateTime]::UtcNow -lt $deadline){
                    [Windows.Forms.Application]::DoEvents();Start-Sleep -Milliseconds 50
                }
                if($u.busy){throw 'Center background operation did not settle.'}
            }
            function WaitCenterProbe([string]$Expected,[int]$Seconds=90){
                WaitCenterIdle $Seconds
                if($u.error -or $u.last_result -cne $Expected){throw "Center real background event failed: $Expected."}
            }
            WaitCenterProbe 'CenterStatus'
            if($u.status.state -cne 'center_status' -or -not $u.status.http_ready -or -not $check.Enabled){throw 'Center event did not display current healthy status.'}
            if($instance -and ($form.Text -notlike ('*'+$instance.name+'*'+$instance.http_port+'*') -or $status.Text -notlike ('*'+$instance.name+'*') -or $status.Text -notlike ('*'+$instance.http_port+'*'))){throw 'Maintenance center instance label missing.'}
            if($status.Text -notmatch 'قناة التحديث: تجريبية' -or $status.Text -notmatch 'مدير الصيانة:' -or $status.Text -notmatch [regex]::Escape([string][char]0x200e) -or $status.Text -match ('['+[char]0x2066+'-'+[char]0x2069+']')){throw 'Arabic status or isolated version presentation missing.'}
            if($env:POS_CENTER_LAYOUT_SCREENSHOT -ceq 'true' -and $env:GITHUB_ACTIONS -ceq 'true' -and $u.status.application -ceq 'fixture' -and -not $u.status.gateway_configured){
                # The focused CI fixture contains only synthetic status. Capture
                # the real native controls after background status; never a
                # customer window or data. A screenshot is not a security test.
                $form.Scale([Drawing.SizeF]::new(0.5,0.5))
                $form.ClientSize=[Drawing.Size]::new(960,760);SizeCenterLayout
                $form.PerformLayout();[Windows.Forms.Application]::DoEvents()
                $preview=[Drawing.Bitmap]::new($form.Width,$form.Height)
                try{$form.DrawToBitmap($preview,[Drawing.Rectangle]::new(0,0,$preview.Width,$preview.Height));$preview.Save((Join-Path $env:RUNNER_TEMP 'pos-center-ui-preview.png'),[Drawing.Imaging.ImageFormat]::Png)}finally{$preview.Dispose()}
                for($ti=1;$ti -lt $pages.Count;$ti++){$tabs.SelectedIndex=$ti;SizeCenterLayout;$form.PerformLayout();[Windows.Forms.Application]::DoEvents();$shot=[Drawing.Bitmap]::new($form.Width,$form.Height);try{$form.DrawToBitmap($shot,[Drawing.Rectangle]::new(0,0,$shot.Width,$shot.Height));$shot.Save((Join-Path $env:RUNNER_TEMP ('pos-center-ui-tab-'+$ti+'.png')),[Drawing.Imaging.ImageFormat]::Png)}finally{$shot.Dispose()}}
                $tabs.SelectedTab=$overviewPage.page
            }
            if($detail.Visible -or $detailHeading.Visible -or $progress.Visible){throw 'Idle overview shows unused operational panels.'}
            if($env:POS_CENTER_UX_PROBE -ceq 'true'){
                $failMarker=Join-Path $InstallRoot 'control\fixture-status-failure';[IO.File]::WriteAllText($failMarker,'fixture')
                try{$refresh.PerformClick();WaitCenterIdle;if($u.status -or -not $u.error -or $apply.Enabled -or $backupButton.Enabled -or $check.Enabled -or $enroll.Enabled -or $healthState.Text -notmatch 'غير مؤكدة' -or $updateGuide.Text -notmatch 'تحديث حالة النظام' -or $status.Text -match 'fixture'){throw 'Stale status remained after failed refresh.'}}finally{Remove-Item -LiteralPath $failMarker -Force}
                $refresh.PerformClick();WaitCenterProbe 'CenterStatus';if(-not $u.status.http_ready -or -not $backupButton.Enabled){throw 'Successful refresh did not restore valid controls.'}
                $tabs.SelectedTab=$supportPage.page;[Windows.Forms.Application]::DoEvents();if($supportState.Text -notmatch 'آخر عطل محفوظ' -or $supportState.Text -notmatch 'رمز الدعم' -or $supportState.Text -notmatch 'تعذر الاتصال أو انقطع تنزيل الحزمة'){throw 'Support workspace lacks sanitized persisted failure and plain Arabic reason.'}
                $tabs.SelectedTab=$overviewPage.page
                Write-Host 'PASS failed refresh clears stale state, explains disabled actions, successful refresh recovers, support shows sanitized retained failure.'
            }
            $tabs.SelectedTab=$updatePage.page;[Windows.Forms.Application]::DoEvents()
            if($detail.Visible -or $detailHeading.Visible -or -not $check.Visible -or $backupButton.Visible -or $support.Visible -or $enroll.Visible){throw 'Idle update workspace exposes an empty panel or unrelated operations.'}
            $check.PerformClick();WaitCenterProbe 'Check'
            if($env:POS_CENTER_UX_PROBE -ceq 'true'){
                if($u.status.last_check_utc -or $updateGuide.Text -notmatch 'USB'){throw 'Offline attempt misreported confirmed check or USB path.'}
                $tabs.SelectedTab=$backupPage.page;[Windows.Forms.Application]::DoEvents();if($detail.Visible -or $detailHeading.Visible){throw 'Completed update timeline leaked into backup workspace.'}
                $tabs.SelectedTab=$updatePage.page;[Windows.Forms.Application]::DoEvents();if(-not $detail.Visible -or $detail.Text -notmatch 'غير مسجل'){throw 'Update workspace lost its own result.'}
                Write-Host 'PASS offline check has no false timestamp, workspace-specific completed history and clear USB path.'
            }
            $offline=$false;$online=$false;$managerFirstPreview=$false;$partialBytes=0;$verified=$null
            if(-not $u.status.gateway_configured){
                if($u.offer -or $u.delivery -or $apply.Enabled -or $download.Enabled){throw 'Offline check enabled unverified package controls.'}
                $offline=$true
                Write-Host 'PASS real WinForms background status/offline check and close-during-work protection.'
            }elseif($u.offer -and $u.offer.PSObject.Properties['package_type'] -and $u.offer.package_type -eq 'manager'){
                # Manager is the only compatible first step. Exercise real
                # GUI selection and verification, but never bypass the user's
                # explicit activation confirmation. Native launcher test
                # performs activation independently afterward.
                if(-not $u.offer.compatible -or -not $download.Enabled -or $apply.Enabled -or $detail.Text -notmatch 'تحديث مدير الصيانة'){throw 'Manager-first offer was not presented correctly.'}
                $download.PerformClick();WaitCenterProbe 'Download' 180
                if(-not $u.verify -or $u.verify.package_type -cne 'manager' -or $u.verify.state -cne 'verified_download' -or $u.verify.active -or -not $apply.Enabled -or $download.Enabled){throw 'Manager GUI did not deliver verified inactive package.'}
                $verified=$u.verify;$managerFirstPreview=$true
                Write-Host 'PASS real WinForms manager-first signed selection and verified inactive download; explicit apply gate.'
            }else{
                # The isolated HTTPS fixture deliberately cuts the first archive.
                # Drive the same buttons the operator uses, never bypass confirmation.
                if(-not $u.offer -or -not $u.offer.compatible -or -not $download.Enabled -or $apply.Enabled){throw 'Online signed offer was not presented correctly.'}
                $download.PerformClick();WaitCenterIdle 180
                if(-not $u.error -or $u.delivery -or $apply.Enabled -or -not $download.Enabled){throw 'Interrupted GUI download did not permit safe resume.'}
                $part=Join-Path $InstallRoot ('control\gateway-cache\'+$u.offer.archive_sha256+'.part')
                Assert-PosGatewayPath $part
                $partialBytes=(Get-Item -LiteralPath $part).Length
                if($partialBytes -le 0){throw 'GUI interruption did not retain partial bytes.'}
                $download.PerformClick();WaitCenterProbe 'Download' 180
                if(-not $u.verify -or $u.verify.state -cne 'verified_download' -or $u.verify.active -or -not $u.delivery -or -not $apply.Enabled -or $download.Enabled){throw 'GUI resume did not produce verified inactive delivery.'}
                $verified=$u.verify;$online=$true
                Write-Host 'PASS real WinForms signed offer, interrupted download, retained partial bytes, resumed verified delivery and explicit apply gate.'
            }
            $probeResult=[pscustomobject]@{layout=$probes;unverified_apply_denied=$true;open_shift_blocked=$true;busy_apply_blocked=$true;background_status=$true;offline_check=$offline;online_resume=$online;manager_first_preview=$managerFirstPreview;partial_bytes=$partialBytes;verified_delivery=$verified;busy_close_blocked=$true}
            if($env:POS_CENTER_PROGRESS_PROBE -ceq 'true'){
                if($detail -isnot [Windows.Forms.RichTextBox] -or $detail.Text -notmatch 'غير مسجل' -or $detail.Text -notmatch 'تنبيه'){throw 'Offline operation history must be truthful and visible.'}
                $u.verify=[pscustomobject]@{package_type='application';payload_verified=$true;id=('3.4.5-beta.probe-'+('b'*40));version='3.4.5-beta.probe';sequence=2}
                StartCenter 'Apply' @{PackageDirectory='fixture-progress';ConfirmMaintenance=$true} 'اختبار مراحل العمل…'
                WaitCenterIdle
                if($u.error -or $detail.Text -notmatch 'تم إنشاء النسخة الاحتياطية' -or $detail.Text -notmatch 'اجتاز الإصدار المرشح' -or $detail.Text -notmatch 'اكتملت عملية التحديث' -or $detail.Text -match '100%'){throw 'Actual journal milestones not rendered correctly.'}
            }
            if($env:POS_CENTER_RESTART_PROBE -ceq 'true'){
                $candidateId='2.1.0-'+('a'*40)
                function RestartFixtureOffer{[pscustomobject]@{package_type='manager';payload_verified=$true;id=$candidateId;version='2.1.0';sequence=3}}
                $u.verify=RestartFixtureOffer;StartCenter 'ManagerUpdate' @{PackageDirectory='fixture-denied'} 'اختبار رفض التحديث…'
                WaitCenterProbe 'ManagerUpdate'
                if($u.restartRequested -or $form.IsDisposed -or -not $form.Visible){throw 'Uncommitted manager update closed the center.'}
                $u.verify=RestartFixtureOffer;StartCenter 'ManagerUpdate' @{PackageDirectory='fixture-committed'} 'اختبار إعادة الفتح…'
                WaitCenterProbe 'ManagerUpdate'
                if(-not $u.restartRequested){throw 'Exact committed manager did not request replacement.'}
                # The real replacement is started after finally disposes the lease.
            }else{$form.Close();return $probeResult}
        }
        if(-not $LayoutProbe){$timer.Start();[void]$form.ShowDialog()}
    }finally{if($timer){$timer.Stop();$timer.Dispose()};if($form){$form.Dispose()};if($brandIcon){$brandIcon.Dispose()};$lease.Dispose()}
    if($u.restartRequested){
        try{Start-PosCenterReplacement $InstallRoot $Launcher}
        catch{
            if($LayoutProbe){throw}
            [void][Windows.Forms.MessageBox]::Show('تم تثبيت التحديث، لكن تعذر فتح مركز الصيانة تلقائيًا. افتحه من اختصار مركز الصيانة؛ نظام البيع لم يتوقف.','مركز الصيانة','OK','Warning','Button1','RightAlign,RtlReading')
        }
    }
    if($LayoutProbe){return $probeResult}
}
Export-ModuleMember -Function Show-PosMaintenanceCenter
