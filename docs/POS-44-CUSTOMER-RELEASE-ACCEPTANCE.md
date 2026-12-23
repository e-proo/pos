# POS-44 — قبول قسم العملاء قبل الدمج

**النتيجة:** اجتازت المسارات الأساسية اختبارات القبول على قاعدة معزولة. القسم جاهز لتجربة المستخدم على `pos/customers-management`، وليس معتمدًا للإطلاق. تبقى نقاط الإغلاق أدناه. لم يُدمج الفرع ولم تُطبّق الترحيلات على قاعدة المتجر.

- أساس فرع العملاء: `3b251938d7b527839d488b73e9bf8d87e8dc6b66`. أساس المقارنة من فرع التطوير: `3fae24d12cb04f27aed48a7b475cb52ea3078f86`.
- البيئة المعزولة: PHP 8.4، MariaDB 11.8، Chromium بلا واجهة؛ جميع مبالغ الأمثلة تجريبية بالريال اليمني ما لم يذكر غير ذلك.
- مرجع معايير القبول: [مصفوفة POS-39](POS-39-CUSTOMER-WORKSPACE-AUDIT.md).

## أدلة القبول

| النطاق | الدليل |
| --- | --- |
| مطابقة المبيعات والتحصيل والمرتجع والوردية والتقارير | 122 تحققًا في `tools/acceptance/pos-43-customer-reports.py`، ويشغل المطابقة الجامعة أولًا. الرصيد **45,000**: افتتاحي 20,000 + آجل 30,000 + آجل من بيع مختلط 15,000 − تحصيل نقدي 10,000 − تحصيل بنكي 5,000 − مرتجع 5,000. الأثر النقدي 15,000، والبنك 5,000 منفصل عن النقد، والإقفال 25,000 شاملاً عهدة البداية 10,000. إعادة الطلب لم تكرر البيع أو المخزون أو السند. |
| ملف العميل والصلاحيات والمتابعة | 222 تحققًا عبر سبعة اختبارات قبول، شملت فصل صلاحيات المبيعات والتحصيل والمتابعة، فصل مسارات الموردين والعملاء، رفض المعرّفات أو المدخلات غير الصالحة، ومنع تعديل الرصيد من شاشة المتابعة. عند 2,000 سجل تجريبي بقي وسيط عدد استعلامات القراءة 16 عبر أحجام عرض 10 و25 و100؛ ليس قياس إنتاج. |
| كشف الحساب والطباعة والتصدير | 85 تحققًا في `tools/acceptance/pos-41-statement-export.py`: PDF عربي، Excel افتراضي وCSV عند السماح بالصيغ الإضافية، فصل تاريخ السند عن تاريخ البيع، تطبيق الفلاتر، وإبقاء الملاحظات الخاصة خارج ما يطبعه العميل. |
| التحصيل المتزامن | 88 تحققًا. جلستان مستقلتان انتظرتا نفس قفل الدين في MariaDB؛ نجحت واحدة فقط ورُفضت الأخرى بسبب التعارض. لم يُنشأ سند ثانٍ ولم يؤثر التحصيل البنكي على النقد. |
| استلام الأصناف والموردون | 66 تحققًا عبر اختبارَي الشراء والمتابعة؛ فاتورة 100 SAR بسعر 413 ثم تسويتان نقدية وبنكية. المتبقي صفر وفرق الصرف المحقق 1,900؛ ظهر في الصندوق النقدي أثر الدفعة النقدية فقط. |
| التثبيت والترقية والاستعادة | 35 تحققًا: قواعد جديدة للقبول؛ ترقية قاعدة تحوي مبيعات وديونًا وسندات؛ تعبئة قناة `cash` للسندين القديمين؛ إعادة الترحيل دون تغييرات؛ استعادة نسخة ما قبل الترقية ونسخة بعدها في قاعدتين مستقلتين ومطابقة البيانات والبنية. |
| إعادة طباعة إيصال قديم | 8 تحققات عبر `tools/acceptance/pos-44-reprint.py`: بقيت أصناف البيع المفتوح والعميل والمبلغ ومفتاح الإرسال كما هي بعد طباعة إيصال بيع/مرتجع قديم، ورجع 404 للإيصال غير الموجود. لم تتغير سجلات الحساب أو المخزون. التصحيح يخص رابط الإيصال التاريخي؛ لا يعمم على تحرير البيع أو المستندات الأخرى. |
| اتجاه الواجهة | فُحِص سطح المكتب والجوال بمحاكاة Chromium بالعربية واتجاه RTL، بما فيها إعادة تدفق العرض الضيق. كما ظهرت شاشات العملاء والموردين والاستلام والمبيعات بالإنجليزية في الوضع القديم مع حظر الطلبات الخارجية؛ ظهر طلب اختياري للخط ولم يمنع عرض الشاشات. هذا ليس اختبار انقطاع الإنترنت في المتجر أو تكبيرًا أصليًا بنسبة 200%. |
| مجموعة PHPUnit العامة | أُعيدت المقارنة على الشيفرة المنشورة؛ انظر نتيجة الفرز أدناه. |

