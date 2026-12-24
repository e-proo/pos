# POS-46 — خط أساس الجودة قبل منظومة التحديث الإنتاجية

**الحالة:** معالجة الأسباب جارية؛ الإغلاق بعد CI الإلزامي على commit الإصلاح وأدلة المختبر. لا نشر تجاري أو تغيير قاعدة عميل.

## الفحص المرجعي

- الفرع `pos/development`؛ خط أساس `329e1cc257b0ad0324c8ebf857ec416c45216c16`. خطة [POS-45–56](POS-PRODUCTION-UPDATE-PLAN.md).
- [Native Windows 51663565126](https://github.com/e-proo/pos/actions/runs/51663565126) و[foundation 51663564939](https://github.com/e-proo/pos/actions/runs/51663564939) ناجحان قبل هذه المعالجة. مثبت المستخدم بلغ ready_local_only؛ قبول جهاز العميل والطابعة/LAN والسرعة الفعلية لا يزال منفصلًا.
- [PHPUnit 51661544444](https://github.com/e-proo/pos/actions/runs/51661544444): ثمانية مسارات MariaDB 10.6/10.11 ناجحة، وثمانية MySQL 8.0/8.4 فاشلة. في سجل [PHP 8.4/MySQL 8.0](https://github.com/e-proo/pos/actions/runs/51661544444/job/159691744185) تبدأ المشكلة عند CREATE TRIGGER في InventoryDeficitPeriods، لأن MySQL يستخدم binary log افتراضيًا ويتطلب صلاحية إضافية. فشل DDL لا يتراجع كمعاملة، فتتكرر رسالة الجدول الموجود بدل السبب الأصلي (624 خطأ متسلسل). MySQL 8.4 أظهر نفس التتابع.
- [PHP Linting 51661544422](https://github.com/e-proo/pos/actions/runs/51661544422) نجح lint 8.2–8.5 وفشل Rector بسبب 10 أسطر PHPDoc غير مستخدمة في ثلاث واجهات (لا تغيير في منطق البيع).
- [Build and Release 51661544508](https://github.com/e-proo/pos/actions/runs/51661544508) نجح توليد الأصول والأرشيفات؛ أخفق تسجيل Docker Hub لأن بيانات نشر Registry غير موجودة.
- PHP-CS-Fixer full dry-run محلي (PHP 8.4.29؛ قاعدة source أعلاه) وجد **1264 من 2499** ملفًا فيه ملاحظات قديمة. بعض اقتراحاته تتضمن تغيير equality إلى strict equality، لذلك إصلاح آلاف الملفات دفعة واحدة خطر على الحسابات والواجهة. هذا دين قديم حقيقي، لا يعتبر التنسيق الكامل ناجحًا.

## الإصلاح المختار

1. **CI فقط**: تشغيل MySQL/MariaDB الاختباري المنفرد على loopback و`--skip-log-bin` ليطابق طبيعة تثبيت POS المحلي. فحص `@@GLOBAL.log_bin`، رفض global permissions غير USAGE، ثم اختبار فعلي لإنشاء مشغل وتنفيذه ومسحه بحساب schema-scoped قبل تشغيل أي migration. لا SUPER، لا تغيير log_bin_trust_function_creators، ولا تعديل إعداد قاعدة حقيقية أو migration تاريخية أو حذف جدول مالي. خوادم replication/binary logging الخارجية يلزمها تهيئة مشغلات موثوقة من مسؤول DB وفق سياستها؛ لا إرشاد لتعطيل binlog لقاعدة عمل. راجع [MySQL stored program binary logging](https://dev.mysql.com/doc/refman/8.4/en/stored-programs-logging.html) و[MySQL binary log](https://dev.mysql.com/doc/refman/8.0/en/binary-log.html). النمط الإنتاجي الأول الحالي MariaDB native مستقل؛ دعم النسخ المتماثلة غير مُعتمد.
2. إزالة PHPDoc غير المستخدم الذي حدده Rector، دون تعديل HTML/JS/SQL أو قواعد العمل. 
3. فصل CI Docker build validation عن نشر registry: بناء image محلي في CI دون push أو أسرار، لا نشر من source push. legacy preview مسودة بطلب صريح فقط؛ tag release يبقى مسودة منفصلة وغير صالحة كحزمة POS تجارية موقعة. نشر/ربط staging القديم محجوب افتراضيًا بواسطة opt-in `POS_ENABLE_LEGACY_DOCKER_DEPLOY`، لا يتم تفعيله في هذه المرحلة. لا GitHub أو Docker Secrets أو نشر فعلي.
4. Coding Standards يثبت Composer lock بدل update عشوائي. نحفظ التقرير الكامل للتنسيق المرجعي وللحالي لكل PHP version. نستخدم baseline commit ثابتًا ونقارن التغييرات التي يقترحها fixer لكل ملف؛ لا نزيد الدين أو نسمح بملاحظات جديدة، ونعرض العدد القديم في artifact منفصل. لا نغير قواعد fixer أو نتجاهل فشل تشغيله أو JSON ناقص. معالجة الدين القديم تدريجية ولها أثر مستقل وتحتاج اختبارات عند تغيير قواعد سلوكية. لا ندعي zero style findings. يثبت اختبار وحدات للمقارن رفض الزيادة/الملف الجديد والـreport الفاسد، وقبول نفس الملاحظات أو نقصها. Baseline ref لا يتحرك لمجرد إخضرار CI.
5. تضمين تغييرات اختبار قاعدة البيانات ومخططها وتبعيات Composer ضمن trigger native Windows لتأكيد exact-head عند هذه المرحلة. مسار إعداد قاعدة بيانات أصلية/تحديث/استعادة/إزالة يبقى معزولًا.

## معايير الانتقال

- PHP matrix كل محرك/نسخة، trigger preflight، PHP lint وRector، coding style regression مع إظهار debt count الفعلي، frontend build وDocker validation بلا نشر، Windows native وfoundation.
- فحص التوافق والتهديدات والقياسات في [الخطة الرئيسية](POS-PRODUCTION-UPDATE-PLAN.md)، وتوثيق ميزانية مساحة/زمن التحديث لكل مرحلة لاحقة دون وعود غير مجربة.
- إذا ظهر فشل جديد من MySQL أو Docker build نفسه أو فحص التنسيق، نصلح السبب أو نوثق عدم دعم مسار محدد بقرار مستقل؛ لا نعطي قبولًا ميدانيًا من CI. لا مفتاح ناشر إنتاجي قبل POS-47.

## اختبارات محلية أولية (قبل CI)

- اختبار مقارن ملاحظات PHP-CS-Fixer: أربع حالات ناجحة؛ تحقق من تقرير baseline/after للواجهات الثلاث ولا مقترحات جديدة.
- YAML وبناء shell syntax للـworkflows المعنية، وPHP lint للواجهات الثلاث ناجحة في بيئة الاختبار.
- سجل CI النهائي والنتائج المقاسة تضاف بعد اختبار نفس commit؛ لا تقدم حالة pending على أنها success.
