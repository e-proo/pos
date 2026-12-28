#Requires -Version 5.1
# Windows native graphical front-end. Trust pins must be obtained independently.
[CmdletBinding()]param([switch]$LayoutProbe,
    [string]$PreparedInventoryPath,[ValidatePattern('^[a-f0-9]{64}$')][string]$ExpectedPreparedInventorySha256,
    [ValidatePattern('^[a-f0-9]{64}$')][string]$ExpectedPreparedProfileSha256,[string]$EnvelopePath,
    [ValidatePattern('^[a-fA-F0-9]{40}$')][string]$ExpectedEnvelopeSignerThumbprint)
Set-StrictMode -Version Latest
$ErrorActionPreference='Stop'
if($LayoutProbe -and $env:GITHUB_ACTIONS -cne 'true'){throw 'Layout probe is restricted to CI.'}
if($env:OS -ne 'Windows_NT' -or -not [Environment]::Is64BitOperatingSystem -or -not [Environment]::Is64BitProcess){throw '64-bit Windows PowerShell is required.'}
$principal=[Security.Principal.WindowsPrincipal]::new([Security.Principal.WindowsIdentity]::GetCurrent())
$preparedFields=@('PreparedInventoryPath','ExpectedPreparedInventorySha256','ExpectedPreparedProfileSha256','EnvelopePath','ExpectedEnvelopeSignerThumbprint')
$bound=$PSBoundParameters
$preparedCount=@($preparedFields|Where-Object {$bound.ContainsKey($_)}).Count
$preparedMode=$preparedCount -gt 0
if($preparedMode -and ($preparedCount -ne $preparedFields.Count -or -not $PreparedInventoryPath -or -not $EnvelopePath -or -not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator))){throw 'Prepared installer requires an already verified elevated launcher and complete independent pins.'}
# Never elevate or import another script from a prepared-but-writable tree.
# The native signed launcher must already have verified the extracted bytes.
if($preparedMode){
    $signature=Get-AuthenticodeSignature -LiteralPath $EnvelopePath
    if($signature.Status -ne 'Valid' -or -not $signature.SignerCertificate -or $signature.SignerCertificate.Thumbprint -ine $ExpectedEnvelopeSignerThumbprint){throw 'Prepared installer envelope is not trusted.'}
    $trusted=@('S-1-5-18','S-1-5-32-544')
    try{$trusted+=([Security.Principal.NTAccount]::new('NT SERVICE','TrustedInstaller')).Translate([Security.Principal.SecurityIdentifier]).Value}catch{}
    $danger=[int64]([Security.AccessControl.FileSystemRights]::Write -bor [Security.AccessControl.FileSystemRights]::Delete -bor [Security.AccessControl.FileSystemRights]::DeleteSubdirectoriesAndFiles -bor [Security.AccessControl.FileSystemRights]::ChangePermissions -bor [Security.AccessControl.FileSystemRights]::TakeOwnership)
    $r=Get-Item -LiteralPath $PSScriptRoot -Force
    if($r.Name -cne 'payload' -or -not $r.Parent){throw 'Prepared payload path is unsafe.'}
    $paths=@($r.FullName,$r.Parent.FullName,$PSCommandPath,(Join-Path $PSScriptRoot 'PosPreparedInstaller.psm1'),(Join-Path $PSScriptRoot 'PosInstallerInventory.psm1'),(Join-Path $PSScriptRoot 'PosInstallerWizard.psm1'))
    foreach($path in $paths){
        $item=Get-Item -LiteralPath $path -Force
        if($item.Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'Prepared payload path is unsafe.'}
        $acl=Get-Acl -LiteralPath $item.FullName
        if($acl.GetOwner([Security.Principal.SecurityIdentifier]).Value -notin $trusted){throw 'Prepared payload ownership is unsafe.'}
        foreach($rule in $acl.GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier])){
            if($rule.AccessControlType -eq 'Allow' -and -not ($rule.PropagationFlags -band [Security.AccessControl.PropagationFlags]::InheritOnly) -and $rule.IdentityReference.Value -notin $trusted -and ([int64]$rule.FileSystemRights -band $danger)){throw 'Prepared payload permissions are unsafe.'}
        }
    }
    $ancestor=$r.Parent.Parent
    while($ancestor){
        if($ancestor.Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'Prepared payload ancestor is unsafe.'}
        $acl=Get-Acl -LiteralPath $ancestor.FullName
        if($acl.GetOwner([Security.Principal.SecurityIdentifier]).Value -notin $trusted){throw 'Prepared payload ancestor is unsafe.'}
        $parentDanger=[int64]([Security.AccessControl.FileSystemRights]::DeleteSubdirectoriesAndFiles -bor [Security.AccessControl.FileSystemRights]::ChangePermissions -bor [Security.AccessControl.FileSystemRights]::TakeOwnership)
        foreach($rule in $acl.GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier])){
            if($rule.AccessControlType -eq 'Allow' -and -not ($rule.PropagationFlags -band [Security.AccessControl.PropagationFlags]::InheritOnly) -and $rule.IdentityReference.Value -notin $trusted -and ([int64]$rule.FileSystemRights -band $parentDanger)){throw 'Prepared payload ancestor is unsafe.'}
        }
        $ancestor=$ancestor.Parent
    }
}
if(-not $preparedMode -and -not $LayoutProbe -and -not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)){
    # No input or password is collected until after UAC.
    try{
        $ps=Join-Path $env:SystemRoot 'System32\WindowsPowerShell\v1.0\powershell.exe'
        Start-Process -FilePath $ps -ArgumentList @('-NoProfile','-STA','-WindowStyle','Hidden','-ExecutionPolicy','RemoteSigned','-File',('"{0}"' -f $PSCommandPath)) -Verb RunAs
    }catch{Add-Type -AssemblyName System.Windows.Forms;[void][Windows.Forms.MessageBox]::Show('تحتاج عملية التثبيت إلى موافقة مسؤول Windows.','نظام نقاط البيع')}
    return
}
Import-Module (Join-Path $PSScriptRoot 'PosInstallerWizard.psm1') -Force
Add-Type -AssemblyName System.Windows.Forms
Add-Type -AssemblyName System.Drawing
[Windows.Forms.Application]::EnableVisualStyles()
$green=[Drawing.Color]::FromArgb(15,100,76);$dark=[Drawing.Color]::FromArgb(27,51,43);$muted=[Drawing.Color]::FromArgb(77,99,91)
$paper=[Drawing.Color]::FromArgb(241,245,243);$white=[Drawing.Color]::White
$preparedTrust=$null
function ReadPreparedTrust{
    Get-PosPreparedInstallerTrust $PSScriptRoot $PreparedInventoryPath $ExpectedPreparedInventorySha256 $ExpectedPreparedProfileSha256 $EnvelopePath $ExpectedEnvelopeSignerThumbprint
}
try{
    $delivery=if($LayoutProbe -and -not $preparedMode){[pscustomobject]@{lab_only=$true;release='3.4.5-native-lab-fixture'}}else{Get-PosWizardDelivery $PSScriptRoot}
    if($preparedMode){
        Import-Module (Join-Path $PSScriptRoot 'PosPreparedInstaller.psm1') -Force
        $preparedTrust=ReadPreparedTrust
        if($preparedTrust.release -cne $delivery.release -or $preparedTrust.domain -cne $(if($delivery.lab_only){'beta'}else{'stable'})){throw 'prepared_profile_invalid'}
    }
}
catch{if($LayoutProbe){throw};[void][Windows.Forms.MessageBox]::Show('حزمة التثبيت ناقصة أو لا تطابق بيانات الإصدار. لا تستخدمها.','نظام نقاط البيع');exit 21}
$lab=[bool]$delivery.lab_only
$u=@{page=0;busy=$false;worker=$null;async=$null;password=$null;trust=$null;pins=$null;dest=$null;params=$null;complete=$false;result=$null;locked=$false;step='';mode='';advanced=$false;failed=$false}
$form=New-Object Windows.Forms.Form
$form.Text='معالج تثبيت نظام نقاط البيع';$form.RightToLeft='Yes';$form.RightToLeftLayout=$true;$form.StartPosition='CenterScreen';$form.Font=[Drawing.Font]::new('Segoe UI',11);$form.AutoScaleMode='Dpi';$form.BackColor=$paper
$primary=[Windows.Forms.Screen]::PrimaryScreen;$screen=if($primary){$primary.WorkingArea}else{[Drawing.Rectangle]::new(0,0,1024,768)}
$brandIcon=$null
foreach($iconPath in @((Join-Path $PSScriptRoot 'pos-brand.ico'),(Join-Path $PSScriptRoot 'deployment\windows\pos-brand.ico'),(Join-Path (Split-Path -Parent $PSScriptRoot) 'pos-brand.ico'))){
    if((Test-Path -LiteralPath $iconPath -PathType Leaf) -and (Get-FileHash -LiteralPath $iconPath -Algorithm SHA256).Hash -ieq '0defc05d61a8f26bf19493656bf33be727daa52a74184aebc979cf44367902b0'){
        $brandIcon=[Drawing.Icon]::new($iconPath);$form.Icon=$brandIcon;break
    }
}
if($preparedMode -and -not $brandIcon){throw 'prepared_brand_icon_missing'}
$form.Size=[Drawing.Size]::new([Math]::Min(860,$screen.Width-30),[Math]::Min(740,$screen.Height-36))
$form.MinimumSize=[Drawing.Size]::new([Math]::Min(530,$screen.Width-20),[Math]::Min(440,$screen.Height-20))
function Label([string]$Text,[int]$Size=11,[Drawing.Color]$Color=$dark){
    $l=New-Object Windows.Forms.Label;$l.Text=$Text;$l.AutoSize=$true;$l.Font=[Drawing.Font]::new('Segoe UI',$Size);$l.ForeColor=$Color;$l.Padding=[Windows.Forms.Padding]::new(3,5,3,5);$l.Dock='Top';$l.TextAlign='MiddleLeft';$l
}
function Button([string]$Text,[bool]$Primary){
    $b=New-Object Windows.Forms.Button;$b.Text=$Text;$b.AccessibleName=$Text;$b.AutoSize=$true;$b.MinimumSize=[Drawing.Size]::new(110,44);$b.Padding=[Windows.Forms.Padding]::new(12,4,12,4);$b.Margin=[Windows.Forms.Padding]::new(5);$b.FlatStyle='Flat';$b.Tag=$Primary;$b.BackColor=if($Primary){$green}else{$white};$b.ForeColor=if($Primary){$white}else{$dark};$b
}
$outer=New-Object Windows.Forms.TableLayoutPanel;$outer.Dock='Fill';$outer.ColumnCount=1;$outer.RowCount=3;[void]$outer.ColumnStyles.Add([Windows.Forms.ColumnStyle]::new('Percent',100))
[void]$outer.RowStyles.Add([Windows.Forms.RowStyle]::new('AutoSize'));[void]$outer.RowStyles.Add([Windows.Forms.RowStyle]::new('Percent',100));[void]$outer.RowStyles.Add([Windows.Forms.RowStyle]::new('AutoSize'))
$outer.Padding=[Windows.Forms.Padding]::new(16);$form.Controls.Add($outer)
$header=New-Object Windows.Forms.FlowLayoutPanel;$header.Dock='Fill';$header.AutoSize=$true;$header.FlowDirection='TopDown';$header.WrapContents=$false
$title=Label 'نظام نقاط البيع | POS' 20 $green;[void]$header.Controls.Add($title)
$subtitle=Label $(if($lab){'مختبر تجريبي فقط | لا تستخدم هذه الحزمة في المحل'}else{'تثبيت محلي مستقل | إدارة وصيانة من سطح المكتب'}) 11 $muted;[void]$header.Controls.Add($subtitle)
$counter=Label '١ من ٣ • التحقق من الحزمة' 12 $green;[void]$header.Controls.Add($counter)
$outer.Controls.Add($header,0,0)
$hostPanel=New-Object Windows.Forms.Panel;$hostPanel.Dock='Fill';$hostPanel.AutoScroll=$true;$hostPanel.BackColor=$white;$outer.Controls.Add($hostPanel,0,1)
$footer=New-Object Windows.Forms.TableLayoutPanel;$footer.Dock='Fill';$footer.ColumnCount=1;$footer.AutoSize=$true
$banner=Label 'لن يتم تعديل الجهاز قبل موافقتك الصريحة.' 10 $muted;[void]$footer.Controls.Add($banner)
$bar=New-Object Windows.Forms.ProgressBar;$bar.Dock='Top';$bar.Height=8;$bar.Style='Marquee';$bar.MarqueeAnimationSpeed=0;$bar.Visible=$false;[void]$footer.Controls.Add($bar)
$nav=New-Object Windows.Forms.FlowLayoutPanel;$nav.Dock='Fill';$nav.FlowDirection='RightToLeft';$nav.AutoSize=$true;$nav.WrapContents=$true
$next=Button 'التالي' $true;$back=Button 'رجوع' $false;$close=Button 'إغلاق' $false
[void]$nav.Controls.Add($next);[void]$nav.Controls.Add($back);[void]$nav.Controls.Add($close);[void]$footer.Controls.Add($nav);$outer.Controls.Add($footer,0,2)
$pages=@()
function NewPage{
    $p=New-Object Windows.Forms.TableLayoutPanel;$p.Dock='Top';$p.AutoSize=$true;$p.AutoSizeMode='GrowAndShrink';$p.ColumnCount=1;[void]$p.ColumnStyles.Add([Windows.Forms.ColumnStyle]::new('Percent',100));$p.Padding=[Windows.Forms.Padding]::new(12);$p.BackColor=$white;$p
}
function AddField([object]$Page,[string]$Caption,[string]$Value='', [switch]$Password){
    [void]$Page.Controls.Add((Label $Caption))
    $t=New-Object Windows.Forms.TextBox;$t.Dock='Top';$t.Margin=[Windows.Forms.Padding]::new(4,1,4,7);$t.RightToLeft='No';$t.Text=$Value;$t.AccessibleName=$Caption
    if($Password){$t.UseSystemPasswordChar=$true;$t.MaxLength=72}
    [void]$Page.Controls.Add($t);$t
}
# Keep path and browse action together instead of using two full-width rows.
function AddPathField([object]$Page,[string]$Caption,[string]$ButtonText,[string]$Value=''){
    [void]$Page.Controls.Add((Label $Caption))
    $row=New-Object Windows.Forms.TableLayoutPanel;$row.Dock='Top';$row.AutoSize=$true;$row.AutoSizeMode='GrowAndShrink';$row.ColumnCount=2;$row.RowCount=1
    [void]$row.ColumnStyles.Add([Windows.Forms.ColumnStyle]::new('Percent',100))
    [void]$row.ColumnStyles.Add([Windows.Forms.ColumnStyle]::new('AutoSize'))
    $t=New-Object Windows.Forms.TextBox;$t.Dock='Fill';$t.Anchor='Left,Right';$t.Margin=[Windows.Forms.Padding]::new(4,8,4,8);$t.MinimumSize=[Drawing.Size]::new(70,0);$t.RightToLeft='No';$t.Text=$Value;$t.AccessibleName=$Caption
    $b=Button $ButtonText $false;$b.Dock='Fill';$b.MinimumSize=[Drawing.Size]::new(90,44)
    $row.Controls.Add($t,0,0);$row.Controls.Add($b,1,0);[void]$Page.Controls.Add($row)
    [pscustomobject]@{Field=$t;Button=$b;Panel=$row}
}
function AddPicker([object]$Page,[string]$Caption,[bool]$Folder,[string]$Value=''){
    $t=AddField $Page $Caption $Value
    $b=Button 'اختيار…' $false;$b.Dock='Top';[void]$Page.Controls.Add($b)
    $b.Add_Click({
        if($Folder){$dialog=New-Object Windows.Forms.FolderBrowserDialog;$dialog.ShowNewFolderButton=$false}
        else{$dialog=New-Object Windows.Forms.OpenFileDialog;$dialog.Filter='JSON (*.json)|*.json';$dialog.CheckFileExists=$true}
        try{if($dialog.ShowDialog($form) -eq 'OK'){$t.Text=if($Folder){$dialog.SelectedPath}else{$dialog.FileName}}}finally{$dialog.Dispose()}
    }.GetNewClosure())
    $t
}