## قرار حذف العميل المدين (F10)

اعتمد المالك منع الحذف وإخفاء الهوية ما دام أي بيع آجل أو رصيد افتتاحي غير مسدّد. إذا شمل التحديد عميلًا مدينًا، يُرفض طلب الحذف كله ولا تُحذف بقية الأسماء. عند اكتمال التسوية يبقى الحذف متاحًا بالصلاحيات المعتادة، ويطبَّق إعداد الخصوصية إذا كان مفعّلًا، دون تغيير المبيعات أو السندات أو التاريخ المالي. يتشارك الحذف وإنشاء الدين قفل سجل العميل، منعًا لتسجيل دين جديد بالتزامن مع حذفه.

نجح [اختبار القبول](../tools/acceptance/pos-44-debtor-deletion.py) عبر HTTP وMariaDB 11.8.9 على قاعدة جديدة معزولة: 103 تحققات تشمل المطابقة الجامعة والحذف الفردي والجماعي، منع إخفاء الهوية قبل السداد، استمرار المنع بعد سداد الفواتير مع بقاء الرصيد الافتتاحي، والسماح بعد تسوية جميع المستحقات مع مطابقة السجلات المالية والمخزون. شُغّل الاختبار على PHP 8.4.27 المتاح في الحاوية، دون تغيير الحد الأدنى المعلن للمشروع أو إعادة تشغيل مجموعة PHPUnit كاملة لهذا التحديث. لا يتطلب التصحيح ترحيلًا إضافيًا.

## استكمال القبول عن بُعد

- **F06:** اجتاز [اختبار حدود أعمار الديون](../tools/acceptance/pos-44-aging-boundaries.py) 118 تحققًا إجمالًا، منها 32 خاصة بالحدود والمطابقة. شمل المستقبل واليوم، 1 و30 و31 و60 و61 و90 و91 يومًا، وغياب تاريخ الاستحقاق. بقي الرصيد 45,000 ر.ي، وظهر 15,000 ر.ي متأخرًا فقط عند تجاوز تاريخ الاستحقاق، مع تطابق الفلاتر وCSV وكشف الحساب.
- **التقارير والواجهة:** أعيد تشغيل قبول تقارير العملاء على قاعدة جديدة: 122 تحققًا تشمل RTL بالأحجام 320 و390 و1280، وطباعة PDF من المتصفح، ومطابقة التقارير مع CSV وExcel. وُفّق عرض قائمة العملاء والمتأخرات والمتابعة دون تمرير أفقي للصفحة في خمس قياسات من 320 إلى 992. هذا اختبار إعادة تدفق، وليس اعتماد تكبير المتصفح الأصلي أو الطابعة.
- **F10 بعد التصحيح:** نُقلت رسالة منع حذف العميل المدين إلى مجموعة ترجمة قسم التحصيل دون تغيير النص أو شرط المنع. نجح فحص اللغات العربية والإنجليزية والرجوع للإنجليزية في الفرنسية، ونجحت 196 حالة PHPUnit خاصة بملفات ترجمة العملاء، وأُعيد اختبار الحذف عبر HTTP وMariaDB فنجحت 103 تحققات.

## مقارنة PHPUnit للنسخة النهائية

أعيد التشغيل على PHP 8.4.27 وMariaDB 11.8.9، بالمقارنة مع فرع التطوير عند `3fae24d12cb04f27aed48a7b475cb52ea3078f86` وفي البيئة نفسها. ظهرت أولًا 43 حالة إضافية كلها تخص مفتاح ترجمة واحدًا مفقودًا خارج اللغتين العربية والإنجليزية؛ عولجت في `d83de69fb3a067f0f5bffc01f00902d14a36218e`.

| الإصدار | عدد الاختبارات | أخطاء | إخفاقات | حالات غير ناجحة جديدة مقابل التطوير |
| --- | ---: | ---: | ---: | ---: |
| فرع العملاء بعد التصحيح | 7,549 | 5 | 14 | 0 |
| أساس التطوير | 7,491 | 6 | 17 | — |

