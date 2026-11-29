# DEC-053 — Consumer-First Library Quality and Release Integrity

## Decision ID

`DEC-053`

## Status

`ACTIVE` — approved by the **Project Owner** and recorded by the Technical Lead in [#281 comment 7264222013](https://github.com/Maatify/php-rate-limiter/issues/281#issuecomment-7264222013), after [the G4 Direct Lead Evidence Review R2 PASS](https://github.com/Maatify/php-rate-limiter/issues/281#issuecomment-7264147836) on `main@08e8da20602452fcf56aa0e80b6e56935fb587b9`. The documentation-only recording assignment is [#281 comment 7264227150](https://github.com/Maatify/php-rate-limiter/issues/281#issuecomment-7264227150). This record grants no merge, tag, release, publication or licensing authority.

## Date

2026-11-30

## Decision Authority

**Project Owner**, explicitly approving the principle and asking for it to be recorded in a clear and explicit place so that it is not forgotten, as quoted in the approval comment: «حلو الكلام دا اعتمد ووثق كلامك علشان دي معلومه مينفعش تتنسي في مكان واضح وصريح».

## Scope / Concern

The project-local quality and release-integrity bar of `maatify/php-rate-limiter`, before and after its first Stable release. The record covers four points: library quality is independent of price and licensing; library-owned responsibilities stay in the library; no RC or Stable release ships with a known material defect; release claims stay verifiable by consumers. It also records that licensing is a separate authority.

This is a local decision with continuing effect. It is not a temporary status note or a competing central standard, and it adds no gate mechanism of its own. The contracts and gates it refers to stay owned by the pinned standards and the current Public Contract (see Canonical Contract / Current Owner).

## Context

The Owner accepted G4 on `main@08e8da20602452fcf56aa0e80b6e56935fb587b9` (tree `05806ef75d508148a44d74523f36e8f602d84dd8`): F01–F16 done, the performance evidence corrections E01/E02 closed. Before the exact G5 candidate is selected, the Owner approved a durable principle on the quality of the library and its responsibility toward its consumers.

Under Decision Governance §§2–4 and §6, a decision with continuing effect needs a durable, indexed Decision Record. An issue comment or memory is not enough. This record persists the approved principle before any qualification depends on it.

## Decision

1. **Engineering quality is independent of price and licensing.** The library is engineered to the level of professional public libraries in security, correctness, reliability, performance, ease of consumption, documentation, tests and verifiability. Making the library available without charge, or keeping its repository publicly visible, lowers no acceptance condition. This describes a quality level; it is not a legal open-source classification.

2. **Library-owned responsibilities stay in the library.**
   - The root cause of a proven defect is fixed inside the owner of the affected contract.
   - The consumer is never made to compensate for a defect or an inconsistency inside the library: not by a workaround, not by re-implementing protection, storage or identity logic, and not by relying on private internals.
   - Legitimate Host responsibilities (authentication, trusted identity, configuration, client lifecycle, business transactions and failure policy) are not moved into the library without an architectural decision.
   - The Public API, the dependencies, the setup and the complexity are not grown without justification.

3. **No known material defects at release.**
   - No RC or Stable release is accepted or published while any of these exists: a known, unremediated material defect in the supported scope; a misleading contract, misleading metadata or misleading documentation; or a confirmed integration blocker.
   - Confirmed defects are fixed at their root, with a permanent regression test and negative detection where applicable. A defect is never waived because CI is green or because distribution is free.
   - Unproven suspicion is classified on evidence. There is no promise that the library is absolutely free of undiscovered defects, and no open-ended study without a question.
   - Approved architectural limits are not automatically deferred defects. Each must be shown clearly, together with its effect on the legitimate user and the supported operating options. A limit must not become an undeclared obligation or a mandatory workaround.
   - This decision does not cancel or change DEC-046 to DEC-052, the S0/NAT posture, or the Redis, Host and unknown-outcome limits.

4. **Consumer-verifiable releases.**
   - The code, Public API, Composer metadata, README, Package Reference, Usage Guide, examples, SECURITY and CHANGELOG must match the actual behavior and scope.
   - No support is claimed without proof, and nothing is published before the actual package has been verified.
   - Before an RC: exact-SHA strict Lead acceptance, CI and Release Artifact Verification as the standards require, and a separate Owner release authorization.
   - Before the first Stable: a published, installable RC; the Consumer Verification Harness run on the published RC; and Real Host Validation in two independent projects, per Library Presentation Standard §14.1.
   - The two-project gate is not turned into a repeated condition for every later Stable release. The gates that apply to each release remain in force.
   - [#180](https://github.com/Maatify/php-rate-limiter/issues/180) stays open until the published package is verified.

5. **Licensing is a separate authority.**
   - The actual `LICENSE` text is the Maatify Proprietary License, `composer.json` declares `proprietary`, and use requires written authorization or a separate written agreement.
   - Being free of charge does not grant general rights to use, modify or redistribute.
   - This decision does not change `LICENSE` or the Composer `license`, does not declare MIT or open source, and grants no license.
   - If the Owner later wants to allow general free use, that is a separate licensing decision with explicit wording. G5 is not delayed for a licensing choice that is not required.

## Rationale

- The Owner asked for this principle to be persisted where it cannot be forgotten. Decision Governance requires a durable, indexed record for a decision with continuing effect.
- The acceptance bar does not depend on the commercial or distribution model, so that model cannot be used to lower it.
- Fixing defects in the owner of the contract keeps consumers from carrying package-internal workarounds. Keeping Host responsibilities with the Host prevents the opposite drift.
- Release claims must not run ahead of evidence: consumers rely on the published artifact and its documentation, not on CI status.
- The record refers to the canonical gates instead of restating them, so no parallel policy is created.

## Consequences

- Lead acceptance, RC readiness and first-Stable readiness for this package apply this record together with the canonical gates named below. A known material defect in the supported scope, or a misleading release surface, blocks acceptance and publication.
- A confirmed defect is remediated at its root with permanent regression protection; an approved architectural limit is documented with its user impact and supported options instead of being carried as an implicit workaround.
- This record changes no source, tests, CI, Composer metadata, `LICENSE`, README, AGENTS or CHANGELOG. Alignment of the release surfaces is verified at each release through the canonical gates.
- The exact G5 candidate is selected only after this record is merged and its `main` SHA is reconciled. No Train 9 or Release Artifact Verification runs on a base that this record will replace.

## Canonical Contract / Current Owner

- **Release acceptance and qualification:**
  - `docs/php-engineering-standards/standards/ai/AI_COLLABORATION_WORKFLOW_AR.md` §13.1.2 (Mandatory Pre-Release Strict Lead Acceptance);
  - `docs/php-engineering-standards/standards/packages/CI_WORKFLOW_STANDARD.md` §2.4 (Release SHA Qualification), §2.5 (Release Artifact Verification) and §2.6 (Published Artifact Verification);
  - `docs/php-engineering-standards/standards/packages/LIBRARY_PRESENTATION_STANDARD.md` §14.1 (First Stable Release Gate);
  - `docs/php-engineering-standards/standards/testing/TESTING_STANDARD.md` §3.4 (Consumer Verification Harness).
- **Package and consumer contract:** `RATE_LIMITER_PACKAGE_REFERENCE.md`, `docs/guides/USAGE_GUIDE.md`, `README.md`, `examples/`, `SECURITY.md`, `CHANGELOG.md` and `composer.json`.
- **Licensing:** `LICENSE` (Maatify Proprietary License) and the `license` field of `composer.json`.
- **Runtime contracts:** DEC-046 to DEC-052 and the canonical owners named in each of them.

This record holds the project-local principle and its rationale. It does not restate, extend or override those owners.

## Relationship to Other Decisions

- **DEC-046, DEC-047, DEC-048, DEC-049, DEC-050, DEC-051, DEC-052:** unchanged and not superseded. Their approved limits, including the DEC-050 S0/NAT posture and the DEC-051 unknown-outcome boundary after a lost commit reply, remain approved architectural limits under item 3, not deferred defects.
- No existing decision is reopened by this record.

## Supersedes

None.

## Superseded By

None.
