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
        if($env:OS -eq 'Windows_NT'){
            $junction=Join-Path $candidate 'junction'
            [void](New-Item -ItemType Junction -Path $junction -Target $replica)
            try{Deny {Get-PosRuntimeTreeDigest $candidate} 'Reparse point rejected before digest'}finally{[IO.Directory]::Delete($junction)}
        }
    } $work
} finally {Remove-Item -LiteralPath $work -Recurse -Force}
