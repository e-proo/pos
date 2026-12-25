# POS-53 — اعتماد الإصدار من محطة الناشر

**الدفعة الأولى قيد التنفيذ، TEST/offline فقط.** لا مفتاح إنتاج، لا إصدار تجاري، لا تغيير default branch أو نشر تلقائي. POS-52 بانتظار اختبار Windows لأن GitHub علق Actions على fork بسبب كثافة الاستخدام. لا ندمج إلى master أو نتجاوز هذا القيد.

## 1. مرشح build صريح (لا ينشر)

المصدر الوحيد `pos/development`. التزام مخصص يضيف أو يغير `tools/acceptance/pos-release-candidate.json` بعد اختيار النسخة والـsequence. لا يُنشأ الملف أو يُغيّر تلقائيًا، ولا يضاف عند إصلاح عادي. مثال توضيحي **ليس طلب إصدار**:

```json
{"format":1,"nonce":"0123456789abcdef0123456789abcdef","sequence":2,"version":"3.4.5-beta.2"}
```

يُتحقق من أن push على فرع التطوير وأن الملف تغير، ثم تُبنى حزمة التطبيق unsigned إلى artifact `pos-unsigned-candidate-<exact Git SHA>` ذي 4 ملفات: release.zip، manifest.json، build-evidence.json، sbom.cdx.json. لا توقيع أو رفع إلى R2 أو نشر GitHub Release. تحفيز كل فحوص exact-head السبعة من نفس marker في دفعة واحدة؛ هكذا لا نحتاج تغيير الفرع الافتراضي master أو إعطاء صلاحية كتابة إصدار للـrunner. CI العادي لا ينتج هذه الحزمة تلقائيًا. Candidate artifact في مستودع الكود العام **غير موقع وليس إصدارًا رسميًا للعميل**؛ ملفات الإنتاج الموقعة لاحقًا توزع فقط عبر البوابة الخاصة (POS-51).

## 2. جمع الإثبات والمراجعة