طوبقت أسماء الحالات في تقريري JUnit: الحالات الـ19 المتبقية موجودة في الأساس أيضًا (10 تخص مفاتيح/ترتيب ملفات الترجمة، و9 في اختبارات عامة للصندوق والمبيعات وتزامن البيانات). أربع حالات غير ناجحة في الأساس لم تتكرر على فرع العملاء. اختبارات القبول الوظيفية لا تُحوّل نتيجة المجموعة العامة إلى نجاح كامل.

## نقاط الإغلاق

1. لم تتوفر نتيجة **لتكبير المتصفح الأصلي إلى 200%**؛ تعذر تشغيله في بيئة الاختبار المعزولة. يبقى فحصه على المتصفح الفعلي، إضافةً إلى قبول هاتف وطابعة المتجر بعد فصل الإنترنت الخارجي مع إبقاء الشبكة المحلية.
2. تبقى نتيجة إصدار PHPUnit العام غير خضراء؛ تُفرز الإخفاقات المتوارثة قبل إطلاق إصدار عام. لا تُستبدل قاعدة المتجر بقاعدة الاختبار. لم يُدمج الفرع ولم تُغيّر بيانات المتجر.

## إعادة التشغيل

استخدم قاعدة جديدة لكل اختبار كتابة وادمج النتائج لا البيانات. راجع متغيرات التشغيل في رأس كل سكربت أو في اختباراته الأساسية؛ لا تشغّل أي سكربت قبول على بيانات المتجر. عند فحص الترقية، خذ نسخة أولًا من قاعدة أساس فيها معاملات معلومة، ثم قارن أرصدة العملاء والسندات وعمليات البيع والمخزون والقيود بعد الترحيل وبعد الاستعادة المنفصلة.

### Follow-up: customer actions and workspace navigation

- The directory uses one disclosure per row. Profile, edit, statement and follow-up are inside it. Financial links retain the existing sales-report visibility rule; edit still opens the existing customer form. Opening the menu does not resize or select the row.
- Customer pages now use the same responsive workspace navigation as Receiving: visible links on wider screens, a compact section switcher at smaller sizes, and a persistent current-section marker. Customer activity links retain the selected date range when moving between reports; print views do not include navigation.
- Focused Chromium testing uses synthetic customer records with the real PHP row and navigation rendering, Bootstrap Table, and Bootstrap Dialog. It does not use the shop database or replace the physical-phone acceptance.

### تحسين مسارات العملاء وتجربة الجوال والكمبيوتر

- استخدم قسم العملاء نفس مكونات الصندوق والاستلام للعناوين والأزرار والتبويبات. أصبح «عميل جديد» إجراءً رئيسيًا، والاستيراد والتصدير في قائمة ثانوية. على الجوال تُعرض صفوف الدليل كبطاقات تتبع تمرير الصفحة نفسها بدل حاوية جدول يمكن أن تحجز السحب. يبقى تقسيم النتائج إلى صفحات.
- تبويبات الأقسام منفصلة عن تبويبات العميل، وتقارير النشاط لها تبويباتها الفرعية. روابط العودة تُبقي آخر بحث وفلاتر القائمة في نفس التبويب عند الانتقال من قائمة إلى ملف.
- يفصل الحساب بين الأرصدة المستحقة وكشف الفترة. مسار التحصيل يعرض المرجع والرصيد قبل الدفع وبعده، ويحافظ على النموذج ومفتاح العملية عند الخطأ؛ السند يعيد المستخدم إلى الحساب أو القائمة. لم تتغير معاملة التسجيل أو صلاحياتها أو نموذج البيانات.
- تظهر أخطاء حفظ العميل واستيراد CSV داخل النموذج، ويظهر تخصيص الرصيد الافتتاحي بالاسم، ويبقى اعتماد الرصيد إجراءً مستقلًا. قُدّمت خيارات كشف الفترة في قائمة واحدة، مع احترام إعداد إظهار CSV.
- فُحصت الواجهات في Chromium ببيانات اصطناعية، وفُحصت الاستجابات باستخدام [اختبار المتحكم والنموذج المعزول](../tools/acceptance/pos-customer-collection-form.php). كما نجح اختبار ظهور صيغ التصدير وفحص PHP وJavaScript وبناء الأصول. لم يُختبر هاتف أو طابعة فعلية، ولم يكتمل اختبار MariaDB في هذه الجولة لتعذر بدء منفذ Unix المحلي في البيئة المعزولة. لا تغيير في قاعدة المتجر ولا دمج.

