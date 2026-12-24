#Requires -Version 5.1
<# Publisher/CI only: build an offline, checksum-pinned native Windows runtime. Never downloads at the store. #>
[CmdletBinding()]param([Parameter(Mandatory)][string]$OutputDirectory)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
Import-Module (Join-Path $PSScriptRoot 'PosVcRuntime.psm1')
if(Test-Path -LiteralPath $OutputDirectory){throw 'Choose a new runtime output directory.'}
$root=[IO.Path]::GetFullPath($OutputDirectory);$parent=Split-Path -Parent $root
if(-not(Test-Path -LiteralPath $parent -PathType Container)){throw 'Output parent must exist.'}
$staging=Join-Path $parent ('.runtime-build-'+[Guid]::NewGuid().ToString('N'));[void](New-Item -ItemType Directory -Path $staging)
$components=@(
    @{name='apache';version='2.4.72-261209 VS18 x64';url='https://www.apachelounge.com/download/VS18/binaries/httpd-2.4.72-261209-Win64-VS18.zip';sha='12940ba85884332b3cbf6c0e3b03dd74819087df6bc42032b4105b7d847c61a2';source='https://httpd.apache.org/download.cgi';folder='Apache24'},
    @{name='php';version='8.4.29 VS17 x64 Thread Safe';url='https://downloads.php.net/~windows/releases/archives/php-8.4.29-Win32-vs17-x64.zip';sha='d330ec78316846eb34635bd4f84f0faac78245127e07fab78448478a7ee2b1d6';source='https://www.php.net/downloads.php?version=8.4';folder=''},
    @{name='mariadb';version='11.8.9 winx64';url='https://archive.mariadb.org/mariadb-11.8.9/winx64-packages/mariadb-11.8.9-winx64.zip';sha='830c46727d9278eae212ae3eca44eeb9e71b2a68704e95f344a64fba7b1963f5';source='https://archive.mariadb.org/mariadb-11.8.9/';folder='mariadb-11.8.9-winx64'}
)
try{
    # Compare MariaDB's publisher-provided hash list as well as the independently pinned digest.
    $checks=Invoke-WebRequest -UseBasicParsing -Uri 'https://archive.mariadb.org/mariadb-11.8.9/winx64-packages/sha256sums.txt' -TimeoutSec 120
    $checksumText=if($checks.Content -is [byte[]]){[Text.Encoding]::UTF8.GetString($checks.Content)}else{[string]$checks.Content}
    $line=[regex]::Match($checksumText,'(?im)^([a-f0-9]{64})\s+\*?(?:\./)?mariadb-11\.8\.9-winx64\.zip[ \t\r]*$')
    if(-not $line.Success -or $line.Groups[1].Value -ine $components[2].sha){Write-Host ('Publisher checksum list: '+$checksumText.Substring(0,[Math]::Min(1024,$checksumText.Length)));throw 'MariaDB publisher checksum does not match the pin.'}
    $bundle=Join-Path $staging 'bundle';[void](New-Item -ItemType Directory -Path $bundle)
    foreach($c in $components){
        $zip=Join-Path $staging ($c.name+'.zip');Write-Host "Downloading reviewed $($c.name) $($c.version)"
        # Windows PowerShell 5.1 does not follow HTTP 308; curl follows only HTTPS redirects.
        & curl.exe --fail --silent --show-error --location --proto '=https' --proto-redir '=https' --connect-timeout 30 --max-time 300 --retry 2 --output $zip $c.url
        if($LASTEXITCODE -ne 0){throw "Reviewed $($c.name) archive could not be downloaded."}
        if((Get-FileHash -LiteralPath $zip -Algorithm SHA256).Hash -ine $c.sha){throw "$($c.name) vendor archive checksum mismatch."}
        $expanded=Join-Path $staging ('expanded-'+$c.name);Expand-Archive -LiteralPath $zip -DestinationPath $expanded
        $source=if($c.folder){Join-Path $expanded $c.folder}else{$expanded}
        if(-not(Test-Path -LiteralPath $source -PathType Container)){throw "Unexpected $($c.name) archive layout."}
        $dest=Join-Path $bundle $c.name;Move-Item -LiteralPath $source -Destination $dest
        # Preserve vendor notices shipped outside their runtime root too.
        if($c.folder){$notice=Join-Path $dest 'vendor-notices';[void](New-Item -ItemType Directory -Path $notice -Force);foreach($file in Get-ChildItem -LiteralPath $expanded -File){Copy-Item -LiteralPath $file.FullName -Destination $notice}}
        Remove-Item -LiteralPath $zip -Force
    }
    # Microsoft publishes a maintained v14 permalink. Verify Authenticode and
    # product/architecture/version before pinning the exact downloaded bytes in
    # the independently distributed runtime manifest. No network access at checkout.
    $vcDir=Join-Path $bundle 'prerequisites';[void](New-Item -ItemType Directory -Path $vcDir)
    $vc=Join-Path $vcDir 'vc_redist.x64.exe'
    Write-Host 'Downloading Microsoft Visual C++ v14 x64 redistributable'
    & curl.exe --fail --silent --show-error --location --proto '=https' --proto-redir '=https' --connect-timeout 30 --max-time 300 --retry 2 --output $vc 'https://aka.ms/vc14/vc_redist.x64.exe'
    if($LASTEXITCODE -ne 0){throw 'Microsoft VC++ redistributable download failed.'}
    $review=Get-PosVcSignedInstaller $vc
    # Microsoft permalink is mutable. Refresh this pin only after reviewing the newly signed installer.
    if($review.version -cne '14.52.37025.0' -or $review.sha256 -cne '7aca0477c32519e54d888102ecf02495c8c05f83d61858a73bf75958ddc29835'){throw 'Microsoft redistributable version/hash changed; review the new signed binary and update the pin deliberately.'}
    $vcMeta=@{format=1;architecture='x64';version=$review.version;sha256=$review.sha256;thumbprint=$review.thumbprint;source='https://aka.ms/vc14/vc_redist.x64.exe';license='https://learn.microsoft.com/cpp/windows/redistributing-visual-cpp-files'}
    [IO.File]::WriteAllText((Join-Path $vcDir 'vc-redist.json'),($vcMeta|ConvertTo-Json -Depth 3),[Text.UTF8Encoding]::new($false))
    Write-Host ("Verified Microsoft VC++ "+$review.version+" sha256="+$review.sha256)
    $noticeDir=Join-Path $bundle 'apache\vendor-notices';[void](New-Item -ItemType Directory -Path $noticeDir -Force)
    [IO.File]::WriteAllText((Join-Path $noticeDir 'POS-runtime-sources.json'),($components|ConvertTo-Json -Depth 5),[Text.UTF8Encoding]::new($false))
    $result=& (Join-Path $PSScriptRoot 'New-PosRuntimeManifest.ps1') -RuntimeBundle $bundle|ConvertFrom-Json
    Move-Item -LiteralPath $bundle -Destination $root
    [pscustomobject]@{runtime=$root;manifest_sha256=$result.sha256;components=$components;lab_only=$true}|ConvertTo-Json -Depth 5
}finally{if(Test-Path -LiteralPath $staging){Remove-Item -LiteralPath $staging -Recurse -Force}}
