# POS-56 — بوابة اختبار لدى الموفّر، منفصلة عن العملاء

**حالة هذه الدفعة: أساس بوابة القراءة وناقل الإدارة وCLI، مختبر محلي فعلي Miniflare/SQLite وموفر HTTP/S3 اصطناعي. لا إنشاء موارد أو نشر حي أو قبول تجاري.** لا تُستعمل وضعية `isolated-test` على الإنترنت. لا يغير هذا المسار أيًا من قاعدة بيانات POS أو WACRM.

## فصل الموارد

- Entry point مستقل `update-gateway/provider-staging.mjs`، لا تغيير لسلوك `core.mjs` في المختبر. اسم مضيف HTTPS مخصص يبدأ `pos-staging.`، أو عنوان workers.dev التجريبي المطابق تمامًا لهوية stage مع opt-in صريح، بلا مسار public أو publisher أو مسار تحويل إلى الإنتاج. ينتهي الطلب إلى origin نفسه، ويحتاج هوية ingress من Cloudflare؛ لا fallback اصطناعي.
- D1 وR2 مخصصان جديدان حصريًا، bindings باسم `STAGING_DB` و`STAGING_PACKAGES`. لا قبول لربط DB/PACKAGES العام. تضاف `provider-staging-schema.sql` إلى **قاعدة اختبار جديدة فارغة فقط**، مع سياسة المفاتيح العامة أولًا؛ لا تنفذ على قاعدة موجودة. تضبط هوية stage ثابتة تشمل SHA-256 وorigin وbeta root pin مستقل.
- R2 خاص؛ marker واحد `pos-staging/identity.json` يحوي نفس الهوية (ليس سرًا). يتحقق المدخل من سجل D1 المقيد بالسياسة ومن حجم marker وSHA-256 الفعليين ومحتواه؛ أي غياب أو خطأ أو تبديل مورد يعطي 503 دون كشف التفاصيل. لا يستطيع Worker الكتابة إلى R2. يجب إعداد marker بواسطة create-only بعد فحص bucket فارغ مخصص. لا URL عامة للكائنات.
- `provider_staging_identity` تُنشأ قبل أي بيانات/حزم ولا تقبل تعديلًا أو حذفًا. SQL يحصر العملاء والدعم والناشرين الاصطناعيين ضمن `stg-`؛ العملاء Beta فقط والإصدارات private Beta فقط. سياسة الاعتماد الأصلية وفصل roles تبقى نافذة. يظل التفعيل والإلغاء منفصلين عن ترخيص العمل المحلي.
- لا يُنشئ هذا المدخل سياسة كبيرة ولا يرفع ملفات ولا يوقع حزمًا؛ **محظور النشر لدى الموفّر قبل فحص موارد اختبار فعلية واعتماد مسار الإدارة عليها**. لا يُستدعى `PublisherAuthority` بوسم isolated-test ضد موارد حقيقية.

## المسار الإداري الذي يلزم قبل تفعيل التجربة الحية

