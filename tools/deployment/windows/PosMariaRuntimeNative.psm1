#Requires -Version 5.1
Set-StrictMode -Version Latest
$ErrorActionPreference='Stop'
Import-Module (Join-Path $PSScriptRoot 'PosNative.psm1')

# MariaDB data trees can be much larger than a runtime package. Stream
# per-file SHA-256, do not load DB contents into memory, reject all reparse
# points. These primitives are called only with a cleanly stopped database.
function Assert-PosMariaRegular([string]$Path,[switch]$Directory){
    $item=Get-Item -LiteralPath $Path -Force
    if(($item.Attributes -band [IO.FileAttributes]::ReparsePoint) -or ($item.PSIsContainer -ne [bool]$Directory)){throw 'Unsafe MariaDB candidate or data path.'}
    $item
}
function Get-PosMariaTree([string]$Root){
    $base=(Assert-PosMariaRegular $Root -Directory).FullName.TrimEnd([char[]]@('\','/'))
    $stack=[Collections.Generic.Stack[string]]::new();$stack.Push($base)
    $rows=[Collections.Generic.Dictionary[string,object]]::new([StringComparer]::OrdinalIgnoreCase)
    $total=[long]0
    while($stack.Count){
        foreach($entry in Get-ChildItem -LiteralPath ($stack.Pop()) -Force){
            if($entry.Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'MariaDB data tree contains a link.'}
            $name=$entry.FullName.Substring($base.Length+1).Replace('\','/')
            if($name -match '[<>:"|?*\x00-\x1f]' -or @($name.Split('/')|Where-Object{$_ -in @('','.','..') -or $_ -match '[. ]$'}).Count -or $rows.ContainsKey($name)){throw 'Unsafe MariaDB relative data path.'}
            if($entry.PSIsContainer){$rows.Add($name,[ordered]@{path=$name;kind='directory'});$stack.Push($entry.FullName)}
            else{
                $total+=[long]$entry.Length
                if($total -lt 0 -or $total -gt 2TB){throw 'MariaDB data tree size outside reviewed recovery limit.'}
                $rows.Add($name,[ordered]@{path=$name;kind='file';bytes=[long]$entry.Length;sha256=(Get-FileHash -LiteralPath $entry.FullName -Algorithm SHA256).Hash.ToLowerInvariant()})
            }
            if($rows.Count -gt 2000000){throw 'MariaDB data tree inventory outside reviewed limit.'}
        }
    }
    $names=[string[]]@($rows.Keys);[Array]::Sort($names,[StringComparer]::Ordinal)
    foreach($name in $names){$rows[$name]}
}
function Get-PosMariaTreeDigest([string]$Root){
    $hash=[Security.Cryptography.SHA256]::Create()
    try{
        # Hash one canonical path record at a time instead of serializing the
        # complete database tree to one large JSON string.
        $bytes=[long]0;$count=[long]0
        foreach($row in Get-PosMariaTree $Root){
            $raw=[Text.UTF8Encoding]::new($false).GetBytes((ConvertTo-Json -InputObject $row -Depth 4 -Compress)+"`n")
            [void]$hash.TransformBlock($raw,0,$raw.Length,$raw,0);$count++
            if($row.kind -eq 'file'){$bytes+=$row.bytes}
        }
        [void]$hash.TransformFinalBlock([byte[]]@(),0,0)
        [pscustomobject]@{sha256=([BitConverter]::ToString($hash.Hash)).Replace('-','').ToLowerInvariant();bytes=$bytes;entries=$count}
    }finally{$hash.Dispose()}
}
function Copy-PosMariaDataTree([string]$Source,[string]$Destination){
    $src=(Assert-PosMariaRegular $Source -Directory).FullName
    if(Test-Path -LiteralPath $Destination){throw 'MariaDB clone target must be new.'}
    $parent=Split-Path -Parent $Destination;[void](Assert-PosMariaRegular $parent -Directory)
    $rows=@(Get-PosMariaTree $src)
    if(-not @($rows|Where-Object{$_.kind -ceq 'file'}).Count){throw 'Empty MariaDB data tree refused.'}
    [void][IO.Directory]::CreateDirectory($Destination)
    foreach($row in $rows){
        $dst=Join-Path $Destination $row.path
        if($row.kind -ceq 'directory'){[void][IO.Directory]::CreateDirectory($dst);continue}
        [void][IO.Directory]::CreateDirectory((Split-Path -Parent $dst))
        $from=Join-Path $src $row.path;[void](Assert-PosMariaRegular $from)
        [IO.File]::Copy($from,$dst,$false)
        if((Get-Item -LiteralPath $dst).Length -ne $row.bytes -or (Get-FileHash -LiteralPath $dst -Algorithm SHA256).Hash -ine $row.sha256){throw 'MariaDB clone copied file differs.'}
    }
    $sourceProof=Get-PosMariaTreeDigest $src;$targetProof=Get-PosMariaTreeDigest $Destination
    if($sourceProof.sha256 -cne $targetProof.sha256 -or $sourceProof.bytes -ne $targetProof.bytes -or $sourceProof.entries -ne $targetProof.entries){throw 'Cold MariaDB clone differs from original.'}
    $targetProof
}
function Assert-PosMariaAdminPath([string]$Path){
    [void](Assert-PosMariaRegular $Path -Directory)
    foreach($rule in (Get-Acl -LiteralPath $Path).GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier])){
        if($rule.AccessControlType -eq 'Allow' -and $rule.IdentityReference.Value -notin @('S-1-5-18','S-1-5-32-544')){throw 'MariaDB candidate work is not administrator-only.'}
    }
}
function Assert-PosMariaOwnedStopped([object]$I,[string]$Transaction){
    if($Transaction -cnotmatch '^[a-f0-9]{32}$'){throw 'Invalid MariaDB runtime transaction.'}
    [void](Assert-PosMariaRegular $I.gate)
    $gate=[IO.File]::ReadAllText($I.gate)|ConvertFrom-Json
    if($gate.transaction -cne $Transaction){throw 'MariaDB cold clone requires the owned maintenance gate.'}
    foreach($record in @(@($I.state.apache_service,$I.httpd),@($I.state.mariadb_service,(Join-Path $I.root 'runtime\mariadb\bin\mariadbd.exe')))){
        $name=[string]$record[0];$exe=[string]$record[1]
        if($name -cnotmatch '^[A-Za-z][A-Za-z0-9_-]{0,24}-(Apache|MariaDB)$'){throw 'Invalid owned service identity.'}
        $svc=Get-CimInstance Win32_Service -Filter "Name='$name'"
        if(-not $svc -or $svc.StartName -ine "NT SERVICE\$name" -or $svc.PathName -notlike "*$exe*" -or $svc.State -ne 'Stopped' -or $svc.StartMode -ne 'Manual'){throw 'Owned Apache and MariaDB must be stopped/manual before cold clone.'}
    }
}
function New-PosMariaColdCandidate([object]$I,[string]$Transaction){
    Assert-PosMariaOwnedStopped $I $Transaction
    $work=Join-Path $I.root ('control\runtime-work-'+$Transaction)
    Assert-PosMariaAdminPath (Join-Path $I.root 'control');Assert-PosMariaAdminPath $work
    $data=Join-Path $work 'native-data'
    if(Test-Path -LiteralPath $data){throw 'MariaDB candidate data already exists; recover explicitly.'}
    [void][IO.Directory]::CreateDirectory($data)
    Copy-PosMariaDataTree (Join-Path $I.root 'data\mariadb') (Join-Path $data 'mariadb')
}
# Batch mode escapes backslashes unless --raw is supplied. Accept exactly one
# tab-delimited result with an unescaped native path, not an arbitrary equivalent path.
function Assert-PosMariaCandidateIdentity([string]$Output,[string]$TargetVersion,[int]$Port,[string]$CandidateData,[string]$Pipe){
    $row=$Output.TrimEnd([char[]]@("`r","`n"))
    $fields=$row -split "`t"
    $shape=$fields.Count -eq 4 -and $row -notmatch '[\r\n]'
    $version=$false;$endpoint=$false;$data=$false;$pipeMatches=$false
    if($shape){
        $version=$fields[0] -cmatch ('^'+[regex]::Escape($TargetVersion)+'-MariaDB(?:$|[-\s])')
        $endpoint=$fields[1] -ceq ([string]$Port)
        $data=$fields[2].Replace('/','\').TrimEnd([char[]]@('\','/')) -ieq $CandidateData
        $pipeMatches=$fields[3] -ceq $Pipe
    }
    if(-not ($shape -and $version -and $endpoint -and $data -and $pipeMatches)){
        throw "Candidate server identity/port/datadir proof differs (shape=$shape version=$version port=$endpoint datadir=$data pipe=$pipeMatches)."
    }
}
function Invoke-PosMariaIsolatedUpgrade([object]$I,[string]$Manager,[string]$Transaction,[string]$TargetVersion,[object]$SourceLogical,[object]$SourcePrivileges,[scriptblock]$ApplicationProbe){
    Assert-PosMariaOwnedStopped $I $Transaction
    if($TargetVersion -cnotmatch '^11\.8\.\d+$'){throw 'Unapproved MariaDB target family.'}
    $work=Join-Path $I.root ('control\runtime-work-'+$Transaction)
    Assert-PosMariaAdminPath (Join-Path $I.root 'control');Assert-PosMariaAdminPath $work
    $scratch=Join-Path $work 'maria-probe';$candidateData=Join-Path $work 'native-data\mariadb'
    if(Test-Path -LiteralPath $scratch){throw 'Existing candidate server scratch requires explicit recovery.'}
    [void](Assert-PosMariaRegular $candidateData -Directory)
    [void][IO.Directory]::CreateDirectory((Join-Path $scratch 'db-temp'))
    $listener=[Net.Sockets.TcpListener]::new([Net.IPAddress]::Loopback,0);$listener.Start();$port=([Net.IPEndPoint]$listener.LocalEndpoint).Port;$listener.Stop()
    $configTool=Join-Path $Manager 'pos-maria-runtime-config.php'
    $fingerprintTool=Join-Path $Manager 'pos-db-fingerprint.php'
    $cfg=(Invoke-PosNative -Exe $I.php -Arguments @('-c',$I.php_ini,$configTool,$I.root,$Transaction,[string]$port) -LogFile $I.log).Output|ConvertFrom-Json
    if($cfg.scratch.Replace('/','\') -cne $scratch -or $cfg.candidate_data.Replace('/','\') -cne $candidateData -or $cfg.port -ne $port){throw 'MariaDB candidate configuration points outside owned scratch.'}
    $bin=Join-Path ($cfg.candidate_binary.Replace('/','\')) 'bin'
    $server=Join-Path $bin 'mariadbd.exe';$client=Join-Path $bin 'mariadb.exe';$admin=Join-Path $bin 'mariadb-admin.exe';$upgrade=Join-Path $bin 'mariadb-upgrade.exe'
    foreach($file in @($server,$client,$admin,$upgrade)){[void](Assert-PosMariaRegular $file)}
    $version=(Invoke-PosNative -Exe $server -Arguments @('--version')).Output
    if($version -notmatch ('(?<![0-9.])'+[regex]::Escape($TargetVersion)+'-MariaDB')){throw 'MariaDB candidate executable version mismatch.'}
    $oldPath=$env:PATH;$process=$null;$clean=$false
    try{
        $env:PATH=$bin+';'+$env:SystemRoot+'\System32;'+$env:SystemRoot
        $start=[Diagnostics.ProcessStartInfo]::new();$start.FileName=$server;$start.Arguments=(@("--defaults-file=$($cfg.server_config)",'--console')|ForEach-Object{ConvertTo-PosNativeArgument $_}) -join ' ';$start.WorkingDirectory=$scratch;$start.UseShellExecute=$false;$start.CreateNoWindow=$true
        $process=[Diagnostics.Process]::Start($start)
        $identity=$null
        for($n=0;$n -lt 50;$n++){
            if($process.HasExited){throw 'Isolated MariaDB candidate exited during startup.'}
            $r=Invoke-PosNative -Exe $client -Arguments @("--defaults-file=$($cfg.client_config)",'--batch','--raw','--skip-column-names','--connect-timeout=2','--execute=SELECT VERSION(),@@port,@@datadir,@@socket;') -TimeoutSeconds 5 -AllowFailure
            if($r.ExitCode -eq 0){$identity=$r.Output;break}
            Start-Sleep -Milliseconds 500
        }
        if($null -eq $identity){throw 'Isolated MariaDB candidate did not answer the identity request.'}
        Assert-PosMariaCandidateIdentity $identity $TargetVersion $port $candidateData $cfg.pipe
        $bound=@(Get-NetTCPConnection -State Listen -LocalPort $port)
        if($bound.Count -ne 1 -or $bound[0].LocalAddress -cne '127.0.0.1' -or $bound[0].OwningProcess -ne $process.Id){throw 'MariaDB candidate network listener is not owned loopback.'}
        # Force the actual vendor's compatibility/table upgrade even for
        # patch versions; it can only connect through the isolated pipe.
        [void](Invoke-PosNative -Exe $upgrade -Arguments @("--defaults-file=$($cfg.client_config)",'--force') -WorkingDirectory $scratch -TimeoutSeconds 1800 -LogFile $I.log)
        # Use the same known old client for source and candidate measurements.
        $logical=(Invoke-PosNative -Exe $I.php -Arguments @('-c',$I.php_ini,$fingerprintTool,$I.client,$cfg.client_config,$I.state.database) -TimeoutSeconds 1800 -LogFile $I.log).Output|ConvertFrom-Json
        $privileges=(Invoke-PosNative -Exe $I.php -Arguments @('-c',$I.php_ini,$fingerprintTool,$I.client,$cfg.client_config,$I.state.database,'privileges') -TimeoutSeconds 1800 -LogFile $I.log).Output|ConvertFrom-Json
        if($logical.sha256 -cne $SourceLogical.sha256 -or $logical.schema_sha256 -cne $SourceLogical.schema_sha256 -or $logical.tables -ne $SourceLogical.tables -or $logical.triggers -ne $SourceLogical.triggers -or $privileges.sha256 -cne $SourcePrivileges.sha256){throw 'Candidate MariaDB data, schema, triggers, SQL defaults or grants differ.'}
        if(-not $ApplicationProbe){throw 'Isolated MariaDB application probe required.'}
        $app=& $ApplicationProbe $I $Manager $Transaction $port
        if(-not $app.http_ready -or -not $app.isolated){throw 'Candidate MariaDB application login proof missing.'}
        $postApp=(Invoke-PosNative -Exe $I.php -Arguments @('-c',$I.php_ini,$fingerprintTool,$I.client,$cfg.client_config,$I.state.database) -TimeoutSeconds 1800 -LogFile $I.log).Output|ConvertFrom-Json
        if($postApp.sha256 -cne $logical.sha256){throw 'Candidate application probe changed protected MariaDB data.'}
        [void](Invoke-PosNative -Exe $admin -Arguments @("--defaults-file=$($cfg.client_config)",'shutdown') -TimeoutSeconds 60 -LogFile $I.log)
        if(-not $process.WaitForExit(60000) -or $process.ExitCode -ne 0){throw 'Candidate MariaDB did not shut down cleanly.'}
        $clean=$true
        [pscustomobject]@{version=$TargetVersion;isolated=$true;loopback=$true;http_ready=$true;logical_sha256=$logical.sha256;schema_sha256=$logical.schema_sha256;privileges_sha256=$privileges.sha256;tables=$logical.tables;triggers=$logical.triggers;clean_shutdown=$true;candidate_data=(Get-PosMariaTreeDigest $candidateData)}
    }finally{
        if($process){try{if(-not $process.HasExited){$process.Kill();[void]$process.WaitForExit(10000)}}finally{$process.Dispose()}}
        $env:PATH=$oldPath
        # Remove isolated root client credentials after successful clean
        # shutdown; on failure retain only in ACL-protected scratch for recovery.
        if($clean -and (Test-Path -LiteralPath $cfg.client_config)){Remove-Item -LiteralPath $cfg.client_config -Force}
    }
}
function Get-PosMariaWork([object]$I,[string]$Transaction){
    if($Transaction -cnotmatch '^[a-f0-9]{32}$'){throw 'Invalid engine runtime transaction.'}
    $control=Join-Path $I.root 'control';Assert-PosMariaAdminPath $control
    $work=Join-Path $control ('runtime-work-'+$Transaction);Assert-PosMariaAdminPath $work
    $p=[IO.File]::ReadAllText((Join-Path $control 'runtime-pending.json'))|ConvertFrom-Json
    if($p.transaction -cne $Transaction -or (@($p.components.PSObject.Properties.Name) -join ',') -cne 'mariadb' -or $p.candidate_id -cnotmatch '^[0-9]+\.[0-9]+\.[0-9]+-[a-f0-9]{40}$'){throw 'Invalid pending MariaDB runtime transaction.'}
    [pscustomobject]@{work=$work;pending=$p;stage=(Join-Path $control ('runtime-candidates\'+$p.candidate_id))}
}
function Write-PosMariaDurable([string]$Path,[object]$Record){
    $raw=ConvertTo-Json -InputObject $Record -Depth 7 -Compress
    $f=[IO.File]::Open($Path,[IO.FileMode]::CreateNew,[IO.FileAccess]::Write,[IO.FileShare]::None)
    try{$bytes=[Text.UTF8Encoding]::new($false).GetBytes($raw);$f.Write($bytes,0,$bytes.Length);$f.Flush($true)}finally{$f.Dispose()}
}
function Initialize-PosMariaRuntimeBinaries([object]$I,[string]$Transaction){
    $x=Get-PosMariaWork $I $Transaction
    Assert-PosMariaAdminPath $x.stage
    $manifest=Join-Path $x.stage '.runtime-manifest.json'
    [void](Assert-PosMariaRegular $manifest)
    if((Get-FileHash -LiteralPath $manifest -Algorithm SHA256).Hash -ine $x.pending.manifest_sha256){throw 'Signed MariaDB manifest differs.'}
    $m=[IO.File]::ReadAllText($manifest)|ConvertFrom-Json
    $source=Join-Path $x.stage 'mariadb'
    $actual=@(Get-PosMariaTree $source|Where-Object{$_.kind -ceq 'file'})
    $expected=@($m.files|Where-Object{$_.path.StartsWith('mariadb/',[StringComparison]::Ordinal)})
    if($actual.Count -ne $expected.Count -or -not $actual.Count){throw 'MariaDB stage inventory differs.'}
    $lookup=[Collections.Generic.Dictionary[string,object]]::new([StringComparer]::Ordinal)
    foreach($row in $expected){$lookup.Add($row.path.Substring(8),$row)}
    foreach($row in $actual){if(-not $lookup.ContainsKey($row.path) -or $lookup[$row.path].sha256 -cne $row.sha256 -or [long]$lookup[$row.path].bytes -ne $row.bytes){throw 'Signed MariaDB component file differs.'}}
    $parent=Join-Path $x.work 'native-candidates';[void][IO.Directory]::CreateDirectory($parent)
    Copy-PosMariaDataTree $source (Join-Path $parent 'mariadb')
}
function Initialize-PosMariaNativeSwapPlan([object]$I,[string]$Transaction){
    Assert-PosMariaOwnedStopped $I $Transaction
    $x=Get-PosMariaWork $I $Transaction
    $data=Join-Path $x.work 'native-data\mariadb';$oldData=Join-Path $I.root 'data\mariadb'
    # A stable transaction identity inside the candidate survives legitimate
    # database writes at startup, unlike a physical file checksum. No source
    # file is modified. A prior candidate identity is replaced only in clone.
    $marker=Join-Path $data '.pos-runtime-candidate.json'
    if(Test-Path -LiteralPath $marker){[void](Assert-PosMariaRegular $marker);Remove-Item -LiteralPath $marker -Force}
    Write-PosMariaDurable $marker ([ordered]@{transaction=$Transaction;manifest_sha256=$x.pending.manifest_sha256})
    $hash=(Get-FileHash -LiteralPath $marker -Algorithm SHA256).Hash.ToLowerInvariant()
    $binary=Join-Path $x.work 'native-candidates\mariadb'
    $plan=[ordered]@{transaction=$Transaction;manifest_sha256=$x.pending.manifest_sha256;data_marker_sha256=$hash;slots=[ordered]@{binary=[ordered]@{old=(Get-PosMariaTreeDigest (Join-Path $I.root 'runtime\mariadb')).sha256;new=(Get-PosMariaTreeDigest $binary).sha256};data=[ordered]@{old=(Get-PosMariaTreeDigest $oldData).sha256;new=(Get-PosMariaTreeDigest $data).sha256}}}
    if($plan.slots.binary.old -ceq $plan.slots.binary.new -or $plan.slots.data.old -ceq $plan.slots.data.new){throw 'MariaDB candidate plan is not distinct.'}
    foreach($name in @('native-retained','native-retained-data')){[void][IO.Directory]::CreateDirectory((Join-Path $x.work $name))}
    Write-PosMariaDurable (Join-Path $x.work 'native-swap.json') $plan
    $plan
}
function Get-PosMariaSlot([string]$Path,[string]$OldHash,[string]$NewHash){
    if(-not(Test-Path -LiteralPath $Path)){return 'absent'}
    $h=(Get-PosMariaTreeDigest $Path).sha256
    if($h -ceq $OldHash){return 'old'}
    if($h -ceq $NewHash){return 'new'}
    throw 'Unknown MariaDB directory content; no automatic move.'
}
function Set-PosMariaSlot([string]$Active,[string]$Candidate,[string]$Retained,[string]$OldHash,[string]$NewHash,[ValidateSet('forward','rollback')][string]$Direction){
    if($OldHash -cnotmatch '^[a-f0-9]{64}$' -or $NewHash -cnotmatch '^[a-f0-9]{64}$' -or $OldHash -ceq $NewHash){throw 'Invalid MariaDB swap hashes.'}
    $state=(Get-PosMariaSlot $Active $OldHash $NewHash)+'/'+(Get-PosMariaSlot $Candidate $OldHash $NewHash)+'/'+(Get-PosMariaSlot $Retained $OldHash $NewHash)
    if($state -notin @('old/new/absent','absent/new/old','new/absent/old')){throw 'Ambiguous MariaDB swap state.'}
    if($Direction -ceq 'forward'){
        if($state -eq 'old/new/absent'){[IO.Directory]::Move($Active,$Retained);$state='absent/new/old'}
        if($state -eq 'absent/new/old'){[IO.Directory]::Move($Candidate,$Active)}
        if((Get-PosMariaSlot $Active $OldHash $NewHash) -ne 'new' -or (Get-PosMariaSlot $Retained $OldHash $NewHash) -ne 'old' -or (Test-Path -LiteralPath $Candidate)){throw 'Engine forward move proof failed.'}
    }else{
        if($state -eq 'new/absent/old'){[IO.Directory]::Move($Active,$Candidate);$state='absent/new/old'}
        if($state -eq 'absent/new/old'){[IO.Directory]::Move($Retained,$Active)}
        if((Get-PosMariaSlot $Active $OldHash $NewHash) -ne 'old' -or (Get-PosMariaSlot $Candidate $OldHash $NewHash) -ne 'new' -or (Test-Path -LiteralPath $Retained)){throw 'Engine rollback move proof failed.'}
    }
}
function Get-PosMariaCandidateMarker([string]$Path,[string]$Expected){
    if(-not(Test-Path -LiteralPath $Path -PathType Container)){return $false}
    [void](Assert-PosMariaRegular $Path -Directory)
    $marker=Join-Path $Path '.pos-runtime-candidate.json'
    if(-not(Test-Path -LiteralPath $marker)){return $false}
    [void](Assert-PosMariaRegular $marker)
    (Get-FileHash -LiteralPath $marker -Algorithm SHA256).Hash -ieq $Expected
}
function Get-PosMariaPostStartCandidateHash([string]$Active,[string]$Candidate,[string]$Retained,[object]$Plan){
    # Once the new server has run, its datadir may legitimately differ from
    # the cold SHA even without sales. Before restoring anything, establish
    # unique candidate identity and exact never-written old datadir digest.
    $matches=@(foreach($path in @($Active,$Candidate)){if(Get-PosMariaCandidateMarker $path $Plan.data_marker_sha256){$path}})
    if($matches.Count -ne 1){throw 'Cannot identify private candidate data after engine start.'}
    if((Test-Path -LiteralPath $Retained) -and (Get-PosMariaTreeDigest $Retained).sha256 -cne $Plan.slots.data.old){throw 'Retained original MariaDB data changed.'}
    (Get-PosMariaTreeDigest $matches[0]).sha256
}
function Invoke-PosMariaRuntimeSwap([object]$I,[string]$Transaction,[ValidateSet('forward','rollback')][string]$Direction){
    Assert-PosMariaOwnedStopped $I $Transaction
    $x=Get-PosMariaWork $I $Transaction;$planPath=Join-Path $x.work 'native-swap.json'
    $plan=[IO.File]::ReadAllText($planPath)|ConvertFrom-Json
    $planHash=(Get-FileHash -LiteralPath $planPath -Algorithm SHA256).Hash.ToLowerInvariant()
    $switchProof=[IO.File]::ReadAllText((Join-Path $x.work 'evidence-switching.json'))|ConvertFrom-Json
    $pointer=(Get-FileHash -LiteralPath (Join-Path $I.root 'control\update-trust.json') -Algorithm SHA256).Hash.ToLowerInvariant()
    if($plan.transaction -cne $Transaction -or $plan.manifest_sha256 -cne $x.pending.manifest_sha256 -or $switchProof.transaction -cne $Transaction -or $switchProof.native_plan_sha256 -cne $planHash -or $pointer -cne $x.pending.old_sha256){throw 'MariaDB swap authorization absent or pointer already committed.'}
    $events=@(Get-ChildItem -LiteralPath $x.work -File -Force|Where-Object{$_.Name -cmatch '^[0-9]{6}\.json$'}|Sort-Object Name)
    if(-not $events.Count){throw 'MariaDB runtime journal missing.'}
    $phase=([IO.File]::ReadAllText($events[-1].FullName)|ConvertFrom-Json).state
    if(($Direction -eq 'forward' -and $phase -ne 'switching') -or ($Direction -eq 'rollback' -and $phase -ne 'rollback_pending')){throw 'MariaDB runtime journal phase mismatch.'}
    $activeBin=Join-Path $I.root 'runtime\mariadb';$candidateBin=Join-Path $x.work 'native-candidates\mariadb';$retainedBin=Join-Path $x.work 'native-retained\mariadb'
    $activeData=Join-Path $I.root 'data\mariadb';$candidateData=Join-Path $x.work 'native-data\mariadb';$retainedData=Join-Path $x.work 'native-retained-data\mariadb'
    $newData=$plan.slots.data.new;$startFile=Join-Path $x.work 'native-db-starting.json'
    if(Test-Path -LiteralPath $startFile){
        if($Direction -cne 'rollback'){throw 'Candidate already started; do not repeat native forward swap.'}
        $start=[IO.File]::ReadAllText($startFile)|ConvertFrom-Json
        if($start.transaction -cne $Transaction -or $start.native_plan_sha256 -cne $planHash -or $start.data_marker_sha256 -cne $plan.data_marker_sha256){throw 'Candidate start authorization changed.'}
        $newData=Get-PosMariaPostStartCandidateHash $activeData $candidateData $retainedData $plan
    }
    # Validate both slot combinations before moving either path.
    foreach($slot in @(@($activeBin,$candidateBin,$retainedBin,$plan.slots.binary.old,$plan.slots.binary.new),@($activeData,$candidateData,$retainedData,$plan.slots.data.old,$newData))){
        $state=(Get-PosMariaSlot $slot[0] $slot[3] $slot[4])+'/'+(Get-PosMariaSlot $slot[1] $slot[3] $slot[4])+'/'+(Get-PosMariaSlot $slot[2] $slot[3] $slot[4])
        if($state -notin @('old/new/absent','absent/new/old','new/absent/old')){throw 'MariaDB binary/data placement ambiguous.'}
    }
    if($Direction -ceq 'forward'){
        Set-PosMariaSlot $activeBin $candidateBin $retainedBin $plan.slots.binary.old $plan.slots.binary.new forward
        Set-PosMariaSlot $activeData $candidateData $retainedData $plan.slots.data.old $newData forward
    }else{
        Set-PosMariaSlot $activeData $candidateData $retainedData $plan.slots.data.old $newData rollback
        Set-PosMariaSlot $activeBin $candidateBin $retainedBin $plan.slots.binary.old $plan.slots.binary.new rollback
    }
    $sid='NT SERVICE\'+$I.state.mariadb_service;$icacls=Join-Path $env:SystemRoot 'System32\icacls.exe'
    # The old datadir had service Modify rights. Re-inherit ACLs from its
    # administrator-only retained parent BEFORE any new engine can start.
    foreach($private in @($candidateBin,$candidateData,$retainedBin,$retainedData)){
        if(Test-Path -LiteralPath $private){
            [void](Invoke-PosNative -Exe $icacls -Arguments @($private,'/reset','/T') -TimeoutSeconds 1800)
            Assert-PosMariaAdminPath $private
        }
    }
    [void](Invoke-PosNative -Exe $icacls -Arguments @($activeBin,'/grant:r',("{0}:(OI)(CI)(RX)" -f $sid)))
    [void](Invoke-PosNative -Exe $icacls -Arguments @($activeData,'/grant:r',("{0}:(OI)(CI)(M)" -f $sid)))
}
function Confirm-PosMariaNativeCandidateStart([object]$I,[string]$Transaction){
    Assert-PosMariaOwnedStopped $I $Transaction
    $x=Get-PosMariaWork $I $Transaction;$planPath=Join-Path $x.work 'native-swap.json';$plan=[IO.File]::ReadAllText($planPath)|ConvertFrom-Json
    if((Get-PosMariaTreeDigest (Join-Path $I.root 'runtime\mariadb')).sha256 -cne $plan.slots.binary.new -or (Get-PosMariaTreeDigest (Join-Path $I.root 'data\mariadb')).sha256 -cne $plan.slots.data.new){throw 'Cannot authorize starting unexpected MariaDB directories.'}
    Write-PosMariaDurable (Join-Path $x.work 'native-db-starting.json') ([ordered]@{transaction=$Transaction;native_plan_sha256=(Get-FileHash -LiteralPath $planPath -Algorithm SHA256).Hash.ToLowerInvariant();data_marker_sha256=$plan.data_marker_sha256})
}

Export-ModuleMember -Function Get-PosMariaTreeDigest,New-PosMariaColdCandidate,Invoke-PosMariaIsolatedUpgrade,Initialize-PosMariaRuntimeBinaries,Initialize-PosMariaNativeSwapPlan,Invoke-PosMariaRuntimeSwap,Confirm-PosMariaNativeCandidateStart
