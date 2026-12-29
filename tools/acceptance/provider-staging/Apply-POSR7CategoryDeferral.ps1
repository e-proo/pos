#Requires -Version 5.1
# R7-specific acceptance-only adjustment. Never modifies the accepted installer, product, signatures, or original R7 kit.
[CmdletBinding()]param([Parameter(Mandatory)][string]$InputDirectory,[Parameter(Mandatory)][string]$OutputDirectory,[Parameter(Mandatory)][string]$PhpExe)
Set-StrictMode -Version Latest
$ErrorActionPreference='Stop'
function Hash([string]$f){(Get-FileHash -LiteralPath $f -Algorithm SHA256).Hash.ToLowerInvariant()}
function Replace-Once([string]$s,[string]$old,[string]$new){
 if([regex]::Matches($s,[regex]::Escape($old)).Count -ne 1){throw 'Exact R7 edit target changed.'}
 $s.Replace($old,$new)
}
$source=(Get-Item -LiteralPath $InputDirectory -Force).FullName
$out=[IO.Path]::GetFullPath($OutputDirectory)
if((Test-Path -LiteralPath $out) -or $out.StartsWith($source+'\',[StringComparison]::OrdinalIgnoreCase)){throw 'Choose a separate new acceptance-only kit directory.'}
$psPath='tools\acceptance\provider-staging\New-POSOwnerStablePhysicalAcceptance.ps1'
$phpPath='tools\deployment\PosStableDeliveryDecision.php'
$kit=Get-Content -LiteralPath (Join-Path $source 'KIT-MANIFEST.json') -Raw|ConvertFrom-Json
foreach($x in @(@($psPath,'50599f5c3ae8e03d800aa644a43fe15a0413127f13b683deb7f9acdf627d95a3'),@($phpPath,'42de5b227f8400c9329a1a04d89019a0c9b13735c9c9975ce3e057c87f4f46b5'))){
 $entry=@($kit.files|Where-Object {$_.path -ceq ($x[0].Replace('\','/'))})
 if($entry.Count -ne 1 -or $entry[0].sha256 -cne $x[1] -or (Hash (Join-Path $source $x[0])) -cne $x[1]){throw 'Original exact R7 tool hash mismatch.'}
}
$p=[IO.File]::ReadAllText((Join-Path $source $psPath))
$d=[IO.File]::ReadAllText((Join-Path $source $phpPath))
$old=@'
[string]$UnsignedExe,[Parameter(Mandatory)][string]$OutputReceipt
'@
$new=@'
[string]$UnsignedExe,[switch]$DeferDefaultCategorySuggestions,[Parameter(Mandatory)][string]$OutputReceipt
'@
$p=Replace-Once $p $old $new
$old=@'
Attest 'Did you see 17 default grocery categories and save/reopen a typed custom category? Type CATEGORIES' 'CATEGORIES'
'@
$new=@'
$categoryDefaultsVerified=-not [bool]$DeferDefaultCategorySuggestions
if($DeferDefaultCategorySuggestions){
 if($c.release -cne '3.4.5-e2c695c419262dbe0e8022ef869d78fd2422ec2e'){throw 'Deferral applies only to exact R7.'}
 Attest 'Did you personally save and reopen a typed custom category? Type TYPED-CATEGORY' 'TYPED-CATEGORY'
 Attest 'Default category suggestions did not appear; explicitly defer only that UI defect for this one supervised R7 installation? Type DEFER-DEFAULT-CATEGORIES' 'DEFER-DEFAULT-CATEGORIES'
}else{
 Attest 'Did you see 17 default grocery categories and save/reopen a typed custom category? Type CATEGORIES' 'CATEGORIES'
}
'@
$p=Replace-Once $p $old $new
$old=@'
category_defaults_17=$true;typed_category_persisted=$true
'@
$new=@'
category_defaults_17=$categoryDefaultsVerified;category_defaults_deferred=[bool]$DeferDefaultCategorySuggestions;typed_category_persisted=$true
'@
$p=Replace-Once $p $old $new
$old=@'
    public static function facts(
'@
$new=@'
    private static function categoryDeferral(array $a):bool{
        if(($a['category_defaults_17']??null)===true&&($a['category_defaults_deferred']??false)===false)return false;
        if(($a['category_defaults_17']??null)===false&&($a['category_defaults_deferred']??null)===true&&($a['typed_category_persisted']??null)===true&&($a['release']??null)==='3.4.5-e2c695c419262dbe0e8022ef869d78fd2422ec2e')return true;
        self::fail('Default category suggestions must pass or be explicitly deferred only for exact R7 with working typed categories.');
    }
    public static function facts(
'@
$d=Replace-Once $d $old $new
$old=@'
'category_defaults_17'=>true,'typed_category_persisted'=>true
'@
$new=@'
'typed_category_persisted'=>true
'@
$d=Replace-Once $d $old $new
$old=@'
        foreach(['wizard_receipt_sha256'
'@
$new=@'
        $deferred=self::categoryDeferral($a);
        foreach(['wizard_receipt_sha256'
'@
$d=Replace-Once $d $old $new
$old=@'
'expires_at'=>min($i['expires_at'],$now+86400)];
'@
$new=@'
'expires_at'=>min($i['expires_at'],$now+86400)]+($deferred?['default_category_suggestions_deferred'=>true]:[]);
'@
$d=Replace-Once $d $old $new
$old=@'
'actual_customer_install_verified'=>false,'published'=>false,'public_publisher'=>false,'portal_approval'=>false,'publication_authorized'=>false,'commercial_approved'=>false];
'@
$new=@'
'actual_customer_install_verified'=>false,'published'=>false,'public_publisher'=>false,'portal_approval'=>false,'publication_authorized'=>false,'commercial_approved'=>false]+(($facts['default_category_suggestions_deferred']??false)===true?['default_category_suggestions_deferred'=>true]:[]);
'@
$d=Replace-Once $d $old $new
Copy-Item -LiteralPath $source -Destination $out -Recurse
$utf8=[Text.UTF8Encoding]::new($false)
[IO.File]::WriteAllText((Join-Path $out $psPath),$p,$utf8)
[IO.File]::WriteAllText((Join-Path $out $phpPath),$d,$utf8)
if((Hash (Join-Path $out $psPath)) -cne 'eba9584db6a46c6f28ca9580c2f937ac10120d5567d9cef5d5b005d59d117654' -or (Hash (Join-Path $out $phpPath)) -cne '4e783c5b0933cfcf8d10bed3067516e1b2e6574f24c4a4263b287202e4cd860f'){throw 'Acceptance-only patch hash mismatch.'}
$tokens=$null;$errors=$null
[void][System.Management.Automation.Language.Parser]::ParseFile((Join-Path $out $psPath),[ref]$tokens,[ref]$errors)
if(@($errors).Count){throw 'Acceptance PowerShell syntax failed.'}
& $PhpExe -l (Join-Path $out $phpPath)
if($LASTEXITCODE -ne 0){throw 'Delivery policy PHP syntax failed.'}
$test=@'
<?php
require $argv[1];
$m=new ReflectionMethod(PosStableDeliveryDecision::class,'categoryDeferral');
$release='3.4.5-e2c695c419262dbe0e8022ef869d78fd2422ec2e';
$base=['release'=>$release,'typed_category_persisted'=>true];
$cases=[
 [$base+['category_defaults_17'=>true],false],
 [$base+['category_defaults_17'=>true,'category_defaults_deferred'=>false],false],
 [$base+['category_defaults_17'=>false,'category_defaults_deferred'=>true],true],
 [$base+['category_defaults_17'=>false],null],
 [$base+['category_defaults_17'=>false,'category_defaults_deferred'=>false],null],
 [$base+['category_defaults_17'=>true,'category_defaults_deferred'=>true],null],
 [array_replace($base,['release'=>'other','category_defaults_17'=>false,'category_defaults_deferred'=>true]),null],
 [array_replace($base,['typed_category_persisted'=>false,'category_defaults_17'=>false,'category_defaults_deferred'=>true]),null],
 [$base+['category_defaults_17'=>false,'category_defaults_deferred'=>'true'],null],
 [$base+['category_defaults_deferred'=>true],null],
];
foreach($cases as $i=>[$a,$expected]){try{$result=$m->invoke(null,$a);}catch(RuntimeException $e){$result=null;}if($result!==$expected){fwrite(STDERR,"Category policy case $i failed\n");exit(1);}}
echo "R7 category deferral: 10/10 cases passed\n";
'@
$testFile=Join-Path $out 'temporary-category-policy-test.php'
try{
 [IO.File]::WriteAllText($testFile,$test,$utf8)
 & $PhpExe $testFile (Join-Path $out $phpPath)
 if($LASTEXITCODE -ne 0){throw 'R7 category-specific policy tests failed.'}
}finally{if(Test-Path -LiteralPath $testFile){Remove-Item -LiteralPath $testFile -Force}}
if((Hash (Join-Path $source $psPath)) -cne '50599f5c3ae8e03d800aa644a43fe15a0413127f13b683deb7f9acdf627d95a3' -or (Hash (Join-Path $source $phpPath)) -cne '42de5b227f8400c9329a1a04d89019a0c9b13735c9c9975ce3e057c87f4f46b5'){throw 'Original kit changed.'}
[ordered]@{state='r7_acceptance_only_category_deferral_ready';source_unchanged=$true;exact_release='3.4.5-e2c695c419262dbe0e8022ef869d78fd2422ec2e';category_policy_cases=10;typed_category_required=$true;deferral_owner_attestation_required=$true;installer_changed=$false;commercial_approved=$false;publication_authorized=$false;acceptance_tools=$out;physical_acceptance_sha256=(Hash (Join-Path $out $psPath));decision_policy_sha256=(Hash (Join-Path $out $phpPath))}|ConvertTo-Json
