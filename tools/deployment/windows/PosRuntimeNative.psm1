#Requires -Version 5.1
Set-StrictMode -Version Latest
$ErrorActionPreference='Stop'
Import-Module (Join-Path $PSScriptRoot 'PosNative.psm1')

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
    $stage=Join-Path $control ('runtime-candidates\'+$p.candidate_id);Assert-PosRuntimeAdminPath $stage
    $runtime=Join-Path $root 'runtime';[void](Assert-PosRuntimeRegular $runtime -Directory)
    [pscustomobject]@{root=$root;work=$work;pending=$p;stage=$stage;runtime=$runtime;selected=$selected}
}
function Initialize-PosWebRuntimeSwap([string]$Root,[string]$Transaction){
    $x=Get-PosWebRuntimePaths $Root $Transaction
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
    $events=@(Get-ChildItem -LiteralPath $x.work -Filter '??????.json' -File|Sort-Object Name)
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
        $missing=@($extensions|Where-Object{$_ -notin $cli.extensions})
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
        $missing=@($extensions|Where-Object{$_ -notin $response.extensions})
        if($response.nonce -cne $nonce -or $response.version -cne $PhpVersion -or $response.sapi -cne 'apache2handler' -or -not $response.x64 -or -not $response.zts -or $missing.Count){throw ('PHP HTTP candidate mismatch: version={0}, sapi={1}, x64={2}, thread_safe={3}, missing={4}' -f $response.version,$response.sapi,$response.x64,$response.zts,($missing -join ','))}
        $bound=@(Get-NetTCPConnection -State Listen -LocalPort $port)
        if($bound.Count -ne 1 -or $bound[0].LocalAddress -cne '127.0.0.1' -or $bound[0].OwningProcess -ne $process.Id){throw 'Isolated web probe listener ownership differs.'}
        return [pscustomobject]@{apache=$ApacheVersion;php=$PhpVersion;x64=$true;thread_safe=$true;extensions=$extensions;loopback_http=$true;database_tested=$false}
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
Export-ModuleMember -Function Initialize-PosWebRuntimeSwap,Get-PosWebRuntimeRecoveryPhp,Invoke-PosWebRuntimeSwap,Test-PosWebRuntimeSmoke
