# POS-50 — مدير الصيانة الدائم وتحديثه المستقل

**تم القبول الهندسي (مختبر فقط)**. مسار مستقل عن تطبيق POS وعن Apache/PHP/MariaDB/VC++، قابل للتطوير لاحقًا ببوابة التحديثات POS-51–53 وواجهة المالك POS-54. لا مفتاح إنتاج مولد، لا طلب نشر، لا تثبيت فعلي على جهاز العميل.

## بنية الثقة والمشغّل

- التثبيت الجديد يشغّل bootstrap ثابتًا محميًا في `<InstallRoot>/bootstrap` (الافتراضي ProgramData/POS) بعد أن يوفر المالك root envelope وبصمة مستقلة وحزمة مدير موقعة أولية. خيارات Installer الجديدة TrustRootFile/ExpectedRootSha256/TrustDomain/ManagerPackageDirectory/ConfirmInitializeManager. لا استبدال trust القديم على تثبيت مستخدم؛ Bootstrap يمنع إعادة التهيئة فوق descriptor أو جيل تطبيق غير جديد. نسخة المختبر لا تسمح Stable.
- launcher `bootstrap/windows/Invoke-PosMaintenance.ps1` يعمل بموافقة رفع صلاحية Administrator. لا Web endpoint أو صلاحية تحديث لعملية PHP/Apache. يتحقق من ACL (Administrators/SYSTEM)، يغلق تزامن تشغيل المدير بقفل manager-launch، ويستخدم قفل الصيانة المشترك لتحديث المدير نفسه. أدوات bootstrap الأصغر لا تُحدث بحزمة manager ولا تُستبدل تحت العملية. تحديث bootstrap يستلزم حزمة مثبت/آلية اعتماد خاصة لاحقًا.
- حزمة manager المستقلة ZIP صغيرة بتنسيق manifest مستقل، قائمة مثبتة 40 ملف PHP/PS فقط، لا bootstrap أو runtime أو DB أو application أو مفاتيح. compiler unsigned، signer ينتج package_type=manager وarchive/file hashes/catalog (نواة POS-47)، compatibility تمنع manager غير مناسب أو downgrade. إضافة ملف أدوات جديد خارج allowlist تستلزم ترقية bootstrap موثقة.
- `control/update-trust.json` الملف الذري الواحد هو pointer + manager version/sequence + root anchor + سياق runtime المقاس فعليًا؛ لا فصل pointer/version يسبب تناقض. تخزين manager generations جنبًا إلى جنب تحت `managers/<release-id>` دون overwrite. مدير مُثبّت يبقى قابلًا للاستخدام offline بعد انتهاء catalog لأن الـpointer المحمي يثبت بصمتي manifest/envelope ويفحص كل ملفات المدير قبل تشغيله؛ لكن التحديثات الجديدة تتطلب metadata سارية.
- Prepare ثم verify تحت قفل trust، syntax PHP/PowerShell وread-only health للمرشح قبل commit، ثم re-authorize exact catalog وملفات المرشح تحت trust قفل، استبدال pointer ذري. قبل commit، interrupted pointer يستعيد السابق (candidate لا يطبق)، بعد commit يثبت الجيل الأحدث بعد recheck، لا downgrade تلقائي. حالات غير معروفة تفشل مغلقة للمدير مع عدم تعديل قاعدة POS. لا تشتمل حزمة selector على ملفات app أو LAN أو DB.

## أوامر الإدارة

Launcher يوفر Status وCheck (عند عدم وجود بوابة يقول غير متصلة، لا يدّعي توفر/غياب تحديثات online)، Inspect غير موثوق، Import من USB بعد تحقق فعلي ونسخ إلى delivery-cache محمي وإعادة التحقق، Apply (المحرك POS-49)، Recover/ResumeLan، Backup وScheduleBackup، ManagerUpdate وRecoverManager، RemoveLab المقيد، Initialize لأول مرة فقط. Download online مؤجل POS-51/52؛ لا يحتاج صاحب العمل حساب GitHub؛ ما زالت واجهة عربية رسومية في POS-54.