1. اختيار حساب Cloudflare مخصص للاختبار، اسم النطاق، حدود الموارد ومراجعة الكلفة ثم موافقة منفصلة على إنشائه. لا بيانات عملاء. تهيئة DB جديدة وbucket private جديدة؛ HTTPS ونطاق مخصص، أو عنوان workers.dev المخصص للاختبار فقط. تعطيل preview/version URLs دائمًا. تثبت المعرفات والمفاتيح العامة بمعزل عن أي مشروع آخر.
2. تهيئة مقيدة للمخزن الفارغ فقط: تحقق من هويات الموارد وتهيئتها بمعاملة واحدة، علامة R2 بشرط عدم وجود الكائن، سياسة مفاتيح مراجعة/مالك/قناة مستقلة، وحسابات اختبار منفصلة ذات صلاحيات وانتهاء. حفظ المفاتيح الخاصة خارج البوابة. لا إرسالها إلى GitHub أو حساب عميل.
3. أُضيف أساس ناقل D1 `provider-d1-admin.mjs` دون تشغيل حي: لا يفتح قبل مطابقة هوية D1/R2، endpoint حساب وقاعدة مثبتين، مصفوفة `batch` واحدة، معاملات typed دون تحويل NULL/الأرقام، يرفض DDL والمعاملات غير المملوكة والredirect والفشل/نتيجة replica. لا إعادة محاولة تلقائية إذا فُقد الرد بعد commit. اختبار النقل بموفر HTTP اصطناعي ومعاملة SQLite فعلية نجح؛ التوافق الحقيقي مع REST لم يثبت بعد. استكمال ناقل إدارة D1 عبر واجهة API الرسمية (طلبات parameterized ومجموعة SQL ذريّة؛ لا تفكيك batch إلى عدة طلبات)، وR2 S3 عبر put create-only وSHA-256 والتحقق من head/checksum. يجب أن يجتاز ناقل الموفّر رفض فشل جزء من المعاملة، أنواع المعاملات NULL والأرقام، فقد الاستجابة بعد commit، الاستئناف، إلغاء صلاحية الحساب، حدود الملفات الكبيرة، وتطابق كل artifact مع توقيع المراجعة. لا API إداري عام. بيانات اعتماد D1/R2 على جهاز إدارة مخصص فقط؛ صلاحية الموفّر الإدارية نفسها واسعة ولا تُعطى للعملاء أو للعامل، وفصل الأدوار وتوقيع المالك داخل سلطة النشر لا يعوضان اختراق حساب الموفّر. أضيف أساس ناقل R2 S3 `provider-r2-admin.mjs` باستخدام AWS SDK مثبت الإصدار 3.1197.0 (فحص npm للإنتاج بلا ثغرات في المختبر): bucket باسم pos-staging فقط وendpoint للحساب المثبت، marker بقراءة محدودة، SHA-256 فعلي وconditional create-only وhead، لا list/delete/overwrite؛ رفض نتيجة غير مؤكدة دون retry. اختبار أوامر SDK ضد موفر اصطناعي نجح. ربط سلطة النشر بالناقلين في وضع staging المخصص تم اختباره محليًا بواسطة التحقق PHP الحقيقي، البصمات الثلاثة ومفاتيح مستقلة وأدوار builder/approver/publisher، رفض Stable والمحتوى المشوه. تفحص الهوية عند فتح الإدارة وعند كل إجراء. لا يقبل المنشئ المباشر الوضع provider-staging؛ المسار المخصص يثبت D1/R2 أولًا. الوصول الحقيقي إلى Cloudflare لم يُقبل بعد. لا يُعد التحقق المحلي وحده إثباتًا لسلوك REST الحقيقي.
4. تجربة بيانات اصطناعية فقط: إصدار خاص تجريبي تحت جذر منفصل، تنشيط جهاز، تنزيل حزمة كبيرة وإعادة Range بعد الانقطاع، ترتيب الاعتماد، سحب الجهاز والإصدار، ومقارنة البصمات. اختبار الاستعادة إلى موارد جديدة مع تعطيل القديمة أولًا، رفض رأس إصدار أقدم، ورفض grant بعد الإلغاء. لا تشغيل متجر حقيقي.
5. قبول مستقل للموفّر وامتلاك مفاتيح الإنتاج ثم تصميم نقطة تشغيل إنتاج منفصلة بأسماء وأذونات ومراقبة واختبار استعادة. لا يكفي تعديل قيمة env لاستبدال بوابة الاختبار بالإنتاج، ولا يفتح هذا المدخل تنزيل Stable عام.

