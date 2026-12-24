# POS-49 — تطبيق تحديث التطبيق والاسترداد

**حالة العمل:** الدفعة الأولى للتكامل في مختبر Windows معزول؛ لا اعتماد نهائي ولا نشر ولا مفاتيح إنتاج. المرحلة السابقة POS-48 وقّعت وتحققت وجهزت المرشح دون تنشيط. هذه المرحلة تربط تلك النواة بمحرك الصيانة الحالي دون استبداله. تثبيت ثقة إنتاجية ومدير الصيانة الدائم في POS-50، بوابة التوزيع لاحقًا.

## مسارات التنفيذ

- ملف descriptor محلي محمي `control/update-trust.json` يربط anchor مستقلة وdomain وإصدارات المدير والـruntime وschema الابتدائي ومجلدي trust/candidates. لا يستخدم anchor أو compatibility من التحميل. سياق الإصدار المثبت من installed.json وschema من سجل ترحيلات قاعدة البيانات الفعلية. إذا descriptor موجود لا fallback لمفتاح v1؛ حفظ القديم فقط للتثبيت التجريبي السابق. لا تقوم أداة التحديث بإنشاء descriptor أو تغيير مفتاح الثقة.
- `PosApplicationPlan`: يجهز الحزمة عبر POS-48، يربط catalog/package hashes ويعيد تحقق الحزمة قبل الصيانة وبعد probe. Fast يتطلب signed migration=none وschema مساوية و**تطابق بصمات app/Config وapp/Database/Migrations وcomposer.lock وpublic/.htaccess وspark و.env.example**. عند اختلاف العقد يرفض ولا يقرر إجراء migration من تلقاء نفسه.
- المحرك `Update-PosWindows.ps1` يحافظ على قفل الصيانة ورفض الوردية المفتوحة، يتحقق من المساحة واسترداد backup، clones قاعدة منفصلة لفحص المرشح. وضع fast لا يشغل migrations ولا يغير قاعدة المحل أو حساب runtime الخاص بها؛ probe على clone، قفل الحسابات الخاصة بالـclone، ثم نشر التطبيق مع نفس DB. الحسابات والبيانات الأصلية لا تُقفل في fast. وضع comprehensive يشغل ترحيلات المرشح فقط ويتحقق من schema signed target وأرصدة كل الجداول الحالية المحمية؛ ترحيل يغير بيانات/جداول محمية يحتاج مصالحة صريحة ولا يمر افتراضيًا. الاختبار الأول يثبت additive migration إلى جدول جديد فقط. لم يُقَس زمن التوقف الحقيقي بعد.
- المرشح يحتفظ بقوالب قابلة للكتابة الأصلية الموقعة قبل migration/probe؛ تستخدم نسخًا معزولة للفحص، ثم يستعيد البايتات الموقعة ويعاود التحقق قبل ربط writable/media الحقيقيين. لا Web service يكتب التطبيق. journal يعرف fast (DB الأصلية + probe منفصل) أو comprehensive (DB المرشحة)؛ لا رجوع تلقائي بعد commit، حتی fast.
- النسخ الكامل يقبل markers الجديدة من حزمة POS-48 ويحتفظ بالdescriptor داخل النسخة المشفرة؛ **لا إعادة نصب trust high-water القديم من backup**. الاسترداد المستقل للنواة يحتاج سلسلة موثوقة جديدة/حديثة وفق POS-47/50.
- واجهة `Update-PosApplication.ps1` الجديدة: تفحص الحزمة قبل إيقاف الشبكة، تسجل استمرار LAN ذريًا مع hash للـCA/cert/key والـIP/port/CIDR، تستخدم معاملات تعطيل/إعادة تمكين LAN الموجودة وإعدادات الجيل الجديد مع نفس الشهادة. عند الانقطاع تبقى continuation وتستأنف بعد استرداد journal، لا فتح أثناء gate أو تبديل للشهادة/إنشاء ثقة جديدة. Guard يرفض تغيير endpoint أو الشهادة أو downgrade. محرك apply الأساسي يبقى local-only عمدًا، ومركز الصيانة يستدعي wrapper. الاختبار الميداني على جهاز المحل والجوال ليس منفذًا.

## قبول الدفعة الأولى

محليًا 19 حالة لاختيار المسار وتحديد schema والجورنال (رفض عقد مختلف، منع تخطي backup، مسار fast/probe مستقل، رفض downgrade/rollback بعد commit) و21 حالة للجورنال القديم و17 حالة backup القديمة. CI المقرر يجري fast/full signed end-to-end على نفس تثبيت Windows التجريبي بعد إثبات baseline v1: fake Beta keys في الذاكرة، رفض التحديث أثناء وردية فعلية مفتوحة ثم إغلاقها، signed fast seq3، schema additive seq4، عملية بيع HTTP فعلية بعد commit ومطابقة الوردية، فشل probe متعمد seq5 والعودة إلى seq4 مع حفظ عملية البيع، ثم SYSTEM backup. جميع تغييرات مصدر fixture مؤقتة وتستعاد قبل نشر artifacts، ولا تصدر مفاتيح خاصة أو حزم الاختبار المكسورة. يلزم فحص نتائج exact SHA وعدم إغلاق المرحلة قبل استكمال LAN وغيرها من شروط القبول.


