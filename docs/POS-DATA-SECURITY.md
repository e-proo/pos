# POS — حماية البيانات والملفات

هذه المرحلة تكمل ضبط الصلاحيات والجلسات والمسارات في فرع التطوير. لا تتضمن تعديل مخطط قاعدة البيانات ولا إعادة حفظ البيانات التاريخية.

## ما تم تغييره

- مسارات الملفات: جذر الويب المدعوم هو `public/`، مع منع الملفات المخفية وملفات الإعدادات والنسخ الاحتياطية والسجلات والمجلدات الخاصة وملفات PHP غير نقطة الدخول. أضيف موجه محلي محمي إلى `tools/serve-pos.php`، مع قواعد Apache وتوثيق Nginx. الخادم المحلي للتجربة فقط؛ التشغيل التجاري يتطلب إعداد خادم فعلي وجدار حماية وشبكة خاصة.
- رفع الصور: التحقق من الاسم والامتداد ومحتوى الصورة وحدود الحجم والأبعاد، فك الصورة وإعادة ترميزها باسم عشوائي، دون الكتابة فوق ملف سابق أو قبول مسارات خارج مجلد الصور. تنظيف الصورة المنشأة إذا فشل الحفظ. شعار المتجر يقبل PNG/JPEG/GIF، وصور الأصناف تدعم WebP إذا كانت مفعلة. لا يسمح برفع SVG أو ملفات قابلة للتنفيذ. الصور التاريخية غير الصالحة لا تُعرض عبر نقطة المصغرات.
- استيراد CSV: حد أقصى 5 MiB و20,000 سجل و256 عمودًا، UTF-8 ومنع البيانات الثنائية، رفض أسماء أعمدة مكررة لاستيراد الأصناف، والتحقق من مرجع صورة الصنف. تبقى الحدود الأشد لأرصدة الافتتاح سارية. منع تفسير النص المبتدئ بعلامة صيغة في تصدير كشوف الموردين CSV، بما يشمل محارف التحكم والمسافة؛ تصدير XLSX الحالي يحفظ النص في خلايا نصية.
- الصلاحيات: إخفاء تكلفة الشراء من اقتراحات البحث في شاشة البيع لموظف المبيعات الذي لا يملك صلاحية الأصناف أو الاستلام أو تقارير المبيعات. التحقق من أن معرّف الموظف يعود لموظف فعلي نشط، لا لسجل شخص عميل أو مورد. منع إعادة تعريف الفلاتر الداخلية بواسطة معاملات الطلب؛ حصر ترتيب الجدول في تصاعدي/تنازلي والأعمدة المسموح بها. تظل صلاحيات التقارير الحالية سارية.
- الأسرار والأخطاء: عدم إرسال كلمة المرور المشفرة أو نسخة التجزئة إلى بيانات العرض المشتركة؛ عدم إعادة عرض مفتاح CAPTCHA السري (الفراغ يبقي القيمة الحالية). إخفاء تشخيص PHP وCodeIgniter عبر HTTP حتى في التطوير، مع إبقائه في CLI؛ رفض HTTP عند تفعيل بيئة testing، وتسجيل أخطاء الاستيراد داخليًا بدل إظهار تفاصيلها للمستخدم.

## إعادة الفحص

- `tools/acceptance/pos-data-security.py` مع قاعدة بيانات اصطناعية منفصلة وخادم loopback محمي. يشمل طلبات الملفات الخاصة والصور الصحيحة والمزورة وCSV والتصريح والتصفية وحقنًا شكليًا للاستعلامات وعدم كشف تفاصيل الأخطاء.
- `tools/acceptance/pos-data-boundaries.sh` يختبر رفض جذر ويب خاطئ ورفض بيئة testing عبر HTTP، دون الاتصال بقاعدة بيانات.
- تشغيل الخادم المحلي: `php -S 127.0.0.1:8091 -t public tools/serve-pos.php` من جذر المستودع. لا تستخدم جذر المستودع كجذر الويب. لا تعرض الخادم التجريبي للإنترنت.
- نتائج الاختبار الفعلية أدناه. الحماية لا تعني ضمانًا مطلقًا ضد الثغرات. قواعد Apache/Nginx تحتاج تجربة إعداد الخادم الحقيقي (لا يتوفر الخادمان في بيئة الاختبار الحالية). لا يفترض أن قواعد Apache تؤثر على Herd/Nginx أو خادم PHP دون تفعيل إعداداته الخاصة.

## Evidence — 2026-12-24, isolated PHP 8.4.29 / MariaDB 11.8.9 / CodeIgniter 4.7.7

- PHPUnit full candidate: 8,210 tests, 13,546 assertions, no failures/errors; one PHPUnit deprecation. Targeted verification of final controller/media adjustments is recorded below.
- Sensitive-data HTTP suite: 62 PASS, including valid BOM opening balance CSV preview, binary rejection, no unauthorized financial writes and malformed query HTTP 422; route authorization 191 PASS; CSRF 55 PASS; wrong document root and HTTP testing mode 2 PASS.
- Built local assets and repeated real Chromium PDF workflows: sales/returns/collections 204 PASS, purchasing/supplier vouchers 75 PASS. No internet access was allowed by those browser tests.
- The legacy Phase 1 script did not complete: after the actual cash sale passed, an older HTML receipt display assertion failed before the prerequisite for the standalone POS-8 scenario. The new actual native PDF suite passed; the separate sensitive-data suite explicitly tested the opening CSV boundary without committing an opening balance. The old Phase 1 assertion is not counted as passed.
- Unified administrative PDF/Excel/grid and financial reconciliation: 173 PASS. The filtered receivables export matched the reconciled 45,000 YER balance; restricted cashiers were denied and print/export actions did not modify source records.
- Total successful HTTP/browser/boundary checks across the suites above: 762 (not counting the legacy failed assertion or earlier intermediate attempts).
- Final exact backend verification (Items, Config, customers CSV, employees, sales, inventory, routing, reports and customer exports): 251 tests / 2,517 assertions, no failures/errors, one PHPUnit deprecation (exit 0). The full candidate and final focused suites are separate, not added together as unique tests.
