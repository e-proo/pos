#Requires -Version 5.1
[CmdletBinding()]param()
Set-StrictMode -Version Latest
$ErrorActionPreference='Stop'
$source=Join-Path $PSScriptRoot '../../deployment/windows/PosMaintenanceNative.psm1'
$source=[IO.Path]::GetFullPath($source)
$tokens=$null;$errors=$null
$ast=[Management.Automation.Language.Parser]::ParseFile($source,[ref]$tokens,[ref]$errors)
if(@($errors).Count){throw 'Native module syntax failed.'}
# Load the exact named production functions, without importing runtimes,
# touching installed services or loading protected gateway credentials.
$functions=@('Get-PosCenterSupportCode','Get-PosCenterActionErrorText','Set-PosCenterGatewayDenial','Assert-PosGatewayAuthorizationStatus','Invoke-PosGatewayMaintenance')
foreach($name in $functions){
    $matches=@($ast.FindAll({param($n) $n -is [Management.Automation.Language.FunctionDefinitionAst] -and $n.Name -ceq $name},$true))
    if($matches.Count -ne 1){throw "Exact function missing: $name"}
    . ([scriptblock]::Create($matches[0].Extent.Text))
}
function Read-PosGatewayIdentity([string]$Root){[pscustomobject]@{origin='https://fixture.invalid';token='fixture-only'}}
function Resolve-PosGatewayIdentity([string]$Root,[object]$Identity){$Identity}
$script:responseStatus=0;$script:transportOffline=$false;$script:requests=0
function Invoke-PosGatewayJson([string]$Origin,[string]$Path,[string]$Token,[object]$Body){
    $script:requests++
    if($Path -cne '/v1/private/check'){throw 'Unexpected provider operation.'}
    if($script:transportOffline){throw 'Update gateway connection unavailable; POS remains local.'}
    [pscustomobject]@{status=$script:responseStatus;data=if($script:responseStatus -eq 200){[pscustomobject]@{state='no_eligible_release'}}else{$null}}
}
$fixture=[pscustomobject]@{root='C:\isolated-fixture-only'}
$passes=0
foreach($status in @(401,403,429,503)){
    $script:responseStatus=$status;$before=$script:requests;$failure=$null
    try{$null=Invoke-PosGatewayMaintenance $fixture '' 'Check' 1 '' $null}catch{$failure=$_.Exception}
    if(-not $failure -or $script:requests -ne ($before+1)){throw "Incorrect mutation or result for HTTP $status"}
    $code=Get-PosCenterSupportCode $failure
    $text=Get-PosCenterActionErrorText $failure.Message $code
    if($status -in @(401,403)){
        if($code -cne 'gateway_access_denied' -or $text -notmatch 'صلاحية التحديث عبر الإنترنت غير متاحة' -or $text -notmatch 'البيع المحلي مستمر' -or $text -match 'انقطع الاتصال'){throw "Denial was misclassified for HTTP $status"}
    }else{
        if($code -cne 'network' -or $text -match 'صلاحية التحديث عبر الإنترنت غير متاحة'){throw "Temporary failure falsely reported denial for HTTP $status"}
    }
    $passes++
}
$script:transportOffline=$true;$failure=$null
try{$null=Invoke-PosGatewayMaintenance $fixture '' 'Check' 1 '' $null}catch{$failure=$_.Exception}
if(-not $failure -or (Get-PosCenterSupportCode $failure) -cne 'network'){throw 'Network outage misclassified.'}
$passes++;$script:transportOffline=$false;$script:responseStatus=200
if((Invoke-PosGatewayMaintenance $fixture '' 'Check' 1 '' $null).state -cne 'no_eligible_release'){throw 'Eligible-check zero-update response changed.'}
$passes++
foreach($status in @(401,403)){
    $failure=$null
    try{Assert-PosGatewayAuthorizationStatus $status 201}catch{$failure=$_.Exception}
    if(-not $failure -or (Get-PosCenterSupportCode $failure) -cne 'gateway_access_denied'){throw 'Download grant denial not classified.'}
    $passes++
}
$state=@{gatewayDenied=$false;offer='old';delivery='old';verify='old';offers=@('old');status=[pscustomobject]@{gateway_configured=$true;open_shifts=1;http_ready=$true};error=''}
$currentStatus=$state.status
Set-PosCenterGatewayDenial $state
if(-not $state.gatewayDenied -or $state.offer -or $state.delivery -or $state.verify -or $state.offers.Count -ne 0 -or $state.status -ne $currentStatus -or $state.status.open_shifts -ne 1 -or -not $state.status.http_ready){throw 'Denial did not clear only stale in-memory selections.'}
$passes++
$bytes=[IO.File]::ReadAllText($source)
if(([regex]::Matches($bytes,"'gateway_access_denied','gateway_authorization','compatibility'")).Count -ne 2 -or $bytes -notmatch 'آخر فحص لم يقبل صلاحية التحديث'){throw 'Sanitized persisted diagnostics or guidance missing.'}
$passes++
Write-Host "PASS $passes focused gateway-denial checks: 401/403 versus temporary/offline, no eligible update, download grant, revocation state, support diagnostics; no installed system or provider modified."
