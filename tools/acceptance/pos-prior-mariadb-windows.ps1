#Requires -Version 5.1
[CmdletBinding()]param([Parameter(Mandatory)][string]$OutputDirectory)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
if($env:GITHUB_ACTIONS -ne 'true'){throw 'Prior MariaDB is a disposable Windows CI fixture only.'}
if(Test-Path -LiteralPath $OutputDirectory){throw 'Prior MariaDB fixture output must be new.'}
$parent=Split-Path -Parent $OutputDirectory;$work=Join-Path $parent ('.prior-maria-'+[guid]::NewGuid().ToString('N'));[void][IO.Directory]::CreateDirectory($work)
$base='https://archive.mariadb.org/mariadb-11.8.8/winx64-packages'
$pin='20871a79964e1819ddaad9247b676b9d08c958c345e5e3d4748242b2b2965ff1'
try{
    $zip=Join-Path $work 'mariadb.zip';$checks=Join-Path $work 'sha256sums.txt'
    foreach($pair in @(@(($base+'/mariadb-11.8.8-winx64.zip'),$zip),@(($base+'/sha256sums.txt'),$checks))){
        & curl.exe --fail --silent --show-error --location --proto '=https' --proto-redir '=https' --connect-timeout 30 --max-time 300 --retry 2 --output $pair[1] $pair[0]
        if($LASTEXITCODE -ne 0){throw 'Reviewed historical MariaDB fixture download failed.'}
    }
    $line=[regex]::Match([IO.File]::ReadAllText($checks),'(?im)^([a-f0-9]{64})\s+\*?(?:\./)?mariadb-11\.8\.8-winx64\.zip[ \t\r]*$')
    if(-not $line.Success -or $line.Groups[1].Value -cne $pin -or (Get-FileHash -LiteralPath $zip -Algorithm SHA256).Hash -ine $pin){throw 'Prior MariaDB publisher checksum differs.'}
    $expanded=Join-Path $work 'expanded';Expand-Archive -LiteralPath $zip -DestinationPath $expanded
    $source=Join-Path $expanded 'mariadb-11.8.8-winx64'
    foreach($name in @('bin\mariadbd.exe','bin\mariadb.exe','bin\mariadb-admin.exe','bin\mariadb-upgrade.exe','bin\mariadb-install-db.exe','bin\mariadb-dump.exe')){
        if(-not(Test-Path -LiteralPath (Join-Path $source $name) -PathType Leaf)){throw "Historical MariaDB missing $name."}
    }
    $notices=Join-Path $source 'vendor-notices';[void][IO.Directory]::CreateDirectory($notices)
    foreach($file in Get-ChildItem -LiteralPath $expanded -File){Copy-Item -LiteralPath $file.FullName -Destination $notices}
    [IO.Directory]::Move($source,$OutputDirectory)
    $v=& (Join-Path $OutputDirectory 'bin\mariadbd.exe') --version
    if($LASTEXITCODE -ne 0 -or ($v -join ' ') -notmatch '11\.8\.8-MariaDB'){throw 'Historical MariaDB binary version differs.'}
    Write-Host 'PASS prior MariaDB 11.8.8 Windows x64 fixture; official archive and independently pinned SHA matched.'
}finally{if(Test-Path -LiteralPath $work){Remove-Item -LiteralPath $work -Recurse -Force}}
