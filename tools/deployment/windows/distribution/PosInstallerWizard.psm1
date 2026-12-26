#Requires -Version 5.1
# Read-only preflight and the single reviewed setup engine. No service or
# database mutation takes place except through Install-POS.ps1.
Set-StrictMode -Version Latest
$ErrorActionPreference='Stop'
function Assert-PosWizardFile([string]$Path,[long]$Max=1073741824){
    if(-not (Test-Path -LiteralPath $Path -PathType Leaf)){throw 'file_missing'}
    $item=Get-Item -LiteralPath $Path -Force
    if($item.Length -lt 1 -or $item.Length -gt $Max -or ($item.Attributes -band [IO.FileAttributes]::ReparsePoint)){throw 'file_invalid'}
    $parent=$item.Directory
    while($parent){if($parent.Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'path_link'};$parent=$parent.Parent}
    $item
}
function Assert-PosWizardPin([string]$Path,[string]$Pin,[long]$Max){
    if($Pin -cnotmatch '^[a-fA-F0-9]{64}$'){throw 'pin_required'}
    $item=Assert-PosWizardFile $Path $Max
    if((Get-FileHash -LiteralPath $item.FullName -Algorithm SHA256).Hash -ine $Pin){throw 'pin_mismatch'}
}
function Get-PosWizardDelivery([string]$Bundle){
    $file=Assert-PosWizardFile (Join-Path $Bundle 'delivery.json') 16384
    $m=[IO.File]::ReadAllText($file.FullName)|ConvertFrom-Json
    if($m.format -ne 1 -or $m.lab_only -isnot [bool] -or $m.sequence -ne 1 -or
       $m.release -cnotmatch '^[0-9]+\.[0-9]+\.[0-9]+(?:-[a-z0-9]+(?:[.-][a-z0-9]+)*)?-[a-f0-9]{40}$' -or
       $m.runtime_manifest_sha256 -cnotmatch '^[a-fA-F0-9]{64}$' -or $m.publisher_key_sha256 -cnotmatch '^[a-fA-F0-9]{64}$' -or
       (($m.release -match '(?i)(?:^|-)lab(?:-|$)') -ne $m.lab_only)){throw 'delivery_invalid'}
    $m
}
function Test-PosWizardTrust([string]$Bundle,[string]$RuntimePin,[string]$PublisherPin,[string]$RootFile,[string]$RootPin,[string]$ManagerFolder){
    $m=Get-PosWizardDelivery $Bundle
    if($RuntimePin -ine $m.runtime_manifest_sha256 -or $PublisherPin -ine $m.publisher_key_sha256){throw 'pin_mismatch'}
    Assert-PosWizardPin (Join-Path $Bundle 'runtime\runtime-manifest.json') $RuntimePin 20MB
    Assert-PosWizardPin (Join-Path $Bundle 'publisher-public.pem') $PublisherPin 65536
    Assert-PosWizardPin $RootFile $RootPin 1MB
    if(-not (Test-Path -LiteralPath $ManagerFolder -PathType Container)){throw 'manager_missing'}
    $names=@(Get-ChildItem -LiteralPath $ManagerFolder -Force | ForEach-Object Name | Sort-Object)
    if(($names -join ',') -cne 'catalog.json,manifest.json,package.json,release.zip'){throw 'manager_invalid'}
    foreach($name in $names){[void](Assert-PosWizardFile (Join-Path $ManagerFolder $name) $(if($name -eq 'release.zip'){64MB}else{8MB}))}
    [void](Assert-PosWizardFile (Join-Path $Bundle 'Install-POS.ps1') 65536)
    [pscustomobject]@{release=$m.release;lab=[bool]$m.lab_only;domain=$(if($m.lab_only){'beta'}else{'stable'});root_file=(Get-Item -LiteralPath $RootFile).FullName;manager_folder=(Get-Item -LiteralPath $ManagerFolder).FullName}
}
function Test-PosWizardDestination([string]$Root,[string]$Prefix,[int]$HttpPort,[int]$DatabasePort){
    if($env:OS -ne 'Windows_NT' -or -not [Environment]::Is64BitOperatingSystem -or -not [Environment]::Is64BitProcess){throw 'windows_x64'}
    $path=[IO.Path]::GetFullPath($Root).TrimEnd([char]'\')
    if($path -cnotmatch '^[A-Za-z]:\\[A-Za-z0-9_-]+(?:\\[A-Za-z0-9_-]+)*$' -or $path.Length -gt 90 -or (Test-Path -LiteralPath $path)){throw 'destination_new'}
    $parentPath=Split-Path -Parent $path
    if(-not(Test-Path -LiteralPath $parentPath -PathType Container)){throw 'destination_parent'}
    $parent=Get-Item -LiteralPath $parentPath -Force
    while($parent){if($parent.Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'path_link'};$parent=$parent.Parent}
    $drive=[IO.DriveInfo]::new([IO.Path]::GetPathRoot($path))
    if($drive.DriveType -ne [IO.DriveType]::Fixed -or $drive.AvailableFreeSpace -lt 10GB){throw 'disk_space'}
    if($Prefix -cnotmatch '^[A-Za-z][A-Za-z0-9_-]{0,24}$'){throw 'service_name'}
    if($HttpPort -lt 1024 -or $HttpPort -gt 65535 -or $DatabasePort -lt 1024 -or $DatabasePort -gt 65535 -or $HttpPort -eq $DatabasePort){throw 'port_invalid'}
    foreach($name in @("$Prefix-Apache","$Prefix-MariaDB")){if(Get-Service -Name $name -ErrorAction SilentlyContinue){throw 'service_in_use'}}
    foreach($port in @($HttpPort,$DatabasePort)){if(@(Get-NetTCPConnection -LocalPort $port -State Listen -ErrorAction SilentlyContinue).Count){throw 'port_in_use'}}
    $desktop=[Environment]::GetFolderPath([Environment+SpecialFolder]::CommonDesktopDirectory)
    foreach($name in @("$Prefix.url","$Prefix - إدارة وصيانة.lnk")){if(Test-Path -LiteralPath (Join-Path $desktop $name)){throw 'shortcut_in_use'}}
    [pscustomobject]@{root=$path;prefix=$Prefix;http=$HttpPort;database=$DatabasePort;free_gib=[Math]::Round($drive.AvailableFreeSpace/1GB,1)}
}
function New-PosWizardSecurePassword([string]$First,[string]$Second){
    if($First -cne $Second){throw 'password_match'}
    if($First.Length -lt 12 -or [Text.Encoding]::UTF8.GetByteCount($First) -gt 72 -or $First -match '[\x00-\x1f\x7f]' -or $First.Trim().Length -eq 0){throw 'password_length'}
    ConvertTo-SecureString $First -AsPlainText -Force
}
function Invoke-PosWizardInstall([string]$Bundle,[hashtable]$Parameters){
    $ErrorActionPreference='Stop'
    # Recheck immediately before side effects. No metadata pin is self-trusted.
    $t=Test-PosWizardTrust $Bundle $Parameters.ExpectedRuntimeManifestSha256 $Parameters.ExpectedPublisherKeySha256 $Parameters.TrustRootFile $Parameters.ExpectedRootSha256 $Parameters.ManagerPackageDirectory
    $p=Test-PosWizardDestination $Parameters.InstallRoot $Parameters.ServicePrefix $Parameters.HttpPort $Parameters.DatabasePort
    if($t.domain -cne $Parameters.TrustDomain -or $t.lab -ne [bool]$Parameters.ConfirmLabUse -or
       -not $Parameters.ConfirmFreshInstall -or -not $Parameters.ConfirmInitializeManager){throw 'confirmation_required'}
    if($Parameters.AdminPassword -isnot [Security.SecureString]){throw 'password_length'}
    $script=Join-Path $Bundle 'Install-POS.ps1'
    Write-Progress -Activity 'POS' -Status 'install_engine' -PercentComplete -1
    # The secure password stays in this in-process worker; neither stdout,
    # a generated command line nor a temporary script carries it.
    & $script @Parameters | Out-Null
    Write-Progress -Activity 'POS' -Status 'verify_center' -PercentComplete -1
    $fixed=Join-Path $p.root 'bootstrap\windows\Invoke-PosMaintenance.ps1'
    $center=(& $fixed -InstallRoot $p.root -Action CenterStatus | Out-String)|ConvertFrom-Json
    $shortcut=Join-Path ([Environment]::GetFolderPath([Environment+SpecialFolder]::CommonDesktopDirectory)) "$($p.prefix) - إدارة وصيانة.lnk"
    if($center.state -cne 'center_status' -or $center.application -cne $t.release -or $center.application_sequence -ne 1 -or $center.manager -cnotmatch '^[0-9]+\.[0-9]+\.[0-9]+' -or $center.domain -cne $t.domain -or
       -not $center.http_ready -or $center.pending -or @($center.services|Where-Object{$_ -ne 'Running'}).Count -or -not(Test-Path -LiteralPath $shortcut -PathType Leaf)){throw 'center_not_ready'}
    [pscustomobject]@{state='ready_verified';url="http://127.0.0.1:$($p.http)/";manager=[string]$center.manager;center=$true}
}
function Get-PosWizardError([string]$Code){
    switch -Regex ($Code){
        '^pin_required$|^pin_mismatch$'{'البصمة غير صحيحة أو غير متطابقة. استخدم البصمة المعتمدة من المطور، وليس من الحزمة نفسها.';break}
        '^file_missing$|^file_invalid$|^delivery_invalid$|^manager_missing$|^manager_invalid$'{'ملفات التثبيت أو حزمة مركز الصيانة ناقصة أو غير صالحة.';break}
        '^destination_new$|^destination_parent$|^path_link$'{'اختر مسارًا محليًا قصيرًا وجديدًا داخل مجلد أب موجود، دون روابط أو مجلد سابق.';break}
        '^disk_space$'{'يتطلب التثبيت قرصًا محليًا ثابتًا ومساحة فارغة 10 غيغابايت على الأقل.';break}
        '^service_name$|^service_in_use$|^shortcut_in_use$'{'اسم الخدمة غير صالح أو مستخدم. اختر اسمًا مستقلًا؛ لن نغيّر الخدمات القديمة.';break}
        '^port_invalid$|^port_in_use$'{'اختر منفذين مختلفين ومتاحين بين 1024 و65535.';break}
        '^password_match$'{'كلمتا المرور غير متطابقتين.';break}
        '^password_length$'{'اختر كلمة مرور من 12 حرفًا على الأقل وحتى 72 بايت UTF-8 دون محارف تحكم.';break}
        'Windows restart \(exit (3010|1641)\)'{'يتطلب Microsoft VC++ إعادة تشغيل Windows. لم تُنشأ خدمات POS. أعد فتح المثبت بعد إعادة التشغيل.';break}
        '^windows_x64$'{'يتطلب النظام Windows بنواة 64 بت وPowerShell بنواة 64 بت.';break}
        default{'تعذرت العملية بأمان. لا تحذف الملفات أو تعِد التثبيت فوق أي مسار موجود؛ راجع الدعم وسجل التثبيت الخاص.'}
    }
}
Export-ModuleMember -Function Get-PosWizardDelivery,Test-PosWizardTrust,Test-PosWizardDestination,New-PosWizardSecurePassword,Invoke-PosWizardInstall,Get-PosWizardError
