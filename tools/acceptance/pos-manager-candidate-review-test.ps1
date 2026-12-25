#Requires -Version 5.1
Set-StrictMode -Version Latest
$ErrorActionPreference='Stop'
Import-Module (Join-Path $PSScriptRoot 'PosManagerCandidateReview.psm1') -Force
$root=Join-Path ([IO.Path]::GetTempPath()) ('pos-manager-input-'+[guid]::NewGuid().ToString('N'))
[void][IO.Directory]::CreateDirectory($root)
$count=0
function Check([bool]$Pass,[string]$Message){if(-not $Pass){throw "FAIL $Message"};$script:count++;Write-Host "PASS ${script:count}: $Message"}
function Zip([string]$Name,[object[]]$Entries){
    $path=Join-Path $root ($Name+'.zip')
    $z=[IO.Compression.ZipFile]::Open($path,[IO.Compression.ZipArchiveMode]::Create)
    try{foreach($e in $Entries){$part=$z.CreateEntry([string]$e[0]);$stream=$part.Open();try{$b=[Text.Encoding]::UTF8.GetBytes([string]$e[1]);$stream.Write($b,0,$b.Length)}finally{$stream.Dispose()}}}finally{$z.Dispose()}
    $path
}
function Reject([string]$Name,[object[]]$Entries,[hashtable]$Allowed){
    $zip=Zip $Name $Entries;$dir=Join-Path $root $Name
    $bad=$false;try{Expand-PosExactReviewZip $zip $dir $Allowed}catch{$bad=$true}
    Check ($bad -and -not(Test-Path -LiteralPath $dir)) $Name
}
try{
    $allowed=@{'root.json'=16;'base-delivery/manifest.json'=16}
    $valid=Zip 'valid' @(@('root.json','root'),@('base-delivery/',''),@('base-delivery/manifest.json','manifest'))
    $dest=Join-Path $root 'valid'
    Expand-PosExactReviewZip $valid $dest $allowed
    Check (([IO.File]::ReadAllText((Join-Path $dest 'root.json'))) -ceq 'root' -and ([IO.File]::ReadAllText((Join-Path $dest 'base-delivery/manifest.json'))) -ceq 'manifest') 'exact bounded archive extracted'
    $denied=$false;try{Expand-PosExactReviewZip $valid $dest $allowed}catch{$denied=$true}
    Check ($denied -and (Test-Path -LiteralPath (Join-Path $dest 'root.json'))) 'existing evidence never overwritten'
    Reject 'traversal denied' @(@('root.json','root'),@('../escape.txt','bad'),@('base-delivery/manifest.json','manifest')) $allowed
    Check (-not(Test-Path -LiteralPath (Join-Path $root 'escape.txt'))) 'traversal did not write outside destination'
    Reject 'case substitution denied' @(@('Root.json','root'),@('base-delivery/manifest.json','manifest')) $allowed
    Reject 'duplicate denied' @(@('root.json','root'),@('root.json','other'),@('base-delivery/manifest.json','manifest')) $allowed
    Reject 'missing denied' @(@('root.json','root')) $allowed
    Reject 'oversize denied' @(@('root.json',('a'*17)),@('base-delivery/manifest.json','manifest')) $allowed
    Reject 'zero-size file denied' @(@('root.json',''),@('base-delivery/manifest.json','manifest')) $allowed
    Reject 'extra directory denied' @(@('root.json','root'),@('windows/',''),@('base-delivery/manifest.json','manifest')) $allowed
    Reject 'unsafe caller allowlist denied' @(@('../escape.txt','bad')) @{'../escape.txt'=10}
    Check (-not(Test-Path -LiteralPath (Join-Path $root 'escape.txt'))) 'unsafe allowlist did not escape'
    Write-Host "Exact candidate review archive: $count checks passed."
}finally{Remove-Item -LiteralPath $root -Recurse -Force}
