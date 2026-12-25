#Requires -Version 5.1
Set-StrictMode -Version Latest
$ErrorActionPreference='Stop'
Import-Module (Join-Path $PSScriptRoot 'PosNative.psm1')
Import-Module (Join-Path $PSScriptRoot 'PosMaintenanceNative.psm1')
Import-Module (Join-Path $PSScriptRoot 'PosVcRuntime.psm1')
Import-Module (Join-Path $PSScriptRoot 'PosMariaRuntimeNative.psm1')

# Private native primitive: never selects packages, writes the compatibility
# pointer, opens traffic or touches a database. The outer runtime journal owns
# those decisions. All paths are derived from the protected transaction.
function Assert-PosRuntimeRegular([string]$Path,[switch]$Directory) {
    $item=Get-Item -LiteralPath $Path -Force
    if(($item.Attributes -band [IO.FileAttributes]::ReparsePoint) -or ($item.PSIsContainer -ne [bool]$Directory)){throw 'Unsafe runtime filesystem entry.'}
    $item
}
function Get-PosRuntimeTree([string]$Root) {
    $base=(Assert-PosRuntimeRegular $Root -Directory).FullName.TrimEnd([char[]]@('\','/'))
    $stack=[Collections.Generic.Stack[string]]::new();$stack.Push($base)
    $entries=[Collections.Generic.Dictionary[string,object]]::new([StringComparer]::OrdinalIgnoreCase)
    $bytes=[long]0
    while($stack.Count){
        foreach($item in Get-ChildItem -LiteralPath ($stack.Pop()) -Force){
            if($item.Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'Runtime tree contains a link.'}
            $name=$item.FullName.Substring($base.Length+1).Replace('\','/')
            if($name -match '[<>:"|?*\x00-\x1f]' -or @($name.Split('/')|Where-Object{$_ -in @('','.','..') -or $_ -match '[. ]$'}).Count -or $entries.ContainsKey($name)){throw 'Unsafe runtime tree name.'}
            if($item.PSIsContainer){$entries.Add($name,[ordered]@{path=$name;kind='directory'});$stack.Push($item.FullName)}
            else{$bytes+=[long]$item.Length;if($bytes -gt 4GB){throw 'Runtime tree size limit.'};$entries.Add($name,[ordered]@{path=$name;kind='file';bytes=[long]$item.Length;sha256=(Get-FileHash -LiteralPath $item.FullName -Algorithm SHA256).Hash.ToLowerInvariant()})}
            if($entries.Count -gt 50000){throw 'Runtime tree entry limit.'}
        }
    }
    $names=[string[]]@($entries.Keys);[Array]::Sort($names,[StringComparer]::Ordinal)
    foreach($name in $names){$entries[$name]}
}
function Get-PosRuntimeTreeDigest([string]$Root){
    $rows=@(Get-PosRuntimeTree $Root)
    $raw=ConvertTo-Json -InputObject $rows -Compress -Depth 5
    $sha=[Security.Cryptography.SHA256]::Create()
    try{([BitConverter]::ToString($sha.ComputeHash([Text.Encoding]::UTF8.GetBytes($raw)))).Replace('-','').ToLowerInvariant()}finally{$sha.Dispose()}
}
function Copy-PosRuntimeTree([string]$Source,[string]$Destination){
    $rows=@(Get-PosRuntimeTree $Source)
    if(Test-Path -LiteralPath $Destination){throw 'Runtime candidate destination already exists.'}
    [void][IO.Directory]::CreateDirectory($Destination)
    foreach($row in $rows){
        $target=Join-Path $Destination $row.path
        if($row.kind -eq 'directory'){[void][IO.Directory]::CreateDirectory($target);continue}
        [void][IO.Directory]::CreateDirectory((Split-Path -Parent $target))
        $sourceFile=Join-Path $Source $row.path
        [void](Assert-PosRuntimeRegular $sourceFile)
        [IO.File]::Copy($sourceFile,$target,$false)
        if((Get-FileHash -LiteralPath $target -Algorithm SHA256).Hash -ine $row.sha256){throw 'Runtime copy changed.'}
    }
    if((Get-PosRuntimeTreeDigest $Source) -cne (Get-PosRuntimeTreeDigest $Destination)){throw 'Runtime tree copy differs.'}
}
function Get-PosRuntimeSlot([string]$Path,[string]$OldHash,[string]$NewHash){
    if(-not(Test-Path -LiteralPath $Path)){return 'absent'}
    $digest=Get-PosRuntimeTreeDigest $Path
    if($digest -ceq $OldHash){return 'old'}
    if($digest -ceq $NewHash){return 'new'}
    throw 'Unknown runtime directory contents; maintenance must remain closed.'
}
function Set-PosRuntimeSlot([string]$Active,[string]$Candidate,[string]$Retained,[string]$OldHash,[string]$NewHash,[ValidateSet('forward','rollback')][string]$Direction){
    if($OldHash -cnotmatch '^[a-f0-9]{64}$' -or $NewHash -cnotmatch '^[a-f0-9]{64}$' -or $OldHash -ceq $NewHash){throw 'Invalid runtime swap digests.'}
    $current=Get-PosRuntimeSlot $Active $OldHash $NewHash
    $next=Get-PosRuntimeSlot $Candidate $OldHash $NewHash
    $old=Get-PosRuntimeSlot $Retained $OldHash $NewHash
    $state="$current/$next/$old"
    if($state -notin @('old/new/absent','absent/new/old','new/absent/old')){throw 'Inconsistent runtime swap; no directory was moved.'}
    # Both renames are on the same volume. Each possible interrupted
    # combination is identified by actual tree digests before a further move.
    if($Direction -eq 'forward'){
        if($state -eq 'old/new/absent'){[IO.Directory]::Move($Active,$Retained);$state='absent/new/old'}
        if($state -eq 'absent/new/old'){[IO.Directory]::Move($Candidate,$Active)}
        if((Get-PosRuntimeSlot $Active $OldHash $NewHash) -ne 'new' -or (Get-PosRuntimeSlot $Retained $OldHash $NewHash) -ne 'old' -or (Test-Path -LiteralPath $Candidate)){throw 'Runtime forward rename proof failed.'}
    }else{
        if($state -eq 'new/absent/old'){[IO.Directory]::Move($Active,$Candidate);$state='absent/new/old'}
        if($state -eq 'absent/new/old'){[IO.Directory]::Move($Retained,$Active)}
        if((Get-PosRuntimeSlot $Active $OldHash $NewHash) -ne 'old' -or (Get-PosRuntimeSlot $Candidate $OldHash $NewHash) -ne 'new' -or (Test-Path -LiteralPath $Retained)){throw 'Runtime rollback rename proof failed.'}
    }
}
function Assert-PosRuntimeAdminPath([string]$Path){
    [void](Assert-PosRuntimeRegular $Path -Directory)
    foreach($rule in (Get-Acl -LiteralPath $Path).GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier])){
        if($rule.AccessControlType -eq 'Allow' -and $rule.IdentityReference.Value -notin @('S-1-5-18','S-1-5-32-544')){throw 'Runtime transaction storage is not administrator-only.'}
    }
}
function Get-PosWebRuntimePaths([string]$Root,[string]$Transaction){
    if($Transaction -cnotmatch '^[a-f0-9]{32}$'){throw 'Invalid runtime transaction ID.'}
    $root=(Assert-PosRuntimeRegular $Root -Directory).FullName
    $control=Join-Path $root 'control';Assert-PosRuntimeAdminPath $control
    $work=Join-Path $control ('runtime-work-'+$Transaction);Assert-PosRuntimeAdminPath $work
    $marker=Join-Path $control 'runtime-pending.json';[void](Assert-PosRuntimeRegular $marker)
    $p=[IO.File]::ReadAllText($marker)|ConvertFrom-Json
    if($p.transaction -cne $Transaction -or $p.candidate_id -cnotmatch '^[0-9]+\.[0-9]+\.[0-9]+-[a-f0-9]{40}$' -or $p.manifest_sha256 -cnotmatch '^[a-f0-9]{64}$'){throw 'Runtime transaction identity mismatch.'}
    $selected=@($p.components.PSObject.Properties.Name|Sort-Object)
    if(-not $selected.Count -or @($selected|Where-Object{$_ -cnotin @('apache','php')}).Count){throw 'Only Apache/PHP component transactions are supported by this adapter.'}
    $stage=Join-Path $control ('runtime-candidates\'+$p.candidate_id)
    $runtime=Join-Path $root 'runtime';[void](Assert-PosRuntimeRegular $runtime -Directory)
    [pscustomobject]@{root=$root;work=$work;pending=$p;stage=$stage;runtime=$runtime;selected=$selected}
}
function Initialize-PosWebRuntimeSwap([string]$Root,[string]$Transaction){
    $x=Get-PosWebRuntimePaths $Root $Transaction
    Assert-PosRuntimeAdminPath $x.stage
    $manifest=Join-Path $x.stage '.runtime-manifest.json';[void](Assert-PosRuntimeRegular $manifest)
    if((Get-FileHash -LiteralPath $manifest -Algorithm SHA256).Hash -ine $x.pending.manifest_sha256){throw 'Runtime stage manifest hash differs.'}
    $m=[IO.File]::ReadAllText($manifest)|ConvertFrom-Json
    $copies=Join-Path $x.work 'native-candidates';$retained=Join-Path $x.work 'native-retained'
    if((Test-Path -LiteralPath $copies) -or (Test-Path -LiteralPath $retained)){throw 'Native staging already exists; recover before retry.'}
    [void][IO.Directory]::CreateDirectory($copies);[void][IO.Directory]::CreateDirectory($retained)
    $slots=[ordered]@{}
    foreach($component in $x.selected){
        $source=Join-Path $x.stage $component;$target=Join-Path $copies $component
        $actual=@(Get-PosRuntimeTree $source|Where-Object{$_.kind -eq 'file'})
        $expected=@($m.files|Where-Object{$_.path.StartsWith($component+'/',[StringComparison]::Ordinal)})
        if($actual.Count -ne $expected.Count -or -not $actual.Count){throw 'Runtime staging inventory count differs.'}
        $lookup=[Collections.Generic.Dictionary[string,object]]::new([StringComparer]::Ordinal)
        foreach($row in $expected){$lookup.Add($row.path.Substring($component.Length+1),$row)}
        foreach($row in $actual){if(-not $lookup.ContainsKey($row.path) -or $lookup[$row.path].sha256 -cne $row.sha256 -or [long]$lookup[$row.path].bytes -ne $row.bytes){throw 'Runtime staging payload differs.'}}
        Copy-PosRuntimeTree $source $target
        # Apache's vendor template must never become a fallback listener.
        # Keep the same managed include as the original installer.
        if($component -eq 'apache'){
            $managed=(Join-Path $x.root 'config\apache\httpd.conf').Replace('\','/')
            [IO.File]::WriteAllText((Join-Path $target 'conf\httpd.conf'),("Include `"$managed`"`r`n"),[Text.UTF8Encoding]::new($false))
        }
        $slots[$component]=[ordered]@{old=(Get-PosRuntimeTreeDigest (Join-Path $x.runtime $component));new=(Get-PosRuntimeTreeDigest $target)}
        if($slots[$component].old -ceq $slots[$component].new){throw 'Candidate is identical to installed tree.'}
    }
    # Recovery PHP is a protected copy of the old working runtime, independent
    # of the live path, with no service permissions or new runtime dependencies.
    $recovery=Join-Path $x.work 'recovery-php';Copy-PosRuntimeTree (Join-Path $x.runtime 'php') $recovery
    $plan=[ordered]@{transaction=$Transaction;manifest_sha256=$x.pending.manifest_sha256;recovery_php_sha256=(Get-PosRuntimeTreeDigest $recovery);slots=$slots}
    $raw=ConvertTo-Json -InputObject $plan -Depth 5 -Compress
    $file=[IO.File]::Open((Join-Path $x.work 'native-swap.json'),[IO.FileMode]::CreateNew,[IO.FileAccess]::Write,[IO.FileShare]::None)
    try{$data=[Text.Encoding]::UTF8.GetBytes($raw);$file.Write($data,0,$data.Length);$file.Flush($true)}finally{$file.Dispose()}
    $plan
}
function Get-PosWebRuntimeRecoveryPhp([string]$Root,[string]$Transaction){
    $x=Get-PosWebRuntimePaths $Root $Transaction
    $plan=[IO.File]::ReadAllText((Join-Path $x.work 'native-swap.json'))|ConvertFrom-Json
    $path=Join-Path $x.work 'recovery-php';Assert-PosRuntimeAdminPath $path
    if($plan.transaction -cne $Transaction -or $plan.manifest_sha256 -cne $x.pending.manifest_sha256 -or (Get-PosRuntimeTreeDigest $path) -cne $plan.recovery_php_sha256){throw 'Retained recovery PHP changed.'}
    Join-Path $path 'php.exe'
}
# Windows' native -Filter '?' can match zero characters (e.g. next.json).
# Only the six-digit durable journal files are phase records.
function Get-PosRuntimeJournalEvents([string]$Directory){
    $events=@(Get-ChildItem -LiteralPath $Directory -File -Force|Where-Object{$_.Name -cmatch '^[0-9]{6}\.json$'}|Sort-Object Name)
    if(-not $events.Count -or $events.Count -gt 32){throw 'Missing or oversized runtime journal.'}
    for($n=0;$n -lt $events.Count;$n++){
        if($events[$n].Name -cne ('{0:D6}.json' -f ($n+1))){throw 'Runtime journal gap.'}
        [void](Assert-PosRuntimeRegular $events[$n].FullName)
    }
    $events
}
function Invoke-PosWebRuntimeSwap([string]$Root,[string]$Transaction,[ValidateSet('forward','rollback')][string]$Direction){
    $x=Get-PosWebRuntimePaths $Root $Transaction
    $planPath=Join-Path $x.work 'native-swap.json';[void](Assert-PosRuntimeRegular $planPath)
    $plan=[IO.File]::ReadAllText($planPath)|ConvertFrom-Json
    if($plan.transaction -cne $Transaction -or $plan.manifest_sha256 -cne $x.pending.manifest_sha256 -or (@($plan.slots.PSObject.Properties.Name|Sort-Object) -join ',') -cne ($x.selected -join ',')){throw 'Runtime native plan mismatch.'}
    $gate=[IO.File]::ReadAllText((Join-Path $x.root 'config\apache\update-block.flag'))|ConvertFrom-Json
    if($gate.transaction -cne $Transaction){throw 'Runtime maintenance barrier not owned.'}
    $state=[IO.File]::ReadAllText((Join-Path $x.root 'control\installed.json'))|ConvertFrom-Json
    $name=[string]$state.apache_service
    if($name -cnotmatch '^[A-Za-z][A-Za-z0-9_-]{0,24}-Apache$'){throw 'Invalid owned Apache service.'}
    $service=Get-CimInstance Win32_Service -Filter "Name='$name'"
    $httpd=Join-Path $x.runtime 'apache\bin\httpd.exe'
    if(-not $service -or $service.PathName -notlike "*$httpd*" -or $service.StartName -ine "NT SERVICE\$name" -or $service.State -ne 'Stopped' -or $service.StartMode -ne 'Manual'){throw 'Owned Apache must be stopped and manual before runtime swap.'}
    $pointer=(Get-FileHash -LiteralPath (Join-Path $x.root 'control\update-trust.json') -Algorithm SHA256).Hash.ToLowerInvariant()
    if($pointer -cne $x.pending.old_sha256){throw 'Runtime pointer no longer precommit; recover forward without swapping.'}
    $events=@(Get-PosRuntimeJournalEvents $x.work)
    if(-not $events.Count){throw 'Missing runtime journal.'}
    $last=[IO.File]::ReadAllText($events[-1].FullName)|ConvertFrom-Json
    if($last.transaction -cne $Transaction -or ($Direction -eq 'forward' -and $last.state -ne 'switching') -or ($Direction -eq 'rollback' -and $last.state -ne 'rollback_pending')){throw 'Runtime journal does not authorize this direction.'}
    $switchProof=Join-Path $x.work 'evidence-switching.json'
    if(Test-Path -LiteralPath $switchProof){
        [void](Assert-PosRuntimeRegular $switchProof)
        $proof=[IO.File]::ReadAllText($switchProof)|ConvertFrom-Json
        if($proof.transaction -cne $Transaction -or $proof.native_plan_sha256 -cne (Get-FileHash -LiteralPath $planPath -Algorithm SHA256).Hash.ToLowerInvariant()){throw 'Runtime native plan differs from durable switching evidence.'}
    }else{throw 'Native directory movement requires durable switching evidence.'}
    # All immutable staging and current/retained trees are checked before any
    # move. The service ACL is copied only onto the selected candidate.
    $components=@($x.selected);if($Direction -eq 'rollback'){[Array]::Reverse($components)}
    foreach($component in $components){
        $slot=$plan.slots.$component;$active=Join-Path $x.runtime $component;$candidate=Join-Path $x.work ('native-candidates\'+$component);$old=Join-Path $x.work ('native-retained\'+$component)
        $a=Get-PosRuntimeSlot $active $slot.old $slot.new;$b=Get-PosRuntimeSlot $candidate $slot.old $slot.new;$c=Get-PosRuntimeSlot $old $slot.old $slot.new
        if("$a/$b/$c" -notin @('old/new/absent','absent/new/old','new/absent/old')){throw 'Unrecognized component state; no further native changes.'}
    }
    foreach($component in $components){
        $slot=$plan.slots.$component;$active=Join-Path $x.runtime $component;$candidate=Join-Path $x.work ('native-candidates\'+$component);$old=Join-Path $x.work ('native-retained\'+$component)
        Set-PosRuntimeSlot $active $candidate $old $slot.old $slot.new $Direction
        [void](Invoke-PosNative -Exe (Join-Path $env:SystemRoot 'System32\icacls.exe') -Arguments @($active,'/grant:r',(("NT SERVICE\{0}:(OI)(CI)(RX)") -f $name)))
    }
}
# Read PE machine directly before executing a candidate. No executable is
# fetched here, and the probe is limited to the already reviewed local tree.
function Assert-PosRuntimePe64([string]$File){
    [void](Assert-PosRuntimeRegular $File)
    $stream=[IO.File]::OpenRead($File);$reader=[IO.BinaryReader]::new($stream)
    try{
        if($stream.Length -lt 128 -or $reader.ReadUInt16() -ne 0x5a4d){throw 'Runtime executable is not a PE image.'}
        $stream.Position=60;$offset=$reader.ReadUInt32()
        if($offset -lt 64 -or $offset -gt $stream.Length-26){throw 'Invalid PE header offset.'}
        $stream.Position=$offset
        if($reader.ReadUInt32() -ne 0x4550 -or $reader.ReadUInt16() -ne 0x8664){throw 'Runtime image is not Windows x64.'}
        $stream.Position=$offset+24
        if($reader.ReadUInt16() -ne 0x20b){throw 'Runtime image is not PE32+.'}
    }finally{$reader.Dispose();$stream.Dispose()}
}
function Invoke-PosWebBinaryProbe([string]$Apache,[string]$Php,[string]$Scratch,[string]$ApacheVersion,[string]$PhpVersion){
    # This is an isolated binary/module smoke only, not an application or DB
    # acceptance proof. It has no app, runtime credentials, database or LAN.
    if($ApacheVersion -cnotmatch '^2\.4\.\d+$' -or $PhpVersion -cnotmatch '^8\.4\.\d+$'){throw 'Unexpected web runtime version.'}
    $apachePath=(Assert-PosRuntimeRegular $Apache -Directory).FullName
    $phpPath=(Assert-PosRuntimeRegular $Php -Directory).FullName
    foreach($file in @((Join-Path $apachePath 'bin\httpd.exe'),(Join-Path $phpPath 'php.exe'),(Join-Path $phpPath 'php8ts.dll'),(Join-Path $phpPath 'php8apache2_4.dll'))){Assert-PosRuntimePe64 $file}
    if(Test-Path -LiteralPath $Scratch){throw 'Web probe scratch must be new.'}
    [void][IO.Directory]::CreateDirectory($Scratch)
    $scratchPath=(Assert-PosRuntimeRegular $Scratch -Directory).FullName
    foreach($p in @($apachePath,$phpPath,$scratchPath)){if($p -match '[\r\n"]'){throw 'Unsafe native probe configuration path.'}}
    $a=$apachePath.Replace('\','/');$p=$phpPath.Replace('\','/');$w=$scratchPath.Replace('\','/')
    $extensions=@('mysqli','mbstring','intl','gd','zip','openssl','sodium','curl','fileinfo','pdo_mysql')
    $requiredExtensions=$extensions+@('bcmath')
    foreach($ext in $extensions){Assert-PosRuntimePe64 (Join-Path $phpPath ('ext\php_'+$ext+'.dll'))}
    $ini="extension_dir=`"$p/ext`"`r`nallow_url_fopen=0`r`nallow_url_include=0`r`ndisplay_errors=0`r`nlog_errors=1`r`n"
    foreach($ext in $extensions){$ini+="extension=php_$ext.dll`r`n"}
    [IO.File]::WriteAllText((Join-Path $scratchPath 'php.ini'),$ini,[Text.UTF8Encoding]::new($false))
    $nonce=[guid]::NewGuid().ToString('N')
    $probe='<?php header("Content-Type: application/json"); echo json_encode(["nonce"=>"'+$nonce+'","version"=>PHP_VERSION,"sapi"=>PHP_SAPI,"x64"=>PHP_INT_SIZE===8,"zts"=>(bool)PHP_ZTS,"extensions"=>get_loaded_extensions()]);'
    [IO.File]::WriteAllText((Join-Path $scratchPath 'probe.php'),$probe,[Text.UTF8Encoding]::new($false))
    $listener=[Net.Sockets.TcpListener]::new([Net.IPAddress]::Loopback,0)
    $listener.Start();$port=([Net.IPEndPoint]$listener.LocalEndpoint).Port;$listener.Stop()
    $config=@"
ServerRoot "$a"
Listen 127.0.0.1:$port
ServerName 127.0.0.1:$port
LoadModule authz_core_module modules/mod_authz_core.so
LoadModule authz_host_module modules/mod_authz_host.so
LoadModule mime_module modules/mod_mime.so
LoadFile "$p/php8ts.dll"
LoadModule php_module "$p/php8apache2_4.dll"
PHPIniDir "$w"
TypesConfig "$a/conf/mime.types"
ErrorLog "$w/probe-error.log"
PidFile "$w/probe.pid"
DocumentRoot "$w"
<Directory />
    AllowOverride None
    Require all denied
</Directory>
<Directory "$w">
    Options -Indexes
    AllowOverride None
    Require local
    <Files "probe.php">
        SetHandler application/x-httpd-php
    </Files>
    <FilesMatch "^(?!probe[.]php$).*">
        Require all denied
    </FilesMatch>
</Directory>
"@
    $conf=Join-Path $scratchPath 'probe.conf';[IO.File]::WriteAllText($conf,$config,[Text.UTF8Encoding]::new($false))
    $httpd=Join-Path $apachePath 'bin\httpd.exe';$phpExe=Join-Path $phpPath 'php.exe'
    $oldPath=$env:PATH;$oldPhprc=$env:PHPRC;$oldScan=$env:PHP_INI_SCAN_DIR;$process=$null
    try{
        $env:PATH=$phpPath+';'+(Join-Path $apachePath 'bin')+';'+$env:SystemRoot+'\System32;'+$env:SystemRoot
        $env:PHPRC=$scratchPath;$env:PHP_INI_SCAN_DIR=''
        $av=(Invoke-PosNative -Exe $httpd -Arguments @('-v')).Output
        if([regex]::Match($av,'Apache/(\d+\.\d+\.\d+)').Groups[1].Value -cne $ApacheVersion){throw 'Apache candidate binary version differs.'}
        $cli=(Invoke-PosNative -Exe $phpExe -Arguments @('-c',(Join-Path $scratchPath 'php.ini'),(Join-Path $scratchPath 'probe.php'))).Output|ConvertFrom-Json
        $missing=@($requiredExtensions|Where-Object{$_ -notin $cli.extensions})
        if($cli.version -cne $PhpVersion -or $cli.sapi -cne 'cli' -or -not $cli.x64 -or -not $cli.zts -or $missing.Count){throw ('PHP CLI candidate mismatch: version={0}, sapi={1}, x64={2}, thread_safe={3}, missing={4}' -f $cli.version,$cli.sapi,$cli.x64,$cli.zts,($missing -join ','))}
        [void](Invoke-PosNative -Exe $httpd -Arguments @('-f',$conf,'-t') -WorkingDirectory $scratchPath)
        $start=[Diagnostics.ProcessStartInfo]::new()
        $start.FileName=$httpd;$start.Arguments=(@('-X','-f',$conf)|ForEach-Object{ConvertTo-PosNativeArgument $_}) -join ' '
        $start.UseShellExecute=$false;$start.CreateNoWindow=$true;$start.WorkingDirectory=$scratchPath
        $process=[Diagnostics.Process]::Start($start)
        $response=$null
        for($i=0;$i -lt 50;$i++){
            if($process.HasExited){throw 'Isolated Apache candidate exited.'}
            try{
                $request=[Net.HttpWebRequest]::Create("http://127.0.0.1:$port/probe.php");$request.Proxy=$null;$request.Timeout=1000;$request.ReadWriteTimeout=1000;$request.AllowAutoRedirect=$false
                $r=$request.GetResponse()
                try{$reader=[IO.StreamReader]::new($r.GetResponseStream());try{$response=$reader.ReadToEnd()|ConvertFrom-Json}finally{$reader.Dispose()}}finally{$r.Dispose()}
                break
            }catch{Start-Sleep -Milliseconds 200}
        }
        if(-not $response){throw 'Isolated Apache/PHP HTTP module returned no JSON.'}
        $missing=@($requiredExtensions|Where-Object{$_ -notin $response.extensions})
        if($response.nonce -cne $nonce -or $response.version -cne $PhpVersion -or $response.sapi -cne 'apache2handler' -or -not $response.x64 -or -not $response.zts -or $missing.Count){throw ('PHP HTTP candidate mismatch: version={0}, sapi={1}, x64={2}, thread_safe={3}, missing={4}' -f $response.version,$response.sapi,$response.x64,$response.zts,($missing -join ','))}
        $bound=@(Get-NetTCPConnection -State Listen -LocalPort $port)
        if($bound.Count -ne 1 -or $bound[0].LocalAddress -cne '127.0.0.1' -or $bound[0].OwningProcess -ne $process.Id){throw 'Isolated web probe listener ownership differs.'}
        return [pscustomobject]@{apache=$ApacheVersion;php=$PhpVersion;x64=$true;thread_safe=$true;extensions=$requiredExtensions;loopback_http=$true;database_tested=$false}
    }finally{
        if($process){try{if(-not $process.HasExited){$process.Kill();[void]$process.WaitForExit(10000)}}finally{$process.Dispose()}}
        $env:PATH=$oldPath;$env:PHPRC=$oldPhprc;$env:PHP_INI_SCAN_DIR=$oldScan
    }
}
function Test-PosWebRuntimeSmoke([string]$Root,[string]$Transaction){
    $x=Get-PosWebRuntimePaths $Root $Transaction
    $plan=[IO.File]::ReadAllText((Join-Path $x.work 'native-swap.json'))|ConvertFrom-Json
    if($plan.transaction -cne $Transaction -or $plan.manifest_sha256 -cne $x.pending.manifest_sha256){throw 'Native smoke plan mismatch.'}
    $paths=@{}
    foreach($component in @('apache','php')){
        if($component -in $x.selected){
            $paths[$component]=Join-Path $x.work ('native-candidates\'+$component)
            if((Get-PosRuntimeTreeDigest $paths[$component]) -cne $plan.slots.$component.new){throw 'Candidate tree changed before probe.'}
        }else{$paths[$component]=Join-Path $x.runtime $component}
    }
    Invoke-PosWebBinaryProbe $paths.apache $paths.php (Join-Path $x.work ('web-smoke-'+[guid]::NewGuid().ToString('N'))) $x.pending.target_versions.apache $x.pending.target_versions.php
}
# Canonical business-table fingerprint: session rows are deliberately transient.
# The DB engine remains unchanged for this web-runtime transaction. The
# independently verified encrypted backup is the actual recovery material.
function Get-PosRuntimeFinancialFingerprint([object]$I,[string]$Database) {
    if($Database -cnotmatch '^pos_[a-z0-9_]{1,55}$'){throw 'Invalid financial fingerprint schema.'}
    $raw=Invoke-PosSql $I 'SHOW FULL TABLES WHERE Table_type="BASE TABLE";' '' $Database
    $names=[Collections.Generic.List[string]]::new()
    foreach($line in ($raw -split "`r?`n")){
        if(-not $line){continue};$name=($line -split "`t")[0]
        if($name -cnotmatch '^ospos_[A-Za-z0-9_]+$'){throw 'Unexpected POS table name in reconciliation.'}
        if($name -cne 'ospos_sessions'){$names.Add($name)}
    }
    if($names.Count -lt 20 -or $names.Count -gt 1000){throw 'Incomplete POS table inventory.'}
    $sorted=$names.ToArray();[Array]::Sort($sorted,[StringComparer]::Ordinal)
    $sql='CHECKSUM TABLE '+(($sorted|ForEach-Object{'`'+$_+'`'}) -join ',')+' EXTENDED;'
    $checks=Invoke-PosSql $I $sql '' $Database 600
    $map=[Collections.Generic.Dictionary[string,string]]::new([StringComparer]::Ordinal)
    foreach($line in ($checks -split "`r?`n")){
        if(-not $line){continue}
        $fields=$line -split "`t"
        if($fields.Count -ne 2 -or -not $fields[0].StartsWith($Database+'.',[StringComparison]::Ordinal) -or $fields[1] -cnotmatch '^\d+$'){throw 'Unable to verify protected table checksum.'}
        $key=$fields[0].Substring($Database.Length+1);$map.Add($key,$fields[1])
    }
    if($map.Count -ne $sorted.Count){throw 'Protected table reconciliation incomplete.'}
    $rows=@(foreach($name in $sorted){if(-not $map.ContainsKey($name)){throw 'Missing protected table checksum.'};[ordered]@{table=$name;checksum=$map[$name]}})
    # Fingerprint trigger definitions, timing and SQL mode too. Do not include
    # the clone's deliberately rebound definer when comparing identical schemas.
    $triggerSql="SELECT TRIGGER_NAME,EVENT_OBJECT_TABLE,ACTION_TIMING,EVENT_MANIPULATION,SHA2(CONCAT_WS(CHAR(31),ACTION_STATEMENT,SQL_MODE,CHARACTER_SET_CLIENT,COLLATION_CONNECTION,DATABASE_COLLATION),256) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='$Database' ORDER BY BINARY TRIGGER_NAME;"
    $triggers=Invoke-PosSql $I $triggerSql '' $Database
    $triggerRows=@(foreach($line in ($triggers -split "`r?`n")){if($line){$parts=$line -split "`t";if($parts.Count -ne 5 -or $parts[4] -cnotmatch '^[a-fA-F0-9]{64}$'){throw 'Invalid trigger reconciliation.'};$line}})
    $raw=ConvertTo-Json -InputObject ([ordered]@{tables=$rows;triggers=$triggerRows}) -Depth 5 -Compress
    $sha=[Security.Cryptography.SHA256]::Create()
    try{$digest=([BitConverter]::ToString($sha.ComputeHash([Text.Encoding]::UTF8.GetBytes($raw)))).Replace('-','').ToLowerInvariant()}finally{$sha.Dispose()}
    [pscustomobject]@{sha256=$digest;tables=$rows.Count;triggers=$triggerRows.Count}
}
function Copy-PosRuntimeProbeApplication([string]$Release,[string]$Destination){
    [void](Assert-PosRuntimeRegular $Release -Directory)
    if(Test-Path -LiteralPath $Destination){throw 'Probe application directory already exists.'}
    [void][IO.Directory]::CreateDirectory($Destination)
    foreach($name in @('app','vendor')){
        Copy-PosRuntimeTree (Join-Path $Release $name) (Join-Path $Destination $name)
    }
    $public=Join-Path $Release 'public';[void](Assert-PosRuntimeRegular $public -Directory)
    $publicCopy=Join-Path $Destination 'public';[void][IO.Directory]::CreateDirectory($publicCopy)
    foreach($item in Get-ChildItem -LiteralPath $public -Force){
        # The one known uploads junction is never followed, even if it points
        # to a real media directory. All other links are denied.
        if($item.Name -ceq 'uploads'){continue}
        $target=Join-Path $publicCopy $item.Name
        if($item.PSIsContainer){Copy-PosRuntimeTree $item.FullName $target}
        else{[void](Assert-PosRuntimeRegular $item.FullName);[IO.File]::Copy($item.FullName,$target,$false);if((Get-FileHash -LiteralPath $item.FullName).Hash -cne (Get-FileHash -LiteralPath $target).Hash){throw 'Probe public file copy differs.'}}
    }
    foreach($relative in @('public\uploads','public\uploads\item_pics','writable\cache','writable\logs','writable\session','writable\debugbar','writable\uploads','writable\backup','writable\temp')){
        [void][IO.Directory]::CreateDirectory((Join-Path $Destination $relative))
    }
    # No .env, original writable tree, media, root-admin client options or
    # backup material may be copied into the application probe.
}
function Get-PosRuntimeDirectoryBytes([string]$Directory,[switch]$SkipPublicUploads){
    $root=(Assert-PosRuntimeRegular $Directory -Directory).FullName
    $stack=[Collections.Generic.Stack[string]]::new();$stack.Push($root)
    $total=[long]0;$count=[long]0
    while($stack.Count){
        $path=$stack.Pop()
        foreach($item in Get-ChildItem -LiteralPath $path -Force){
            if($SkipPublicUploads -and $path -ceq $root -and $item.Name -ceq 'uploads'){continue}
            if($item.Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'Unexpected link in runtime space inventory.'}
            if($item.PSIsContainer){$stack.Push($item.FullName)}else{$total+=[long]$item.Length}
            $count++;if($count -gt 2000000 -or $total -lt 0){throw 'Runtime capacity inventory limit exceeded.'}
        }
    }
    $total
}
function Get-PosRuntimeSpaceBudget([long]$Free,[long]$Expanded,[long]$Download,[long]$App,[long]$RecoveryPhp,[long]$Database,[long]$Media,[long]$EngineData=0){
    if(@($Free,$Expanded,$Download,$App,$RecoveryPhp,$Database,$Media,$EngineData|Where-Object{$_ -lt 0}).Count){throw 'Invalid runtime capacity input.'}
    $work=2*[decimal]$Expanded+$RecoveryPhp+$App+6*[decimal]$Database+3*[decimal]$Media+2*[decimal]$EngineData+512MB
    $total=[Math]::Max([decimal](2GB),$work)+[decimal]$Download
    if($total -gt [long]::MaxValue){throw 'Runtime capacity estimate overflow.'}
    $need=[long]$total
    [pscustomobject]@{download_bytes=$Download;required_bytes=$need;available_bytes=$Free;shortfall_bytes=[long][Math]::Max([long]0,($need-$Free));sufficient=$Free -ge $need}
}
# Application updates need room even when the compressed archive fits:
# signed candidate + verification/staging, SQL snapshot and isolated DB,
# copied media and a reserve for the active store. All sizes are measured
# locally and metadata is authenticated before they are used.
function Get-PosApplicationSpaceBudget([long]$Free,[long]$Expanded,[long]$Download,[long]$Copy,[long]$Database,[long]$Media){
    if($Free -lt 0 -or $Expanded -lt 1 -or $Expanded -gt 1GB -or $Download -lt 0 -or $Download -gt 1GB -or $Copy -lt 0 -or $Copy -gt 1GB -or $Database -lt 0 -or $Media -lt 0){throw 'Invalid application capacity input.'}
    $required=2GB+2*[decimal]$Expanded+6*[decimal]$Database+3*[decimal]$Media+512MB+[decimal]$Download+[decimal]$Copy
    if($required -gt [long]::MaxValue){throw 'Application capacity estimate overflow.'}
    $need=[long]$required
    [pscustomobject]@{download_bytes=$Download;delivery_copy_bytes=$Copy;required_bytes=$need;available_bytes=$Free;shortfall_bytes=[long][Math]::Max([long]0,($need-$Free));sufficient=$Free -ge $need}
}
function Get-PosApplicationNativeOffer([object]$I,[string]$Manager,[string]$Catalog,[string]$Package,[string]$Manifest,[long]$RemainingDownload=0,[long]$DeliveryCopy=0){
    foreach($p in @($Catalog,$Package,$Manifest)){[void](Assert-PosRuntimeRegular $p)}
    if((Get-Item -LiteralPath $Catalog).Length -gt 1MB -or (Get-Item -LiteralPath $Package).Length -gt 1MB -or (Get-Item -LiteralPath $Manifest).Length -gt 16MB){throw 'Signed application metadata too large.'}
    Assert-PosRuntimeOwnedServices $I -Running
    $descriptor=Join-Path $I.root 'control\update-trust.json';[void](Assert-PosRuntimeRegular $descriptor)
    $d=[IO.File]::ReadAllText($descriptor)|ConvertFrom-Json
    $versions=Get-PosWebRuntimeVersions $I
    foreach($kind in @('apache','php','mariadb','vc')){
        if(-not $d.runtime_versions.PSObject.Properties[$kind] -or $versions[$kind] -cne $d.runtime_versions.$kind){throw ('Measured native runtime differs from trusted descriptor for '+$kind+'. Resolve runtime servicing first.')}
    }
    $tool=Join-Path $Manager 'pos-application-plan.php';[void](Assert-PosRuntimeRegular $tool)
    $db=[string]$I.state.database
    if($db -cnotmatch '^pos_[a-z0-9_]{1,55}$'){throw 'Invalid POS database identity.'}
    $ledger=Invoke-PosSql $I 'SELECT version FROM ospos_migrations ORDER BY version;' '' $db 120
    $schema=(Invoke-PosNative -Exe $I.php -Arguments @('-c',$I.php_ini,$tool,'schema') -InputText ($ledger+"`n") -TimeoutSeconds 120).Output|ConvertFrom-Json
    $offer=(Invoke-PosNative -Exe $I.php -Arguments @('-c',$I.php_ini,$tool,'preview-manifest',$I.root,$Catalog,$Package,$Manifest,[string]$schema.schema_version) -TimeoutSeconds 120).Output|ConvertFrom-Json
    $raw=Invoke-PosSql $I "SELECT COALESCE(SUM(DATA_LENGTH+INDEX_LENGTH),0) FROM information_schema.TABLES WHERE TABLE_SCHEMA='$db';"
    [long]$dbBytes=0;if(-not [long]::TryParse($raw,[ref]$dbBytes) -or $dbBytes -lt 0){throw 'Cannot estimate POS database size.'}
    $physical=Get-PosRuntimeDirectoryBytes (Join-Path $I.root ('data\mariadb\'+$db))
    $dbBytes=[Math]::Max([long]$physical,$dbBytes)
    $media=Get-PosRuntimeDirectoryBytes (Join-Path $I.root 'media')
    $drive=[IO.DriveInfo]::new([IO.Path]::GetPathRoot($I.root))
    $space=Get-PosApplicationSpaceBudget ([long]$drive.AvailableFreeSpace) ([long]$offer.expanded_bytes) $RemainingDownload $DeliveryCopy $dbBytes $media
    $space|Add-Member -NotePropertyName drive -NotePropertyValue $drive.Name
    $offer|Add-Member -Force -NotePropertyName space -NotePropertyValue $space
    $offer
}
function Get-PosRuntimeFreeSpaceEstimate([object]$I,[long]$ExpandedBytes,[long]$DownloadBytes=0,[switch]$Maria){
    if($ExpandedBytes -lt 0 -or $ExpandedBytes -gt 4GB -or $DownloadBytes -lt 0 -or $DownloadBytes -gt 2GB){throw 'Signed runtime payload size invalid.'}
    $db=[string]$I.state.database
    if($db -cnotmatch '^pos_[a-z0-9_]{1,55}$'){throw 'Invalid POS database identity.'}
    $raw=Invoke-PosSql $I "SELECT COALESCE(SUM(DATA_LENGTH+INDEX_LENGTH),0) FROM information_schema.TABLES WHERE TABLE_SCHEMA='$db';"
    [long]$dbBytes=0;if(-not [long]::TryParse($raw,[ref]$dbBytes) -or $dbBytes -lt 0){throw 'Cannot estimate POS DB size.'}
    $release=Join-Path $I.root ('releases\'+$I.state.release)
    $appBytes=[long]0
    foreach($name in @('app','vendor','public')){$appBytes+=Get-PosRuntimeDirectoryBytes (Join-Path $release $name) -SkipPublicUploads:($name -ceq 'public')}
    $mediaBytes=Get-PosRuntimeDirectoryBytes (Join-Path $I.root 'media')
    $oldPhpBytes=Get-PosRuntimeDirectoryBytes (Join-Path $I.root 'runtime\php')
    # Conservative peak: immutable stage plus copied candidate, old PHP
    # recovery copy, app clone, DB snapshot/SQL rewrite/clone/backup and media.
    # The actual space is checked again before any maintenance gate.
    $drive=[IO.DriveInfo]::new([IO.Path]::GetPathRoot($I.root))
    $budget=Get-PosRuntimeSpaceBudget ([long]$drive.AvailableFreeSpace) $ExpandedBytes $DownloadBytes $appBytes $oldPhpBytes $dbBytes $mediaBytes $(if($Maria){Get-PosRuntimeDirectoryBytes (Join-Path $I.root 'data\mariadb')}else{0})
    $budget|Add-Member -NotePropertyName drive -NotePropertyValue $drive.Name
    $budget
}
function Invoke-PosRuntimeCandidateApplicationProbe([object]$I,[string]$Manager,[string]$Transaction,[string[]]$Components){
    if($Transaction -cnotmatch '^[a-f0-9]{32}$'){throw 'Invalid runtime probe transaction.'}
    $work=Join-Path $I.root ('control\runtime-work-'+$Transaction);Assert-PosRuntimeAdminPath $work
    $rootState=[IO.File]::ReadAllText((Join-Path $I.root 'control\installed.json'))|ConvertFrom-Json
    if($rootState.release -cne $I.state.release -or $rootState.database -cne $I.state.database -or $rootState.database -cnotmatch '^pos_[a-z0-9_]{1,55}$' -or $rootState.release -cnotmatch '^[0-9]+\.[0-9]+\.[0-9]+(?:-[a-z0-9]+(?:[.-][a-z0-9]+)*)?-[a-f0-9]{40}$'){throw 'Runtime probe source generation changed.'}
    $listener=[Net.Sockets.TcpListener]::new([Net.IPAddress]::Loopback,0);$listener.Start();$port=([Net.IPEndPoint]$listener.LocalEndpoint).Port;$listener.Stop()
    $origEnvText=[IO.File]::ReadAllText($I.env_file)
    $dbPortMatch=[regex]::Match($origEnvText,'(?m)^database\.default\.port\s*=\s*(\d+)\s*$')
    if(-not $dbPortMatch.Success){throw 'Cannot identify local database port.'};$dbPort=[int]$dbPortMatch.Groups[1].Value
    if($port -eq $dbPort){throw 'Probe port overlaps database.'}
    $tool=Join-Path $Manager 'pos-candidate.php'
    $plan=(Invoke-PosNative -Exe $I.php -Arguments @('-c',$I.php_ini,$tool,'runtime-probe-config',$I.root,$rootState.release,[string]$port,$Transaction,($Components -join ',')) -TimeoutSeconds 120).Output|ConvertFrom-Json
    $scratch=Join-Path $work 'application-probe'
    if($plan.scratch.Replace('/','\') -cne $scratch -or (Test-Path -LiteralPath $scratch)){throw 'Unsafe or previously used application probe path.'}
    [void][IO.Directory]::CreateDirectory($scratch)
    foreach($name in @('app-config','php-config','media','snapshots','db-stage')){[void][IO.Directory]::CreateDirectory((Join-Path $scratch $name))}
    $candidate='pos_candidate_'+$Transaction.Substring(0,12);$migration='pos_mig_'+$Transaction.Substring(0,12);$runtime='pos_run_'+$Transaction.Substring(0,12)
    if($candidate -ceq $rootState.database){throw 'Probe database equals source.'}
    $existing=Invoke-PosSql $I "SELECT (SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='$candidate')+(SELECT COUNT(*) FROM mysql.user WHERE User IN ('$migration','$runtime'));"
    if($existing -cne '0'){throw 'Probe DB or account already exists; refuse reuse.'}
    # Exclusive names have been proved absent. Persist ownership before create
    # so an interrupted operation can be cleaned without touching live DB.
    $planRecord=Join-Path $work 'probe-ownership.json'
    Write-PosLanRecord $planRecord @{transaction=$Transaction;database=$candidate;migration=$migration;runtime=$runtime;source=$rootState.database;port=$port}
    $created=$false;$process=$null;$oldPath=$env:PATH;$oldPhprc=$env:PHPRC;$oldScan=$env:PHP_INI_SCAN_DIR;$oldEnv=$env:OSPOS_ENV_DIR
    try{
        Copy-PosRuntimeProbeApplication (Join-Path $I.root ('releases\'+$rootState.release)) (Join-Path $scratch 'app')
        $triggerCount=[int](Invoke-PosSql $I "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='$($rootState.database)';")
        $unsupported=[int](Invoke-PosSql $I "SELECT (SELECT COUNT(*) FROM information_schema.VIEWS WHERE TABLE_SCHEMA='$($rootState.database)')+(SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA='$($rootState.database)')+(SELECT COUNT(*) FROM information_schema.EVENTS WHERE EVENT_SCHEMA='$($rootState.database)');")
        if($unsupported){throw 'Unreviewed database objects prevent isolated runtime probe.'}
        $capture=(Invoke-PosNative -Exe $I.php -Arguments @('-c',$I.php_ini,(Join-Path $Manager 'pos-backup.php'),'capture',$I.dump,$I.root_client,$rootState.database,(Join-Path $scratch 'snapshots')) -TimeoutSeconds 1800 -LogFile $I.log).Output|ConvertFrom-Json
        $dbStage=Join-Path $scratch 'db-stage'
        $meta=(Invoke-PosNative -Exe $I.php -Arguments @('-c',$I.php_ini,$tool,'prepare',$I.env_file,$dbStage,$candidate,[string]$dbPort,[string]$port)).Output|ConvertFrom-Json
        if($meta.database -cne $candidate -or $meta.previous_database -cne $rootState.database -or $meta.migration_user -cne $migration -or $meta.runtime_user -cne $runtime){throw 'Probe database identity differs.'}
        $dump=Join-Path $dbStage 'candidate.sql'
        [void](Invoke-PosNative -Exe $I.php -Arguments @('-c',$I.php_ini,$tool,'rewrite-dump',$capture.snapshot,$dump,[string]$triggerCount) -TimeoutSeconds 1800)
        $created=$true
        [void](Invoke-PosSql $I ([IO.File]::ReadAllText((Join-Path $dbStage 'create.sql'))))
        [void](Invoke-PosNative -Exe $I.client -Arguments @("--defaults-file=$(Join-Path $dbStage 'migration-client.ini')","--database=$candidate") -InputFile $dump -TimeoutSeconds 1800 -LogFile $I.log)
        [void](Invoke-PosSql $I ([IO.File]::ReadAllText((Join-Path $dbStage 'lock.sql'))))
        $before=Get-PosRuntimeFinancialFingerprint $I $candidate
        if($before.triggers -ne $triggerCount){throw 'Runtime probe trigger inventory differs.'}
        [IO.File]::Copy((Join-Path $dbStage 'probe.env'),(Join-Path $scratch 'app-config\.env'),$false)
        [IO.File]::WriteAllText((Join-Path $scratch 'php-config\php.ini'),[string]$plan.php_ini,[Text.UTF8Encoding]::new($false))
        $conf=Join-Path $scratch 'httpd.conf';[IO.File]::WriteAllText($conf,[string]$plan.apache,[Text.UTF8Encoding]::new($false))
        $httpd=Join-Path ($plan.apache_root.Replace('/','\')) 'bin\httpd.exe';$phpPath=$plan.php_root.Replace('/','\')
        $env:PATH=$phpPath+';'+(Split-Path -Parent $httpd)+';'+$env:SystemRoot+'\System32;'+$env:SystemRoot
        $env:PHPRC=Join-Path $scratch 'php-config';$env:PHP_INI_SCAN_DIR='';$env:OSPOS_ENV_DIR=Join-Path $scratch 'app-config'
        [void](Invoke-PosNative -Exe $httpd -Arguments @('-f',$conf,'-t') -WorkingDirectory $scratch)
        $start=[Diagnostics.ProcessStartInfo]::new();$start.FileName=$httpd;$start.Arguments=(@('-X','-f',$conf)|ForEach-Object{ConvertTo-PosNativeArgument $_}) -join ' ';$start.UseShellExecute=$false;$start.CreateNoWindow=$true;$start.WorkingDirectory=$scratch
        $process=[Diagnostics.Process]::Start($start);$healthy=$false
        for($n=0;$n -lt 45;$n++){
            if($process.HasExited){throw 'Isolated POS candidate web process exited.'}
            try{
                $request=[Net.HttpWebRequest]::Create("http://127.0.0.1:$port/login");$request.Proxy=$null;$request.Timeout=3000;$request.ReadWriteTimeout=3000;$request.AllowAutoRedirect=$false
                $res=$request.GetResponse()
                try{$reader=[IO.StreamReader]::new($res.GetResponseStream());try{$body=$reader.ReadToEnd();$healthy=[int]$res.StatusCode -eq 200 -and $body -match 'login-form'}finally{$reader.Dispose()}}finally{$res.Dispose()}
                if($healthy){break}
            }catch{}
            Start-Sleep -Milliseconds 500
        }
        if(-not $healthy){throw 'Isolated POS application login path did not load.'}
        $bound=@(Get-NetTCPConnection -State Listen -LocalPort $port)
        if($bound.Count -ne 1 -or $bound[0].LocalAddress -cne '127.0.0.1' -or $bound[0].OwningProcess -ne $process.Id){throw 'Probe listener not owned or not loopback.'}
        $process.Kill();[void]$process.WaitForExit(10000);$process.Dispose();$process=$null
        $after=Get-PosRuntimeFinancialFingerprint $I $candidate
        if($after.sha256 -cne $before.sha256){throw 'Isolated POS probe changed business tables.'}
        [pscustomobject]@{isolated=$true;http_ready=$true;candidate_database_verified=$true;tables=$before.tables;triggers=$before.triggers;financial_digest=$before.sha256}
    }finally{
        if($process){try{if(-not $process.HasExited){$process.Kill();[void]$process.WaitForExit(10000)}}finally{$process.Dispose()}}
        $env:PATH=$oldPath;$env:PHPRC=$oldPhprc;$env:PHP_INI_SCAN_DIR=$oldScan;$env:OSPOS_ENV_DIR=$oldEnv
        if($created){
            # Names were random and proved absent before we generated any SQL.
            # Recheck ownership record, and never DROP the installed database.
            $record=[IO.File]::ReadAllText($planRecord)|ConvertFrom-Json
            $live=[IO.File]::ReadAllText((Join-Path $I.root 'control\installed.json'))|ConvertFrom-Json
            if($record.transaction -cne $Transaction -or $record.database -cne $candidate -or $record.migration -cne $migration -or $record.runtime -cne $runtime -or $live.database -ceq $candidate){throw 'Cannot confirm ownership for probe cleanup.'}
            [void](Invoke-PosSql $I "DROP DATABASE IF EXISTS ``$candidate``; DROP USER IF EXISTS '$migration'@'127.0.0.1', '$runtime'@'127.0.0.1';")
        }
        # All scratch contains private data; delete only the uniquely owned
        # regular copy after the process and candidate schema are gone.
        [void](Get-PosRuntimeDirectoryBytes $scratch);Remove-Item -LiteralPath $scratch -Recurse -Force
    }
}

function Get-PosWebRuntimeVersions([object]$I,[switch]$AllowMissingVc){
    $a=(Invoke-PosNative -Exe $I.httpd -Arguments @('-v')).Output
    $p=(Invoke-PosNative -Exe $I.php -Arguments @('-n','-v')).Output
    $d=(Invoke-PosNative -Exe $I.client -Arguments @('--version')).Output
    $av=[regex]::Match($a,'Apache/(\d+\.\d+\.\d+)').Groups[1].Value
    $pv=[regex]::Match($p,'PHP (\d+\.\d+\.\d+)').Groups[1].Value
    $dv=[regex]::Match($d,'(?:Distrib |from )(\d+\.\d+\.\d+)-MariaDB').Groups[1].Value
    $vc=Get-PosVcInstalledVersion
    if(-not $av -or -not $pv -or -not $dv -or (-not $vc -and -not $AllowMissingVc)){throw 'Cannot measure runtime versions.'}
    [ordered]@{apache=$av;mariadb=$dv;php=$pv;vc=$(if($vc){$vc.ToString()}else{$null})}
}
function Write-PosRuntimeEvidenceFile([string]$Directory,[object]$Evidence){
    $path=Join-Path $Directory ('.native-evidence-'+[guid]::NewGuid().ToString('N')+'.json')
    # All data originates locally, with lexicographically ordered ASCII keys.
    # PHP verifies exact canonical encoding before advancing any journal.
    $raw=ConvertTo-Json -InputObject $Evidence -Compress -Depth 10
    $f=[IO.File]::Open($path,[IO.FileMode]::CreateNew,[IO.FileAccess]::Write,[IO.FileShare]::None)
    try{$b=[Text.UTF8Encoding]::new($false).GetBytes($raw);$f.Write($b,0,$b.Length);$f.Flush($true)}finally{$f.Dispose()}
    $path
}
function Invoke-PosRuntimeFixedPhp([object]$I,[string]$Transaction,[string]$Tool,[string[]]$Arguments,[string]$InputText='',[int]$Timeout=600){
    if($Tool -cnotin @('pos-runtime-control.php','pos-runtime-package.php','pos-manager.php','pos-vc-runtime-control.php')){throw 'Unknown fixed runtime tool.'}
    $script=Join-Path $I.root ('bootstrap\'+$Tool)
    [void](Assert-PosRuntimeRegular $script)
    $exe=$I.php;$prefix=@('-c',$I.php_ini);$path=$env:PATH;$scan=$env:PHP_INI_SCAN_DIR;$phprc=$env:PHPRC
    try{
        if($Transaction -and (Test-Path -LiteralPath (Join-Path $I.root ('control\runtime-work-'+$Transaction+'\native-swap.json'))) -and -not (([IO.File]::ReadAllText((Join-Path $I.root 'control\runtime-pending.json'))|ConvertFrom-Json).components.PSObject.Properties['mariadb'])){
            $exe=Get-PosWebRuntimeRecoveryPhp $I.root $Transaction
            $dir=Split-Path -Parent $exe
            $env:PATH=$dir+';'+$env:SystemRoot+'\System32;'+$env:SystemRoot;$env:PHPRC=$dir;$env:PHP_INI_SCAN_DIR=''
            $prefix=@('-n','-d',('extension_dir='+ (Join-Path $dir 'ext')))
            foreach($ext in @('openssl','zip','mbstring','sodium','intl','fileinfo','curl')){$prefix+=@('-d',"extension=php_$ext.dll")}
        }
        (Invoke-PosNative -Exe $exe -Arguments ($prefix+@($script)+$Arguments) -InputText $InputText -TimeoutSeconds $Timeout -LogFile $I.log).Output|ConvertFrom-Json
    }finally{$env:PATH=$path;$env:PHPRC=$phprc;$env:PHP_INI_SCAN_DIR=$scan}
}
function Get-PosRuntimeSchema([object]$I,[string]$Transaction=''){
    $v=Invoke-PosSql $I 'SELECT version FROM ospos_migrations ORDER BY version;' '' $I.state.database
    [long](Invoke-PosRuntimeFixedPhp $I $Transaction 'pos-manager.php' @('schema') ($v+"`n")).schema_version
}
function Invoke-PosRuntimeAdvance([object]$I,[string]$Transaction,[string]$Phase,[object]$Evidence){
    $work=Join-Path $I.root ('control\runtime-work-'+$Transaction)
    $temp=Write-PosRuntimeEvidenceFile $work $Evidence
    try{Invoke-PosRuntimeFixedPhp $I $Transaction 'pos-runtime-control.php' @('advance',$I.root,$Transaction,$Phase,$temp)}finally{Remove-Item -LiteralPath $temp -Force}
}
function Assert-PosRuntimeOwnedServices([object]$I,[switch]$Running){
    foreach($pair in @(@($I.state.apache_service,$I.httpd),@($I.state.mariadb_service,(Join-Path $I.root 'runtime\mariadb\bin\mariadbd.exe')))){
        $name=[string]$pair[0];$exe=[string]$pair[1]
        if($name -cnotmatch '^[A-Za-z][A-Za-z0-9_-]{0,24}-(Apache|MariaDB)$'){throw 'Unexpected service identity.'}
        $svc=Get-CimInstance Win32_Service -Filter "Name='$name'"
        if(-not $svc -or $svc.StartName -ine "NT SERVICE\$name" -or $svc.PathName -notlike "*$exe*" -or ($Running -and $svc.State -ne 'Running')){throw 'Owned POS service identity or state differs.'}
    }
}
function Test-PosRuntimeHttp([object]$I,[switch]$Locked){
    # Loopback HTTP remains a 503 maintenance barrier even if LAN HTTPS is
    # enabled. Once opened, use the recorded trusted local HTTPS URL instead.
    $url=[string]$I.state.url
    $lanPath=Join-Path $I.root 'control\lan-state.json'
    if(-not $Locked -and (Test-Path -LiteralPath $lanPath)){
        $lan=[IO.File]::ReadAllText($lanPath)|ConvertFrom-Json
        $url=[string]$lan.local_url
        if(-not(Test-Path (Join-Path $I.root 'config\apache\lan-enabled.flag'))){throw 'LAN gate unexpectedly closed.'}
    }
    $uri=[uri]$url;if($uri.Host -cne '127.0.0.1' -or $uri.Scheme -notin @('http','https') -or -not $url.EndsWith('/')){throw 'Invalid installed local endpoint.'}
    for($n=0;$n -lt 30;$n++){
        $status=0;$body=''
        try{
            $request=[Net.HttpWebRequest]::Create($url+'login');$request.Proxy=$null;$request.Timeout=3000;$request.ReadWriteTimeout=3000;$request.AllowAutoRedirect=$false
            $response=$request.GetResponse()
            try{$status=[int]$response.StatusCode;$reader=[IO.StreamReader]::new($response.GetResponseStream());try{$body=$reader.ReadToEnd()}finally{$reader.Dispose()}}finally{$response.Dispose()}
        }catch [Net.WebException]{if($_.Exception.Response){$status=[int]$_.Exception.Response.StatusCode;$_.Exception.Response.Dispose()}}
        if(($Locked -and $status -eq 503) -or (-not $Locked -and $status -eq 200 -and $body -match 'login-form')){return $true}
        Start-Sleep -Milliseconds 400
    }
    throw 'Owned POS HTTP endpoint did not reach required maintenance/ready state.'
}
function Get-PosRuntimeStaticIdentity([object]$I){
    $files=@('control\installed.json','config\app\.env','config\apache\httpd.conf','config\php\php.ini','config\db\my.ini')
    foreach($optional in @('control\lan-state.json','config\apache\lan-enabled.flag','config\tls\active\ca.pem','config\tls\active\ca.crt','config\tls\active\server.pem','config\tls\active\server-key.pem','config\tls\active\server.csr')){
        if(Test-Path -LiteralPath (Join-Path $I.root $optional)){$files+=@($optional)}
    }
    foreach($relative in ($files|Sort-Object)){
        $path=Join-Path $I.root $relative;[void](Assert-PosRuntimeRegular $path)
        "$relative="+(Get-FileHash -LiteralPath $path -Algorithm SHA256).Hash.ToLowerInvariant()
    }
}
function Remove-PosInterruptedRuntimeProbe([object]$I,[string]$Transaction){
    $work=Join-Path $I.root ('control\runtime-work-'+$Transaction);$scratch=Join-Path $work 'application-probe';$recordFile=Join-Path $work 'probe-ownership.json'
    if(-not(Test-Path -LiteralPath $scratch)){return}
    Assert-PosRuntimeAdminPath $scratch
    if(Test-Path -LiteralPath $recordFile){
        $record=[IO.File]::ReadAllText($recordFile)|ConvertFrom-Json
        $suffix=$Transaction.Substring(0,12);$candidate='pos_candidate_'+$suffix;$migration='pos_mig_'+$suffix;$runtime='pos_run_'+$suffix
        if($record.transaction -cne $Transaction -or $record.database -cne $candidate -or $record.migration -cne $migration -or $record.runtime -cne $runtime -or $candidate -ceq $I.state.database -or $record.source -cne $I.state.database){throw 'Interrupted probe ownership differs.'}
        $conf=Join-Path $scratch 'httpd.conf'
        $paths=@($I.httpd,(Join-Path $work 'native-candidates\apache\bin\httpd.exe'))
        foreach($process in Get-CimInstance Win32_Process -Filter "Name='httpd.exe'"){
            if($process.ExecutablePath -in $paths -and $process.CommandLine -like "*$conf*"){
                Stop-Process -Id $process.ProcessId -Force
            }
        }
        [void](Invoke-PosSql $I "DROP DATABASE IF EXISTS ``$candidate``; DROP USER IF EXISTS '$migration'@'127.0.0.1', '$runtime'@'127.0.0.1';")
    }
    [void](Get-PosRuntimeDirectoryBytes $scratch);Remove-Item -LiteralPath $scratch -Recurse -Force
}
function Complete-PosWebRuntimeTraffic([object]$I,[string]$Transaction,[object]$Status){
    if($Status.state -notin @('committed','aborted')){throw 'Runtime state not terminal.'}
    Assert-PosRuntimeOwnedServices $I
    $gateExists=Test-Path -LiteralPath $I.gate
    try{
    if($gateExists){
        $gate=[IO.File]::ReadAllText($I.gate)|ConvertFrom-Json;if($gate.transaction -cne $Transaction){throw 'Unexpected maintenance gate.'}
        Open-PosAfterMaintenance $I
    }elseif((Get-Service -Name $I.state.apache_service).Status -ne 'Running'){
        # A crash after gate removal is forward/terminal only; restore service
        # without replacing application or database.
        Start-Service -Name $I.state.apache_service
    }
    Set-Service -Name $I.state.apache_service -StartupType Automatic
    Assert-PosRuntimeOwnedServices $I -Running
    [void](Test-PosRuntimeHttp $I)
    $proof=Write-PosRuntimeEvidenceFile (Join-Path $I.root ('control\runtime-work-'+$Transaction)) ([ordered]@{http_ready=$true;runtime_versions=(Get-PosWebRuntimeVersions $I);schema=(Get-PosRuntimeSchema $I $Transaction);services_ready=$true;traffic_ready=$true;transaction=$Transaction})
    try{Invoke-PosRuntimeFixedPhp $I $Transaction 'pos-runtime-control.php' @('finish',$I.root,$Transaction,$proof)}finally{Remove-Item -LiteralPath $proof -Force}
    }catch{
        if(-not(Test-Path -LiteralPath $I.gate)){
            Write-PosLanRecord $I.gate @{transaction=$Transaction;recovery=$true}
        }
        Set-Service -Name $I.state.apache_service -StartupType Manual
        Stop-Service -Name $I.state.apache_service -ErrorAction SilentlyContinue
        throw
    }
}
function Repair-PosWebRuntime([object]$I,[string]$Transaction){
    $status=Invoke-PosRuntimeFixedPhp $I $Transaction 'pos-runtime-control.php' @('status',$I.root)
    if($status.transaction -cne $Transaction){throw 'Recovery transaction differs.'}
    $work=Join-Path $I.root ('control\runtime-work-'+$Transaction)
    Remove-PosInterruptedRuntimeProbe $I $Transaction
    if($status.direction -eq 'postcommit'){
        # If pointer switched but its final event did not persist, complete
        # forward from retained old PHP. Never restore old business data.
        if($status.state -ne 'committed'){
            $versions=Write-PosRuntimeEvidenceFile $work (Get-PosWebRuntimeVersions $I)
            try{[void](Invoke-PosRuntimeFixedPhp $I $Transaction 'pos-runtime-control.php' @('commit',$I.root,$Transaction,[string](Get-PosRuntimeSchema $I $Transaction),$versions))}finally{Remove-Item -LiteralPath $versions -Force}
            $status=Invoke-PosRuntimeFixedPhp $I $Transaction 'pos-runtime-control.php' @('status',$I.root)
        }
        return Complete-PosWebRuntimeTraffic $I $Transaction $status
    }
    if($status.state -eq 'aborted'){return Complete-PosWebRuntimeTraffic $I $Transaction $status}
    if($status.state -ne 'rollback_pending' -and $status.state -ne 'rolled_back_locked'){
        [void](Invoke-PosRuntimeAdvance $I $Transaction 'rollback_pending' ([ordered]@{reason='interrupted';transaction=$Transaction}))
        $status=Invoke-PosRuntimeFixedPhp $I $Transaction 'pos-runtime-control.php' @('status',$I.root)
    }
    $gateExists=Test-Path -LiteralPath $I.gate
    if($gateExists){
        $gate=[IO.File]::ReadAllText($I.gate)|ConvertFrom-Json;if($gate.transaction -cne $Transaction){throw 'Runtime recovery gate belongs to another transaction.'}
        Set-Service -Name $I.state.apache_service -StartupType Manual
        Stop-Service -Name $I.state.apache_service
        if($status.state -ne 'rolled_back_locked' -and (Test-Path -LiteralPath (Join-Path $work 'evidence-switching.json'))){
            Invoke-PosWebRuntimeSwap $I.root $Transaction rollback
        }
        [void](Invoke-PosNative -Exe $I.httpd -Arguments @('-f',$I.apache_config,'-t'))
        Start-Service -Name $I.state.apache_service
        [void](Test-PosRuntimeHttp $I -Locked)
    }else{Assert-PosRuntimeOwnedServices $I -Running;[void](Test-PosRuntimeHttp $I)}
    $finance=Get-PosRuntimeFinancialFingerprint $I $I.state.database
    if($status.state -ne 'rolled_back_locked'){
        [void](Invoke-PosRuntimeAdvance $I $Transaction 'rolled_back_locked' ([ordered]@{financial_digest=$finance.sha256;http_ready=$true;runtime_versions=(Get-PosWebRuntimeVersions $I);schema=(Get-PosRuntimeSchema $I $Transaction);services_ready=$true;transaction=$Transaction}))
    }
    [void](Invoke-PosRuntimeFixedPhp $I $Transaction 'pos-runtime-control.php' @('abort',$I.root,$Transaction))
    $status=Invoke-PosRuntimeFixedPhp $I $Transaction 'pos-runtime-control.php' @('status',$I.root)
    Complete-PosWebRuntimeTraffic $I $Transaction $status
}
# A metadata preview is deliberately independent of payload download.
# It authenticates the catalog, role and exact manifest, then measures disk
# without opening the update gate or advancing package observations.
# Manager payloads do not require copying the application or DB. Reserve
# the signed expanded candidate plus transfer/copy and a 2 GiB safety floor.
function Get-PosManagerSpaceBudget([long]$Free,[long]$Expanded,[long]$Download,[long]$Copy){
    if($Free -lt 0 -or $Expanded -lt 1 -or $Expanded -gt 128MB -or $Download -lt 0 -or $Download -gt 1GB -or $Copy -lt 0 -or $Copy -gt 1GB){throw 'Invalid manager capacity input.'}
    [long]$required=[Math]::Max([long](2GB),[long](2*$Expanded+64MB))+$Download+$Copy
    [pscustomobject]@{required_bytes=$required;available_bytes=$Free;shortfall_bytes=[long][Math]::Max([long]0,($required-$Free));sufficient=$Free -ge $required;download_bytes=$Download;delivery_copy_bytes=$Copy}
}
function Get-PosManagerNativeOffer([object]$I,[string]$Catalog,[string]$Package,[string]$Manifest,[long]$RemainingDownload=0,[long]$DeliveryCopy=0,[string]$Delivery=''){
    foreach($file in @($Catalog,$Package,$Manifest)){[void](Assert-PosRuntimeRegular $file)}
    if((Get-Item -LiteralPath $Catalog).Length -gt 1MB -or (Get-Item -LiteralPath $Package).Length -gt 1MB -or (Get-Item -LiteralPath $Manifest).Length -gt 16MB){throw 'Signed manager metadata too large.'}
    Assert-PosRuntimeOwnedServices $I -Running
    $descriptor=Join-Path $I.root 'control\update-trust.json';[void](Assert-PosRuntimeRegular $descriptor)
    $d=[IO.File]::ReadAllText($descriptor)|ConvertFrom-Json
    $versions=Get-PosWebRuntimeVersions $I
    foreach($kind in @('apache','php','mariadb','vc')){
        if(-not $d.runtime_versions.PSObject.Properties[$kind] -or $versions[$kind] -cne $d.runtime_versions.$kind){throw ('Measured native runtime differs from trusted descriptor for '+$kind+'. Resolve runtime servicing first.')}
    }
    $schema=Get-PosRuntimeSchema $I
    if($Delivery){
        foreach($name in @('catalog.json','package.json','manifest.json','release.zip')){[void](Assert-PosRuntimeRegular (Join-Path $Delivery $name))}
        $offer=Invoke-PosRuntimeFixedPhp $I '' 'pos-manager.php' @('verify',$I.root,$Delivery,[string]$schema)
        if(-not $offer.payload_verified){throw 'Manager payload was not independently verified.'}
    }else{
        $offer=Invoke-PosRuntimeFixedPhp $I '' 'pos-manager.php' @('preview',$I.root,$Catalog,$Package,$Manifest,[string]$schema)
    }
    $drive=[IO.DriveInfo]::new([IO.Path]::GetPathRoot($I.root))
    $space=Get-PosManagerSpaceBudget ([long]$drive.AvailableFreeSpace) ([long]$offer.expanded_bytes) $RemainingDownload $DeliveryCopy
    $offer|Add-Member -Force -NotePropertyName space -NotePropertyValue $space
    $offer
}
function Get-PosRuntimeMetadataOffer([object]$I,[string]$Catalog,[string]$Package,[string]$Manifest,[long]$RemainingDownload=0,[long]$DeliveryCopy=0){
    if($RemainingDownload -lt 0 -or $RemainingDownload -gt 1GB -or $DeliveryCopy -lt 0 -or $DeliveryCopy -gt 1GB){throw 'Invalid signed runtime transfer budget.'}
    foreach($file in @($Catalog,$Package,$Manifest)){[void](Assert-PosRuntimeRegular $file)}
    if((Get-Item -LiteralPath $Catalog).Length -gt 1MB -or (Get-Item -LiteralPath $Package).Length -gt 1MB -or (Get-Item -LiteralPath $Manifest).Length -gt 16MB){throw 'Signed runtime metadata too large.'}
    Assert-PosRuntimeOwnedServices $I -Running
    $header=[IO.File]::ReadAllText($Manifest)|ConvertFrom-Json
    $isVc=$header.kind -ceq 'runtime' -and (@($header.components.PSObject.Properties.Name) -join ',') -ceq 'vc'
    $versions=Get-PosWebRuntimeVersions $I -AllowMissingVc:$isVc
    $schema=Get-PosRuntimeSchema $I;$file=Write-PosRuntimeEvidenceFile (Join-Path $I.root 'control') $versions
    try{
        $paths=@($I.root,$Catalog,$Package,$Manifest,[string]$schema,$file)
        if($isVc){$offer=Invoke-PosRuntimeFixedPhp $I '' 'pos-vc-runtime-control.php' (@('preview-metadata')+$paths)}
        else{$offer=Invoke-PosRuntimeFixedPhp $I '' 'pos-runtime-package.php' (@('preview')+$paths)}
    }finally{Remove-Item -LiteralPath $file -Force}
    $components=@($offer.components.PSObject.Properties.Name|Sort-Object)
    if($isVc){$space=Get-PosVcCapacity $I ([long]$offer.expanded_bytes) ($RemainingDownload+$DeliveryCopy)}
    else{
        if(($components -join ',') -cne 'mariadb' -and @($components|Where-Object{$_ -cnotin @('apache','php')}).Count){throw 'Unsupported verified runtime component combination.'}
        $space=Get-PosRuntimeFreeSpaceEstimate $I ([long]$offer.expanded_bytes) ($RemainingDownload+$DeliveryCopy) -Maria:(($components -join ',') -ceq 'mariadb')
    }
    $space|Add-Member -Force -NotePropertyName download_bytes -NotePropertyValue $RemainingDownload
    $space|Add-Member -Force -NotePropertyName delivery_copy_bytes -NotePropertyValue $DeliveryCopy
    [pscustomobject]@{state='runtime_offer';id=$offer.id;sequence=$offer.sequence;version=$offer.version;notes=$offer.notes;components=$offer.components;archive_bytes=$offer.archive_bytes;expanded_bytes=$offer.expanded_bytes;space=$space;active=$false}
}
function Invoke-PosWebRuntimeUpdate([object]$I,[string]$Manager,[string]$Delivery,[switch]$Recover,[switch]$Preview){
    $lease=[IO.File]::Open((Join-Path $I.root 'control\.update-operation.lock'),[IO.FileMode]::OpenOrCreate,[IO.FileAccess]::ReadWrite,[IO.FileShare]::None)
    $tx='';$pending=Join-Path $I.root 'control\runtime-pending.json'
    try{
        if($Recover){
            $p=[IO.File]::ReadAllText($pending)|ConvertFrom-Json;$tx=[string]$p.transaction
            if($tx -cnotmatch '^[a-f0-9]{32}$'){throw 'Invalid pending runtime identity.'}
            if($p.PSObject.Properties['kind'] -and $p.kind -ceq 'vc'){return Invoke-PosVcRuntimeAdapter $I '' -Recover}
            if($p.components.PSObject.Properties['mariadb']){return Repair-PosMariaRuntime $I $tx}
            return Repair-PosWebRuntime $I $tx
        }
        if(-not $Delivery){throw 'Provide an independently approved signed runtime delivery.'}
        foreach($marker in @('lan-pending.json','update-lan-continuation.json','backup-pending.json')){if(Test-Path -LiteralPath (Join-Path $I.root ('control\'+$marker))){throw 'Finish interrupted maintenance before runtime update.'}}
        Assert-PosRuntimeOwnedServices $I -Running
        $manifestPath=Join-Path $Delivery 'manifest.json';[void](Assert-PosRuntimeRegular $manifestPath)
        if((Get-Item -LiteralPath $manifestPath).Length -gt 16MB){throw 'Runtime manifest too large.'}
        # Dispatch from the manifest only to a dedicated verifier; no package
        # bytes are executed or staged until the component role is authorized.
        $header=[IO.File]::ReadAllText($manifestPath)|ConvertFrom-Json
        if($header.kind -ceq 'runtime' -and (@($header.components.PSObject.Properties.Name) -join ',') -ceq 'vc'){
            return Invoke-PosVcRuntimeAdapter $I $Delivery -Preview:$Preview
        }
        $schema=Get-PosRuntimeSchema $I;$versions=Get-PosWebRuntimeVersions $I
        $control=Join-Path $I.root 'control';$v=Write-PosRuntimeEvidenceFile $control $versions
        try{$offer=Invoke-PosRuntimeFixedPhp $I '' 'pos-runtime-package.php' @('preview',$I.root,(Join-Path $Delivery 'catalog.json'),(Join-Path $Delivery 'package.json'),(Join-Path $Delivery 'manifest.json'),[string]$schema,$v)}finally{Remove-Item -LiteralPath $v -Force}
        $components=@($offer.components.PSObject.Properties.Name|Sort-Object)
        if(($components -join ',') -ceq 'mariadb'){
            $space=Get-PosRuntimeFreeSpaceEstimate $I ([long]$offer.expanded_bytes) 0 -Maria
            if($Preview){return [pscustomobject]@{state='runtime_offer';version=$offer.version;components=$offer.components;archive_bytes=$offer.archive_bytes;expanded_bytes=$offer.expanded_bytes;space=$space;active=$false}}
            return Invoke-PosMariaRuntimeApply $I $Manager $Delivery $offer $schema $versions
        }
        if(@($components|Where-Object{$_ -cnotin @('apache','php')}).Count){throw 'This native adapter handles Apache/PHP or MariaDB; other components require dedicated path.'}
        $space=Get-PosRuntimeFreeSpaceEstimate $I ([long]$offer.expanded_bytes) 0
        if($Preview){return [pscustomobject]@{state='runtime_offer';version=$offer.version;components=$offer.components;archive_bytes=$offer.archive_bytes;expanded_bytes=$offer.expanded_bytes;space=$space;active=$false}}
        if(-not $space.sufficient){throw "Insufficient disk space: required $($space.required_bytes), available $($space.available_bytes), shortfall $($space.shortfall_bytes) bytes."}
        if((Get-PosOpenShiftCount $I) -ne 0){throw 'Cash shifts are open; close them before applying runtime maintenance.'}
        $v=Write-PosRuntimeEvidenceFile $control $versions
        try{$begin=Invoke-PosRuntimeFixedPhp $I '' 'pos-runtime-control.php' @('begin',$I.root,$Delivery,[string]$schema,$v)}finally{Remove-Item -LiteralPath $v -Force}
        $tx=[string]$begin.transaction;$work=Join-Path $control ('runtime-work-'+$tx)
        [void](Initialize-PosWebRuntimeSwap $I.root $tx)
        $identity=@(Get-PosRuntimeStaticIdentity $I)
        Write-PosLanRecord (Join-Path $work 'native-static.json') @{transaction=$tx;identity=$identity}
        $smoke=Test-PosWebRuntimeSmoke $I.root $tx
        $probe=Invoke-PosRuntimeCandidateApplicationProbe $I $Manager $tx $components
        if(-not $smoke.loopback_http -or -not $probe.isolated -or -not $probe.http_ready){throw 'Candidate isolated HTTP/database proof missing.'}
        $target=[ordered]@{apache=$smoke.apache;mariadb=$versions.mariadb;php=$smoke.php;vc=$versions.vc}
        [void](Invoke-PosRuntimeAdvance $I $tx 'probe_verified' ([ordered]@{http_ready=$true;isolated=$true;manifest_sha256=$begin.candidate.manifest_sha256;runtime_versions=$target;transaction=$tx}))
        $space=Get-PosRuntimeFreeSpaceEstimate $I ([long]$offer.expanded_bytes) 0
        if(-not $space.sufficient){throw "Insufficient disk space before maintenance: shortfall $($space.shortfall_bytes) bytes."}
        Close-PosForMaintenance $I $tx
        [void](Invoke-PosRuntimeAdvance $I $tx 'maintenance_closed' ([ordered]@{open_shifts=0;transaction=$tx;web_stopped=$true}))
        $finance=Get-PosRuntimeFinancialFingerprint $I $I.state.database
        $backup=New-PosMaintenanceBackup $I $work $Manager
        if(-not $backup.backup.integrity_verified -or (Get-FileHash -LiteralPath $backup.backup.backup -Algorithm SHA256).Hash -ine $backup.backup.sha256){throw 'Runtime encrypted backup integrity mismatch.'}
        $afterBackup=Get-PosRuntimeFinancialFingerprint $I $I.state.database
        if($finance.sha256 -cne $afterBackup.sha256){throw 'Business data changed during runtime backup.'}
        [void](Invoke-PosRuntimeAdvance $I $tx 'backup_verified' ([ordered]@{backup_sha256=$backup.backup.sha256;financial_digest=$finance.sha256;transaction=$tx;verified=$true}))
        $origin=Write-PosRuntimeEvidenceFile $work $versions
        try{$recheck=Invoke-PosRuntimeFixedPhp $I $tx 'pos-runtime-package.php' @('recheck',$I.root,(Join-Path $work 'catalog.json'),(Join-Path $work 'package.json'),[string]$schema,$origin)}finally{Remove-Item -LiteralPath $origin -Force}
        if($recheck.candidate.id -cne $begin.candidate.id -or $recheck.candidate.manifest_sha256 -cne $begin.candidate.manifest_sha256){throw 'Candidate authorization changed before runtime switch.'}
        if(($identity -join '|') -cne (@(Get-PosRuntimeStaticIdentity $I) -join '|')){throw 'Live application/connection configuration changed.'}
        $nativeHash=(Get-FileHash -LiteralPath (Join-Path $work 'native-swap.json') -Algorithm SHA256).Hash.ToLowerInvariant()
        [void](Invoke-PosRuntimeAdvance $I $tx 'switching' ([ordered]@{candidate_rechecked=$true;native_plan_sha256=$nativeHash;rollback_material_ready=$true;transaction=$tx}))
        Invoke-PosWebRuntimeSwap $I.root $tx forward
        [void](Invoke-PosNative -Exe $I.httpd -Arguments @('-f',$I.apache_config,'-t'))
        Start-Service -Name $I.state.apache_service
        Assert-PosRuntimeOwnedServices $I -Running
        [void](Test-PosRuntimeHttp $I -Locked)
        $observed=Get-PosWebRuntimeVersions $I;$financial=Get-PosRuntimeFinancialFingerprint $I $I.state.database
        if(($identity -join '|') -cne (@(Get-PosRuntimeStaticIdentity $I) -join '|')){throw 'Runtime changed the active app/configuration or LAN.'}
        [void](Invoke-PosRuntimeAdvance $I $tx 'switched_locked' ([ordered]@{financial_digest=$financial.sha256;http_ready=$true;runtime_versions=$observed;schema=(Get-PosRuntimeSchema $I $tx);service_identity_preserved=$true;services_ready=$true;transaction=$tx}))
        $v=Write-PosRuntimeEvidenceFile $work $observed
        try{[void](Invoke-PosRuntimeFixedPhp $I $tx 'pos-runtime-control.php' @('commit',$I.root,$tx,[string]$schema,$v))}finally{Remove-Item -LiteralPath $v -Force}
        $status=Invoke-PosRuntimeFixedPhp $I $tx 'pos-runtime-control.php' @('status',$I.root)
        Complete-PosWebRuntimeTraffic $I $tx $status
    }catch{
        $failure=$_
        # Retain the original phase before automatic recovery overwrites the
        # journal tail. No arguments, credentials, rows or raw command output.
        try{
            $phase='before_begin'
            if($tx){$events=@(Get-PosRuntimeJournalEvents (Join-Path $I.root ('control\runtime-work-'+$tx)));if($events.Count){$phase=([IO.File]::ReadAllText($events[-1].FullName)|ConvertFrom-Json).state}}
            $safe=([string]$failure.Exception.Message -replace '(?i)[a-f0-9]{32,}','[redacted]' -replace '(?i)(password|secret|token|authorization|cookie|key)\s*[=:]\s*\S+','$1=[redacted]') -replace '([\x22\x27]).*?\1','[quoted]'
            [IO.File]::AppendAllText($I.log,([DateTime]::UtcNow.ToString('o')+" runtime failure phase=$phase message=$safe location=$($failure.InvocationInfo.ScriptLineNumber)" + [Environment]::NewLine),[Text.UTF8Encoding]::new($false))
        }catch{}
        if($tx -and (Test-Path -LiteralPath $pending) -and -not $Recover){
            try{
                $recovered=Repair-PosWebRuntime $I $tx
                if($recovered.state -eq 'aborted'){throw "Runtime update safely reverted: $($failure.Exception.Message)"}
                return $recovered
            }catch{
                if(Test-Path -LiteralPath $pending){
                    $recoveryFailure=$_
                    try{$safe=([string]$recoveryFailure.Exception.Message -replace '(?i)[a-f0-9]{32,}','[redacted]' -replace '(?i)(password|secret|token|authorization|cookie|key)\s*[=:]\s*\S+','$1=[redacted]') -replace '([\x22\x27]).*?\1','[quoted]'
                        [IO.File]::AppendAllText($I.log,([DateTime]::UtcNow.ToString('o')+" runtime automatic recovery failure message=$safe location=$($recoveryFailure.InvocationInfo.ScriptLineNumber)" + [Environment]::NewLine),[Text.UTF8Encoding]::new($false))
                    }catch{}
                    throw 'Runtime operation interrupted. Preserve gate and run RuntimeRecover; never reinstall or clear the journal.'
                };throw
            }
        }
        throw $failure
    }finally{$lease.Dispose()}
}

function Get-PosMariaLogicalProof([object]$I,[string]$Client=''){
    if(-not $Client){$Client=$I.client}
    $tool=Join-Path $I.root 'bootstrap\pos-db-fingerprint.php';[void](Assert-PosRuntimeRegular $tool)
    $logical=(Invoke-PosNative -Exe $I.php -Arguments @('-c',$I.php_ini,$tool,$Client,$I.root_client,$I.state.database) -TimeoutSeconds 1800 -LogFile $I.log).Output|ConvertFrom-Json
    $grants=(Invoke-PosNative -Exe $I.php -Arguments @('-c',$I.php_ini,$tool,$Client,$I.root_client,$I.state.database,'privileges') -TimeoutSeconds 1800 -LogFile $I.log).Output|ConvertFrom-Json
    [pscustomobject]@{logical=$logical;privileges=$grants}
}
function Invoke-PosMariaCopiedApplicationProbe([object]$I,[string]$Manager,[string]$Transaction,[int]$CandidatePort){
    $work=Join-Path $I.root ('control\runtime-work-'+$Transaction);Assert-PosRuntimeAdminPath $work
    $scratch=Join-Path $work 'application-probe'
    if(Test-Path -LiteralPath $scratch){throw 'Existing private application probe needs recovery.'}
    $listener=[Net.Sockets.TcpListener]::new([Net.IPAddress]::Loopback,0);$listener.Start();$port=([Net.IPEndPoint]$listener.LocalEndpoint).Port;$listener.Stop()
    if($port -eq $CandidatePort){throw 'Engine probe ports overlap.'}
    $tool=Join-Path $Manager 'pos-candidate.php'
    $plan=(Invoke-PosNative -Exe $I.php -Arguments @('-c',$I.php_ini,$tool,'runtime-probe-config',$I.root,$I.state.release,[string]$port,$Transaction,'') -LogFile $I.log).Output|ConvertFrom-Json
    if($plan.scratch.Replace('/','\') -cne $scratch){throw 'Unexpected engine application probe root.'}
    [void][IO.Directory]::CreateDirectory($scratch)
    foreach($name in @('app-config','php-config','media')){[void][IO.Directory]::CreateDirectory((Join-Path $scratch $name))}
    $process=$null;$oldPath=$env:PATH;$oldPhprc=$env:PHPRC;$oldScan=$env:PHP_INI_SCAN_DIR;$oldEnv=$env:OSPOS_ENV_DIR
    try{
        Copy-PosRuntimeProbeApplication (Join-Path $I.root ('releases\'+$I.state.release)) (Join-Path $scratch 'app')
        $envProof=(Invoke-PosNative -Exe $I.php -Arguments @('-c',$I.php_ini,$tool,'engine-probe-env',$I.root,$Transaction,$I.state.database,[string]$CandidatePort,[string]$port) -LogFile $I.log).Output|ConvertFrom-Json
        if(-not $envProof.isolated -or $envProof.database_port -ne $CandidatePort -or $envProof.database -cne $I.state.database){throw 'Engine probe database endpoint differs.'}
        [IO.File]::WriteAllText((Join-Path $scratch 'php-config\php.ini'),[string]$plan.php_ini,[Text.UTF8Encoding]::new($false))
        $conf=Join-Path $scratch 'httpd.conf';[IO.File]::WriteAllText($conf,[string]$plan.apache,[Text.UTF8Encoding]::new($false))
        $env:PATH=(Join-Path $I.root 'runtime\php')+';'+(Join-Path $I.root 'runtime\apache\bin')+';'+$env:SystemRoot+'\System32;'+$env:SystemRoot
        $env:PHPRC=Join-Path $scratch 'php-config';$env:PHP_INI_SCAN_DIR='';$env:OSPOS_ENV_DIR=Join-Path $scratch 'app-config'
        [void](Invoke-PosNative -Exe $I.httpd -Arguments @('-f',$conf,'-t') -WorkingDirectory $scratch -LogFile $I.log)
        $start=[Diagnostics.ProcessStartInfo]::new();$start.FileName=$I.httpd;$start.Arguments=(@('-X','-f',$conf)|ForEach-Object{ConvertTo-PosNativeArgument $_}) -join ' ';$start.UseShellExecute=$false;$start.CreateNoWindow=$true;$start.WorkingDirectory=$scratch
        $process=[Diagnostics.Process]::Start($start);$healthy=$false
        for($n=0;$n -lt 45;$n++){
            if($process.HasExited){throw 'Isolated engine POS process exited.'}
            try{
                $request=[Net.HttpWebRequest]::Create("http://127.0.0.1:$port/login");$request.Proxy=$null;$request.Timeout=3000;$request.ReadWriteTimeout=3000;$request.AllowAutoRedirect=$false
                $res=$request.GetResponse()
                try{$reader=[IO.StreamReader]::new($res.GetResponseStream());try{$body=$reader.ReadToEnd();$healthy=[int]$res.StatusCode -eq 200 -and $body -match 'login-form'}finally{$reader.Dispose()}}finally{$res.Dispose()}
                if($healthy){break}
            }catch{}
            Start-Sleep -Milliseconds 500
        }
        if(-not $healthy){throw 'Copied POS cannot connect to upgraded isolated MariaDB.'}
        $bound=@(Get-NetTCPConnection -State Listen -LocalPort $port)
        if($bound.Count -ne 1 -or $bound[0].LocalAddress -cne '127.0.0.1' -or $bound[0].OwningProcess -ne $process.Id){throw 'Engine application probe listener differs.'}
        [pscustomobject]@{isolated=$true;http_ready=$true}
    }finally{
        if($process){try{if(-not $process.HasExited){$process.Kill();[void]$process.WaitForExit(10000)}}finally{$process.Dispose()}}
        $env:PATH=$oldPath;$env:PHPRC=$oldPhprc;$env:PHP_INI_SCAN_DIR=$oldScan;$env:OSPOS_ENV_DIR=$oldEnv
        [void](Get-PosRuntimeDirectoryBytes $scratch);Remove-Item -LiteralPath $scratch -Recurse -Force
    }
}
function Stop-PosMariaOwnedEngine([object]$I){
    Assert-PosRuntimeOwnedServices $I
    Set-Service -Name $I.state.mariadb_service -StartupType Manual
    $svc=Get-Service -Name $I.state.mariadb_service
    if($svc.Status -ne 'Stopped'){Stop-Service -Name $I.state.mariadb_service}
    if((Get-Service -Name $I.state.mariadb_service).Status -ne 'Stopped'){throw 'Owned MariaDB did not stop.'}
}
function Start-PosMariaOwnedEngine([object]$I,[string]$ExpectedVersion){
    Assert-PosRuntimeOwnedServices $I
    if((Get-Service -Name $I.state.mariadb_service).Status -ne 'Running'){Start-Service -Name $I.state.mariadb_service}
    $ready=$false
    for($n=0;$n -lt 45;$n++){
        try{$v=Invoke-PosSql $I 'SELECT VERSION();';if($v -match ('^'+[regex]::Escape($ExpectedVersion)+'-MariaDB')){$ready=$true;break}}catch{}
        Start-Sleep -Milliseconds 500
    }
    if(-not $ready){throw 'Owned MariaDB server is not healthy at expected version.'}
}
function Stop-PosInterruptedMariaProbe([object]$I,[string]$Transaction){
    $work=Join-Path $I.root ('control\runtime-work-'+$Transaction)
    $conf=Join-Path $work 'maria-probe\candidate.ini';$server=Join-Path $work 'native-candidates\mariadb\bin\mariadbd.exe'
    $httpConf=Join-Path $work 'application-probe\httpd.conf'
    # Only the exact transaction's executable and config are eligible.
    foreach($p in Get-CimInstance Win32_Process -Filter "Name='httpd.exe'"){
        if($p.ExecutablePath -ieq $I.httpd -and ([string]$p.CommandLine).Replace('/','\') -like "*$httpConf*"){Stop-Process -Id $p.ProcessId -Force;Wait-Process -Id $p.ProcessId -Timeout 30 -ErrorAction SilentlyContinue}
    }
    foreach($p in Get-CimInstance Win32_Process -Filter "Name='mariadbd.exe'"){
        if($p.ExecutablePath -ieq $server -and ([string]$p.CommandLine).Replace('/','\') -like "*$conf*"){Stop-Process -Id $p.ProcessId -Force;Wait-Process -Id $p.ProcessId -Timeout 30 -ErrorAction SilentlyContinue}
    }
    $appScratch=Join-Path $work 'application-probe';if(Test-Path -LiteralPath $appScratch){[void](Get-PosRuntimeDirectoryBytes $appScratch);Remove-Item -LiteralPath $appScratch -Recurse -Force}
    $cred=Join-Path $work 'maria-probe\candidate-client.ini';if(Test-Path -LiteralPath $cred){[void](Assert-PosRuntimeRegular $cred);Remove-Item -LiteralPath $cred -Force}
}
function Repair-PosMariaRuntime([object]$I,[string]$Transaction){
    $status=Invoke-PosRuntimeFixedPhp $I $Transaction 'pos-runtime-control.php' @('status',$I.root)
    if($status.transaction -cne $Transaction -or -not $status.components.PSObject.Properties['mariadb']){throw 'Unexpected engine recovery transaction.'}
    $work=Join-Path $I.root ('control\runtime-work-'+$Transaction)
    Stop-PosInterruptedMariaProbe $I $Transaction
    if($status.direction -eq 'postcommit'){
        # The data may already contain new sales; never move old engine data.
        Start-PosMariaOwnedEngine $I $status.target_versions.mariadb
        if($status.state -ne 'committed'){
            $tmp=Write-PosRuntimeEvidenceFile $work (Get-PosWebRuntimeVersions $I)
            try{[void](Invoke-PosRuntimeFixedPhp $I $Transaction 'pos-runtime-control.php' @('commit',$I.root,$Transaction,[string](Get-PosRuntimeSchema $I $Transaction),$tmp))}finally{Remove-Item -LiteralPath $tmp -Force}
            $status=Invoke-PosRuntimeFixedPhp $I $Transaction 'pos-runtime-control.php' @('status',$I.root)
        }
        Set-Service -Name $I.state.mariadb_service -StartupType Automatic
        return Complete-PosWebRuntimeTraffic $I $Transaction $status
    }
    if($status.state -eq 'aborted'){
        Start-PosMariaOwnedEngine $I $status.original_versions.mariadb
        Set-Service -Name $I.state.mariadb_service -StartupType Automatic
        return Complete-PosWebRuntimeTraffic $I $Transaction $status
    }
    if($status.state -notin @('rollback_pending','rolled_back_locked')){
        [void](Invoke-PosRuntimeAdvance $I $Transaction 'rollback_pending' ([ordered]@{reason='interrupted';transaction=$Transaction}))
        $status=Invoke-PosRuntimeFixedPhp $I $Transaction 'pos-runtime-control.php' @('status',$I.root)
    }
    $gateExists=Test-Path -LiteralPath $I.gate
    if($gateExists){
        $gate=[IO.File]::ReadAllText($I.gate)|ConvertFrom-Json;if($gate.transaction -cne $Transaction){throw 'Engine recovery does not own gate.'}
        Set-Service -Name $I.state.apache_service -StartupType Manual
        Stop-Service -Name $I.state.apache_service
        $originalStart=Join-Path $work 'native-db-original-starting.json'
        if($status.state -ne 'rolled_back_locked' -and (Test-Path -LiteralPath (Join-Path $work 'evidence-switching.json')) -and -not(Test-Path -LiteralPath $originalStart)){
            Stop-PosMariaOwnedEngine $I
            Invoke-PosMariaRuntimeSwap $I $Transaction rollback
            # Once the old database is about to run again, its mutable data
            # cannot be swapped by any later recovery attempt.
            Write-PosLanRecord $originalStart @{transaction=$Transaction;restored=$true}
        }elseif(Test-Path -LiteralPath $originalStart){
            $original=[IO.File]::ReadAllText($originalStart)|ConvertFrom-Json
            if($original.transaction -cne $Transaction -or -not $original.restored){throw 'Original engine start proof differs.'}
        }
        Start-PosMariaOwnedEngine $I $status.original_versions.mariadb
        [void](Invoke-PosNative -Exe $I.httpd -Arguments @('-f',$I.apache_config,'-t') -LogFile $I.log)
        Start-Service -Name $I.state.apache_service
        [void](Test-PosRuntimeHttp $I -Locked)
    }else{Assert-PosRuntimeOwnedServices $I -Running;[void](Test-PosRuntimeHttp $I)}
    $finance=Get-PosMariaLogicalProof $I
    if($status.state -ne 'rolled_back_locked'){
        [void](Invoke-PosRuntimeAdvance $I $Transaction 'rolled_back_locked' ([ordered]@{financial_digest=$finance.logical.sha256;http_ready=$true;privileges_digest=$finance.privileges.sha256;runtime_versions=(Get-PosWebRuntimeVersions $I);schema=(Get-PosRuntimeSchema $I $Transaction);schema_digest=$finance.logical.schema_sha256;services_ready=$true;transaction=$Transaction}))
    }
    [void](Invoke-PosRuntimeFixedPhp $I $Transaction 'pos-runtime-control.php' @('abort',$I.root,$Transaction))
    $status=Invoke-PosRuntimeFixedPhp $I $Transaction 'pos-runtime-control.php' @('status',$I.root)
    Set-Service -Name $I.state.mariadb_service -StartupType Automatic
    Complete-PosWebRuntimeTraffic $I $Transaction $status
}
function Invoke-PosMariaRuntimeApply([object]$I,[string]$Manager,[string]$Delivery,[object]$Offer,[long]$Schema,[object]$Versions){
    $tx='';$control=Join-Path $I.root 'control';$pending=Join-Path $control 'runtime-pending.json'
    try{
        $space=Get-PosRuntimeFreeSpaceEstimate $I ([long]$Offer.expanded_bytes) 0 -Maria
        if(-not $space.sufficient){throw "Insufficient engine disk space: required $($space.required_bytes), available $($space.available_bytes), shortfall $($space.shortfall_bytes) bytes."}
        if((Get-PosOpenShiftCount $I) -ne 0){throw 'Cash shifts are open; close all before database engine maintenance.'}
        $tmp=Write-PosRuntimeEvidenceFile $control $Versions
        try{$begin=Invoke-PosRuntimeFixedPhp $I '' 'pos-runtime-control.php' @('begin',$I.root,$Delivery,[string]$Schema,$tmp)}finally{Remove-Item -LiteralPath $tmp -Force}
        $tx=[string]$begin.transaction;$work=Join-Path $control ('runtime-work-'+$tx)
        [void](Initialize-PosMariaRuntimeBinaries $I $tx)
        $static=@(Get-PosRuntimeStaticIdentity $I)
        $space=Get-PosRuntimeFreeSpaceEstimate $I ([long]$Offer.expanded_bytes) 0 -Maria
        if(-not $space.sufficient){throw "Insufficient engine disk space before maintenance: $($space.shortfall_bytes) bytes."}
        Close-PosForMaintenance $I $tx
        [void](Invoke-PosRuntimeAdvance $I $tx 'maintenance_closed' ([ordered]@{open_shifts=0;transaction=$tx;web_stopped=$true}))
        $finance=Get-PosMariaLogicalProof $I
        $backup=New-PosMaintenanceBackup $I $work $Manager
        if(-not $backup.backup.integrity_verified -or (Get-FileHash -LiteralPath $backup.backup.backup -Algorithm SHA256).Hash -ine $backup.backup.sha256){throw 'Engine encrypted backup failed verification.'}
        $after=Get-PosMariaLogicalProof $I
        if($finance.logical.sha256 -cne $after.logical.sha256 -or $finance.privileges.sha256 -cne $after.privileges.sha256){throw 'Source database changed during engine backup.'}
        [void](Invoke-PosRuntimeAdvance $I $tx 'backup_verified' ([ordered]@{backup_sha256=$backup.backup.sha256;financial_digest=$finance.logical.sha256;privileges_digest=$finance.privileges.sha256;schema_digest=$finance.logical.schema_sha256;transaction=$tx;verified=$true}))
        Stop-PosMariaOwnedEngine $I
        [void](New-PosMariaColdCandidate $I $tx)
        $probe=Invoke-PosMariaIsolatedUpgrade $I $Manager $tx $begin.target_versions.mariadb $finance.logical $finance.privileges {param($probeI,$probeManager,$probeTx,$candidatePort) Invoke-PosMariaCopiedApplicationProbe $probeI $probeManager $probeTx $candidatePort}
        $version=[ordered]@{apache=$Versions.apache;mariadb=$probe.version;php=$Versions.php;vc=$Versions.vc}
        [void](Invoke-PosRuntimeAdvance $I $tx 'probe_verified' ([ordered]@{candidate_clean_shutdown=$probe.clean_shutdown;database_isolated=$probe.isolated;financial_digest=$probe.logical_sha256;http_ready=$probe.http_ready;isolated=$true;manifest_sha256=$begin.candidate.manifest_sha256;privileges_digest=$probe.privileges_sha256;runtime_versions=$version;schema_digest=$probe.schema_sha256;transaction=$tx}))
        [void](Initialize-PosMariaNativeSwapPlan $I $tx)
        $tmp=Write-PosRuntimeEvidenceFile $work $Versions
        try{$recheck=Invoke-PosRuntimeFixedPhp $I $tx 'pos-runtime-package.php' @('recheck',$I.root,(Join-Path $work 'catalog.json'),(Join-Path $work 'package.json'),[string]$Schema,$tmp)}finally{Remove-Item -LiteralPath $tmp -Force}
        if($recheck.candidate.id -cne $begin.candidate.id -or $recheck.candidate.manifest_sha256 -cne $begin.candidate.manifest_sha256 -or ($static -join '|') -cne (@(Get-PosRuntimeStaticIdentity $I) -join '|')){throw 'Engine candidate authorization or active configuration changed.'}
        $planHash=(Get-FileHash -LiteralPath (Join-Path $work 'native-swap.json') -Algorithm SHA256).Hash.ToLowerInvariant()
        [void](Invoke-PosRuntimeAdvance $I $tx 'switching' ([ordered]@{candidate_rechecked=$true;native_plan_sha256=$planHash;rollback_material_ready=$true;transaction=$tx}))
        Invoke-PosMariaRuntimeSwap $I $tx forward
        Confirm-PosMariaNativeCandidateStart $I $tx
        Start-PosMariaOwnedEngine $I $begin.target_versions.mariadb
        Start-Service -Name $I.state.apache_service;Assert-PosRuntimeOwnedServices $I -Running
        [void](Test-PosRuntimeHttp $I -Locked)
        $oldClient=Join-Path $work 'native-retained\mariadb\bin\mariadb.exe'
        $verify=Get-PosMariaLogicalProof $I $oldClient
        $observed=Get-PosWebRuntimeVersions $I
        if(($static -join '|') -cne (@(Get-PosRuntimeStaticIdentity $I) -join '|')){throw 'Engine configuration changed during activation.'}
        [void](Invoke-PosRuntimeAdvance $I $tx 'switched_locked' ([ordered]@{financial_digest=$verify.logical.sha256;http_ready=$true;privileges_digest=$verify.privileges.sha256;runtime_versions=$observed;schema=(Get-PosRuntimeSchema $I $tx);schema_digest=$verify.logical.schema_sha256;service_identity_preserved=$true;services_ready=$true;transaction=$tx}))
        $tmp=Write-PosRuntimeEvidenceFile $work $observed
        try{[void](Invoke-PosRuntimeFixedPhp $I $tx 'pos-runtime-control.php' @('commit',$I.root,$tx,[string]$Schema,$tmp))}finally{Remove-Item -LiteralPath $tmp -Force}
        $status=Invoke-PosRuntimeFixedPhp $I $tx 'pos-runtime-control.php' @('status',$I.root)
        Set-Service -Name $I.state.mariadb_service -StartupType Automatic
        Complete-PosWebRuntimeTraffic $I $tx $status
    }catch{
        $failure=$_
        if($tx -and (Test-Path -LiteralPath $pending)){
            try{$recovered=Repair-PosMariaRuntime $I $tx;if($recovered.state -eq 'aborted'){throw "Engine update safely reverted: $($failure.Exception.Message)"};return $recovered}
            catch{if(Test-Path -LiteralPath $pending){throw 'MariaDB runtime operation interrupted. Preserve gate and run RuntimeRecover; do not reinstall or restore over live data.'};throw}
        }
        throw $failure
    }
}

function Get-PosVcBootIdentity {
    $boot=(Get-CimInstance Win32_OperatingSystem).LastBootUpTime
    if(-not $boot){throw 'Cannot measure current Windows boot identity.'}
    $sha=[Security.Cryptography.SHA256]::Create()
    try{([BitConverter]::ToString($sha.ComputeHash([Text.Encoding]::UTF8.GetBytes($boot.ToUniversalTime().ToString('o'))))).Replace('-','').ToLowerInvariant()}finally{$sha.Dispose()}
}
function Get-PosVcCapacity([object]$I,[long]$ExpandedBytes,[long]$TransportBytes=0){
    if($ExpandedBytes -lt 1 -or $ExpandedBytes -gt 100MB -or $TransportBytes -lt 0 -or $TransportBytes -gt 2GB){throw 'Reviewed prerequisite package size exceeds supported bound.'}
    $pos=[IO.DriveInfo]::new([IO.Path]::GetPathRoot($I.root));$system=[IO.DriveInfo]::new([IO.Path]::GetPathRoot($env:SystemRoot))
    $posNeed=[long](2*$ExpandedBytes+128MB+$TransportBytes);$osNeed=[long](512MB)
    if($pos.Name -ieq $system.Name){$posNeed+=$osNeed;$osNeed=0}
    $posFree=[long]$pos.AvailableFreeSpace;$osFree=[long]$system.AvailableFreeSpace
    [pscustomobject]@{drive=$pos.Name;required_bytes=$posNeed;available_bytes=$posFree;shortfall_bytes=[long][Math]::Max([long]0,($posNeed-$posFree));system_drive=$system.Name;system_required_bytes=$osNeed;system_available_bytes=$osFree;system_shortfall_bytes=[long][Math]::Max([long]0,($osNeed-$osFree));sufficient=$posFree -ge $posNeed -and $osFree -ge $osNeed}
}
function Invoke-PosVcRuntimeAdapter([object]$I,[string]$Delivery,[switch]$Recover,[switch]$Preview){
    $boot=Get-PosVcBootIdentity;$versions=Get-PosWebRuntimeVersions $I -AllowMissingVc
    $control=Join-Path $I.root 'control';$pending=Join-Path $control 'runtime-pending.json';$tx=''
    if($Recover){
        $p=[IO.File]::ReadAllText($pending)|ConvertFrom-Json
        if($p.kind -cne 'vc' -or $p.transaction -cnotmatch '^[a-f0-9]{32}$'){throw 'Invalid VC recovery marker.'}
        $tx=$p.transaction;$status=Invoke-PosRuntimeFixedPhp $I $tx 'pos-vc-runtime-control.php' @('status',$I.root)
        if($status.state -eq 'restart_required' -and $status.boot_id -ceq $boot){return [pscustomobject]@{state='restart_required';transaction=$tx;active=$false;message='Restart Windows manually before completing the prerequisite update.'}}
    }else{
        $schema=Get-PosRuntimeSchema $I;$v=Write-PosRuntimeEvidenceFile $control $versions
        try{$offer=Invoke-PosRuntimeFixedPhp $I '' 'pos-vc-runtime-control.php' @('preview',$I.root,$Delivery,[string]$schema,$v)}finally{Remove-Item -LiteralPath $v -Force}
        $space=Get-PosVcCapacity $I ([long]$offer.expanded_bytes)
        if($Preview){return [pscustomobject]@{state='runtime_offer';version=$offer.version;components=$offer.components;archive_bytes=$offer.archive_bytes;expanded_bytes=$offer.expanded_bytes;space=$space;active=$false}}
        if(-not $space.sufficient){throw 'Insufficient disk space for Microsoft prerequisite staging or system servicing.'}
        $v=Write-PosRuntimeEvidenceFile $control $versions
        try{$prepared=Invoke-PosRuntimeFixedPhp $I '' 'pos-vc-runtime-control.php' @('begin',$I.root,$Delivery,[string]$schema,$v,$boot)}finally{Remove-Item -LiteralPath $v -Force}
        $tx=$prepared.transaction;$p=[IO.File]::ReadAllText($pending)|ConvertFrom-Json
    }
    $work=Join-Path $control ('runtime-work-'+$tx);Assert-PosRuntimeAdminPath $work
    $stage=Join-Path $control ('runtime-candidates\'+$p.candidate_id);Assert-PosRuntimeAdminPath $stage
    $prereq=Get-PosVcTrustedPrerequisite $stage $p.manifest_sha256 -RuntimeCandidate
    if($prereq.required.ToString() -cne $p.target){throw 'Reviewed VC target differs.'}
    $installed=Get-PosVcInstalledVersion
    $action=Get-PosVcAction $installed $prereq.required (Test-PosVcDlls $prereq.required)
    if($Recover -and $action -eq 'skip' -and $status.state -ceq 'installing' -and $boot -ceq $p.boot_id -and -not(Test-Path -LiteralPath (Join-Path $work 'vc-install-completed.json'))){return [pscustomobject]@{state='restart_required';transaction=$tx;active=$false;message='Prerequisite process outcome was interrupted; restart before completing verification.'}}
    if($action -ne 'skip'){
        if($action -eq 'newer_repair_required'){throw 'Newer Microsoft runtime must be repaired without downgrade.'}
        if($Recover -and $boot -cne $p.boot_id){throw 'After reboot the prerequisite remains unusable; protected diagnostic review required. Do not downgrade or reinstall POS.'}
        if((Get-PosOpenShiftCount $I) -ne 0){throw 'Close cash shifts before applying a shared Microsoft prerequisite.'}
        $total=[long](Get-PosRuntimeDirectoryBytes $stage);$space=Get-PosVcCapacity $I $total
        if(-not $space.sufficient){throw 'Insufficient disk space before prerequisite execution.'}
        [void](Invoke-PosRuntimeFixedPhp $I $tx 'pos-vc-runtime-control.php' @('installing',$I.root,$tx,$boot))
        $result=Invoke-PosVcVerifiedUpgrade $prereq $work
        if($result.state -ceq 'restart_required'){
            return Invoke-PosRuntimeFixedPhp $I $tx 'pos-vc-runtime-control.php' @('restart',$I.root,$tx,[string]$result.exit_code,$boot)
        }
        [void](Invoke-PosRuntimeFixedPhp $I $tx 'pos-vc-runtime-control.php' @('installed',$I.root,$tx,[string]$result.exit_code,$boot))
    }
    # Compatible shared runtime may be newer than the reviewed minimum; do
    # not run an older redistributable or stop either POS service.
    Assert-PosRuntimeOwnedServices $I -Running;[void](Test-PosRuntimeHttp $I)
    $versions=Get-PosWebRuntimeVersions $I
    $v=Write-PosRuntimeEvidenceFile $work $versions
    try{Invoke-PosRuntimeFixedPhp $I $tx 'pos-vc-runtime-control.php' @('complete',$I.root,$tx,$v,$boot,$(if(Test-PosVcDlls $prereq.required){'1'}else{'0'}),'1')}finally{Remove-Item -LiteralPath $v -Force}
}

# Retention is explicit administration, never an automatic response to low disk.
# The PHP inventory authenticates the complete terminal journal. All deletion
# targets below are fixed, retired children of that transaction directory only.
function Get-PosRetentionAsset([string]$Work,[object]$Asset){
    $relative=[string]$Asset.relative
    if($relative -cnotin @('native-retained/apache','native-retained/php','native-retained/mariadb','native-retained-data/mariadb','recovery-php') -or $Asset.sha256 -cnotmatch '^[a-f0-9]{64}$'){throw 'Unrecognized retained runtime asset.'}
    $expectedKind=if($relative -in @('native-retained/mariadb','native-retained-data/mariadb')){'maria'}else{'web'}
    if($Asset.kind -cne $expectedKind){throw 'Retired asset digest kind differs.'}
    $path=Join-Path $Work $relative.Replace('/','\')
    [void](Assert-PosRuntimeRegular $Work -Directory)
    if($relative.Contains('/')){[void](Assert-PosRuntimeRegular (Split-Path -Parent $path) -Directory)}
    $path
}
function Get-PosRetentionTreeDigest([string]$Path,[string]$Kind){
    if($Kind -ceq 'maria'){return (Get-PosMariaTreeDigest $Path).sha256}
    Get-PosRuntimeTreeDigest $Path
}
function Remove-PosRetainedRuntimeAssets([string]$Work,[object]$Record,[switch]$Confirm){
    if(-not $Confirm -or -not $Record.eligible -or $Record.transaction -cnotmatch '^[a-f0-9]{32}$' -or (Split-Path -Leaf $Work) -cne ('runtime-work-'+$Record.transaction) -or $Record.backup_sha256 -cnotmatch '^[a-f0-9]{64}$'){throw 'Explicit eligible runtime retention confirmation required.'}
    $assets=@($Record.assets)
    if(-not $assets.Count -or $assets.Count -gt 4 -or @($assets.relative|Sort-Object -Unique).Count -ne $assets.Count){throw 'Invalid retained runtime asset inventory.'}
    $intent=Join-Path $Work 'retention-intent.json';$done=Join-Path $Work 'retention-completed.json'
    $identity=[ordered]@{transaction=$Record.transaction;sequence=$Record.sequence;backup_sha256=$Record.backup_sha256;assets=$assets}
    $raw=ConvertTo-Json -InputObject $identity -Depth 7 -Compress
    $resume=Test-Path -LiteralPath $intent
    if($resume){[void](Assert-PosRuntimeRegular $intent);if([IO.File]::ReadAllText($intent) -cne $raw){throw 'Previous retention authorization differs.'}}
    if(Test-Path -LiteralPath $done){
        [void](Assert-PosRuntimeRegular $done)
        if(-not $resume -or [IO.File]::ReadAllText($done) -cne $raw){throw 'Retention completion proof differs.'}
        foreach($n in 0..($assets.Count-1)){if((Test-Path -LiteralPath (Get-PosRetentionAsset $Work $assets[$n])) -or (Test-Path -LiteralPath (Join-Path $Work ('retention-trash-'+$n)))){throw 'Completed retention assets reappeared.'}}
        return [pscustomobject]@{state='already_removed';transaction=$Record.transaction;active_changed=$false}
    }
    # Preflight every asset before the first intent/rename. A resumed operation
    # accepts already absent assets, but never removes a changed quarantine.
    for($n=0;$n -lt $assets.Count;$n++){
        $a=$assets[$n];$source=Get-PosRetentionAsset $Work $a;$trash=Join-Path $Work ('retention-trash-'+$n)
        $sourceExists=Test-Path -LiteralPath $source;$trashExists=Test-Path -LiteralPath $trash
        if(($sourceExists -and $trashExists) -or (-not $resume -and (-not $sourceExists -or $trashExists))){throw 'Retired generation placement ambiguous.'}
        if($sourceExists -and (Get-PosRetentionTreeDigest $source $a.kind) -cne $a.sha256){throw 'Retired generation fingerprint differs.'}
        if($trashExists -and (Get-PosRetentionTreeDigest $trash $a.kind) -cne $a.sha256){throw 'Incomplete quarantined cleanup requires manual review; live store is untouched.'}
    }
    if(-not $resume){
        $f=[IO.File]::Open($intent,[IO.FileMode]::CreateNew,[IO.FileAccess]::Write,[IO.FileShare]::None)
        try{$b=[Text.UTF8Encoding]::new($false).GetBytes($raw);$f.Write($b,0,$b.Length);$f.Flush($true)}finally{$f.Dispose()}
    }
    for($n=0;$n -lt $assets.Count;$n++){
        $a=$assets[$n];$source=Get-PosRetentionAsset $Work $a;$trash=Join-Path $Work ('retention-trash-'+$n)
        if(Test-Path -LiteralPath $source){
            if((Get-PosRetentionTreeDigest $source $a.kind) -cne $a.sha256 -or (Test-Path -LiteralPath $trash)){throw 'Retired generation changed before quarantine.'}
            [IO.Directory]::Move($source,$trash)
        }
        if(Test-Path -LiteralPath $trash){
            if((Get-PosRetentionTreeDigest $trash $a.kind) -cne $a.sha256){throw 'Quarantine fingerprint differs.'}
            Remove-Item -LiteralPath $trash -Recurse -Force
            if(Test-Path -LiteralPath $trash){throw 'Retirement cleanup incomplete; explicit review required.'}
        }
    }
    $f=[IO.File]::Open($done,[IO.FileMode]::CreateNew,[IO.FileAccess]::Write,[IO.FileShare]::None)
    try{$b=[Text.UTF8Encoding]::new($false).GetBytes($raw);$f.Write($b,0,$b.Length);$f.Flush($true)}finally{$f.Dispose()}
    [pscustomobject]@{state='removed_retired_generation';transaction=$Record.transaction;active_changed=$false}
}
function Invoke-PosRuntimeRetention([object]$I,[string]$Manager,[int]$Days=30,[string]$Transaction='',[string]$BackupFile='',[switch]$Confirmed,[switch]$OfflineCopyConfirmed){
    $lease=[IO.File]::Open((Join-Path $I.root 'control\.update-operation.lock'),[IO.FileMode]::OpenOrCreate,[IO.FileAccess]::ReadWrite,[IO.FileShare]::None)
    try{
        $inventory=Invoke-PosRuntimeFixedPhp $I '' 'pos-runtime-control.php' @('retention',$I.root,[string]$Days)
        if(-not $Transaction){if($Confirmed -or $BackupFile -or $OfflineCopyConfirmed){throw 'Select one exact eligible transaction before confirming.'};return $inventory}
        if(-not $Confirmed -or -not $OfflineCopyConfirmed -or -not $BackupFile -or $Transaction -cnotmatch '^[a-f0-9]{32}$'){throw 'Explicit transaction, verified backup and independent offline copy confirmation required.'}
        $records=@($inventory.records|Where-Object{$_.transaction -ceq $Transaction})
        if($records.Count -ne 1 -or -not $records[0].eligible){throw 'Runtime generation is protected by retention period or the latest component rollback.'}
        $record=$records[0]
        # The operator must present the exact pre-update backup in protected
        # backup storage, not an arbitrary path supplied by the network.
        $backupRoot=Join-Path $I.root 'backups';Assert-PosRuntimeAdminPath $backupRoot
        $file=Assert-PosRuntimeRegular $BackupFile
        if($file.Directory.FullName -cne $backupRoot -or $file.Extension -cne '.posbackup' -or (Get-FileHash -LiteralPath $file.FullName -Algorithm SHA256).Hash -ine $record.backup_sha256){throw 'Exact verified pre-update encrypted backup required.'}
        $work=Join-Path $I.root ('control\runtime-work-'+$Transaction);Assert-PosRuntimeAdminPath $work
        # Authenticate the exact backup and every uncompressed byte by streams.
        # The verification adapter reserves 2 GiB of free space and never
        # extracts database/configuration plaintext to a second directory.
        $proof=(Invoke-PosNative -Exe $I.php -Arguments @('-c',$I.php_ini,(Join-Path $Manager 'pos-full-backup.php'),'verify-retention',$file.FullName,$I.key,$work) -TimeoutSeconds 1800 -LogFile $I.log).Output|ConvertFrom-Json
        if($proof.active_changed -ne $false -or -not $proof.integrity_verified -or $proof.restore_verified -or [int]$proof.files -lt 1 -or $proof.backup_sha256 -cne $record.backup_sha256 -or (Get-FileHash -LiteralPath $file.FullName -Algorithm SHA256).Hash -ine $record.backup_sha256){throw 'Encrypted backup re-verification failed.'}
        # Re-read the complete inventory after backup verification while still
        # under the maintenance lease; do not trust a stale preview.
        $latest=Invoke-PosRuntimeFixedPhp $I '' 'pos-runtime-control.php' @('retention',$I.root,[string]$Days)
        $candidate=@($latest.records|Where-Object{$_.transaction -ceq $Transaction})
        if($candidate.Count -ne 1 -or -not $candidate[0].eligible -or $candidate[0].backup_sha256 -cne $record.backup_sha256 -or (Get-FileHash -LiteralPath $file.FullName -Algorithm SHA256).Hash -ine $record.backup_sha256){throw 'Retention authorization changed during verification.'}
        Remove-PosRetainedRuntimeAssets $work $candidate[0] -Confirm
    }finally{$lease.Dispose()}
}

Export-ModuleMember -Function Get-PosApplicationNativeOffer,Get-PosApplicationSpaceBudget,Get-PosManagerNativeOffer,Get-PosManagerSpaceBudget,Invoke-PosRuntimeRetention,Initialize-PosWebRuntimeSwap,Get-PosWebRuntimeRecoveryPhp,Invoke-PosWebRuntimeSwap,Test-PosWebRuntimeSmoke,Get-PosRuntimeFinancialFingerprint,Get-PosRuntimeFreeSpaceEstimate,Invoke-PosRuntimeCandidateApplicationProbe,Invoke-PosWebRuntimeUpdate,Get-PosRuntimeMetadataOffer