المراجع الرسمية للناقل المقترح: [D1 batch الذري](https://developers.cloudflare.com/d1/worker-api/d1-database/)، [D1 REST query](https://developers.cloudflare.com/api/d1/methods/query/)، [R2 conditional writes](https://developers.cloudflare.com/r2/api/s3/conditional-operations/)، [R2 S3 support](https://developers.cloudflare.com/r2/api/s3/api/). لا تعتمد هذه الدفعة وصولًا أو تكاليف مؤكدة لدى الموفّر.

## أوامر الفني بعد تجهيز موارد اختبار معتمدة

لا تستخدم حساب Cloudflare أو بيانات إنتاج لهذا المثال. احفظ ملف config محليًا خارج المستودع يحتوي فقط format=1، mode=provider-staging وaccountId/databaseId/bucketName/stageId/origin/betaRootPin. اسم D1 المقترح `pos-staging-<أول 16 حرفًا من stageId>` واسم bucket يبدأ pos-staging-. stageId عشوائي 64 hex؛ pin بصمة ملف جذر Beta العام المعزول. public-keys مجلد مستقل يحوي review.pem/owner.pem/beta-root.json/stable-root.json **العامة فقط**. جذر Stable التجريبي منفصل ومثبت كدليل فصل، ولا يُسمح بترقية Stable في مسار موفّر الاختبار.

الأوامر التالية الأول والثاني **خطة محلية فقط** بلا اتصال أو تغيير موارد. ملف pins.json يحوي review_pin وowner_pin وbeta_root_pin وstable_root_pin من مصادر اعتماد مستقلة. لا تطبق الناتج على موارد قائمة.

    node update-gateway/provider-staging-cli.mjs render-worker-config staging-config.json
    node update-gateway/provider-staging-cli.mjs render-identity-plan staging-config.json pins.json

الخطة تعرض ربط Worker مخصصًا مع تعطيل workers.dev افتراضيًا وpreview URLs دائمًا، وملفي SQL والمعاملة المعلقة وهوية R2 create-only. فني الموفّر بعد الموافقة يراجع المعرفات ويتحقق أن كلا الموردين فارغان ومخصصان، ثم يطبقهما بإجراءات الموفّر المعتمدة؛ لا تنفيذ تلقائي. بعدها تهيئة حسابات `stg-` المنفصلة (hash لكل credential)، لا تخزين tokens في ملف config. انظر [Wrangler config](https://developers.cloudflare.com/workers/wrangler/configuration/) و[custom domains](https://developers.cloudflare.com/workers/configuration/routing/custom-domains/).

بعد تجهيز وتحقق الموردين، يوفر CLI أربع عمليات منفصلة لا تتبعها أي خطوة تلقائيًا؛ لا يقبل الإنتاج أو Stable. يقرأ متغيرات البيئة POS_STAGING_D1_TOKEN وPOS_STAGING_R2_ACCESS_KEY وPOS_STAGING_R2_SECRET_KEY من جلسة المشغل فقط، وPOS_STAGING_BUILDER_TOKEN أو POS_STAGING_APPROVER_TOKEN أو POS_STAGING_PUBLISHER_TOKEN حسب العملية. لا تُمرر السر في command line أو تضعه في ملف/مستودع.

    node update-gateway/provider-staging-cli.mjs staging-config.json public-keys preflight
    node update-gateway/provider-staging-cli.mjs staging-config.json public-keys status RELEASE_ID builder
    node update-gateway/provider-staging-cli.mjs staging-config.json public-keys status-catalog CATALOG_SHA256 builder
    node update-gateway/provider-staging-cli.mjs staging-config.json public-keys draft reviewed-bundle --confirm-staging
    node update-gateway/provider-staging-cli.mjs staging-config.json public-keys approve RELEASE_ID RECORD_DIGEST --confirm-staging
    node update-gateway/provider-staging-cli.mjs staging-config.json public-keys publish RELEASE_ID --confirm-staging
    node update-gateway/provider-staging-cli.mjs staging-config.json public-keys withdraw RELEASE_ID --confirm-staging

`reviewed-bundle` يحوي catalog.json والمجلدات p0..p15 المتتابعة المطابقة للكتالوج الموقّع. كل مجلد يحوي ci.json وdecision.json وartifact.zip وpackage.json وmanifest.json وrelease.zip، وإما build-evidence.json + sbom.cdx.json أو runtime-acceptance.json أو manager-acceptance.json؛ خيار توسعة النطاق يضيف extension.json وprior-catalog.json معًا. لا مسارات إضافية أو symlinks. الحد المحلي للإدخال 768 MiB، والملف ZIP الواحد 512 MiB في هذه الدفعة. لا إعادة محاولة تلقائية بعد نتيجة غير مؤكدة. الأمر status قراءة فقط بمعرّف الإصدار؛ إذا فُقد جواب إنشاء المسودة قبل معرفة المعرف، استخدم status-catalog ببصمة SHA-256 للكتالوج الموقع نفسه. اختر دور builder/approver/publisher والرمز المناسب في البيئة؛ تُرجع القراءة الحالة والبصمة والرأس الحالي والانتهاء، بلا عملاء أو رموز أو ملفات. إذا كان سجل الإصدار غير مختوم أو متناقضًا تُرفض القراءة بدل الادعاء أنه غير موجود. تحقق من الحالة قبل إعادة أي محاولة.

بعد نشر إصدار اختبار وموافقة المشغّل فقط، يمكن تشغيل اختبار HTTP الشامل على العميل الاصطناعي. identity.json يتضمن فقط sha256 وbytes للأرشيف المقبول من مصدر مستقل، وليس من رد البوابة. استخدم POS_STAGING_SUPPORT_TOKEN في البيئة لدعم العميل الاصطناعي، لا رمز عميل حقيقي.

    node update-gateway/provider-staging-smoke.mjs staging-config.json public-keys stg-test-shop RELEASE_ID p0.zip identity.json --confirm-staging-smoke

يتحقق أولًا من هوية الموارد؛ ينشئ تفعيلًا وجهاز اختبار جديدًا لا يستبدل جهازًا موجودًا، ويقرأ metadata ثم ينزل أرشيف الاختبار على جزأين عبر Range مع grant جديد للاستئناف ويطابق الحجم والبصمة المستقلة. يلغي الجهاز الجديد فقط ويتحقق من رفض check وgrant القديم؛ يحاول الإلغاء نفسه إذا فقدت الاستجابة أو فشل التحقق. يحفظ نتيجة JSON منقحة بلا رمز أو عنوان تنزيل أو اسم عميل أو بيانات متجر. نجاحه لا يعوض تحقق التوقيع على Windows الفعلي ولا اختبار استعادة الموارد.

الأوامر لم تُنفذ فعليًا على Cloudflare. اختبار CLI المحلي أثبت منع تنفيذ mutation دون تأكيد، فصل رمز كل دور، رفض أي ملف زائد أو رابط، وعدم نشر المسودة تلقائيًا. لا تعتبر preflight أو نجاح المختبر تصريحًا لتوزيع عملاء.

## تحقق محلي قابل للإعادة

`cd update-gateway && npm ci && node --test test/provider-staging.test.mjs test/provider-d1-admin.test.mjs test/provider-r2-admin.test.mjs test/provider-staging-authority.test.mjs test/provider-staging-cli.test.mjs test/provider-staging-smoke.test.mjs`

يستخدم اختبار Workers runtime المحلي الفعلي D1 وR2، ويثبت رفض الموارد الفارغة أو marker المخالف أو pin خاطئ أو mode/ingress/route غير مصرح، رفض عميل خارج نطاق الاختبار، ومنع تغيير الهوية، ثم مسار دعم وتنشيط وcheck بلا إصدار وإلغاء جهاز. **اختبارات الناقل والإدارة هنا ضد موفر اصطناعي، معاملة SQLite فعلية والتحقق الموقّع PHP؛ ليست اختبار REST/S3 الحقيقي ولا شبكة اليمن. لا ينشر حزمة للعملاء.**

## بديل لا يحتاج شراء نطاق — workers.dev للاختبار الاصطناعي فقط

هذا الخيار لا يغيّر بنية التحديث أو التوقيع. Cloudflare [تتيح workers.dev للتطوير](https://developers.cloudflare.com/workers/configuration/routing/workers-dev/) وتوصي بالنطاق المخصص للخدمات التجارية المهمة. لا نشتري VPS أو نطاقًا لاختبار البوابة؛ حدود الخطة والتخزين R2 وتفعيل الفوترة تخضع لمراجعة مستقلة قبل إنشاء الموارد. لا ينشئ renderer موارد ولا ينشر شيئًا.

للتجربة فقط، بعد أن يعين المالك اسم حساب workers.dev ويتحقق أن الموارد والحساب المقصود صحيحان، استخدم نفس حقول config الثمانية السابقة مع حقلي opt-in إضافيين: `"routeMode":"workers-dev-staging"` و`"workersDevAccount":"<الاسم الحقيقي في Cloudflare>"`. يصبح origin بالضبط `https://pos-staging-<أول 16 حرفًا من stageId>.<workersDevAccount>.workers.dev`. يجب أن يطابق الاسم المعروض في إعدادات الحساب الفعلية، لا يخمّن أو يستخدم اسم المشروع الآخر. renderer يثبت اسم Worker بمعرّف stage، ويخرج workers_dev=true، routes=[] وpreview_urls=false، ويطابق متغيري وضع/اسم الحساب مع origin في مدخل Worker. لا يسمح باسم Worker آخر أو preview/version hostname، ولا مسار أو port أو HTTP أو wildcard أو redirect، ولا يقبل workers.dev في config الافتراضي بلا opt-in. مسار النطاق المخصص القديم يبقى كما كان. يظل اشتراط مطابقة هوية D1/R2 وبصمة جذر Beta المثبتة وprivate Beta وحسابات stg- والفصل بين الأدوار دون تغيير.

تغيير العنوان لاحقًا ليس redirect ولا تحديثًا للهوية القديمة: origin جزء غير قابل للتعديل من علامة D1/R2. بعد إنهاء التجربة، يُسحب الجهاز/الإصدار التجريبي ويُمنع استخدام العنوان القديم، ثم تهيأ موارد جديدة منفصلة بهوية وجذر مستقلين على custom domain وتُختبر من جديد. لا تُعدّل ملفات هوية Windows المحمية أو مفاتيح الثقة يدويًا، ولا يُعاد استخدام credentials التجريبية. أول تثبيت حقيقي يمكنه استقبال الحزم الموقعة عبر USB دون تفعيل بوابة؛ تفعيل العملاء لأول مرة يكون على عنوان الإنتاج المعتمد، لا عنوان workers.dev الاصطناعي. لا تحول هذا العامل إلى Stable أو إنتاج بمجرد تغيير متغير بيئة.

اختبار Miniflare المحلي للنطاقين يثبت تطابق الهوية والرفض لعنوان أو وضع أو account مختلف، وفصل المسارات والتنشيط والإلغاء. اختبار transport المحلي يثبت مسار Range والاستئناف والإلغاء على العنوانين، واختبار الإدارة الفعلي عبر PHP والتحقق الموقع يثبت فصل الأدوار والرفض قبل الاتصال عند غياب opt-in أو اختلاف الاسم. لا يزال قبول HTTPS الحقيقي، ربط اسم الحساب الفعلي، سلوك API/Storage/المصدر وعميل Windows على الشبكة الفعلية مطلوبًا قبل أي اعتماد. لم تُنشأ موارد خارجية أو مفاتيح تجارية.
