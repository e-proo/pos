#Requires -Version 5.1
# Build/QA only. The entry point must already hold a verified and protected
# staging tree before treating the inventory as authority to run anything.
Set-StrictMode -Version Latest
$ErrorActionPreference='Stop'
function Assert-PosInstallerRelativePath([string]$Path){
    if([string]::IsNullOrEmpty($Path) -or $Path.Length -gt 240 -or $Path -cne $Path.Normalize([Text.NormalizationForm]::FormC) -or $Path -match '[\x00-\x1f\x7f<>:"|?*\\]'){throw 'installer_path_invalid'}
    foreach($part in $Path.Split('/')){
        if($part -in @('','.','..') -or $part.Length -gt 128 -or $part -match '[ .]$' -or $part -match '^(?:CON|PRN|AUX|NUL|COM[1-9\u00b9\u00b2\u00b3]|LPT[1-9\u00b9\u00b2\u00b3])(?:\.|$)'){throw 'installer_path_invalid'}
    }
}
function Assert-PosInstallerRegular([string]$Path,[bool]$Directory){
    if($env:OS -ne 'Windows_NT'){throw 'installer_windows_required'}
    $full=[IO.Path]::GetFullPath($Path)
    if($full -cnotmatch '^[A-Za-z]:\\'){throw 'installer_local_path_required'}
    $drive=[IO.DriveInfo]::new([IO.Path]::GetPathRoot($full))
    if($drive.DriveType -ne [IO.DriveType]::Fixed -or $drive.DriveFormat -ine 'NTFS'){throw 'installer_local_ntfs_required'}
    $item=Get-Item -LiteralPath $full -Force
    if($item.PSIsContainer -ne $Directory -or ($item.Attributes -band [IO.FileAttributes]::ReparsePoint)){throw 'installer_unsafe_entry'}
    $parent=if($Directory){$item.Parent}else{$item.Directory}
    while($parent){
        if($parent.Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'installer_unsafe_entry'}
        $parent=$parent.Parent
    }
    $item
}
function Assert-PosInstallerPlainFile([IO.FileInfo]$File){
    if($File.PSObject.Properties.Match('LinkType').Count -and $File.LinkType){throw 'installer_unsafe_entry'}
    $streams=@(Get-Item -LiteralPath $File.FullName -Stream * -ErrorAction Stop)
    if($streams.Count -ne 1 -or $streams[0].Stream -cne ':$DATA'){throw 'installer_named_stream'}
}
function Get-PosInstallerInventoryHash([string]$Json){
    $s=[Security.Cryptography.SHA256]::Create()
    try{([BitConverter]::ToString($s.ComputeHash([Text.UTF8Encoding]::new($false).GetBytes($Json)))).Replace('-','').ToLowerInvariant()}
    finally{$s.Dispose()}
}
function Get-PosInstallerPayloadInventory([string]$Root){
    $item=Assert-PosInstallerRegular $Root $true
    $base=$item.FullName.TrimEnd([char]'\')
    if($base -ieq [IO.Path]::GetPathRoot($item.FullName).TrimEnd([char]'\')){throw 'installer_root_required'}
    $records=[Collections.Generic.Dictionary[string,object]]::new([StringComparer]::OrdinalIgnoreCase)
    $pending=[Collections.Generic.Stack[string]]::new()
    $pending.Push($base);$total=[long]0;$files=0;$dirs=0
    while($pending.Count){
        $dir=$pending.Pop()
        foreach($entry in Get-ChildItem -LiteralPath $dir -Force){
            if(($entry.Attributes -band [IO.FileAttributes]::ReparsePoint) -or -not $entry.FullName.StartsWith($base+'\',[StringComparison]::OrdinalIgnoreCase)){throw 'installer_unsafe_entry'}
            $path=$entry.FullName.Substring($base.Length+1).Replace('\','/')
            Assert-PosInstallerRelativePath $path
            if($records.ContainsKey($path) -or $records.Count -ge 65000){throw 'installer_duplicate_or_limit'}
            if($entry.PSIsContainer){
                $records.Add($path,[ordered]@{path=$path;kind='directory'});$dirs++;$pending.Push($entry.FullName)
            }else{
                if($entry -isnot [IO.FileInfo] -or $entry.Length -lt 0 -or $entry.Length -gt 4GB -or $total+$entry.Length -gt 8GB){throw 'installer_size_limit'}
                Assert-PosInstallerPlainFile $entry
                $length=[long]$entry.Length
                $hash=(Get-FileHash -LiteralPath $entry.FullName -Algorithm SHA256).Hash.ToLowerInvariant()
                $after=Get-Item -LiteralPath $entry.FullName -Force
                if($after.PSIsContainer -or ($after.Attributes -band [IO.FileAttributes]::ReparsePoint) -or $after.Length -ne $length){throw 'installer_changed'}
                Assert-PosInstallerPlainFile $after
                $records.Add($path,[ordered]@{path=$path;kind='file';bytes=$length;sha256=$hash});$total+=$length;$files++
            }
        }
    }
    if($files -lt 1){throw 'installer_empty'}
    $paths=[Collections.Generic.List[string]]::new();foreach($path in $records.Keys){$paths.Add($path)};$paths.Sort([StringComparer]::Ordinal)
    $ordered=[Collections.Generic.List[object]]::new();foreach($path in $paths){$ordered.Add($records[$path])}
    $json=[ordered]@{format=1;kind='pos-installer-payload';files=$files;directories=$dirs;total_bytes=$total;entries=$ordered.ToArray()}|ConvertTo-Json -Depth 6 -Compress
    if([Text.Encoding]::UTF8.GetByteCount($json) -gt 32MB){throw 'installer_inventory_limit'}
    [pscustomobject]@{json=$json;sha256=(Get-PosInstallerInventoryHash $json);files=$files;directories=$dirs;total_bytes=$total}
}
function Get-PosInstallerExternalInventoryPath([string]$Root,[string]$InventoryPath){
    $base=(Assert-PosInstallerRegular $Root $true).FullName.TrimEnd([char]'\')+'\'
    $path=[IO.Path]::GetFullPath($InventoryPath)
    if($path.StartsWith($base,[StringComparison]::OrdinalIgnoreCase)){throw 'installer_inventory_must_be_external'}
    [void](Assert-PosInstallerRegular (Split-Path -Parent $path) $true)
    $path
}
function New-PosInstallerPayloadInventory([string]$Root,[string]$InventoryPath){
    $target=Get-PosInstallerExternalInventoryPath $Root $InventoryPath
    if(Test-Path -LiteralPath $target){throw 'installer_inventory_exists'}
    $result=Get-PosInstallerPayloadInventory $Root
    $raw=[Text.UTF8Encoding]::new($false).GetBytes($result.json)
    $f=[IO.File]::Open($target,[IO.FileMode]::CreateNew,[IO.FileAccess]::Write,[IO.FileShare]::None)
    try{$f.Write($raw,0,$raw.Length);$f.Flush($true)}finally{$f.Dispose()}
    [pscustomobject]@{state='payload_inventory_created';manifest_sha256=$result.sha256;files=$result.files;directories=$result.directories;total_bytes=$result.total_bytes;commercial_approved=$false}
}
function Test-PosInstallerPayloadInventory([string]$Root,[string]$InventoryPath,[string]$ExpectedManifestSha256){
    if($ExpectedManifestSha256 -cnotmatch '^[a-f0-9]{64}$'){throw 'installer_inventory_pin_required'}
    $path=Get-PosInstallerExternalInventoryPath $Root $InventoryPath
    $item=Assert-PosInstallerRegular $path $false
    Assert-PosInstallerPlainFile $item
    if($item.Length -lt 1 -or $item.Length -gt 32MB -or (Get-FileHash -LiteralPath $item.FullName -Algorithm SHA256).Hash.ToLowerInvariant() -cne $ExpectedManifestSha256){throw 'installer_inventory_pin_mismatch'}
    # No JSON is trusted or interpreted from the candidate: regenerate the exact
    # deterministic inventory and compare with the independently pinned digest.
    $actual=Get-PosInstallerPayloadInventory $Root
    if($actual.sha256 -cne $ExpectedManifestSha256){throw 'installer_inventory_content_mismatch'}
    [pscustomobject]@{state='payload_inventory_verified';manifest_sha256=$actual.sha256;files=$actual.files;directories=$actual.directories;total_bytes=$actual.total_bytes;changes_made=$false;executed=$false;commercial_approved=$false}
}
Export-ModuleMember -Function Assert-PosInstallerRelativePath,Get-PosInstallerPayloadInventory,New-PosInstallerPayloadInventory,Test-PosInstallerPayloadInventory
