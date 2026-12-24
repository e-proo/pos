#Requires -Version 5.1
[CmdletBinding()]
param([Parameter(Mandatory)][string]$Root,[Parameter(Mandatory)][string]$Lab)
$ErrorActionPreference='Stop'
if($env:GITHUB_ACTIONS -ne 'true' -or $Root -cne ('C:\POSLab'+$env:GITHUB_RUN_ID)){throw 'Disposable Windows CI only.'}
$state=Get-Content -LiteralPath (Join-Path $Root 'control\installed.json') -Raw|ConvertFrom-Json
$serviceNames=@($state.apache_service,$state.mariadb_service)
function ServiceEvidence{
    @(foreach($name in $serviceNames){
        $svc=Get-CimInstance Win32_Service -Filter "Name='$name'"
        if($svc.State -ne 'Running' -or $svc.ProcessId -eq 0){throw 'Test POS service not healthy.'}
        [pscustomobject]@{Name=$svc.Name;Process=$svc.ProcessId;Path=$svc.PathName}
    })|ConvertTo-Json -Compress
}
$before=ServiceEvidence
# The disposable fixture uses only the installer's protected control root.
$control=Get-Item -LiteralPath (Join-Path $Root 'control') -Force
if($control.Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'Unsafe control directory.'}
$access=(Get-Acl -LiteralPath $control.FullName).GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier])
foreach($rule in $access){if($rule.AccessControlType -eq 'Allow' -and $rule.IdentityReference.Value -notin @('S-1-5-18','S-1-5-32-544')){throw 'Control ACL grants access outside administrators or SYSTEM.'}}
$epoch=(git show -s --format=%ct $env:GITHUB_SHA).Trim()
if($LASTEXITCODE -ne 0 -or (git rev-parse HEAD).Trim() -cne $env:GITHUB_SHA){throw 'Incorrect build checkout.'}
$php=Join-Path $Root 'runtime\php\php.exe'
$ini=Join-Path $Root 'config\php\php.ini'
$script=Join-Path $PSScriptRoot 'pos-native-app-package.php'
& $php -c $ini $script (Get-Location).Path $Root $Lab $env:GITHUB_SHA $epoch
if($LASTEXITCODE -ne 0){throw 'Native application package acceptance failed.'}
if((ServiceEvidence) -cne $before){throw 'Service identity or process changed during candidate staging.'}
$r=Invoke-WebRequest -UseBasicParsing -Uri ($state.url+'login') -TimeoutSec 5
if($r.StatusCode -ne 200 -or $r.Content -notmatch 'login-form'){throw 'POS login ceased responding.'}
Write-Host 'PASS application preparation preserved service PIDs and healthy login.'
