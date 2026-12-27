#Requires -RunAsAdministrator
$ErrorActionPreference='Stop'
if($env:GITHUB_ACTIONS -ne 'true' -or $env:GITHUB_REPOSITORY -cne 'e-proo/pos-release-private' -or $env:GITHUB_RUN_ID -cnotmatch '^[0-9]+$'){throw 'Private disposable UI test only.'}
$root='C:\POSLabMgr'+$env:GITHUB_RUN_ID
if(Test-Path -LiteralPath $root){throw 'UI fixture root already exists.'}
$mod=Import-Module ./tools/deployment/windows/PosMaintenanceNative.psm1 -Force -PassThru
& $mod {
    $a=ConvertTo-PosCenterInstance ([pscustomobject]@{format=1;state='ready_local_only';apache_service='POSFieldLocal-Apache';mariadb_service='POSFieldLocal-MariaDB';url='http://127.0.0.1:8092/'})
    $b=ConvertTo-PosCenterInstance ([pscustomobject]@{format=1;state='ready_local_only';apache_service='POSFieldBeta-Apache';mariadb_service='POSFieldBeta-MariaDB';url='http://127.0.0.1:8093/'})
    $expected=[pscustomobject]@{package_type='manager';payload_verified=$true;id=('2.1.0-'+('a'*40));version='2.1.0';sequence=3}
    $ok=[pscustomobject]@{state='committed';manager=[pscustomobject]@{active=$true;id=$expected.id;version='2.1.0';sequence=3}}
    if(-not(Test-PosCenterManagerCommit $ok $expected)){throw 'Exact committed result rejected.'}
    foreach($state in @('aborted','restart_required','manager_pending')){$bad=[pscustomobject]@{state=$state;manager=$ok.manager};if(Test-PosCenterManagerCommit $bad $expected){throw 'Uncommitted result requested restart.'}}
    $bad=[pscustomobject]@{state='committed';manager=[pscustomobject]@{active=$true;id=('2.1.0-'+('b'*40));version='2.1.0';sequence=3}}
    if(Test-PosCenterManagerCommit $bad $expected){throw 'Wrong committed identity requested restart.'}
    if($a.name -cne 'POSFieldLocal' -or $a.http_port -ne 8092 -or $b.name -cne 'POSFieldBeta' -or $b.http_port -ne 8093){throw 'Two installed identities must remain distinct.'}
    foreach($url in @('http://127.0.0.1:0/','http://127.0.0.1:65536/','http://example.com:8093/','http://127.0.0.1:8093/path','http://127.0.0.1:8093/?secret=token','http://127.0.0.1:8093/#x')){
      $denied=$false;try{[void](ConvertTo-PosCenterInstance ([pscustomobject]@{format=1;state='ready_local_only';apache_service='POSFieldBeta-Apache';mariadb_service='POSFieldBeta-MariaDB';url=$url}))}catch{$denied=$true};if(-not $denied){throw 'Invalid endpoint accepted.'}
    }
    $denied=$false;try{[void](ConvertTo-PosCenterInstance ([pscustomobject]@{format=1;state='ready_local_only';apache_service='POSFieldBeta-Apache';mariadb_service='POSFieldLocal-MariaDB';url='http://127.0.0.1:8093/'}))}catch{$denied=$true};if(-not $denied){throw 'Mismatched service identity accepted.'}
}
New-Item -ItemType Directory -Path $root|Out-Null
try {
    & icacls.exe $root /inheritance:r /grant:r '*S-1-5-32-544:(OI)(CI)F' '*S-1-5-18:(OI)(CI)F'|Out-Null
    if($LASTEXITCODE -ne 0){throw 'UI fixture protected ACL failed.'}
    New-Item -ItemType Directory -Path (Join-Path $root 'control')|Out-Null
    & $mod {param($Root)
        # Protected recovery classification and no side effect from inspection.
        $control=Join-Path $Root 'control';$normal=[pscustomobject]@{pending=$false;runtime_pending=$false;open_shifts=0}
        $pending=[pscustomobject]@{pending=$true;runtime_pending=$false;open_shifts=0}
        $runtime=[pscustomobject]@{pending=$true;runtime_pending=$true;open_shifts=$null}
        function Marker([string]$Name,[string]$Id=('a'*32)){
            $path=Join-Path $control $Name;[IO.File]::WriteAllText($path,(@{transaction=$Id}|ConvertTo-Json -Compress),[Text.UTF8Encoding]::new($false));$path
        }
        function Expect([object]$Status,[string]$Mode,[string]$Action=''){
            $p=Get-PosCenterRecoveryPlan $Root $Status
            if($p.mode -cne $Mode -or $p.action -cne $Action){throw "Wrong recovery route: expected $Mode/$Action, got $($p.mode)/$($p.action)"}
        }
        Expect $normal 'none'
        Expect $pending 'support'
        Expect $null 'support'
        $m=Marker 'manager-pending.json'
        $before=(Get-FileHash -LiteralPath $m).Hash
        Expect $pending 'manager' 'RecoverManager'
        Expect $normal 'support'
        if((Get-FileHash -LiteralPath $m).Hash -cne $before){throw 'Recovery inspection changed protected marker.'}
        $r=Marker 'runtime-pending.json'
        Expect $runtime 'support'
        Remove-Item -LiteralPath $m
        Expect $runtime 'runtime' 'RuntimeRecover'
        Expect $pending 'support'
        Remove-Item -LiteralPath $r
        $l=Marker 'update-lan-continuation.json'
        Expect $pending 'lan' 'ResumeLan'
        $pending.open_shifts=1;Expect $pending 'support'
        $pending.open_shifts=0
        $b=Marker 'backup-pending.json'
        Expect $pending 'support';Expect $normal 'support'
        Remove-Item -LiteralPath $b
        $journal=Join-Path $control ('f'*32);New-Item -ItemType Directory -Path $journal|Out-Null
        Expect $pending 'support'
        [IO.File]::WriteAllText((Join-Path $journal '000001.json'),'{"state":"prepared"}')
        Expect $pending 'support'
        [IO.File]::WriteAllText((Join-Path $journal '000001.json'),'{"state":"committed"}')
        Expect $pending 'lan' 'ResumeLan'
        Remove-Item -LiteralPath $journal -Recurse
        Remove-Item -LiteralPath $l
        $m=Marker 'manager-pending.json' '../invalid'
        Expect $pending 'support'
        Remove-Item -LiteralPath $m
        Expect $normal 'none'
        Write-Host 'PASS isolated recovery routing, overlap/unknown denial and unchanged marker.'
        $empty=Get-PosCenterSupportSnapshot $Root;if($null -ne $empty.last_failure -or @($empty.recent_events).Count -ne 0){throw 'Empty support history is not empty.'}
        $id=[guid]::NewGuid().ToString('N');$secret=('b'*64)
        $e=[Exception]::new('outer',[Exception]::new('Invalid download range or length. '+$secret))
        if((Get-PosCenterSupportCode $e) -cne 'archive_range_length'){throw 'Nested exception category lost.'}
        if((Get-PosCenterSupportCode ([Exception]::new('php.exe failed (exit 1); see private installation log.'))) -cne 'native_php_failed'){throw 'Native PHP category lost.'}
        if(-not(Write-PosCenterSupportEvent $Root $id 'Download' 'started' 'none') -or -not(Write-PosCenterSupportEvent $Root $id 'Download' 'failed' 'archive_range_length')){throw 'Persistent event write failed.'}
        if(Write-PosCenterSupportEvent $Root $id 'Download' 'failed' $secret){throw 'Unapproved code leaked.'}
        $events=@(Read-PosCenterSupportEvents $Root);if($events.Count -ne 2 -or @($events|Where-Object {$_.operation_id -ceq $id -and $_.state -ceq 'failed' -and $_.code -ceq 'archive_range_length'}).Count -ne 1){throw 'Persistent support event read failed.'}
        if(($events|ConvertTo-Json -Depth 5) -match $secret){throw 'Sensitive error material leaked.'}
        $dir=Get-PosCenterSupportDirectory $Root
        if(@(Get-ChildItem -LiteralPath $dir -File).Count -ne 2){throw 'Invalid diagnostic event created a file.'}
        $before=Get-PosCenterSupportSnapshot $Root
        if($before.last_failure.operation_id -cne $id -or $before.last_failure.code -cne 'archive_range_length' -or @($before.recent_events).Count -ne 2){throw 'Latest failure summary did not bind existing persistent event.'}
        # Generate only disposable, sanitized later status records; isolate a
        # failure outside the 128-event detail window within the 256-file bound.
        for($k=0;$k -lt 130;$k++){
            $newId=[guid]::NewGuid().ToString('N')
            if(-not(Write-PosCenterSupportEvent $Root $newId 'CenterStatus' 'done' 'none')){throw 'Status fixture write failed.'}
        }
        $snapshot=Get-PosCenterSupportSnapshot $Root
        if(@($snapshot.recent_events).Count -ne 128 -or @($snapshot.recent_events|Where-Object{$_.operation_id -ceq $id}).Count -ne 0 -or $snapshot.last_failure.operation_id -cne $id){throw 'Latest failure was lost outside recent events.'}
        $newFailure=[guid]::NewGuid().ToString('N')
        if(-not(Write-PosCenterSupportEvent $Root $newFailure 'Check' 'failed' 'network')){throw 'Network fixture failed.'}
        $snapshot=Get-PosCenterSupportSnapshot $Root
        if($snapshot.last_failure.operation_id -cne $newFailure -or $snapshot.last_failure.code -cne 'network' -or ($snapshot|ConvertTo-Json -Depth 6) -match $secret){throw 'Newest sanitized failure summary incorrect.'}
        Write-Host 'PASS latest sanitized error retained beyond recent event window, newest failure selected.'

    } $root
    [IO.File]::WriteAllText((Join-Path $root 'control\installed.json'),'{"format":1,"state":"ready_local_only","apache_service":"POSFieldBeta-Apache","mariadb_service":"POSFieldBeta-MariaDB","url":"http://127.0.0.1:8093/"}',[Text.UTF8Encoding]::new($false))
    $bootstrap=Join-Path $root 'bootstrap\windows';New-Item -ItemType Directory -Path $bootstrap -Force|Out-Null
    $launcher=Join-Path $bootstrap 'Invoke-PosMaintenance.ps1'
    @'
#Requires -RunAsAdministrator
param([string]$InstallRoot,[ValidateSet('CenterStatus','Check','ManagerUpdate','Center','Apply')][string]$Action,[string]$PackageDirectory,[switch]$ConfirmMaintenance)
$ErrorActionPreference='Stop'
if($env:GITHUB_ACTIONS -ne 'true' -or $InstallRoot -cne ('C:\POSLabMgr'+$env:GITHUB_RUN_ID)){throw 'Not an isolated UI fixture.'}
if($Action -eq 'Center'){
    $lease=[IO.File]::Open((Join-Path $InstallRoot 'control\.center-window.lock'),[IO.FileMode]::OpenOrCreate,[IO.FileAccess]::ReadWrite,[IO.FileShare]::None)
    try{
        [IO.File]::WriteAllText((Join-Path $InstallRoot 'control\restart-proof.json'),(@{state='reopened_after_lease_release';root=$InstallRoot;pid=$PID}|ConvertTo-Json -Compress),[Text.UTF8Encoding]::new($false))
        Start-Sleep -Seconds 3
    }finally{$lease.Dispose()}
    return
}
if($Action -eq 'Apply'){
    if($PackageDirectory -cne 'fixture-progress' -or -not $ConfirmMaintenance){throw 'Unexpected isolated progress probe.'}
    $work=Join-Path $InstallRoot ('control\'+('e'*32));New-Item -ItemType Directory -Path $work|Out-Null
    $n=0;foreach($state in @('prepared','maintenance_closed','backup_verified','candidate_healthy','committed')){
       $n++;$row=@{event=$n;state=$state;candidate=@{id=('3.4.5-beta.probe-'+('b'*40));database='pos_candidate_private_fixture'};time_utc=[DateTimeOffset]::UtcNow.ToString('o')}
       [IO.File]::WriteAllText((Join-Path $work ('{0:D6}.json' -f $n)),($row|ConvertTo-Json -Depth 4),[Text.UTF8Encoding]::new($false))
       Start-Sleep -Milliseconds 260
    }
    @{state='application_update_complete'}|ConvertTo-Json -Compress;return
}
if($Action -eq 'ManagerUpdate'){
    if($PackageDirectory -ceq 'fixture-denied'){@{state='aborted'}|ConvertTo-Json -Compress;return}
    if($PackageDirectory -cne 'fixture-committed'){throw 'Unexpected fixture delivery.'}
    @{state='committed';manager=@{active=$true;id=('2.1.0-'+('a'*40));version='2.1.0';sequence=3}}|ConvertTo-Json -Depth 5 -Compress;return
}
Start-Sleep -Milliseconds 700
if($Action -eq 'CenterStatus' -and (Test-Path -LiteralPath (Join-Path $InstallRoot 'control\fixture-status-failure'))){throw 'Synthetic connection unavailable.'}
if($Action -eq 'Check'){@{state='not_connected';offers=@()}|ConvertTo-Json -Compress;return}
@{state='center_status';application='fixture';application_sequence=1;manager='2.0.0';domain='beta';runtime=@{apache='2.4.0';php='8.4.0';mariadb='11.8.0';vc='14.52.0'};services=@('Running','Running');http_ready=$true;last_backup_utc=$null;last_check_utc=$null;open_shifts=0;pending=$false;gateway_configured=$false}|ConvertTo-Json -Compress
'@ | Set-Content -LiteralPath $launcher -Encoding ASCII
    $probe=& $mod {param($r) Get-PosCenterInstance $r} $root
    if($probe.name -cne 'POSFieldBeta' -or $probe.http_port -ne 8093){throw 'Protected local instance identity unavailable.'}
    $env:POS_CENTER_LAYOUT_SCREENSHOT='true';$env:POS_CENTER_RESTART_PROBE='true';$env:POS_CENTER_PROGRESS_PROBE='true';$env:POS_CENTER_UX_PROBE='true'
    $result=Show-PosMaintenanceCenter -InstallRoot $root -Launcher $launcher -LayoutProbe
    if(@($result.layout).Count -ne 6 -or -not $result.background_status -or -not $result.offline_check -or -not $result.busy_close_blocked){throw 'UI acceptance incomplete.'}
    & $mod {param($Root)
        $events=@(Read-PosCenterSupportEvents $Root)
        if(-not @($events|Where-Object {$_.operation -ceq 'Check' -and $_.state -ceq 'attention' -and $_.code -ceq 'not_connected'}).Count){throw 'Actual check did not persist outcome.'}
        if(-not @($events|Where-Object {$_.operation -ceq 'ManagerUpdate' -and $_.state -ceq 'attention' -and $_.code -ceq 'aborted'}).Count){throw 'Aborted manager operation diagnostic missing.'}
        if(-not @($events|Where-Object {$_.operation -ceq 'ManagerUpdate' -and $_.state -ceq 'done'}).Count){throw 'Actual committed manager diagnostic missing after close.'}
    } $root
    $proof=Join-Path $root 'control\restart-proof.json'
    if(-not(Test-Path -LiteralPath $proof)){throw 'Replacement process did not confirm exclusive center lease.'}
    $r=Get-Content -LiteralPath $proof -Raw|ConvertFrom-Json
    if($r.state -cne 'reopened_after_lease_release' -or $r.root -cne $root){throw 'Replacement process wrong root.'}
    # Wait only for the short-lived synthetic replacement; never terminate POS.
    $deadline=[DateTime]::UtcNow.AddSeconds(12)
    while((Get-Process -Id $r.pid -ErrorAction SilentlyContinue) -and [DateTime]::UtcNow -lt $deadline){Start-Sleep -Milliseconds 100}
    if(Get-Process -Id $r.pid -ErrorAction SilentlyContinue){throw 'Synthetic replacement did not finish.'}
    Write-Host 'PASS: truthful visible journal milestones, offline warning, no fake percentages, exact manager restart and exclusive handoff; focused native UI fixture only.'
}finally{if(Test-Path -LiteralPath $root){Remove-Item -LiteralPath $root -Recurse -Force}}
