# تسليم فني مختصر: HTTPS محلي والجوال — epro POS

للنسخة المستقرة المعتمدة وللمحل الذي وافق مالكه صراحة على ربط أجهزة محددة. لا يتطلب خادمًا أو إنترنت، ولا يغير قاعدة البيانات. تجري تجربة المسار أولًا على تركيب معزول وبيانات وهمية. **لا تفتح منفذًا في الراوتر أو الإنترنت، ولا تعطل جدار Windows أو تحذيرات TLS.**

## قبل زيارة المحل (جهاز المالك المنفصل وغير المتصل)

جهّز CA مستقلاً لكل محل. هذه شهادة محلية لتصفح POS عبر TLS، **ليست** شهادة توقيع مثبت Windows. تثبيت جذر شهادة يمنحه قدرة إثبات هويات TLS؛ لا يثبت إلا بموافقة صاحب الجهاز بعد مطابقة بصمته، ولا يشارك المفتاح الخاص. احفظ مجلد CA المشفر ونسخته المحمية بعيدًا عن جهاز الكاشير وعن أي خدمة سحابية. لا تستخدم جذرًا موحدًا لعدة محلات.

استخدم حزمة الأدوات الفنية المراجعة خارج المثبت، مع PHP الموثوق المثبت لدى المالك (على Windows). أدخل مسارات PHP واسم المحل الفعلي:

```powershell
$store='shop01' # مثال؛ اختر معرف ASCII مستقل لهذا المحل
$php='C:\POSFieldBeta\runtime\php\php.exe' # مثال من جهاز المالك، غيّره حسب الجهاز
$ini='C:\POSFieldBeta\config\php\php.ini'
$kit='C:\POS-LAN-Tools' # مجلد الأدوات الفنية المراجع، على NTFS
$helper=Join-Path $kit 'tools\deployment\windows\operator\Invoke-PosOfflineShopCa.ps1'
& $helper -Create -PhpExe $php -PhpIni $ini -StoreId $store -ConfirmOfflineCAHost -ConfirmCustomerApproval
```

أدخل العبارة السرية في المطالبة المحمية (16 بايت على الأقل). احتفظ ببصمة SHA-256 العامة من JSON على قناة مستقلة. لا تعِد إنشاء CA لنفس المحل ولا تنقل `ca-key.pem`. موقع الخزنة الافتراضي: `%LOCALAPPDATA%\POS-Offline-Shop-CA\<store>` على جهاز المالك فقط.

## 1. على الكاشير: تجهيز طلب شهادة فقط

أغلق الورديات ونسّق نافذة توقف عن البيع مع العميل. أنشئ نسخة احتياطية موثقة من مركز الصيانة. تحقق من أن الاتصال الحالي هو شبكة المحل الخاصة المعزولة عن الضيوف؛ ثبت حجز DHCP للعنوان على الراوتر بموافقة العميل. اعرض العنوان الحقيقي وقناع الشبكة، ولا تخمّن أي قيمة:

```powershell
Get-NetIPAddress -AddressFamily IPv4 | Where-Object AddressState -eq Preferred | Select-Object IPAddress,PrefixLength,InterfaceAlias,InterfaceIndex
Get-NetConnectionProfile | Select-Object Name,NetworkCategory,InterfaceIndex
```

في PowerShell **كمسؤول** أدخل القيم الفعلية للتركيب والشبكة (الأرقام التالية مجرد أمثلة). استخدم المنفذ HTTPS الخالي الذي اعتمدته؛ المحرك يرفض المنفذ المشغول والعنوان غير الخاص أو الملف العام لجدار Windows:

```powershell
$root='C:\ProgramData\POS' # استبدله بمسار التركيب الفعلي
$store='shop01'
$ip='192.168.1.50' # استبدله بعنوان الكاشير المثبت فعلا، ليس الهاتف
$port=8443
$launcher=Join-Path $root 'bootstrap\windows\Invoke-PosMaintenance.ps1'
$status=(& $launcher -InstallRoot $root -Action CenterStatus | Out-String) | ConvertFrom-Json
if($status.domain -ne 'stable' -or !$status.http_ready -or $status.pending -or $status.runtime_pending -or $null -eq $status.open_shifts -or $status.open_shifts -ne 0 -or !$status.last_backup_utc -or ([DateTimeOffset]::UtcNow-[DateTimeOffset]::Parse($status.last_backup_utc)).TotalHours -gt 24){throw 'توقف: نسخة غير معتمدة أو حالة/وردية/نسخ غير جاهزة'}
$mJson=& (Join-Path $root 'runtime\php\php.exe') -c (Join-Path $root 'config\php\php.ini') (Join-Path $root 'bootstrap\pos-manager.php') current $root
if($LASTEXITCODE -ne 0){throw 'تعذر تحقق المدير'}
$m=($mJson | Out-String)|ConvertFrom-Json
if(!$m.active -or $m.domain -ne 'stable'){throw 'المدير غير معتمد'}
$mw=Join-Path $m.path 'windows'
& (Join-Path $mw 'Prepare-PosLanCertificate.ps1') -InstallRoot $root -StoreId $store -Ip $ip
$csr=Join-Path $root 'config\tls\active\server.csr'
Get-FileHash -LiteralPath $csr -Algorithm SHA256
```

