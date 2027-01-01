#Requires -Version 5.1
Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

function ConvertTo-PosNativeArgument {
    param([AllowEmptyString()][string]$Value)
    # Microsoft CRT command-line quoting including trailing backslashes and empty parameters.
    $result = New-Object Text.StringBuilder
    [void]$result.Append('"'); $slashes = 0
    foreach ($character in $Value.ToCharArray()) {
        if ($character -eq '\') { $slashes++; continue }
        if ($character -eq '"') { [void]$result.Append(('\' * (2 * $slashes + 1))); [void]$result.Append('"') }
        else { [void]$result.Append(('\' * $slashes)); [void]$result.Append($character) }
        $slashes = 0
    }
    [void]$result.Append(('\' * (2 * $slashes))); [void]$result.Append('"')
    $result.ToString()
}
function Invoke-PosNative {
    [CmdletBinding()]
    param([Parameter(Mandatory)][string]$Exe,[string[]]$Arguments=@(),[AllowEmptyString()][string]$InputText='',
          [string]$WorkingDirectory='', [string]$LogFile='', [int]$TimeoutSeconds=120, [switch]$AllowFailure,[string]$InputFile='')
    $start = New-Object Diagnostics.ProcessStartInfo
    $start.FileName = $Exe
    $start.Arguments = (($Arguments | ForEach-Object { ConvertTo-PosNativeArgument $_ }) -join ' ')
    $start.UseShellExecute = $false; $start.CreateNoWindow = $true
    $start.RedirectStandardInput = $true; $start.RedirectStandardOutput = $true; $start.RedirectStandardError = $true
    if ($WorkingDirectory) { $start.WorkingDirectory = $WorkingDirectory }
    $process = New-Object Diagnostics.Process; $process.StartInfo = $start
    try {
        # .NET Framework initializes redirected stdin from Console.InputEncoding and
        # auto-flushes its preamble during Start(). Use UTF-8 without BOM so SQL and
        # file streams are transmitted byte-for-byte, then restore the host setting.
        $oldInputEncoding=[Console]::InputEncoding
        try {
            [Console]::InputEncoding=[Text.UTF8Encoding]::new($false)
            if($start.PSObject.Properties['StandardInputEncoding']){$start.StandardInputEncoding=[Text.UTF8Encoding]::new($false)}
            if (-not $process.Start()) { throw 'Native program could not start.' }
        }finally{[Console]::InputEncoding=$oldInputEncoding}
        $outTask = $process.StandardOutput.ReadToEndAsync(); $errTask = $process.StandardError.ReadToEndAsync()
        if($InputFile -and $InputText.Length -gt 0){throw 'Specify only one native stdin source.'}
        if($InputFile){
            $source=[IO.File]::OpenRead((Resolve-Path -LiteralPath $InputFile).ProviderPath)
            try{$copy=$source.CopyToAsync($process.StandardInput.BaseStream);if(-not $copy.Wait($TimeoutSeconds*1000)){$process.Kill();$process.WaitForExit();throw 'Native stdin stream timed out.'};$copy.GetAwaiter().GetResult()|Out-Null}
            finally{$source.Dispose()}
        }elseif ($InputText.Length -gt 0) {
            $bytes = [Text.Encoding]::UTF8.GetBytes($InputText)
            try { $process.StandardInput.BaseStream.Write($bytes,0,$bytes.Length); $process.StandardInput.BaseStream.Flush() }
            finally { [Array]::Clear($bytes,0,$bytes.Length) }
        }
        # Close the binary pipe, not StreamWriter: Windows .NET Framework can emit
        # its encoding preamble when the writer is closed after raw byte writes.
        $process.StandardInput.BaseStream.Close()
        if (-not $process.WaitForExit($TimeoutSeconds * 1000)) { $process.Kill(); $process.WaitForExit(); throw 'Native program timed out.' }
        $out = $outTask.GetAwaiter().GetResult(); $err = $errTask.GetAwaiter().GetResult(); $code = $process.ExitCode
        if ($LogFile) {
            # Do not record arguments or stdin; SQL/client error messages can contain temporary credentials.
            $safe = ($out + "`n" + $err) -replace '(?i)[a-f0-9]{64}', '[redacted]'
            if ($safe.Length -gt 65536) { $safe = $safe.Substring(0,65536) }
            [IO.File]::AppendAllText($LogFile, ("{0:o} {1} exit={2}`r`n{3}`r`n" -f [DateTime]::UtcNow,[IO.Path]::GetFileName($Exe),$code,$safe), [Text.UTF8Encoding]::new($false))
        }
        if ($code -ne 0 -and -not $AllowFailure) { throw ("{0} failed (exit {1}); see private installation log." -f [IO.Path]::GetFileName($Exe),$code) }
        [pscustomobject]@{ ExitCode=$code; Output=$out }
    } finally { $process.Dispose() }
}
function Get-PosRuntimeEntries {
    param([Parameter(Mandatory)][string]$Root)
    $rootPath=(Resolve-Path -LiteralPath $Root).ProviderPath.TrimEnd([char[]]@('\','/'))
    $rootItem=Get-Item -LiteralPath $rootPath -Force
    if (($rootItem.Attributes -band [IO.FileAttributes]::ReparsePoint) -ne 0 -or -not $rootItem.PSIsContainer) { throw 'Runtime bundle root must be a regular directory.' }
    $pending=New-Object 'System.Collections.Generic.Stack[string]'; $pending.Push($rootPath)
    while ($pending.Count) {
        $dir=$pending.Pop()
        foreach($item in Get-ChildItem -LiteralPath $dir -Force) {
            if (($item.Attributes -band [IO.FileAttributes]::ReparsePoint) -ne 0) { throw 'Runtime bundle contains a link or junction.' }
            if ($item.PSIsContainer) { $pending.Push($item.FullName); continue }
            $relative=$item.FullName.Substring($rootPath.Length+1).Replace('\','/')
            if ($relative -ceq 'runtime-manifest.json') { continue }
            if ($relative -cnotmatch '^(?:(?:apache|php|mariadb)/|prerequisites/(?:vc-redist\.json|vc_redist\.x64\.exe)$)' -or $relative -match '[<>:"|?*\x00-\x1f]' -or ($relative.Split('/') | Where-Object { $_ -in @('','.','..') -or $_ -match '[. ]$' })) { throw 'Runtime bundle contains an unsafe or unexpected path.' }
            [pscustomobject]@{ Path=$relative; Bytes=[long]$item.Length; Sha256=(Get-FileHash -LiteralPath $item.FullName -Algorithm SHA256).Hash.ToLowerInvariant(); FullPath=$item.FullName }
        }
    }
}
function Copy-PosVerifiedRuntime {
    param([Parameter(Mandatory)][string]$Bundle,[Parameter(Mandatory)][string]$Destination,[Parameter(Mandatory)][ValidatePattern('^[a-fA-F0-9]{64}$')][string]$ExpectedManifestHash)
    $manifestPath=Join-Path $Bundle 'runtime-manifest.json'
    if (-not (Test-Path -LiteralPath $manifestPath -PathType Leaf) -or (Get-Item -LiteralPath $manifestPath -Force).Length -gt 20MB -or (((Get-Item -LiteralPath $manifestPath -Force).Attributes -band [IO.FileAttributes]::ReparsePoint) -ne 0)) { throw 'Runtime manifest missing or unsafe.' }
    $manifestBytes=[IO.File]::ReadAllBytes((Resolve-Path -LiteralPath $manifestPath).ProviderPath)
    if ($manifestBytes.Length -gt 20MB) { throw 'Runtime manifest is oversized.' }
    $sha=[Security.Cryptography.SHA256]::Create()
    try { $manifestHash=([BitConverter]::ToString($sha.ComputeHash($manifestBytes))).Replace('-','') } finally { $sha.Dispose() }
    if ($manifestHash -ine $ExpectedManifestHash) { throw 'Runtime manifest hash does not match the independently trusted hash.' }
    $manifest=[Text.Encoding]::UTF8.GetString($manifestBytes) | ConvertFrom-Json
    if ($manifest.format -ne 1) { throw 'Unsupported runtime manifest format.' }
    $files=@($manifest.files)
    if ($files.Count -lt 1 -or $files.Count -gt 40000) { throw 'Invalid runtime manifest size.' }
    $expected=[System.Collections.Generic.Dictionary[string,object]]::new([StringComparer]::OrdinalIgnoreCase); $total=[long]0
    foreach($file in $files) {
        if ($file.path -cnotmatch '^(?:(?:apache|php|mariadb)/|prerequisites/(?:vc-redist\.json|vc_redist\.x64\.exe)$)' -or $file.sha256 -cnotmatch '^[a-f0-9]{64}$' -or [long]$file.bytes -lt 0 -or $expected.ContainsKey([string]$file.path)) { throw 'Invalid runtime manifest entry.' }
        $total += [long]$file.bytes; if ($total -gt 4GB) { throw 'Runtime bundle is oversized.' }
        $expected.Add([string]$file.path,$file)
    }
    $actual=@(Get-PosRuntimeEntries -Root $Bundle)
    if ($actual.Count -ne $files.Count) { throw 'Runtime bundle has unsigned or missing files.' }
    foreach($file in $actual) {
        if (-not $expected.ContainsKey($file.Path)) { throw 'Unsigned runtime file.' }
        $record=$expected[$file.Path]
        if ($file.Path -cne $record.path -or $file.Bytes -ne [long]$record.bytes -or $file.Sha256 -cne $record.sha256) { throw 'Runtime file integrity failure.' }
    }
    foreach($required in @('apache/bin/httpd.exe','apache/conf/mime.types','php/php.exe','php/php8ts.dll','php/php8apache2_4.dll','mariadb/bin/mariadbd.exe','mariadb/bin/mariadb.exe','mariadb/bin/mariadb-admin.exe','mariadb/bin/mariadb-install-db.exe','mariadb/bin/mariadb-dump.exe')) { if (-not $expected.ContainsKey($required)) { throw "Runtime bundle missing $required" } }
    if (Test-Path -LiteralPath $Destination) { throw 'Runtime destination must be new.' }
    [void](New-Item -ItemType Directory -Path $Destination)
    foreach($file in $actual) {
        $target=Join-Path $Destination ($file.Path.Replace('/','\'))
        $parent=Split-Path -Parent $target; if (-not(Test-Path -LiteralPath $parent)) { [void](New-Item -ItemType Directory -Path $parent -Force) }
        Copy-Item -LiteralPath $file.FullPath -Destination $target
        if ((Get-FileHash -LiteralPath $target -Algorithm SHA256).Hash -ine $file.Sha256 -or (Get-Item -LiteralPath $target).Length -ne $file.Bytes) { throw 'Runtime copy failed integrity verification.' }
    }
    [pscustomobject]@{ files=$actual.Count; manifest_sha256=$ExpectedManifestHash.ToLowerInvariant() }
}
Export-ModuleMember -Function Invoke-PosNative, ConvertTo-PosNativeArgument, Get-PosRuntimeEntries, Copy-PosVerifiedRuntime
