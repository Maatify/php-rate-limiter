# #262 — مشاركة حصة الـfallback المحلي بين البيئات داخل عملية PHP واحدة: دراسة تحقق وتصنيف ومقترح

**دراسة فقط.** لا يتغير شيء تحت `src/` ولا العقود ولا الافتراضيات ولا الـpin. الاختبار والدعم والمشغّل هنا وصفٌ للسلوك الحالي، لا إثبات أنه مقصود. أي تغيير في العقد ينتظر قرار الـOwner. #262 تبقى مفتوحة.

## 1. الهوية

| البند | القيمة |
|---|---|
| الريبو / remote | `Maatify/php-rate-limiter` — `origin = https://github.com/Maatify/php-rate-limiter.git` |
| الأساس | `main@d7d0ad9bd6f022ddbd8577f392e780bfb7a59c5a` (دمج #271)، الشجرة `44d4a527ad6432c85c1bddee8f3e227735b5d9ef`؛ الـindex وشجرة العمل نظيفان عند البدء، و`origin/main` لم يتحرك. CI على الأساس 17/17 |
| SHA المصدر الذي شُغّلت عليه الأدلة النهائية | `e3c89ff4447ca373ccbdf3fed8f4803d030fb699` (الشجرة `85049649e7dabed802306652c168ecf7df2d8036`): الأساس `d7d0ad9b` + الاختبار والدعم والمشغّل بعد تصحيح مراجعة الـLead (F272-01/02). **لا فرق تحت `src/` عن الأساس.** بعده تُضاف الأدلة والوثيقة فقط. الرؤوس المراجَعة سابقًا: `1c2b5b44` (فشل فيه PHPStan الأدنى على CI سطرا 242-243 من الاختبار: `$pipes` بلا نوع؛ صُحح بتعليق `@var`) و`53b2ce9e` (CI 17/17). الأدلة الخام الأولى قيست عند `e1e0d931` ثم أُعيد قياسها كلها عند `e3c89ff4` بالمشغّل المصحَّح؛ الاختبار نفسه سلوكيًا ولا فرق بين النتائج |
| المعايير | Selective Pinned Adoption على `ebcf55b0591db61d18a1407bc3effef0197b388f` دون تحديث. مسار §10.1: `AGENTS.md` ثم `STANDARDS_MANIFEST.md`، والنطاق `investigations/` والاختبار؛ المجموعة المحلية فقط، دون اتصال بـupstream. Governance Helper داخل Docker على clone نظيف عند `dc510e67` (الأساس + الاختبار الأول؛ لا تغيير في حوكمة بعده): `mechanical_status = VALID`، `errors = []`، `explicit_exceptions_overrides = []` ([`raw/governance-helper.json`](https://github.com/Maatify/php-rate-limiter/blob/5946e1addfa8a334fa0dd0f02921908818f5f30f/investigations/fallback-env-scope-262/raw/governance-helper.json)). (التشغيل داخل شجرة العمل المتفرعة نفسها يفشل بـ`ambiguous-manifest` لوجود نسخ أخرى تحت `.claude/worktrees`، فشُغّل على clone خارجها.) |
| Decision Preflight | **DEC-011** (اسم الـpolicy namespace الـfallback؛ القواعد typed)، **DEC-015** (4096 موضوعًا لكل population، overflow محافظ، تنظيف الانتهاء، تصنيف فشل التخزين: `BackendFailureException` فقط يدخل fallback)، **DEC-041** (ملكية الطلب: كل رسم بموارد مستقلة، لا نداء متداخل هنا). لا قرار جديد ولا تعديل لقرار |
| البيئة | Docker فقط: `maatify-rl-php64:local` (PHP 8.4.27، `PHP_INT_SIZE=8`، linux/arm64) و`maatify-rl-php32:local` (PHP 8.4.27، `PHP_INT_SIZE=4`، تحت محاكاة linux/386 فالأزمنة تقريبية — لا تُستنتج منها أرقام زمنية هنا أصلًا). **لا Redis**: الـbackend مخزن اصطناعي تحت سيطرة الاختبار (التكليف: «لو استخدمت Redis»)، فلا إصدار Redis ولا عميل يُربط بالأدلة |

## 2. ما تنص عليه المكتبة (النص)

- `RateLimiterConfig::environmentScope()`: «Non-blank namespace included in derived keys» (`src/Config/RateLimiterConfig.php`)؛ المرجع الحزمي: «the non-empty environment scope used by the default composition». أي أن النطاق **مفهوم كجزء من اشتقاق مفاتيح التخزين**. لا نص في `docs/` ولا README ولا DEC-011/015 يقول إن بيئتين تتشاركان عملية PHP واحدة مدعومان أو غير مدعومين، ولا يذكر الـfallback المحلي نطاق البيئة.
- `docs/FAILURE_SEMANTICS.md` و`LocalFallbackLimiter`: «Fallback counters are namespaced by policy identity (`BlockPolicyInterface::getName()`), not by configuration content»؛ العدّادات «process-local». والكود: `namespace = 'fallback:' . sha256(policy->getName())` — **لا يدخل `environmentScope`**، ولا يصل أصلًا إلى `LocalFallbackLimiter::evaluate()`: `RateLimiterEngine` لا يحمل نطاق البيئة (يحمله `EvaluationPipeline` كحقل خاص). الاستنتاج من النص والكود (لا من القياس): الحالة الساكنة `static` مشتركة بين كل رسم في العملية بحسب اسم الـpolicy فقط.

## 3. الطريقة

[`tests/System/FallbackEnvironmentScopeSharingStudy262Test.php`](../../tests/System/FallbackEnvironmentScopeSharingStudy262Test.php) (13 اختبارًا) ودعمه `tests/Support/Study262/`. كل رسم مبني بـ`RateLimiterBuilder` العام، بمخزن rate-limit ومخزن correlation ومخزن circuit وemitter وساعة (`FixedClock` عند `2025-01-01 12:00:10 UTC`) **مستقلة**. السياسة: `FAIL_OPEN` بقاعدة `IP_PREFIX` حدّها 2 ونافذتها 600s (وقاعدة UA لازمة لـAPI_OVERUSE بحدّ غير قابل للبلوغ)، فالمتوقع من الباب الأول: سماحان ثم `HARD_BLOCK` بـ`Retry-After = 590` (الثواني المتبقية من النافذة 600 المحاذية للـepoch). الاختبارات تكتب `evidence.jsonl` (مدخلات ونتيجة متوقعة حالية ومرصود). الحالة الساكنة تُصفّر قبل كل سيناريو وتبقى بين نداءات السيناريو الواحد. الحصة تُقرأ **باستقلال** بـReflection على عدّادات `LocalFallbackLimiter` ومواضيعها المتتبعة، وحالة الـcircuit من مخزن الـcircuit نفسه (`load()`)، لا من الرد.

## 4. النتائج المرصودة

(`PHP_INT_SIZE` 8 و4 **متطابقتان** بعد استبعاد pid والإصدار؛ [`raw/run-64/`](https://github.com/Maatify/php-rate-limiter/tree/5946e1addfa8a334fa0dd0f02921908818f5f30f/investigations/fallback-env-scope-262/raw/run-64) و[`raw/run-32/`](https://github.com/Maatify/php-rate-limiter/tree/5946e1addfa8a334fa0dd0f02921908818f5f30f/investigations/fallback-env-scope-262/raw/run-32): `OK (13 tests, 4167 assertions)` على كل منهما **مع** تسجيل الأدلة (`STUDY_262_EVIDENCE`، 13 تأكيدًا إضافيًا لكتابة السجل)؛ و`OK (13 tests, 4154 assertions)` **بدون** التسجيل (التشغيل العادي في CI). الرقمان من تشغيلين مختلفين لا من قياس واحد.)

| # | السيناريو | الدخل | المرصود | الصنف |
|---|---|---|---|---|
| S01 | رسم واحد | production ×3 | ALLOW, ALLOW, HARD_BLOCK (`fallback_limit_exceeded`, block 2, Retry-After 590)؛ العدّادات `[3,3]` (واحد لكل قاعدة) | ضابط نجاح/أساس |
| S02 | بيئة واحدة، رسمان | A(prod)×2 ثم B(prod) | B: **HARD_BLOCK** — الحصة مشتركة | السلوك الموثّق (DEC-011) |
| **S03** | **بيئتان، رسمان، العملية نفسها** | A(production)×2 ثم B(staging) أول نداء له | B: **HARD_BLOCK**، Retry-After 590؛ عدّادان فقط `[3,3]` (لو كان لكل بيئة namespace لظهرت أربعة) | **المرصود محل #262** |
| S04 | تناوب | A,B,A,B | ALLOW, ALLOW, HARD_BLOCK, HARD_BLOCK — عدّاد واحد بترتيب الوصول | امتداد S03 |
| S05 | الحصة مقابل الـcircuit | A×3 ثم B | B مرفوض بحصة A؛ حالة الـcircuit: A=`OPEN`، B=`null` قبل ندائه ثم `CLOSED` بعده — **الـcircuit لكل رسم والحصة مشتركة** | فصل الحصة عن الـcircuit |
| S06 | ضابط: اسم policy مختلف | A(production, P)×2 ثم B(staging, P_other) | B: ALLOW؛ أربعة عدّادات | عزل مؤكد |
| S07 | ضابط: موضوع (IP) مختلف | A×2 على IP1 ثم B على IP2 | B: ALLOW؛ أربعة عدّادات | عزل مؤكد |
| S08 | ضابط: backend سليم | production ×5 | كلها ALLOW بـ`failureMode = NORMAL`؛ **صفر عدّادات** | الحالة السليمة لا تلمس الحصة |
| S09 | ضابط: خطأ غير تشغيلي | `RuntimeException` ×3 على production ثم staging typed ×3 | الاستثناء يصل للمتصل ثلاث مرات؛ العدّادات **صفر** بعدها؛ ثم staging: ALLOW, ALLOW, HARD_BLOCK (حصة كاملة) | غير التشغيلي لا يستهلك الحصة (DEC-015) |
| S10 | الانتهاء | بعد استنفاد A، ساعة الرسمين إلى 12:10:00 | staging: ALLOW, ALLOW, HARD_BLOCK؛ عدّادات جديدة `[3,3]` — التنظيف والنافذة بالزمن لا بالبيئة | تنظيف الانتهاء |
| S11 | سقف 4096 وoverflow | حدّ 1؛ production يملأ 4096 IP، ثم IP جديد من production، ثم IP جديد من staging، ثم IP جديد من staging/policy آخر | 4096 موضوعًا لكل population (8192 للقاعدتين)؛ أول جديد من production: ALLOW (دخل overflow)؛ **staging الجديد: HARD_BLOCK (Retry-After 590) — يشارك الـoverflow bucket نفسه**؛ policy آخر: ALLOW | السقف والـoverflow مشتركان بين البيئات |
| S12 | المسار المتقدم | `EvaluationPipeline` + `RateLimiterEngine` مباشرة، بيئتان | ALLOW, ALLOW, HARD_BLOCK — نفس المشاركة | الـAdvanced Path |
| S13 | عملية PHP منفصلة | production ×3 في الأب (الثالث مرفوض)، ثم عملية ابن جديدة بـstaging ×3 | الابن (pid مختلف): ALLOW, ALLOW, HARD_BLOCK — **حصة كاملة خاصة به**؛ حالة الأب لم تتغير | معنى process-local |

**ضوابط الدليل.** (أ) تحكم المشغّل: تشغيل بـ`--filter` لا يطابق شيئًا يخرج بالرمز 76 («No tests executed»، `evidence has 0 lines`)، لا بصفر ([`raw/control-no-test-executed.log`](https://github.com/Maatify/php-rate-limiter/blob/5946e1addfa8a334fa0dd0f02921908818f5f30f/investigations/fallback-env-scope-262/raw/control-no-test-executed.log)). (ب) طفرة (mutation): جعل namespace الـfallback يضم `spl_object_id($policy)` — أي عزلًا مصطنعًا بين الرسوم — يُفشل **سبعة** اختبارات بالضبط (S02,S03,S04,S05,S10,S11,S12) ويُبقي الضوابط (S01,S06–S09,S13) خضراء ([`raw/mutation-namespace-per-policy-object.log`](https://github.com/Maatify/php-rate-limiter/blob/5946e1addfa8a334fa0dd0f02921908818f5f30f/investigations/fallback-env-scope-262/raw/mutation-namespace-per-policy-object.log))؛ أي أن الاختبارات تكشف العزل لو وُجد. (ج) PHPStan max وPHP-CS-Fixer وPER-CS 3.1 والمسافات: نظيفة محليًا على PHP 8.4.27. PHPStan الأدنى المدعوم: **فشل على CI** عند `1c2b5b44` (`$pipes` في الاختبار) ونجح عند `53b2ce9e` (CI 17/17)؛ لم يُنزَّل `phpstan.phar` 2.0.0 محليًا لأن بيئة التشغيل رفضت التنزيل. (د) المشغّل نفسه: [`selftest.sh`](selftest.sh) — 28 ضابطًا ناجحًا على المشغّل المصحَّح ([`raw/runner-selftest.log`](https://github.com/Maatify/php-rate-limiter/blob/5946e1addfa8a334fa0dd0f02921908818f5f30f/investigations/fallback-env-scope-262/raw/runner-selftest.log))، وعلى المشغّل القديم عند `53b2ce9e` يفشل 15 ضابطًا ([`raw/runner-selftest-before-f272-01.log`](https://github.com/Maatify/php-rate-limiter/blob/5946e1addfa8a334fa0dd0f02921908818f5f30f/investigations/fallback-env-scope-262/raw/runner-selftest-before-f272-01.log)): وجهة مرتبطة رمزيًا تُفرَّغ، وملف سابق يُفرَّغ قبل رفض آخر، وفشل `git status` يمر بنجاح. بعد التصحيح كل فحص (المعطيات، هوية المصدر، الوجهة، أولية الآثار) قبل فتح أي ملف للكتابة، وتبقى بايتات الدليل الموجود عند أي رفض، والخروج غير صفري عند فشل أي أثر أو `git` أو عدد السجلات، وDocker بلا شبكة.

## 5. التصنيف (مدى الوصول والأثر)

**المقيس.** في عملية واحدة، رسمان بنفس اسم الـpolicy ونطاقَي بيئة مختلفين **يتشاركان** حصة الـfallback المحلي وسقف 4096 والـoverflow bucket (S03–S05، S11، S12)؛ ولا يتشاركان إلا بمفتاح الـpolicy والموضوع (S06، S07)؛ وعملية منفصلة لا تتشارك شيئًا (S13).

**ما يستنتجه التقرير (لا قياس عليه، ومحدود بما قيس).**

- *الوصول:* لا يظهر إلا لمن يستضيف رسمين `RateLimiterBuilder` بنطاقَي بيئة مختلفين وباسم policy واحد في عملية PHP واحدة، **وأثناء عطل تشغيلي typed** في الـbackend (أو دائرة غير مغلقة) وعلى policy لها إعداد fallback صالح بنمط `FAIL_OPEN`/`DEGRADED_MODE`. الحالة السليمة لا تلمس الحصة (S08). أنماط النشر التي تُبقي عمليةً حيّةً بين الطلبات هي المرشحة للتعرض؛ أما أنها موجودة عند مضيف بعينه فلا تقيسه الدراسة.
- *الأثر في الحالات المقيسة فقط:* في السيناريوهات الـ13، بساعة **ثابتة واحدة** وإعداد fallback **متطابق** في الرسمين، العدّاد يزيد ولا يقل، فحصة البيئتين معًا تساوي حدًّا واحدًا بدل حدّ لكل بيئة، ورُفض نداء كان يُسمح لو عُزلت الحالة (S03، S04). **هذا لا يُعمَّم** إلى إعدادات fallback مختلفة بين الرسمين (حدود/نوافذ مختلفة على القاعدة نفسها تشارك مفتاحًا واحدًا بينما يطبّق كل رسم حدّه — لم يُقَس) ولا إلى ساعات مختلفة: تنظيف الحالة الساكنة (`gc`) يستعمل الساعة الممرّرة في النداء، فقد يحذف رسمٌ بساعة متقدمة عدّادات رسم آخر (قياس S10 بساعتين متساويتين فقط). فلا يصح القول «تقييدي دائمًا»، ولا «لا تجاوز» خارج المقيس.
- *العزل بالموضوع قبل السقف وبعده:* S07 يثبت عزل موضوع مختلف **قبل** بلوغ سقف 4096 فقط. بعد بلوغه، S11 يثبت أن المواضيع **الجديدة** من أي بيئة تتشارك الـoverflow bucket نفسه ويُرفض منها ما يلي أول واحد، ولو كان موضوعها مختلفًا عن مواضيع البيئة الأخرى.
- *لا استنتاج عن السرية.* حذفتُ ما كان مكتوبًا عن «العدّادات لا تحمل بيانات خام». الدراسة تقيس الحصة لا السرية، ومفتاح العدّاد النهائي يختلف عن فهرس المواضيع المتتبَّعة في الذاكرة.
- *الموثّق مقابل المدعوم:* لا نص صريح في الوثائق يتناول استضافة بيئتين في عملية واحدة (غياب نص)، وهذا **غير** إعلان سياسة دعم أو منع: لا توجد سياسة معلنة في أي اتجاه. السلوك المقيس ينتج عن DEC-011 كما كُتب (الهوية = اسم الـpolicy)، والحكم على كونه مدعومًا قرار للـOwner (§7).

## 6. البدائل والأثر (استنتاج، لا قياس إلا حيث ذُكر)

| | A — توثيق السلوك الحالي | B — إدخال نطاق البيئة في namespace الـfallback | C — رفض البناء المتعارض |
|---|---|---|---|
| ما يتغير | وثائق فقط (`FAILURE_SEMANTICS.md`، المرجع الحزمي، وتنقيح DEC-011/015 بنص واضح: الهوية = اسم policy وحده، وعليه عملية واحدة = نطاق بيئة واحد أو أسماء policy مميّزة) | `RateLimiterEngine` يتلقى النطاق (من `Builder` يتوفر `config->environmentScope()`) و`LocalFallbackLimiter::evaluate()` يُدخله في `namespace()`؛ تعديل DEC-011/015 | سجل ساكن للرسوم؛ `build()` يرفض اسم policy موجودًا بنطاق آخر |
| المشاركة بين instances داخل **النطاق نفسه** | كما هي (S02) | كما هي — نفس النطاق نفس العدّاد | كما هي |
| بين النطاقات | مشتركة (موثّقة) | معزولة | ممنوعة |
| الأبعاد الثلاثة (ACCOUNT / IP_PREFIX / IP_PREFIX+UA) | بلا تغيير | كلها تُعزل معًا لأن المفتاح الأب واحد (`namespace`)؛ لا بعد يبقى مشتركًا | بلا تغيير |
| 4096 والـoverflow والتنظيف | سقف واحد مشترك | سقف **لكل نطاق**: حد الذاكرة يتضاعف بعدد النطاقات النشطة (N × 4096 × الأبعاد × النوافذ)، والـoverflow لكل نطاق؛ التنظيف لا يتغير (مفتاحه الانتهاء) — يلزم تنقيح نص DEC-015 «4096 لكل policy/dimension/window» | بلا تغيير |
| الـBuilder | بلا تغيير | يمرّر النطاق تلقائيًا فيستفيد بلا تعديل مضيف | بلا تغيير ظاهر، لكن يكسر من يبني رسمين متعمدًا |
| المسار المتقدم (`new RateLimiterEngine(...)`) | بلا تغيير | **يحتاج بارامترًا جديدًا في ctor عام**: إلزامي = كسر توافق؛ اختياري بقيمة افتراضية = من لا يمرّره يبقى كما هو اليوم (S12 يبقى مشتركًا) | بلا تغيير |
| `LocalFallbackLimiter::check()`/`evaluate()` | بلا تغيير | `evaluate` موسوم `@internal` (حرية أكبر)، أما `check()` فعامّة الشكل ساكنة: توقيع جديد أو بارامتر اختياري | — |
| المخاطرة | لا شيء | مفاتيح fallback تتغير عند الترقية (حالة process-local فقط: تُفقد عند إعادة التشغيل أصلًا، فلا ترحيل) | تعقيد وحالة ساكنة إضافية ولا حاجة تُثبَت |

**توصية (استنتاجية):** A الآن، لأنه الأصدق مع ما يقيسه الدليل ولا يمس عقدًا ولا يضيف سطح API؛ وB فقط إذا قرر الـOwner أن «بيئتان في عملية واحدة» طوبولوجيا مدعومة، وعندها كخيار اختياري البارامتر (غير كاسر) بقرار مستقل يعدّل DEC-011/015 ويضيف اختبارات تحوّل S03/S04/S11/S12 من «مشتركة» إلى «معزولة». C لا يُوصى به.

## 7. القرار المطلوب من الـOwner

1. هل تشغيل بيئتين (نطاقا `environmentScope` مختلفان) داخل عملية PHP واحدة طوبولوجيا **مدعومة**؟ (لا ← A؛ نعم ← B كمرشح.)
2. إن كان A: قبول تنقيح النص في DEC-011 وDEC-015 و`FAILURE_SEMANTICS.md` والمرجع الحزمي كما في الجدول، في تكليف منفصل.
3. إن كان B: قبول تغيير ctor اختياري البارامتر للـEngine وتنقيح سقف الذاكرة، في تكليف منفصل مع DEC جديد/تعديل.

## 8. حدود الدراسة

- Backend اصطناعي وعطل مُحقَن بمخزن اختبار؛ لم يُقَس Redis ولا مسار فشل حقيقي لعميل (خارج السؤال: النطاق مشاركة الحصة لا تصنيف العطل، وتصنيف DEC-015 مغطى بـS09).
- الساعة ثابتة بقصد؛ لا قياس زمني. `PHP_INT_SIZE=4` تحت محاكاة (لا أثر على المنطق هنا؛ التطابق المرصود).
- لم تُفحص مشاركة `OperationalReader` (لا يستعمل `LocalFallbackLimiter`: الـgrep على `src/` يظهره في `RateLimiterEngine` فقط) ولا مسار `FixedWindowSimpleRateLimiter` (لا fallback محلي فيه).
- #263 و#270 وحدات منفصلة؛ لم تُلمس.

## 9. إعادة التشغيل

```bash
investigations/fallback-env-scope-262/run.sh 64 investigations/fallback-env-scope-262/out/run-64
investigations/fallback-env-scope-262/run.sh 32 investigations/fallback-env-scope-262/out/run-32
```

ضوابط المشغّل: `investigations/fallback-env-scope-262/selftest.sh`. يخرج المشغّل بالرمز 74 عند وجهة مرفوضة، و75 عند أثر لا يُكتب، و76 إن لم يُكتب بالضبط 13 سجلًا، و77 إن تعذّر التحقق من هوية المصدر. الملفات: `child.php` (الضابط في عملية منفصلة)، و`raw/` (الدليل الخام).

## 10. ملحق تاريخي: الخيار المعتمد (20 نوفمبر 2026)

اعتمد الـOwner على #262 **الخيار A**: توثيق السلوك الحالي دون تغيير كود. النص المنقّح في `docs/FAILURE_SEMANTICS.md` و`RATE_LIMITER_PACKAGE_REFERENCE.md` وDEC-011 وDEC-015. أقسام هذا التقرير ونتائجه وأدلته (`raw/`) كما قُيست على المصادر الأصلية، لم تُعدَّل.
