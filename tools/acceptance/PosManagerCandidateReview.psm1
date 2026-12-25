#Requires -Version 5.1
Set-StrictMode -Version Latest
$ErrorActionPreference='Stop'
Add-Type -AssemblyName System.IO.Compression.FileSystem
function Expand-PosExactReviewZip([string]$Zip,[string]$Destination,[hashtable]$Allowed){
    if($Allowed.Count -lt 1 -or $Allowed.Count -gt 100){throw 'Invalid review allowlist.'}
    foreach($name in $Allowed.Keys){
        if($name -cnotmatch '^[A-Za-z0-9._-]+(?:/[A-Za-z0-9._-]+)*$' -or @($name.Split('/')|Where-Object{$_ -in @('.','..') -or $_ -match '[. ]$' -or $_ -match '^(?i:con|prn|aux|nul|com[1-9]|lpt[1-9])(?:\.|$)'}).Count -or [long]$Allowed[$name] -le 0 -or [long]$Allowed[$name] -gt 32MB){throw 'Unsafe review allowlist entry.'}
    }
    if(Test-Path -LiteralPath $Destination){throw 'Review extraction destination must be new.'}
    if((Get-Item -LiteralPath $Zip -Force).Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'Unsafe review archive.'}
    [void][IO.Directory]::CreateDirectory($Destination)
    $archive=$null;$complete=$false
    try{
        $archive=[IO.Compression.ZipFile]::OpenRead($Zip)
        $seen=[Collections.Generic.HashSet[string]]::new([StringComparer]::Ordinal)
        foreach($entry in $archive.Entries){
            # Only explicit directories and exact known entries are accepted.
            if($entry.FullName -cin @('base-delivery/','windows/') -and $entry.Length -eq 0 -and @($Allowed.Keys|Where-Object{$_.StartsWith($entry.FullName,[StringComparison]::Ordinal)}).Count){continue}
            $name=$entry.FullName
            if($name -cnotin @($Allowed.Keys) -or -not $seen.Add($name) -or $entry.Length -le 0 -or $entry.Length -gt [long]$Allowed[$name]){throw 'Unrecognized, oversized or duplicate review entry.'}
            $target=Join-Path $Destination $name.Replace('/','\')
            [void][IO.Directory]::CreateDirectory((Split-Path -Parent $target))
            $entryStream=$entry.Open();$output=[IO.File]::Open($target,[IO.FileMode]::CreateNew,[IO.FileAccess]::Write,[IO.FileShare]::None)
            try{
                $buf=New-Object byte[] 65536;[long]$total=0
                while(($read=$entryStream.Read($buf,0,$buf.Length)) -gt 0){$total+=$read;if($total -gt $entry.Length -or $total -gt [long]$Allowed[$name]){throw 'Review extraction exceeds declared size.'};$output.Write($buf,0,$read)}
                if($total -ne $entry.Length){throw 'Review extraction length differs.'}
                $output.Flush($true)
            }finally{$output.Dispose();$entryStream.Dispose()}
            if((Get-Item -LiteralPath $target).Length -ne $entry.Length){throw 'Review extraction length mismatch.'}
        }
        if($seen.Count -ne $Allowed.Count){throw 'Review archive inventory incomplete.'}
        $complete=$true
    }finally{if($archive){$archive.Dispose()};if(-not $complete -and (Test-Path -LiteralPath $Destination)){Remove-Item -LiteralPath $Destination -Recurse -Force}}
}
Export-ModuleMember -Function Expand-PosExactReviewZip