انقل **server.csr فقط** إلى جهاز مالك CA، ودوّن بصمته وقيم `store` و`ip` المعتمدة. يبقى `server-key.pem` داخل الكاشير المحمي. لا توجد خدمة LAN مفعلة بعد. يمنع استخدام القيم المثال، أو تخطي شرط Stable على جهاز العميل؛ اختبار Beta يقتصر على جهاز المالك المعزول.

## 2. على جهاز المالك المنفصل: توقيع الطلب

استخدم نفس معرف المحل وقيم العنوان والبصمتين المستقلتين (أدخل المسارات والقيم الحقيقية؛ المخرجات مجلد جديد خارج الخزنة):

```powershell
$ip='192.168.1.50' # استبدله بعنوان الطلب الفعلي
$csrSha='أدخل-بصمة-CSR-المسجلة-مستقلا'
$caSha='أدخل-بصمة-CA-المسجلة-مستقلا'
& $helper -Sign -PhpExe $php -PhpIni $ini -StoreId $store -Ip $ip -Csr 'D:\Transfer\server.csr' -ExpectedCsrSha256 $csrSha -ExpectedCaSha256 $caSha -OutputDirectory 'D:\Transfer\shop-public-new' -ConfirmOfflineCAHost -ConfirmCustomerApproval
```

أعد إلى الكاشير الملفات العامة الثلاثة فقط: `ca.pem`، `ca.crt`، `server.pem`. حدّد الهاتف المأذون وسلّمه `ca.crt` فقط مع البصمة. لا تنقل الخزنة أو العبارة السرية. لا ترسل بيانات تجربة المتجر أو المفاتيح في الدردشة.

## 3. على الكاشير والجوال: الثقة ثم التفعيل

قبل إضافة الثقة لأي جهاز، تحقق من بصمة DER العامة مقابل ما سجله مالك CA مستقلاً. Windows: استورد جذر المحل في **CurrentUser\\Root** فقط للحساب المأذون الذي يتصفح POS؛ إذا كان مسؤول التهيئة وحساب الكاشير منفصلين، يوافق كل منهما لحسابه عند الحاجة. قارن اسم الجذر وSHA-1 الذي يعرضه Windows أيضًا بالنتيجة المحسوبة من نفس DER المعتمد. لا تضف الشهادة إلى TrustedPublisher ولا إلى جذر الجهاز كله.

```powershell
$pub='D:\Transfer\shop-public-new' # مجلد النقل الفعلي
$caSha='ضع-بصمة-SHA256-المسجلة-مستقلا'
$caFile=Join-Path $pub 'ca.crt'
if((Get-FileHash -LiteralPath $caFile -Algorithm SHA256).Hash -ine $caSha){throw 'CA mismatch'}
$x=[Security.Cryptography.X509Certificates.X509Certificate2]::new($caFile)
try{$x.Subject;$x.Thumbprint}finally{$x.Dispose()}
# نفّذ فقط بعد موافقة صاحب الحساب ومطابقة البصمة والاسم في تحذير Windows:
Import-Certificate -FilePath $caFile -CertStoreLocation 'Cert:\CurrentUser\Root'
```

