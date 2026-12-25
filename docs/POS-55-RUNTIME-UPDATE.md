# POS-55 — تحديث مكونات بيئة التشغيل بصورة مستقلة

**قبول هندسي جارٍ؛ لا نشر تجاري ولا تعديل جهاز محل.**

## الهدف والحدود

حزمة التطبيق العادية لا تحمل Apache/PHP/MariaDB/VC++. عند الحاجة إلى تحديث runtime، تُعتمد حزمة مستقلة للمكوّن المقصود فقط، قابلة للفحص/التنزيل/الاستيراد من المدير. لا يعاد تثبيت التطبيق أو تغيير المنافذ وURL أو خدمات البرامج الأخرى. لا تحديث عشوائي تلقائي: الحزمة تخضع لثقة المنتج، توافق العميل وموافقة المسؤول وصيانة مجدولة.

### الدفعة الأولى: الحزمة والتحقق قبل التنفيذ

- بناء unsigned بدون مفاتيح من شجرة vendor مُراجعة ومثبتة ببصمة manifest مستقلة؛ لكل مكوّن base/target، رابط vendor HTTPS معروف، بصمة أرشيف المورد، مرجع license/notices. الإصدار الأعلى شرط، لا downgrade أو قفز عائلة تلقائي. نطاق التنفيذ المبدئي Apache 2.4، PHP 8.4 Thread Safe x64، MariaDB 11.8، VC++ v14 x64؛ توسيع العائلات لاحقًا يحتاج قبولًا مستقلًا.
- Apache/PHP قد يكونان زوج توافق موقعًا، MariaDB وVC++ منفصلان. يتضمن الحزم الملفات المطلوبة وvendor notices، ولا يحمل التطبيق وملفات المتجر وبياناته. VC++ يتطابق digest ملفه مع pin الخاص بالمورد؛ Authenticode وفحص التوافق وإعادة التشغيل في مسار Windows قبل التغيير لاحقًا.
- manifest canonical مرتبط بالمغلف الموقّع ونوع runtime وcatalog المثبت وsequence. تحقق من كل ملف وZIP streaming، حد حجم/عدد، رفض traversal/case collision/device names/symlinks/ملفات غير مدرجة وبيانات متغيرة، تحقق مستقل من الشجرة بعد staging. لا تقدم high-water قبل اكتمال الحزمة. إعادة التحقق من الحزمة inactive قبل أي تفعيل.
- يحصر PosRuntimePlan مسارات التخزين في control/runtime-candidates ويقارن قياس الإصدارات الفعلية بالسياق المحلي المعتمد، لا يأخذها من الحزمة. CLI build/inspect/preview/prepare/recheck فقط، **لا أمر activation الآن**. أُضيفت ملفات runtime إلى allowlist مدير الصيانة الموقّع (baseline قبل التجاري، لا تحديث bootstrap مثبت قديمًا بصورة ضمنية).
- قبول محلي: 38 نقطة للنواة، 18 manager، 30 plan، 84 trust، 27 application package، 13 publisher review. تشمل رفض الحزمة المزورة والأدوار الخطأ، الإصدار/المصدر غير المسموح، حجم التحميل وحالة inactive، منع تغييرات الملفات/البيانات، منع replay. مختبر Windows سيبني حزم منفصلة من أشجار vendor الفعلية المطبقة عليها pins، وليس مجرد ملفات اصطناعية.

## الدفعات التالية قبل الاعتماد

1. نواة معاملة runtime: قياس حقيقي للإصدارات وPE x64 / DLL / PHP TS والextensions، staging محمي بحماية ACL وإعادة SHA، probe Apache/PHP مستقل مع تهيئة مرشحة وقاعدة بيانات معزولة، إصدار Apache/PHP لا يعتمد على رقم في JSON فقط.
2. تحت قفل المدير وقفل المعاملة وإغلاق الورديات: backup مشفر verified، gate يمنع البيع، إيقاف خدمة POS المعنية فقط، تبديل directories المرشحة إلى المسارات الثابتة التي تعرفها خدمة Windows والتهيئة (لا junction غير موثوق)، retain الجيل القديم، إثبات service/HTTP/DB، commit descriptor ذري يعكس إصدارات الثنائيات المقاسة. عند الفشل قبل commit يستعاد الجيل القديم؛ بعد commit تُستكمل المعاملة للأمام دون الكتابة فوق مبيعات لاحقة.
3. MariaDB: مسار مستقل، عدم تعديل بيانات المحل in-place، نسخة واستعادة/clone candidate على datadir ومنفذ معزولين، schema/triggers/charset/sql modes/grants وprotected table digests؛ swap بعد القبول، وتراجع قبل commit دون رجوع بيانات قديمة بعد البيع. لا ترقية major/minor غير مراجعة. VC++: skip compatible أو تثبيت signed prerequisite فقط، reboot required يوقف الصيانة قبل توقف الخدمات ولا downgrade للمكوّن المشترك.
4. آلية الإدراج في catalog/نشر runtime والواجهة، اختبار حزمة فعلية من نسخة أقدم إلى أحدث، فشل مصطنع وتراجع، بقاء بيانات البيع والمخزون والذمم والموردين والصندوق والخدمة الأخرى، الاحتفاظ الآمن بالأجيال، دليل الفني. القبول الميداني POS-56 منفصل.

لا ادعاء بأن staging هو ترقية runtime فعلية؛ لا تفعيل قبل اكتمال transaction + real Windows acceptance.

### الدفعة الثانية: نواة معاملة runtime (قبول محلي، دون تشغيل خدمات)

PosRuntimeControl يضيف سجلًا hash-linked ومؤشر pending محميًا، يربط original/next descriptor والمغلف والـcatalog وبصمة التطبيق، يرفض تزامن manager/app/runtime، ويحتفظ بأدلة كل انتقال. isolated probe → إغلاق الوردية/gate المملوك للمعاملة → backup verified وfinancial digest → switching مع مادة rollback → switched_locked وقياس الإصدارات الفعلية/HTTP/services/schema/تطابق المال → commit ذري لمؤشر update-trust.json، ثم إثبات فتح الخدمة وإزالة pending. اختلاف المؤشر أو الأدلة يرفض؛ precommit rollback لا يغير المؤشر، postcommit recovery يسير للأمام ولا يعيد قواعد بيانات قديمة. Shared VC activation يبقى مسارًا مستقلاً ولا يدخل معاملة تبديل runtime قبل معالجة restart. أُضيف حظر pending إلى launcher وGet-PosLanInstall ومسارات التطبيق والمدير، مع بقاء status read-only. ملفات bootstrap محدثة للbaseline ما قبل التجاري؛ لا تشغيل RuntimeApply بعد. **25 نقطة إضافية لـruntime control** تشمل رفض gate/وردية/backup/financial mismatch، رفض اختلاف القياس والحزمة، استرداد ما بعد تبديل المؤشر وقبل الحدث الختامي، رفض rollback بعد commit، وعدم تغيير ملفات البيانات. 
