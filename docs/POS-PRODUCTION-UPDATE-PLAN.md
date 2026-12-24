# خطة منظومة تحديث POS الإنتاجية والتوزيع الآمن

**قرار المالك:** 25 ديسمبر 2026، بتوقيت اليمن.  
**المستودع:** `e-proo/pos`؛ فرع التنفيذ الوحيد `pos/development`.  
**التتبع:** [POS-45](https://linear.app/eproo/issue/POS-45) وتوابعه POS-46–56، داخل مشروع POS (P-POS-4).  
**حالة الوثيقة:** خطة معتمدة للتنفيذ، وليست شهادة بأن المنظومة الجديدة موجودة أو نشرت. لا نشر تجاري أو موارد مدفوعة أو بيانات عميل حقيقية قبل الاعتماد المستقل. لا تغيير فرع البيع أو تشغيل WACRM.

## 1. المشكلة والنتيجة المطلوبة

نسخة Windows الحالية تعمل بتثبيت مستقل وتستطيع تنفيذ تحديث side-by-side بمفتاح توقيع ثابت، ولكن الحزمة المختبرية لكل تشغيل CI تستخدم مفتاحًا مؤقتًا. لذلك لا ينبغي إعادة تنزيل مثبت ~204MB لكل إصلاح في التطبيق، ولا تغيير مفتاح الثقة في تثبيت قائم يدويًا لتمرير حزمة مختبر أخرى.

النتيجة: يُثبت التطبيق وبيئة التشغيل ومركز الصيانة مرة واحدة، ويفحص المسؤول التحديثات المعتمدة متى شاء، وينزل حزمة التطبيق فقط في الحالات العادية. يمكن تحديث مركز الصيانة نفسه أو مكوّن runtime لاحقًا بحزمة مستقلة عند وجود سبب محدد. تظل عمليات البيع والمخزون والديون والصندوق محلية، ولا يحتاج العميل حساب GitHub، ولا تتعطل المبيعات عند انقطاع شبكة التحديث أو انتهاء تفويض تنزيل التحديثات.

السياسة المعتمدة: **تنزيل خاص بالعملاء المصرح لهم افتراضيًا، مع توقيع إلزامي في الخاص والعام.** قابلية التطوير إلى توزيع عام تُنفذ كسياسة نشر من الناشر لحزمة محددة، لا كمفتاح على جهاز العميل يمكن أن يكشف الحزم الخاصة. المشروع العام اليوم لا يعني أن الحزمة التجارية الرسمية متاحة للجميع؛ التفويض للملفات الرسمية ليس ترخيصًا أو قفلًا لتشغيل POS ولا وسيلة لمنع قراءة كود مفتوح.

## 2. الأدلة الحالية والفجوات

| الجزء | التحقق الحالي | الفجوة |
|---|---|---|
| التثبيت native | [مختبر Windows 51663565126](https://github.com/e-proo/pos/actions/runs/51663565126) ناجح، والمستخدم أبلغ عن نجاح مثبت مستقل بحالة ready_local_only، بما في ذلك Visual C++ وإعادة التشغيل | Windows Server CI ليس إثبات قبول أجهزة Windows 10/11 المدعومة أو أجهزة المحل |
| تحديث التطبيق والتوقيع | `tools/deployment/PosRelease.php` و`pos-release.php`، RSA ≥3072 SHA-256، بيان ملفات موقع، sequence وSHA-256 وstage مستقل. `Update-PosWindows.ps1` يستخدم مفتاحًا عامًا محفوظًا أصلًا في trust، ولا يقبل مفتاحًا جديدًا من الحزمة. نجح التثبيت/التحديث/التراجع/الاستعادة في المختبر | ثقة إنتاجية مستمرة، channels، سجل اعتماد، manifest توافق موسع، catalog موقع، حزمة تطبيق مستقلة سهلة وإصدار للمدير/الـruntime |
| الصيانة | `PosUpdateJournal.php`، `PosFullBackup.php`، `PosMaintenanceNative.psm1`، `Get-PosWindowsStatus.ps1`، backup تحت SYSTEM، SHA ومقارنة بيانات، lock، تراجع قبل الاعتماد؛ [الدليل](POS-COMMERCIAL-DELIVERY.md) | واجهة صيانة/تحديث ذاتي، اختيار المسار السريع أو الشامل، LAN متكامل دون إعادة ضبط يدوي، تحكم مساحة وإدارة الجيل القديم |
| الشبكة والتوزيع | POS loopback/LAN مبني، لا بوابة توزيع خارجية للعميل | بوابة TEST مستقلة ومخزن خاص وتسجيل جهاز وتنزيل موقّع مؤقت، ملف USB بنفس قواعد التحقق |
| تنظيف التجارب | [الأداة المستقلة](POS-LAB-REMOVAL.md) و[اختبار Windows](https://github.com/e-proo/pos/actions/runs/51663565126) ناجحان لعزل خدمات وملفات المختبر | أجيال الإنتاج تحت سياسة احتفاظ واسترجاع مستقلة؛ لا نستخدم إزالة المختبر على متجر تجاري |
| الخطوط والأداء | [إصلاح الاعتماد الخارجي](POS-OFFLINE-THEME-FONTS.md)؛ [حزمة محدثة](https://github.com/e-proo/pos/actions/runs/51661544521) ناجحة في المختبر. 38 قالبًا محليًا بدون طلب خارجي | إعادة قياس السرعة على جهاز المستخدم وعدم اعتبار أداء المختبر نتيجة ميدانية |

**خط الأساس البرمجي:** `c9e2a24f542b18cc6e4ea1dc34df2759a2d12cd4`، ومرجع التصميم والنتائج التفصيلية في الدليل أعلاه. يفتح POS-46 مراجعة بوابات الجودة؛ لا نتجاهل اختبارات غير ناجحة. على commit إصلاح الخطوط `0cd1dc1703f636687c0fc5bc939fbbcc02bd9fca`: [PHPUnit matrix](https://github.com/e-proo/pos/actions/runs/51661544444) ‏8/8 MariaDB 10.6/10.11 ناجحة، 8/8 MySQL 8.0/8.4 فاشلة؛ سجلات MySQL المراجعة تظهر 624 خطأ من نمط تكرار جدول المخزون وليس دليلًا على عطل تثبيت MariaDB native. [Lint](https://github.com/e-proo/pos/actions/runs/51661544422) اجتاز PHP lint وفشل Rector في 3 كتل توثيق. [Build](https://github.com/e-proo/pos/actions/runs/51661544508) اجتاز التوليد والتجميع وفشل مسار Docker Hub لاعتماد الدخول. يتعين على المرحلة الأولى إصلاح السبب أو توثيق سياسة الدعم وبوابات CI المناسبة صراحة، لا تعطيل الفحوص أو إضافة سر حساب Docker دون تفويض. POS-44 يظل قبول الوظائف المالية والواجهة، وPOS-8/9 قبول الافتتاح، ولا تحل هذه الخطة محلهما.

## 3. المعمارية المقترحة وحدود الثقة

```text
جهاز المطور / GitHub CI                    محطة توقيع موثوقة
pos/development -> build/test exact SHA -> اعتماد digest -> توقيع
                                              |
                                    upload + نشر catalog موقع
                                              v
          بوابة تحديثات مستقلة   <---->  مخزن ملفات خاص immutable
         تسجيل جهاز / صلاحية / audit         artifacts by hash
         Beta, Stable, public opt-in         URLs مؤقتة أو مسار عام
                                              |
                                      شبكة اختيارية / USB
                                              v
جهاز Windows في المحل (المُحدّث/الإدارة فقط، UAC عند تطبيق تحديث)
launcher محمي -> manager generation -> download/cache/preflight/verify
                                  -> backup + journal + gate
                                  -> POS app generation
                                  -> runtime generation المنفصل
                                  -> MariaDB local + وسائط محلية
```

- البوابة لا تتصل بقواعد POS ولا تقرأ فواتير أو أرصدة أو سجلات محاسبية. الحد الأدنى للmetadata: معرّف عميل إداري، معرّف جهاز عشوائي، إصدار التطبيق ومدير الصيانة والruntime، القناة المصرح بها وتاريخ الحالة. لا بصمات أجهزة حساسة، ولا إرسال secrets أو logs كاملة أو بيانات مالية. أي حزمة دعم يُصدرها المسؤول من واجهة محلية ويُراجعها قبل المشاركة.
- **قرار تقني قبل التنفيذ:** البوابة API صغيرة + مخزن كائنات خاص ذو روابط تنزيل محددة الحجم/الزمن. طبقة storage adapter وبيئة اختبار محلية أولًا؛ نقارن مزودين أو خيار private release + broker وفق تكلفة حقيقية، سرعة التنزيل في اليمن، حدود الحجم/الطلب، دعم Range، إدارة الأسرار وقابلية الترحيل. لا نستخدم نفس خدمة أو قاعدة WACRM أو حساب GitHub للعميل. اختيار المزود والدومين والتكاليف في POS-51 قبل أي التزام.
- الحسابات الإدارية منفصلة: المطور builds؛ الناشر المصرح (اعتماد المالك) يراجع وينشر؛ الدعم يسجل/يلغي الجهاز حسب صلاحياته ولا يغير المفتاح أو القيود؛ مسؤول المحل يتحكم بالتحديث المثبت/الصيانة؛ الكاشير يستمر بالعمل ولا يطبق تحديثات. لا صلاحية إنشاء/تغيير update journal أو trust أو launcher للـApache/PHP service. رفع الصلاحية UAC محلي للإجراء المؤثر، لا endpoint على واجهة البيع بقدرة shell/SYSTEM.
- حماية العمليات: تسجيل تدقيق release/device/grant/admin، لا تخزين رموز الوصول أو روابط التنزيل الكاملة في logs، rate limits، منع IDOR، عدم الاعتماد على TLS وحده لقبول الكود، فصل بيئات test/staging/production ومفاتيحها.

## 4. أنواع الحزم والعقد الموقع

| النوع | المحتوى والسيناريو | حد الأثر |
|---|---|---|
| bootstrap/installer | تثبيت أول مرة أو bootstrap نفسه بحاجة إلى ترقية خاصة | جهاز جديد أو ترقية bootstrap مصرح بها؛ لا إعادة تثبيت تلقائية للمتجر |
| application | التطبيق، التبعيات والواجهات المبنية والأصول، manifest وsignature | لا Apache/PHP/MariaDB/VC++ ولا أسرار أو نسخ DB؛ المسار fast/full حسب عقد التوافق |
| maintenance/manager | أدوات التحقق والتحديث والصيانة/واجهة المركز | جيل مدير منفصل؛ لا DB أو runtime ما لم تتطلب حزمة منفصلة |
| runtime/component | Apache أو PHP أو MariaDB أو متطلب مشترك محدد | توافق مثبت، سياسة restart خاصة، تحقق vendor + التوقيع المحلي؛ لا downgrade مشترك |
| combined | إصدار يحتاج أكثر من نوع مع dependencies واضحة | تسلسل من حزم موقعة منفصلة واختبارات؛ لا خلط غير موثق بالملفات |

المبدأ الأول هو application archive كامل مضغوط **دون runtime**، مع قياس الحجم الحقيقي. Delta patch ليس شرطًا للإصدار الأول؛ نؤجله إذا لم يكف الحجم والاتصال. كل حزمة لها مغلف موقّع أو manifest مرتبط بـ hash. الحقول التالية عقد تصميم لا صيغة نهائية مزعومة:

- schema/format version، product ID (POS)، channel (Beta أو Stable)، package type، logical release/version، sequence متزايد موثق، source commit وبصمات build + bytes وsha256 للarchive وكل الملفات، timestamp/expiry وkey ID وtrust root version.
- OS/architecture، min/max manager، runtime versions/extensions، schema compatibility and allowed upgrade base/range، migration class (none, schema, data-transform)، predecessor/requisite package IDs، notes باللغتين عند الحاجة، approval record hash والـrollout scope.
- public/private access authorization من البوابة منفصل عن التوقيع. catalog الموقّع يربط النسخ المؤهلة والقناة وhash؛ public objects فقط إذا نشرها الناشر صراحة. يفشل التحقق إذا ظهر نفس sequence ببصمة مختلفة.
- لا أسرار في manifest أو public key من الحزمة يعتبر مفتاح ثقة جديدًا. فحص آمن للمسارات قبل فك archive، حدود الحجم وعدد الملفات (ضد ZIP bombs)، no links/traversal أو مسارات كتابة فوق data/config/trust. verify مرة بعد التنزيل ومرة عند apply من staging حماية من تبديل الملف بين الفحص والتنفيذ.

خط الأمان: أولوية المكتبات المعروفة وOpenSSL الحالي. ندرس أدوار root/targets/snapshot/timestamp في [The Update Framework](https://theupdateframework.github.io/specification/latest/) لمنع rollback, freeze, mix-and-match وتدوير مفاتيح بثقة متسلسلة. إذا اعتمدنا صيغة محدودة بدل تطبيق TUF كاملاً، نسجل الفجوة ونختبر خصائصها منفردة ولا ندعي TUF compliance. جذر الثقة offline محفوظ لدى المالك مع نسخة استرداد منفصلة، مفتاح النشر المستقر منفصل عن Beta/test، ودراسة threshold/recovery مناسب لمطور واحد. مفتاح خاص لا يوضع بملف repository أو artifact أو محادثة ولا يُرسل للعميل. يكون مفتاح نشر البوابة أو timestamp محدودًا، لا يوقع التطبيق/يغيّر root. عند انفصال العميل عن الإنترنت يعمل البيع، وقد يرفض مدير التحديث metadata منتهية أو ساعة غير صالحة دون تعطيل POS؛ سياسة USB اعتماد موثق وسلسلة ثقة محدثة، لا bypass expiry/anti-downgrade.

## 5. تسجيل الجهاز وسياسة التنزيل

1. ينشئ الناشر/الدعم المصرح له عميلًا ومعرّف جهاز ورمز تفعيل مؤقت أحادي الاستخدام. يسجل الفني الجهاز مرة واحدة من مركز الصيانة. لا GitHub username/password/PAT.
2. البوابة تُنشئ credential عالي العشوائية محدود لـ check/download لقناة وتفويض الجهاز. تحفظ digest server-side، ويظل plaintext في مخزن محلي محمي. على Windows تُدرس DPAPI user/machine scope وعزل ACL إلى المسؤول/SYSTEM؛ لا يكفي machine scope وحده لمنع كل المستخدمين. انظر [Microsoft DPAPI](https://learn.microsoft.com/windows/win32/api/dpapi/nf-dpapi-cryptprotectdata).
3. client يرسل إصدار التطبيق/المدير/runtime ومعرّف التثبيت عند check. البوابة تعطي catalog الموافق لقناة الجهاز ومعلومات eligibility؛ العميل يتحقق من signed metadata مستقلًا عن رد eligibility.
4. download grant يتحقق من العميل والجهاز والقناة والـrollout والـartifact approval والwithdraw، ويعطي URL قصير العمر لكائن واحد فقط. لا يسمح client باختيار arbitrary object key أو URL. عند ضعف الشبكة يُستأنف Range على نفس الحجم/hash immutable، ويُجدد grant بعد تحقق جديد إذا انتهى. الرابط المؤقت الذي سبق إصداره قد يبقى صالحًا حتى expiry ولا يمكن وعد الإلغاء الفوري لكل رابط؛ نحد الزمن والنطاق. [مرجع الروابط الموقعة قصيرة العمر](https://docs.aws.amazon.com/AmazonS3/latest/userguide/using-presigned-url.html).
5. revoke يوقف check/download authorization اللاحق، لا يوقف المبيعات، ولا يحذف ملفات أو نسخة مثبتة. نقل جهاز/فقد credential = إلغاء قديم وتفعيل جديد. عدم وجود إنترنت: USB يحتوي نفس artifacts وmetadata الموقعة الموثوقة؛ لا اعتماد مباشر من ملف آخر.
6. public mode يُنشر per artifact/channel تحت endpoint عام منفصل، مع نفس trust/verify/checksum والنسخ والتوافق. ممنوع bucket كامل public أو fallback عام لحزمة خاصّة.

عقد API مبدئي، يُعتمد قبل التنفيذ: POST /v1/enroll، POST /v1/credentials/rotate، GET /v1/updates/check، POST /v1/download-grants، GET metadata signed؛ admin endpoints clients/installations/entitlements/releases/approval/promote/revoke، صلاحيات دقيقة وidempotency للموافقات/التفعيل. لا أسماء نطاقات أو مفاتيح حقيقية في الأمثلة. جداول البوابة المنطقية: customers, installations, credentials, channels/entitlements, artifact_blobs, releases, release_approvals, rollout_assignments, grant_audit, admin_audit. يخزن digest لا raw secrets، created/expiry/revoked times، وscope وحدود الاحتفاظ. لا جدول sales أو POS cash.

## 6. اعتماد الناشر والمطور

حالة الإصدار: draft → built → verified → approval pending → approved → beta → stable promoted أو withdrawn؛ لا push إلى development أو git tag يفعّل تنزيلًا تلقائيًا.

- build exact SHA + dependencies lock + assets offline + SBOM/notice + tests/signature checks؛ حفظ artifact hash وCI run IDs. تُعرض notes (العربي أولًا) وتغييرات schema والتوافق والحجم وخطة التراجع. القرار يحمل hash وchannel/scope، فلا يصح اعتماد ملف آخر أو تعديل notes الموقعة بعده.
- المالك يراجع البوابة/أداة الناشر، ويعتمد الشركة المصدرة على محطة موثوقة. workflow قد يستخدم protected GitHub environment للتأكيد عندما يدعمه الحساب ولكن لا ننقل مفاتيح الإنتاج الخاصة إلى CI غير موثوق؛ راجع [GitHub deployment reviews](https://docs.github.com/en/actions/how-tos/deploy/configure-and-manage-deployments/review-deployments). بعد توقيع النسخة exact نفسها، upload objects أولًا، تحقق التجزئة، وpublish catalog المعتمد ذريًا آخرًا. الإصدارات marked immutable. Pushed code أو artifact expired أو فحص failing ليس صالحًا للنشر.
- Beta فقط لأجهزة اختبار مصرح لها ومفتاح/role مناسب؛ يمكن ترقية نفس bytes بعد نجاح قبولها باستخدام metadata stable موقعة؛ لا build مرة أخرى ثم نستخدم أدلة نسخة أخرى. Pilot متجر/جهاز محدد ثم تعميم stable وفق الموافقة. القناة لا تبدّل من العميل دون تفويض.
- withdraw: عدم تقديم الإصدار لطلبات جديدة ونشر catalog جديد موقع بتسلسل أعلى، إصدار تصحيح أعلى إذا احتاج. لا تعديل أو إعادة تسمية artifact لتغيير محتواه، ولا downgrade خفيًا. عند key compromise، إجراءات rotate/revoke root recovery موثقة؛ فصل توقيع الإصدار عن تفويض الوصول.
- تقرير الناشر: ما التغييرات التي نُشرت، المتاجر المؤهلة، مصدر artifact، من اعتمد ومتى، حالة سحب الإصدار، مع إحصاء طلبات بسيطة دون معلومات تشغيلية مالية.

## 7. تجربة صاحب المحل ومركز الصيانة

- اختصار «إدارة وصيانة POS» يُثبت مرة واحدة منفصلًا عن متصفح نقطة البيع. واجهة عربية RTL، خطوات رئيسية قليلة: حالة/تحقق من التحديثات، تحديث متاح، تنزيل، تثبيت بعد إغلاق الوردية، استيراد من USB، نسخ احتياطي، سجل صيانة/استعادة. عرض إصدار app/manager/runtime، آخر تحقق، notes، حجم الملف، متطلبات restart، أي مسار يتوقف وسببه. لا حساب GitHub أو أوامر طويلة للمستخدم. الأدوات نفسها CLI للفني، مع UAC عند apply ولا كلمة مرور POS في arguments/logs.
- لا poll تلقائي مزعج ولا تحميل أثناء اتصال محدود إلا بتفضيل المسؤول؛ Check/prepare/download يمكن أن يجري أثناء البيع دون فتح maintenance gate. يظل الملف في cache مؤقت بترشيح hash وlimits وresume. لا تباطؤ صفحة البيع بسبب timeout في بوابة التحديث. الأخطاء تسمي خطوة قابلة للإصلاح (رمز التفعيل، الإنترنت، المساحة، وردية مفتوحة، توقيع أو توافق)، لا تعرض أسرار أو SQL في واجهة الكاشير.
- لا auto-install في وردية مفتوحة. مدير المحل يرى وقت النسخة الحالية، يتأكد من إغلاق الورديات، يختار نافذة صيانة ويؤكد. إذا كان هناك شرط manager/runtime يعرض خطة مرتبة وافق عليها الناشر، لا يثبتها خلف ظهر المستخدم.
- سجل maintenance محلي يعرض success/aborted/recovered، release ID وtime/stage، آخر backup verified، بدون أسرار. دعم تصدير سجل redacted بموافقة المستخدم، ومساعدة استئناف أو استعادة عند الحاجة.

## 8. التنفيذ المحلي، الاسترداد وإدارة المساحة

**الحالة المقترحة المشتركة:** checked → download/cache → verified → staged → waiting for maintenance → preflight → locked → backup verified → candidate verified → switching locked → committed → health verified/ready. حالة durable قبل كل خطوة مؤثرة. lock موحد يمنع backup/LAN/update/uninstall من التداخل ويجب اختبار startup بعد كل انقطاع قبل إعادة الفتح. لا بيع في candidate قبل commit؛ لا فتح gate بالقوة أو حذف journal لتحسين ظاهر الشاشة.

- **قياس المساحة قبل الإيقاف:** bytes للتحميل + extracted/staging + compressed encrypted backup + plaintext temporary stage إن لزم + candidate DB/volumes + margin آمن يحدد بقياس واقعي، مع المساحة المتاحة لكل volume. إذا لم تكف المساحة، نعرض المطلوب ورفض مبكر. لا نفك archive غير موثوق لتقدير المساحة ولا نمس ملفات أصلية. سياسة retention محدودة للأجيال والdownload cache طبقًا لنسخ backup verified وإتمام التحديث وفترة استرداد وطلب المسؤول. لا حذف backup الوحيد أو backup key ولا تنظيف شجرة تحتوي junction خارجي. إزالة تجربة فقط عبر أداة lab، وretirement التجاري يحمل خطة بيانات مستقلة.
- **fast mode للتطبيق بدون schema/data migration:** classify في البيان الموقع **وتحقق العميل من الواقع** (migration inventory/schema fingerprint/required runtime/config); إذا لم يثبت التطابق، يتحول إلى full mode أو يرفض. استنساخ الملفات المرشح read-only، فحص تشغيل بقاعدة معزولة أو DML محظور، backup verified مع gate قبل التبديل، تفعيل generation ذري، stable URL/certificate/ACL/مفتاح التشفير. لا تستبدل نسخة العملاء بالـdemo. قياس التوقف دون وعود غير مقاسة.
- **full mode للترحيل:** إعادة استخدام محرك side-by-side الحالي؛ backup كامل ومشفر، restore إلى database candidate مستقل وحسابات عزل مختلفة، migrate، مطابقة protected tables ومقاييس الأعمال؛ migration-specific approved mapping للجداول التي يتغير مخططها/قيمها بدل مطابقة hash عمياء؛ فحص login/read-only probe والطباعة والمالية. يتغير pointer/config تحت gate مشترك وjournal ويثبت health قبل commit. بعد commit يتم منع الحساب القديم والتخلص المنضبط من البيانات المؤقتة فقط. لا عكس للعمليات الجديدة.
- **LAN**: دمج استرجاع إعدادات local-only الحالية مع معاملة تهيئة HTTPS موقعة، الحفاظ على نفس hostname/IP/port/certificate/CA أو طلب تأكيد مستقل عند ضرورة تغييرها. تفريغ صيانة واضح للجوال دون تسريب الأصل، منع exposure WAN. القبول يثبت عودة الجوالات دون إعادة تثبيت شهادات أو إعداد يدوي. عند فشل إعداد LAN، POS يبقى على loopback الآمن أو مغلقًا حسب journal، لا fallback غير محمي.
- **manager self-update:** launcher محدود ومحمي ACL، management generations side-by-side ولا overwrite running code؛ حزمة manager الموقعة تتضمن compatible bootstrap/runtime/schema API، تبديل pointer atomic وإثبات start/status قبل commit. قد يتطلب launcher نفسه تحديثًا منفصلًا بإجراءات موثقة. النسخة المثبتة للمحل تستمر عند فشل manager، ويعمل recovery launcher المعروف من مسار مستقل.
- **runtime update:** Apache/PHP candidate داخل جذر منفصل، تحقق vendor binaries وDLL/extensions/config، probe منفصل، switch مع الخدمات المحددة فقط. MariaDB minor/major وفق دعم ومخطط ترحيل مصرح، backup/independent restore وdata candidate، لا downgrade shared VC++ عند وجود نسخة مناسبة؛ إذا تطلب restart المستخدم يعتمده بعد تثبيت المتطلب فقط ولا تتعطل النسخة القديمة. معالجة port conflicts قبل الحجز. لا تغيير Apache/Herd/Wamp الآخر. لا تنزيل runtime لإصلاح في التطبيق. 
- **rollback:** pre-commit failure = استرجاع pointer/config الأصلي وhealth/reconciliation وإعادة فتح آمنة أو maintenance_closed عند غموض. بعد commit وعمليات جديدة = ممنوع إعادة DB القديمة تلقائيًا، إصلاح forward أو خطة استعادة يديرها مسؤول المال مع مطابقة العمليات بعد snapshot. عند اشتباه key compromise/metadata mismatch رفض التحديث، لا تعطيل المبيعات.

## 9. المراحل والاعتماديات على Linear

| [POS-46](https://linear.app/eproo/issue/POS-46) | المرحلة 1 – تثبيت خط الأساس وبوابات الجودة والتهديدات | مرجع الأساس |
| [POS-47](https://linear.app/eproo/issue/POS-47) | المرحلة 2 – نواة الثقة والتوقيع وبيان توافق الإصدارات | POS-46 |
| [POS-48](https://linear.app/eproo/issue/POS-48) | المرحلة 3 – حزم التطبيق المستقلة ومنظومة التجميع دون إعادة تثبيت | POS-47 |
| [POS-49](https://linear.app/eproo/issue/POS-49) | المرحلة 4 – تنفيذ تحديث التطبيق السريع والشامل والاسترداد | POS-48 |
| [POS-50](https://linear.app/eproo/issue/POS-50) | المرحلة 5 – محدّث الصيانة الدائم وتحديث نفسه بأمان | POS-47، POS-48، POS-49 |
| [POS-51](https://linear.app/eproo/issue/POS-51) | المرحلة 6 – تصميم وبناء بوابة التحديث ومخزن الحزم الخاص | POS-47، POS-48 |
| [POS-52](https://linear.app/eproo/issue/POS-52) | المرحلة 7 – تسجيل أجهزة العملاء والصلاحيات والتوزيع الخاص أو العام | POS-51 |
| [POS-53](https://linear.app/eproo/issue/POS-53) | المرحلة 8 – الاعتماد والنشر للمطورين وقنوات Beta وStable | POS-47، POS-48، POS-51، POS-52 |
| [POS-54](https://linear.app/eproo/issue/POS-54) | المرحلة 9 – مركز صيانة عربي وفحص وتنزيل واستيراد تحديثات مرنة | POS-49، POS-50، POS-52، POS-53 |
| [POS-55](https://linear.app/eproo/issue/POS-55) | المرحلة 10 – تحديث بيئة التشغيل Apache وPHP وMariaDB بصورة مستقلة | POS-50، POS-49، POS-47 |
| [POS-56](https://linear.app/eproo/issue/POS-56) | المرحلة 11 – القبول الشامل والتسليم التجاري المنضبط | POS-54، POS-55، POS-53، POS-49 |

أولوية MVP: POS-46→47→48→49→50 لتجربة حزم التطبيق على تثبيت ثابت دون تحميل runtime مرة أخرى، مع مسار USB؛ بالتوازي بعد نواة الثقة يمكن تطوير البوابة في TEST. POS-51→52→53 للنشر الخاص والاعتماد؛ POS-54 لتجربة الموظف/المسؤول، POS-55 لبيئة التشغيل، POS-56 للقبول. ربما ننجز بمراحل مختلفة أو بالتوازي عند سلامة الاختبار، لا ننتقل فوق gate غير مجتاز. لا نقدم طلب تخصيص paid cloud أو مفتاح إنتاج أو نشر مستقر حتى قرار المالك في وقته.

## 10. مصفوفة قبول موحدة (الحد الأدنى)

| مجموعة | الحالات القابلة للقياس | نتيجة مطلوبة |
|---|---|---|
| T01 الثقة | توقيع صحيح، ملف معدل، manifest معدل، مفتاح خاطئ ومفقود، تبديل مفتاح/انتهاء وثقته | قبول الصحيح فقط ورفض واضح |
| T02 تسلسل الإصدار | تنزيل sequence قديم، نفس sequence hash مختلف، freeze metadata، clock skew، Beta على Stable | رفض دون أثر على الخدمات أو البيع |
| T03 compat | product/version/os/arch/ manager/runtime/schema غير مناسب، prerequisite missing | منع apply قبل gate، خطة توافق واضحة |
| T04 archive | zip traversal/symlink/oversize/truncated/missing file، تغيير الملف بعد verify | لا استخراج خارج staging ولا تفعيل |
| T05 client isolation | عميل A/B وIDOR/replay، device token revoke/expiry، anonymous private، public explicitly approved only | كل grant صحيح محدود، لا cross-tenant ولا token leak |
| T06 approval | CI fail, mismatched SHA/hash, unapproved release, duplicate approval, publisher unauthorized | لا Stable بلا اعتماد مطابق |
| T07 rollout | Beta→pilot→Stable، withdraw، two concurrent promotes | signed catalog ذري، no mixed objects ولا وقف محلي |
| T08 network | timeout/قطع تنزيل/USB/import/Range resume/expired grant/rate limit/بوابة غير متاحة | استئناف bytes نفسها، فحص كامل، POS يعمل |
| T09 disk | مساحة كافية وناقصة، archive كبيرة، temp/cache retention | refuse before gate، لا حذف ملف عميل أو backup وحيد |
| T10 shift/lock | وردية مفتوحة أو backup شغال أو update مكرر | انتظار/رفض واضح، لا بيع مقطوع ولا عملية مزدوجة |
| T11 app-only | CSS/JS/لغة/إصلاح منطق بلا schema؛ تحديثان متتاليان بنفس التثبيت وثقة Beta | لا reinstall/runtime/DB overwrite، زمن التوقف مقاس |
| T12 schema | إضافة جدول وترحيل بيانات مشروع، mismatch accounts/inventory/DB triggers/وسائط | منع اعتماد اختلاف؛ الحالات المشروعة تقبل بعد reconciliation |
| T13 interruption | انقطاع الطاقة عند backup, stage, switching, committed؛ إعادة تشغيل | recover state موثق؛ قبل commit rewind، بعد commit forward |
| T14 financial | مبيعات نقد/آجل/جزئي، مرتجع وتحويل، قبض، مصروف، وردية، مشتريات FX ومخزون قبل/بعد | مطابقة POS-44 وPOS-24 دون تكرار/خسارة |
| T15 manager | self-update v1→v2 ثم app يتطلب v2، tampered manager، فشل pointer | مركز صيانة مستمر أو استرجاع معروف، POS صالح |
| T16 runtime | Apache/PHP ترقية، MariaDB supported upgrade، VC متوافق/ناقص/restart، port conflict، Herd/Wamp موجود | عزل الخدمة والتوافق، restore candidate وrollback/repair |
| T17 LAN | إعادة تشغيل، الجوّال Android على شبكة خاصة، offline، شهادة/رابط سابقان، printer/barcode | استمر الاتصال دون إعادة إعداد، لا external exposure |
| T18 backup/restore | backup مشفر، مفتاح خاطئ، نسخة تالف، نسخ منفصلة off-device، استعادة على جهاز بديل | تحقق جداول/trigger/media وحسابات وصلاحيات |
| T19 UX/security | RTL/LTR، 200% zoom، المستخدم/الكاشير/الإدارة/UAC، duplicate click، منع إظهار tokens في logs | واجهة واضحة ووقت صيانة ومعلومات آمنة فقط |
| T20 field | جهاز كاشير Windows x64 مدعوم (10/11 حسب الدعم)، أجهزة حقيقية، تحديثان وتحديث مدير/runtime، offline بعده | تقرير ميداني وتوقيع قبول، لا بيانات حقيقية قبل اعتماد |

**مقاييس:** الحجم الفعلي لكل نوع package مقارنة بالمثبت ~200MB؛ زمن check/download مع سرعة موثقة، verify/stage, backup, migrate/probe, switch, downtime, recovery. قياس 3 تكرارات على عينات صغيرة/كبيرة وجهاز ممثل، p50/p95 عند عينة مناسبة؛ التوقف يحدد من آخر استجابة بيع مسموح إلى أول استجابة سريعة بعد الصحة. نقيس peak disk ونحفظ أزمنة فعلية؛ لا رقم ضمان دون benchmark. القبول المالي ليس نجاح HTTP فحسب.

## 11. تعريف الإنجاز والتسليم

- لكل مرحلة: مراجعة كود وتهديدات/مخاطر، اختبارات وحدات وتكامل وإيجابي/سلبي وCI exact commit، ملفات اختبار واضحة، أدلة expected/actual/seed/بيئة/نسخة/commit/run/hash، مراجعة docs وLinear، عدم إغلاق blocked/untested. لا بيانات متجر حقيقية ولا مفاتيح في output.
- تقرير go/no-go يغطي POS-44/8/9 ومشاكل CI الحالية. لا نقول production-ready لأن lab نجح؛ منفصل acceptance جهاز المستخدم والعميل والطابعة والLAN وفصل backup/key خارج الجهاز، تدقيق licensing notices/redistributable rights ودليل الدعم.
- مفاتيح الإنتاج تُعد وتُحفظ تحت سيطرة المالك في محطة/وسائط موثوقة في POS-47. مفتاح Beta ثابت مستقل لا يتشارك مع الإنتاج ولا يستبدل trust القديم دون مسار rollover موقع. لا توجد بوابة production نشطة أو إصدارات تجارية مصرح بها بموجب هذه الوثيقة.
- الأولوية الآن POS-46 تثبيت بوابات الجودة، ثم POS-47 وPOS-48؛ يمكن استخدام النسخة الحالية للتجربة المحلية، لكن لا تكرار تنزيل مثبت كامل لحزمة app بعد قبول مسار Beta الثابت.