النسخ المجدول الجديد يستدعي launcher الثابت لا نسخة manager قديمة. النسخة الاحتياطية المشفرة تشمل bootstrap وmanager active وdescriptor، ولا تعيد trust high-water قديم تلقائيًا. تغيير مدير بحد ذاته لا يوقف المبيعات أو يغير runtime/DB/TLS.

## الاختبارات الأولية

محليًا 18 حالة: build allowlist، رفض fingerprint غير مطابق، bootstrap 1 ثم 2، مقاومة replay/فساد ZIP/تعديل المرشح أو المدير committed، رفض commit دون health proof، تعافي قبل pointer switch وبعده، عدم تغيير DB/runtime/TLS. بناء حقيقي 40 ملفًا بحجم ~100.7KB (حزمة مدير غير موقعة؛ لا تضم التطبيق أو Apache/PHP/MariaDB؛ تعتمد البايتات الدقيقة على المصدر/نسخة الضغط). أُعيد قبول 84 trust و27 حزمة app و19 plan و17 backup. مختبر Windows القادم يثبت fresh installer مع root pin وحزمة manager v1، رفض app يتطلب v2، فشل manager متضرر، استرداد تعمد interruption، تحديث manager v2 دون restart أو تغيير حالة app/env/runtime، استيراد app ثم تطبيقه باستخدام نفس launcher، scheduled backup under SYSTEM ثم إزالة المختبر وحده. حزمة الاختبار موقعة بمفاتيح Beta disposable فقط وتُحذف. لا إغلاق قبل النتائج الفعلية.


## القبول النهائي — 25 ديسمبر 2026

- مصدر القبول: `9ed0562857a70b4a0de6ebebec3ab0e9f68f2b78`.
- [Windows native lab — نجاح كامل](https://github.com/e-proo/pos/actions/runs/51688229042/job/159779988113): مختبران مستقلان، regression حزم وتحديثات POS-48/49 والنسخ المشفر والاستعادة 82 جدولًا و4 triggers، رفض البيع أثناء الصيانة/التحديث أثناء وردية مفتوحة وفق اختبارات المسار، ثم بيع فعلي بعد التحديث (200 نقدًا، مخزون 5→4) وفشل مرشح مع بقاء البيع. التثبيت الثاني يثبت مدير Beta v1 مستقلًا، يرفض تطبيقًا يحتاج v2، يرفض مديرًا تالفًا، يتعافى من تحضير متقطع دون تغيير v1، ثم يطبق v2 مع بقاء التطبيق وقاعدة البيانات وruntime وservice PIDs، ويطبق التطبيق الذي يتطلب v2 عبر المشغّل نفسه. النسخ المجدول يتبع المدير الجديد؛ إزالة المختبر نجحت وApache غير التابع بقي سليمًا.
- [Foundation Windows/Linux](https://github.com/e-proo/pos/actions/runs/51688229001)، [Lint](https://github.com/e-proo/pos/actions/runs/51688228995)، [Build](https://github.com/e-proo/pos/actions/runs/51688229017) نجحت. [PHPUnit 16/16](https://github.com/e-proo/pos/actions/runs/51685762098) و[Style](https://github.com/e-proo/pos/actions/runs/51685762134) نجحت على `dce18f066127283a99692d95743e0fc632f0fae8`؛ التصحيح الأخير PowerShell فقط.
- الإخفاق السابق كان في الإزالة النهائية بعد نجاح مدير الصيانة: Windows scheduled action غير Exec لا يملك Arguments. التصحيح يتحقق من وجود خصائص action قبل قراءتها، مع الإبقاء على منع المهام غير المتوقعة المرتبطة بالجذر والهوية الدقيقة لمهمة POS. إعادة المختبر بالكامل ناجحة.
- لا اعتماد تجاري أو مفاتيح إنتاج أو نشر لعملاء. الاتصال والتنزيل من البوابة POS-51/52، اعتماد الناشر POS-53، تجربة المالك POS-54، قبول ميداني POS-56.
