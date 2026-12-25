#Requires -Version 5.1
[CmdletBinding()]param([Parameter(Mandatory)][string]$OutputDirectory)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
if($env:GITHUB_ACTIONS -ne 'true'){throw 'Historical Apache fixture only on disposable Windows CI.'}
if(Test-Path -LiteralPath $OutputDirectory){throw 'Historical Apache fixture output must be new.'}
$work=Join-Path (Split-Path -Parent $OutputDirectory) ('.prior-apache-'+[guid]::NewGuid().ToString('N'));[void][IO.Directory]::CreateDirectory($work)
$vendor='https://www.apachelounge.com/download/VS18/binaries/httpd-2.4.71-261112-Win64-VS18.zip'
# The vendor replaced its old download. The XAMPP public third-party archive
# preserves the exact Apache Lounge bytes; independently match Microsoft's
# WinGet manifest of the original publisher URL and the reviewed fixed pin.
$mirror='https://downloads.sourceforge.net/project/xampp/thirdparties/windows/httpd-2.4.71-Win64-VS18.zip'
$pin='44961a929dff16b767b3adbcea55760a942a00239b2891dc55806be34029e1fc'
$manifest='https://raw.githubusercontent.com/microsoft/winget-pkgs/master/manifests/a/ApacheLounge/httpd/2.4.71/ApacheLounge.httpd.installer.yaml'
try{
    $zip=Join-Path $work 'apache.zip';$yaml=Join-Path $work 'winget.yaml'
    foreach($pair in @(@($mirror,$zip),@($manifest,$yaml))){
        & curl.exe --fail --silent --show-error --location --proto '=https' --proto-redir '=https' --connect-timeout 30 --max-time 240 --retry 2 --output $pair[1] $pair[0]
        if($LASTEXITCODE -ne 0){throw 'Historical Apache fixture archive/manifest download failed.'}
    }
    $sourceManifest=[IO.File]::ReadAllText($yaml)
    $pattern='(?im)^- Architecture: x64\r?\n\s+InstallerUrl: '+[regex]::Escape($vendor)+'\r?\n\s+InstallerSha256: '+$pin+'\s*$'
    if($sourceManifest -notmatch $pattern -or (Get-FileHash -LiteralPath $zip -Algorithm SHA256).Hash -ine $pin){throw 'Historical Apache archive does not match original publisher pin in WinGet.'}
    $expanded=Join-Path $work 'expanded';Expand-Archive -LiteralPath $zip -DestinationPath $expanded
    $source=Join-Path $expanded 'Apache24';$notices=Join-Path $source 'vendor-notices';[void][IO.Directory]::CreateDirectory($notices)
    foreach($file in Get-ChildItem -LiteralPath $expanded -File){Copy-Item -LiteralPath $file.FullName -Destination $notices}
    [IO.Directory]::Move($source,$OutputDirectory)
    $v=& (Join-Path $OutputDirectory 'bin\httpd.exe') -v
    if($LASTEXITCODE -ne 0 -or ($v -join ' ') -notmatch 'Apache/2\.4\.71'){throw 'Historical Apache executable version differs.'}
    Write-Host 'PASS actual earlier Apache 2.4.71 VS18 x64; archived exact bytes match independent publisher URL and SHA-256 in WinGet; disposable fixture only.'
}finally{if(Test-Path -LiteralPath $work){Remove-Item -LiteralPath $work -Recurse -Force}}
