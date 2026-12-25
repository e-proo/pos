#Requires -Version 5.1
<# Read-only physical Windows host diagnostic. No query to POS data, login,
   internet host, or update gateway; does not stop/restart any service.
   Run from the reviewed source on a disposable installation, not from a
   random downloaded script. Emits only a sanitized JSON report. #>
[CmdletBinding()]
param(
    [Parameter(Mandatory=$true)][ValidatePattern('^POS[A-Za-z0-9]{1,35}$')][string]$ServicePrefix,
    [Parameter(Mandatory=$true)][ValidateRange(1024,65535)][int]$HttpPort,
    [ValidateRange(3,10)][int]$Samples=3
)
Set-StrictMode -Version Latest
$ErrorActionPreference='Stop'
function Measure-LocalLogin([uri]$Uri,[int]$Count){
    if($Uri.Scheme -cne 'http' -or $Uri.Host -cne '127.0.0.1' -or $Uri.AbsolutePath -cne '/login' -or $Uri.Query -or $Uri.Fragment -or $Uri.UserInfo){throw 'Only the fixed local login route is allowed.'}
    $measurements=@()
    for($index=1;$index -le $Count;$index++){
        $sw=[Diagnostics.Stopwatch]::StartNew()
        $response=$null
        try{
            $request=[Net.HttpWebRequest][Net.WebRequest]::Create($Uri)
            $request.Proxy=$null
            $request.AllowAutoRedirect=$false
            $request.KeepAlive=$false
            $request.Timeout=15000
            $request.ReadWriteTimeout=15000
            $request.Method='GET'
            # No cookies, credentials, external resource fetching or saved browser state.
            $response=[Net.HttpWebResponse]$request.GetResponse()
            $first=$sw.ElapsedMilliseconds
            $stream=$response.GetResponseStream()
            # Only inspect bounded anonymous page text; no response content leaves this script.
            $buffer=New-Object byte[] 8192
            $memory=New-Object IO.MemoryStream
            try{
                while(($n=$stream.Read($buffer,0,$buffer.Length)) -gt 0){
                    if($memory.Length+$n -gt 2MB){throw 'Unexpected login response size.'}
                    $memory.Write($buffer,0,$n)
                }
                $valid=[Text.Encoding]::UTF8.GetString($memory.ToArray()).Contains('login-form')
                $measurements += [pscustomobject]@{sample=$index;http=[int]$response.StatusCode;first_response_ms=[long]$first;total_ms=[long]$sw.ElapsedMilliseconds;pos_login_marker=$valid}
            }finally{$memory.Dispose();$stream.Dispose()}
        }catch{
            $measurements += [pscustomobject]@{sample=$index;http=$null;first_response_ms=$null;total_ms=[long]$sw.ElapsedMilliseconds;pos_login_marker=$false}
        }finally{if($response){$response.Dispose()};$sw.Stop()}
    }
    return $measurements
}
$os=Get-CimInstance -ClassName Win32_OperatingSystem -Property Version,BuildNumber,ProductType,OSArchitecture
$services=@()
foreach($kind in @('Apache','MariaDB')){
    $name=$ServicePrefix+'-'+$kind
    $svc=Get-CimInstance -ClassName Win32_Service -Filter "Name='$name'" -Property Name,State,StartMode,ProcessId -ErrorAction Stop
    if(-not $svc){$services += [pscustomobject]@{component=$kind;present=$false;running=$false;automatic=$false};continue}
    $services += [pscustomobject]@{component=$kind;present=$true;running=$svc.State -ceq 'Running';automatic=$svc.StartMode -ceq 'Auto'}
}
# Explicitly do not claim boot persistence, browser rendering, WAN isolation,
# device support/ESU or physical hardware acceptance from these observations.
$uri=[uri]("http://127.0.0.1:"+$HttpPort+"/login")
[pscustomobject]@{
    format=1;kind='read_only_field_host_diagnostic';observed_utc=[DateTime]::UtcNow.ToString('o')
    os_version=[string]$os.Version;os_build=[string]$os.BuildNumber;os_product_type=[int]$os.ProductType;os_architecture=[string]$os.OSArchitecture
    local_http_port=$HttpPort;services=$services;anonymous_login_measurements=@(Measure-LocalLogin $uri $Samples)
    browser_rendering_verified=$false;internet_isolation_verified=$false;physical_peripherals_verified=$false;acceptance_certificate=$false
}|ConvertTo-Json -Depth 5
