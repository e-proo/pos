# POS-46 — خط أساس الجودة قبل منظومة التحديث الإنتاجية

**الحالة:** القبول الهندسي لبوابات POS-46 نجح على commit الإصلاح `651d03652b6bfc86afe0293764389218e814274f` في 25 ديسمبر 2026، مع بقاء القبول الميداني وPOS-44 منفصلين. لا نشر تجاري أو تغيير قاعدة عميل.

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
- Rector dry-run بالكامل نجح محليًا على PHP 8.4.29. النتائج التالية تحققت أيضًا على نفس commit في CI.


## القبول النهائي في GitHub CI — 25 ديسمبر 2026، 00:40 تقريبًا بتوقيت اليمن

جميع التشغيلات أدناه على commit الإصلاح `651d03652b6bfc86afe0293764389218e814274f`، لا مجرد نجاح قديم على رأس مختلف.

| بوابة | النتيجة |
|---|---|
| [PHPUnit 51670404281](https://github.com/e-proo/pos/actions/runs/51670404281) | **16/16** على PHP 8.2–8.5 × MySQL 8.0/8.4 وMariaDB 10.6/10.11؛ كل job شغّل 8,210 اختبارًا؛ 131,360 تشغيل اختبار عبر المصفوفة (ليست اختبارات فريدة)، 216,474 assertions مجمعة. لا Errors/Failures؛ تحذير PHPUnit Deprecation واحد في كل job غير حاجب. |
| [PHP Lint/Rector 51670404294](https://github.com/e-proo/pos/actions/runs/51670404294) | 5/5 jobs: lint PHP 8.2/8.3/8.4/8.5 وRector. |
| [Coding Standards 51670404365](https://github.com/e-proo/pos/actions/runs/51670404365) | 4/4 PHP versions؛ baseline_files_with_findings = current_files_with_findings = 1264؛ new_or_worsened_files فارغ. تقارير كاملة متاحة في artifacts؛ لا ندّعي إزالة الدين القديم. |
| [Build and Release 51670404319](https://github.com/e-proo/pos/actions/runs/51670404319) | Build وDocker validation ناجحان، بدون نشر registry؛ legacy preview/official draft متخطيان كما هو مقصود (ليس إصدارًا منشورًا). |
| [Windows native 51670404275](https://github.com/e-proo/pos/actions/runs/51670404275) | بناء الأصول، تجميع الحزمة الموقعة المختبرية، تثبيت الخدمات، عزل Apache آخر، تحديث side-by-side، النسخ المشفر، استعادة مستقلة، تراجع مرشح فاشل، مهمة backup تحت SYSTEM، إزالة المختبر دون مساس بfixture الآخر؛ كل الخطوات ناجحة. |

### تفاصيل مصفوفة قواعد البيانات

| البيئة | الاختبارات | التأكيدات | فحص المشغل بصلاحيات محدودة |
|---|---:|---:|---|
| [PHP 8.2 / mysql:8.4 Tests](https://github.com/e-proo/pos/actions/runs/51670404281/job/159721111677) | 8210 | 13543 | نجح |
| [PHP 8.3 / mysql:8.0 Tests](https://github.com/e-proo/pos/actions/runs/51670404281/job/159721111911) | 8210 | 13529 | نجح |
| [PHP 8.4 / mysql:8.0 Tests](https://github.com/e-proo/pos/actions/runs/51670404281/job/159721111925) | 8210 | 13524 | نجح |
| [PHP 8.2 / mariadb:10.11 Tests](https://github.com/e-proo/pos/actions/runs/51670404281/job/159721111932) | 8210 | 13529 | نجح |
| [PHP 8.3 / mariadb:10.11 Tests](https://github.com/e-proo/pos/actions/runs/51670404281/job/159721111933) | 8210 | 13519 | نجح |
| [PHP 8.4 / mysql:8.4 Tests](https://github.com/e-proo/pos/actions/runs/51670404281/job/159721111990) | 8210 | 13525 | نجح |
| [PHP 8.5 / mysql:8.0 Tests](https://github.com/e-proo/pos/actions/runs/51670404281/job/159721112003) | 8210 | 13529 | نجح |
| [PHP 8.4 / mariadb:10.6 Tests](https://github.com/e-proo/pos/actions/runs/51670404281/job/159721112027) | 8210 | 13534 | نجح |
| [PHP 8.3 / mariadb:10.6 Tests](https://github.com/e-proo/pos/actions/runs/51670404281/job/159721112062) | 8210 | 13525 | نجح |
| [PHP 8.2 / mariadb:10.6 Tests](https://github.com/e-proo/pos/actions/runs/51670404281/job/159721112086) | 8210 | 13521 | نجح |
| [PHP 8.5 / mariadb:10.6 Tests](https://github.com/e-proo/pos/actions/runs/51670404281/job/159721112108) | 8210 | 13522 | نجح |
| [PHP 8.5 / mysql:8.4 Tests](https://github.com/e-proo/pos/actions/runs/51670404281/job/159721112128) | 8210 | 13542 | نجح |
| [PHP 8.2 / mysql:8.0 Tests](https://github.com/e-proo/pos/actions/runs/51670404281/job/159721112151) | 8210 | 13532 | نجح |
| [PHP 8.5 / mariadb:10.11 Tests](https://github.com/e-proo/pos/actions/runs/51670404281/job/159721112185) | 8210 | 13540 | نجح |
| [PHP 8.3 / mysql:8.4 Tests](https://github.com/e-proo/pos/actions/runs/51670404281/job/159721112195) | 8210 | 13532 | نجح |
| [PHP 8.4 / mariadb:10.11 Tests](https://github.com/e-proo/pos/actions/runs/51670404281/job/159721112206) | 8210 | 13528 | نجح |

### قرار الإغلاق الهندسي

أُعيدت بوابات الاختبار والتجميع إلى النجاح دون صلاحية SUPER، دون تعطيل فحوص المخزون، ودون حذف بيانات أو دفع صورة Docker. ما يزال أسلوب التنسيق القديم دينًا منفصلًا موثقًا؛ يسجل gate أي زيادة. هذه النتيجة تثبت جاهزية **خط أساس التطوير** للانتقال إلى POS-47، وليست إذنًا للتسليم التجاري أو ادعاء قبول أجهزة Windows 10/11 الفعلية. المختبر استعمل مفتاح نشر مؤقتًا ولم يُنشر تحديث لعميل. القبول الميداني، مفاتيح الناشر الدائمة، والبوابة الخاصة تبقى مراحل منفصلة.\n
## إصلاح استقرار فحص التنسيق — 31 ديسمبر 2026 (POS-77)

في [Coding Standards 52891606337](https://github.com/e-proo/pos/actions/runs/52891606337) نجح PHP 8.2/8.3 وفشل 8.4/8.5 في مطابقة مسافات المحاذاة المقترحة على ملفات لم يغيرها POS-77. إعادة تحليل الملف بمفرده أظهرت أن المقترحات تتغير وفق حالة محاذاة العمليات داخل PHP-CS-Fixer عند فحص مجموعة ملفات؛ حتى الشيفرة المطابقة قد تحصل على عدد مسافات مختلف. لا نطبق إصلاحات آلية واسعة على ملفات المحاسبة لهذه المشكلة.

يستمر الفحص الكامل والمقارنة الدقيقة مع نفس baseline، ونفس Composer/vendor وقواعد PHP-CS-Fixer. عند ظهور زيادة فقط، يعاد فحص الملف الموجود في المرجع والحالي كلٌ في عملية مستقلة، دون cache أو مشاركة حالة محاذاة. نقارن كل أسطر التغيير المقترحة بنفس المقارن الأصلي؛ الزيادة الحقيقية، الملف الجديد المخالف، اختلاف القواعد/المكتبات، أو فشل الفحص تبقى حاجبة. نحتفظ بالتقريرين الكاملين، والزيادات الأولية، والتقريرين المنفصلين لكل ملف ونتيجة المقارنة في artifact. لا يتم تجاهل محاذاة الأسطر أو تحريك baseline ولا تعديل ملفات التطبيق.

التحقق المحلي: اختبار المقارن الموسع (10 حالات، بينها فحص فعلي لملف أدخلنا فيه خطأ تنسيق ووجب رفضه)، وإعادة تحليل تقارير POS-77 التي فشلت محليًا تحت PHP 8.4.29، أكدت أن كل الزيادات الظاهرية لا تتكرر في الفحص المستقل؛ الخطأ المصطنع ما زال يمنع النجاح. التحقق على مصفوفة GitHub 8.2–8.5 مستقل.
