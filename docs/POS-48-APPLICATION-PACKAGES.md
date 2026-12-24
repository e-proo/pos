# POS-48 — حزمة تحديث التطبيق المستقلة

**الهدف:** تنزيل التطبيق فقط (حزمة كاملة مضغوطة في البداية، لا delta)، دون تنزيل أو تثبيت Apache/PHP/MariaDB/VC++ مجددًا. فصل بناء المخرجات عن توقيع الناشر واعتمادها قبل إتاحتها. لا بيانات محاسبية، لا ملف .env فعلي، لا مفاتيح إنتاج، ولا نشر تجاري.

## 1. أنواع الحزم وحدود المرحلة

| النوع | الدور |
|---|---|
| Bootstrap installer | التثبيت الجديد فقط، يدعم بيئة التشغيل المرفقة الحالية. |
| Application | ZIP مستقل من app/vendor/public والأصول المحلية وملفات الجذر اللازمة وقوالب writable المحصورة (مثل CSV استيراد العملاء الفارغ، لا writable فعلي). |
| Manager | مستقل، يتطلب validator وbootstrap مستقلين في POS-50. |
| Runtime component | مستقل، يتطلب validator وسياسة توافق/تحديث في POS-55. |
| Combined | مخطط فقط عند توافق موثق؛ لا السماح بتثبيت الأنواع غير المدعومة عن طريق hash-only. |

POS-48 **يجهز ويفحص ويستورد إلى مرشح غير نشط**. POS-49 يدمج apply journal والنسخ الاحتياطي وفتح/إقفال الصيانة والتراجع؛ POS-50 يثبت المدير الدائم ومخزن ثقة Beta/Stable. لا نستبدل ثقة المختبر القديمة ولا نعتبر تشغيل أداة الاختبار على تثبيت Windows الحالي ترقية حقيقية أو ترخيصًا لتوزيع مفاتيح Beta.

## 2. خط البناء والنشر

من checkout نظيف للـcommit المحدد: Composer locked no-dev، npm ci، npm run build (الأصول المرقعة والخطوط محلية)، اختبارات القبول وقاعدة بيانات CI المعزولة. بناء `PosApplicationPackage::build` لا يحتاج مفتاح توقيع. مصدر الوقت هو commit epoch من Git، الملفات مرتبة، ضغط DEFLATE ثابت وmtime موحد، سجل file manifest يحوي حجم وبصمة كل ملف. نفس inputs وPHP/libzip ينتجان نفس ZIP وmanifest/SBOM/receipt، حتى لو تغير mtime للملف المحلي. صيغة ZIP لا تعد وعدًا بأن نسخ libzip مختلفة أو بناء JS مختلف البايتات تنتج hash واحدًا. يقارن الناشر **البايتات المختبرة** وليس إصدار Git فقط.

- `release.zip` + `manifest.json`: غير موقعين بعد التجميع، مع فحص مسار Windows وعدد/حجم الملفات/التجزئات وZIP stream والتحقق من المدخلات قبل نشر مجلد البناء ذريًا.
- `sbom.cdx.json`: CycloneDX 1.5، قائمة Composer runtime من lock ومقارنتها باسم/نسخة/reference مع installed.json، قائمة npm lock incl. build dependencies مع scope موضح. مراجعة الرخص الناقصة من package.json وLICENSE المثبتين، hash للnotice؛ امتثال إعادة توزيع تجاري يتطلب مراجعة الناشر الفعلية، لا يثبته مجرد SBOM.
- `build-evidence.json`: source SHA وepoch ونسخة PHP/libzip وحجم/hash للـZIP وfile manifest وSBOM وlockfiles؛ نتيجة conservative scan للملفات ومفاتيح PEM/Tokens المعروفة، لا يثبت غياب كل السرائر؛ النشر يتطلب source review منفصلة. مسار الحزمة يحظر قواعد البيانات والبيانات والـruntime binaries والنسخ الاحتياطية والـprivate key formats؛ SQL migrations الموثقة فقط. لا يضم node_modules أو tools أو installer.
- تدقيق Composer/no-dev وnpm/production؛ التنبيهات version-only المحددة لـBootstrap 3.4.1 (GHSA-vxmc-5x29-h64v وGHSA-q58r-hwc8-rm9j) تُذكر صراحة مع فحص backports المبنية، أي تنبيه آخر/أشد يوقف قبول البناء؛ لا يُخفى أو يلغى تنبيه dependency scanner. [معالجة Bootstrap السابقة](POS-BOOTSTRAP-SECURITY.md).
- `compose` يربط approval record canonical exact بالشيفرة وZIP/manifest/SBOM/build evidence وينتج package metadata **غير موقع**. هوية المراجع/قرار الموافقة الفعلية ونشر signed catalog immutable في POS-53؛ لا اعتبار build receipt موافقة. توقيع offline من أداة POS-47 بعد الاعتماد، catalog signer مستقل. الحزمة الرسمية للتحميل/USB تتكون من أربعة ملفات فقط `release.zip`, `manifest.json`, `package.json` (signed envelope), `catalog.json` (signed envelope). SBOM/approval/evidence تحفظ لدى الناشر، لا تتضمن مفاتيح خاصة. Public وprivate نفس التحقق.

