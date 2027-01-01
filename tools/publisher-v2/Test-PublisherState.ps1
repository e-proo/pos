# Synthetic fixture only. Does not access real provider, live Git or Windows installations.
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
$root=Join-Path ([IO.Path]::GetTempPath()) ('pos-publisher-state-fixture-'+[Guid]::NewGuid().ToString('N'))
[void](New-Item -ItemType Directory $root)
$oldHome=$env:USERPROFILE;$oldLocal=$env:LOCALAPPDATA
function SaveJson([string]$p,$value){[IO.File]::WriteAllText($p,($value|ConvertTo-Json -Depth 12 -Compress),[Text.UTF8Encoding]::new($false))}
function Json([string]$p){Get-Content -LiteralPath $p -Raw|ConvertFrom-Json}
function Sha([string]$p){(Get-FileHash -LiteralPath $p -Algorithm SHA256).Hash.ToLowerInvariant()}
function Tag($plan){$plan.version.Replace('.','')+'-'+$plan.source.Substring(0,7)}
function NativePlan($p){Json $p}
try{
 $env:USERPROFILE=Join-Path $root 'home';$env:LOCALAPPDATA=Join-Path $root 'local'
 foreach($p in @($env:USERPROFILE,$env:LOCALAPPDATA)){[void](New-Item -ItemType Directory $p)}
 $prior=[pscustomobject]@{version='9.1.2';sequence=7;catalog=6;source=('a'*40);schema_to=20261231020000}
 $pt=Tag $prior;$priorWork=Join-Path $root 'prior';[void](New-Item -ItemType Directory $priorWork);SaveJson (Join-Path $priorWork 'CI-PINS.json') @{manifestSha256=('e'*64)}
 foreach($ch in @('beta','stable')){
  $roles=Join-Path $env:LOCALAPPDATA ('epro-POS-PrivatePilot-'+$(if($ch -eq 'beta'){'BetaRoles'}else{'StableRoles'}))
  $operator=Join-Path $roles ('operator-app-'+$pt+'-'+$ch);[void](New-Item -ItemType Directory $operator -Force)
  $signedDir=Join-Path $env:USERPROFILE ('epro-POS-'+$ch+'-App'+$pt);$bundle=Join-Path $signedDir 'bundle';$entry=Join-Path $bundle 'p0';[void](New-Item -ItemType Directory $entry -Force)
  [IO.File]::WriteAllText((Join-Path $bundle 'catalog.json'),'synthetic '+$ch+' catalog');[IO.File]::WriteAllText((Join-Path $entry 'package.json'),'synthetic '+$ch+' package')
  $cat=Sha (Join-Path $bundle 'catalog.json');$pkg=Sha (Join-Path $entry 'package.json')
  SaveJson (Join-Path $signedDir ($ch.ToUpperInvariant()+'-PUBLIC.json')) @{source_commit=$prior.source;application_sequence=7;app_release=('9.1.2-'+$prior.source);catalog_sha256=$cat;envelope_sha256=$pkg}
  SaveJson (Join-Path $operator 'PUBLISHED-PUBLIC.json') @{state='published';current_head=$true;version=6;catalog_sha=$cat;release=$(if($ch -eq 'beta'){'1'*64}else{'2'*64})}
 }
 # Exact active roles should be reused before any DPAPI or provider work.
 $roles=Join-Path $env:LOCALAPPDATA 'epro-POS-PrivatePilot-BetaRoles'
 $roleFolder=Join-Path $roles 'renewed-app-347-beta';[void](New-Item -ItemType Directory $roleFolder)
 $now=[DateTimeOffset]::UtcNow.ToUnixTimeSeconds()
 SaveJson (Join-Path $roleFolder 'ROLES-PUBLIC.json') @{commercial=$false;publication=$false;stable_device_preserved=$true;roles=@(foreach($role in @('builder','approver','publisher')){@{role=$role;actor=('pilot-beta-'+$role+'-123456789abc');expires=($now+3600)}})}
 SaveJson (Join-Path $roleFolder 'CREDENTIALS-DPAPI.json') @{BETA_BUILDER_TOKEN='fixture';BETA_APPROVER_TOKEN='fixture';BETA_PUBLISHER_TOKEN='fixture'}
 . (Join-Path $PSScriptRoot 'Get-ReleaseRoleFolder.ps1')
 $found=Get-ReleaseRoleFolder beta $roles 'never-called' 'never-called' 'never-called' 'never-called'
 if($found -cne $roleFolder){throw 'Existing roles not reused.'}
 Write-Host 'PASS reuse verified short-lived role folder; no provider operation'
 # Extract the pure entry-point helper and substitute a non-network Git fixture.
 $ast=[System.Management.Automation.Language.Parser]::ParseFile((Join-Path $PSScriptRoot 'Publish-POS.ps1'),[ref]$null,[ref]$null)
 $def=$ast.Find({param($x) $x -is [System.Management.Automation.Language.FunctionDefinitionAst] -and $x.Name -eq 'MakeNextPlan'},$true)
 . ([ScriptBlock]::Create($def.Extent.Text))
 $RepoRoot=Join-Path $root 'repo';[void](New-Item -ItemType Directory (Join-Path $RepoRoot 'tools/acceptance') -Force)
 SaveJson (Join-Path $RepoRoot 'tools/acceptance/pos-release-candidate.json') @{format=1;nonce=('3'*32);sequence=7;version='9.1.2'}
 $script:head='a'*40;$script:remote=$script:head;$script:pushed=0;$script:dirty=$false
 function Invoke-ReleaseGit([string[]]$v){
    switch($v -join ' '){
      'remote get-url origin' {return 'https://github.com/e-proo/pos.git'}
      'branch --show-current' {return 'pos/development'}
      'status --porcelain' {if($script:dirty){return ' M app/Views/sales/register.php'};return ''}
      'rev-parse HEAD' {return $script:head}
      'ls-remote origin refs/heads/pos/development' {return $script:remote+' refs/heads/pos/development'}
      'add -- tools/acceptance/pos-release-candidate.json' {return ''}
      'diff --cached --name-only' {return 'tools/acceptance/pos-release-candidate.json'}
      'commit -m release: request unsigned application 9.1.3 sequence 8' {$script:head='b'*40;return ''}
      'push origin HEAD:refs/heads/pos/development' {$script:remote=$script:head;$script:pushed++;return ''}
      default {throw ('Unexpected fixture git call: '+($v -join ' '))}
    }
 }
 $script:dirty=$true
 try{[void](MakeNextPlan $prior $priorWork '9.1.3' (Join-Path $root 'deny.json'));throw 'Dirty checkout was accepted.'}catch{if($_.Exception.Message -notlike '*clean tested*'){throw}}
 if($script:pushed -ne 0){throw 'Dirty checkout changed remote.'}
 $script:dirty=$false
 $n=MakeNextPlan $prior $priorWork '9.1.3' (Join-Path $root 'next.json')
 if($n.sequence -ne 8 -or $n.catalog -ne 7 -or $n.source -cne ('b'*40) -or $n.migration -cne 'none' -or $n.from_sequence_min -ne 7 -or $script:pushed -ne 1){throw 'Derived sequence, schema, or scoped marker push differs.'}
 Write-Host 'PASS next candidate marker and prior-head derivation; dirty checkout rejected; synthetic Git only'
}finally{$env:USERPROFILE=$oldHome;$env:LOCALAPPDATA=$oldLocal;Remove-Item -LiteralPath $root -Recurse -Force}
