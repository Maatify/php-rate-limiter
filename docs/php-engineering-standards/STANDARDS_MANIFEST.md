# سجل اعتماد معايير Maatify — `php-rate-limiter`

هذا الملف هو الـ Local Resolver Record المحلي وفق `STANDARDS_ADOPTION_STANDARD_AR.md` §9. يمثل Adoption مكتملًا فقط، وهو inventory وresolver record وليس Standard أو Profile.

## Upstream Repository

`https://github.com/Maatify-ltd/php-engineering-standards.git`

## Adoption Commit

`028ae948ee1750d7ecb212991dd70049cd42d079`

## Adoption Metadata

- **Adoption Date:** `2026-12-01`
- **Adoption Mechanism:** Selective Pinned Upgrade (Stage 1 — Structural / Transitive Resolution، ثم Stage 2 — Canonical Standard Applicability)
- **Overall Resolution Status:** `VALID`
- **Artifact Facts:** Repository لمكتبة PHP مستقلة؛ Composer identity المستهدفة `maatify/php-rate-limiter`؛ Standalone reusable Composer package؛ Scope للحوكمة هو repository root `/`.

## Pinned Adoption Control Set

الملفات التالية منسوخة من exact upstream Adoption Commit المعلن أعلاه دون تعديل محتواها:

```text
docs/php-engineering-standards/standards/STANDARDS_ADOPTION_STANDARD_AR.md
docs/php-engineering-standards/standards/profiles/COMPOSER_PACKAGE_PROFILE.md
docs/php-engineering-standards/standards/profiles/REPOSITORY_GOVERNANCE_PROFILE.md
```

لا يتضمن Control Set أي Profile غير مفعّلة أو غير موروثة؛ كلا الـ Profiles المفعّلين `Extends: None`.

## Pinned Operational Assets Set

| Kind | Upstream Path | Local Path | SHA-256 |
|---|---|---|---|
| `skill` | `.agents/skills/maatify-standards-context-lifecycle/SKILL.md` | `.agents/skills/maatify-standards-context-lifecycle/SKILL.md` | `ad2ad3fd5b1bddc1a344e7aca596aa6a72b363ada1e6036d00a2af317c9f0f97` |
| `skill` | `.agents/skills/maatify-strict-release-acceptance/SKILL.md` | `.agents/skills/maatify-strict-release-acceptance/SKILL.md` | `e1c629c99fafac300977e75cd68077d23ea4015c837eb25023d4705c33eafc42` |
| `deterministic-helper` | `.agents/helpers/maatify-governance-context.php` | `.agents/helpers/maatify-governance-context.php` | `644d935f3f4d669903334ff8f2160ae4166ec3a7f1296587c89851143f7aa831` |
| `provider-adapter` | `.claude/skills/maatify-standards-context-lifecycle/SKILL.md` | `.claude/skills/maatify-standards-context-lifecycle/SKILL.md` | `96109fc0eee30348f46b565a6b64a4a51759bebabb4e4ed21e35171329f65133` |
| `provider-adapter` | `.claude/skills/maatify-strict-release-acceptance/SKILL.md` | `.claude/skills/maatify-strict-release-acceptance/SKILL.md` | `1b5af34a42d5adbca1aa52e2a25cc9beaa3631ebf8b8a21cd091f8c74756fb24` |

## Active Profiles

### Activation 1: `composer-package`

- **Profile Version:** `6.0.0`
- **Scope:** `/`
- **Resolution Status:** `VALID`
- **Exception State:** `NONE`

### Activation 2: `repository-governance`

- **Profile Version:** `4.0.0`
- **Scope:** `/`
- **Resolution Status:** `VALID`
- **Exception State:** `NONE`

## Final Resolved Applicable Standards Set

المجموعة النهائية الناتجة من تطبيق canonical applicability (Stage 2) على Candidate Standard References (Stage 1) لكل Activation/Scope:

```text
docs/php-engineering-standards/standards/packages/PACKAGE_BUILDING_STANDARD.md                  version 7.1.1
docs/php-engineering-standards/standards/packages/COMPOSER_PACKAGE_STANDARD.md                 version 10.0.0
docs/php-engineering-standards/standards/packages/CI_WORKFLOW_STANDARD.md                      version 10.0.0
docs/php-engineering-standards/standards/php/PHP_RUNTIME_SECURITY_STANDARD.md                  version 1.0.0
docs/php-engineering-standards/standards/packages/LIBRARY_PRESENTATION_STANDARD.md             version 7.0.1
docs/php-engineering-standards/standards/testing/TESTING_STANDARD.md                           version 5.0.0
docs/php-engineering-standards/standards/governance/DOCUMENTATION_LIFECYCLE_STANDARD_AR.md    version 3.1.1
docs/php-engineering-standards/standards/php/PHP_SOURCE_DOCUMENTATION_STANDARD.md              version 1.0.0
docs/php-engineering-standards/standards/php/PHP_CODING_STYLE_STANDARD.md                     version 1.0.3
docs/php-engineering-standards/standards/contracts/PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md    version 1.0.0
docs/php-engineering-standards/standards/ai/AI_COLLABORATION_WORKFLOW_AR.md                    version 13.0.0
docs/php-engineering-standards/standards/GITHUB_PHASE_STACK_WORKFLOW_AR.md                     version 5.0.0
docs/php-engineering-standards/standards/governance/DECISION_GOVERNANCE_STANDARD_AR.md         version 1.0.0
```

- Standards الناتجة عن `composer-package` (`6.0.0`): `PACKAGE_BUILDING_STANDARD.md` (`7.1.1`), `COMPOSER_PACKAGE_STANDARD.md` (`10.0.0`), `CI_WORKFLOW_STANDARD.md` (`10.0.0`), `PHP_RUNTIME_SECURITY_STANDARD.md` (`1.0.0`), `LIBRARY_PRESENTATION_STANDARD.md` (`7.0.1`), `TESTING_STANDARD.md` (`5.0.0`), `DOCUMENTATION_LIFECYCLE_STANDARD_AR.md` (`3.1.1`), `PHP_SOURCE_DOCUMENTATION_STANDARD.md` (`1.0.0`), `PHP_CODING_STYLE_STANDARD.md` (`1.0.3`), `PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md` (`1.0.0`).
- Standards الناتجة عن `repository-governance` (`4.0.0`): `AI_COLLABORATION_WORKFLOW_AR.md` (`13.0.0`), `GITHUB_PHASE_STACK_WORKFLOW_AR.md` (`5.0.0`), `DOCUMENTATION_LIFECYCLE_STANDARD_AR.md` (`3.1.1`), `DECISION_GOVERNANCE_STANDARD_AR.md` (`1.0.0`), `PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md` (`1.0.0`).

لا تُسجَّل `STANDARD_VERSIONING_POLICY_AR.md` ضمن المجموعة النهائية؛ فهي Central Governance Policy وليست Applicable Engineering Standard لمجرد وجودها في upstream.

لا تُسجَّل `EXTERNAL_PROVIDER_VERIFICATION_STANDARD.md` (`std-external-provider-verification` `1.0.0`) ضمن المجموعة النهائية؛ فقد استُبعدت canonical في Stage 2 لعدم امتلاك Scope `/` أي عقد لمزود خارجي خاضع للتحكم الخارجي (externally controlled provider contract)، واعتبار Redis خدمة تكامل خاضعة لإدارة المستودع (repository-controlled / provisionable integration service).

## Explicit Additional Standards

```text
None
```

## Explicit Exceptions/Overrides

```text
None
```