## 3. واجهة CLI للفني/المدير القادم

الأمثلة للبيئة المعزولة أو محطة البناء، وليست أوامر تهيئة جهاز محل. لا تثبيت عبر هذه الأدوات.

```text
php tools/deployment/pos-application-package.php build COMPILED_SOURCE VERSION COMMIT SEQUENCE OUTPUT SOURCE_DATE_EPOCH
php tools/deployment/pos-application-package.php compose BUILD_FOLDER CANONICAL_APPROVAL_RECORD
php tools/deployment/pos-application-package.php catalog-entry PACKAGE_ENVELOPE
php tools/deployment/pos-application-package.php inspect DELIVERY_FOLDER
php tools/deployment/pos-application-package.php verify TRUST_DIR INDEPENDENT_ROOT_SHA256 PROTECTED_INSTALLED_CONTEXT DELIVERY_FOLDER
php tools/deployment/pos-application-package.php stage TRUST_DIR INDEPENDENT_ROOT_SHA256 PROTECTED_INSTALLED_CONTEXT DELIVERY_FOLDER PROTECTED_CANDIDATE_DIR
php tools/deployment/pos-application-package.php recheck TRUST_DIR INDEPENDENT_ROOT_SHA256 PROTECTED_INSTALLED_CONTEXT CURRENT_CATALOG PACKAGE_ENVELOPE PROTECTED_CANDIDATE_DIR
```

Compose/catalog-entry فقط مخرجات canonical بلا دلالة اعتماد أو توقيع في حد ذاتهما؛ توقيع exact payload عبر CLI POS-47 على محطة الناشر. Inspect يعرض الهوية والحجم غير الموثوقين ويكشف فساد ZIP؛ **trusted=false**. Verify وStage يقرآن bundle بأسماء محددة ولا ينفذان أي ملفات منه، ويتحققان من role/root/catalog/version/expiry/compatibility/anti-replay في قفل TrustStore، ثم البايتات وZIP وmanifest قبل نشر candidate. رفض التوقيع الخاطئ وخلط manifest/catalog وZIP slip/links/collision والملفات الزائدة والمفقودة والحد الأقصى للتوسيع؛ رفض التلاعب ببيانات المرشح مباشرة عند recheck. لا تعديل installed sequence أو خدمة أو قاعدة أو runtime، ولا legacy signature marker كي لا يتم اختلاط المرشح مع مسار PosRelease v1.

مدير التشغيل يجب أن يوفر **مجلدات محلية admin/SYSTEM فقط منفصلة، غير قابلة للكتابة بواسطة web service، ويفحص reparse points لجميع المسارات، ويحصل على anchor مستقل وسياق تثبيت محمي من حالته لا من USB**. CLI منخفض المستوى لا يصلح كواجهة عامة ولا يتخذ خيارات الصلاحيات ذاتيًا؛ POS-50 يضيف هذه الحدود الفعلية. POS-49 يكرر recheck فور apply تحت قفل الصيانة ويفصل ملفات المشتريات/Sales المشتركة. انقطاع أثناء كتابة الـcheckpoint يمكن أن يترك مرشحًا غير نشط، لكن لا يتم تفعيله؛ لا يجوز فتحه من المسار القديم؛ استعادة ثقة fail-closed، لا rollback تلقائي للـhigh-water. إذا قُبل catalog أحدث تُرفض المرشحات القديمة حتى لو بقيت الملفات في cache.

## 4. القبول المحلي الأولي

