#Requires -Version 5.1
<# Read-only check. Does not install services, alter firewall, or write database data. #>
[CmdletBinding()]
param(
    [Parameter(Mandatory)][string]$PhpExe,
    [Parameter(Mandatory)][string]$ApacheExe,
    [Parameter(Mandatory)][string]$MariaDbExe,
    [Parameter(Mandatory)][string]$DumpExe,
    [Parameter(Mandatory)][string]$InstallRoot,
    [ValidateRange(1,65535)][int]$HttpsPort = 443,
    [ValidateRange(1,65535)][int]$DatabasePort = 3307,
    [ValidatePattern('^[A-Za-z0-9_-]{1,40}$')][string]$ServicePrefix = 'POS'
)
Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
$checks = New-Object 'System.Collections.Generic.List[object]'
function Add-Check([string]$Name, [bool]$Passed, [string]$Detail) {
    $checks.Add([pscustomobject]@{ check = $Name; passed = $Passed; detail = $Detail })
}
function Resolve-Executable([string]$Path, [string]$Expected) {
    if ([IO.Path]::GetFileName($Path) -ine $Expected -or -not (Test-Path -LiteralPath $Path -PathType Leaf)) { throw "Missing $Expected runtime executable" }
    (Resolve-Path -LiteralPath $Path).ProviderPath
}
function Run-Version([string]$Name, [string]$Executable, [string]$Arg) {
    $output = & $Executable $Arg 2>&1
    $code = $LASTEXITCODE
    Add-Check $Name ($code -eq 0) ([string]($output | Select-Object -First 1))
    if ($code -ne 0) { throw "Unable to verify $Name" }
}
try {
    if ($env:OS -ne 'Windows_NT') { throw 'Native Windows is required.' }
    Add-Check 'Native Windows 64-bit' ([Environment]::Is64BitOperatingSystem) 'x64 Windows required'
    $php = Resolve-Executable $PhpExe 'php.exe'
    $apache = Resolve-Executable $ApacheExe 'httpd.exe'
    $maria = Resolve-Executable $MariaDbExe 'mariadbd.exe'
    $dump = Resolve-Executable $DumpExe 'mariadb-dump.exe'
    $probe = @'
$req = ['mysqli','intl','mbstring','gd','bcmath','zip','openssl','sodium','curl'];
$missing = array_values(array_filter($req, static fn($ext) => !extension_loaded($ext)));
$v = PHP_VERSION_ID;
$supported = ($v >= 80236 && $v < 80300) || ($v >= 80337 && $v < 80400) || ($v >= 80428 && $v < 80500) || ($v >= 80513 && $v < 80600);
echo json_encode(['version'=>PHP_VERSION,'supported'=>$supported,'x64'=>PHP_INT_SIZE===8,'thread_safe'=>(bool)PHP_ZTS,'missing'=>$missing]);
'@
    $raw = & $php -r $probe 2>&1
    if ($LASTEXITCODE -ne 0) { throw 'PHP startup failed.' }
    $info = ($raw -join "`n") | ConvertFrom-Json
    Add-Check 'PHP security-supported version' ([bool]$info.supported) ([string]$info.version)
    Add-Check 'PHP x64 Thread Safe' ([bool]($info.x64 -and $info.thread_safe)) 'Required for Apache mod_php'
    Add-Check 'PHP extensions' (@($info.missing).Count -eq 0) ((@($info.missing) -join ', '))
    Add-Check 'Apache PHP module' (Test-Path -LiteralPath (Join-Path (Split-Path -Parent $php) 'php8apache2_4.dll') -PathType Leaf) 'php8apache2_4.dll'
    Run-Version 'Apache' $apache '-v'
    Run-Version 'MariaDB server' $maria '--version'
    Run-Version 'MariaDB dump client' $dump '--version'
    if ($HttpsPort -eq $DatabasePort) { throw 'HTTPS and database ports must differ.' }
    $fullRoot = [IO.Path]::GetFullPath($InstallRoot)
    if ($fullRoot.StartsWith('\\') -or [IO.Path]::GetPathRoot($fullRoot) -eq $fullRoot) { throw 'Use a dedicated local installation directory, not a network share or drive root.' }
    $drive = [IO.DriveInfo]::new([IO.Path]::GetPathRoot($fullRoot))
    $freeGiB = [Math]::Round($drive.AvailableFreeSpace / 1GB, 2)
    Add-Check 'Free local disk' ($freeGiB -ge 10) ("$freeGiB GiB free; actual backup/upgrade space must also be measured")
    foreach ($name in @("$ServicePrefix-Apache", "$ServicePrefix-MariaDB")) {
        $existing = Get-Service -Name $name -ErrorAction SilentlyContinue
        Add-Check "Service name available: $name" ($null -eq $existing) $(if ($existing) { 'Existing service; inspect or use update workflow, never overwrite.' } else { 'Available' })
    }
    foreach ($port in @($HttpsPort, $DatabasePort)) {
        $listeners = @(Get-NetTCPConnection -State Listen -LocalPort $port -ErrorAction SilentlyContinue)
        Add-Check "TCP port available: $port" ($listeners.Count -eq 0) $(if ($listeners.Count) { 'Port occupied; resolve conflict without stopping unrelated services.' } else { 'Available' })
    }
} catch {
    Add-Check 'Preflight execution' $false $_.Exception.Message
}
$failed = @($checks | Where-Object { -not $_.passed }).Count
[pscustomobject]@{ ready = ($failed -eq 0); checks = $checks.ToArray(); changes_made = $false } | ConvertTo-Json -Depth 5
if ($failed -gt 0) { exit 1 }
