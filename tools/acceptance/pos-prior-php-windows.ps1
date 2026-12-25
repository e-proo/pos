#Requires -Version 5.1
[CmdletBinding()]param([Parameter(Mandatory)][string]$OutputDirectory)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
if($env:GITHUB_ACTIONS -ne 'true'){throw 'Prior runtime is a disposable Windows CI fixture only.'}
if(Test-Path -LiteralPath $OutputDirectory){throw 'Prior PHP fixture output must be new.'}
$parent=Split-Path -Parent $OutputDirectory
$work=Join-Path $parent ('.prior-php-'+[guid]::NewGuid().ToString('N'))
[void][IO.Directory]::CreateDirectory($work)
$url='https://downloads.php.net/~windows/releases/archives/php-8.4.28-Win32-vs17-x64.zip'
$pin='59ccaa095d0f0c3fbb9f7e2bfd86713ebac032d5783cc22bc8934e2285629999'
try{
    $zip=Join-Path $work 'php.zip';$sbom=Join-Path $work 'php.cdx.json'
    foreach($pair in @(@($url,$zip),@(($url+'.cdx.json'),$sbom))){
        & curl.exe --fail --silent --show-error --location --proto '=https' --proto-redir '=https' --connect-timeout 30 --max-time 180 --retry 2 --output $pair[1] $pair[0]
        if($LASTEXITCODE -ne 0){throw 'Prior reviewed PHP fixture download failed.'}
    }
    $m=[IO.File]::ReadAllText($sbom)|ConvertFrom-Json
    $hash=@($m.metadata.component.hashes|Where-Object{$_.alg -ceq 'SHA-256'})
    if($m.metadata.component.name -cne 'php' -or $m.metadata.component.version -cne '8.4.28' -or $hash.Count -ne 1 -or $hash[0].content -cne $pin -or (Get-FileHash -LiteralPath $zip -Algorithm SHA256).Hash -ine $pin){throw 'Prior PHP official SBOM or archive checksum differs.'}
    $expanded=Join-Path $work 'expanded';Expand-Archive -LiteralPath $zip -DestinationPath $expanded
    foreach($entry in @('php.exe','php8ts.dll','php8apache2_4.dll','ext\php_mysqli.dll','license.txt')){
        if(-not(Test-Path -LiteralPath (Join-Path $expanded $entry) -PathType Leaf)){throw "Prior PHP archive missing $entry."}
    }
    [IO.Directory]::Move($expanded,$OutputDirectory)
    Write-Host 'PASS prior PHP 8.4.28 x64 TS fixture from official archive and matching CycloneDX SHA-256; lab only.'
}finally{if(Test-Path -LiteralPath $work){Remove-Item -LiteralPath $work -Recurse -Force}}
