#Requires -Version 5.1
#Requires -RunAsAdministrator
<# Fresh local installation only. Do not run on the shop until Windows acceptance is complete. #>
[CmdletBinding()]
param(
    [Parameter(Mandatory)][string]$RuntimeBundle,
    [Parameter(Mandatory)][ValidatePattern('^[a-fA-F0-9]{64}$')][string]$RuntimeManifestSha256,
    [Parameter(Mandatory)][string]$PackageDirectory,
    [Parameter(Mandatory)][string]$PublisherPublicKey,
    [Parameter(Mandatory)][ValidatePattern('^[a-fA-F0-9]{64}$')][string]$PublisherKeySha256,
    [string]$InstallRoot='C:\ProgramData\POS',
    [ValidateRange(1024,65535)][int]$HttpPort=8091,
    [ValidateRange(1024,65535)][int]$DatabasePort=3307,
    [ValidatePattern('^[A-Za-z][A-Za-z0-9_-]{0,24}$')][string]$ServicePrefix='POS',
    [Security.SecureString]$AdminPassword,
    [switch]$ConfirmFreshInstall
)
Set-StrictMode -Version Latest; $ErrorActionPreference='Stop'
Import-Module (Join-Path $PSScriptRoot 'PosNative.psm1') -Force
Import-Module (Join-Path $PSScriptRoot 'PosVcRuntime.psm1')
if (-not $ConfirmFreshInstall) { throw 'Explicit -ConfirmFreshInstall is required. Existing installations cannot be updated with this script.' }
if ($env:OS -ne 'Windows_NT' -or -not [Environment]::Is64BitOperatingSystem -or -not [Environment]::Is64BitProcess) { throw '64-bit native Windows is required.' }
$root=[IO.Path]::GetFullPath($InstallRoot).TrimEnd([char]'\')
if ($root -cnotmatch '^[A-Za-z]:\\[A-Za-z0-9_-]+(?:\\[A-Za-z0-9_-]+)*$' -or $root.Length -gt 90 -or (Test-Path -LiteralPath $root)) { throw 'Use a new, short, dedicated local directory. Existing directories will not be touched.' }
$parent=Get-Item -LiteralPath (Split-Path -Parent $root) -Force
while ($parent) {
    if (($parent.Attributes -band [IO.FileAttributes]::ReparsePoint) -ne 0) { throw 'Installation path cannot traverse a link or junction.' }
    $parent=$parent.Parent
}
$drive=[IO.DriveInfo]::new([IO.Path]::GetPathRoot($root))
if ($drive.DriveType -ne [IO.DriveType]::Fixed -or $drive.AvailableFreeSpace -lt 10GB) { throw 'A fixed local disk with at least 10 GiB free is required.' }
if ($HttpPort -eq $DatabasePort) { throw 'HTTP and database ports must differ.' }
$webService="$ServicePrefix-Apache"; $dbService="$ServicePrefix-MariaDB"
foreach($name in @($webService,$dbService)){ if(Get-Service -Name $name -ErrorAction SilentlyContinue){throw "Service $name already exists; no service was changed."} }
foreach($port in @($HttpPort,$DatabasePort)){ if(@(Get-NetTCPConnection -State Listen -LocalPort $port -ErrorAction SilentlyContinue).Count){throw "TCP port $port is occupied; no unrelated service will be stopped."} }
$desktop=[Environment]::GetFolderPath([Environment+SpecialFolder]::CommonDesktopDirectory)
$shortcut=Join-Path $desktop "$ServicePrefix.url"
if(Test-Path -LiteralPath $shortcut){throw 'Desktop shortcut already exists; choose a distinct installation prefix.'}
if((Get-FileHash -LiteralPath $PublisherPublicKey -Algorithm SHA256).Hash -ine $PublisherKeySha256){throw 'Publisher key does not match its independently trusted fingerprint.'}
$package=(Resolve-Path -LiteralPath $PackageDirectory).ProviderPath
$archive=Join-Path $package 'release.zip';$manifest=Join-Path $package 'manifest.json';$signature=Join-Path $package 'manifest.sig'
foreach($file in @($archive,$manifest,$signature)){if(-not(Test-Path -LiteralPath $file -PathType Leaf)){throw 'Incomplete signed release package.'}}
if((Get-Item -LiteralPath $manifest).Length -gt 16MB){throw 'Manifest is oversized.'}
# This untrusted ID is used only to render new local files; the actual package is signature-verified before any service or database exists.
$release=([IO.File]::ReadAllText($manifest)|ConvertFrom-Json).id
if($release -cnotmatch '^[0-9]+\.[0-9]+\.[0-9]+(?:-[a-z0-9]+(?:[.-][a-z0-9]+)*)?-[a-f0-9]{40}$' -or $release.Length -gt 105){throw 'Invalid release identifier.'}
$interactive=(-not $AdminPassword)
if($interactive){$AdminPassword=Read-Host 'New POS administrator password (at least 12 characters)' -AsSecureString}
$plain=[Net.NetworkCredential]::new('', $AdminPassword).Password
if($interactive){$confirmation=Read-Host 'Confirm new POS administrator password' -AsSecureString;$confirmed=[Net.NetworkCredential]::new('', $confirmation).Password;if($plain -cne $confirmed){$plain=$null;$confirmed=$null;throw 'Passwords do not match.'};$confirmed=$null;$confirmation=$null}
if($plain.Length -lt 12 -or [Text.Encoding]::UTF8.GetByteCount($plain) -gt 72 -or $plain -match '[\x00-\x1f\x7f]' -or $plain.Trim().Length -eq 0){$plain=$null;throw 'Invalid administrator password length or characters.'}
# Native dependency preflight occurs before any POS root, service or DB is created.
# A required reboot leaves the fresh POS path untouched so the same installer is safe to rerun.
$vcState=Ensure-PosVcRuntime $RuntimeBundle $RuntimeManifestSha256 (Split-Path -Parent $root)
Write-Host ("Microsoft VC++ prerequisite: "+$vcState.state+"; installed="+$vcState.installed+"; required="+$vcState.required)
$manager=Split-Path -Parent $PSScriptRoot
$oldEnv=$env:OSPOS_ENV_DIR; $oldPath=$env:PATH; $oldInstallNew=$env:POS_INSTALL_NEW; $oldInstallDb=$env:POS_INSTALL_DATABASE
$created=New-Object 'System.Collections.Generic.List[string]';$bootstrapProcess=$null;$bootShutdown=$false;$step='create protected installation root';$log=$null;$ready=$false
function PrivateWrite([string]$Path,[string]$Content){
    if(Test-Path -LiteralPath $Path){throw 'Refusing to overwrite an installation file.'}
    $stream=[IO.File]::Open($Path,[IO.FileMode]::CreateNew,[IO.FileAccess]::Write,[IO.FileShare]::None)
    try{$bytes=[Text.Encoding]::UTF8.GetBytes($Content);$stream.Write($bytes,0,$bytes.Length);$stream.Flush($true)}finally{$stream.Dispose()}
}
function Native([string]$Exe,[string[]]$Arg,[string]$InputText='', [string]$Cwd='', [int]$Timeout=120,[switch]$AllowFailure){
    Invoke-PosNative -Exe $Exe -Arguments $Arg -InputText $InputText -WorkingDirectory $Cwd -TimeoutSeconds $Timeout -LogFile $log -AllowFailure:$AllowFailure
}
function Grant-Pos([string]$Path,[string]$Account,[string]$Rights){ [void](Native "$env:SystemRoot\System32\icacls.exe" @($Path,'/grant:r',("{0}:{1}" -f $Account,$Rights))) }
function New-PosDesktopBrand([string]$App,[string]$Root){
    $brandSource=Join-Path $app 'public\images\favicon.ico';$brandPath=$null
    if((Test-Path -LiteralPath $brandSource -PathType Leaf) -and (Get-FileHash -LiteralPath $brandSource -Algorithm SHA256).Hash -ieq '0defc05d61a8f26bf19493656bf33be727daa52a74184aebc979cf44367902b0'){
        $brandDir=Join-Path $root 'config\branding';[void](New-Item -ItemType Directory -Path $brandDir)
        $brandPath=Join-Path $brandDir 'pos.ico';Copy-Item -LiteralPath $brandSource -Destination $brandPath
        if((Get-FileHash -LiteralPath $brandPath -Algorithm SHA256).Hash -ine '0defc05d61a8f26bf19493656bf33be727daa52a74184aebc979cf44367902b0'){throw 'Public branding icon integrity failed.'}
        Grant-Pos $brandPath '*S-1-5-32-545' '(R)'
    }
    $brandPath
}
function LocalSql([string]$Client,[string]$Options,[string]$Sql,[switch]$AllowFailure){ Native $Client @("--defaults-file=$Options",'--batch','--skip-column-names','--connect-timeout=5') $Sql '' 30 -AllowFailure:$AllowFailure }
function Assert-PosService([string]$Name,[string]$Executable,[string]$Configuration,[bool]$RequireConfigInImage){
    $service=Get-CimInstance Win32_Service -Filter "Name='$Name'"
    if(-not $service -or $service.StartName -ine "NT SERVICE\$Name" -or $service.StartMode -ne 'Manual' -or $service.PathName -notlike "*$Executable*"){throw 'New service identity or executable is not the expected installation.'}
    if($RequireConfigInImage -and $service.PathName -notlike "*$Configuration*"){throw 'New database service does not reference the isolated configuration.'}
}
function Wait-Db([string]$Client,[string]$Options){
    for($i=0;$i -lt 40;$i++){ $probe=LocalSql $Client $Options 'SELECT 1;' -AllowFailure;if($probe.ExitCode -eq 0 -and $probe.Output.Trim() -eq '1'){return};Start-Sleep -Seconds 1 }
    throw 'MariaDB did not become ready.'
}
try{
    [void](New-Item -ItemType Directory -Path $root)
    # No secrets or customer files are created until inherited access has been removed.
    [void](Native "$env:SystemRoot\System32\icacls.exe" @($root,'/inheritance:r','/grant:r','*S-1-5-18:(OI)(CI)(F)','*S-1-5-32-544:(OI)(CI)(F)'))
    foreach($dir in @('config\apache','config\php','config\db','config\admin','config\app','trust','data\mariadb','data\db-temp','logs\apache','logs\mariadb','logs\installer','backups','control')){[void](New-Item -ItemType Directory -Path (Join-Path $root $dir) -Force)}
    $log=Join-Path $root 'logs\installer\install.log';$statePath=Join-Path $root 'control\installed.json'
    $step='verify offline runtime bundle';$runtime=Copy-PosVerifiedRuntime -Bundle $RuntimeBundle -Destination (Join-Path $root 'runtime') -ExpectedManifestHash $RuntimeManifestSha256
    $php=Join-Path $root 'runtime\php\php.exe';$httpd=Join-Path $root 'runtime\apache\bin\httpd.exe';$mariadbd=Join-Path $root 'runtime\mariadb\bin\mariadbd.exe';$client=Join-Path $root 'runtime\mariadb\bin\mariadb.exe';$dbAdmin=Join-Path $root 'runtime\mariadb\bin\mariadb-admin.exe';$dbInit=Join-Path $root 'runtime\mariadb\bin\mariadb-install-db.exe'
    $env:PATH=(Join-Path $root 'runtime\php')+';'+(Join-Path $root 'runtime\apache\bin')+';'+(Join-Path $root 'runtime\mariadb\bin')+';'+$oldPath
    $step='generate private configuration';$request=@{root=$root;release_id=$release;http_port=$HttpPort;db_port=$DatabasePort}|ConvertTo-Json -Compress
    $generated=Native $php @('-n',(Join-Path $manager 'pos-windows-config.php')) $request; $meta=$generated.Output|ConvertFrom-Json
    $database=[string]$meta.database;$pipe=[string]$meta.pipe;$phpIni=Join-Path $root 'config\php\php.ini';$env:OSPOS_ENV_DIR=Join-Path $root 'config\app'
    $rootClient=Join-Path $root 'config\admin\root-client.ini';$bootClient=Join-Path $root 'config\admin\bootstrap-client.ini';$bootSql=Join-Path $root 'config\admin\bootstrap.sql';$bootIni=Join-Path $root 'config\admin\bootstrap.ini';$dbIni=Join-Path $root 'config\db\my.ini';$httpdConf=Join-Path $root 'config\apache\httpd.conf'
    $step='validate native PHP and HTTP runtimes';$probe=@'
$v=PHP_VERSION_ID;$ok=($v>=80236&&$v<80300)||($v>=80337&&$v<80400)||($v>=80428&&$v<80500)||($v>=80513&&$v<80600);$req=['mysqli','intl','mbstring','gd','bcmath','zip','openssl','sodium','curl','fileinfo'];if(!$ok||PHP_INT_SIZE!==8||!PHP_ZTS||array_filter($req,fn($x)=>!extension_loaded($x)))exit(1);echo 'PHP runtime verified';
'@
    [void](Native $php @('-c',$phpIni,'-r',$probe));[void](Native $httpd @('-v'));[void](Native $mariadbd @('--version'))
    $trustedKey=Join-Path $root 'trust\release-public.pem';Copy-Item -LiteralPath $PublisherPublicKey -Destination $trustedKey
    if((Get-FileHash -LiteralPath $trustedKey -Algorithm SHA256).Hash -ine $PublisherKeySha256){throw 'Copied publisher key mismatch.'}
    $step='verify and stage signed application';$releaseCli=Join-Path $manager 'pos-release.php'
    $verified=(Native $php @('-c',$phpIni,$releaseCli,'verify',$archive,$manifest,$signature,$trustedKey)).Output|ConvertFrom-Json
    if($verified.id -cne $release){throw 'Signed release identity mismatch.'}
    [void](Native $php @('-c',$phpIni,$releaseCli,'stage',$root,$archive,$manifest,$signature));[void](Native $php @('-c',$phpIni,$releaseCli,'verify-staged',$root,$release))
    $app=Join-Path (Join-Path $root 'releases') $release
    # Both sources are signed templates in a fresh release, not data belonging to an existing shop.
    $step='create persistent writable and media directories';Move-Item -LiteralPath (Join-Path $app 'writable') -Destination (Join-Path $root 'writable');Move-Item -LiteralPath (Join-Path $app 'public\uploads') -Destination (Join-Path $root 'media')
    [void](New-Item -ItemType Junction -Path (Join-Path $app 'writable') -Target (Join-Path $root 'writable'))
    [void](New-Item -ItemType Junction -Path (Join-Path $app 'public\uploads') -Target (Join-Path $root 'media'))
    foreach($dir in @('writable\temp','writable\cache','writable\logs','writable\session','writable\uploads','media\item_pics')){if(-not(Test-Path -LiteralPath (Join-Path $root $dir))){[void](New-Item -ItemType Directory -Path (Join-Path $root $dir) -Force)}}
    # Check Apache module syntax and public boundary before any service is registered.
    [void](Native $httpd @('-f',$httpdConf,'-t'))
    $step='initialize private MariaDB system tables';$bootPassword=(([IO.File]::ReadAllLines($bootClient)|Where-Object{$_ -match '^password='}) -replace '^password=','')
    if($bootPassword -cnotmatch '^[a-f0-9]{64}$'){throw 'Invalid temporary bootstrap secret.'}
    # The official Windows initializer requires the bootstrap password as a parameter. Use a one-time random credential, never the permanent password.
    [void](Native $dbInit @("--datadir=$(Join-Path $root 'data\mariadb')",'--skip-networking',"--socket=$pipe","--password=$bootPassword",'--silent') '' '' 180)
    $bootPassword=$null
    # This instance has no TCP listener; the temporary named pipe is random and root has the one-time password.
    $bootstrapProcess=Start-Process -FilePath $mariadbd -ArgumentList @("--defaults-file=$bootIni",'--console') -PassThru -WindowStyle Hidden -RedirectStandardOutput (Join-Path $root 'logs\mariadb\bootstrap-out.log') -RedirectStandardError (Join-Path $root 'logs\mariadb\bootstrap-error.log')
    Wait-Db $client $bootClient
    $step='rotate bootstrap credentials and create least-privilege DB users';[void](LocalSql $client $bootClient ([IO.File]::ReadAllText($bootSql)))
    Wait-Db $client $rootClient
    # Windows vendor initializer may add root or anonymous accounts for the actual
    # machine hostname. Remove only those unwanted accounts on this fresh, isolated
    # server before enabling TCP; do not relax the zero-unsafe-accounts invariant.
    $step='remove extra vendor bootstrap accounts'
    $extraAccounts=LocalSql $client $rootClient "SELECT CONCAT('DROP USER IF EXISTS ',QUOTE(User),'@',QUOTE(Host),';') FROM mysql.user WHERE (User='root' AND Host<>'localhost') OR User='';"
    foreach($statement in ($extraAccounts.Output -split '\r?\n')){
        if(-not $statement.Trim()){continue}
        if($statement -cnotmatch "^DROP USER IF EXISTS '(?:root|)'@'[A-Za-z0-9_.:%-]+';$"){throw 'Unrecognized fresh bootstrap account; database remains closed.'}
        [void](LocalSql $client $rootClient $statement)
    }
    $unsafeAccounts=LocalSql $client $rootClient "SELECT COUNT(*) FROM mysql.user WHERE (User='root' AND Host<>'localhost') OR User='';"
    if($unsafeAccounts.Output.Trim() -ne '0'){throw 'Unexpected anonymous or non-local root account; database remains closed.'}
    $step='stop private bootstrap database';[void](Native $dbAdmin @("--defaults-file=$rootClient",'shutdown') '' '' 45)
    if(-not $bootstrapProcess.WaitForExit(45000)){throw 'Private bootstrap instance did not stop gracefully.'};$bootShutdown=$true
    # Temporary root and SQL files are no longer valid; they are not retained in the persistent root configuration.
    foreach($file in @($bootSql,$bootClient,$bootIni)){Remove-Item -LiteralPath $file -Force}
    $step='register MariaDB service (manual until accepted)';[void](Native $mariadbd @('--install-manual',$dbService,"--defaults-file=$dbIni"));$created.Add($dbService)
    $sc=Join-Path $env:SystemRoot 'System32\sc.exe'
    # A virtual service account requires a NULL password pointer, not an empty
    # password string (Microsoft ChangeServiceConfigW contract). Omit password=.
    [void](Native $sc @('sidtype',$dbService,'unrestricted'))
    [void](Native $sc @('config',$dbService,'start=','demand','type=','own','obj=',"NT SERVICE\$dbService"))
    $dbSid="NT SERVICE\$dbService"
    foreach($p in @($root,(Join-Path $root 'runtime'),(Join-Path $root 'config'),(Join-Path $root 'data'),(Join-Path $root 'logs'))){Grant-Pos $p $dbSid '(RX)'}
    foreach($p in @((Join-Path $root 'runtime\mariadb'),(Join-Path $root 'config\db'))){Grant-Pos $p $dbSid '(OI)(CI)(RX)'}
    foreach($p in @((Join-Path $root 'data\mariadb'),(Join-Path $root 'data\db-temp'),(Join-Path $root 'logs\mariadb'))){Grant-Pos $p $dbSid '(OI)(CI)(M)'}
    Assert-PosService $dbService $mariadbd $dbIni $true
    Start-Service -Name $dbService;Wait-Db $client $rootClient
    $step='migrate fresh DB and replace seeded administrator before HTTP';$migrationReport=Native $php @('-c',$phpIni,'spark','migrate','-n','App') '' $app 600
    if($migrationReport.Output -notmatch 'Migrations complete\.' -or $migrationReport.Output -match 'DatabaseException|\[Error\]|\[RuntimeException\]|Backtrace:'){throw 'Fresh migration did not report successful completion.'}
    [void](Native $php @('-c',$phpIni,'spark','env:provision') '' $app 120)
    $env:POS_INSTALL_NEW='yes';$env:POS_INSTALL_DATABASE=$database
    [void](Native $php @('-c',$phpIni,'spark','pos:initial-admin') ($plain+"`n") $app 120)
    # No web service has been started. Switch to the DML-only runtime account then lock the trigger-definer account and remove persistent DDL privileges.
    $step='activate restricted application database account';$runtimeEnv=Join-Path $root 'config\admin\runtime.env';$appEnv=Join-Path $root 'config\app\.env'
    [IO.File]::Replace($runtimeEnv,$appEnv,[NullString]::Value)
    $escapedDb=$database.Replace('_','\_')
    $definerSql="ALTER USER 'pos_migrate'@'127.0.0.1' ACCOUNT LOCK; REVOKE ALL PRIVILEGES, GRANT OPTION FROM 'pos_migrate'@'127.0.0.1'; GRANT SELECT, INSERT, UPDATE, DELETE, TRIGGER ON ``$escapedDb``.* TO 'pos_migrate'@'127.0.0.1';"
    [void](LocalSql $client $rootClient $definerSql)
    # External config is now read-only to web service, no web-based schema migration account available.
    # Some vendor Windows builds fall back to conf/httpd.conf when using -n.
    # After verifying the pristine bundle, replace ONLY its installed default
    # configuration template with a fail-closed include of the managed config.
    # Never permit the vendor default DocumentRoot or listener to become active.
    $step='bind Apache service to managed configuration'
    $defaultApacheConf=Join-Path $root 'runtime\apache\conf\httpd.conf'
    $managedApachePath=$httpdConf.Replace('\','/')
    [IO.File]::WriteAllText($defaultApacheConf,("Include `"$managedApachePath`"`r`n"),[Text.UTF8Encoding]::new($false))
    $step='register Apache service (manual until accepted)';[void](Native $httpd @('-k','install','-n',$webService,'-d',(Join-Path $root 'runtime\apache'),'-f',$httpdConf));$created.Add($webService)
    [void](Native $sc @('sidtype',$webService,'unrestricted'))
    [void](Native $sc @('config',$webService,'start=','demand','type=','own','obj=',"NT SERVICE\$webService",'depend=',$dbService))
    $webSid="NT SERVICE\$webService"
    foreach($p in @($root,(Join-Path $root 'runtime'),(Join-Path $root 'config'),(Join-Path $root 'logs'),(Join-Path $root 'releases'))){Grant-Pos $p $webSid '(RX)'}
    # Do NOT grant an inherited read right over the release junctions or admin data.
    Grant-Pos $app $webSid '(RX)'
    foreach($dir in @('app','vendor','public')){
        $p=Join-Path $app $dir
        if($dir -eq 'public'){
            Grant-Pos $p $webSid '(RX)'
            foreach($entry in Get-ChildItem -LiteralPath $p -Force){ if(($entry.Attributes -band [IO.FileAttributes]::ReparsePoint) -ne 0){continue};if($entry.PSIsContainer){Grant-Pos $entry.FullName $webSid '(OI)(CI)(RX)'}else{Grant-Pos $entry.FullName $webSid '(RX)'} }
        }else{Grant-Pos $p $webSid '(OI)(CI)(RX)'}
    }
    foreach($p in @((Join-Path $root 'runtime\apache'),(Join-Path $root 'runtime\php'),(Join-Path $root 'config\apache'),(Join-Path $root 'config\php'),(Join-Path $root 'config\app'))){Grant-Pos $p $webSid '(OI)(CI)(RX)'}
    foreach($p in @((Join-Path $root 'writable'),(Join-Path $root 'media'),(Join-Path $root 'logs\apache'))){Grant-Pos $p $webSid '(OI)(CI)(M)'}
    # A junction has its own ACL, separate from the target directory. On fresh
    # installs the inherited permissions are administrator/SYSTEM-only. Grant
    # read/traverse on just the two known junctions, never recursive access to
    # an arbitrary reparse point. The target directories retain Modify.
    foreach($junctionPath in @((Join-Path $app 'writable'),(Join-Path $app 'public\uploads'))){
        if(((Get-Item -LiteralPath $junctionPath -Force).Attributes -band [IO.FileAttributes]::ReparsePoint) -eq 0){throw 'Expected managed data junction was not created.'}
        [void](Native "$env:SystemRoot\System32\icacls.exe" @($junctionPath,'/L','/grant:r',("${webSid}:(RX)")))
    }
    $serviceRegistry="HKLM:\SYSTEM\CurrentControlSet\Services\$webService"
    $servicePath=(Join-Path $root 'runtime\php')+';'+(Join-Path $root 'runtime\apache\bin')+';'+$env:SystemRoot+'\System32;'+$env:SystemRoot
    [void](New-ItemProperty -LiteralPath $serviceRegistry -Name 'Environment' -PropertyType MultiString -Value @("PATH=$servicePath","OSPOS_ENV_DIR=$($env:OSPOS_ENV_DIR)") -Force)
    Assert-PosService $webService $httpd $httpdConf $false
    [void](Native $httpd @('-n',$webService,'-t'))
    [void](Native $httpd @('-f',$httpdConf,'-t'))
    $step='local-only HTTP readiness check';Start-Service -Name $webService
    $url="http://127.0.0.1:$HttpPort/";$response=$null;$lastProbe='no response'
    for($i=0;$i -lt 30;$i++){
        try{
            $response=Invoke-WebRequest -UseBasicParsing -Uri ($url+'login') -TimeoutSec 5
            $lastProbe="HTTP $($response.StatusCode); bytes=$($response.Content.Length); login-form=$($response.Content -match 'login-form')"
            if($response.StatusCode -eq 200 -and $response.Content -match 'login-form'){break}
        }catch{
            $lastProbe="HTTP probe exception=$($_.Exception.GetType().Name)"
            if($_.Exception.Response){$lastProbe+=" status=$([int]$_.Exception.Response.StatusCode)"}
        }
        Start-Sleep -Seconds 1
    }
    [IO.File]::AppendAllText($log,("Local readiness: "+$lastProbe+"`r`n"),[Text.UTF8Encoding]::new($false))
    if(-not $response -or $response.StatusCode -ne 200 -or $response.Content -notmatch 'login-form'){throw 'Local POS login did not pass readiness check.'}
    # Confirm the known seeded password is rejected before testing the new password.
    $negative=New-Object Microsoft.PowerShell.Commands.WebRequestSession
    $negativePage=Invoke-WebRequest -UseBasicParsing -Uri ($url+'login') -WebSession $negative -TimeoutSec 10
    $negativeToken=[regex]::Match($negativePage.Content,'name="csrf_ospos_v4"[^>]*value="([^"<>]+)"')
    if(-not $negativeToken.Success){throw 'Login CSRF token not found.'}
    $oldLogin=Invoke-WebRequest -UseBasicParsing -Uri ($url+'login') -Method Post -WebSession $negative -Body @{username='admin';password='pointofsale';csrf_ospos_v4=$negativeToken.Groups[1].Value} -TimeoutSec 15
    if($oldLogin.Content -notmatch 'login-form'){throw 'The seeded administrator password was not rejected.'}
    # Authenticate through the actual Apache/PHP service using an ephemeral HTTP session.
    $session=New-Object Microsoft.PowerShell.Commands.WebRequestSession
    $page=Invoke-WebRequest -UseBasicParsing -Uri ($url+'login') -WebSession $session -TimeoutSec 10
    $token=[regex]::Match($page.Content,'name="csrf_ospos_v4"[^>]*value="([^"<>]+)"')
    if(-not $token.Success){throw 'Login CSRF token not found.'}
    $login=Invoke-WebRequest -UseBasicParsing -Uri ($url+'login') -Method Post -WebSession $session -Body @{username='admin';password=$plain;csrf_ospos_v4=$token.Groups[1].Value} -TimeoutSec 15
    $plain=$null
    if($login.StatusCode -ne 200 -or $login.Content -match 'login-form'){throw 'Administrator authentication failed in Apache service.'}
    $dashboard=Invoke-WebRequest -UseBasicParsing -Uri ($url+'home') -WebSession $session -TimeoutSec 15
    if($dashboard.StatusCode -ne 200 -or $dashboard.Content -match 'login-form'){throw 'Authenticated dashboard unavailable.'}

    foreach($denied in @('.env','app/Config/Database.php','writable/logs/')){
        $deniedStatus=0;try{$r=Invoke-WebRequest -UseBasicParsing -Uri ($url+$denied) -TimeoutSec 5 -MaximumRedirection 0;$deniedStatus=[int]$r.StatusCode}catch{if($_.Exception.Response){$deniedStatus=[int]$_.Exception.Response.StatusCode}}
        if($deniedStatus -notin @(403,404)){throw "Private URL was not denied ($denied)."}
    }
    # Verify input boundary at the OS, not just configuration strings.
    foreach($port in @($HttpPort,$DatabasePort)){ $listeners=@(Get-NetTCPConnection -State Listen -LocalPort $port);if(-not $listeners.Count -or @($listeners|Where-Object{$_.LocalAddress -ne '127.0.0.1'}).Count){throw 'Unexpected non-loopback listener; installation will remain closed.'} }
    $step='save protected management tools';$management=Join-Path $root 'management';[void](New-Item -ItemType Directory -Path (Join-Path $management 'windows') -Force)
    foreach($name in @('PosRelease.php','pos-release.php','PosDatabaseSnapshot.php','pos-backup.php','PosDatabaseLogicalFingerprint.php','pos-db-fingerprint.php','PosMariaRuntimeConfiguration.php','pos-maria-runtime-config.php','PosUpdateJournal.php','PosWindowsConfig.php','pos-windows-config.php','PosLanCertificate.php','pos-lan-cert.php','PosWindowsLanConfig.php','pos-lan-config.php','pos-lan-probe.php','PosFullBackup.php','pos-full-backup.php','PosCandidateDatabase.php','pos-candidate.php','pos-update-journal.php','PosUpdateTrust.php','PosUpdateTrustStore.php','PosApplicationPackage.php','PosApplicationPlan.php','pos-application-plan.php','pos-application-package.php','PosManagerRelease.php','PosManagerControl.php','pos-manager.php','PosRuntimePackage.php','PosRuntimePlan.php','pos-runtime-package.php','PosRuntimeControl.php','pos-runtime-control.php','PosVcRuntimeControl.php','pos-vc-runtime-control.php')){Copy-Item -LiteralPath (Join-Path $manager $name) -Destination (Join-Path $management $name)}
    foreach($name in @('PosVcRuntime.psm1','Get-PosWindowsStatus.ps1','Invoke-PosRelease.ps1','Test-PosWindows.ps1','PosNative.psm1','PosRuntimeNative.psm1','PosMariaRuntimeNative.psm1','Prepare-PosLanCertificate.ps1','Enable-PosLanHttps.ps1','Disable-PosLanHttps.ps1','PosLanNative.psm1','PosMaintenanceNative.psm1','Invoke-PosFullBackup.ps1','Register-PosBackupSchedule.ps1','Update-PosWindows.ps1','Update-PosApplication.ps1','Invoke-PosMaintenance.ps1','Initialize-PosMaintenance.ps1','PosLanUpdateNative.psm1','Export-PosRecoveryKey.ps1','Remove-PosLab.ps1')){Copy-Item -LiteralPath (Join-Path $PSScriptRoot $name) -Destination (Join-Path (Join-Path $management 'windows') $name)}
    $step='initialize new protected recovery key';[void](Native $php @('-c',$phpIni,(Join-Path $manager 'pos-full-backup.php'),'key',(Join-Path $root 'config\admin\backup.key')))
    # Public branding only: the verified signed app contains this exact icon.
    # Permit ordinary desktop users read access to the icon alone, never
    # the installation root, private configuration, databases or keys.
    $step='prepare public desktop branding'
    $brandPath=New-PosDesktopBrand $app $root
    $step='persist accepted local installation and enable automatic startup';PrivateWrite $statePath (@{format=1;state='ready_local_only';release=$release;sequence=$verified.sequence;database=$database;apache_service=$webService;mariadb_service=$dbService;url=$url;installed_utc=[DateTime]::UtcNow.ToString('o');runtime_manifest_sha256=$runtime.manifest_sha256}|ConvertTo-Json -Depth 4)
    foreach($service in @($dbService,$webService)){[void](Native $sc @('failure',$service,'reset=','86400','actions=','restart/5000/restart/15000/none/0'));[void](Native $sc @('failureflag',$service,'1'));Set-Service -Name $service -StartupType Automatic}
    $shortcutText="[InternetShortcut]`r`nURL=$url`r`n"
    if($brandPath){$shortcutText+="IconFile=$brandPath`r`nIconIndex=0`r`n"}
    PrivateWrite $shortcut $shortcutText;$ready=$true
    [pscustomobject]@{state='ready_local_only';url=$url;apache=$webService;database=$dbService;install_root=$root;lan_enabled=$false}|ConvertTo-Json
}catch{
    # Only services this execution created can be stopped/disabled. Preserve all new files for diagnosis; never delete databases or unrelated services.
    if($bootstrapProcess -and -not $bootShutdown -and -not $bootstrapProcess.HasExited){try{if(Test-Path -LiteralPath $rootClient){[void](Native $dbAdmin @("--defaults-file=$rootClient",'shutdown') '' '' 15 -AllowFailure)};if(-not $bootstrapProcess.HasExited -and (Test-Path -LiteralPath $bootClient)){[void](Native $dbAdmin @("--defaults-file=$bootClient",'shutdown') '' '' 15 -AllowFailure)}}catch{};try{if(-not $bootstrapProcess.WaitForExit(15000)){$bootstrapProcess.Kill();$bootstrapProcess.WaitForExit()}}catch{}}
    # Recover a partial service registration only when the exact executable is in this new root.
    foreach($pair in @(@($dbService,(Join-Path $root 'runtime\mariadb\bin\mariadbd.exe')),@($webService,(Join-Path $root 'runtime\apache\bin\httpd.exe')))){
        try{$registered=Get-CimInstance Win32_Service -Filter "Name='$($pair[0])'" -ErrorAction SilentlyContinue;if($registered -and $registered.PathName -like "*$($pair[1])*" -and -not $created.Contains($pair[0])){$created.Add($pair[0])}}catch{}
    }
    $services=@($created.ToArray());[Array]::Reverse($services)
    foreach($name in $services){try{Stop-Service -Name $name -ErrorAction SilentlyContinue;Set-Service -Name $name -StartupType Disabled}catch{}}
    if($log -and (Test-Path -LiteralPath (Split-Path -Parent $log))){try{[IO.File]::AppendAllText($log,"`r`nFAILED STEP: $step`r`n",[Text.UTF8Encoding]::new($false))}catch{}}
    if(Test-Path -LiteralPath (Join-Path $root 'control')){try{PrivateWrite (Join-Path $root 'control\FAILED.json') (@{state='failed_closed';step=$step;created_services=$services;time_utc=[DateTime]::UtcNow.ToString('o')}|ConvertTo-Json -Depth 3)}catch{}}
    throw "POS installation stopped at: $step. New services were disabled where possible. Existing installations were not modified; inspect private installer logs."
}finally{$plain=$null;$env:OSPOS_ENV_DIR=$oldEnv;$env:PATH=$oldPath;$env:POS_INSTALL_NEW=$oldInstallNew;$env:POS_INSTALL_DATABASE=$oldInstallDb}
