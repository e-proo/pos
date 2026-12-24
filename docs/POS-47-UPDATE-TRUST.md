# POS-47 — نواة الثقة والتوقيع وبيان توافق الإصدارات

**الهدف:** ضمان أن كل تحديث POS، سواء حصل عليه العميل من البوابة الخاصة أو التنزيل العام أو USB، يجب أن يجتاز التوقيع والتوافق ومنع الرجوع والتلاعب قبل أن يسمح محدّث الصيانة المعتمد بتنفيذه. هذه المرحلة نواة تحقق **لا تُثبّت أو تُفعّل تحديثًا**. دمج الحزم الجديدة في المثبّت والمدير عبر POS-48–50، والبوابة والنشر عبر POS-51–54. لا مفتاح إنتاج حقيقي مولد أو مخزن في المستودع أو CI، ولا استبدال ثقة النسخة المختبرية القديمة.

## 1. التصميم واختيار التقنية

الـruntime على Windows يتضمن PHP/OpenSSL بالفعل. استخدمنا التوقيع القياسي RSA 3072/4096 وSHA-256 عبر OpenSSL (نفس التقنية الحالية في PosRelease)، وليس تنفيذ خوارزمية RSA جديد. دُرست [مواصفة TUF](https://theupdateframework.github.io/specification/latest/) وأدوار root/targets/snapshot/timestamp. نحتاج مسار USB ونواة CLI محلية محدودة، دون إضافة Python/runtime أو التزام مكتبة لا تعمل على بيئتنا. النسخة الحالية تستوحي فصل الأدوار، threshold، expiry/version، high-water، rollover بثقة متسلسلة، وربط catalog بالـtarget bytes. **هذا بروتوكول POS محدود، ليس تنفيذًا كاملًا ولا ادعاء توافق TUF** (catalog يجمع بيان النسخ/صلاحية الوقت بدل أدوار snapshot/timestamp المنفصلة، لا delegation متعددة المستويات). قبل نشر تجاري تُراجع القيود واختبارات POS-53/56؛ أي تغيير للبروتوكول يتم برقم format جديد ورفض افتراضي.

- trust domains مستقلة: `lab`, `beta`, `stable`. أول تثبيت ثابت في Beta لاحقًا يستخدم root موقعة ببصمة مستقلة مثبتة؛ لا نستبدل مفتاح مختبر سابق من حزمة تنزيل.
- مفاتيح root offline، catalog، package منفصلة داخل كل root، لا إعادة استخدام مفتاح بين الأدوار. stable root حد أدنى توقيعان من مفاتيح مختلفة؛ أوصي 2-of-3 محفوظة في مواقع موثوقة مختلفة، مع مفاتيح catalog/package مستقلة ومفتاح تجريبي منفصل بالكامل. لا مفاتيح production مشتركة بين Beta وStable.
- root version 1 موثوق ببصمة SHA-256 **مستقلة** للمغلف الموقع نفسه (يوفرها الناشر عبر قناة تسليم موثوقة)، وself-signature threshold. لا root يثق بنفسه لأن التحميل احتوى public key.
- root rotation إصدار متتابع فقط N→N+1 بتوقيعات threshold القديمة والجديدة، مع حفظ catalog/target high-water. مفتاح أُلغي من الأدوار في root الجديدة لا يصلح لتوقيع metadata الجديدة. root قديمة منتهية يمكن استخدامها فقط للتحقق من انتقال root متتابع موقّع صحيح؛ لا تقبل بها catalog/package. الحالات المفقودة أو تلف الحالة تفشل مغلقة للتحديث وتبقى المبيعات منفصلة.
- عمر root الأعلى 366 يومًا، catalog سبعة أيام، package 180 يومًا. يتحقق العميل من الوقت عند بداية العملية واحتفاظ آخر وقت موثوق؛ ساعة رجعت بأكثر من 300 ثانية أو metadata منتهية توقف **التحديث فقط**. USB يحتاج سلسلة root/catalog/package حديثة وموقعة بنفس السياسة، لا override للعمر أو التوافق.

## 2. عقد الرسائل ومصادقة الحزمة

صيغة POS metadata v1: JSON UTF-8 canonical خالٍ من floats؛ مفاتيح objects مرتبة lexicographically؛ لا whitespace/duplicate keys أو alternate encoding. المغلف `{payload: base64(canonical JSON), signatures:[{alg,key_id,sig}]}` يوقع البايتات exact باستخدام نطاق توقيع مستقل؛ key_id هو SHA-256 لـSubjectPublicKeyInfo PEM normalized الذي يخرجه OpenSSL. حد أحجام metadata والمفاتيح والتوقيعات، منع تكرار نفس signer، رفض مخرجات keys بصيغة تحتوي private material أو شهادة أو PEM إضافية. signing/cosigning لا يقبل استبدال payload، ولا يحسب نفس المفتاح مرتين.

| kind | الحقول الملزمة |
|---|---|
| root | product/kind/format/domain/version/issued_at/expires_at، public keys، root/catalog/package roles + threshold |
| catalog | product/domain/root_version/version/issued_at/expires_at، packages list يتضمن release_id/type/sequence/visibility/envelope_sha256/archive_sha256/archive_bytes. رفض catalog أقدم أو version مساوية بمحتوى مختلف |
| package | product/domain/root_version/issued_at/expires_at، release_id/version/source_commit/type/sequence، visibility private/public، approval_sha256، notes، archive bytes/hash وfile manifest hash، compatibility object |
| compatibility | Windows x64، manager min/max، runtime min/max لكل Apache/PHP/MariaDB/VC، schema_from_min/max وschema_to وmigration none/schema/data، from_sequence_min/max. حزمة لا ترحل schema ممنوعة من تغيير schema؛ حزمة مدير/runtime لا تغير schema المحاسبية |

المجال والقناة معرّف واحد موقع، وليس اختيارًا من URL. Stable يرفض نسخة lab/beta حتى إذا وُجدت توقيعات صحيحة لقناة أخرى. public/private نفس آلية التحقق؛ سياسة تنزيلها التفصيلية في POS-52. `approval_sha256` يربط سجل اعتماد الناشر لاحقًا (إنشاء/تدقيق الموافقة نفسها POS-53). compatibility context يأتي من حالة تثبيت محمية لدى المدير، لا من الحزمة أو المدخلات الخارجية. تحقق expected component type، sequence أعلى من المثبت وداخل base range، منع downgrade/identity replacement حتى بعد مشاهدة نسخة أحدث. installer لا يسمح فوق تثبيت موجود.

`PosUpdateTrustStore::verifyApplication` يتحقق من catalog المقبولة والتوقيع والcompatibility، يغلق TOCTOU عند المراحل اللاحقة بإلزام إعادة فحص archive عند apply من منطقة staging محمية، ويثبت تطابق archive size/hash وmanifest hash. `PosRelease::verifyBoundApplication` read-only يفحص كل ملف في ZIP الفعلي مع manifest القديمة، بما في ذلك required paths وWindows path conflicts وZIP counts/size/digests/symlinks/encrypted entries. لا extract أو stage أو activate عبر هذه الدالة، ولا تعديل على مسار توقيع v1 القديم. دعم بقية أنواع metadata موجود في التحقق النظري، **صيغ payload الخاصة بمدير/runtime/installer تحتاج validators مخصصة قبل السماح بتثبيتها** في مراحلها؛ لا fallback إلى تحقق hash فقط لتثبيت حزمة غير مدعومة.

## 3. التخزين الدائم (محليًا لدى مركز الصيانة)

حالة عالية الموثوقية: domain, root version/hash, catalog version/hash, last_seen_utc, observed sequence/envelope SHA لكل component. لا تحديث current installed sequence أثناء check/download؛ يحسمه محرك apply journal بعد نجاح الاعتماد. لا استعادة root أو catalog high-water من backup تطبيق قديم. يُحفظ مرجع anchor الأول في protected installation configuration؛ أدوات CLI تقبل fingerprint مستقلة بهذا المعنى، ولا تأخذها من رد download.

تحت مجلد admin/SYSTEM-only يحفظ TrustStore سجلات متسلسلة append-only، hash chain + checkpoint منفصل للآخر، lock غير حاجب، temp file ثم flush/fsync وrename؛ رفض gap أو tail truncation الظاهر أو pending record أو أي انتقال root/state غير صحيح. يرفض إعادة initialize فوق تثبيت موجود. في حالة انقطاع أثناء تحديث checkpoint، توجّه الصيانة إلى مراجعة سجل الثقة ولا ترجع تلقائيًا إلى root أو high-water سابق. limit سجلات 4096 في النواة؛ يجب على POS-50 إدراج مراقبة وإدارة compaction موثقة/موقعة تحافظ على anchor وrotation history/high-water قبل حد التشغيل طويل الأمد. لا حذف سجلات تلقائي.

الـhash chain/checkpoint يكشف الخلل العرضي أو التلاعب غير المكتمل لكنه **ليس حماية مطلقة ضد administrator محلي يستطيع استبدال كل ملفات الثقة والـanchor**. حماية root directory وACL ورفض reparse points من مسؤولية bootstrap/manager، لا Web/PHP service. لا بيانات مالية أو tokens تحميل ضمن trust store.

## 4. أدوات الناشر ومفاتيح الإنتاج

- `tools/deployment/pos-update-key.php`: generate/verify من محطة الناشر، private key encrypted PKCS#8، passphrase من stdin فقط، لا stdout/args/env/سجلات لتوليد المفتاح، verify challenge ومطابقة fingerprint، رفض overwrite. على Windows يستخدم `tools/deployment/windows/New-PosPublisherKey.ps1` من محطة موثوقة offline، يؤكد المستخدم تخزينًا محميًا، ينشئ ACL محصورًا في حسابه وSYSTEM ويمنع مسار link، يقرأ passphrase SecureString مرتين ويغذي PHP stdin دون log.
- **لا توليد مفاتيح الإنتاج في هذا الاختبار.** إجراء المستخدم لاحقًا على Windows مع PHP موثوق وجهاز غير متصل، مثال فقط بعد الاتفاق على ceremony ومجلد/وسيط مشفر مستقل:

```powershell
.\New-PosPublisherKey.ps1 -PhpExe 'D:\TrustedPHP\php.exe' -KeyDirectory 'E:\POS-SecureKeys\stable-root-a' -ConfirmOfflineProtectedStorage
```

يختار المالك passphrase قوية مختلفة لكل دور، يحتفظ بالملف الخاص المشفر في الوسيط المحمي offline ويُخرج public.pem/key-id.txt فقط؛ نسختان محميتان في مواقع مستقلة لكل مفتاح ضروري للاسترداد، اختبار `-VerifyExisting` للنسخة المستقلة باستخدام نفس fingerprint، لا نبني root مستقر قبل تأكيد الحفظ المستقل. لا مشاركة key/passphrase في GitHub أو محادثة أو جهاز محل. stable CLI signer يرفض private PEM غير المشفر. لا secret داخل repos, artifacts, CI؛ في CI تتولد مفاتيح disposable فقط في temp وتُزال.

- `tools/deployment/pos-update-trust.php`: key-id، fingerprint (غير موثوق في ذاته)، sign/cosign (مدخل canonical من أداة الناشر المستقبلية؛ passphrase محلية خارج سجل الأوامر عبر متغير process-local مؤقت عند التوقيع، وليس في args)، initialize/rotate/status/accept-catalog/verify-application. `sign` و`cosign` يكتبان ملفًا جديدًا فقط؛ لا يخرجان private key. الناشر يولد metadata Canonical من API `PosUpdateTrust::canonical`، لا يطلب من صاحب المتجر كتابة JSON أو تشغيل هذه أوامر يدويًا؛ واجهة الناشر POS-53 ومركز العميل POS-54 يغلفانها. الأوامر inspect/verify لا تنشط التطبيق أو تغير installed version.

## 5. اختبارات القبول الأولية

- 84 حالة اختبار محلية PHP 8.4.29/Linux، offline synthetic keys فقط: threshold/role/key forgery, canonical duplicates, key material, wrong product/channel/platform/component, downgrade and replay, visibility binding, expired/future/backward clock, root dual threshold ورفض root rollover غير المتتابع والمفاتيح الملغاة، real signed archive وبيان الملفات ودليل رفض path/hash/zip تغير، حفظ high-water عبر عدة عمليات، journal gap/tail/checkpoint/busy rejection، CLI مستقل بالعملية، encrypted key ceremony ونسخة recovery مستقلة.
- الاختبار المرجعي لآلية PosRelease v1 نجح 27/27 محليًا بما فيه signature/extraction/staging. أدوات POS الحالية لم تُغير ثقتها ولم يتم تنشيط أي تحديث حقيقي، ولا توجد مفاتيح أو سجلات مالية.
- فحص CI على Ubuntu وWindows في workflow foundation يشمل النواة وwrapper ACL/key recovery على Windows Server hosted، وnative integration يبقى للتحقق من عدم كسر المثبت القديم. النجاح الميداني المستقر/الخاص ودمج الاستيراد وإزاحة root القديمة عبر عملية موثقة في POS-48–56؛ لا يعد اجتياز هذه الاختبارات نشرًا أو قبولًا للعميل.


## 6. نتيجة القبول الهندسي النهائي — 25 ديسمبر 2026

**PASS — نواة POS-47 مقبولة هندسيًا.** المصدر المختبر النهائي على `pos/development`: `96be01d5d4d534c2de1c1bf0c7b8f265500500fd`.

| فحص | النتيجة والدليل |
|---|---|
| POS update trust + PosRelease v1 | [Foundation CI](https://github.com/e-proo/pos/actions/runs/51675732798): Windows وUbuntu نجحا؛ 84 حالة نواة + 27 حالة legacy لكل نظام، وكل فحوص journal/snapshot/config/certificates/backup/candidate السابقة نجحت. |
| Windows offline publisher key | [Windows job](https://github.com/e-proo/pos/actions/runs/51675732798/job/159738728029): تشفير PKCS#8، ACL محصور في المستخدم وSYSTEM، رفض grants إضافية على المجلد والملف، مطابقة fingerprint عند verify وعدم الكتابة فوق المفتاح، اختبارات disposable فقط. |
| Native Windows integration | [Native lab](https://github.com/e-proo/pos/actions/runs/51675732770): تثبيت منفصل، حماية Apache الموجود، النسخ المشفر، تحديث side-by-side، استعادة مستقلة مطابقة لـ82 جدولًا غير مؤقت و4 triggers والوسائط، rollback مقصود قبل commit مع حفظ البيانات، backup تحت SYSTEM، إزالة المختبر وحده. |
| Build/Docker | [Build and Release](https://github.com/e-proo/pos/actions/runs/51675732788): بناء التطبيق وصورة Docker دون نشر registry، النشر التجاري ومسودة الإصدار القديم لم يُشغّلا. |
| PHP lint/Rector | [CI](https://github.com/e-proo/pos/actions/runs/51675732840): نجح. |
| PHPUnit + Coding Standards | [16 DB/PHP jobs](https://github.com/e-proo/pos/actions/runs/51673790748) و[Style ratchet](https://github.com/e-proo/pos/actions/runs/51673790859): نجحت جميع مصفوفات PHP 8.2–8.5 × MySQL 8.0/8.4 وMariaDB 10.6/10.11، وفحص عدم تفاقم دين الستايل التاريخي. هذه النتائج على commit `b71fea4795f88e3ad3651a5bc82d94b2fa6160b1` الذي يحتوي جميع تغييرات PHP؛ التعديلات اللاحقة حتى المصدر النهائي حصرت نفسها في PowerShell وأداة اختبارها، لذلك لم تُفعّل هذه workflows تلقائيًا مجددًا. |

### إصلاحات فحص Windows

- فشل [المحاولة الأولى](https://github.com/e-proo/pos/actions/runs/51673790716) بسبب ACL غير مقبولة. عولج في `2bc02c75323cbac359f42dd5b76298dcdc6833fc` باستبدال DACL على المجلد الفارغ بدل تعديل grants لأسماء محددة، فحص المالك/الـSID ووراثة صلاحيات ملف probe قبل توليد المفتاح، ورفض ACL غير المتوقعة قبل التحقق. ملكية الملفات الافتراضية لـBUILTIN Administrators مسموحة عند التشغيل المرتفع ضمن حد الثقة المحلي (ليست grant قراءة؛ الأعضاء الإداريون المحليون خارج حد مقاومة التلاعب). لا allow ACL إلا المستخدم وSYSTEM.
- بعد تجاوز ACL ظهر رفض PHP لعبارة الحماية لأن PowerShell أرسل الحرفين \n بدل سطر جديد. [تشخيص CI](https://github.com/e-proo/pos/actions/runs/51675518179) بعد إصلاح صياغة نمط التشخيص، ثم `96be01d5` أرسل سطرين UTF-8 صحيحين باستخدام PowerShell backtick-n. يظل تشخيص الإخفاق في CI التجريبي فقط؛ لا passphrase ولا private key حقيقية في سجل أو مخرجات.
- اجتاز المصدر النهائي جميع اختبارات الأساس والمختبر على Windows بعد الإصلاحين، دون تخفيف شرط ACL أو التوقيع.

**حدود القبول:** لا مفتاح إنتاج منشأ، لا تغيير لجذر الثقة في تثبيت العميل القديم، لا بوابة إنتاج أو إصدار تجاري، لا ادعاء TUF كامل، ولا اختبار ميداني على كمبيوتر المحل. حزمة التطبيق الجديدة الموقعة ومسار تفعيلها والتراجع والمدير الدائم مسؤولية POS-48–50. يبدأ POS-48 من هذه النواة المقبولة.
