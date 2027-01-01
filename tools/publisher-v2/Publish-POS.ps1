#Requires -Version 5.1
#Requires -RunAsAdministrator
[CmdletBinding()]param(
    [Parameter(Mandatory)][ValidateSet('beta','stable')][string]$Mode,
    [ValidatePattern('^[0-9]{1,4}\.[0-9]{1,4}\.[0-9]{1,4}$')][string]$NextVersion,
    [string]$RepoRoot=(Get-Location).Path,
    [string]$PlanPath,
    [string]$ArtifactZip
)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
function Sha([string]$p){(Get-FileHash -LiteralPath $p -Algorithm SHA256).Hash.ToLowerInvariant()}
function Json([string]$p){Get-Content -LiteralPath $p -Raw|ConvertFrom-Json}
function SaveJson([string]$p,$value){
    $t=$p+'.pending-'+[Guid]::NewGuid().ToString('N')
    try{
        [IO.File]::WriteAllText($t,($value|ConvertTo-Json -Depth 12 -Compress),[Text.UTF8Encoding]::new($false))
        if(Test-Path -LiteralPath $p){[IO.File]::Replace($t,$p,[NullString]::Value)}else{[IO.File]::Move($t,$p)}
    }finally{if(Test-Path -LiteralPath $t){Remove-Item -LiteralPath $t -Force}}
}
function CheckFile([string]$p,[string]$hash){
    $i=Get-Item -LiteralPath $p -Force
    if($i.PSIsContainer -or ($i.Attributes -band [IO.FileAttributes]::ReparsePoint) -or (Sha $p) -cne $hash){throw 'Publisher file integrity differs.'}
}
$engine=Json (Join-Path $PSScriptRoot 'ENGINE-SHA256.json')
foreach($e in $engine.PSObject.Properties){CheckFile (Join-Path $PSScriptRoot $e.Name) $e.Value}
$sid=[Security.Principal.WindowsIdentity]::GetCurrent().User.Value
$state=Join-Path $env:LOCALAPPDATA 'epro-POS-Publisher-v1'
if(-not(Test-Path -LiteralPath $state)){
    [void](New-Item -ItemType Directory -Path $state)
    & icacls.exe $state /inheritance:r /grant:r ('*'+$sid+':(OI)(CI)F') '*S-1-5-18:(OI)(CI)F'|Out-Null
    if($LASTEXITCODE -ne 0){throw 'Cannot protect local publisher state.'}
}
$acl=Get-Acl -LiteralPath $state
if((Get-Item -LiteralPath $state).Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'Linked publisher state refused.'}
foreach($ace in $acl.GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier])){
    if($ace.AccessControlType -ne [Security.AccessControl.AccessControlType]::Allow -or $ace.IdentityReference.Value -notin @($sid,'S-1-5-18')){throw 'Publisher state access differs.'}
}
$lock=[IO.File]::Open((Join-Path $state 'publisher.lock'),[IO.FileMode]::OpenOrCreate,[IO.FileAccess]::ReadWrite,[IO.FileShare]::None)
function NativePlan([string]$p){
    $v=(& node (Join-Path $PSScriptRoot 'ReleasePlan.mjs') $p|Out-String)|ConvertFrom-Json
    if($LASTEXITCODE -ne 0){throw 'Invalid reviewed release plan.'}
    $v
}
function Tag($plan){$plan.version.Replace('.','')+'-'+$plan.source.Substring(0,7)}
function Invoke-ReleaseGit([string[]]$argsList){
    $gitExe=(Get-Command git.exe -CommandType Application).Source
    $raw=(& $gitExe -C $RepoRoot @argsList|Out-String).Trim()
    if($LASTEXITCODE -ne 0){throw 'Git operation failed. No release signed.'}
    $raw
}
function MakeNextPlan($prior,[string]$priorWork,[string]$version,[string]$target){
    if([version]$version -le [version]$prior.version){throw 'Use a new version.'}
    # First independently verify previous published Beta and Stable signatures.
    # The existing v1 publisher lock/state is shared to prevent races.
    $priorRecord=$target+'.verified-prior.json'
    $priorPhp='C:\EproBetaR7Pilot\runtime\php\php.exe'
    $suffix=[Guid]::NewGuid().ToString('N');$priorIni=Join-Path $state ('prior-php-'+$suffix+'.ini');$priorTemp=$priorRecord+'.pending-'+$suffix
    if(-not(Test-Path -LiteralPath $priorPhp)){throw 'Previous protected PHP verifier unavailable.'}
    [IO.File]::WriteAllLines($priorIni,@('extension_dir="C:\EproBetaR7Pilot\runtime\php\ext"','extension=openssl','extension=zip','extension=sodium','extension=mbstring','extension=fileinfo'))
    $br=Join-Path $env:LOCALAPPDATA 'epro-POS-PrivatePilot-BetaRoles';$sr=Join-Path $env:LOCALAPPDATA 'epro-POS-PrivatePilot-StableRoles'
    try{
        & node (Join-Path $PSScriptRoot 'Verify-PriorApp.mjs') $priorWork $env:USERPROFILE $br $sr $priorPhp $priorIni $priorTemp | Out-Host
        if($LASTEXITCODE -ne 0){throw 'Both prior signed releases must be independently verified.'}
        if(Test-Path -LiteralPath $priorRecord){if((Sha $priorRecord) -cne (Sha $priorTemp)){throw 'Interrupted prior verification differs.'}}
        else{[IO.File]::Move($priorTemp,$priorRecord)}
    }finally{foreach($p in @($priorIni,$priorTemp)){if(Test-Path -LiteralPath $p){Remove-Item -LiteralPath $p -Force}}}
    $verified=Json $priorRecord

    $pt=Tag $prior
    $base=Join-Path $env:LOCALAPPDATA 'epro-POS-PrivatePilot-BetaRoles'
    $sr=Join-Path $env:LOCALAPPDATA 'epro-POS-PrivatePilot-StableRoles'
    $previousPins=Json (Join-Path $priorWork 'CI-PINS.json')
    $old=[ordered]@{}
    foreach($ch in @('beta','stable')){
        $root=if($ch -eq 'beta'){$base}else{$sr}
        $receipt=Json (Join-Path (Join-Path $root ('operator-app-'+$pt+'-'+$ch)) 'PUBLISHED-PUBLIC.json')
        $signedDir=Join-Path $env:USERPROFILE ('epro-POS-'+$ch+'-App'+$pt)
        $signed=Json (Join-Path $signedDir ($ch.ToUpperInvariant()+'-PUBLIC.json'))
        if($receipt.state -cne 'published' -or -not $receipt.current_head -or $receipt.version -ne $prior.catalog -or $receipt.catalog_sha -cne $signed.catalog_sha256 -or $signed.source_commit -cne $prior.source -or $signed.application_sequence -ne $prior.sequence -or (Sha (Join-Path $signedDir 'bundle\catalog.json')) -cne $signed.catalog_sha256 -or (Sha (Join-Path $signedDir 'bundle\p0\package.json')) -cne $signed.envelope_sha256){throw 'Prior signed channel publication missing or differs.'}
        $old[$ch]=[ordered]@{release=$receipt.release;catalog=$receipt.catalog_sha;application=$signed.app_release;sequence=$signed.application_sequence}
        if($ch -eq 'beta'){$old[$ch].schema=$prior.schema_to;$old[$ch].manifest=$previousPins.manifestSha256;$old[$ch].envelope=$signed.envelope_sha256}
    }
    if((Invoke-ReleaseGit @('remote','get-url','origin')) -notin @('https://github.com/e-proo/pos','https://github.com/e-proo/pos.git','git@github.com:e-proo/pos.git')){throw 'Unexpected Git origin.'}
    if((Invoke-ReleaseGit @('branch','--show-current')) -cne 'pos/development' -or (Invoke-ReleaseGit @('status','--porcelain'))){throw 'Use the clean tested development checkout. Uncommitted files are not discarded.'}
    $head=Invoke-ReleaseGit @('rev-parse','HEAD')
    $remote=((Invoke-ReleaseGit @('ls-remote','origin','refs/heads/pos/development')) -split '\s+')[0]
    $marker=Join-Path $RepoRoot 'tools\acceptance\pos-release-candidate.json'
    $previousMarker=Json $marker
    $seq=[int]$prior.sequence+1
    if($remote -cne $head){
        # Resume only our one marker commit after an interrupted push;
        # never overwrite remote app source or push unrelated local edits.
        if($previousMarker.sequence -ne $seq -or $previousMarker.version -cne $version -or
             (Invoke-ReleaseGit @('rev-parse','HEAD^')) -cne $remote -or
             (Invoke-ReleaseGit @('diff-tree','--no-commit-id','--name-only','-r','HEAD')) -cne 'tools/acceptance/pos-release-candidate.json'){
            throw 'Development checkout is not the exact remote head.'
        }
        [void](Invoke-ReleaseGit @('push','origin','HEAD:refs/heads/pos/development'))
    }
    if($previousMarker.sequence -eq $prior.sequence -and $previousMarker.version -ceq $prior.version){
        $policy=Json (Join-Path $PSScriptRoot 'POLICY-SHA256.json');if($policy.policy_commit -cnotmatch '^[a-f0-9]{40}$'){throw 'Reviewed policy commit missing.'}
        $request=[ordered]@{format=2;nonce=[Guid]::NewGuid().ToString('N');sequence=$seq;version=$version;base_commit=$verified.commit;base_artifact_sha256=$verified.artifact_sha256;policy_commit=$policy.policy_commit}
        SaveJson $marker $request
        [void](Invoke-ReleaseGit @('add','--','tools/acceptance/pos-release-candidate.json'))
        $only=Invoke-ReleaseGit @('diff','--cached','--name-only')
        if($only -cne 'tools/acceptance/pos-release-candidate.json'){throw 'Unexpected staged paths. Nothing published.'}
        [void](Invoke-ReleaseGit @('commit','-m',"release: request unsigned application $version sequence $seq"))
        $head=Invoke-ReleaseGit @('rev-parse','HEAD')
        [void](Invoke-ReleaseGit @('push','origin','HEAD:refs/heads/pos/development'))
    }elseif($previousMarker.sequence -eq $seq -and $previousMarker.version -ceq $version){
        if((Invoke-ReleaseGit @('log','-1','--format=%H','--','tools/acceptance/pos-release-candidate.json')) -cne $head){throw 'Candidate marker is not the exact reviewed head.'}
    }else{throw 'Release marker differs from previous published application.'}
    $remote=((Invoke-ReleaseGit @('ls-remote','origin','refs/heads/pos/development')) -split '\s+')[0]
    if($remote -cne $head -or $head -cnotmatch '^[a-f0-9]{40}$'){throw 'Exact release request push not confirmed.'}
    # The exact reviewed source delta determines schema compatibility; a
    # release marker itself never authorizes or silently excludes migrations.
    $policy=Json (Join-Path $PSScriptRoot 'POLICY-SHA256.json')
    foreach($pin in $policy.files.PSObject.Properties){
        if($pin.Name -cnotmatch '^[a-zA-Z0-9_./-]+$' -or $pin.Name -match '(^|/)\.\.?(/|$)' -or $pin.Value -cnotmatch '^[a-f0-9]{64}$'){throw 'Invalid policy pin.'}
    }
    $scopeScript=Join-Path $PSScriptRoot 'tools\acceptance\pos-private-app-scope.mjs'
    Push-Location -LiteralPath $RepoRoot
    try{$scope=(& node $scopeScript $verified.commit $head|Out-String)|ConvertFrom-Json;if($LASTEXITCODE -ne 0){throw 'Exact scope classification failed.'}}
    finally{Pop-Location}
    $migration='none';$targetSchema=[long]$prior.schema_to
    $migrationPaths=@(Invoke-ReleaseGit @('diff','--name-only',$verified.commit,$head,'--','app/Database/Migrations') | Where-Object {$_})
    if($migrationPaths.Count){
        if($scope.profile -cne 'private-app-schema' -or @($scope.schema_migrations).Count -lt 1){throw 'Unreviewed schema change requires independently reviewed -PlanPath; no implicit approval.'}
        foreach($step in $scope.schema_migrations){
            if($step.path -cnotmatch '^app/Database/Migrations/(\d{14})_[A-Za-z0-9_]+\.php$' -or [long]$Matches[1] -le [long]$prior.schema_to){throw 'Reviewed migration is not newer than installed schema.'}
            $targetSchema=[Math]::Max($targetSchema,[long]$Matches[1])
        }
        $migration='schema'
    }
    $new=[ordered]@{format=1;source=$head;version=$version;sequence=$seq;catalog=([int]$prior.catalog+1);schema_from_min=$prior.schema_to;schema_from_max=$prior.schema_to;schema_to=$targetSchema;migration=$migration;from_sequence_min=$prior.sequence;from_sequence_max=$prior.sequence;beta_prior=$old.beta;stable_prior=$old.stable;catalog_prior=$prior.catalog}
    SaveJson $target $new
    NativePlan $target
}
try{
    $current=Join-Path $state 'CURRENT.json';$active=$null;$activeWork=$null
    if(Test-Path -LiteralPath $current){
        $cursor=Json $current
        if($cursor.tag -cnotmatch '^[0-9]{3,12}-[a-f0-9]{7}$'){throw 'Publisher cursor differs.'}
        $activeWork=Join-Path $state $cursor.tag
        $savedKit=Json (Join-Path $activeWork 'KIT-SHA256.json');CheckFile (Join-Path $activeWork 'PLAN.json') $savedKit.'PLAN.json';CheckFile (Join-Path $activeWork 'CI-PINS.json') $savedKit.'CI-PINS.json'
        $active=NativePlan (Join-Path $activeWork 'PLAN.json')
        if($cursor.tag -cne (Tag $active)){throw 'Publisher cursor plan differs.'}
    }
    if($active -and -not (Test-Path -LiteralPath (Join-Path $activeWork 'Prepare-ScopedCandidate.mjs'))){
        $newPlanRequest=$false
        if($Mode -eq 'beta' -and $PlanPath){
            $reviewedPlan=NativePlan ((Resolve-Path -LiteralPath $PlanPath).ProviderPath)
            $newPlanRequest=([version]$reviewedPlan.version -gt [version]$active.version -and $reviewedPlan.sequence -eq ($active.sequence+1) -and $reviewedPlan.beta_prior.application -ceq ($active.version+'-'+$active.source) -and $reviewedPlan.stable_prior.application -ceq ($active.version+'-'+$active.source))
        }
        if($Mode -eq 'stable' -or (-not $newPlanRequest -and (-not $NextVersion -or [version]$NextVersion -le [version]$active.version))){throw 'Complete this already prepared release using its original v1 publisher. Use v3 for the next version.'}
    }
    # One-time review of the exact new engine and routing policy. Existing
    # publisher, original operator and cryptographic custody remain untouched.
    $policyApproval=Join-Path $state 'PRIVATE-FAST-POLICY-V3-R2.json'
    $engineHash=Sha (Join-Path $PSScriptRoot 'ENGINE-SHA256.json');$policyHash=Sha (Join-Path $PSScriptRoot 'POLICY-SHA256.json')
    if(Test-Path -LiteralPath $policyApproval){
        $approved=Json $policyApproval
        if($approved.engine_sha256 -cne $engineHash -or $approved.policy_sha256 -cne $policyHash){throw 'Different policy engine; do not silently replace approved publisher.'}
    }else{
        Write-Host 'One-time approval: focused private application and exact reviewed schema migration releases only. Reviewed scope, exact artifact, backup, separate signatures and actual Beta acceptance remain mandatory. Protected/unknown changes retain full CI.'
        if((Read-Host 'Type APPROVE-PRIVATE-FAST-POLICY-V3-R2') -cne 'APPROVE-PRIVATE-FAST-POLICY-V3-R2'){throw 'Policy approval declined.'}
        SaveJson $policyApproval ([ordered]@{format=1;engine_sha256=$engineHash;policy_sha256=$policyHash;approved_at=[DateTime]::UtcNow.ToString('o')})
    }
    if($Mode -eq 'stable'){
        if($NextVersion -or $PlanPath -or $ArtifactZip -or -not $active){throw 'Publish and install Beta first.'}
        $plan=$active;$work=$activeWork
    }else{
        if($NextVersion -and $PlanPath){throw 'Choose a simple next version or an independently reviewed plan, not both.'}
        if($NextVersion -and $active -and $active.version -ceq $NextVersion){$plan=$active;$work=$activeWork}
        elseif($NextVersion){
            if(-not $active){throw 'Initialize the first reviewed release before requesting a later version.'}
            $next=Join-Path $state ('plan-'+$NextVersion+'.json')
            if(Test-Path -LiteralPath $next){
                $cached=NativePlan $next
                $head=Invoke-ReleaseGit @('rev-parse','HEAD')
                $remote=((Invoke-ReleaseGit @('ls-remote','origin','refs/heads/pos/development')) -split '\s+')[0]
                if($head -cne $remote){throw 'Pull the exact current development commit; no stale release signed.'}
                if($cached.source -cne $head){
                    # Never replace an already prepared or signed release. An
                    # obsolete unsigned plan (e.g. failed CI) is archived, not
                    # deleted; the previously published base is reverified.
                    $tag=Tag $cached
                    if($cached.version -cne $NextVersion -or $cached.sequence -ne ($active.sequence+1) -or
                       $cached.beta_prior.application -cne ($active.version+'-'+$active.source) -or $cached.stable_prior.application -cne ($active.version+'-'+$active.source) -or
                       (Test-Path -LiteralPath (Join-Path $state $tag)) -or
                       (Test-Path -LiteralPath (Join-Path $env:USERPROFILE ('epro-POS-beta-App'+$tag))) -or
                       (Test-Path -LiteralPath (Join-Path $env:USERPROFILE ('epro-POS-stable-App'+$tag)))){throw 'Previous preparation or signing exists; inspect exact publication state before replacing the plan.'}
                    $newMarker=Json (Join-Path $RepoRoot 'tools\acceptance\pos-release-candidate.json')
                    if($newMarker.version -cne $NextVersion -or $newMarker.sequence -ne $cached.sequence -or (Invoke-ReleaseGit @('log','-1','--format=%H','--','tools/acceptance/pos-release-candidate.json')) -cne $head){throw 'No exact replacement candidate marker.'}
                    $archived=$next+'.superseded-'+$cached.source.Substring(0,12)
                    if(Test-Path -LiteralPath $archived){throw 'Previous plan archive already exists; review before continuing.'}
                    [IO.File]::Move($next,$archived)
                    $plan=MakeNextPlan $active $activeWork $NextVersion $next
                }else{$plan=$cached}
            }else{$plan=MakeNextPlan $active $activeWork $NextVersion $next}
            $work=Join-Path $state (Tag $plan)
        }elseif($PlanPath){
            $plan=NativePlan ((Resolve-Path -LiteralPath $PlanPath).ProviderPath);$work=Join-Path $state (Tag $plan)
        }elseif($active){$plan=$active;$work=$activeWork}
        else{$plan=NativePlan (Join-Path $PSScriptRoot 'PLAN.json');$work=Join-Path $state (Tag $plan)}
        if(-not(Test-Path -LiteralPath $work)){
            $temp=Join-Path $state ('preparing-'+[Guid]::NewGuid().ToString('N'))
            [void](New-Item -ItemType Directory $temp)
            try{
                foreach($e in $engine.PSObject.Properties){
                    $to=Join-Path $temp $e.Name
                    [void](New-Item -ItemType Directory -Path (Split-Path -Parent $to) -Force);[IO.File]::Copy((Join-Path $PSScriptRoot $e.Name),$to,$false)
                    CheckFile $to $e.Value
                }
                SaveJson (Join-Path $temp 'PLAN.json') $plan
                $bundle=''
                if($ArtifactZip){$bundle=(Resolve-Path -LiteralPath $ArtifactZip).ProviderPath}
                elseif((Test-Path -LiteralPath (Join-Path $PSScriptRoot 'candidate.zip')) -and $plan.source -ceq (NativePlan (Join-Path $PSScriptRoot 'PLAN.json')).source){$bundle=Join-Path $PSScriptRoot 'candidate.zip'}
                $tokenFile=Join-Path $state 'GITHUB-ACTIONS-READ.dpapi'
                $oldToken=$env:POS_GITHUB_READ_TOKEN;$prompted=$null
                $oldRepo=$env:POS_RELEASE_REPO;$oldPrior=$env:POS_RELEASE_PRIOR_RECORD;$oldPhp=$env:POS_RELEASE_PHP;$oldIni=$env:POS_RELEASE_PHP_INI
                $env:POS_RELEASE_REPO=$RepoRoot
                $env:POS_RELEASE_PHP='C:\EproBetaR7Pilot\runtime\php\php.exe'
                $scopeIni=Join-Path $temp 'scope-php.ini';[IO.File]::WriteAllLines($scopeIni,@('extension_dir="C:\EproBetaR7Pilot\runtime\php\ext"','extension=openssl','extension=zip','extension=sodium','extension=mbstring','extension=fileinfo'))
                $env:POS_RELEASE_PHP_INI=$scopeIni
                $priorRec=Join-Path $state ('plan-'+$plan.version+'.json.verified-prior.json')
                $env:POS_RELEASE_PRIOR_RECORD=if(Test-Path -LiteralPath $priorRec){$priorRec}else{$null}

                try{
                    if(-not $oldToken -and (Test-Path -LiteralPath $tokenFile)){
                        $enc=Get-Content -LiteralPath $tokenFile -Raw;$sec=ConvertTo-SecureString $enc
                        try{$env:POS_GITHUB_READ_TOKEN=[Net.NetworkCredential]::new('',$sec).Password}finally{$sec.Dispose()}
                    }elseif(-not $oldToken -and (Get-Command gh.exe -ErrorAction SilentlyContinue)){
                        $ghToken=$null;$oldPreference=$ErrorActionPreference
                        try{
                            # Windows PowerShell treats redirected stderr from
                            # an unconfigured native gh.exe as an error record.
                            $ErrorActionPreference='SilentlyContinue'
                            $ghToken=(& gh auth token 2>$null|Out-String).Trim()
                            if($LASTEXITCODE -eq 0 -and $ghToken){$env:POS_GITHUB_READ_TOKEN=$ghToken}
                        }catch{}finally{$ErrorActionPreference=$oldPreference;$ghToken=$null}
                    }
                    if(-not $env:POS_GITHUB_READ_TOKEN -and -not $bundle){
                        $prompted=Read-Host 'GitHub repository Actions: Read token (one-time local protected setup)' -AsSecureString
                        $env:POS_GITHUB_READ_TOKEN=[Net.NetworkCredential]::new('',$prompted).Password
                        # Verify read-only access now, so a later CI failure does
                        # not require entering the same token on every retry.
                        & node (Join-Path $temp 'Prepare-Candidate.mjs') verify-token $temp
                        if($LASTEXITCODE -ne 0){throw 'GitHub Actions read access was not verified.'}
                        [IO.File]::WriteAllText($tokenFile,(ConvertFrom-SecureString $prompted),[Text.UTF8Encoding]::new($false))
                    }
                    & node (Join-Path $temp 'Prepare-Candidate.mjs') prepare $temp $bundle
                    $rc=$LASTEXITCODE
                    if($rc -eq 42 -and -not $prompted){
                        $prompted=Read-Host 'GitHub repository Actions: Read token (one-time local protected setup)' -AsSecureString
                        $env:POS_GITHUB_READ_TOKEN=[Net.NetworkCredential]::new('',$prompted).Password
                        & node (Join-Path $temp 'Prepare-Candidate.mjs') verify-token $temp
                        if($LASTEXITCODE -ne 0){throw 'GitHub Actions read access was not verified.'}
                        [IO.File]::WriteAllText($tokenFile,(ConvertFrom-SecureString $prompted),[Text.UTF8Encoding]::new($false))
                        & node (Join-Path $temp 'Prepare-Candidate.mjs') prepare $temp $bundle;$rc=$LASTEXITCODE
                    }
                    if($rc -ne 0){throw 'Exact CI or archive preparation did not pass; no signing.'}
                }finally{$env:POS_GITHUB_READ_TOKEN=$oldToken;$env:POS_RELEASE_REPO=$oldRepo;$env:POS_RELEASE_PRIOR_RECORD=$oldPrior;$env:POS_RELEASE_PHP=$oldPhp;$env:POS_RELEASE_PHP_INI=$oldIni;if($prompted){$prompted.Dispose()}}
                Add-Type -AssemblyName System.IO.Compression.FileSystem
                $za=[IO.Compression.ZipFile]::OpenRead((Join-Path $temp 'candidate.zip'))
                try{
                    $names=@($za.Entries|ForEach-Object FullName|Sort-Object)
                    if(($names -join ',') -cne 'build-evidence.json,manifest.json,release.zip,sbom.cdx.json' -or @($za.Entries|Where-Object {$_.Length -le 0 -or $_.Length -gt 1073741824}).Count){throw 'Unexpected artifact inventory.'}
                }finally{$za.Dispose()}
                Expand-Archive -LiteralPath (Join-Path $temp 'candidate.zip') -DestinationPath (Join-Path $temp 'exact-candidate')
                & node (Join-Path $temp 'Prepare-Candidate.mjs') pins $temp
                if($LASTEXITCODE -ne 0){throw 'Exact extracted candidate verification failed.'}
                $kit=[ordered]@{};foreach($e in $engine.PSObject.Properties){$kit[$e.Name]=$e.Value}
                foreach($n in @('PLAN.json','CI-EVIDENCE.json','CI-PINS.json','candidate.zip')){$kit[$n]=Sha (Join-Path $temp $n)}
                $ctx='tools/deployment/pos-private-app-reviewed-context.json'
                if(Test-Path -LiteralPath (Join-Path $temp $ctx)){foreach($n in @($ctx,'scope-proof.zip','native-proof.zip')){$kit[$n]=Sha (Join-Path $temp $n)}}
                SaveJson (Join-Path $temp 'KIT-SHA256.json') $kit
                [IO.Directory]::Move($temp,$work)
            }finally{if(Test-Path -LiteralPath $temp){Remove-Item -LiteralPath $temp -Recurse -Force}}
        }
        SaveJson $current ([ordered]@{tag=(Tag $plan)})
    }
    $ready=Json (Join-Path $work 'KIT-SHA256.json')
    foreach($e in $engine.PSObject.Properties){if($ready.($e.Name) -cne $e.Value){throw 'Prepared engine source differs.'}}
    foreach($e in $ready.PSObject.Properties){CheckFile (Join-Path $work $e.Name) $e.Value}
    & (Join-Path $work 'Release-App.ps1') -Mode $Mode
    if($Mode -eq 'beta'){& (Join-Path $work 'Install-PosBeta.ps1')}
}finally{$lock.Dispose()}