`node update-gateway/collect-ci-evidence.mjs EXACT_COMMIT DOWNLOADED_CANDIDATE_ZIP NEW_EVIDENCE_FILE` من محطة المطور. يقرأ GitHub REST GET من origin ثابت HTTPS وrepository محدد، دون redirect، مع optional read-only token في بيئة المطور فقط. يرفض قائمة ناقصة، مصدر أو فرع مختلف، أحدث run غير ناجح، أي job مطلوب مفقود/متخطى (16 PHP DB، 4 style، lint + Rector، foundation OS، native، gateway، build/Docker)، أو prepare/publish preview غير متخطى. يقارن SHA-256 وsize للـartifact المنزّل كاملًا مع digest GitHub API في Build run نفسه. لا يختار run سابق ناجح إذا كان الأحدث فاشلًا، لا يعتمد CI من commit آخر. الأدلة المحلية signed fixture فقط حتى عودة CI. [GitHub workflow runs](https://docs.github.com/en/rest/actions/workflow-runs)، [Jobs](https://docs.github.com/en/rest/actions/workflow-jobs)، [Artifacts](https://docs.github.com/en/rest/actions/artifacts).

## 3. فصل سلطات المراجعة والتوقيع

`PosPublisherReview.php` خارج allowlist manager ولا يدخل payload تطبيق/مثبت. CI reviewer وowner يستخدمان RSA-3072/4096 مفاتيح مختلفة مع fingerprint مستقل، ومجال توقيع review مختلف عن POS update root/catalog/package. محطة المراجعة المحلية فقط:

- reviewer يراجع evidence الدقيق ويوقع `pos-ci-evidence`، ومالك النشر يوقع `pos-owner-decision` الذي يحتوي hash إثبات CI الموقع، commit، archive/manifest/build-evidence/SBOM SHA، domain، version بواسطة build، root version، compatibility، notes، expiry، visibility وrollout محدد (pilot customer IDs أو all).
- `php tools/deployment/pos-publisher-review.php sign-review CANONICAL_RECORD ENCRYPTED_PRIVATE_KEY` يأخذ passphrase من stdin فقط (يُدخله المشغل باستخدام wrapper آمن؛ لا تكتب passphrase في command/history). لا مفاتيح plaintext. authorize يتحقق من توقيعي reviewer وowner المستقلين، job matrix/CI scope/freshness، artifact ZIP bytes وexact 4 entries بلا symlinks أو traversal، مطابقة الملفات المستخرجة، ثم يعيد استخدام PosApplicationPackage::compose. لا مجرد JSON أو tag يثبت موافقة.
- authorize ينتج unsigned package metadata فقط بعد نجاح المراجعة، وapproval_sha256 هو hash **owner signed decision** الكامل. يقوم صاحب صلاحية package signing مستقلة بتوقيع package/catalog ضمن root الخاص بالقناة (POS-47)، لا نجمع signing وoperator credentials داخل CI.
- Stable promotion يحتاج `pos-beta-acceptance` موقعًا من المالك ومرتبطًا بنفس source commit, artifact digest, release ID, archive SHA وCI proof ونتيجة القبول، ويحافظ على نفس bytes والmanifest (لا rebuild). envelope مستقل لـStable. Public فقط Stable all-scope بموافقة صريحة. منع replay وحالة سحب الإصدار تستمر وفق POS-47/51.

**الدفعة الأولى**: أداة collect & verify وapproval؛ تكملها سلطة النشر المعزولة أدناه. لا اعتماد تجاري أو نشر فعلي.

## 4. الاختبارات المحلية الأولى

- Node collector: 3 مجموعات اختبار، رفض source/branch/repo mismatch، latest failed/queued، missing jobs، skipped tests، unexpected preview publication، artifact expiry/digest/bytes، origin غير معتمد.
- PHP: 27 regression للحزم + 13 قبول لمراجعة الناشر، اختبار فصل المفاتيح وCI المثبت، رفض wrong role/failed matrix/changed bytes، Beta pilot، Stable same bytes بموافقة مستقلة، منع Public Beta وscope مكرر. مفاتيح disposable فقط.
- GitHub CI أعاد المالك تفعيله؛ الدفعة الحالية تطلب اختبار candidate مختبر unsigned وتجربة Windows الفعلية قبل الإغلاق.

## 5. سلطة النشر المعزولة

- `PublisherAuthority` مدير إداري محلي منفصل، غير موصول بمسارات HTTP الخاصة بالمتجر. لا يقبل إلا `isolated-test` مع إعداد خارجي موثوق. مفاتيح مراجعة ومالك وroot Beta/Stable مثبتة مسبقًا في `publisher_policy` غير قابل للتعديل (تهيئة مخزن فارغ فقط). لا مفاتيح خاصة أو اختيار للمثبت من طلب الناشر.
- `pos-verify-publication.php` يعيد فحص exact CI proof وقرار المالك والحزمة، ثم يتحقق بمكتبة POS-47 من root المستقل والتوقيع والـthreshold (Stable root بتوقيعين)، catalog موقّع وpackage موقعة واحدة مطابقة للقرار، archive وmanifest. سياق minimum موقع شاهد توافق فقط؛ كل عميل يتحقق بحالته المحلية. مسار root v1 فقط لهذا المختبر؛ لا تفعيل نشر إنتاجي أو دورة تدوير root تلقائية.
- صلاحيات builder/approver/publisher منفصلة، hashes فقط وactive/expires داخل المعاملة، منع التداخل مع الدعم والأجهزة، ختم سجل المحتوى لا يتغير. الـHTTP لا يملك put أو publish. النشر والسحب وتبديل الرأس وaudit في معاملة D1 واحدة. fixture غير موثوق يرفض عند وجود سياسة الناشر.
- pilot بمعرفات عملاء محددين، فحص Check وgrant وكل Range. توسعة إلى all فقط بموافقة مستقلة `pos-scope-expansion` تربط prior/new catalog hashes والـpackage envelope نفسه، حتى لا يتعارض مع anti-replay لدى العميل الذي شاهد نفس sequence. catalog version أعلى؛ grant السابق يُرفض عند تغيير الرأس.
- Stable يتطلب Beta منشورة فعليًا على رأس القناة مع exact artifact/CI/manifest/archive/release/sequence وإثبات قبول موقع بعد نشرها. إعادة الفحص عند publish تمنع ترقية Beta مسحوبة أو مستبدلة بعد الاعتماد. بعد النشر المستقل يمكن سحب كل قناة على حدة. الكائنات content-addressed immutable؛ الأدلة الإدارية في مخزن خاص ولا تُرجع للعميل.
- الاختبار: **13/13** مجموعات Node على SQLite وMiniflare D1/R2 الحقيقي المحلي، actual PHP pinned root + catalog/package + reviewer/owner، سباق نشر، pilot وتوسع بنفس envelope، stable promotion، منع fixture bypass ورفض token الجهاز، سحب grant، استعادة SQLite/R2 مستقلة، رفض نشر Stable بعد سحب Beta.
- بعد إعادة تفعيل GitHub: marker **3.4.5-lab.pos53** فقط للـunsigned test candidate على SHA نفسه، ليس إصداراً تجارياً ولا يخصص sequence للواقع. لا إغلاق حتى نتائج exact CI وWindows actual. تشغيل إنتاجي وrotation chain والحماية التشغيلية خارج نطاق هذا الاختبار المعزول.
