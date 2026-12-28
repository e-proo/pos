#Requires -Version 5.1
#Requires -RunAsAdministrator
[CmdletBinding()]param(
 [Parameter(Mandatory)][string]$InstalledRoot,[Parameter(Mandatory)][string]$PreparedContainer,
 [Parameter(Mandatory)][string]$CandidateReceipt,[Parameter(Mandatory)][string]$SigningReceipt,
 [Parameter(Mandatory)][string]$WizardReceipt,[Parameter(Mandatory)][string]$SignedExe,
 [Parameter(Mandatory)][string]$PublicDerCertificate,[Parameter(Mandatory)][string]$ExpectedSignedExeSha256,
 [Parameter(Mandatory)][string]$ExpectedCertificateSha256,[Parameter(Mandatory)][string]$ExpectedThumbprint,
 [Parameter(Mandatory)][string]$ExpectedCandidateReceiptSha256,[Parameter(Mandatory)][string]$ExpectedSigningReceiptSha256,
 [Parameter(Mandatory)][string]$ExpectedWizardReceiptSha256,[Parameter(Mandatory)][string]$ExpectedInventorySha256,
 [Parameter(Mandatory)][string]$ExpectedProfileSha256,[Parameter(Mandatory)][string]$ExpectedRootSha256,
 [string]$UnsignedExe,[Parameter(Mandatory)][string]$OutputReceipt
)
. (Join-Path $PSScriptRoot 'PosSupervisedWindowsCommon.ps1')
$sid=Assert-SupervisedAccount
function PinnedJson([string]$Path,[string]$Pin) {
 $path=Assert-SupervisedFile $Path $Pin
 if((Get-Item -LiteralPath $path).Length -gt 1MB){throw 'Public JSON size limit.'}
 Get-Content -LiteralPath $path -Raw|ConvertFrom-Json
}
function Directory([string]$Path) {
 $d=Get-Item -LiteralPath $Path -Force
 if($d -isnot [IO.DirectoryInfo]){throw 'Expected local directory.'}
 $drive=[IO.DriveInfo]::new([IO.Path]::GetPathRoot($d.FullName))
 if($drive.DriveType -ne [IO.DriveType]::Fixed -or $drive.DriveFormat -ine 'NTFS'){throw 'Expected fixed NTFS directory.'}
 $p=$d;while($p){if($p.Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'Linked directory or ancestor.'};$p=$p.Parent}
 $d.FullName
}
function Protected([string]$Path) {
 $entry=Get-Item -LiteralPath $Path -Force
 if($entry.Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'Linked protected entry.'}
 $parent=if($entry.PSIsContainer){$entry.Parent}else{$entry.Directory};while($parent){if($parent.Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'Linked protected ancestor.'};$parent=$parent.Parent}
 $acl=Get-Acl -LiteralPath $entry.FullName
 if($acl.GetOwner([Security.Principal.SecurityIdentifier]).Value -notin @('S-1-5-18','S-1-5-32-544',$sid)){throw 'Protected entry owner mismatch.'}
 $danger=[int64]([Security.AccessControl.FileSystemRights]::Write -bor [Security.AccessControl.FileSystemRights]::Delete -bor [Security.AccessControl.FileSystemRights]::DeleteSubdirectoriesAndFiles -bor [Security.AccessControl.FileSystemRights]::ChangePermissions -bor [Security.AccessControl.FileSystemRights]::TakeOwnership)
 foreach($rule in $acl.GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier])){
  if($rule.AccessControlType -eq 'Allow' -and $rule.IdentityReference.Value -notin @('S-1-5-18','S-1-5-32-544') -and -not ($rule.PropagationFlags -band [Security.AccessControl.PropagationFlags]::InheritOnly) -and ([int64]$rule.FileSystemRights -band $danger)){throw 'Protected entry has unexpected write access.'}
 }
 $entry.FullName
}
function Pair([string]$Actual,[string]$Reviewed) {
 [void](Protected $Actual);[void](Assert-SupervisedFile $Actual (Get-SupervisedHash $Reviewed))
}
function CleanTrust($r) {
 foreach($k in @('root_trust','publisher_trust','machine_root_trust','machine_publisher_trust')){if($r.$k -isnot [bool] -or $r.$k){throw 'Temporary trust receipt not clean.'}}
}
function Attest([string]$Prompt,[string]$Word) {
 if((Read-Host $Prompt) -cne $Word){throw 'Owner did not attest; no acceptance receipt created.'}
}
$root=Directory $InstalledRoot
$container=Directory $PreparedContainer
$payload=Directory (Join-Path $container 'payload')
$output=[IO.Path]::GetFullPath($OutputReceipt)
[void](Directory (Split-Path -Parent $output))
if((Test-Path -LiteralPath $output) -or $output.StartsWith($root.TrimEnd('\')+'\',[StringComparison]::OrdinalIgnoreCase) -or $output.StartsWith($container.TrimEnd('\')+'\',[StringComparison]::OrdinalIgnoreCase)){throw 'New receipt must be outside installation and prepared container.'}
$c=PinnedJson $CandidateReceipt $ExpectedCandidateReceiptSha256
$s=PinnedJson $SigningReceipt $ExpectedSigningReceiptSha256
$w=PinnedJson $WizardReceipt $ExpectedWizardReceiptSha256
if($c.format -ne 1 -or $c.state -cne 'unsigned_customer_envelope_candidate' -or $c.domain -cne 'stable' -or $c.windows_signing_completed -ne $false -or $c.commercial_approved -ne $false -or $c.published -ne $false -or $c.actual_machine_verified -ne $false -or $c.inventory_sha256 -ine $ExpectedInventorySha256 -or $c.profile_sha256 -ine $ExpectedProfileSha256 -or $c.certificate_der_sha256 -ine $ExpectedCertificateSha256 -or $c.certificate_thumbprint -ine $ExpectedThumbprint){throw 'Exact Stable candidate not confirmed.'}
if($s.state -cne 'supervised_stable_exe_signed' -or $s.domain -cne 'stable' -or $s.release -cne $c.release -or $s.candidate_receipt_sha256 -ine $ExpectedCandidateReceiptSha256 -or $s.unsigned_exe_sha256 -ine $c.unsigned_exe_sha256 -or $s.signed_exe_sha256 -ine $ExpectedSignedExeSha256 -or $s.certificate_der_sha256 -ine $ExpectedCertificateSha256 -or $s.certificate_thumbprint -ine $ExpectedThumbprint -or $s.windows_signing_completed -ne $true -or $s.temporary_private_key_removed -ne $true -or $s.commercial_approved -ne $false -or $s.published -ne $false -or $s.actual_machine_verified -ne $false){throw 'Exact supervised signing receipt not confirmed.'}
if($w.state -cne 'supervised_stable_wizard_exited' -or $w.wizard_exit_code -ne 0 -or $w.signed_exe_sha256 -ine $ExpectedSignedExeSha256 -or $w.certificate_der_sha256 -ine $ExpectedCertificateSha256 -or $w.certificate_thumbprint -ine $ExpectedThumbprint -or $w.actual_install_verified -ne $false -or $w.commercial_approved -ne $false){throw 'Exact supervised wizard receipt not confirmed.'}
CleanTrust $s;CleanTrust $w
$exe=Assert-SupervisedFile $SignedExe $ExpectedSignedExeSha256
$cert=Get-SupervisedPublicCert $PublicDerCertificate $ExpectedCertificateSha256 $ExpectedThumbprint
Assert-SupervisedSignature $exe $cert.Thumbprint $ExpectedCertificateSha256 $false
Assert-SupervisedTrustAbsent $cert.Thumbprint
$unsignedVerified=$false
if($UnsignedExe){
 [void](Assert-SupervisedFile $UnsignedExe $c.unsigned_exe_sha256)
 if((Get-Item -LiteralPath $UnsignedExe).Length -ne $c.unsigned_exe_bytes -or (Get-AuthenticodeSignature -LiteralPath $UnsignedExe).Status -ne 'NotSigned'){throw 'Unsigned source changed.'}
 $unsignedVerified=$true
}
$inventoryModule=Assert-SupervisedFile (Join-Path $PSScriptRoot 'PosInstallerInventory.psm1') $c.inventory_module_sha256
Import-Module $inventoryModule -Force
$inventory=Test-PosInstallerPayloadInventory $payload (Join-Path $container 'payload.inventory.json') $ExpectedInventorySha256.ToLowerInvariant()
if($inventory.state -cne 'payload_inventory_verified' -or $inventory.executed -or $inventory.commercial_approved){throw 'Prepared inventory not confirmed.'}
$p=PinnedJson (Join-Path $payload 'customer-payload.json') $ExpectedProfileSha256
$v=$p.review;$m=$v.manager
if($p.format -ne 1 -or $p.kind -cne 'pos-customer-installer-inputs' -or $p.commercial_approved -ne $false -or $v.state -cne 'fresh_installer_inputs_verified' -or $v.domain -cne 'stable' -or $v.application_sequence -ne 1 -or $v.release -cne $c.release -or $v.root_sha256 -ine $ExpectedRootSha256 -or $m.state -cne 'initial_manager_preflight' -or $m.domain -cne 'stable' -or $m.root_sha256 -ine $ExpectedRootSha256 -or $m.payload_verified -ne $true){throw 'Prepared Stable profile mismatch.'}
[void](Assert-SupervisedFile (Join-Path $payload 'initial-trust\root.json') $ExpectedRootSha256)
$archive=Assert-SupervisedFile (Join-Path $payload 'application\release.zip') $v.application_archive_sha256
[void](Assert-SupervisedFile (Join-Path $payload 'application\manifest.json') $v.application_manifest_sha256)
[void](Assert-SupervisedFile (Join-Path $payload 'initial-manager\manifest.json') $m.manifest_sha256)
[void](Assert-SupervisedFile (Join-Path $payload 'initial-manager\release.zip') $m.archive_sha256)
[void](Assert-SupervisedFile (Join-Path $payload 'initial-manager\package.json') $m.package_sha256)
$statePath=Protected (Join-Path $root 'control\installed.json')
$state=Get-Content -LiteralPath $statePath -Raw|ConvertFrom-Json;$stateHash=Get-SupervisedHash $statePath
$descriptorPath=Protected (Join-Path $root 'control\update-trust.json')
$d=Get-Content -LiteralPath $descriptorPath -Raw|ConvertFrom-Json;$descriptorHash=Get-SupervisedHash $descriptorPath
if($state.state -cne 'ready_local_only' -or $state.sequence -ne 1 -or $state.release -cne $c.release -or $state.runtime_manifest_sha256 -ine $v.runtime_manifest_sha256 -or $d.domain -cne 'stable' -or $d.anchor_sha256 -ine $ExpectedRootSha256 -or $d.manager_release -cne $m.manager_id -or $d.manager_version -cne $m.manager_version -or $d.manager_sequence -ne $m.manager_sequence -or $d.manager_manifest_sha256 -ine $m.manifest_sha256 -or $d.manager_package_sha256 -ine $m.package_sha256){throw 'Installed generation or Stable root/manager mismatch.'}
if($state.release -cnotmatch '^[0-9]+\.[0-9]+\.[0-9]+(?:[-.][a-z0-9.-]+)?-[a-f0-9]{40}$'){throw 'Unsafe release ID.'}
$release=Directory (Join-Path $root ('releases\'+$state.release))
$manifest=Assert-SupervisedFile (Join-Path $release '.release-manifest.json') $v.application_manifest_sha256
[void](Protected $manifest)
$sig=Protected (Join-Path $release '.release-manifest.sig')
$key=Protected (Join-Path $root 'trust\release-public.pem')
[void](Assert-SupervisedFile $key $v.publisher_key_sha256)
$deployment=Directory (Join-Path $payload 'deployment')
$bootstrap=Directory (Join-Path $root 'bootstrap')
$stack=[Collections.Generic.Stack[string]]::new();$stack.Push($bootstrap)
while($stack.Count){
 $dir=$stack.Pop();[void](Protected $dir)
 foreach($entry in Get-ChildItem -LiteralPath $dir -Force){
  [void](Protected $entry.FullName)
  if($entry.PSIsContainer){$stack.Push($entry.FullName)}else{Pair $entry.FullName (Join-Path $deployment ($entry.FullName.Substring($bootstrap.Length+1)))}
 }
}
$releaseTool=Join-Path $root 'management\pos-release.php'
Pair $releaseTool (Join-Path $deployment 'pos-release.php')
Pair (Join-Path $root 'management\PosRelease.php') (Join-Path $deployment 'PosRelease.php')
$php=Protected (Join-Path $root 'runtime\php\php.exe');$ini=Protected (Join-Path $root 'config\php\php.ini')
$appProof=(& $php -c $ini $releaseTool verify $archive $manifest $sig $key|Out-String)|ConvertFrom-Json
if($LASTEXITCODE -ne 0 -or $appProof.id -cne $c.release -or $appProof.sequence -ne 1 -or $appProof.verified -ne $true){throw 'Installed release signature could not be verified.'}
$appManifest=Get-Content -LiteralPath $manifest -Raw|ConvertFrom-Json
foreach($junction in @(@('writable','writable'),@('public\uploads','media'))){
 $link=Get-Item -LiteralPath (Join-Path $release $junction[0]) -Force
 $target=Directory (Join-Path $root $junction[1])
 if($link.LinkType -cne 'Junction' -or @($link.Target).Count -ne 1 -or [IO.Path]::GetFullPath([string](@($link.Target)[0])).TrimEnd('\') -ine $target.TrimEnd('\')){throw 'Persistent junction target mismatch.'}
}
$immutable=0;$skipped=0
$expected=[Collections.Generic.HashSet[string]]::new([StringComparer]::OrdinalIgnoreCase)
[void]$expected.Add('.release-manifest.json');[void]$expected.Add('.release-manifest.sig')
foreach($entry in $appManifest.files.PSObject.Properties){
 $relative=$entry.Name;Assert-PosInstallerRelativePath $relative
 if($relative.StartsWith('writable/',[StringComparison]::Ordinal) -or $relative.StartsWith('public/uploads/',[StringComparison]::Ordinal)){$skipped++;continue}
 if(-not $expected.Add($relative)){throw 'Duplicate immutable path.'}
 $file=Assert-SupervisedFile (Join-Path $release ($relative.Replace('/','\'))) $entry.Value.sha256
 [void](Protected $file)
 if((Get-Item -LiteralPath $file).Length -ne $entry.Value.bytes){throw 'Immutable file size mismatch.'};$immutable++
}
if($immutable -lt 1 -or $skipped -lt 1){throw 'Unexpected installed immutable/persistent inventory.'}
$scan=[Collections.Generic.Stack[string]]::new();$scan.Push($release)
while($scan.Count){
 $dir=$scan.Pop();[void](Protected $dir)
 foreach($entry in Get-ChildItem -LiteralPath $dir -Force){
  $rel=$entry.FullName.Substring($release.Length+1).Replace('\','/')
  if($rel -cin @('writable','public/uploads')){continue}
  [void](Protected $entry.FullName)
  if($entry.PSIsContainer){$scan.Push($entry.FullName)}
  elseif(-not $expected.Remove($rel)){throw 'Unexpected immutable application file.'}
 }
}
if($expected.Count -ne 0){throw 'Immutable application inventory incomplete.'}
$current=(& $php -c $ini (Join-Path $bootstrap 'pos-manager.php') current $root|Out-String)|ConvertFrom-Json
if($LASTEXITCODE -ne 0 -or $current.active -ne $true -or $current.domain -cne 'stable' -or $current.anchor_sha256 -ine $ExpectedRootSha256 -or $current.id -cne $m.manager_id -or $current.manifest_sha256 -ine $m.manifest_sha256 -or $current.package_sha256 -ine $m.package_sha256){throw 'Active manager identity mismatch.'}
$launcher=Join-Path $bootstrap 'windows\Invoke-PosMaintenance.ps1'
$ps=Join-Path $env:SystemRoot 'System32\WindowsPowerShell\v1.0\powershell.exe'
function Verify-CenterStatus {
$health=(& $ps -NoProfile -NonInteractive -ExecutionPolicy RemoteSigned -File $launcher -InstallRoot $root -Action CenterStatus|Out-String)|ConvertFrom-Json
if($LASTEXITCODE -ne 0 -or $health.state -cne 'center_status' -or $health.application -cne $c.release -or $health.application_sequence -ne 1 -or $health.manager -cne $m.manager_version -or $health.domain -cne 'stable' -or $health.http_ready -ne $true -or $null -eq $health.open_shifts -or $health.open_shifts -ne 0 -or $health.pending -ne $false -or $health.runtime_pending -ne $false -or @($health.services).Count -ne 2 -or @($health.services|Where-Object{$_ -cne 'Running'}).Count){throw 'Local health, closed shift or services not confirmed.'}
}
Verify-CenterStatus
foreach($svc in @(@($state.apache_service,'runtime\apache\bin\httpd.exe'),@($state.mariadb_service,'runtime\mariadb\bin\mariadbd.exe'))){
 if([string]$svc[0] -cnotmatch '^[A-Za-z][A-Za-z0-9_-]{0,24}-(Apache|MariaDB)$'){throw 'Invalid service identity.'}
 $actual=Get-CimInstance Win32_Service -Filter "Name='$($svc[0])'"
 $serviceExe=[regex]::Escape((Join-Path $root $svc[1]))
 $servicePattern='^(?:"'+$serviceExe+'"|'+$serviceExe+')(?:\s|$)'
 if($null -eq $actual -or $actual.State -cne 'Running' -or $actual.StartName -ine "NT SERVICE\$($svc[0])" -or $actual.PathName -notmatch $servicePattern){throw 'Service ownership mismatch.'}
}
$backupPath=Protected (Join-Path $root 'control\last-backup.json')
$backupHash=Get-SupervisedHash $backupPath;$b=Get-Content -LiteralPath $backupPath -Raw|ConvertFrom-Json
$backupRoot=Directory (Join-Path $root 'backups');$encrypted=Assert-SupervisedFile $b.backup $b.sha256
if($b.integrity_verified -ne $true -or -not $encrypted.StartsWith($backupRoot.TrimEnd('\')+'\',[StringComparison]::OrdinalIgnoreCase) -or [IO.Path]::GetExtension($encrypted) -ine '.posbackup' -or [DateTimeOffset]::Parse($b.created_utc) -lt [DateTimeOffset]::Parse($state.installed_utc) -or [DateTimeOffset]::Parse($b.created_utc) -gt [DateTimeOffset]::UtcNow -or [DateTimeOffset]::Parse($b.created_utc) -lt [DateTimeOffset]::UtcNow.AddHours(-24)){throw 'Fresh encrypted verified backup required.'}
$f=[IO.File]::OpenRead($encrypted)
try{$magic=New-Object byte[] 11;if($f.Read($magic,0,11) -ne 11 -or [Text.Encoding]::ASCII.GetString($magic) -cne ('POSBACKUP1'+[char]10)){throw 'Backup encrypted container magic mismatch.'}}finally{$f.Dispose()}
Write-Host 'Signed files, active Stable manager, services, HTTP login, closed shifts and fresh encrypted backup verified.'
Attest 'Did you personally see Arabic and Yemeni rial on first launch, before manual configuration? Type ARABIC-YER' 'ARABIC-YER'
Attest 'Did you see 17 default grocery categories and save/reopen a typed custom category? Type CATEGORIES' 'CATEGORIES'
Attest 'Did you disconnect Internet, make a local sale, verify persistence and close the test shift? Type SALE-SHIFT' 'SALE-SHIFT'
Attest 'Are you the owner and did you personally perform the actual signed installer acceptance (not a canceled wizard)? Type ACCEPT-OWNER-STABLE' 'ACCEPT-OWNER-STABLE'
Verify-CenterStatus
if((Get-SupervisedHash $statePath) -cne $stateHash -or (Get-SupervisedHash $descriptorPath) -cne $descriptorHash -or (Get-SupervisedHash $backupPath) -cne $backupHash){throw 'Protected evidence changed; repeat read-only verification.'}
Assert-SupervisedTrustAbsent $cert.Thumbprint
$proof=@{
 format=1;kind='epro-pos-stable-owner-field-acceptance';state='owner_stable_exe_physical_acceptance';domain='stable';verified_at=[DateTimeOffset]::UtcNow.ToUnixTimeSeconds()
 release=$c.release;application_archive_sha256=$v.application_archive_sha256.ToLowerInvariant();application_manifest_sha256=$v.application_manifest_sha256.ToLowerInvariant()
 manager_release=$m.manager_id;manager_archive_sha256=$m.archive_sha256.ToLowerInvariant();manager_manifest_sha256=$m.manifest_sha256.ToLowerInvariant()
 root_sha256=$ExpectedRootSha256.ToLowerInvariant();inventory_sha256=$ExpectedInventorySha256.ToLowerInvariant();profile_sha256=$ExpectedProfileSha256.ToLowerInvariant()
 signed_exe_sha256=$ExpectedSignedExeSha256.ToLowerInvariant();certificate_der_sha256=$ExpectedCertificateSha256.ToLowerInvariant();certificate_thumbprint=$cert.Thumbprint
 candidate_receipt_sha256=$ExpectedCandidateReceiptSha256.ToLowerInvariant();signing_receipt_sha256=$ExpectedSigningReceiptSha256.ToLowerInvariant();wizard_receipt_sha256=$ExpectedWizardReceiptSha256.ToLowerInvariant()
 installer_exit_code=0;actual_machine_verified=$true;owner_attested=$true;commercial_approved=$false;published=$false
 services_running=$true;http_status=200;http_ready=$true;manager_identity_verified=$true;application_files_verified=$true;open_shifts=0
 backup_verified=$true;backup_sha256=$b.sha256.ToLowerInvariant();backup_receipt_sha256=$backupHash.ToLowerInvariant()
 root_trust=$false;publisher_trust=$false;machine_root_trust=$false;machine_publisher_trust=$false
 arabic_default=$true;yemen_currency_default=$true;category_defaults_17=$true;typed_category_persisted=$true;offline_sale_verified=$true;shift_verified=$true
 printer_verified=$false;barcode_verified=$false;mobile_verified=$false;unsigned_source_verified=$unsignedVerified
 immutable_files_verified=$immutable;persistent_template_files_skipped=$skipped;known_persistent_junctions_verified=$true;runtime_manifest_sha256=$v.runtime_manifest_sha256.ToLowerInvariant()
}
$names=[string[]]@($proof.Keys);[Array]::Sort($names,[StringComparer]::Ordinal)
$canonical=[ordered]@{};foreach($name in $names){$canonical[$name]=$proof[$name]}
$json=$canonical|ConvertTo-Json -Compress
$stream=[IO.File]::Open($output,[IO.FileMode]::CreateNew,[IO.FileAccess]::Write,[IO.FileShare]::None)
try{$bytes=[Text.UTF8Encoding]::new($false).GetBytes($json);$stream.Write($bytes,0,$bytes.Length);$stream.Flush($true)}finally{$stream.Dispose()}
$json
Write-Host ('Public acceptance receipt SHA256: '+(Get-SupervisedHash $output).ToLowerInvariant())