# Separate workspace: inspection/repair and disposable-lab removal are distinct
# tabs, never mixed with fresh install parameters.
function ShowExistingDialog([switch]$Probe){
    $d=New-Object Windows.Forms.Form
    $d.Text='إدارة تركيب موجود';$d.RightToLeft='Yes';$d.RightToLeftLayout=$true;$d.StartPosition='CenterParent';$d.Font=$form.Font;$d.BackColor=$paper
    if($brandIcon){$d.Icon=$brandIcon}
    $d.Size=[Drawing.Size]::new([Math]::Min(760,$screen.Width-30),[Math]::Min(680,$screen.Height-35))
    $d.MinimumSize=[Drawing.Size]::new([Math]::Min(500,$screen.Width-20),[Math]::Min(420,$screen.Height-20))
    $m=@{info=$null;plan=$null;busy=$false;worker=$null;async=$null;mode='';removed=$false}
    $outerExisting=New-Object Windows.Forms.TableLayoutPanel;$outerExisting.Dock='Fill';$outerExisting.ColumnCount=1;$outerExisting.RowCount=2;$outerExisting.Padding=[Windows.Forms.Padding]::new(10)
    [void]$outerExisting.ColumnStyles.Add([Windows.Forms.ColumnStyle]::new('Percent',100));[void]$outerExisting.RowStyles.Add([Windows.Forms.RowStyle]::new('Percent',100));[void]$outerExisting.RowStyles.Add([Windows.Forms.RowStyle]::new('AutoSize'));$d.Controls.Add($outerExisting)
    $tabs=New-Object Windows.Forms.TabControl;$tabs.Dock='Fill';$tabs.RightToLeft='Yes';$tabs.RightToLeftLayout=$true
    $overview=New-Object Windows.Forms.TabPage;$overview.Text='الفحص والصيانة';$overview.AutoScroll=$true
    $removal=New-Object Windows.Forms.TabPage;$removal.Text='إزالة نسخة مختبر';$removal.AutoScroll=$true
    [void]$tabs.TabPages.Add($overview);[void]$tabs.TabPages.Add($removal);$outerExisting.Controls.Add($tabs,0,0)
    $infoPage=NewPage;$overview.Controls.Add($infoPage)
    [void]$infoPage.Controls.Add((Label 'التركيب الموجود' 16 $green))
    [void]$infoPage.Controls.Add((Label 'حدد مجلد POS الذي تريد فحصه. لا يحدث تثبيت أو تغيير للبيانات أو الخدمات أثناء الفحص.' 10 $muted))
    $pathRow=AddPathField $infoPage 'مسار التركيب المحلي' 'اختيار المجلد…';$existingRoot=$pathRow.Field;$chooseRoot=$pathRow.Button
    $inspect=Button 'فحص التركيب' $true;$inspect.Dock='Top';[void]$infoPage.Controls.Add($inspect)
    $infoLabel=Label 'لم يتم اختيار تركيب.' 11 $dark;[void]$infoPage.Controls.Add($infoLabel)
    $existingCenter=Button 'فتح مركز الصيانة الموثوق' $false;$existingCenter.Dock='Top';[void]$infoPage.Controls.Add($existingCenter)
    $removePage=NewPage;$removal.Controls.Add($removePage)
    [void]$removePage.Controls.Add((Label 'إزالة نسخة تجريبية فقط' 16 $green))
    [void]$removePage.Controls.Add((Label 'تخص هذه العملية نسخة مختبر فقط. احفظ النسخة المشفرة ومفتاحها خارج مجلد التركيب. يمكن استخدام قرص واحد؛ يوصى بقرص آخر للحماية من تلف القرص.' 10 $muted))
    $preview=Button 'معاينة الإزالة دون حذف' $false;$preview.Dock='Top';[void]$removePage.Controls.Add($preview)
    $planLabel=Label 'ابدأ بالفحص في التبويب الأول.' 11 $dark;[void]$removePage.Controls.Add($planLabel)
    $saveRecovery=Button 'تجهيز نسخة الاسترداد ومفتاحها تلقائيًا' $true;$saveRecovery.Dock='Top';[void]$removePage.Controls.Add($saveRecovery)
    $pathRow=AddPathField $removePage 'مسار النسخة المشفرة خارج مجلد التركيب' 'اختيار النسخة…';$backupFile=$pathRow.Field;$pickBackup=$pathRow.Button
    $pathRow=AddPathField $removePage 'مفتاح الاسترداد في مجلد مستقل' 'اختيار المفتاح…';$keyFile=$pathRow.Field;$pickKey=$pathRow.Button
    $typed=AddField $removePage 'اكتب اسم نسخة المختبر حرفيًا لتأكيدها'
    $discard=New-Object Windows.Forms.CheckBox;$discard.Text='أؤكد أنها بيانات تجريبية قابلة للحذف، بما فيها ما بعد آخر نسخة احتياطية.';$discard.AutoSize=$true;$discard.Dock='Top';$discard.Padding=[Windows.Forms.Padding]::new(6);[void]$removePage.Controls.Add($discard)
    $remove=Button 'إزالة المختبر نهائيًا' $false;$remove.Dock='Top';[void]$removePage.Controls.Add($remove)
    $statusExisting=Label 'الفحص للقراءة فقط.' 10 $muted;$outerExisting.Controls.Add($statusExisting,0,1)
    function ResizeExisting{
        foreach($pair in @(@($infoPage,$overview),@($removePage,$removal))){
            $width=[Math]::Max(230,$pair[1].ClientSize.Width-28);$pair[0].MaximumSize=[Drawing.Size]::new($width,0)
            foreach($control in $pair[0].Controls){if($control -is [Windows.Forms.Label] -or $control -is [Windows.Forms.CheckBox]){$control.MaximumSize=[Drawing.Size]::new([Math]::Max(200,$width-30),0)}}
        }
        $statusExisting.MaximumSize=[Drawing.Size]::new([Math]::Max(220,$d.ClientSize.Width-30),0)
    }
    function RefreshExisting{
        $idle=-not $m.busy -and -not $m.removed
        $existingRoot.Enabled=$idle;$chooseRoot.Enabled=$idle;$inspect.Enabled=$idle -and $existingRoot.Text.Trim().Length -gt 0
        $existingCenter.Enabled=$idle -and $null -ne $m.info -and $m.info.center_available
        $preview.Enabled=$idle -and $null -ne $m.info -and $m.info.lab_preview
        $hasPlan=$idle -and $null -ne $m.plan
        foreach($c in @($saveRecovery,$backupFile,$keyFile,$pickBackup,$pickKey,$typed,$discard)){$c.Enabled=$hasPlan}
        $remove.Enabled=$hasPlan -and $discard.Checked -and $typed.Text -ceq $m.plan.prefix -and $backupFile.Text.Trim().Length -gt 0 -and $keyFile.Text.Trim().Length -gt 0
        foreach($b in @($chooseRoot,$inspect,$existingCenter,$preview,$saveRecovery,$pickBackup,$pickKey,$remove)){
            if(-not $b.Enabled){$b.BackColor=[Drawing.Color]::FromArgb(231,237,234);$b.ForeColor=$muted}
            elseif($b -eq $remove){$b.BackColor=[Drawing.Color]::FromArgb(153,34,34);$b.ForeColor=$white}
            elseif($b.Tag -eq $true){$b.BackColor=$green;$b.ForeColor=$white}
            else{$b.BackColor=$white;$b.ForeColor=$dark}
        }
        $d.UseWaitCursor=$m.busy
    }
    function StartExisting([string]$Mode,[hashtable]$Params,[string]$Message){
        if($m.busy -or $m.removed -or $Probe){return}
        $m.busy=$true;$m.mode=$Mode;$statusExisting.Text=$Message;RefreshExisting
        $m.worker=[PowerShell]::Create()
        [void]$m.worker.AddScript({
            param($ModulePath,$Mode,$Params)
            $ErrorActionPreference='Stop';$WarningPreference='SilentlyContinue'
            Import-Module $ModulePath -Force
            switch($Mode){
                'inspect'{Get-PosWizardExistingInspection @Params}
                'center'{Start-PosWizardExistingCenter @Params}
                'preview'{Get-PosWizardLabRemovalPreview @Params}
                'recovery_copy'{Save-PosWizardLabRecoveryCopy @Params}
                'remove'{Invoke-PosWizardLabRemoval @Params}
                default{throw 'existing_invalid'}
            }
        }.ToString()).AddArgument((Join-Path $PSScriptRoot 'PosInstallerWizard.psm1')).AddArgument($Mode).AddArgument($Params)
        try{$m.async=$m.worker.BeginInvoke()}catch{$m.worker.Dispose();$m.worker=$null;$m.busy=$false;$statusExisting.Text='تعذر بدء العملية.';RefreshExisting}
    }
    function ResetExistingPlan{
        $m.plan=$null;$typed.Clear();$backupFile.Clear();$keyFile.Clear();$discard.Checked=$false;$planLabel.Text='لم تُنفذ معاينة إزالة معتمدة.'
    }
    $existingRoot.Add_TextChanged({$m.info=$null;ResetExistingPlan;$infoLabel.Text='يتطلب المسار الجديد فحصًا مستقلًا.';RefreshExisting})
    $chooseRoot.Add_Click({
        $pick=New-Object Windows.Forms.FolderBrowserDialog;$pick.ShowNewFolderButton=$false
        try{if($pick.ShowDialog($d) -eq 'OK'){$existingRoot.Text=$pick.SelectedPath}}finally{$pick.Dispose()}
    })
    $inspect.Add_Click({$m.info=$null;ResetExistingPlan;StartExisting 'inspect' @{Root=$existingRoot.Text.Trim()} 'جارٍ فحص هوية التركيب وخدماته دون تغيير…'})
    $existingCenter.Add_Click({
        if(-not $existingCenter.Enabled){return}
        StartExisting 'center' @{Root=$m.info.root;ExpectedRelease=$m.info.release;ExpectedSequence=$m.info.sequence} 'جارٍ التحقق ثم فتح مركز الصيانة المثبت…'
    })
    $preview.Add_Click({
        if(-not $preview.Enabled){return}
        ResetExistingPlan;StartExisting 'preview' @{Bundle=$PSScriptRoot;Root=$m.info.root} 'جارٍ إعداد خطة قراءة فقط دون حذف أي ملف…'
    })
    $saveRecovery.Add_Click({
        if(-not $saveRecovery.Enabled){return}
        $pick=New-Object Windows.Forms.FolderBrowserDialog;$pick.ShowNewFolderButton=$true;$pick.Description='اختر مجلدًا محليًا خارج تركيب المختبر. يمكن استخدام القرص نفسه.'
        try{if($pick.ShowDialog($d) -eq 'OK'){
            StartExisting 'recovery_copy' @{Bundle=$PSScriptRoot;Root=$m.plan.root;ExpectedRelease=$m.plan.release;ExpectedSequence=$m.plan.sequence;Destination=$pick.SelectedPath} 'جارٍ حفظ آخر نسخة موثقة ومفتاحها في مجلدين محميين والتحقق من التطابق…'
        }}finally{$pick.Dispose()}
    })
    $pickBackup.Add_Click({
        $pick=New-Object Windows.Forms.OpenFileDialog;$pick.CheckFileExists=$true;$pick.Filter='Encrypted backup (*.*)|*.*'
        try{if($pick.ShowDialog($d) -eq 'OK'){$backupFile.Text=$pick.FileName}}finally{$pick.Dispose()}
    })
    $pickKey.Add_Click({
        $pick=New-Object Windows.Forms.OpenFileDialog;$pick.CheckFileExists=$true;$pick.Filter='Recovery key (*.*)|*.*'
        try{if($pick.ShowDialog($d) -eq 'OK'){$keyFile.Text=$pick.FileName}}finally{$pick.Dispose()}
    })
    foreach($c in @($backupFile,$keyFile,$typed)){$c.Add_TextChanged({RefreshExisting})}
    $discard.Add_CheckedChanged({RefreshExisting})
    $remove.Add_Click({
        if(-not $remove.Enabled){return}
        $warning='ستُحذف بيانات نسخة المختبر '+$m.plan.prefix+' وخدماتها ومجلدها فقط بعد مطابقة النسخة الاحتياطية ومفتاحها. هذه العملية غير قابلة للتراجع من الواجهة. إذا كانت نسخة الاسترداد ومفتاحها على القرص نفسه فهما لا يحميان من تلف القرص. هل تعتمد حذف بيانات التجربة؟'
        if([Windows.Forms.MessageBox]::Show($d,$warning,'تأكيد إزالة المختبر','YesNo','Warning','Button2','RightAlign,RtlReading') -ne 'Yes'){return}
        StartExisting 'remove' @{Bundle=$PSScriptRoot;Root=$m.plan.root;ExpectedRelease=$m.plan.release;ExpectedSequence=$m.plan.sequence;TypedPrefix=$typed.Text;BackupFile=$backupFile.Text.Trim();KeyFile=$keyFile.Text.Trim();ConfirmDiscardTrialData=$true} 'جارٍ التحقق من النسخ الخارجية ثم إزالة المختبر؛ لا تغلق النافذة.'
    })
    $timerExisting=New-Object Windows.Forms.Timer;$timerExisting.Interval=250
    $timerExisting.Add_Tick({
        if(-not $m.async -or -not $m.async.IsCompleted){return}
        $mode=$m.mode
        try{
            $out=@($m.worker.EndInvoke($m.async));if($m.worker.HadErrors){throw $m.worker.Streams.Error[0]}
            if($out.Count -ne 1){throw 'existing_invalid'};$r=$out[0]
            switch($mode){
                'inspect'{
                    if($r.state -cne 'inspected' -or $r.changes_made -ne $false){throw 'existing_invalid'}
                    $m.info=$r;$lines=@(('النسخة: '+$r.prefix),('الإصدار: '+($r.release -replace '-[a-f0-9]{40}$','')),('المنفذ: '+$r.http))
                    # Keep the technical labels separate from Arabic state text.
                    foreach($svc in $r.services){$st=switch($svc.state){'Running'{'تعمل'} 'Stopped'{'متوقفة'} 'Missing'{'غير موجودة'} default{'تحتاج مراجعة'}};$lines+=($svc.name+': '+$st)}
                    $lines+=if($r.pending){'صيانة غير مكتملة؛ استخدم مركز الصيانة أو الدعم.'}else{'لا توجد علامة صيانة معلقة معروفة.'}
                    $infoLabel.Text=$lines -join [Environment]::NewLine
                    $planLabel.Text=if($r.lab_preview){'يمكن معاينة إزالة هذه النسخة المختبرية، دون حذف.'}else{'هذه النسخة غير مؤهلة للإزالة من هذا المعالج.'}
                    $statusExisting.Text='تم الفحص دون تغيير الخدمات أو البيانات.'
                }
                'center'{if($r.state -cne 'center_started'){throw 'existing_invalid'};$statusExisting.Text='تم طلب فتح مركز الصيانة الموثوق.'}
                'preview'{
                    if($r.state -cne 'lab_plan' -or $r.changes_made -ne $false){throw 'lab_removal_denied'};$m.plan=$r
                    $planLabel.Text=@(('النسخة المحددة: '+$r.prefix),('الخدمات: '+($r.services -join ' / ')),('المساحة المقدرة: '+[Math]::Round($r.estimated_bytes/1MB,1)+' MB'),'ستبقى Visual C++ والخدمات الأخرى.') -join [Environment]::NewLine
                    $statusExisting.Text='المعاينة جاهزة. لم يتم حذف أي ملف.'
                }
                'recovery_copy'{
                    if($r.state -cne 'lab_recovery_copy_verified' -or $r.external_backup_verified -ne $true -or $r.changes_made -ne $false){throw 'backup_copy_failed'}
                    $backupFile.Text=$r.backup_file;$keyFile.Text=$r.key_file
                    $statusExisting.Text='حُفظت النسخة المشفرة ومفتاحها في مجلدين منفصلين محميين. لم يُحذف شيء.'
                }
                'remove'{
                    if($r.state -cne 'lab_removed' -or $r.external_backup_verified -ne $true){throw 'lab_removal_unconfirmed'}
                    $m.removed=$true;$m.info=$null;ResetExistingPlan
                    $planLabel.Text='تمت إزالة نسخة المختبر المؤهلة، وبقيت النسخة والمفتاح خارج مجلد التركيب.'
                    $statusExisting.Text='اكتملت الإزالة المؤكدة لهذه النسخة فقط.'
                }
            }
        }catch{
            $statusExisting.Text=Get-PosWizardError $_.Exception.Message
            if($mode -in @('preview','remove','inspect')){$m.info=$null;ResetExistingPlan}
        }finally{$m.worker.Dispose();$m.worker=$null;$m.async=$null;$m.busy=$false;RefreshExisting;ResizeExisting}
    })
    $d.Add_FormClosing({param($sender,$e) if($m.busy){$e.Cancel=$true;$statusExisting.Text='انتظر اكتمال العملية الجارية.'}})
    $d.Add_Shown({ResizeExisting});$d.Add_Resize({ResizeExisting});$tabs.Add_SelectedIndexChanged({ResizeExisting})
    try{
        RefreshExisting
        if($Probe){
            $d.Show();[Windows.Forms.Application]::DoEvents();ResizeExisting
            if($tabs.TabPages.Count -ne 2 -or $remove.Enabled -or $existingCenter.Enabled -or $preview.Enabled -or $saveRecovery.Enabled -or $m.busy){throw 'existing_dialog_safety'}
            foreach($i in 0..1){$tabs.SelectedIndex=$i;ResizeExisting;$d.PerformLayout();[Windows.Forms.Application]::DoEvents()}
            if($overview.HorizontalScroll.Visible -or $removal.HorizontalScroll.Visible){throw 'existing_dialog_layout'}
            if($saveRecovery.BackColor.ToArgb() -eq $green.ToArgb() -or $remove.BackColor.ToArgb() -eq $green.ToArgb()){throw 'existing_disabled_action_style'}
            if($existingRoot.Parent -ne $chooseRoot.Parent -or $backupFile.Parent -ne $pickBackup.Parent -or $keyFile.Parent -ne $pickKey.Parent){throw 'existing_path_row_layout'}
            return
        }
        $timerExisting.Start();[void]$d.ShowDialog($form)
    }finally{$timerExisting.Stop();$timerExisting.Dispose();$d.Dispose()}
}
$p1=NewPage;$pages+=,$p1
[void]$p1.Controls.Add((Label 'التحقق من مصدر الحزمة' 15 $green))
[void]$p1.Controls.Add((Label 'إذا كان النظام مثبتًا، افتح الإدارة والفحص بدل إنشاء تركيب جديد.' 10 $muted))
$existing=Button 'إدارة تركيب موجود' $false;$existing.Dock='Top';[void]$p1.Controls.Add($existing)
[void]$p1.Controls.Add((Label 'تثبيت جديد' 15 $green))
$existing.Add_Click({if(-not $u.busy -and -not $LayoutProbe){ShowExistingDialog}})
if($preparedMode){
    [void]$p1.Controls.Add((Label 'تم التحقق من الحزمة وبياناتها' 16 $green))
    [void]$p1.Controls.Add((Label ('الإصدار: '+($preparedTrust.release -replace '-[a-f0-9]{40}$','')) 12 $dark))
    [void]$p1.Controls.Add((Label ('مركز الصيانة: '+$preparedTrust.manager_version) 12 $dark))
    [void]$p1.Controls.Add((Label 'تم تجهيز مكونات التشغيل والثقة ومدير الصيانة من ملف التوزيع المراجع. سيُعاد فحصها قبل بدء التثبيت. لا تحتاج إلى إدخال بصمات أو مفاتيح.' 11 $muted))
}else{
    [void]$p1.Controls.Add((Label 'أدخل البصمات التي وصلتك عبر قناة التوزيع الموثوقة. لا تعتمد البصمات من ملف الحزمة نفسها.' 10 $muted))
    $runtime=AddField $p1 'بصمة SHA-256 لبيان مكونات التشغيل'
    $publisher=AddField $p1 'بصمة SHA-256 لمفتاح الناشر العام'
    $rootPin=AddField $p1 'بصمة SHA-256 لجذر التحديثات الموثوق'
    $rootFile=AddPicker $p1 'ملف جذر التحديث الموقّع (root.json)' $false
    $manager=AddPicker $p1 'مجلد حزمة مركز الصيانة الموقّعة' $true
}
$p2=NewPage;$pages+=,$p2
[void]$p2.Controls.Add((Label 'مكان التثبيت والإعدادات' 15 $green))
[void]$p2.Controls.Add((Label 'الإعدادات المقترحة تكفي عادة. يعمل النظام محليًا دون الإنترنت، ولا يغير خدمات Apache أو MariaDB أو Herd أو Wamp الموجودة.' 10 $muted))
$systemDrive=[IO.Path]::GetPathRoot($env:SystemRoot)
$defaults=@{root=$(if($lab){Join-Path $systemDrive 'POSFieldLocal'}else{Join-Path $systemDrive 'ProgramData\POS'});prefix=$(if($lab){'POSFieldLocal'}else{'POS'});http=$(if($lab){'18092'}else{'8091'});database=$(if($lab){'13308'}else{'3307'})}
$destHeading=Label 'الإعدادات المقترحة' 13 $green;[void]$p2.Controls.Add($destHeading)
$destSummary=Label '' 11 $dark;[void]$p2.Controls.Add($destSummary)
$advancedButton=Button 'تخصيص الإعدادات…' $false;$advancedButton.Dock='Top';[void]$p2.Controls.Add($advancedButton)
$advancedPage=NewPage;$advancedPage.Padding=[Windows.Forms.Padding]::new(6);$advancedPage.Visible=$false
[void]$p2.Controls.Add($advancedPage)
$root=AddField $advancedPage 'المجلد الجديد (يجب ألا يكون موجودًا)' $defaults.root
$prefix=AddField $advancedPage 'اسم الخدمات والاختصار (بالإنجليزية)' $defaults.prefix
$http=AddField $advancedPage 'منفذ واجهة النظام' $defaults.http
$db=AddField $advancedPage 'منفذ قاعدة البيانات' $defaults.database
$http.MaxLength=5;$db.MaxLength=5;$prefix.MaxLength=25;$root.MaxLength=90
$reset=Button 'استعادة الإعدادات المقترحة' $false;$reset.Dock='Top';[void]$advancedPage.Controls.Add($reset)
[void]$p2.Controls.Add((Label 'يلزم قرص محلي ثابت ومساحة حرة 10 غيغابايت على الأقل. سنفحص تعارض المجلد والخدمات والمنافذ قبل الانتقال. تفعيل الجوال والشبكة المحلية لاحقًا من مركز الصيانة.' 10 $muted))
function UpdateDestinationSummary{
    $changed=$root.Text -cne $defaults.root -or $prefix.Text -cne $defaults.prefix -or $http.Text -cne $defaults.http -or $db.Text -cne $defaults.database
    $destHeading.Text=if($changed){'الإعدادات المخصصة'}else{'الإعدادات المقترحة'}
    $destSummary.Text=@(("المجلد: "+$root.Text.Trim()),("اسم النسخة: "+$prefix.Text.Trim()),("منفذ البيع: "+$http.Text.Trim()+" | قاعدة البيانات: "+$db.Text.Trim())) -join [Environment]::NewLine
}
function SetAdvanced([bool]$Expanded){
    $u.advanced=$Expanded;$advancedPage.Visible=$Expanded
    $advancedButton.Text=if($Expanded){'إخفاء الإعدادات المتقدمة'}else{'تخصيص الإعدادات…'}
    $advancedButton.AccessibleName=$advancedButton.Text
}
foreach($field in @($root,$prefix,$http,$db)){$field.Add_TextChanged({$u.dest=$null;UpdateDestinationSummary})}
$advancedButton.Add_Click({SetAdvanced (-not $u.advanced);ResizePage})
$reset.Add_Click({$root.Text=$defaults.root;$prefix.Text=$defaults.prefix;$http.Text=$defaults.http;$db.Text=$defaults.database;UpdateDestinationSummary;$banner.Text='تمت استعادة الإعدادات المقترحة. لم يتغير شيء على الجهاز.'})
UpdateDestinationSummary
$p3=NewPage;$pages+=,$p3
[void]$p3.Controls.Add((Label 'المراجعة النهائية' 15 $green))
$review=Label 'تظهر مراجعة المكان والإصدار هنا.' 11 $dark;[void]$p3.Controls.Add($review)
$pass=AddField $p3 'كلمة مرور المسؤول الجديدة (12 حرفًا على الأقل)' '' -Password
$again=AddField $p3 'تأكيد كلمة المرور' '' -Password
$passwordHint=Label 'أنشئ كلمة مرور خاصة بالنظام (ليست كلمة مرور Windows).' 10 $muted;[void]$p3.Controls.Add($passwordHint)
$agree=New-Object Windows.Forms.CheckBox;$agree.Text=if($lab){'أوافق على تثبيت نسخة تجريبية مستقلة، دون بيانات حقيقية.'}else{'أوافق على التثبيت الجديد المستقل بالخدمات والمنافذ الموضحة.'};$agree.AutoSize=$true;$agree.Dock='Top';$agree.Padding=[Windows.Forms.Padding]::new(6,8,6,8);[void]$p3.Controls.Add($agree)
$p4=NewPage;$pages+=,$p4
[void]$p4.Controls.Add((Label 'نتيجة التثبيت' 17 $green))
$phase=Label 'الاستعداد للتثبيت' 13 $green;[void]$p4.Controls.Add($phase)
$final=Label 'جارٍ التثبيت والتحقق…' 12 $dark;[void]$p4.Controls.Add($final)
$open=Button 'فتح نظام نقاط البيع' $true;$open.Dock='Top';$open.Visible=$false;[void]$p4.Controls.Add($open)
$center=Button 'فتح مركز الصيانة' $false;$center.Dock='Top';$center.Visible=$false;[void]$p4.Controls.Add($center)
function UpdatePasswordState{
    $valid=$pass.Text.Length -ge 12 -and [Text.Encoding]::UTF8.GetByteCount($pass.Text) -le 72 -and $pass.Text -notmatch '[\x00-\x1f\x7f]' -and $pass.Text.Trim().Length -gt 0
    $match=$valid -and $pass.Text -ceq $again.Text
    $passwordHint.Text=if(-not $pass.Text){'أنشئ كلمة مرور خاصة بالنظام (ليست كلمة مرور Windows).'}elseif(-not $valid){'يلزم 12 حرفًا على الأقل وبحد أقصى 72 بايت UTF-8، دون محارف تحكم.'}elseif(-not $match){'أعد كتابة كلمة المرور نفسها في حقل التأكيد.'}else{'كلمتا المرور متطابقتان. وافق على التثبيت للمتابعة.'}
    if($u.page -eq 2){$next.Enabled=-not $u.busy -and $match -and $agree.Checked}
}
foreach($field in @($pass,$again)){$field.Add_TextChanged({UpdatePasswordState})}
$agree.Add_CheckedChanged({UpdatePasswordState})
function SetWizardBusy([bool]$Busy){
    $u.busy=$Busy;$next.Enabled=-not $Busy;$back.Enabled=-not $Busy;$close.Enabled=-not $Busy
    foreach($page in @($p1,$p2,$p3)){$page.Enabled=-not $Busy}
    $form.UseWaitCursor=$Busy;$bar.Visible=$Busy;$bar.MarqueeAnimationSpeed=if($Busy){30}else{0}
    UpdatePasswordState
}
function ShowPage([int]$Index){
    $u.page=$Index;$hostPanel.Controls.Clear();$hostPanel.Controls.Add($pages[$Index]);$hostPanel.AutoScrollPosition=[Drawing.Point]::new(0,0)
    $counter.Text=@('١ من ٣ • التحقق من الحزمة','٢ من ٣ • مكان التثبيت','٣ من ٣ • المراجعة','النتيجة')[ $Index ]
    $back.Visible=$Index -in @(1,2);$next.Visible=$Index -lt 3;$next.Text=@('متابعة','فحص الإعدادات','تثبيت','التالي')[$Index];$next.AccessibleName=$next.Text
    $form.AcceptButton=if($Index -in @(0,1)){$next}else{$null}
    $next.Enabled=-not $u.busy;$back.Enabled=-not $u.busy;UpdatePasswordState
    $close.Enabled=-not $u.busy
    if($Index -eq 2 -and $u.dest -and $u.trust){$review.Text="الإصدار: $($u.trust.release -replace '-[a-f0-9]{40}$','')`r`nالمجلد: $($u.dest.root)`r`nاسم النسخة: $($u.dest.prefix)`r`nمنفذ البيع: $($u.dest.http) | قاعدة البيانات: $($u.dest.database)`r`nالمساحة الفارغة: $($u.dest.free_gib) غيغابايت`r`nسيتم تهيئة مدير الصيانة الموقّع بعد جاهزية النظام."}
}
function ResizePage{
    $width=[Math]::Max(250,$hostPanel.ClientSize.Width-30)
    foreach($p in $pages){$p.MaximumSize=[Drawing.Size]::new($width,0);foreach($c in $p.Controls){if($c -is [Windows.Forms.Label] -or $c -is [Windows.Forms.CheckBox]){$c.MaximumSize=[Drawing.Size]::new([Math]::Max(200,$width-30),0)}}}
    $advancedPage.MaximumSize=[Drawing.Size]::new([Math]::Max(210,$width-30),0)
    foreach($c in $advancedPage.Controls){if($c -is [Windows.Forms.Label]){$c.MaximumSize=[Drawing.Size]::new([Math]::Max(180,$width-50),0)}}
    foreach($c in @($title,$subtitle,$counter,$banner)){$c.MaximumSize=[Drawing.Size]::new([Math]::Max(250,$form.ClientSize.Width-45),0)}
}
$hostPanel.Add_Resize({ResizePage});$form.Add_Shown({ResizePage})
$back.Add_Click({if(-not $u.busy -and $u.page -gt 0 -and $u.page -lt 3){$pass.Clear();$again.Clear();$agree.Checked=$false;$u.dest=$null;if($u.page -eq 1){$u.trust=$null};$banner.Text='راجع الإعدادات ثم تابع الفحص قبل التثبيت.';ShowPage ($u.page-1)}})
$close.Add_Click({if(-not $u.busy){$form.Close()}})
$form.Add_FormClosing({param($sender,$e) if($u.busy){$e.Cancel=$true;$banner.Text=if($u.mode -ceq 'install'){'التهيئة جارية؛ انتظر اكتمالها حفاظًا على سلامة النظام.'}else{'الفحص مستمر دون تغيير الجهاز؛ انتظر اكتماله.'}}})
$open.Add_Click({if($u.complete -and $u.result.url -ceq "http://127.0.0.1:$($u.dest.http)/"){Start-Process $u.result.url}})
$center.Add_Click({
    if(-not $u.complete){return}
    $link=Join-Path ([Environment]::GetFolderPath([Environment+SpecialFolder]::CommonDesktopDirectory)) "$($u.dest.prefix) - إدارة وصيانة.lnk"
    $record=Join-Path $u.dest.root 'control\center-shortcut.json'
    try{$r=[Text.Encoding]::UTF8.GetString([IO.File]::ReadAllBytes($record))|ConvertFrom-Json;if($r.name -cne [IO.Path]::GetFileName($link) -or (Get-FileHash -LiteralPath $link -Algorithm SHA256).Hash -ine $r.sha256){throw 'shortcut_mismatch'};Start-Process -FilePath $link}catch{$banner.Text='تعذر التحقق من اختصار الصيانة؛ تواصل مع الدعم.'}
})
function FinishWorker{
    if($u.worker){$u.worker.Dispose();$u.worker=$null}
    $u.async=$null;$u.mode=''
    if($u.password){$u.password.Dispose();$u.password=$null}
    $u.params=$null;SetWizardBusy $false
}
function StartWizardPreflight([string]$Mode,[hashtable]$Params,[string]$Message){
    if($u.busy){return}
    $u.mode=$Mode;$banner.Text=$Message;SetWizardBusy $true
    try{
        $u.worker=[PowerShell]::Create()
        [void]$u.worker.AddScript({
            param($ModulePath,$Mode,$Params)
            $ErrorActionPreference='Stop';$WarningPreference='SilentlyContinue'
            Import-Module $ModulePath -Force
            switch($Mode){
                'trust'{Test-PosWizardTrust @Params}
                'destination'{Test-PosWizardDestination @Params}
                default{throw 'preflight_invalid'}
            }
        }.ToString()).AddArgument((Join-Path $PSScriptRoot 'PosInstallerWizard.psm1')).AddArgument($Mode).AddArgument($Params)
        $u.async=$u.worker.BeginInvoke()
    }catch{FinishWorker;$banner.Text='تعذر بدء الفحص. لم يتغير شيء على الجهاز.'}
}
function ShowInstallStage([string]$Stage){
    if($Stage -ceq $u.step){return}
    switch($Stage){
        'verify_prepared_payload'{$phase.Text='فحص الحمولة الموقعة';$final.Text='يُعاد التحقق من الملفات والثقة قبل أي تغيير على الجهاز.'}
        'install_engine'{$phase.Text='تهيئة النظام المحلي';$final.Text='يجري تجهيز مكونات التشغيل والخدمات وقاعدة البيانات ومركز الصيانة. انتظر النتيجة؛ لا توجد نسبة زمنية تقديرية.'}
        'verify_center'{$phase.Text='التحقق النهائي';$final.Text='يجري التحقق من تشغيل الخدمات وواجهة النظام ومركز الصيانة قبل اعتماد الجاهزية.'}
        default{return}
    }
    $u.step=$Stage
}
$timer=New-Object Windows.Forms.Timer;$timer.Interval=250
$timer.Add_Tick({
    if(-not $u.async){return}
    if(-not $u.async.IsCompleted){
        if($u.mode -ceq 'install'){
            $records=@($u.worker.Streams.Progress|Where-Object {$_.StatusDescription -cin @('verify_prepared_payload','install_engine','verify_center')})
            if($records.Count){ShowInstallStage ([string]$records[-1].StatusDescription)}
        }
        return
    }
    $mode=$u.mode;$target=-1
    try{
        $result=@($u.worker.EndInvoke($u.async))
        if($u.worker.HadErrors){throw $u.worker.Streams.Error[0]}
        if($result.Count -ne 1){throw 'preflight_invalid'}
        switch($mode){
            'trust'{$u.trust=$result[0];$banner.Text='تطابقت ملفات الثقة. سيُعاد الفحص قبل بدء التثبيت.';$target=1}
            'destination'{$u.dest=$result[0];$banner.Text='لم نجد تعارضًا الآن. سيُعاد الفحص قبل بدء التثبيت.';$target=2}
            'install'{
                if($result[0].state -cne 'ready_verified' -or $result[0].center -ne $true){throw 'center_not_ready'}
                $u.result=$result[0];$u.complete=$true
                $phase.Text='جاهز للاستخدام'
                $final.Text=@('تم تثبيت النظام والتحقق من تشغيله ومركز الصيانة.',[string]$u.result.url,('مدير الصيانة: '+$u.result.manager),('اسم النسخة: '+$u.dest.prefix),'يمكنك فتح النظام أو مركز الصيانة من هنا أو من سطح المكتب.') -join [Environment]::NewLine
                $banner.Text='اكتمل التثبيت والتحقق.';$open.Visible=$true;$center.Visible=$true
            }
            default{throw 'preflight_invalid'}
        }
    }catch{
        $errorCode=$_.Exception.Message
        if($mode -ceq 'install'){
            $u.failed=$true;$phase.Text='توقف التثبيت قبل تأكيد الجاهزية';$final.Text=Get-PosWizardError $errorCode
            if(Test-Path -LiteralPath $u.dest.root){$final.Text+=[Environment]::NewLine+'لا تُعِد التثبيت فوق المجلد الحالي. سجل الدعم الخاص: logs\installer\install.log'}
            $banner.Text='لم تُعتمد نتيجة التثبيت. لا تقم بحذف أي ملفات.'
        }else{
            $banner.Text=Get-PosWizardError $errorCode
            if($mode -ceq 'destination'){SetAdvanced $true;ResizePage}
        }
    }finally{FinishWorker}
    if($target -ge 0){ShowPage $target;ResizePage}
})
$next.Add_Click({
    if($u.busy -or $u.locked){return}
    try{
        switch($u.page){
            0{
                $u.trust=$null;$u.dest=$null
                if($preparedMode){
                    $u.pins=$preparedTrust;$rootPath=$u.pins.root_file;$mgrPath=$u.pins.manager_folder
                }else{
                    $u.pins=[pscustomobject]@{runtime_pin=$runtime.Text.Trim().ToLowerInvariant();publisher_pin=$publisher.Text.Trim().ToLowerInvariant();root_pin=$rootPin.Text.Trim().ToLowerInvariant()}
                    $rootPath=$rootFile.Text.Trim();$mgrPath=$manager.Text.Trim()
                }
                StartWizardPreflight 'trust' @{Bundle=$PSScriptRoot;RuntimePin=$u.pins.runtime_pin;PublisherPin=$u.pins.publisher_pin;RootFile=$rootPath;RootPin=$u.pins.root_pin;ManagerFolder=$mgrPath} 'جارٍ فحص ملفات الحزمة والثقة دون تغيير الجهاز…'
            }
            1{
                $u.dest=$null;$httpPort=0;$databasePort=0
                if(-not [int]::TryParse($http.Text.Trim(),[ref]$httpPort) -or -not [int]::TryParse($db.Text.Trim(),[ref]$databasePort)){SetAdvanced $true;ResizePage;throw 'port_invalid'}
                StartWizardPreflight 'destination' @{Root=$root.Text.Trim();Prefix=$prefix.Text.Trim();HttpPort=$httpPort;DatabasePort=$databasePort} 'جارٍ فحص المساحة والخدمات والمنافذ دون تغيير الجهاز…'
            }
            2{
                if(-not $agree.Checked -or -not $u.trust -or -not $u.dest){$banner.Text='أكمل الفحص ووافق على التثبيت الجديد أولًا.';return}
                $u.password=New-PosWizardSecurePassword $pass.Text $again.Text;$pass.Clear();$again.Clear()
                $u.params=@{ExpectedRuntimeManifestSha256=$u.pins.runtime_pin;ExpectedPublisherKeySha256=$u.pins.publisher_pin;InstallRoot=$u.dest.root;ServicePrefix=$u.dest.prefix;HttpPort=$u.dest.http;DatabasePort=$u.dest.database;AdminPassword=$u.password;TrustRootFile=$u.trust.root_file;ExpectedRootSha256=$u.pins.root_pin;TrustDomain=$u.trust.domain;ManagerPackageDirectory=$u.trust.manager_folder;ConfirmInitializeManager=$true;ConfirmFreshInstall=$true;ConfirmLabUse=$lab}
                $u.locked=$true;$u.mode='install';SetWizardBusy $true;ShowPage 3
                $banner.Text='جارٍ تنفيذ التثبيت الآمن. لا تغلق هذا البرنامج.'
                $u.worker=[PowerShell]::Create()
                [void]$u.worker.AddScript({
                    param($ModulePath,$Bundle,$InstallArgs,$PreparedArgs)
                    $ErrorActionPreference='Stop';$WarningPreference='SilentlyContinue'
                    if($PreparedArgs){
                        Import-Module (Join-Path $Bundle 'PosPreparedInstaller.psm1') -Force
                        Write-Progress -Activity 'POS' -Status 'verify_prepared_payload' -PercentComplete -1
                        $fresh=Get-PosPreparedInstallerTrust @PreparedArgs
                        if($fresh.runtime_pin -cne $InstallArgs.ExpectedRuntimeManifestSha256 -or $fresh.publisher_pin -cne $InstallArgs.ExpectedPublisherKeySha256 -or $fresh.root_pin -cne $InstallArgs.ExpectedRootSha256 -or $fresh.root_file -cne $InstallArgs.TrustRootFile -or $fresh.manager_folder -cne $InstallArgs.ManagerPackageDirectory -or $fresh.domain -cne $InstallArgs.TrustDomain){throw 'prepared_profile_invalid'}
                    }
                    Import-Module $ModulePath -Force
                    Invoke-PosWizardInstall $Bundle $InstallArgs
                }.ToString()).AddArgument((Join-Path $PSScriptRoot 'PosInstallerWizard.psm1')).AddArgument($PSScriptRoot).AddArgument($u.params).AddArgument($(if($preparedMode){@{Bundle=$PSScriptRoot;Inventory=$PreparedInventoryPath;InventorySha256=$ExpectedPreparedInventorySha256;ProfileSha256=$ExpectedPreparedProfileSha256;EnvelopePath=$EnvelopePath;EnvelopeSignerThumbprint=$ExpectedEnvelopeSignerThumbprint}}else{$null}))
                $u.async=$u.worker.BeginInvoke()
            }
        }
    }catch{
        $banner.Text=Get-PosWizardError $_.Exception.Message
        if($u.busy -and -not $u.async){$u.failed=$u.mode -ceq 'install';FinishWorker;$phase.Text='تعذر بدء التثبيت';$final.Text='لم تبدأ العملية أو لا توجد نتيجة معتمدة.'}elseif($u.password -and -not $u.busy){$u.password.Dispose();$u.password=$null}
    }
})
try{
    ShowPage 0
    if($LayoutProbe){
        # No field confirmation or engine invocation is reachable in probe mode.
        $u.locked=$true
        $form.Show();[Windows.Forms.Application]::DoEvents()
        foreach($size in @(@(520,460),@(820,700),@(1000,740))){
            $form.Size=[Drawing.Size]::new([Math]::Min($size[0],$screen.Width-20),[Math]::Min($size[1],$screen.Height-20))
            foreach($i in 0..3){
                ShowPage $i;ResizePage;$form.PerformLayout();[Windows.Forms.Application]::DoEvents()
                if($pages[$i].Controls.Count -lt 3 -or $hostPanel.ClientSize.Width -lt 220 -or $hostPanel.HorizontalScroll.Visible -or @($pages[$i].Controls|Where-Object{$_ -is [Windows.Forms.Label] -and $_.TextAlign -ne 'MiddleLeft'}).Count){throw 'wizard_layout'}
                if($next.MinimumSize.Height -lt 44 -or $close.MinimumSize.Height -lt 44){throw 'wizard_touch_target'}
                if($i -eq 1){
                    SetAdvanced $false;ResizePage;$form.PerformLayout();[Windows.Forms.Application]::DoEvents()
                    if($advancedPage.Visible -or $root.Visible){throw 'advanced_default_layout'}
                    SetAdvanced $true;ResizePage;$form.PerformLayout();[Windows.Forms.Application]::DoEvents()
                    if(-not $advancedPage.Visible -or -not $root.Visible -or $hostPanel.HorizontalScroll.Visible){throw 'advanced_expanded_layout'}
                    SetAdvanced $false
                }
            }
        }
        if(-not $pass.UseSystemPasswordChar -or -not $again.UseSystemPasswordChar -or $u.busy -or $u.complete){throw 'wizard_safety'}
        ShowPage 1;SetAdvanced $true;$http.Text='bad'
        if($destHeading.Text -cne 'الإعدادات المخصصة' -or -not $destSummary.Text.Contains('bad')){throw 'destination_summary'}
        $reset.PerformClick()
        if($destHeading.Text -cne 'الإعدادات المقترحة' -or $http.Text -cne $defaults.http){throw 'destination_reset'}
        SetAdvanced $false
        # Actual production runspace + normal timer: read-only destination refusal.
        # The probe locks navigation before these calls; no setup path is reachable.
        $timer.Start()
        try{
            StartWizardPreflight 'destination' @{Root=$env:SystemRoot;Prefix='POSProbe';HttpPort=19081;DatabasePort=19307} 'فحص مختبري فقط'
            if(-not $u.busy -or $next.Enabled -or $back.Enabled -or $close.Enabled -or $p2.Enabled){throw 'wizard_busy_controls'}
            $deadline=[DateTime]::UtcNow.AddSeconds(30)
            while($u.busy -and [DateTime]::UtcNow -lt $deadline){[Windows.Forms.Application]::DoEvents();Start-Sleep -Milliseconds 50}
            if($u.busy -or $u.page -ne 1 -or $null -ne $u.dest -or -not $u.advanced -or -not $next.Enabled -or -not $close.Enabled){throw 'preflight_refusal_state'}
            if($preparedMode){
                ShowPage 0;StartWizardPreflight 'trust' @{Bundle=$PSScriptRoot;RuntimePin=$preparedTrust.runtime_pin;PublisherPin=$preparedTrust.publisher_pin;RootFile=$preparedTrust.root_file;RootPin=$preparedTrust.root_pin;ManagerFolder=$preparedTrust.manager_folder} 'فحص مختبري فقط'
                $deadline=[DateTime]::UtcNow.AddSeconds(30)
                while($u.busy -and [DateTime]::UtcNow -lt $deadline){[Windows.Forms.Application]::DoEvents();Start-Sleep -Milliseconds 50}
                if($u.busy -or $u.page -ne 1 -or $null -eq $u.trust -or -not $next.Enabled){throw 'preflight_trust_state'}
            }
        }finally{$timer.Stop()}
        ShowPage 2
        if($next.Enabled){throw 'password_empty_gate'}
        $pass.Text='Synthetic-Password-Only';$again.Text='Other-Synthetic-Password';$agree.Checked=$true
        if($next.Enabled){throw 'password_mismatch_gate'}
        $again.Text=$pass.Text
        if(-not $next.Enabled){throw 'password_match_gate'}
        $agree.Checked=$false
        if($next.Enabled){throw 'password_confirmation_gate'}
        $pass.Clear();$again.Clear()
        ShowPage 3;ShowInstallStage 'verify_prepared_payload';ShowInstallStage 'install_engine';ShowInstallStage 'verify_center'
        if($phase.Text -cne 'التحقق النهائي' -or $open.Visible -or $center.Visible -or $u.complete){throw 'wizard_progress_safety'}
        'PASS installer UX: collapsed/expanded destination, summary/reset, real async read-only preflight and busy gate, password confirmation, truthful progress labels.'
        if($preparedMode -and @($p1.Controls|Where-Object {$_ -is [Windows.Forms.TextBox]}).Count -ne 0){throw 'prepared_manual_pins_visible'}
        if($preparedMode -and $env:POS_PREPARED_LAYOUT_EVIDENCE){
            $form.Size=[Drawing.Size]::new([Math]::Min(820,$screen.Width-20),[Math]::Min(700,$screen.Height-20))
            ShowPage 0;ResizePage;$form.PerformLayout();[Windows.Forms.Application]::DoEvents()
            $dir=$env:POS_PREPARED_LAYOUT_EVIDENCE
            if(-not(Test-Path -LiteralPath $dir)){[void](New-Item -ItemType Directory -Path $dir)}
            $bitmap=[Drawing.Bitmap]::new($form.Width,$form.Height)
            try{$form.DrawToBitmap($bitmap,[Drawing.Rectangle]::new(0,0,$form.Width,$form.Height));$bitmap.Save((Join-Path $dir 'prepared-wizard.png'),[Drawing.Imaging.ImageFormat]::Png)}finally{$bitmap.Dispose()}
        }
        ShowExistingDialog -Probe
        if($preparedMode){'PASS prepared trust layout: actual verified summary; no editable hash inputs or installation.'}
        'PASS graphical wizard: four views, separate two-tab existing-install workspace, masked passwords, no engine invocation.'
        return
    }
    $timer.Start();[void]$form.ShowDialog()
    if($u.failed){exit 22}
}finally{
    $timer.Stop();$timer.Dispose();$pass.Clear();$again.Clear()
    if($u.worker){$u.worker.Dispose()};if($u.password){$u.password.Dispose()};$form.Dispose();if($brandIcon){$brandIcon.Dispose()}
}
