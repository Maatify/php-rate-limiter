# AGENTS.md

اعتمد معايير هندسة Maatify عبر Selective Pinned Adoption الثابتة في:

- [STANDARDS_MANIFEST.md](docs/php-engineering-standards/STANDARDS_MANIFEST.md)
- [STANDARDS_ADOPTION_STANDARD_AR.md](docs/php-engineering-standards/standards/STANDARDS_ADOPTION_STANDARD_AR.md)
- [DECISIONS_INDEX.md](docs/decisions/DECISIONS_INDEX.md)

قبل تنفيذ أي مهمة، اتبع مسار resolution المناسب لنوع المهمة وفق Adoption Standard §10 باستخدام المعاون المحلي `.agents/helpers/maatify-governance-context.php` والمهارات المحلية المثبّتة تحت `.agents/skills/`:

- `maatify-standards-context-lifecycle` (تأسيس ومطابقة سياق الحوكمة)
- `maatify-engineering-execution` (تنفيذ المهام الهندسية)
- `maatify-lead-engineering-review` (تخطيط ومراجعة الـ Lead)
- `maatify-impact-analysis` (تحليل الأثر)
- `maatify-contract-verification` (التحقق من العقود)
- `maatify-testing-verification` (التحقق من الاختبارات)
- `maatify-documentation-verification` (التحقق من التوثيق)
- `maatify-standards-adoption-upgrade` (اعتماد وترقية المعايير والتحقق من الـ Manifest)
- `maatify-package-development` (تطوير حزمة Composer المستقلة)
- `maatify-release-publication` (تجهيز ونشر الإصدارات)
- `maatify-strict-release-acceptance` (قبول الإصدارات الصارم)

لن تُنسخ القواعد الهندسية هنا؛ المصدر الوحيد هو الـ Standard والـ Manifest المشار إليهما.
