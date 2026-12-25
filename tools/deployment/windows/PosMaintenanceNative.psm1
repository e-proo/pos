#Requires -Version 5.1
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
Import-Module (Join-Path $PSScriptRoot 'PosNative.psm1')
Import-Module (Join-Path $PSScriptRoot 'PosLanNative.psm1')
function Get-PosMaintenanceInstall([string]$InstallRoot,[switch]$AllowPendingUpdate){
    $i=Get-PosLanInstall $InstallRoot -AllowPendingUpdate:$AllowPendingUpdate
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
        if($_.Exception.Response){$status=[int]$_.Exception.Response.StatusCode;$_.Exception.Response.Dispose();if($status -in @(400,401,404,409,429,503)){return [pscustomobject]@{status=$status;data=$null}}}
        throw 'Update gateway connection unavailable; POS remains local.'
    }catch{throw 'Invalid or unavailable gateway response.'}finally{[Array]::Clear($bytes,0,$bytes.Length);if($resp){$resp.Dispose()}}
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
    if($r.status -ne 200){throw 'Credential rotation incomplete; retry check or contact support.'}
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
        if($g.status -ne 201){throw 'Download authorization unavailable.'}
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
        }catch [Net.WebException]{if($_.Exception.Response){$_.Exception.Response.Dispose()};throw 'Download interrupted; retry to resume.'}
        finally{if($resp){$resp.Dispose()}}
    }
    Assert-PosGatewayPath $part
    if((Get-Item -LiteralPath $part).Length -ne $size -or (Get-FileHash -LiteralPath $part -Algorithm SHA256).Hash.ToLowerInvariant() -cne $sha){Remove-Item -LiteralPath $part -Force;throw 'Download digest mismatch; retry from the beginning.'}
    [IO.File]::Move($part,$target);Assert-PosGatewayPath $target;$target
}
function Invoke-PosGatewayMaintenance([object]$I,[string]$Manager,[string]$Action,[long]$Schema,[string]$Origin,[Security.SecureString]$Code,[int]$PackageIndex=0){
    if($Action -eq 'Enroll'){return Invoke-PosGatewayEnrollment $I.root $Origin $Code}
    if($Action -eq 'RotateCredential'){return Invoke-PosGatewayRotation $I.root}
    $identity=Resolve-PosGatewayIdentity $I.root (Read-PosGatewayIdentity $I.root)
    if(-not $identity){return [pscustomobject]@{state='not_connected';message='Update gateway is not configured. Import an approved signed package from offline media.'}}
    $result=Invoke-PosGatewayJson $identity.origin '/v1/private/check' $identity.token @{}
    if($result.status -ne 200){throw 'Update authorization unavailable; POS remains local.'}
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
        if(-not $e -or -not $z -or -not $files["p$n.manifest.json"] -or $p.visibility -cne 'private' -or $e.sha -cne $p.envelope_sha256 -or $z.sha -cne $p.archive_sha256 -or $z.bytes -ne $p.archive_bytes){throw 'Gateway files differ from signed catalog.'}
    }
    if($Action -eq 'Check'){return [pscustomobject]@{state='verified_catalog';version=$signed.version;packages=$signed.packages}}
    if($Action -ne 'Download' -or $PackageIndex -lt 0 -or $PackageIndex -ge @($signed.packages).Count){throw 'Invalid package selection.'}
    $p=@($signed.packages)[$PackageIndex]
    if($p.package_type -cne 'application'){throw 'Select an application update; manager/runtime packages use their independent approved paths.'}
    $folder=Join-Path $I.root ('control\gateway-cache\delivery-'+$p.envelope_sha256)
    if(-not(Test-Path -LiteralPath $folder)){[void](New-Item -ItemType Directory -Path $folder)};Assert-PosGatewayPath $folder
    $map=@{'catalog.json'=$catalog}
    $suffixes=@{'package.json'='package.json';'manifest.json'='manifest.json';'release.zip'='zip'}
    foreach($name in $suffixes.Keys){$map[$name]=Receive-PosGatewayFile $I.root $identity ([string]$offer.release) $files[('p'+$PackageIndex+'.'+$suffixes[$name])]}
    foreach($name in @('catalog.json','package.json','manifest.json','release.zip')){
        $dest=Join-Path $folder $name
        if(Test-Path -LiteralPath $dest){Assert-PosGatewayPath $dest;if((Get-FileHash -LiteralPath $dest).Hash -cne (Get-FileHash -LiteralPath $map[$name]).Hash){throw 'Previously downloaded delivery changed.'}}
        else{$tmp=Join-Path $folder ('.copy-'+[guid]::NewGuid().ToString('N'));try{[IO.File]::Copy($map[$name],$tmp,$false);Assert-PosGatewayPath $tmp;if((Get-FileHash -LiteralPath $tmp).Hash -cne (Get-FileHash -LiteralPath $map[$name]).Hash){throw 'Delivery copy changed.'};[IO.File]::Move($tmp,$dest);Assert-PosGatewayPath $dest}finally{if(Test-Path -LiteralPath $tmp){Remove-Item -LiteralPath $tmp -Force}}}
    }
    $prepared=(Invoke-PosNative -Exe $I.php -Arguments @('-c',$I.php_ini,$plan,'prepare',$I.root,$folder,[string]$Schema) -TimeoutSeconds 600).Output|ConvertFrom-Json
    [pscustomobject]@{state='verified_download';delivery=$folder;id=$prepared.id;active=$false}
}
Export-ModuleMember -Function Assert-PosGatewayPath,New-PosGatewayToken,Get-PosGatewayDigest,Test-PosGatewayOrigin,Write-PosGatewayIdentity,Read-PosGatewayIdentity,Invoke-PosGatewayEnrollment,Invoke-PosGatewayRotation,Receive-PosGatewayFile,Invoke-PosGatewayMaintenance
