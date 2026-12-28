#Requires -RunAsAdministrator
#Requires -Version 5.1
<#
  Read-only by default. Only removes completed, loopback-only disposable
  POSLab installations explicitly selected by the administrator.
  Never removes shared VC++, unrelated services, or other POS installations.
#>
[CmdletBinding()]
param(
    [Parameter(Mandatory)][string]$InstallRoot,
    [Parameter(Mandatory)][string]$ExpectedServicePrefix,
    [string]$ExpectedRelease,
    [ValidateRange(1,2147483647)][long]$ExpectedSequence,
    [switch]$ConfirmRemoveLab,
    [switch]$DiscardTrialData
)
$ErrorActionPreference = 'Stop'
if ($env:OS -ne 'Windows_NT') { throw 'Native Windows is required.' }
$root = [IO.Path]::GetFullPath($InstallRoot).TrimEnd([char]'\')
if ($root -cnotmatch '^[A-Za-z]:\\POSLab[A-Za-z0-9_-]{1,19}$' -or $ExpectedServicePrefix -cne (Split-Path -Leaf $root)) {
    throw 'Only an explicitly selected POSLab root with matching service prefix is supported.'
}
if ([bool]$ConfirmRemoveLab -ne [bool]$DiscardTrialData) {
    throw 'Both -ConfirmRemoveLab and -DiscardTrialData are required to delete disposable data. Otherwise omit both for a plan.'
}
$entry = Get-Item -LiteralPath $root -Force
if (-not $entry.PSIsContainer -or ($entry.Attributes -band [IO.FileAttributes]::ReparsePoint)) {
    throw 'Unsafe installation root.'
}
if ([IO.DriveInfo]::new([IO.Path]::GetPathRoot($root)).DriveType -ne [IO.DriveType]::Fixed) {
    throw 'Only a fixed local disk is supported.'
}
$control = Join-Path $root 'control'
$statePath = Join-Path $control 'installed.json'
foreach ($path in @($control, $statePath)) {
    $item = Get-Item -LiteralPath $path -Force
    if ($item.Attributes -band [IO.FileAttributes]::ReparsePoint) { throw 'Unsafe installation state path.' }
}
$state = [IO.File]::ReadAllText($statePath) | ConvertFrom-Json
if($PSBoundParameters.ContainsKey('ExpectedRelease') -ne $PSBoundParameters.ContainsKey('ExpectedSequence')){throw 'Both exact preview release and sequence are required together.'}
if($PSBoundParameters.ContainsKey('ExpectedRelease') -and ($state.release -cne $ExpectedRelease -or $state.sequence -ne $ExpectedSequence)){throw 'Installation differs from exact preview; no removal attempted.'}
$web = "$ExpectedServicePrefix-Apache"
$db = "$ExpectedServicePrefix-MariaDB"
if ($state.format -ne 1 -or $state.state -ne 'ready_local_only' -or $state.release -cnotmatch '^[0-9]+\.[0-9]+\.[0-9]+-[a-z0-9.-]+-[a-f0-9]{40}$' -or $state.release -cnotmatch '(?:^|-)lab(?:-|$)' -or $state.apache_service -cne $web -or $state.mariadb_service -cne $db -or $state.url -notmatch '^http://127\.0\.0\.1:[0-9]+/$') {
    throw 'Installation is not a verified disposable local POS lab.'
}
function Assert-PosLabRemovalState {
    foreach ($flag in @('control\FAILED.json','control\lan-state.json','control\lan-pending.json','control\update-lan-continuation.json','control\manager-pending.json','control\runtime-pending.json','config\apache\lan-enabled.flag','config\apache\update-block.flag','control\backup-pending.json')) {
        if (Test-Path -LiteralPath (Join-Path $root $flag)) {
            throw 'Finish or recover pending maintenance and disable LAN with the supported tools before removal.'
        }
    }
    foreach ($dir in Get-ChildItem -LiteralPath $control -Directory -Force) {
        if ($dir.Attributes -band [IO.FileAttributes]::ReparsePoint) { throw 'Unsafe control subdirectory.' }
        if ($dir.Name -cmatch '^[a-f0-9]{32}$') {
            $events = @(Get-ChildItem -LiteralPath $dir.FullName -Filter '??????.json' -File | Sort-Object Name)
            if (-not $events.Count -or $events[-1].Attributes -band [IO.FileAttributes]::ReparsePoint) { throw 'Incomplete update journal.' }
            $last = [IO.File]::ReadAllText($events[-1].FullName) | ConvertFrom-Json
            if ($last.state -notin @('committed','aborted')) { throw 'Recover unfinished update first.' }
        }
    }
}
Assert-PosLabRemovalState
$marker = Join-Path $control 'lab-removal.json'
$resuming = Test-Path -LiteralPath $marker
if ($resuming) {
    if ((Get-Item -LiteralPath $marker -Force).Attributes -band [IO.FileAttributes]::ReparsePoint) { throw 'Unsafe removal record.' }
    $previous = [IO.File]::ReadAllText($marker) | ConvertFrom-Json
    if ($previous.root -cne $root -or $previous.prefix -cne $ExpectedServicePrefix -or $previous.release -cne $state.release -or -not $previous.discard) {
        throw 'Removal record does not match selected lab.'
    }
}
function Get-OwnedServices {
    $all = @(Get-CimInstance Win32_Service)
    foreach ($other in $all) {
        if ($other.Name -notin @($web,$db) -and $other.PathName -like "*$root\*") { throw 'An unexpected service references this root.' }
    }
    foreach ($pair in @(@($web,'runtime\apache\bin\httpd.exe'),@($db,'runtime\mariadb\bin\mariadbd.exe'))) {
        $name = $pair[0]
        $svc = $all | Where-Object Name -eq $name
        if (-not $svc) {
            if (-not $resuming) { throw "Service $name is missing; no removal attempted." }
            continue
        }
        $expected = Join-Path $root $pair[1]
        $image = $svc.PathName.Trim()
        $starts = $image.StartsWith('"' + $expected + '"',[StringComparison]::OrdinalIgnoreCase) -or $image.Equals($expected,[StringComparison]::OrdinalIgnoreCase) -or $image.StartsWith($expected + ' ',[StringComparison]::OrdinalIgnoreCase)
        if (-not $starts -or $svc.StartName -ine "NT SERVICE\$name" -or ($name -eq $db -and $image -notlike "*$root\config\db\my.ini*")) {
            throw "Service $name does not belong to the selected isolated root."
        }
        $handle = Get-Service -Name $name
        try {
            if (@($handle.DependentServices | Where-Object Name -notin @($web,$db)).Count) { throw 'An unrelated service depends on this lab.' }
        } finally { $handle.Dispose() }
        $name
    }
}
$taskName = "$web-FullBackup"
$expectedScript = Join-Path $root 'management\windows\Invoke-PosFullBackup.ps1'
$expectedLauncher = Join-Path $root 'bootstrap\windows\Invoke-PosMaintenance.ps1'
$expectedArguments=@(('-NoProfile -NonInteractive -ExecutionPolicy RemoteSigned -File "'+$expectedScript+'" -InstallRoot "'+$root+'" -Scheduled'),('-NoProfile -NonInteractive -ExecutionPolicy RemoteSigned -File "'+$expectedLauncher+'" -InstallRoot "'+$root+'" -Action Backup -Scheduled'))
function Get-OwnedBackupTask {
    $rootReference = [regex]::Escape($root) + '(?:\\|["''\s]|$)'
    foreach ($task in Get-ScheduledTask) {
        $actions = @($task.Actions)
        # Task Scheduler also returns COM-handler and other non-Exec
        # actions. They need not expose Execute/Arguments under StrictMode.
        # Inspect only properties that actually exist and still refuse ANY
        # unexpected action referring to our selected root.
        $referencesRoot = $false
        foreach ($action in $actions) {
            foreach ($propertyName in @('Arguments','Execute','WorkingDirectory','Data','ClassId')) {
                $property = $action.PSObject.Properties[$propertyName]
                if ($null -ne $property -and [string]$property.Value -match $rootReference) { $referencesRoot = $true }
            }
        }
        $nameMatches = $task.TaskName -eq $taskName -and $task.TaskPath -eq '\'
        if ($nameMatches) {
            if ($actions.Count -ne 1 -or -not $actions[0].PSObject.Properties['Execute'] -or -not $actions[0].PSObject.Properties['Arguments'] -or $actions[0].Execute -ine "$env:SystemRoot\System32\WindowsPowerShell\v1.0\powershell.exe" -or $actions[0].Arguments -cnotin $expectedArguments) {
                throw 'Scheduled backup action is not the expected isolated POS task.'
            }
            if ($task.State -eq 'Running') { throw 'Wait for the running backup to finish before removal.' }
            $task
        } elseif ($referencesRoot) { throw 'An unexpected scheduled task references the selected root.' }
    }
}
$shortcut = Join-Path ([Environment]::GetFolderPath([Environment+SpecialFolder]::CommonDesktopDirectory)) "$ExpectedServicePrefix.url"
function Test-OwnedShortcut {
    if (-not (Test-Path -LiteralPath $shortcut)) { return $false }
    $file = Get-Item -LiteralPath $shortcut -Force
    $legacy="[InternetShortcut]`r`nURL=$($state.url)"
    $icon=Join-Path $root 'config\branding\pos.ico';$branded="$legacy`r`nIconFile=$icon`r`nIconIndex=0"
    if ($file.Attributes -band [IO.FileAttributes]::ReparsePoint -or $file.PSIsContainer -or [IO.File]::ReadAllText($shortcut).Trim() -cnotin @($legacy,$branded)) {
        throw 'Shortcut is not the one created by this installation.'
    }
    return $true
}
$centerName="$ExpectedServicePrefix - إدارة وصيانة.lnk"
$centerShortcut=Join-Path ([Environment]::GetFolderPath([Environment+SpecialFolder]::CommonDesktopDirectory)) $centerName
function Test-OwnedCenterShortcut {
    if(-not(Test-Path -LiteralPath $centerShortcut)){return $false}
    $file=Get-Item -LiteralPath $centerShortcut -Force;$record=Join-Path $control 'center-shortcut.json'
    if($file.Attributes -band [IO.FileAttributes]::ReparsePoint -or $file.PSIsContainer -or -not(Test-Path -LiteralPath $record -PathType Leaf)){throw 'Unknown maintenance shortcut; it will not be removed.'}
    if((Get-Item -LiteralPath $record -Force).Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'Unsafe shortcut ownership record.'}
    $owned=[IO.File]::ReadAllText($record,[Text.Encoding]::UTF8)|ConvertFrom-Json
    if($owned.name -cne $centerName -or (Get-FileHash -LiteralPath $centerShortcut -Algorithm SHA256).Hash -ine $owned.sha256){throw 'Maintenance shortcut changed; refusing removal.'}
    return $true
}
# No recursive Windows enumeration can traverse a link; only the two
# internally targeted release junctions per generation are permitted.
function Get-SafeTreePlan {
    $pending = [Collections.Generic.Stack[string]]::new()
    $pending.Push($root)
    $junctions = [Collections.Generic.List[string]]::new()
    [long]$bytes = 0
    while ($pending.Count) {
        foreach ($item in Get-ChildItem -LiteralPath ($pending.Pop()) -Force) {
            if ($item.Attributes -band [IO.FileAttributes]::ReparsePoint) {
                $relative = $item.FullName.Substring($root.Length+1)
                if ($relative -cmatch '^releases\\[0-9]+\.[0-9]+\.[0-9]+[a-z0-9.-]*\\writable$') { $target = Join-Path $root 'writable' }
                elseif ($relative -cmatch '^releases\\[0-9]+\.[0-9]+\.[0-9]+[a-z0-9.-]*\\public\\uploads$') { $target = Join-Path $root 'media' }
                else { throw "Unknown reparse point in lab: $relative" }
                $actual = @($item.Target)
                if ($item.LinkType -ne 'Junction' -or $actual.Count -ne 1 -or [IO.Path]::GetFullPath([string]$actual[0]).TrimEnd([char]'\') -ine $target) { throw 'Unexpected managed junction target.' }
                $junctions.Add($item.FullName)
            } elseif ($item.PSIsContainer) { $pending.Push($item.FullName) }
            else { $bytes += $item.Length }
        }
    }
    [pscustomobject]@{junctions=$junctions.ToArray();bytes=$bytes}
}
# A legacy lab may legitimately have no scheduled backup task. Under strict
# mode, property enumeration on an empty array is invalid; enumerate items.
function Get-PosLabScheduledTaskNames([object[]]$Tasks){
    foreach($task in $Tasks){$task.TaskName}
}
$services = @(Get-OwnedServices)
$tasks = @(Get-OwnedBackupTask)
$hasShortcut = Test-OwnedShortcut
$hasCenter = Test-OwnedCenterShortcut
$tree = Get-SafeTreePlan
if (-not $ConfirmRemoveLab) {
    [pscustomobject]@{state='plan_only';root=$root;services=$services;scheduled_tasks=@(Get-PosLabScheduledTaskNames -Tasks $tasks);desktop_shortcut=$hasShortcut;maintenance_shortcut=$hasCenter;estimated_bytes=$tree.bytes;shared_vc_runtime_retained=$true;data_will_be_deleted=$false} | ConvertTo-Json -Depth 4
    return
}
if ((Get-Location).ProviderPath.StartsWith($root + '\',[StringComparison]::OrdinalIgnoreCase) -or (Get-Location).ProviderPath -ieq $root) { throw 'Change to a directory outside the lab before removing it.' }
$lock = [IO.File]::Open((Join-Path $control '.update-operation.lock'),[IO.FileMode]::OpenOrCreate,[IO.FileAccess]::ReadWrite,[IO.FileShare]::None)
$centerLease=$null
try {
    $centerLease=[IO.File]::Open((Join-Path $control '.center-window.lock'),[IO.FileMode]::OpenOrCreate,[IO.FileAccess]::ReadWrite,[IO.FileShare]::None)
    # Re-read the selected release and all pending markers under both leases.
    $currentState=[IO.File]::ReadAllText($statePath)|ConvertFrom-Json
    if($currentState.release -cne $state.release -or $currentState.sequence -ne $state.sequence -or $currentState.url -cne $state.url -or $currentState.apache_service -cne $web -or $currentState.mariadb_service -cne $db -or $currentState.state -cne 'ready_local_only'){throw 'Installation changed after preview; no removal attempted.'}
    Assert-PosLabRemovalState
    $services = @(Get-OwnedServices); $tasks = @(Get-OwnedBackupTask); $hasShortcut = Test-OwnedShortcut; $hasCenter=Test-OwnedCenterShortcut; $tree = Get-SafeTreePlan
    if (-not $resuming) {
        $record = @{root=$root;prefix=$ExpectedServicePrefix;release=$state.release;discard=$true;utc=[DateTime]::UtcNow.ToString('o')} | ConvertTo-Json
        $stream = [IO.File]::Open($marker,[IO.FileMode]::CreateNew,[IO.FileAccess]::Write,[IO.FileShare]::None)
        try { $data = [Text.Encoding]::UTF8.GetBytes($record); $stream.Write($data,0,$data.Length);$stream.Flush($true) } finally { $stream.Dispose() }
    }
    foreach ($task in $tasks) {
        Disable-ScheduledTask -TaskName $task.TaskName -TaskPath $task.TaskPath | Out-Null
        if ((Get-ScheduledTask -TaskName $task.TaskName -TaskPath $task.TaskPath).State -eq 'Running') { throw 'Backup started during removal; wait and retry.' }
    }
    foreach ($name in @($web,$db)) {
        if ($name -in $services) {
            Set-Service -Name $name -StartupType Disabled
            Stop-Service -Name $name
            $handle = Get-Service -Name $name
            try { $handle.WaitForStatus([System.ServiceProcess.ServiceControllerStatus]::Stopped,[TimeSpan]::FromSeconds(60)) } finally { $handle.Dispose() }
        }
    }
    if (@(Get-CimInstance Win32_Process | Where-Object { $_.ExecutablePath -like "$root\*" }).Count) { throw 'A process still uses this lab; data retained.' }
    foreach ($task in $tasks) { Unregister-ScheduledTask -TaskName $task.TaskName -TaskPath $task.TaskPath -Confirm:$false }
    foreach ($name in @($web,$db)) {
        if ($name -in $services) {
            & "$env:SystemRoot\System32\sc.exe" delete $name | Out-Null
            if ($LASTEXITCODE -ne 0) { throw "Could not unregister service $name; data retained." }
        }
    }
    for ($attempt=0;$attempt -lt 20;$attempt++) {
        if (-not @(Get-CimInstance Win32_Service | Where-Object Name -in @($web,$db)).Count) { break }
        Start-Sleep -Milliseconds 500
    }
    if (@(Get-CimInstance Win32_Service | Where-Object Name -in @($web,$db)).Count) { throw 'Service removal pending. Close Services console, retry after reboot; lab data retained.' }
    if (Test-OwnedShortcut) { Remove-Item -LiteralPath $shortcut -Force }
    if(Test-OwnedCenterShortcut){Remove-Item -LiteralPath $centerShortcut -Force}
    $tree = Get-SafeTreePlan
    foreach ($junction in $tree.junctions) { [IO.Directory]::Delete($junction,$false) }
    if ((Get-SafeTreePlan).junctions.Count) { throw 'Lab link cleanup incomplete.' }
} finally { if($centerLease){$centerLease.Dispose()};$lock.Dispose() }
# Rename first so an interrupted file delete cannot leave a root resembling an
# active installation. No unrelated sibling directory is ever targeted.
$quarantine = $root + '.removing-' + [Guid]::NewGuid().ToString('N')
[IO.Directory]::Move($root,$quarantine)
try {
    Remove-Item -LiteralPath $quarantine -Recurse -Force
    if (Test-Path -LiteralPath $quarantine) { throw 'Residual files remain.' }
} catch { throw "Lab services removed; isolated residue retained at $quarantine. Contact administrator." }
[pscustomobject]@{state='lab_removed';root=$root;approximate_bytes_reclaimed=$tree.bytes;shared_vc_runtime_retained=$true;data_discarded=$true} | ConvertTo-Json -Depth 3