- Android: أضف `ca.crt` كشهادة CA من إعدادات الأمان/بيانات الاعتماد، مع موافقة مالك الجهاز. مسارات الشركات تختلف. [دليل Google](https://support.google.com/pixelphone/answer/2844832).
- iPhone/iPad: ثبّت ملف الشهادة على الجهاز المأذون ثم فعّل الثقة به تحديدًا لـ TLS في الإعدادات > عام > حول > إعدادات الثقة بالشهادات، بعد موافقة المالك. [دليل Apple](https://support.apple.com/en-us/102390).
- لا تثبّت شهادة CA على جهاز غير مأذون ولا تتجاوز تحذير متصفح. عند تعذر الثقة أو كون شبكة المحل مشتركة، اترك الوضع محليًا فقط.

عُد إلى نافذة الكاشير الإدارية نفسها. أوقف عمليات البيع حتى ينتهي التفعيل، وأعد فحص الحالة والوردية كما في الخطوة 1؛ راجع هوية المدير الحالي قبل استدعائه إذا حدث أي تحديث. انقل الملفات العامة فقط إلى مجلد TLS المحمي؛ أي ملف سابق يعني مراجعة لا استبدالًا:

```powershell
$status=(& $launcher -InstallRoot $root -Action CenterStatus | Out-String)|ConvertFrom-Json
if($status.domain -ne 'stable' -or !$status.http_ready -or $status.pending -or $status.runtime_pending -or $null -eq $status.open_shifts -or $status.open_shifts -ne 0 -or !$status.last_backup_utc -or ([DateTimeOffset]::UtcNow-[DateTimeOffset]::Parse($status.last_backup_utc)).TotalHours -gt 24){throw 'توقف: التهيئة غير جاهزة'}
$currentJson=& (Join-Path $root 'runtime\php\php.exe') -c (Join-Path $root 'config\php\php.ini') (Join-Path $root 'bootstrap\pos-manager.php') current $root
if($LASTEXITCODE -ne 0){throw 'تعذر تحقق المدير'}
$current=($currentJson|Out-String)|ConvertFrom-Json
if(!$current.active -or $current.domain -ne 'stable' -or (Join-Path $current.path 'windows') -cne $mw){throw 'تغير المدير؛ أعد المراجعة'}
$active=Join-Path $root 'config\tls\active'
$serverSha='أدخل-بصمة-server_pem_sha256-من-إيصال-المالك'
if((Get-FileHash -LiteralPath (Join-Path $pub 'server.pem')).Hash -ine $serverSha -or (Get-FileHash -LiteralPath (Join-Path $pub 'ca.crt')).Hash -ine $caSha){throw 'Public certificate transfer mismatch'}
foreach($directory in @($active,(Split-Path -Parent $active))){if((Get-Item -LiteralPath $directory -Force).Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'Unsafe TLS directory'}}
foreach($name in @('ca.pem','ca.crt','server.pem')){$f=Get-Item -LiteralPath (Join-Path $pub $name) -Force;if($f.PSIsContainer -or $f.LinkType -or $f.Length -lt 1 -or $f.Length -gt 65536){throw 'Unsafe certificate file'}}
foreach($name in @('ca.pem','ca.crt','server.pem')){if(Test-Path -LiteralPath (Join-Path $active $name)){throw 'ملف موجود؛ لا تستبدله'}}
foreach($name in @('ca.pem','ca.crt','server.pem')){Copy-Item -LiteralPath (Join-Path $pub $name) -Destination (Join-Path $active $name)}
& (Join-Path $mw 'Enable-PosLanHttps.ps1') -InstallRoot $root -Ip $ip -HttpsPort $port -CaFingerprint $caSha -ConfirmMaintenance -ConfirmTrustedDevices
```

لا تؤكد trusted devices إلا بعد إضافة CA على الأجهزة المأذونة والتحقق من البصمة. المحرك يعيد فحص الشهادة والمفتاح والتوافق والـ SAN ثم يختبر TLS والـ cookies والـ firewall؛ أي فشل يمنع التفعيل أو يعيد إعدادات الأصل. الرابط النهائي يأتي من `lan_url`، وليس رابطًا ثابتًا مخمنًا. الكاشير يصل عبر `local_url` لا عنوان HTTP القديم.

## 4. قبول ميداني سريع وإرجاع محلي عند الفشل

- افتح `lan_url` من المتصفح على الهاتف المأذون على نفس Wi-Fi؛ يجب أن يكون HTTPS صحيحًا بلا تحذير. استخدم حسابًا أقل صلاحية، واختبر تسجيل الدخول وبيعًا وهميًا قبل اعتماد عمليات حقيقية. افصل WAN فقط وتحقق أن البيع والهاتف يعملان عبر LAN.
- تحقق أن شبكة الضيوف لا تصل إلى الجهاز ولا توجد إعادة توجيه منافذ. جدار POS يقيّد الوصول للشبكة الخاصة المحددة، وليس قائمة أجهزة منفردة؛ عزل SSID/الأجهزة والتحقق من حسابات وصلاحيات التطبيق ضروري.
- عند فشل الاختبار أو تغيير شبكة/عنوان الكاشير، أغلق الورديات وتأكد من نافذة الصيانة ثم نفذ `Disable-PosLanHttps.ps1 -InstallRoot $root -ConfirmMaintenance` من نفس مسار المدير المراجع. لا تحذف سجلات الاسترداد ولا تعيد التثبيت فوق بيانات المحل. إذا توقفت العملية بوجود سجل pending، اتبع نفس أداة الاسترداد المعتمدة ولا تُزل gate يدويًا.
- عند إلغاء الربط أزل **شهادة هذا المحل فقط** من الأجهزة المأذونة عبر مدير الشهادات بعد مطابقة البصمة وموافقة مالك الجهاز، واحتفظ بخزنة CA المشفرة منفصلة. أعد التوقيع عند تغيير IP أو قبل انتهاء شهادة الخادم. لا تعطل الحماية.

هذا دليل فني، لا شهادة قبول ميداني. يلزم تحقق فعلي من الهاتف والشبكة لدى العميل. لا تغيير لواجهة الإصدار الأول ولا إجراء على جهاز عميل أو شهادة حقيقية أثناء الاختبارات.
