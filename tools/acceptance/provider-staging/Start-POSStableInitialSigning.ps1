#Requires -Version 5.1
<# Trusted offline publisher workstation only. Explicit exact local initial
   Stable owner-test ceremony, no publication approval or Windows trust. #>
[CmdletBinding()]
param(
    [Parameter(Mandatory)][string]$PhpExe,
    [Parameter(Mandatory)][string]$KeyDirectory,
    [Parameter(Mandatory)][string]$PublicDirectory,
    [Parameter(Mandatory)][string]$InputDirectory,
    [Parameter(Mandatory)][string]$PlanFile,
    [Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{64}$')][string]$ExpectedPlanSha256,
    [Parameter(Mandatory)][string]$OutputDirectory,
    [switch]$ConfirmOwnerLocalInitialTestOnly,
    [SecureString]$FixturePassphrase
)
Set-StrictMode -Version Latest
$ErrorActionPreference='Stop'
if($env:OS -ne 'Windows_NT' -or -not $ConfirmOwnerLocalInitialTestOnly){throw 'Explicit local initial owner-test approval on offline Windows publisher workstation required.'}
$repo=Split-Path -Parent (Split-Path -Parent (Split-Path -Parent $PSScriptRoot))
$deployment=Join-Path $repo 'tools\deployment'
$tool=Join-Path $deployment 'pos-stable-initial-review.php'
Import-Module (Join-Path $deployment 'windows\PosNative.psm1') -Force
$php=(Resolve-Path -LiteralPath $PhpExe).ProviderPath
function Check-Path([string]$Path,[bool]$Exists,[bool]$Directory){
    $full=[IO.Path]::GetFullPath($Path).TrimEnd([char]'\')
    if($full -cnotmatch '^[A-Za-z]:\\[^<>:"|?*]+$' -or $full.StartsWith($repo+'\',[StringComparison]::OrdinalIgnoreCase) -or $full -match '(?i)\\(?:POSFieldLocal|POSLabLocal|POSFieldBeta|POSClientTrial|POSFinalPilot|OneDrive|Dropbox|Google Drive)(?:\\|$)'){throw 'Use local dedicated offline candidate paths outside installations/repositories and synced folders.'}
    $drive=[IO.DriveInfo]::new([IO.Path]::GetPathRoot($full))
    if($drive.DriveType -notin @([IO.DriveType]::Fixed,[IO.DriveType]::Removable)){throw 'Network custody paths are not accepted.'}
    if((Test-Path -LiteralPath $full) -ne $Exists){throw 'Expected existing input/new output path.'}
    $item=Get-Item -LiteralPath $(if($Exists){$full}else{Split-Path -Parent $full}) -Force
    if($item.PSIsContainer -ne $(if($Exists){$Directory}else{$true}) -or ($item.Attributes -band [IO.FileAttributes]::ReparsePoint)){throw 'Unexpected or linked local candidate path.'}
    $parent=if($item.PSIsContainer){$item}else{$item.Directory}
    while($parent){
        if($parent -isnot [IO.DirectoryInfo] -or ($parent.Attributes -band [IO.FileAttributes]::ReparsePoint) -or (Test-Path -LiteralPath (Join-Path $parent.FullName '.git')) -or (Test-Path -LiteralPath (Join-Path $parent.FullName 'control\installed.json'))){throw 'Unsafe candidate ancestor.'}
        $parent=$parent.Parent
    }
    return $full
}
$keys=Check-Path $KeyDirectory $true $true
$pub=Check-Path $PublicDirectory $true $true
$reviewInput=Check-Path $InputDirectory $true $true
$plan=Check-Path $PlanFile $true $false
$out=Check-Path $OutputDirectory $false $true
foreach($p in @($pub,$reviewInput,(Split-Path -Parent $plan),$out)){
    if($p -ieq $keys -or $p.StartsWith($keys+'\',[StringComparison]::OrdinalIgnoreCase) -or $keys.StartsWith($p+'\',[StringComparison]::OrdinalIgnoreCase)){throw 'Public and private signing paths must remain independent.'}
}
foreach($p in @($pub,$reviewInput)){if($out -ieq $p -or $out.StartsWith($p+'\',[StringComparison]::OrdinalIgnoreCase)){throw 'Candidate output must be separate from all input folders.'}}
$fixtureArgs=@()
if($FixturePassphrase){
    if($env:GITHUB_ACTIONS -cne 'true' -or -not $env:RUNNER_TEMP -or @(@($keys,$pub,$reviewInput,$plan,$out)|Where-Object {-not $_.StartsWith($env:RUNNER_TEMP+'\',[StringComparison]::OrdinalIgnoreCase)}).Count){throw 'Fixture only on hosted CI under runner temp.'}
    $fixtureArgs=@('--synthetic-hosted-ci-fixture')
}
$sid=[Security.Principal.WindowsIdentity]::GetCurrent().User.Value
function VerifyProtected([string]$Path,[bool]$Directory){
    $item=Get-Item -LiteralPath $Path -Force
    if($item.PSIsContainer -ne $Directory -or ($item.Attributes -band [IO.FileAttributes]::ReparsePoint)){throw 'Private custody entry is unsafe.'}
    $acl=Get-Acl -LiteralPath $Path
    if($acl.GetOwner([Security.Principal.SecurityIdentifier]).Value -notin @($sid,'S-1-5-18','S-1-5-32-544') -or ($Directory -and -not $acl.AreAccessRulesProtected)){throw 'Unexpected private custody owner or DACL.'}
    $full=@()
    foreach($ace in $acl.GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier])){
        if($ace.AccessControlType -ne [Security.AccessControl.AccessControlType]::Allow -or $ace.IdentityReference.Value -notin @($sid,'S-1-5-18')){throw 'Unexpected private custody permission.'}
        if(($ace.FileSystemRights -band [Security.AccessControl.FileSystemRights]::FullControl) -eq [Security.AccessControl.FileSystemRights]::FullControl -and
            (-not $Directory -or (($ace.InheritanceFlags -band [Security.AccessControl.InheritanceFlags]::ObjectInherit) -and ($ace.InheritanceFlags -band [Security.AccessControl.InheritanceFlags]::ContainerInherit))) -and
            $ace.PropagationFlags -eq [Security.AccessControl.PropagationFlags]::None){$full+=$ace.IdentityReference.Value}
    }
    foreach($id in @($sid,'S-1-5-18')){if($id -notin $full){throw 'Missing protected role access.'}}
}
VerifyProtected $keys $true
$roles=@('reviewer','owner','app-publisher','package','catalog')
foreach($role in $roles){
    VerifyProtected (Join-Path $keys $role) $true
    foreach($name in @('private.pem','public.pem','key-id.txt')){VerifyProtected (Join-Path $keys "$role\$name") $false}
}
$verified=(Invoke-PosNative -Exe $php -Arguments (@($tool,'inspect',$plan,$ExpectedPlanSha256,$reviewInput,$pub)+$fixtureArgs) -TimeoutSeconds 180).Output|ConvertFrom-Json
if($verified.state -cne 'owner_stable_initial_review_plan_verified' -or $verified.plan_sha256 -cne $ExpectedPlanSha256 -or $verified.commercial_approved -or $verified.publication_authorized){throw 'Reviewed local candidate plan not confirmed.'}
Write-Host 'Exact reviewed local Stable first-install candidate only; no customer installation, portal publication or Windows trust.'
Write-Host ($verified.plan|ConvertTo-Json -Depth 15)
if(-not $FixturePassphrase){
    if((Read-Host 'Reviewer: type REVIEW-INITIAL to attest the independently reviewed exact evidence') -cne 'REVIEW-INITIAL'){throw 'Independent review not approved.'}
    if((Read-Host 'Owner: type OWNER-INITIAL-TEST to approve signing these exact owner-workstation test bytes only') -cne 'OWNER-INITIAL-TEST'){throw 'Owner initial test not approved.'}
}
$values=New-Object 'System.Collections.Generic.List[string]';$secure=$null;$plain=$null;$inputText=$null
try{
    foreach($role in $roles){
        $secure=if($FixturePassphrase){$FixturePassphrase}else{Read-Host "$role key passphrase" -AsSecureString}
        $plain=[Net.NetworkCredential]::new('',$secure).Password
        $len=[Text.Encoding]::UTF8.GetByteCount($plain)
        if($len -lt 16 -or $len -gt 128 -or $plain -match '[\x00-\x1f\x7f]'){throw 'Passphrase outside local signing bounds.'}
        $values.Add($plain);$plain=$null;$secure=$null
    }
    $inputText=($values -join "`n")+"`n"
    $result=Invoke-PosNative -Exe $php -Arguments (@($tool,'sign',$plan,$ExpectedPlanSha256,$reviewInput,$pub,$keys,$out,'--confirm-owner-local-initial-test-only')+$fixtureArgs) -InputText $inputText -TimeoutSeconds 300
    $m=$result.Output|ConvertFrom-Json
    if($m.state -cne 'owner_stable_initial_candidate_signed' -or $m.commercial_approved -or $m.publication_authorized -or $m.installed -or $m.actual_machine_verified -or $m.plan_sha256 -cne $ExpectedPlanSha256 -or $m.root_sha256 -cne $verified.plan.facts.root_sha256 -or $m.application_archive_sha256 -cne $verified.plan.facts.application.archive_sha256 -or $m.manager.archive_sha256 -cne $verified.plan.facts.manager.archive_sha256){throw 'Local first-install signing result mismatch.'}
    $result.Output
}finally{$inputText=$null;$plain=$null;$secure=$null;$values.Clear()}
