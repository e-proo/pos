#Requires -Version 5.1
# Windows native graphical front-end. Trust pins must be obtained independently.
[CmdletBinding()]param([switch]$LayoutProbe)
Set-StrictMode -Version Latest
$ErrorActionPreference='Stop'
if($LayoutProbe -and $env:GITHUB_ACTIONS -cne 'true'){throw 'Layout probe is restricted to CI.'}
if($env:OS -ne 'Windows_NT' -or -not [Environment]::Is64BitOperatingSystem -or -not [Environment]::Is64BitProcess){throw '64-bit Windows PowerShell is required.'}
$principal=[Security.Principal.WindowsPrincipal]::new([Security.Principal.WindowsIdentity]::GetCurrent())
if(-not $LayoutProbe -and -not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)){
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
try{$delivery=if($LayoutProbe){[pscustomobject]@{lab_only=$true;release='3.4.5-native-lab-fixture'}}else{Get-PosWizardDelivery $PSScriptRoot}}
catch{[void][Windows.Forms.MessageBox]::Show('حزمة التثبيت ناقصة أو لا تطابق بيانات الإصدار. لا تستخدمها.','نظام نقاط البيع');return}
$lab=[bool]$delivery.lab_only
$u=@{page=0;busy=$false;worker=$null;async=$null;password=$null;trust=$null;dest=$null;params=$null;complete=$false;result=$null;locked=$false;step=''}
$form=New-Object Windows.Forms.Form
$form.Text='معالج تثبيت نظام نقاط البيع';$form.RightToLeft='Yes';$form.RightToLeftLayout=$true;$form.StartPosition='CenterScreen';$form.Font=[Drawing.Font]::new('Segoe UI',11);$form.AutoScaleMode='Dpi';$form.BackColor=$paper
$primary=[Windows.Forms.Screen]::PrimaryScreen;$screen=if($primary){$primary.WorkingArea}else{[Drawing.Rectangle]::new(0,0,1024,768)}
$form.Size=[Drawing.Size]::new([Math]::Min(860,$screen.Width-30),[Math]::Min(740,$screen.Height-36))
$form.MinimumSize=[Drawing.Size]::new([Math]::Min(530,$screen.Width-20),[Math]::Min(440,$screen.Height-20))
function Label([string]$Text,[int]$Size=11,[Drawing.Color]$Color=$dark){
    $l=New-Object Windows.Forms.Label;$l.Text=$Text;$l.AutoSize=$true;$l.Font=[Drawing.Font]::new('Segoe UI',$Size);$l.ForeColor=$Color;$l.Padding=[Windows.Forms.Padding]::new(3,5,3,5);$l.Dock='Top';$l.TextAlign='MiddleRight';$l
}
function Button([string]$Text,[bool]$Primary){
    $b=New-Object Windows.Forms.Button;$b.Text=$Text;$b.AutoSize=$true;$b.MinimumSize=[Drawing.Size]::new(110,44);$b.Padding=[Windows.Forms.Padding]::new(12,4,12,4);$b.Margin=[Windows.Forms.Padding]::new(5);$b.FlatStyle='Flat';$b.BackColor=if($Primary){$green}else{$white};$b.ForeColor=if($Primary){$white}else{$dark};$b
}
$outer=New-Object Windows.Forms.TableLayoutPanel;$outer.Dock='Fill';$outer.ColumnCount=1;$outer.RowCount=3;[void]$outer.ColumnStyles.Add([Windows.Forms.ColumnStyle]::new('Percent',100))
[void]$outer.RowStyles.Add([Windows.Forms.RowStyle]::new('AutoSize'));[void]$outer.RowStyles.Add([Windows.Forms.RowStyle]::new('Percent',100));[void]$outer.RowStyles.Add([Windows.Forms.RowStyle]::new('AutoSize'))
$outer.Padding=[Windows.Forms.Padding]::new(16);$form.Controls.Add($outer)
$header=New-Object Windows.Forms.FlowLayoutPanel;$header.Dock='Fill';$header.AutoSize=$true;$header.FlowDirection='TopDown';$header.WrapContents=$false
$title=Label 'تثبيت نظام نقاط البيع' 20 $green;[void]$header.Controls.Add($title)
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
    $t=New-Object Windows.Forms.TextBox;$t.Dock='Top';$t.Margin=[Windows.Forms.Padding]::new(4,1,4,7);$t.RightToLeft='No';$t.Text=$Value
    if($Password){$t.UseSystemPasswordChar=$true;$t.MaxLength=72}
    [void]$Page.Controls.Add($t);$t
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
$p1=NewPage;$pages+=,$p1
[void]$p1.Controls.Add((Label 'التحقق من مصدر الحزمة' 15 $green))
[void]$p1.Controls.Add((Label 'أدخل البصمات التي وصلتك عبر قناة التوزيع الموثوقة. لا تعتمد البصمات من ملف الحزمة نفسها.' 10 $muted))
$runtime=AddField $p1 'بصمة SHA-256 لبيان مكونات التشغيل'
$publisher=AddField $p1 'بصمة SHA-256 لمفتاح الناشر العام'
$rootPin=AddField $p1 'بصمة SHA-256 لجذر التحديثات الموثوق'
$rootFile=AddPicker $p1 'ملف جذر التحديث الموقّع (root.json)' $false
$manager=AddPicker $p1 'مجلد حزمة مركز الصيانة الموقّعة' $true
$p2=NewPage;$pages+=,$p2
[void]$p2.Controls.Add((Label 'إعداد مكان التثبيت' 15 $green))
[void]$p2.Controls.Add((Label 'يتم إنشاء خدمات مستقلة، ولا يوقف المثبت Apache أو MariaDB أو Herd أو Wamp الموجود مسبقًا.' 10 $muted))
$root=AddField $p2 'المجلد الجديد (يجب ألا يكون موجودًا)' $(if($lab){'C:\POSFieldLocal'}else{'C:\ProgramData\POS'})
$prefix=AddField $p2 'اسم الخدمات والاختصار (بالإنجليزية)' $(if($lab){'POSFieldLocal'}else{'POS'})
$http=AddField $p2 'منفذ واجهة النظام' $(if($lab){'18092'}else{'8091'})
$db=AddField $p2 'منفذ قاعدة البيانات' $(if($lab){'13308'}else{'3307'})
[void]$p2.Controls.Add((Label 'يتطلب قرصًا محليًا ثابتًا ومساحة 10 غيغابايت. يبدأ النظام محليًا فقط؛ إعداد الشبكة المحلية مستقل.' 10 $muted))
$p3=NewPage;$pages+=,$p3
[void]$p3.Controls.Add((Label 'المراجعة النهائية' 15 $green))
$review=Label 'تظهر مراجعة المكان والإصدار هنا.' 11 $dark;[void]$p3.Controls.Add($review)
$pass=AddField $p3 'كلمة مرور المسؤول الجديدة (12 حرفًا على الأقل)' '' -Password
$again=AddField $p3 'تأكيد كلمة المرور' '' -Password
$agree=New-Object Windows.Forms.CheckBox;$agree.Text=if($lab){'أوافق على تثبيت نسخة تجريبية مستقلة، دون بيانات حقيقية.'}else{'أوافق على التثبيت الجديد المستقل بالخدمات والمنافذ الموضحة.'};$agree.AutoSize=$true;$agree.Dock='Top';$agree.Padding=[Windows.Forms.Padding]::new(6,8,6,8);[void]$p3.Controls.Add($agree)
$p4=NewPage;$pages+=,$p4
[void]$p4.Controls.Add((Label 'نتيجة التثبيت' 17 $green))
$final=Label 'جارٍ التثبيت والتحقق…' 12 $dark;[void]$p4.Controls.Add($final)
$open=Button 'فتح نظام نقاط البيع' $true;$open.Dock='Top';$open.Visible=$false;[void]$p4.Controls.Add($open)
$center=Button 'فتح مركز الصيانة' $false;$center.Dock='Top';$center.Visible=$false;[void]$p4.Controls.Add($center)
function ShowPage([int]$Index){
    $u.page=$Index;$hostPanel.Controls.Clear();$hostPanel.Controls.Add($pages[$Index]);$hostPanel.AutoScrollPosition=[Drawing.Point]::new(0,0)
    $counter.Text=@('١ من ٣ • التحقق من الحزمة','٢ من ٣ • مكان التثبيت','٣ من ٣ • المراجعة','النتيجة')[ $Index ]
    $back.Visible=$Index -in @(1,2);$next.Visible=$Index -lt 3;$next.Text=if($Index -eq 2){'تثبيت'}else{'التالي'}
    $close.Enabled=-not $u.busy
    if($Index -eq 2 -and $u.dest -and $u.trust){$review.Text="الإصدار: $($u.trust.release -replace '-[a-f0-9]{40}$','')`r`nالمجلد: $($u.dest.root)`r`nالمنفذ: $($u.dest.http) | قاعدة البيانات: $($u.dest.database)`r`nالمساحة الفارغة: $($u.dest.free_gib) غيغابايت`r`nسيتم تهيئة مدير الصيانة الموقّع بعد جاهزية النظام."}
}
function ResizePage{
    $width=[Math]::Max(250,$hostPanel.ClientSize.Width-30)
    foreach($p in $pages){$p.MaximumSize=[Drawing.Size]::new($width,0);foreach($c in $p.Controls){if($c -is [Windows.Forms.Label] -or $c -is [Windows.Forms.CheckBox]){$c.MaximumSize=[Drawing.Size]::new([Math]::Max(200,$width-30),0)}}}
    foreach($c in @($title,$subtitle,$counter,$banner)){$c.MaximumSize=[Drawing.Size]::new([Math]::Max(250,$form.ClientSize.Width-45),0)}
}
$hostPanel.Add_Resize({ResizePage});$form.Add_Shown({ResizePage})
$back.Add_Click({if(-not $u.busy -and $u.page -gt 0 -and $u.page -lt 3){$pass.Clear();$again.Clear();$agree.Checked=$false;ShowPage ($u.page-1)}})
$close.Add_Click({if(-not $u.busy){$form.Close()}})
$form.Add_FormClosing({param($sender,$e) if($u.busy){$e.Cancel=$true;$banner.Text='التهيئة جارية؛ انتظر اكتمالها حفاظًا على سلامة النظام.'}})
$open.Add_Click({if($u.complete -and $u.result.url -ceq "http://127.0.0.1:$($u.dest.http)/"){Start-Process $u.result.url}})
$center.Add_Click({
    if(-not $u.complete){return}
    $link=Join-Path ([Environment]::GetFolderPath([Environment+SpecialFolder]::CommonDesktopDirectory)) "$($u.dest.prefix) - إدارة وصيانة.lnk"
    $record=Join-Path $u.dest.root 'control\center-shortcut.json'
    try{$r=[Text.Encoding]::UTF8.GetString([IO.File]::ReadAllBytes($record))|ConvertFrom-Json;if($r.name -cne [IO.Path]::GetFileName($link) -or (Get-FileHash -LiteralPath $link -Algorithm SHA256).Hash -ine $r.sha256){throw 'shortcut_mismatch'};Start-Process -FilePath $link}catch{$banner.Text='تعذر التحقق من اختصار الصيانة؛ تواصل مع الدعم.'}
})
$timer=New-Object Windows.Forms.Timer;$timer.Interval=250
$timer.Add_Tick({
    if(-not $u.async){return}
    if(-not $u.async.IsCompleted){
        $records=@($u.worker.Streams.Progress)
        if($records.Count){$stage=$records[-1].StatusDescription;if($stage -ceq 'verify_center'){$final.Text='تم التثبيت؛ جارٍ التحقق من الخدمات ومركز الصيانة…'}}
        return
    }
    $errorCode=$null
    try{
        $out=$u.worker.EndInvoke($u.async)
        if($u.worker.HadErrors){throw $u.worker.Streams.Error[0]}
        $result=@($out);if($result.Count -ne 1 -or $result[0].state -cne 'ready_verified' -or $result[0].center -ne $true){throw 'center_not_ready'}
        $u.result=$result[0];$u.complete=$true
        $final.Text="تم تثبيت النظام والتحقق من تشغيله ومركز الصيانة.`r`n$($u.result.url)`r`nمدير الصيانة: $($u.result.manager)"
        $banner.Text='يمكنك فتح النظام أو مركز الصيانة الآن.';$open.Visible=$true;$center.Visible=$true
    }catch{$errorCode=$_.Exception.Message;$final.Text=Get-PosWizardError $errorCode
        # A reboot or preflight refusal may be safe to repeat, but never
        # auto-retry. A partial root is preserved for maintainer recovery.
        if(Test-Path -LiteralPath $u.dest.root){$final.Text+="`r`nلا تُعِد التثبيت فوق المجلد الحالي. سجل الدعم الخاص: logs\installer\install.log"}
        $banner.Text='لم تُعتمد نتيجة التثبيت. لا تقم بحذف أي ملفات.'}
    finally{$u.worker.Dispose();$u.worker=$null;$u.async=$null;$u.busy=$false;if($u.password){$u.password.Dispose();$u.password=$null};$u.params=$null;$bar.MarqueeAnimationSpeed=0;$bar.Visible=$false;$close.Enabled=$true;$form.UseWaitCursor=$false}
})
$next.Add_Click({
    if($u.busy -or $u.locked){return}
    try{
        switch($u.page){
            0{$u.trust=Test-PosWizardTrust $PSScriptRoot $runtime.Text.Trim() $publisher.Text.Trim() $rootFile.Text.Trim() $rootPin.Text.Trim() $manager.Text.Trim();$banner.Text='تطابقت البصمات الأولية؛ التحقق الكامل من التوقيع داخل المثبت.';ShowPage 1}
            1{$u.dest=Test-PosWizardDestination $root.Text.Trim() $prefix.Text.Trim() ([int]$http.Text) ([int]$db.Text);$banner.Text='لم نجد تعارضًا؛ سيُعاد الفحص قبل بدء التثبيت.';ShowPage 2}
            2{
                if(-not $agree.Checked){$banner.Text='وافق على التثبيت الجديد أولًا.';return}
                $u.password=New-PosWizardSecurePassword $pass.Text $again.Text;$pass.Clear();$again.Clear()
                $u.params=@{ExpectedRuntimeManifestSha256=$runtime.Text.Trim().ToLowerInvariant();ExpectedPublisherKeySha256=$publisher.Text.Trim().ToLowerInvariant();InstallRoot=$u.dest.root;ServicePrefix=$u.dest.prefix;HttpPort=$u.dest.http;DatabasePort=$u.dest.database;AdminPassword=$u.password;TrustRootFile=$u.trust.root_file;ExpectedRootSha256=$rootPin.Text.Trim().ToLowerInvariant();TrustDomain=$u.trust.domain;ManagerPackageDirectory=$u.trust.manager_folder;ConfirmInitializeManager=$true;ConfirmFreshInstall=$true;ConfirmLabUse=$lab}
                $u.busy=$true;$u.locked=$true;$form.UseWaitCursor=$true;$bar.Visible=$true;$bar.MarqueeAnimationSpeed=30;ShowPage 3
                $banner.Text='جاري تنفيذ التثبيت الآمن. لا تغلق هذا البرنامج.'
                $u.worker=[PowerShell]::Create()
                [void]$u.worker.AddScript({
                    param($ModulePath,$Bundle,$InstallArgs)
                    $ErrorActionPreference='Stop';$WarningPreference='SilentlyContinue'
                    Import-Module $ModulePath -Force
                    Invoke-PosWizardInstall $Bundle $InstallArgs
                }.ToString()).AddArgument((Join-Path $PSScriptRoot 'PosInstallerWizard.psm1')).AddArgument($PSScriptRoot).AddArgument($u.params)
                $u.async=$u.worker.BeginInvoke()
            }
        }
    }catch{
        $banner.Text=Get-PosWizardError $_.Exception.Message
        if($u.busy -and -not $u.async){if($u.worker){$u.worker.Dispose();$u.worker=$null};if($u.password){$u.password.Dispose();$u.password=$null};$u.params=$null;$u.busy=$false;$form.UseWaitCursor=$false;$bar.Visible=$false;$close.Enabled=$true;$final.Text='تعذر بدء التثبيت؛ لا توجد نتيجة معتمدة.'}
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
                if($pages[$i].Controls.Count -lt 3 -or $hostPanel.ClientSize.Width -lt 220 -or $hostPanel.HorizontalScroll.Visible){throw 'wizard_layout'}
                if($next.MinimumSize.Height -lt 44 -or $close.MinimumSize.Height -lt 44){throw 'wizard_touch_target'}
            }
        }
        if(-not $pass.UseSystemPasswordChar -or -not $again.UseSystemPasswordChar -or $u.busy -or $u.complete){throw 'wizard_safety'}
        'PASS graphical wizard: four views, masked passwords, no engine invocation.'
        return
    }
    $timer.Start();[void]$form.ShowDialog()
}finally{
    $timer.Stop();$timer.Dispose();$pass.Clear();$again.Clear()
    if($u.password){$u.password.Dispose()};$form.Dispose()
}