- 27 حالة مستقلة: compiler بلا مفتاح، عدم تجاوز قفل الإنتاج، استبعاد البيانات والـruntime، رفض مفاتيح/أسرار، نفس-input reproducibility، SBOM، رفض موافقة مختلفة أو USB زائد وتلف ZIP دون high-water advance، رفض ZIP موقعة تحتوي symlink، رفض تبديل ملف مرشح، منع إعادة إدخال إصدار قديم، مرشحان بنفس root Beta ولا تنشيط. اختبار CLI عبر subprocess.
- 84 اختبار trust POS-47 و27 PosRelease v1 نجحا سابقًا مع إعادة اختبار أساسية.
- بناء حقيقي Linux/PHP 8.4.29 من الشيفرة `2f37882` قبل إضافة أدوات POS-48 (لم تتغير ملفات التطبيق أو lockfiles في هذه المرحلة): 4,658 ملفًا، 168 font files و47 CSS/1120 font refs؛ حزمة **17,418,174 bytes** (~17.4 MB مقابل 204,415,156 bytes للحزمة التجريبية الكاملة، تخفيض ~91.5%). هذه ليست حزمة معتمدة أو signed production.
- تدقيق محلي Composer 0 advisories، npm moderate alerts المعروفة المذكورة أعلاه فقط، فحص backports نجح. الرخص الأربع الغائبة من npm lock عُثر على notice فيها محليًا: chartist-plugin-axistitle MIT، chartist-plugin-barlabels/pointlabels WTFPL، png-js MIT. لا تصريح قانوني بإعادة توزيع النظام.
- CI القادم يختبر على Ubuntu/Windows، ويجهز حزمتين بتسلسل 2 و3 بنفس commit fixture داخل تثبيت Windows الحقيقي المعزول (نفس الـBeta fixture root؛ لا استبدال لمفتاح المختبر الحالي). يتحقق من بصمات runtime/active app/installed state وlegacy trust، وأن PIDs للخدمات والـlogin لم تتغير، ويقيس الحجم قبل التحديث الحقيقي القديم من أجل regression. **تطبيق التحديث الجديد الفعلي مؤجل POS-49**؛ القبول هنا للتحقق والتجهيز فقط.


## 5. القبول الهندسي النهائي — 25 ديسمبر 2026

**PASS، المصدر المختبر exact head `b81694b3decf869002ca4a414ce50e132bd37415`.** نجحت جميع workflows الستة.

| الفحص | النتيجة والدليل |
|---|---|
| [Foundation](https://github.com/e-proo/pos/actions/runs/51678708406) | Windows وUbuntu: 27 حالة حزم التطبيق الجديدة، 84 تحققًا من نواة الثقة و27 من PosRelease v1 لكل نظام، وجميع الفحوص المرجعية. |
| [Native lab](https://github.com/e-proo/pos/actions/runs/51678708400/job/159748575887) | Windows Server hosted: فعليًا حزمة 2 وحزمة 3 مستقلتان، نفس Beta fixture root، نفس تثبيت المختبر النشط sequence 1، recheck ناجح، رفض catalog قديم، عدم وجود runtime أو manager binaries في الحزم، reproducible ZIP وmanifest وSBOM وreceipt في إعادة تجميع بنفس المصدر. بصمات installed.json وlegacy trust وactive app وثلاثة runtime binaries لم تتغير؛ PIDs للخدمات والـlogin بقيت سليمة. لم يحدث activate لمسار Beta الجديد. |
| [Native baseline](https://github.com/e-proo/pos/actions/runs/51678708400) | آلية المختبر القديمة: تثبيت وتحديث side-by-side فعلي، استقلال Apache، استعادة مطابقة 82 جدولًا و4 triggers والوسائط، فشل candidate مصطنع وتعافٍ قبل commit مع بقاء 82 جدولًا، backup تحت SYSTEM وإزالة المختبر فقط. |
| [PHPUnit](https://github.com/e-proo/pos/actions/runs/51678708410) | 16/16 مصفوفة PHP 8.2–8.5 × MySQL 8.0/8.4 وMariaDB 10.6/10.11. |
| [Lint/Rector](https://github.com/e-proo/pos/actions/runs/51678708457)، [Style](https://github.com/e-proo/pos/actions/runs/51678708416)، [Build/Docker](https://github.com/e-proo/pos/actions/runs/51678708450) | نجحت؛ لا نشر صور أو إصدار تجاري. |
| [Native dependency audit](https://github.com/e-proo/pos/actions/runs/51678708400/job/159748575887) | Composer 0؛ npm التنبيهان المعروفان فقط GHSA-vxmc-5x29-h64v وGHSA-q58r-hwc8-rm9j، وbuilt Bootstrap backports verified. لا إخفاء للتنبيهات. |

الحجم المقاس محليًا = **17,418,174 bytes**، مقارنة بـ204,415,156 bytes (المرجع الكامل) أي تخفيض 91.48% تقريبًا. مختبر Windows أكد كل حزمة مستقلة أصغر من نصف المرجع؛ أرقام Windows الدقيقة وحساب النسبة محفوظة في `pos48-evidence.json` ضمن [artifact المختبر](https://github.com/e-proo/pos/actions/runs/51678708400/artifacts/17806920976) (صلاحية الاحتفاظ محدودة؛ ليس حزمة تجارية). لا تغييرات تطبيق أو قواعد بيانات حقيقية، لا مفاتيح إنتاج. **قبول هذه المرحلة للتجميع/التحقق/التجهيز غير النشط؛ تنفيذ apply/recovery الجديد في POS-49، والمدير في POS-50.**
