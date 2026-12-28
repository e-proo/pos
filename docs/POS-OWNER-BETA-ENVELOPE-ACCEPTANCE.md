# Owner-only Beta single-file field acceptance

This is independent of the commercial Stable builder and Authenticode publisher approval. The ordinary Beta ZIP and signed POS root/manager already accepted on the owner's Windows workstation are inputs to a future actual owner test. Do not publish, sign commercially, install, or trust a certificate automatically.

1. Prepare an independently verified distribution inventory and reviewed Beta payload via the existing `New-PosCustomerInstallerPayload.ps1`. Match the exact owner Beta public root, runtime/application and initial signed manager; protect the distribution and inputs. The new Beta builder consumes this container, not any installed system or existing store database.
2. `New-PosOwnerBetaEnvelopeCandidate.ps1` requires the explicit `-ConfirmOwnerBetaOnly`, independent inventory/profile/root pins, exact pinned NSIS 3.13, DER certificate SHA and thumbprint. It rejects Stable, incorrect Beta root, and missing confirmation; only a short-lived self-issued certificate named `CN=POS Owner Beta Test Only` is accepted for this owner pilot. No private key accepted. It outputs `POS-Owner-Beta-UNSIGNED.exe` and receipt with `owner_test_only=true`, `commercial_approved=false`, `windows_signing_completed=false`.
3. This is an unsigned candidate, not an installable delivery. The owner must independently approve the exact candidate and narrowly scoped temporary Windows certificate trust on his own test PC if that path is chosen. Never ask the user to lower Windows protections or trust a CI certificate. Commercial delivery still requires actual approved publisher identity, signed exact Stable candidate and separate field acceptance.
4. The separate owner envelope and guarded, random `POS-OwnerBeta-Stage-` location verify exact Authenticode certificate and protected ACL, inventory/profile before opening the actual prepared Beta wizard, and remove only their staging directory after it closes. Beta UI remains clearly laboratory-only. The commercial trust guard remains unchanged; only the common visual branding is applied to the Stable builder. No authorization boundary is relaxed.
5. The isolated CI fixture intentionally uses ephemeral credentials and synthetic payloads: explicitly reject stable/incorrect root/unsigned input; sign only a disposable fixture copy inside CI, open ordinary interactive prepared wizard, cancel without running the engine, confirm services unchanged and stage cleanup. No CI certificate or signed fixture is delivered to the owner.

Next when the owner returns: resolve reviewed actual initial Beta payload bytes and root from the existing owner's signed delivery; prepare the actual inputs and build exact candidate, review explicit test signing/trust steps separately. The user's previous laptop installs, management tests and verified data remain untouched.


## الهوية وتجربة الاستخدام

- الاسم الموحد: **نظام نقاط البيع | POS**. الأيقونة متعددة المقاسات هي أيقونة المتجر الموجودة أصلًا في التطبيق، ويُثبت SHA-256 عند إعداد الحمولة والبناء.
- نافذة المثبت عربية RTL؛ اختيار المسارات بجانب حقلها، والأزرار المعطلة تظهر بلون محايد، والإزالة الفعلية باللون الأحمر بعد استيفاء الضوابط فقط.
- ملف EXE يضم وصفًا عربيًا وإصدارًا رقميًا مطابقًا للإصدار، ويُميز اختبار المالك عن التوزيع التجاري. لا يُعد الاسم أو الأيقونة اعتمادًا للناشر.
- يشمل الاختبار المركّز بيانات EXE، الأيقونة، فتح المعالج الفعلي وإغلاقه دون تثبيت. القبول الفعلي على جهاز المالك يبقى مستقلًا.

### اختصارات Windows ومركز الصيانة

عند تركيب تطبيق موقع يحتوي الأيقونة الأصلية ذات البصمة المثبتة، تُحفظ نسخة عامة منها تحت `config/branding/pos.ico`. يُسمح لمستخدمي Windows بقراءة هذا الملف العام وحده، دون تعديل المجلد أو وصول إلى المفاتيح والبيانات. اختصار البيع ومركز الصيانة في التركيب الجديد يستخدمان الأيقونة؛ أداة إزالة المختبر تتحقق من النص القديم أو النص الجديد المطابق فقط. لا تُعدل الاختصارات الحالية تلقائيًا. يجب توقيع مدير حديث للتركيب الأول حتى تظهر واجهة الصيانة الحديثة من أول تشغيل؛ لا يُعاد استخدام نسخة المدير القديمة لمجرد أن المثبت الجديد أصبح جاهزًا.
