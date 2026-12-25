#Requires -Version 5.1
#Requires -RunAsAdministrator
[CmdletBinding()]param(
    [Parameter(Mandatory)][string]$Lab,
    [Parameter(Mandatory)][ValidatePattern('^[1-9][0-9]{0,19}$')][string]$BaseArtifactId,
    [Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{64}$')][string]$BaseArtifactSha256,
    [Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{64}$')][string]$BaseRootSha256,
    [Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{64}$')][string]$ReviewerPin,
    [Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{64}$')][string]$OwnerPin,
    [Parameter(Mandatory)][ValidateSet('beta','stable')][string]$BaseDomain,
    [Parameter(Mandatory)][ValidatePattern('^[0-9]+\.[0-9]+\.[0-9]+$')][string]$TargetVersion,
    [Parameter(Mandatory)][ValidateRange(2,2147483647)][int]$TargetSequence
)
Set-StrictMode -Version Latest
$ErrorActionPreference='Stop'
if($env:GITHUB_ACTIONS -cne 'true' -or $env:GITHUB_REPOSITORY -cne 'e-proo/pos' -or $env:GITHUB_REF -cne 'refs/heads/pos/development' -or $env:GITHUB_EVENT_NAME -cne 'workflow_dispatch' -or $env:GITHUB_RUN_ID -cnotmatch '^[0-9]+$' -or $env:GITHUB_SHA -cnotmatch '^[a-f0-9]{40}$'){throw 'Manually authorized disposable development-branch runner only.'}
if(-not $env:POS_MANAGER_ARTIFACT_TOKEN){throw 'Read-only GitHub artifact token required.'}
$labRoot=(Resolve-Path -LiteralPath $Lab).ProviderPath
$runner=(Resolve-Path -LiteralPath $env:RUNNER_TEMP).ProviderPath
if(-not $labRoot.StartsWith($runner+'\',[StringComparison]::OrdinalIgnoreCase)){throw 'Candidate lab must remain under hosted runner temp.'}
$root='C:\POSLabCand'+$env:GITHUB_RUN_ID
$prefix=Split-Path -Leaf $root
if(Test-Path -LiteralPath $root){throw 'Unexpected existing candidate installation.'}
$work=Join-Path $labRoot ('manager-candidate-'+$env:GITHUB_RUN_ID)
$proofDir=Join-Path $labRoot 'manager-review-candidate'
if((Test-Path -LiteralPath $work) -or (Test-Path -LiteralPath $proofDir)){throw 'Candidate work and evidence directories must be new.'}
[void][IO.Directory]::CreateDirectory($work)
Import-Module (Join-Path $PSScriptRoot 'PosManagerCandidateReview.psm1') -Force
function Sha([string]$Path){(Get-FileHash -LiteralPath $Path -Algorithm SHA256).Hash.ToLowerInvariant()}
$zip=Join-Path $work 'approved-base.zip';$inputFolder=Join-Path $work 'review-input'
# Token is ephemeral read-only and curl does not forward authorization to a
# different redirect host. Exact independently supplied SHA pins the bytes.
& curl.exe --proto '=https' --proto-redir '=https' --location --fail --silent --show-error --max-filesize 67108864 --header ('Authorization: Bearer '+$env:POS_MANAGER_ARTIFACT_TOKEN) --header 'Accept: application/vnd.github+json' --output $zip ('https://api.github.com/repos/e-proo/pos/actions/artifacts/'+$BaseArtifactId+'/zip')
if($LASTEXITCODE -ne 0 -or (Sha $zip) -cne $BaseArtifactSha256){throw 'Exact independently approved base artifact could not be downloaded.'}
Remove-Item Env:POS_MANAGER_ARTIFACT_TOKEN -ErrorAction SilentlyContinue
$allowed=@{'root.json'=2MB;'base-ci.json'=2MB;'base-owner.json'=2MB;'reviewer.pem'=8KB;'owner.pem'=8KB;'bootstrap.zip'=16MB;'base-delivery/catalog.json'=2MB;'base-delivery/package.json'=2MB;'base-delivery/manifest.json'=2MB;'base-delivery/release.zip'=32MB}
Expand-PosExactReviewZip $zip $inputFolder $allowed
$baseDelivery=Join-Path $inputFolder 'base-delivery'
$baseArgs=@($baseDelivery,(Join-Path $inputFolder 'root.json'),$BaseRootSha256,$BaseDomain,(Join-Path $inputFolder 'base-ci.json'),(Join-Path $inputFolder 'base-owner.json'),(Join-Path $inputFolder 'reviewer.pem'),$ReviewerPin,(Join-Path $inputFolder 'owner.pem'),$OwnerPin)
$review=& php (Join-Path $PSScriptRoot '..\deployment\pos-manager-base-review.php') @baseArgs $env:GITHUB_SHA $TargetVersion ([string]$TargetSequence)|ConvertFrom-Json
if($LASTEXITCODE -ne 0 -or $review.state -cne 'verified_base_input' -or $review.native_candidate_accepted -or (Sha (Join-Path $inputFolder 'bootstrap.zip')) -cne $review.base_bootstrap_archive_sha256){throw 'Independently approved prior manager and fixed bootstrap did not verify.'}
# The original fixed bootstrap is separate from the prior manager archive.
# Test exact reviewed prior bytes; a newly built launcher must not silently
# stand in for what clients already have.
$fixed=@{}
foreach($name in @('PosManagerRelease.php','PosManagerControl.php','pos-manager.php','PosApplicationPackage.php','PosApplicationPlan.php','PosRelease.php','PosUpdateTrust.php','PosUpdateTrustStore.php','PosRuntimePackage.php','PosRuntimePlan.php','PosRuntimeControl.php','pos-runtime-control.php','pos-runtime-package.php','PosVcRuntimeControl.php','pos-vc-runtime-control.php','PosDatabaseLogicalFingerprint.php','pos-db-fingerprint.php','windows/Invoke-PosMaintenance.ps1','windows/PosNative.psm1','windows/PosRuntimeNative.psm1','windows/PosMariaRuntimeNative.psm1','windows/PosLanNative.psm1','windows/PosMaintenanceNative.psm1','windows/PosVcRuntime.psm1')){$fixed[$name]=4MB}
$priorBootstrap=Join-Path $work 'old-bootstrap'
Expand-PosExactReviewZip (Join-Path $inputFolder 'bootstrap.zip') $priorBootstrap $fixed
$currentProbe=Import-Module (Join-Path $PSScriptRoot '..\deployment\windows\PosRuntimeNative.psm1') -Force -PassThru
$originalBootstrap=& $currentProbe {param($path) Get-PosRuntimeTreeDigest $path} $priorBootstrap
if($originalBootstrap -cne $review.base_bootstrap_sha256){throw 'Prior fixed bootstrap tree lacks exact independent approval.'}
$dist=Join-Path $labRoot 'distribution'
$runtimePin=([IO.File]::ReadAllText((Join-Path $labRoot 'runtime-sha.txt'))).Trim().ToLowerInvariant()
$pub=Join-Path $labRoot 'lab-public.pem'
$admin=ConvertTo-SecureString ('Fixture-Only-'+[Guid]::NewGuid().ToString('N')+'!') -AsPlainText -Force
$created=$false;$success=$false
try{
    & (Join-Path $dist 'Install-POS.ps1') -ExpectedRuntimeManifestSha256 $runtimePin -ExpectedPublisherKeySha256 (Sha $pub) -InstallRoot $root -ServicePrefix $prefix -HttpPort 18101 -DatabasePort 13311 -AdminPassword $admin -ConfirmFreshInstall -ConfirmLabUse|Out-Null
    $created=$true
    $native=Import-Module (Join-Path $root 'management\windows\PosRuntimeNative.psm1') -Force -PassThru
    $bootstrap=Join-Path $root 'bootstrap'
    if(Test-Path -LiteralPath $bootstrap){throw 'Unexpected prior bootstrap on new isolated installation.'}
    [void][IO.Directory]::CreateDirectory($bootstrap)
    & $native {param($path) Assert-PosRuntimeAdminPath $path} $bootstrap
    foreach($name in $fixed.Keys){
        $src=Join-Path $priorBootstrap $name.Replace('/','\');$dst=Join-Path $bootstrap $name.Replace('/','\')
        [void][IO.Directory]::CreateDirectory((Split-Path -Parent $dst))
        [IO.File]::Copy($src,$dst,$false)
    }
    $bootstrapBefore=& $native {param($path) Get-PosRuntimeTreeDigest $path} $bootstrap
    if($bootstrapBefore -cne $originalBootstrap){throw 'Exact prior fixed bootstrap not preserved by installation.'}
    function Measure-Installation{
        & $native {
            param($r)
            $I=Get-PosMaintenanceInstall $r
            Assert-PosRuntimeOwnedServices $I -Running
            $logical=Get-PosMariaLogicalProof $I
            $runtime=Get-PosWebRuntimeVersions $I
            $schema=Get-PosRuntimeSchema $I
            $static=@(Get-PosRuntimeStaticIdentity $I)
            if(-not $logical.logical.sha256 -or -not $logical.privileges.sha256 -or -not $schema -or $static.Count -lt 5){throw 'Incomplete actual preservation proof.'}
            [pscustomobject]@{logical=$logical.logical.sha256;grants=$logical.privileges.sha256;runtime=$runtime;schema=$schema;static=($static -join ';');ready=(Test-PosRuntimeHttp $I)}
        } $root
    }
    $measured=Measure-Installation
    $rtFile=Join-Path $work 'runtime.json'
    [IO.File]::WriteAllText($rtFile,($measured.runtime|ConvertTo-Json -Compress),[Text.UTF8Encoding]::new($false))
    $out=Join-Path $work 'prepared';[void][IO.Directory]::CreateDirectory($out)
    $prepared=& php (Join-Path $PSScriptRoot 'pos-native-manager-candidate-input.php') @baseArgs $TargetVersion ([string]$TargetSequence) (Get-Location).Path $out $rtFile ([string]$measured.schema)|ConvertFrom-Json
    if($LASTEXITCODE -ne 0 -or $prepared.commercial -or $prepared.native_candidate_accepted -or $prepared.base_ci_sha256 -cne $review.base_ci_sha256 -or $prepared.base_bootstrap_sha256 -cne $originalBootstrap -or $prepared.dependency_app_required_manager -cne $TargetVersion){throw 'Exact candidate input was not rebound to the measured isolated runtime.'}

    $launcher=Join-Path $bootstrap 'windows\Invoke-PosMaintenance.ps1'
    $base=Join-Path $out 'base-delivery';$candidate=Join-Path $out 'candidate-delivery';$application=Join-Path $out 'app-dependency-delivery'
    & $launcher -InstallRoot $root -Action Initialize -TrustRootFile (Join-Path $out 'lab-root.json') -ExpectedRootSha256 $prepared.lab_root_sha256 -TrustDomain beta -PackageDirectory $base -ConfirmInitialize|Out-Null
    function Status{& $launcher -InstallRoot $root -Action Status|ConvertFrom-Json}
    function Denied([scriptblock]$action,[string]$message){$denied=$false;try{& $action|Out-Null}catch{$denied=$true};if(-not $denied){throw $message}}
    $descriptorPath=Join-Path $root 'control\update-trust.json'
    $prior=[IO.File]::ReadAllText($descriptorPath)|ConvertFrom-Json
    $status=Status
    if($status.manager -cne $prepared.base_version -or $status.manager_sequence -ne $prepared.base_sequence -or $status.application_sequence -ne 1 -or $prior.manager_manifest_sha256 -cne $prepared.base_manifest_sha256){throw 'Exact prior approved manager not installed by exact prior bootstrap.'}
    $initial=Measure-Installation
    $servicesBefore=@(Get-CimInstance Win32_Service|Where-Object{$_.Name -in @("$prefix-Apache","$prefix-MariaDB")}|Sort-Object Name|Select-Object Name,ProcessId|ConvertTo-Json -Compress)
    Denied {& $launcher -InstallRoot $root -Action Import -PackageDirectory $application} 'Prior manager incorrectly accepted application requiring target.'
    $bad=Join-Path $work 'corrupt-candidate';Copy-Item -LiteralPath $candidate -Destination $bad -Recurse
    [IO.File]::AppendAllText((Join-Path $bad 'release.zip'),'tampered fixture')
    Denied {& $launcher -InstallRoot $root -Action ManagerUpdate -PackageDirectory $bad} 'Corrupt candidate was accepted.'
    if((Status).manager_sequence -ne $prepared.base_sequence){throw 'Corrupt candidate changed manager pointer.'}
    $php=Join-Path $root 'runtime\php\php.exe';$ini=Join-Path $root 'config\php\php.ini';$managerTool=Join-Path $bootstrap 'pos-manager.php'
    & $php -c $ini $managerTool prepare $root $candidate ([string]$initial.schema)|Out-Null
    if($LASTEXITCODE -ne 0 -or -not(Test-Path -LiteralPath (Join-Path $root 'control\manager-pending.json'))){throw 'Actual interrupted manager preparation could not be exercised.'}
    & $launcher -InstallRoot $root -Action RecoverManager|Out-Null
    if((Status).manager_sequence -ne $prepared.base_sequence -or (Test-Path -LiteralPath (Join-Path $root 'control\manager-pending.json'))){throw 'Interrupted candidate changed previously approved manager.'}
    & $launcher -InstallRoot $root -Action ManagerUpdate -PackageDirectory $candidate|Out-Null
    $status=Status;$target=[IO.File]::ReadAllText($descriptorPath)|ConvertFrom-Json
    if($status.manager -cne $TargetVersion -or $status.manager_sequence -ne $TargetSequence -or $status.application_sequence -ne 1 -or $target.manager_manifest_sha256 -cne $prepared.target_manifest_sha256){throw 'Target exact manager bytes did not commit through prior fixed launcher.'}
    Denied {& $launcher -InstallRoot $root -Action ManagerUpdate -PackageDirectory $candidate} 'Committed exact manager replay accepted.'
    Denied {& $launcher -InstallRoot $root -Action ManagerUpdate -PackageDirectory $base} 'Prior manager replay accepted.'
    $after=Measure-Installation
    $servicesAfter=@(Get-CimInstance Win32_Service|Where-Object{$_.Name -in @("$prefix-Apache","$prefix-MariaDB")}|Sort-Object Name|Select-Object Name,ProcessId|ConvertTo-Json -Compress)
    $bootstrapAfter=& $native {param($path) Get-PosRuntimeTreeDigest $path} $bootstrap
    if($bootstrapAfter -cne $bootstrapBefore -or $after.logical -cne $initial.logical -or $after.grants -cne $initial.grants -or $after.schema -ne $initial.schema -or $after.static -cne $initial.static -or (ConvertTo-Json $after.runtime -Compress) -cne (ConvertTo-Json $initial.runtime -Compress) -or ($servicesBefore -join ',') -cne ($servicesAfter -join ',') -or -not $after.ready){throw 'Manager-only update changed fixed bootstrap, live database/grants, services, runtime or app/LAN identity.'}
    $verified=& $launcher -InstallRoot $root -Action Import -PackageDirectory $application|ConvertFrom-Json
    if($verified.state -cne 'verified_import' -or $verified.active -or (Status).application_sequence -ne 1){throw 'Application requiring target manager was not verified independently.'}
    & $launcher -InstallRoot $root -Action Apply -PackageDirectory $application -ConfirmMaintenance|Out-Null
    if((Status).application_sequence -ne 2 -or (Status).manager_sequence -ne $TargetSequence -or (Invoke-WebRequest -Uri 'http://127.0.0.1:18101/login' -UseBasicParsing -TimeoutSec 10).StatusCode -ne 200){throw 'App dependency did not activate after exact manager update.'}
    if((Sha (Join-Path $candidate 'release.zip')) -cne $prepared.target_archive_sha256 -or (Sha (Join-Path $candidate 'manifest.json')) -cne $prepared.target_manifest_sha256){throw 'Exact candidate bytes changed during actual testing.'}
    $report=[ordered]@{format=1;commit=$env:GITHUB_SHA;manifest_sha256=$prepared.target_manifest_sha256;archive_sha256=$prepared.target_archive_sha256;native_run_id=[long]$env:GITHUB_RUN_ID;base_origin='approved_release';base_commit=$prepared.base_commit;base_ci_sha256=$prepared.base_ci_sha256;base_owner_sha256=$prepared.base_owner_sha256;base_root_sha256=$prepared.base_root_sha256;base_catalog_sha256=$prepared.base_catalog_sha256;base_envelope_sha256=$prepared.base_envelope_sha256;base_bootstrap_sha256=$bootstrapBefore;base_bootstrap_archive_sha256=$prepared.base_bootstrap_archive_sha256;target_bootstrap_sha256=$bootstrapAfter;base_version=$prepared.base_version;base_sequence=[int]$prepared.base_sequence;base_manifest_sha256=$prepared.base_manifest_sha256;base_archive_sha256=$prepared.base_archive_sha256;target_version=$TargetVersion;target_sequence=$TargetSequence;runtime_versions=$initial.runtime;schema_version=[long]$initial.schema;checks=[ordered]@{signed_update=$true;corrupt_denied=$true;interrupted_recovery=$true;replay_denied=$true;app_requires_target=$true;app_preserved=$true;runtime_preserved=$true;db_grants_preserved=$true;lan_preserved=$true;service_pids_preserved=$true;http_ready=$true}}
    $success=$true
}finally{
    # Never remove or stop any other installation. A fresh failed install may
    # have left a failure journal, so leave it to the ephemeral runner cleanup.
    if($created -and (Test-Path -LiteralPath $root)){
        & (Join-Path $dist 'deployment\windows\Remove-PosLab.ps1') -InstallRoot $root -ExpectedServicePrefix $prefix -ConfirmRemoveLab -DiscardTrialData|Out-Null
        if(Test-Path -LiteralPath $root){throw 'Disposable candidate installation not removed.'}
    }
}
if(-not $success){throw 'Candidate must not produce reviewed artifact without actual native acceptance.'}
[void][IO.Directory]::CreateDirectory($proofDir)
foreach($name in @('release.zip','manifest.json')){[IO.File]::Copy((Join-Path $candidate $name),(Join-Path $proofDir $name),$false)}
[IO.File]::WriteAllText((Join-Path $proofDir 'manager-acceptance.json'),($report|ConvertTo-Json -Depth 8),[Text.UTF8Encoding]::new($false))
Write-Host 'PASS exact independently approved prior manager and fixed bootstrap; actual signed candidate corruption/recovery/replay, unchanged financial/grant/service/boot identity, application dependency activates afterward. Unsigned review evidence only.'