## نتيجة القبول الهندسي النهائي — 25 ديسمبر 2026

**PASS — exact head `dda21ae3e628eedc91a302b25b143ac2be4cf866` على pos/development.** جميع مسارات CI الستة ناجحة.

| فحص | النتيجة والدليل |
|---|---|
| [Foundation Windows + Ubuntu](https://github.com/e-proo/pos/actions/runs/51682785546) | نجحت 19 حالة plan الجديدة، 21 journal، 17 backup، واختبارات POS-47/48 والـLAN المرجعية؛ Windows اجتاز same-certificate continuation guard (رفض تغيير CA/port/downgrade). |
| [Native Windows job](https://github.com/e-proo/pos/actions/runs/51682785491/job/159762018255) | رفض تحديث أثناء وردية حقيقية مفتوحة، ثم إغلاقها. signed fast seq3 احتفظ بقاعدة المحل الفعلية والجداول المحمية؛ signed comprehensive seq4 نفذ additive schema migration في قاعدة مرشحة منفصلة مع حفظ البيانات والأصل؛ بيع HTTP فعلي بعد commit: عملية واحدة، نقدي 200، مخزون 5→4، إقفال وردية متطابقة؛ signed seq5 failure مع استرداد seq4 وبقاء البيع والـruntime. |
| [Native regressions](https://github.com/e-proo/pos/actions/runs/51682785491) | التثبيت القديم، حماية Apache غير المرتبط، POS-48 staging، backup واستعادة مستقلة 82 جدولًا غير session و4 triggers والوسائط، rollback قبل commit، scheduled backup under SYSTEM من الجيل v2، إزالة المختبر فقط دون تغيير خدمة Apache الأخرى. |
| [PHPUnit](https://github.com/e-proo/pos/actions/runs/51682785512) | 16/16؛ PHP 8.2–8.5 × MySQL 8.0/8.4 وMariaDB 10.6/10.11. |
| [Lint/Rector](https://github.com/e-proo/pos/actions/runs/51682785580)، [Style](https://github.com/e-proo/pos/actions/runs/51682785483)، [Build](https://github.com/e-proo/pos/actions/runs/51682785474) | كلها success؛ لا نشر تجاري أو registry push. |

زمن المختبر: يظهر log من رفض الوردية إلى نجاح fast خلال ~52 ثانية (يشمل إغلاق الوردية والتجهيز والتحقق؛ ليس زمن انقطاع الخدمة وحده)، ومن fast إلى نجاح comprehensive ~61 ثانية. القيم المقاسة بساعة Stopwatch للعملية الكاملة في `pos49-evidence.json` ضمن [artifact المختبر](https://github.com/e-proo/pos/actions/runs/51682785491/artifacts/17808795269)؛ لا يُوعد بزمن مطابق على جهاز متجر أو مع قاعدة كبيرة. كل اختبارات التحديثات تستخدم مفاتيح Beta-lab مؤقتة وبيانات اصطناعية فقط.

**إصلاح فعلي:** [المحاولة السابقة](https://github.com/e-proo/pos/actions/runs/51681168619/job/159756693801) اجتازت fast/full/البيع/التراجع/النسخ، لكن أداة Remove-PosLab رفضت تسمية إصدار Beta التجريبية لعدم وجود token lab الصريح. الإصلاح جعل أسماء fixture تحمل beta-lab ويمنع الإزالة عند انتظار LAN continuation؛ لم يتم تخفيف حماية أداة الإزالة. إعادة CI exact اجتازت الإزالة أيضًا.

**حدود القبول:** التطبيق الفعلي اختُبر على Windows Server hosted عبر localhost. ضوابط استئناف LAN اختُبرت هندسيًا مع آلية LAN الموجودة وفحوص شهادة وتكوين ورفض التغيير، ولم يتم اختبار تحديث على شبكة متجر حقيقية أو هاتف فعلي؛ قبول الميدان POS-56. استرداد بعد انقطاع كهرباء حقيقي غير مختبر ميدانيًا؛ الانتقالات والجورنال والاسترداد قبل commit مختبرة. ترحيلات تغير بيانات/جداول محمية لا تُقبل دون مصالحة مدققة؛ الاختبار الحالي additive migration. لا مفتاح إنتاج أو تغيير تثبيت العميل القديم أو نشر تجاري. المرحلة التالية POS-50 لمدير دائم وتحديث مستقل له.