### جولة اختبار مسارات العملاء على بيانات معزولة — 21 ديسمبر 2026

استُخدم الفرع `pos/customers-management` انطلاقًا من `1ec693cc2`. تغييرات [الاستيراد](https://github.com/e-proo/pos/commit/04a1c1475e5cb4f61a047ea91d5dbb16982ddacc) و[الواجهات](https://github.com/e-proo/pos/commit/d7703df9e2b676c29fcf8d08e33e485671792989) و[فحوص المسارات](https://github.com/e-proo/pos/commit/f1780575a2a101b025ca292d15879dbc0c54aaf5) لم تغيّر معادلات الحساب أو الصلاحيات أو مخطط البيانات.

- الدليل يعرض ملخص الديون عند الطلب، ويُظهر إجراءات التحديد عند اختيار صف. يحفظ رابط العودة البحث والفرز والصفحة والعميل الذي فُتح من الدليل أو المديونيات أو طابور التحصيل. يحتفظ المتصفح بالسياق في التبويب الحالي ويطابق رقم العميل قبل إعادة استخدامه.
- يبدأ نموذج العميل بالاسم والهاتف والبريد. يبقى رقم الحساب والموافقة ظاهرين. تعرض أخطاء الحفظ والاستيراد داخل النافذة، ويمنع فحص CSV تكرار البريد أو رقم الحساب كلٌّ على حدة، مع إظهار أرقام الأسطر المرفوضة.
- يقدّم الملف الرصيد والتحصيل والكشف. اختصار كامل الرصيد يملأ المبلغ فقط، وأزرار مواعيد المتابعة تملأ التاريخ فقط. تعطل واجهة الافتتاح الإدخال اليدوي عند اختيار ملف وتعيده عند إلغاء اختيار الملف. تبقى المعاينة والتأكيد خطوتين مستقلتين.

#### بيئة التحقق وإعادة التشغيل

استخدمت الجولة PHP 8.4.29 وCodeIgniter 4.7.6 وMariaDB 11.8.9 على عنوان loopback بقاعدة منفصلة، مع تعطيل مقبس Unix لخادم الاختبار فقط، وبناء الأصول محليًا. حُجبت الوجهات الخارجية في اختبارات المتصفح. لا تستخدم بيانات المحل أو ملفات إعداداته.

1. أنشئ قاعدة اختبار فارغة مستقلة وطبّق الترحيلات. اضبط `POS_URL` و`POS_ACCEPTANCE_DATABASE` و`POS_DB_CLI` و`POS_WORKSPACE_FIXTURE_CLI` و`POS_CHROMIUM_EXECUTABLE` للاختبار المحلي. طابق عنوان المضيف والمنفذ في قائمة المضيفين المسموح بهم. استخدم مجلد كتابة مستقلًا أو بادئة تخزين مختلفة إذا اختلفت إعدادات النسخ.
2. جهّز عينة [المرحلة الثانية](../tools/acceptance/pos-phase2.py) في قاعدة على النمط `pos40_workspace_3_test` ثم نفّذ [اختبار مساحة العمل](../tools/acceptance/pos-customer-workspace.py) بما فيه عينة 2,000 عميل. وزّع محاولات الدخول عند بلوغ حد الطلبات. في هذه الجولة ظهر HTTP 429 عند آخر دخول، فاستُكملت قياسات التوسع منفصلة بعد انقضاء المهلة. بلغ وسيط عدد استعلامات SELECT مقدار 16 لصفحات 10 و25 و100 عميل.
3. نفّذ [اختبار المسارات](../tools/acceptance/pos-44-customer-journeys.py) على تلك العينة. يتطلب رصيدًا متبقيًا 400 على الفاتورة الأخيرة. استخدم نسخًا مستقلة للاختبارات التي تسجّل دفعات أو تغيّر الصلاحيات. اختُبر كشف الفترة بعد فصل يوم الفاتورة عن يوم القبض في عينة الاختبار.

| الفحص | النتيجة |
| --- | --- |
| [المسارات](../tools/acceptance/pos-44-customer-journeys.py) | 71 تحققًا ناجحًا تشمل 14 وجهة في كل من 320 و390 و768 و992 و1280px، مع سحب لمسي محاكى وبحث وعودة وفلاتر ومعاينة وطباعة وتنزيل، وتطابق جداول المال والمخزون قبل الاختبار وبعده |
| [التجاوب](../tools/acceptance/pos-customer-workspace-reflow.py) و[لوحة المفاتيح](../tools/acceptance/pos-customer-workspace-browser.py) | 56 و9 تحققات ناجحة، تشمل الصندوق والاستلام والموردين وفتح النوافذ وتصحيح خطأ التاريخ وإغلاق النافذة |
| عمليات كتابة تجريبية في Chromium | نجحت الإضافة والتعديل ورفض ملف تالف وتنزيل XLSX وتسجيل متابعة والرجوع إلى الطابور وتحصيل دفعة وإصدار سند واعتماد رصيد افتتاحي في 390 و1280px |
| [الصلاحيات](../tools/acceptance/pos-customer-workspace-crud.py) وفحص LTR | 16 تحققًا ناجحًا للصلاحيات والبيانات، مع فتح نماذج العملاء والموردين بالإنجليزية في الواجهتين القديمة والحديثة بعرضي 390 و1280px |
| [كشف الحساب](../tools/acceptance/pos-41-statement-export.py) | 85 تحققًا ناجحًا تتضمن مطابقة CSV وXLSX وPDF وحد 5,000 حركة |
| [التحصيل](../tools/acceptance/pos-42-collection-workspace.py) و[التقارير والمطابقة](../tools/acceptance/pos-43-customer-reports.py) | 13 و122 تحققًا ناجحًا. بقي 45,000 ريال، والأثر النقدي 15,000 والبنكي 5,000 دون تكرار بيع أو حركة مخزون |
| PHPUnit الموجّه | 9 اختبارات استيراد مع 35 تحققًا، و196 اختبار ترجمة مع 245 تحققًا، كلها ناجحة |

**تكبير 200%** — اختُبر تكبير الصفحة الأصلي في محرك Chromium المضمّن في Qt WebEngine باستخدام `QWebEngineView.setZoomFactor(2.0)`. تحققت نسبة 2.0 وعرض داخلي 640px لنافذة 1280px بلا زيادة أفقية في 11 صفحة عربية تشمل الدليل والملف والمديونيات والطابور والمتابعة والأرصدة المستحقة وكشف الفترة والنشاط والتحصيل والسند والأرصدة الافتتاحية. تعذّر تشغيل Chrome المكتبي المستقل بسبب مقبس Unix. لا تتطلب الواجهة تثبيت Qt أو إضافات للمتصفح.

**حدود القبول** — اختُبرت الواجهة لمسيًا بالمحاكاة والطباعة إلى PDF فقط. يبقى التحقق من هاتف وطابعة فعليين عبر شبكة المحل بعد قطع الإنترنت الخارجي. لم يُختبر تسليم ورق من الطابعة أو اتصال هاتف حقيقي. لم يتم الدمج أو النشر.

**اختبارات المشروع العامة** — قارنت تقارير JUnit للنسخة المرجعية (7,561 اختبارًا) ونسخة العمل قبل اللمسات الأخيرة (7,562 اختبارًا). ظهرت نفس حالتي الخطأ و16 حالة فشل في النسختين. صحّحت بعدها ترتيب مفاتيح CustomerExperience في اللغات الثلاث وأعدت اختبارات اللغة كاملة. بقيت 10 حالات فشل من 6,642 اختبارًا في FxRetail وPurchaseFx وPurchaseSupplierReports. لم تُعد حزمة المشروع كاملة بعد هذا التصحيح. كذلك توقّف سكربت pos-phase1.py القديم عند انتظار نموذج تعديل فاتورة متتبعة. يتحقق pos-phase2.py من منع هذا التعديل ونجحت فيه 40 عملية تحقق. تظل نتائج القبول العام منفصلة عن نجاح مسارات العملاء.

### إغلاق إخفاقات قواميس العملات وإعادة التسعير

أُعيد إنتاج الإخفاقات العشرة على `e17bdd07f` بواسطة `tests/LanguageFilesTest.php`. كانت تسعة منها تخص ترتيب المفاتيح، والعاشر يخص سبعة مفاتيح ناقصة في `ar-LB/PurchaseFx.php`. رُتبت مفاتيح إعادة التسعير وأسعار الصرف وكشوف الموردين في الإنجليزية والعربية، واستُكملت ترجمة تسميات تكاليف سطر الاستلام والتحويل والخصم والمصاريف وإجراء استخدام القيمة المحوّلة. قاموسا إعادة التسعير وكشوف الموردين في `ar-LB` يستفيدان أصلًا من القاموس العربي المشترك.

نجحت حزمة اللغة بعد التصحيح: 6,642 اختبارًا و8,304 تأكيدًا دون إخفاقات. نجح أيضًا 20 اختبارًا موجّهًا لحسابات الصرف وإعادة التسعير. تحقّق فحص منفصل من بقاء جميع قيم الترجمة الموجودة دون تغيير وإضافة المفاتيح السبعة فقط. لا تغيير في الحساب أو الصلاحيات أو قاعدة البيانات، ولا دمج أو اعتماد ميداني ضمن هذا التصحيح.

أُعيد تشغيل الحزمة العامة على قواعد MariaDB 11.8.9 محلية ومستقلة وبالإعداد نفسه على النسختين (PHP 8.4.27 وPHPUnit 11.5.57؛ مقارنة محلية لا تُغني عن مصفوفة الإصدارات المدعومة): 7,562 اختبارًا لكل نسخة. قبل التصحيح: 13 إخفاقًا وخطآن. بعده: 3 إخفاقات وخطآن. تطابقت أسماء الحالات الخمس المتبقية في تقريري JUnit: تهيئة نموذج صندوق جديد، ثلاث حالات إتمام بيع، وحالة معالجة فشل استعلام قفل بيع معلّق في إعادة التسعير. اختفت الإخفاقات العشرة المستهدفة ولم تظهر حالة غير ناجحة جديدة. نجح أيضًا اختبار نموذج سعر الصرف على قاعدة معزولة (3 اختبارات)، وقراءة التسميات السبعة الفعلية في اللهجتين العربيتين من خدمة الترجمة (14 تأكيدًا).

### تحصيل دفعة على الحساب والكشف التفصيلي — 22 ديسمبر 2026

اعتمد المالك توزيع الدفعة على الأقدم تلقائيًا ضمن POS-42. الفرع `pos/customers-management` مبني في هذه الجولة على `a5546ac`. راجع [تسجيل الدفعة](https://github.com/e-proo/pos/commit/3a18800a32729c596d6652fdb0472069ab02655d) و[تفاصيل الكشف POS-41](https://github.com/e-proo/pos/commit/18fd282e1a2be6f5db04d92bf218db88989cc83f).

- من ملف العميل أو المديونيات أو ملخص الأرصدة اختر «تحصيل دفعة». راجع الاسم والرصيد، أدخل المبلغ وحدد طريقة القبض. يظل اختيار دين محدد متاحًا من صفه في ملخص الأرصدة. لا يُقبل مبلغ يتجاوز المديونية، ولا تنشأ دفعة مقدمة.
- يستخدم التوزيع وقت نشوء الدين opened_at، بما فيه الرصيد الافتتاحي. عند التطابق يسبق الافتتاحي ثم يُستخدم المعرّف تصاعديًا داخل النوع. يُخصم المحصّل سابقًا وأثر المرتجعات قبل التوزيع. لا تتغير تواريخ المبيعات أو الاستحقاق أو قواعد رد المبيعات بعد التحصيل.
- يحمل أول تخصيص رقم السند العام ومفتاح الطلب وإجمالي الدفعة ورصيد الحساب بعدها. ترتبط بقية التخصيصات به عبر parent_receipt_id. مجموع amount في التخصيصات هو المقبوض. لا تجمع account_amount معه. تظل دفعات المبيعات مرتبطة بفواتيرها ويظل الافتتاحي مستقلًا. يحسب كشف العميل وسجل التحصيل السند مرة واحدة وتسجل حركة واحدة في الوردية. عند تقسيم تقارير المقبوضات حسب المصدر قد يظهر نصيب الافتتاحي ونصيب المبيعات في بندين منفصلين.
- من ملف العميل اختر «كشف تفصيلي بالأصناف» ثم حدّد الفترة أو كامل الحساب. يبدّل المستخدم إلى الملخص مع الحفاظ على الفترة. تعمل الطباعة وحفظ PDF وExcel وCSV عند تفعيله. تعرض التفاصيل المبيعات المكتملة والمرتجعات، مع الوقت والمرجع والصنف والكمية والسعر والخصم والصافي، والضريبة المضافة والتقريب عند وجودهما. لا تُضاف المبيعات المدفوعة إلى المديونية. تُقرأ أسماء الأصناف من الدليل الحالي لأن السجل التاريخي يحفظ الكمية والسعر دون لقطة للاسم. يتوقف الكشف التفصيلي إذا تجاوز 5,000 مستند أو 5,000 سطر صنف، إضافة إلى حد الحركات السابق. لا يُصدّر كشفًا جزئيًا.

#### متطلبات الترقية

1. في بيئة تجريبية محلية منفصلة، تحقّق من النسخة الاحتياطية والاستعادة ومن حالة الترحيلات `php spark migrate:status`. طبّق `php spark migrate` بعد مراجعة قائمة الانتظار وقبل فتح الواجهات الجديدة. الترحيل الجديد `20261222010000_CustomerAccountCollections` يضيف أعمدة اختيارية للسندات، ومفتاحًا مرجعيًا وقيدًا للتحقق من لقطة الرصيد. لم يتطلب تغيير السندات السابقة.
2. لا تتراجع إلى إصدار يعرض كل تخصيص كسند مستقل بعد تسجيل دفعات الحساب. يرفض الترحيل إزالة الأعمدة بعد استخدامها. عند حدوث مشكلة أوقف الكتابة وراجع السندات والوردية قبل أي استعادة. لم تطبّق هذه الجولة على قاعدة المتجر.

#### نتائج التحقق المعزول

- [اختبار الحساب](../tools/acceptance/pos-account-payment.py) على MariaDB مع ترحيلات كاملة وقاعدة فارغة محلية باسم pos_account_test4. يَستخدم إعدادات [اختبار المطابقة](../tools/acceptance/pos-42-reconciliation.py) وPOS_CHROMIUM_EXECUTABLE وPOS_EXTRA_EXPORT_FORMATS=on. نجحت 117 عملية تحقق شاملة إعداد بيانات الاختبار، منها عرض 320 و390 و1280px، وإعادة الطلب، والزيادة والتعارض، ودفع الرصيد المتبقي بالبنك. شملت تجربة مستقلة إدخال مبلغ وحفظ السند من ملف العميل بعرض 390px، وتجربة عرض خمسة مستندات بينها شراء نقدي ورد نقدي.
- رصيد 45,000.00 ودفعة 34,000.25. التوزيع 15,000.00 افتتاحي و15,000.00 على الآجل بعد المرتجع و4,000.25 على المختلط. المتبقي 10,999.75. في اختبار منفصل عبر خادمي PHP وجلسَتين مستقلتين على قاعدة واحدة، تسابق طلبان بنكيان مختلفان كل منهما 34,000.00 مقابل 45,000.00. تم أحدهما ورُفض الآخر برمز 409 وسُجلت حركة بنكية واحدة.
- نجح 85 تحققًا في [فحص الكشف](../tools/acceptance/pos-41-statement-export.py) و122 في [فحص التقارير](../tools/acceptance/pos-43-customer-reports.py) و7 في اختبار نموذج التحصيل. نجح 42 اختبار PHPUnit موجّهًا مع 92 تحققًا وتنبيه تقادم واحد. يشمل [اختبار النموذج](../tests/Models/CustomerCollectionTest.php) فشل تخصيص ثانٍ وتراجع الأول، وترتيب تاريخين عكس ترتيب المعرّف، واحتساب الدفعة مرة واحدة عبر فاتورتين.
- تمت مراجعة صفحات PDF عربية مولّدة من Chromium ببيانات تجريبية. لم تُختبر الطابعة والهاتف الفعليان أو حزمة المشروع الكاملة في هذه الجولة.

### Statement workspace follow-up (2026-12-23, Yemen)

The period/itemized statement previously rendered a standalone HTML document, which bypassed
the POS navigation and visual identity. Both modes now use the authenticated shared header,
customer workspace navigation, shared workspace controls, visible PDF/Excel actions,
period chips, date filters, and consistent summary/table styling. On narrow screens, both
ledger and item tables reflow into labeled cards in the page scroll flow. A4 print CSS hides
the application navigation/actions and restores table layout with repeating headers.
No ledger query, permission, export calculation, or migration changed.

- Local isolated MariaDB/PHP acceptance: `tools/acceptance/pos-statement-workspace.py`
  passed all 153 checks (including cash-shift and POS-42 reconciliation fixtures).
  Both statement modes and three periods preserved the ledger values, references, row count,
  valid RTL Excel, CSV totals, and unchanged financial/inventory checksums.
- PHP lint, CSS parsing, Python syntax and frontend build passed.
- Mobile/desktop browser assertions have been added to the account-payment acceptance
  and existing journey selectors updated for direct Excel download. This environment
  could not launch Chromium (Unix socket denied), so visual layout and actual PDF
  rendering for this change remain unverified on a browser/device.

### Branded independent A4 customer statement PDF (2026-12-23)

The previous print action called the browser's print command on the HTML workspace.
It could include development overlays and browser-generated URL/date headers. The action
now opens a compact scope picker (itemized purchases/returns, transaction history, or both),
fetches only the selected authorized data for the same period, and creates a standalone
PDF using the existing local jsPDF/AutoTable/Arabic fonts and bidi implementation.
The PDF includes the configured store name, logo (storefront fallback), address and phone,
customer name without internal ID, amount summaries, currency, RTL tables and document-owned
page numbers. No web page, application controls, browser URL or Herd overlay are incorporated.
The document can be opened in the device PDF viewer for printing, or downloaded directly.

- `tools/acceptance/pos-statement-pdf.py`: 188 successful checks including the prior statement,
  shift and reconciliation suites. All three scopes produced actual A4 PDFs; signed movements,
  dates, closing totals, itemized purchases, and RTL data were checked by inspecting PDFs.
  A synthetic longer document paginated over 20 pages. Unauthorized requests, invalid
  scopes and periods were denied; financial/inventory checksums remained unchanged.
- Inspected rasterized actual Arabic PDF pages for all scopes, embedded logo, clear totals,
  section separation and pagination. No real shop data was used.
- PHP/JavaScript/Python syntax, translation keys, CSS parsing and frontend build verified.
  Live browser-dialog and physical printer acceptance are not claimed; browser acceptance
  assertions were prepared in `pos-account-payment.py`.
- No database migration or new dependency is required.

### Store-wide print font selection (2026-12-23, Yemen)

Office → Print settings allows administrators to select and preview Tajawal, IBM Plex
Sans Arabic, Noto Sans Arabic or Cairo. Tajawal is used when the setting is absent or
invalid, including existing stores without a migration. Saving uses the existing
app_config key-value store and immediately refreshes settings. The shared browser
document style applies the chosen typeface to printed receipts, vouchers, A4 reports
and the isolated supplier statement print view. The dedicated customer PDF renderer
and table PDF export adapter embed the selected local font. No Internet connection
is needed. The dedicated barcode label font setting and separate legacy email-only
Dompdf attachments are unchanged.

Both weights of each bundled OFL font preserve Arabic OpenType shaping and include
the 125 basic Arabic presentation characters. Tajawal and Cairo missing isolated
forms are aliases of their original base glyphs; all connected forms remain intact.
The derived faces are renamed and original OFL notices and source hashes included.
See public/fonts/pos-print/README.md and the reproducible generator.

- tools/acceptance/pos-print-fonts.py: 227 successful checks, including the existing
  statement, shift, reconciliation and native PDF suites; default on a fresh DB,
  all four persisted choices, report API and receipt selection, real A4 PDF
  rendering with signed balances and embedded fonts, table-PDF adapter output,
  invalid/array input, CSRF, and non-admin Office access denial.
- Visually inspected real PDF samples for all four fonts, notably the repaired
  Tajawal and Cairo, and the larger statement table text. All eight faces have
  complete basic presentation mappings and GSUB/GPOS tables.
- PHP/JavaScript/Python syntax, CSS parsing, and frontend build verified. Physical
  printer/browser layout tests are still field acceptance; the PDF renderer
  itself was exercised directly. No financial records changed and no DB migration.

### Arabic PDF glyph order follow-up (2026-12-23)

The reported examples سالم، بالكامل، بقالة، المالية were reproducible on jsPDF 4.2.1:
the old adapters manually shaped/reordered Arabic, then jsPDF's automatic preProcessText
Arabic parser shaped the visual text again, creating an incorrect lam-alef ligature.
The shared pos-pdf-text adapter now removes only that automatic callback per PDF instance,
shapes/reorders each already-wrapped logical line exactly once, and measures the exact
visual glyphs for alignment. LTR runs (dates and times, signed numbers, currency abbreviations,
references and SKUs) are isolated for bidi processing; invisible isolation controls are
removed before rendering. Actual lam-alef ligatures remain correct. Both statement PDFs
and table PDF exports use the same adapter.

- tools/acceptance/pos-pdf-arabic-text.cjs: 80 successful assertions on the four local fonts:
  exact visual glyph sequences, proper lam/alef distinction, mixed directions, multiline
  wrapping, measurement, retained unrelated callbacks and independent document handling.
- tools/acceptance/pos-pdf-arabic-report.py: 76 successful checks across real A4 statement
  PDFs and table PDF adapter output; extracted the exact Arabic words, dates, references,
  signed amounts and balances on all four faces. Visually inspected the corrected Tajawal
  document. The PDF example contains synthetic data.
- JS syntax, PHP view lint, and Gulp debug/prod JS asset builds passed. The existing
  DB-backed acceptance assertions were strengthened but the full PHP suite was not
  rerun during this fix (dependency download delay). No DB, financial logic or font files changed.
