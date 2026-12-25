#Requires -Version 5.1
Set-StrictMode -Version Latest
$ErrorActionPreference='Stop'
$module=Import-Module (Join-Path $PSScriptRoot '../deployment/windows/PosRuntimeNative.psm1') -Force -PassThru
$work=Join-Path ([IO.Path]::GetTempPath()) ('pos-runtime-swap-'+[guid]::NewGuid().ToString('N'))
[void][IO.Directory]::CreateDirectory($work)
try {
    & $module {
        param($work)
        function Assert($condition,[string]$message){if(-not $condition){throw $message};Write-Host "PASS $message"}
        function Deny([scriptblock]$operation,[string]$message){$denied=$false;try{& $operation|Out-Null}catch{$denied=$true};Assert $denied $message}
        $appBudget=Get-PosApplicationSpaceBudget 3GB 100MB 50MB 50MB 256MB 10MB
        Assert (-not $appBudget.sufficient -and $appBudget.required_bytes -gt 3GB -and $appBudget.shortfall_bytes -gt 0) 'Compressed app fits but peak capacity does not'
        $appEnough=Get-PosApplicationSpaceBudget 6GB 100MB 50MB 50MB 256MB 10MB
        Assert ($appEnough.sufficient -and $appEnough.download_bytes -eq 50MB -and $appEnough.delivery_copy_bytes -eq 50MB) 'Application budget reports actual transfer/copy and adequate operation capacity'
        $appCached=Get-PosApplicationSpaceBudget 6GB 100MB 0 0 256MB 10MB
        Assert ($appEnough.required_bytes-$appCached.required_bytes -eq 100MB) 'Verified cached delivery avoids counting completed transfer and copy'
        Deny {Get-PosApplicationSpaceBudget 3GB 100MB -1 0 0 0} 'Invalid negative app capacity input denied'
        Deny {Get-PosApplicationSpaceBudget 3GB 100MB 0 0 ([long]::MaxValue) 0} 'Application capacity arithmetic overflow denied'
        # Real Windows file filtering must not treat next.json as an event.
        $journal=Join-Path $work 'journal';[void][IO.Directory]::CreateDirectory($journal)
        foreach($f in @('next.json','original.json','000001.json','000002.json','state.json','backup.json')){
            [IO.File]::WriteAllText((Join-Path $journal $f),'{}')
        }
        $events=@(Get-PosRuntimeJournalEvents $journal)
        Assert ($events.Count -eq 2 -and $events[-1].Name -ceq '000002.json') 'Runtime event discovery excludes descriptor and evidence files'
        [IO.File]::WriteAllText((Join-Path $journal '000004.json'),'{}')
        Deny {Get-PosRuntimeJournalEvents $journal} 'Runtime journal gap fails closed'
        Remove-Item -LiteralPath (Join-Path $journal '000004.json')
        # Synthetic retired generations only. The actual purge entry point is
        # additionally gated by terminal history + exact encrypted backup.
        $tx='1234567890abcdef1234567890abcdef';$retainedWork=Join-Path $work ('runtime-work-'+$tx)
        $retired=Join-Path $retainedWork 'native-retained/php';$oldRecovery=Join-Path $retainedWork 'recovery-php'
        foreach($path in @($retired,$oldRecovery)){[void][IO.Directory]::CreateDirectory($path);[IO.File]::WriteAllText((Join-Path $path 'old.txt'),'retired synthetic bytes')}
        $asset1=[pscustomobject]@{relative='native-retained/php';sha256=(Get-PosRuntimeTreeDigest $retired);kind='web'}
        $asset2=[pscustomobject]@{relative='recovery-php';sha256=(Get-PosRuntimeTreeDigest $oldRecovery);kind='web'}
        $ret=[pscustomobject]@{transaction=$tx;sequence=2;eligible=$true;backup_sha256=('a'*64);assets=@($asset1,$asset2)}
        $untouched=Join-Path $work 'live-business-marker';[IO.File]::WriteAllText($untouched,'live must remain')
        Deny {Remove-PosRetainedRuntimeAssets $retainedWork $ret} 'Retention deletion requires explicit confirmation'
        $ret.eligible=$false;Deny {Remove-PosRetainedRuntimeAssets $retainedWork $ret -Confirm} 'Protected retained generations cannot be removed';$ret.eligible=$true
        $asset1.relative='../live';Deny {Remove-PosRetainedRuntimeAssets $retainedWork $ret -Confirm} 'Retention rejects arbitrary and traversal paths';$asset1.relative='native-retained/php'
        [IO.File]::WriteAllText((Join-Path $oldRecovery 'old.txt'),'changed')
        Deny {Remove-PosRetainedRuntimeAssets $retainedWork $ret -Confirm} 'All retention digests checked before removing any asset'
        Assert ((Test-Path -LiteralPath $retired) -and (Test-Path -LiteralPath $oldRecovery) -and -not(Test-Path -LiteralPath (Join-Path $retainedWork 'retention-intent.json'))) 'Failed preflight leaves every generation and journal intact'
        [IO.File]::WriteAllText((Join-Path $oldRecovery 'old.txt'),'retired synthetic bytes')
        $result=Remove-PosRetainedRuntimeAssets $retainedWork $ret -Confirm
        Assert ($result.state -ceq 'removed_retired_generation' -and -not(Test-Path -LiteralPath $retired) -and -not(Test-Path -LiteralPath $oldRecovery) -and [IO.File]::ReadAllText($untouched) -ceq 'live must remain') 'Retired assets only removed after exact approved selection'
        Assert ((Remove-PosRetainedRuntimeAssets $retainedWork $ret -Confirm).state -ceq 'already_removed' -and (Test-Path -LiteralPath (Join-Path $retainedWork 'retention-completed.json'))) 'Completed retention is idempotent and auditable'
        $tx2='abcdef1234567890abcdef1234567890';$interrupted=Join-Path $work ('runtime-work-'+$tx2)
        $old1=Join-Path $interrupted 'native-retained/php';$old2=Join-Path $interrupted 'recovery-php'
        foreach($path in @($old1,$old2)){[void][IO.Directory]::CreateDirectory($path);[IO.File]::WriteAllText((Join-Path $path 'old.txt'),'retired synthetic bytes')}
        $ret.transaction=$tx2
        $identity=[ordered]@{transaction=$tx2;sequence=$ret.sequence;backup_sha256=$ret.backup_sha256;assets=@($ret.assets)}
        [IO.File]::WriteAllText((Join-Path $interrupted 'retention-intent.json'),(ConvertTo-Json -InputObject $identity -Depth 7 -Compress),[Text.UTF8Encoding]::new($false))
        $trash=Join-Path $interrupted 'retention-trash-0';[IO.Directory]::Move($old1,$trash)
        [IO.File]::WriteAllText((Join-Path $trash 'old.txt'),'unexpected')
        Deny {Remove-PosRetainedRuntimeAssets $interrupted $ret -Confirm} 'Changed interrupted quarantine stops cleanup safely'
        Assert (Test-Path -LiteralPath $old2) 'Another retired asset is untouched on quarantine mismatch'
        [IO.File]::WriteAllText((Join-Path $trash 'old.txt'),'retired synthetic bytes')
        Assert ((Remove-PosRetainedRuntimeAssets $interrupted $ret -Confirm).state -ceq 'removed_retired_generation') 'Interrupted quarantine rename resumes idempotently'
        $active=Join-Path $work 'live';$candidate=Join-Path $work 'candidate';$old=Join-Path $work 'retained'
        foreach($dir in @($active,$candidate)){[void][IO.Directory]::CreateDirectory((Join-Path $dir 'bin'))}
        [IO.File]::WriteAllText((Join-Path $active 'bin/version.txt'),'old')
        [IO.File]::WriteAllText((Join-Path $candidate 'bin/version.txt'),'new')
        $a=Get-PosRuntimeTreeDigest $active;$b=Get-PosRuntimeTreeDigest $candidate
        $replica=Join-Path $work 'recovery'
        Copy-PosRuntimeTree $active $replica
        Assert ((Get-PosRuntimeTreeDigest $replica) -ceq $a) 'Verified independent old tree copy'
        Deny {Copy-PosRuntimeTree $active $replica} 'Copy never overwrites a destination'
        Set-PosRuntimeSlot $active $candidate $old $a $b forward
        Assert ((Get-PosRuntimeSlot $active $a $b) -eq 'new' -and (Get-PosRuntimeSlot $old $a $b) -eq 'old') 'Two-rename forward preserves old candidate'
        Set-PosRuntimeSlot $active $candidate $old $a $b forward
        Assert ((Get-PosRuntimeSlot $active $a $b) -eq 'new') 'Forward retry is idempotent'
        Set-PosRuntimeSlot $active $candidate $old $a $b rollback
        Assert ((Get-PosRuntimeSlot $active $a $b) -eq 'old' -and (Get-PosRuntimeSlot $candidate $a $b) -eq 'new') 'Rollback restores exact old tree'
        Set-PosRuntimeSlot $active $candidate $old $a $b rollback
        Assert ((Get-PosRuntimeSlot $active $a $b) -eq 'old') 'Rollback retry is idempotent'
        [IO.Directory]::Move($active,$old)
        Set-PosRuntimeSlot $active $candidate $old $a $b forward
        Assert ((Get-PosRuntimeSlot $active $a $b) -eq 'new') 'Interrupted first rename resumes forward'
        [IO.Directory]::Move($active,$candidate)
        Set-PosRuntimeSlot $active $candidate $old $a $b rollback
        Assert ((Get-PosRuntimeSlot $active $a $b) -eq 'old') 'Interrupted reverse rename restores original'
        [IO.Directory]::Move($active,$old)
        Set-PosRuntimeSlot $active $candidate $old $a $b rollback
        Assert ((Get-PosRuntimeSlot $active $a $b) -eq 'old') 'Interrupted forward rename can recover backward'
        [IO.File]::WriteAllText((Join-Path $candidate 'bin/version.txt'),'tampered')
        Deny {Set-PosRuntimeSlot $active $candidate $old $a $b forward} 'Tampered candidate fails closed'
        Assert ((Get-PosRuntimeTreeDigest $active) -ceq $a -and -not(Test-Path -LiteralPath $old)) 'Tampered candidate does not change active tree'
        [IO.File]::WriteAllText((Join-Path $candidate 'bin/version.txt'),'new')
        Copy-PosRuntimeTree $active $old
        Deny {Set-PosRuntimeSlot $active $candidate $old $a $b rollback} 'Ambiguous three-directory state fails closed'
        Assert ((Get-PosRuntimeTreeDigest $active) -ceq $a) 'Ambiguous state does not move live directory'
        # Pure budget tests with deliberately constrained free space. Actual
        # enforcement samples DriveInfo independently at both entry gates.
        $space=Get-PosRuntimeSpaceBudget 500MB 200MB 50MB 100MB 90MB 500MB 200MB
        Assert (-not $space.sufficient -and $space.shortfall_bytes -eq ($space.required_bytes-$space.available_bytes) -and $space.download_bytes -lt $space.available_bytes) 'ZIP fits but complete runtime update does not'
        $room=Get-PosRuntimeSpaceBudget 10GB 200MB 50MB 100MB 90MB 500MB 200MB
        Assert ($room.sufficient -and $room.shortfall_bytes -eq 0) 'Enough disk space permits operation'
        $later=Get-PosRuntimeSpaceBudget 600MB 200MB 0 100MB 90MB 500MB 200MB
        Assert (-not $later.sufficient -and $later.download_bytes -eq 0 -and $later.shortfall_bytes -gt 0) 'Downloaded archive still requires enough staging/backup space'
        $floor=Get-PosRuntimeSpaceBudget (2GB+50MB) 1MB 100MB 1MB 1MB 1MB 1MB
        Assert (-not $floor.sufficient -and $floor.required_bytes -eq (2GB+100MB) -and $floor.shortfall_bytes -eq 50MB) 'Archive fits alone but must not consume the required post-download staging margin'
        Deny {Get-PosRuntimeSpaceBudget -1 1 1 1 1 1 1} 'Negative free space fails closed'
        $manager=Get-PosManagerSpaceBudget (2GB+12MB) 4MB 8MB 8MB
        Assert (-not $manager.sufficient -and $manager.required_bytes -eq (2GB+16MB) -and $manager.shortfall_bytes -eq 4MB) 'Manager requires transfer plus protected delivery capacity beyond the reserve'
        $cached=Get-PosManagerSpaceBudget (2GB+12MB) 4MB 0 8MB
        Assert ($cached.sufficient -and $cached.download_bytes -eq 0 -and $cached.delivery_copy_bytes -eq 8MB) 'Verified cached manager bytes do not charge network transfer twice'
        $staged=Get-PosManagerSpaceBudget (2GB-1) 4MB 0 0
        Assert (-not $staged.sufficient -and $staged.shortfall_bytes -eq 1) 'Manager activation rechecks retained reserve even after verified transfer'
        Deny {Get-PosManagerSpaceBudget 3GB -1 0 0} 'Manager capacity rejects invalid expanded size'
        Deny {Get-PosManagerSpaceBudget 3GB 1MB 2GB 0} 'Manager capacity rejects out-of-bounds transfer'
        if($env:OS -eq 'Windows_NT'){
            $junction=Join-Path $candidate 'junction'
            [void](New-Item -ItemType Junction -Path $junction -Target $replica)
            try{Deny {Get-PosRuntimeTreeDigest $candidate} 'Reparse point rejected before digest'}finally{[IO.Directory]::Delete($junction)}
        }
    } $work
} finally {Remove-Item -LiteralPath $work -Recurse -Force}
