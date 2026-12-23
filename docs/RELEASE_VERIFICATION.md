# Release and Published Artifact Verification Guide

This document describes the repository-owned, maintained mechanisms for **Release Artifact Verification (RAV)** and **Published Artifact Verification (PAV)** for `maatify/php-rate-limiter`, satisfying:
- `CI_WORKFLOW_STANDARD.md` §2.4 (Release SHA Qualification)
- `CI_WORKFLOW_STANDARD.md` §2.5 (Release Artifact Verification)
- `CI_WORKFLOW_STANDARD.md` §2.6 (Published Artifact Verification)
- `CI_WORKFLOW_STANDARD.md` §2.7 (Immutable Published Version)
- `COMPOSER_PACKAGE_STANDARD.md` §26 & §26.1 (Distribution/Archive Safety and Source-Only Delivery)
- `LIBRARY_PRESENTATION_STANDARD.md` §8.1.2, §14 & §23 (Distribution Safety, License Identity, and Readme Parity)

The tooling is target-agnostic. Examples use the placeholders `<target>` and `<candidate-sha>`; nothing here asserts the state of any particular release.

---

## 1. Architectural Distinction & Lifecycle Stages

Separate verification and authorization gates exist across the release lifecycle, and none substitutes for another:

```text
[ Accumulated Candidate State for Target X ]
              │
              ▼
   Mandatory Pre-Release Strict Lead Acceptance (AI_COLLABORATION_WORKFLOW_AR.md §13.1.2, DEC-052 item 4)
              │
              ▼
   Required Integration / Owner-Authorized Merge to main (when applicable) + Post-Merge Reconciliation
              │
              ▼
   [ Exact main Candidate SHA Selected for Target X ]
              │
              ▼
   Stage A: Pre-Publication Qualification (CI_WORKFLOW_STANDARD.md §§2.4–2.5)
  ┌──────────────────────────────────────────────────────────────────────┐
  │ 1. Full Applicable CI on exact main SHA                              │
  │    • Includes pre-publication Consumer Verification Harness (CVH)    │
  │      within applicable CI (CI_WORKFLOW_STANDARD.md §2.2)             │
  │ 2. Release Artifact Verification (RAV) on same exact SHA & target X  │
  │    • Reads immutable Git objects, not the mutable worktree           │
  │    • Proves both `git archive` and `composer archive` (collected via │
  │      `--mode=collect` into `mechanical.json` + dual tarballs and     │
  │      consumed via `--reviewed-archives-dir`) preserve all required   │
  │      content without forbidden or unexpected entries                 │
  │    • Validates bound Lead semantic review (`semantic_review` + 9     │
  │      claims + `collection_sha256` + `work_record_ref`) and maps all  │
  │      10 LP §20.2 `RP-*` obligations + 10 `mechanical_checks`         │
  │    • When delivery_policy=source-only, proves prior Owner-approved   │
  │      source-only Decision from immutable Git objects (§2.6)          │
  │    • Emits complete, schema-validated qualification evidence (3.0.0) │
  │    • Does NOT consume GitHub CI, separate Strict Lead Acceptance,    │
  │      or separate Owner Release Authorization                         │
  └──────────────────────────────────────────────────────────────────────┘
              │
              ▼
   [ Release-Qualified SHA (exact main SHA + Full Applicable CI + RAV) ]
              │
              ▼
   Separate Owner Release Authorization (with `CI_WORKFLOW_STANDARD.md` §2.5 source-only re-evaluation if applicable)
              │
      ( Tag & Publish )
              │
              ▼
   Stage B: Post-Publication Integrity (CI_WORKFLOW_STANDARD.md §§2.6–2.7)
  ┌──────────────────────────────────────────────────────────────────────┐
  │ Published Artifact Verification (PAV)                                │
  │ • Rejects incomplete RAV evidence BEFORE any network work            │
  │ • Resolves ONLY from the qualification-bound channel                 │
  │ • Runs Composer in a fully controlled, isolated environment          │
  │ • Proves exact resolved version and actual install mode              │
  │ • Retains dist/source metadata (credentials redacted)                │
  │ • Proves installed content equals the qualified manifest             │
  └──────────────────────────────────────────────────────────────────────┘
              │
              ▼
   Stage C: First-Stable Gate Sequence (LIBRARY_PRESENTATION_STANDARD.md §14.1, DEC-052 item 4)
  ┌──────────────────────────────────────────────────────────────────────┐
  │ Required BEFORE First Stable Release ONLY (not repeated for later    │
  │ Stable, minor, or patch releases):                                   │
  │ • Published SemVer RC externally resolvable from approved channel    │
  │ • Consumer Verification Harness (CVH) run on that published RC       │
  │ • Real Host Validation in 2+ independent real projects/Hosts         │
  └──────────────────────────────────────────────────────────────────────┘
```

Both pre-publication CI and the published-RC CVH step reuse the maintained Consumer Verification Harness scenarios (`consumer-verification/verify.php`), which exercise the admission opt-in through the public composition on real Redis (scenarios CVH-1 … CVH-7: the variant behind a closed fence decides as `login_protection`, the fence opened with the package method, the source capacity, a Host-minted credential and its revocation, the permit, a Host that drops outcomes, and CVH-7 covering fail-fast invalid Admission configuration before Redis commands, revocation surviving two outer key-secret rotations, and closed-fence permit settlement including duplicate/invalid handling; recorded as the `admission` entry of the harness summary). However, their dependency resolution differs: the current pre-publication CI wrapper (`scripts/ci/run-single-consumer-verification.sh` using `consumer-verification/composer.json.template`) installs from a local `path` repository with a wildcard package constraint (`*`), so its PASS is not published-RC CVH proof; the first-Stable published-RC CVH execution must resolve and install the exact externally published RC from the approved distribution channel (`LIBRARY_PRESENTATION_STANDARD.md` §14.1).

> **Meaning of PASS.** A qualifying **RAV PASS** (`ReleaseArtifactVerifier::verifyQualifying()`) means RAV's own exact-candidate/target artifact checks, dual `git archive` + `composer archive` verification (via `--mode=collect` retained artifacts consumed via `--reviewed-archives-dir`), bound semantic review validation (all 9 claims, reviewed files, both archives, and ordinary work-record reference), retained mechanical check ledger (`mechanical_checks`) and all 10 `RP-*` obligation mappings, conditional `source-only` Decision verification, and durable schema `3.0.0` evidence persistence all passed. RAV PASS is a **necessary** gate, not by itself proof of full release qualification or authorization: per `AI_COLLABORATION_WORKFLOW_AR.md` §13.1.2 and `CI_WORKFLOW_STANDARD.md` §§2.4–2.5, **Mandatory Pre-Release Strict Lead Acceptance** (`DEC-052` item 4) precedes integration/Owner-authorized merge (when applicable) and post-merge reconciliation, **release-qualified SHA** requires **both Full Applicable CI and RAV PASS** on the same exact `main` SHA and target, and **Tag / Release / Publish** requires **separate Owner release authorization** (plus `CI_WORKFLOW_STANDARD.md` §2.5 re-evaluation of any `source-only` declaration against current `ACTIVE` Decisions before authorization, repeating affected verification and qualification if an applicable supersession changes the contract or evidence). A qualifying **PAV PASS** (`PublishedArtifactVerifier::verifyQualifying()`) means the artifact actually delivered for the exact externally published version has been independently verified against that qualified RAV evidence and persisted (`CI_WORKFLOW_STANDARD.md` §2.6; distribution integrity evidence, distinct from runtime CVH and Publication State). Real Git fixture unit tests (such as `ReleaseArtifactQualificationTest` using `ReleaseRepositoryFixture`) can produce a genuine **fixture-scoped** persisted RAV `PASS` as test evidence for the gate, which is never actual package release qualification or authorization. In-memory `ReleaseArtifactVerifier::verify()` (without `is_qualifying=false`) and `PublishedArtifactVerifier::verify()` return `PASS` or `FAIL` in memory without durable qualifying persistence; explicit non-qualifying inspection paths (`ReleaseArtifactVerifier::verify()` with `is_qualifying=false`, `--mode=collect`, and `PublishedArtifactVerifier::inspectPreinstalledFixture()`) always return `INSPECTION_ONLY`. A caller-supplied command-line value is never evidence by itself. Everything is fail-closed.

---

## 2. Release Artifact Verification (RAV) — Pre-Publication

### 2.1 Evidence boundary: Git objects, not the worktree

Qualification is for the exact Git candidate commit and tree. RAV therefore:

1. requires a real Git repository, a 40-hex candidate SHA that is a `commit` object, `HEAD == candidate`, and a **clean worktree and index**;
2. resolves `<candidate-sha>^{tree}`;
3. exports the candidate tree's blobs from Git objects into a private snapshot (raw object content: no attributes, filters, `export-ignore` or EOL conversion) and evaluates **every content check against that snapshot**;
4. builds the content manifest from that snapshot, and proves distribution from **both** the actual `git archive` and the actual `composer archive` of the candidate (with isolated controlled Composer environment and effective archive configuration).

The clean checked-out worktree is still required, but no check reads a filesystem representation that could differ from the candidate object while claiming immutable candidate evidence.

### 2.2 Checks performed

1. **Target version syntax** — canonical exact Semantic Versioning 2.0.0 (§2.4.1).
2. **Git candidate identity** — as above.
3. **Package identity and Composer manifest** — name `maatify/php-rate-limiter`, license `proprietary`, no static `"version"`.
4. **Required release-facing content** — `src`, `composer.json`, `README.md`, `LICENSE`, `CHANGELOG.md`, `SECURITY.md`, `RATE_LIMITER_PACKAGE_REFERENCE.md`, `docs/guides/USAGE_GUIDE.md`, `examples`, `llms.txt`.
5. **Distribution safety** — no forbidden tracked artifacts: `.env`/`.env.*` (except `.env.example|dist|sample`), `auth.json`, `composer.lock`, `*.pem`, `*.key`, `*.swp`, `*.bak`, `*~`, `.DS_Store`, and `vendor/`, `.idea/`, `.vscode/`, `.phpunit.cache/`, `coverage/`.
6. **Candidate dual-archive verification (nested content)** — both real `git archive` and real `composer archive` (in an isolated detached clone of the candidate SHA with controlled `COMPOSER_HOME`/`COMPOSER_CACHE_DIR`) are generated, inspected for entry types (rejecting symlinks/non-regular entries), extracted, and compared with the candidate tree **file by file**:
   - every tracked file under a required path (for example `src/Nested/CriticalRuntimeFile.php`, not just `src/`) must be present in both archives with identical SHA-256 content and recorded `release_facing_hashes`, so omissions caused by `.gitattributes` `export-ignore` or `composer.json` `archive.exclude` fail;
   - no repository-development governance asset (`.agents/`, `.claude/`, `AGENTS.md`,
     `docs/php-engineering-standards/`) may enter either archive or an installed `dist`
     (`COMPOSER_PACKAGE_STANDARD.md` §26). They stay in Git, so a `source-only` checkout may contain them;
   - no forbidden entry may enter either archive. The archive and installed-artifact
     checks also reject generated investigation outputs covered by the VCS export
     rules in `.gitattributes`. Those files are kept in Git along with the
     study reports and maintained replay fixtures. The reports and fixtures
     can still be distributed.
7. **README identity**, 8. **CHANGELOG undated exact-target heading and `[Unreleased]` boundary**, 9. **SECURITY pre-release lifecycle semantics** — structural checks on the candidate snapshot.
10. **Canonical semantic review & LP §20.2 RP mapping** — all 9 required semantic claims `CONFIRMED` for this exact target and candidate, and all ten `RP-*` identifiers (`RP-MANIFEST`, `RP-FILES`, `RP-DIST`, `RP-CL-STRUCT` as `A`-only; `RP-ID-TARGET`, `RP-INSTALL`, `RP-SEC-LIFECYCLE` as `A+B`; `RP-NO-FALSE-PUB`, `RP-TIME-SCOPE`, `RP-CL-SEMANTIC` as `B`-only) mapped under `CI_WORKFLOW_STANDARD.md` §2.5.1.
11. **Delivery policy** — `dist` (default) or `source-only` (see §2.6). Any other value fails.
12. **Qualification-evidence schema (`3.0.0`)** — the emitted evidence is validated against the same schema PAV enforces (see §2.4); a violation fails RAV, and incomplete legacy (`2.0.0`) evidence is rejected.

### 2.3 CLI

Pre-acceptance collection (retains `git-candidate.tar`, `composer-candidate.tar`, and mechanical JSON outside the repo; returns `INSPECTION_ONLY`, never `PASS`):

```bash
php scripts/release/verify-release-artifact.php --mode=collect --target=<target> --candidate-sha=<candidate-sha> --output-evidence=<bundle-dir>/mechanical.json [options]
```

Qualifying verification (after Lead review, binding acceptance to the exact reviewed files, archives, and work-record reference):

```bash
composer release:verify-artifact -- --target=<target> --candidate-sha=<candidate-sha> --semantic-review-file=<path> --reviewed-archives-dir=<dir> --output-evidence=<evidence-path> [options]
```

```bash
php scripts/release/verify-release-artifact.php --target=<target> --candidate-sha=<candidate-sha> --semantic-review-file=<path> --reviewed-archives-dir=<dir> --output-evidence=<evidence-path> [options]
```

| Option | Required | Description |
|---|---|---|
| `--mode=<collect\|qualify>` | No | Execution mode (`qualify` default; `collect` retains `mechanical.json` + both archives without overwriting existing files and classifies the result as `INSPECTION_ONLY`, never `PASS`. Note that `INSPECTION_ONLY` is a non-qualifying classification, not a success verdict: exit code `0` requires all mandatory mechanical checks (excluding `semantic_review`) and artifact persistence to succeed; any mechanical or persistence failure exits non-zero, and `qualify` rejects any bundle whose mandatory mechanical checks did not pass). |
| `--target=<version>` | **Yes** | Exact target SemVer. |
| `--candidate-sha=<sha>` | **Yes** | 40-hex candidate commit SHA. |
| `--semantic-review-file=<path>` | `qualify` | Canonical semantic review JSON (alias `--semantic-review-record`); binds `package_name`, `target`, `candidate_sha`, `candidate_tree_sha`, `work_record_ref`, `collection_sha256`, `reviewed_files`, and `reviewed_archives`; `reviewed_at` must not be later than the RAV start (§2.5). |
| `--reviewed-archives-dir=<dir>` | `qualify` | Directory containing retained `mechanical.json`, `git-candidate.tar`, and `composer-candidate.tar` from `--mode=collect`. |
| `--repo-path=<path>` | No | Repository root (default: this repository, resolved relative to the script path). |
| `--delivery-policy=<mode>` | No | `dist` (default) or `source-only`. |
| `--source-only-decision-id=<id>` | source-only | Decision ID, e.g. `DEC-NNN`. |
| `--source-only-decision-file=<path>` | source-only | Canonical `docs/decisions/DEC-NNN_*.md` path. |
| `--source-only-commit=<sha>` | source-only | Immutable **40-hex commit** of the Decision (verified from Git objects). |
| `--output-evidence=<evidence-path>` | **Yes** | Durable destination outside the repository (see §2.7). In `--mode=collect`, the filename MUST be `mechanical.json` (i.e. `<bundle-dir>/mechanical.json`). Omitting it is a usage failure (exit 2) and no verification runs. |
| `--output-json=<report-path>` / `--format=<summary\|json>` | No | Optional report output (same destination rules as the evidence; must be distinct from `--output-evidence` and, in `collect` mode, from retained tarballs). |

There is no option to choose the Composer channel for `dist`: the package-approved channel is fixed by the package (`https://repo.packagist.org`). For `source-only` the channel comes only from the Owner-approved Decision Record.

### 2.4 Qualification evidence schema (`schema_version` `3.0.0`)

One canonical schema (`QualificationEvidenceSchema`) is produced by RAV and enforced by PAV (incomplete legacy `2.0.0` evidence is rejected):

| Field | Requirement |
|---|---|
| `schema_version` | exactly `3.0.0` |
| `status` | `PASS` |
| `package_name` | `maatify/php-rate-limiter` |
| `target_version` | valid SemVer |
| `candidate_sha`, `candidate_tree_sha` | 40-hex |
| `qualification_started_at`, `qualified_at` | strict UTC `YYYY-MM-DDTHH:MM:SSZ`; `semantic_review.reviewed_at ≤ qualification_started_at ≤ qualified_at` |
| `delivery_policy` | `dist` or `source-only`; anything else fails |
| `approved_distribution_channel` | credential-free **HTTPS** URL; for `dist` must equal the package-approved channel |
| `semantic_review` | schema `1.0.0`, matching `package_name`, `target`, `candidate_sha`, `candidate_tree_sha`, `APPROVED`, `reviewer`, `work_record_ref`, `collection_sha256` (SHA-256 of `mechanical.json`, equal to `distribution_evidence.collection_sha256`), strict-UTC `reviewed_at <= qualification_started_at`, `reviewed_files === content_manifest`, `reviewed_archives` matching `git_archive` & `composer_archive` hashes, all 9 claims `CONFIRMED` |
| `content_manifest` | SHA-256 of exactly the 10 required paths; no malformed/ambiguous paths, no missing or extra entries |
| `distribution_evidence` | `collection_sha256` matching `semantic_review.collection_sha256`, plus both `git_archive` and `composer_archive` verified (`command`, `exit_code=0`, `archive_format`, `archive_verified=true`, `archive_sha256`, `archive_entry_count`, `required_files_in_archive`, `unsupported_entry_types=[]`, `required_files_missing=[]`, `unexpected_entries=[]`, `forbidden_entries=[]`, `archive_content_matches_tree=true`, `release_facing_hashes === content_manifest`; lossless 512-byte USTAR/PAX parser rejects local PAX `size` framing overrides and incomplete `<2`-zero-block trailers before extraction and reconciles files, links, directories, and special entries), plus `.gitattributes` and `composer.json` `archive.exclude` impact |
| `mechanical_checks` | retained mechanical check ledger containing all 10 `MANDATORY_MECHANICAL_CHECKS` (`target_version_syntax`, `candidate_sha_and_git`, `package_identity_and_manifest`, `required_files`, `distribution_safety`, `candidate_archive_export`, `readme_artifact_identity`, `changelog_target_allocation`, `security_lifecycle`, `delivery_policy`), each `status=PASS` with non-empty `message` |
| `rp_obligations` | all 10 LP §20.2 `RP-*` identifiers (`scope=CENTRAL`, authoritative `minimum_components`, `mechanical_checks`, `semantic_claims`, `status=PASS`, confirmed claims & passing mechanical checks) |
| `source_only_decision` | `null` for `dist`; complete immutable qualification-time evidence for `source-only` (§2.6) |

Missing, empty, malformed, wrong-schema, wrong-target/SHA, partial-manifest, future-dated-review, or incoherent/contradictory evidence is rejected by PAV before any Composer work.

#### 2.4.1 Canonical exact SemVer and strict temporal values

One validator per concern is shared by RAV, the evidence schema and the Decision version-scope parser (`ReleaseContract`); there are no parallel copies.

- **Exact release target** (`isValidExactSemVer`): `MAJOR.MINOR.PATCH` with no leading zeros (except `0`), an optional `-` pre-release of non-empty dot-separated `[0-9A-Za-z-]` identifiers whose numeric identifiers have no leading zeros, and an optional `+` build of non-empty dot-separated `[0-9A-Za-z-]` identifiers (leading zeros allowed). `1.0.0-rc.3` and `1.0.0-rc.3+build.1` are valid; `1.0.0-01`, `1.0.0-a..b`, `01.0.0`, `1.0.0-`, `1.0.0+`, `1.0`, trailing whitespace/newlines and `v1.0.0` are not. A leading `v` is accepted only when normalising a version *observed* in Composer/tag metadata (§3.4), never as a release target.
- **UTC timestamps** (`parseTimestamp`): exactly `YYYY-MM-DDTHH:MM:SSZ`. The value must be a real calendar instant and must round-trip to the identical string; nothing is normalised. `2026-02-31T00:00:00Z`, non-leap `-02-29`, `T24:00:00Z`, `T23:60:00Z`, leap seconds (`:60`), offsets, fractions, space separators and trailing newlines all fail; `2028-02-29T00:00:00Z` is valid.
- **Date-only Owner evidence** (`parseEffectiveInstant`): the date must first be a valid calendar date (`2026-02-31` fails); a valid date then resolves conservatively to the end of that UTC day (`2028-02-29` → `2028-02-29T23:59:59Z`). A full timestamp resolves to itself under the strict rule above.
- The same parsers govern `semantic_review.reviewed_at`, `qualification_started_at`, `qualified_at`, the Owner approval/effective dates and `effective_at` (which must equal the later approval/effective instant), in RAV, the Decision verifier and the schema.

### 2.5 Canonical Semantic Review Record (schema `1.0.0`)

Pattern matching cannot replace human review of documentation truth, so qualifying RAV requires Lead acceptance bound to the exact reviewed files, both archives, and ordinary work record:

```json
{
  "schema_version": "1.0.0",
  "package_name": "maatify/php-rate-limiter",
  "target": "<target>",
  "candidate_sha": "<candidate-sha>",
  "candidate_tree_sha": "<candidate-tree-sha>",
  "reviewer": "Lead Reviewer",
  "reviewed_at": "YYYY-MM-DDTHH:MM:SSZ",
  "work_record_ref": "https://github.com/Maatify/php-rate-limiter/issues/334#issuecomment-...",
  "collection_sha256": "<sha256-of-mechanical.json>",
  "disposition": "APPROVED",
  "reviewed_files": {
    "CHANGELOG.md": "<sha256>",
    "LICENSE": "<sha256>",
    "RATE_LIMITER_PACKAGE_REFERENCE.md": "<sha256>",
    "README.md": "<sha256>",
    "SECURITY.md": "<sha256>",
    "composer.json": "<sha256>",
    "docs/guides/USAGE_GUIDE.md": "<sha256>",
    "examples": "<sha256>",
    "llms.txt": "<sha256>",
    "src": "<sha256>"
  },
  "reviewed_archives": {
    "git_archive_sha256": "<sha256>",
    "composer_archive_sha256": "<sha256>",
    "git_archive_hashes": { "...": "<sha256>" },
    "composer_archive_hashes": { "...": "<sha256>" }
  },
  "claims": {
    "readme.release_artifact_identity": "CONFIRMED",
    "readme.exact_install_target": "CONFIRMED",
    "readme.pre_publication_truth": "CONFIRMED",
    "presentation.time_scoping": "CONFIRMED",
    "changelog.target_allocation": "CONFIRMED",
    "changelog.undated_target_preparation": "CONFIRMED",
    "changelog.no_unallocated_represented_changes": "CONFIRMED",
    "security.lifecycle_support_semantics": "CONFIRMED",
    "package_reference.consumer_identity_consistency": "CONFIRMED"
  },
  "notes": "optional"
}
```

The validated record is retained inside the qualification evidence.

**Chronology.** The review must already exist when RAV consumes it: `reviewed_at <= qualification_started_at` (a review exactly at the boundary or earlier is eligible; a later one fails). `reviewed_at` must be strict UTC (`YYYY-MM-DDTHH:MM:SSZ`); offsets, local time, date-only or free-form values fail rather than being normalised. The rule is enforced twice: by RAV when it reads the record, and by the qualification-evidence schema, so PAV also rejects fabricated or tampered evidence containing a future-dated review. It is deliberately not derived from Git author/committer timestamps.

### 2.6 Source-only delivery: immutable qualification-time proof

Source-only delivery is a generic verifier capability; the normal policy for this package is `dist`, and no source-only Decision exists for it. When `delivery_policy = source-only`, RAV proves — **from Git objects at the supplied immutable commit, never from current working-tree text or a commit string** — before qualification:

1. the reference is a full 40-hex SHA, exists as a **commit object**, and is an **ancestor of the candidate** (so the Decision pre-exists the qualification boundary);
2. the Decision Record path and `docs/decisions/DECISIONS_INDEX.md` both exist **in that commit**;
3. the record declares its own Decision ID and Status `ACTIVE`, and the Index row at that commit is `ACTIVE` for that record path;
4. at the candidate, the record is **byte-identical** (same blob) and the Index row is still `ACTIVE` (no silent amendment);
5. Owner approval, verified by **exact equality** against one canonical machine-verifiable representation (never by substring or free-text reading): the record's `## Decision Authority` section is exactly `Owner-approved package delivery decision.`, and the declaration has exactly `Owner Approval: APPROVED` and `Approving Authority: Package Owner`, plus a valid `Approval Date` and `Effective Date`. Negated or decorated text such as `Not Owner-approved package delivery decision.`, `Owner-approved? No.` or a different authority (for example `Maintainer`) does not qualify. The same helper validates `owner_approval.authority_statement` and `owner_approval.approving_authority` in the evidence schema, so PAV rejects fabricated evidence before any Composer work;
6. timing: the approval/effective instant is **strictly earlier than the RAV start**. Date-only values are ambiguous about the time of day, so they are resolved to the *end* of that UTC day (a same-day approval is therefore not yet effective); missing or unparseable timing fails;
7. the declaration names the exact package, an approved Composer channel that is **HTTPS-only** and credential-free (no userinfo, query or fragment — qualifying PAV runs with `secure-http: true`, which is never disabled, so an `http://` channel could not be consumed and never qualifies), `Delivery Mode: source-only`, `Intentional Canonical Delivery: yes`, a non-empty dist rationale, and a bounded version scope that covers the target.

Decision Records that may authorize source-only delivery use the repository's existing sections (`## Decision ID`, `## Status`, `## Decision Authority`, `## Supersedes`, `## Superseded By`) plus:

```markdown
## Source-Only Delivery Declaration

- Package: maatify/php-rate-limiter
- Composer Channel: https://packages.example.invalid/maatify
- Delivery Mode: source-only
- Intentional Canonical Delivery: yes
- Version Scope: 1.0.x, 1.1.0-rc.1
- Dist Rationale: <why dist is intentionally not offered>
- Owner Approval: APPROVED
- Approving Authority: Package Owner
- Approval Date: YYYY-MM-DD
- Effective Date: YYYY-MM-DD
- Maintenance Owner: <when applicable>
```

`Version Scope` is a comma-separated list of exact SemVer versions, minor lines (`1.0.x`) or major lines (`1.x`); anything else is malformed and fails. A Decision created or approved after qualification cannot retroactively qualify a target.

The retained evidence records: Decision ID, record path, immutable commit, record and index blob IDs, record and index status at qualification, Owner approval evidence, effective instant, package, **approved channel**, version scope and coverage, delivery mode, rationale, maintenance owner, qualification target, candidate SHA and RAV start time. That channel becomes the PAV channel.

### 2.7 Evidence persistence is part of PASS

Qualification evidence that is not durably retained cannot be consumed by PAV or recorded by CI, so **the public qualifying RAV can report PASS only after the complete evidence has been persisted**:

```bash
composer release:verify-artifact -- --target=<target> --candidate-sha=<candidate-sha> --semantic-review-file=<path> --reviewed-archives-dir=<dir> --output-evidence=<evidence-path>
```

- `--output-evidence=<evidence-path>` is **mandatory**. Without it the command prints usage and exits `2`; it never verifies and never prints PASS.
- The destination must be **outside the candidate repository** (not the root, `.git/`, any subdirectory, or a symlink into it) so persisting cannot dirty the qualified candidate. The parent directory must already exist and be writable, and the destination must **not already exist** (stale evidence is never overwritten). The destination is validated before any verification work.
- Persistence is atomic and exclusive: JSON is encoded with fail-on-error semantics, written to an exclusively created temporary file in the destination directory, byte-count checked, flushed and closed, re-read and decoded, then published exclusively via hard link (`link($temp, $final)` followed by removing the temporary file) and re-read at the final path. The persisted JSON must equal the generated evidence and satisfy the canonical schema, and the candidate must still be clean at the candidate SHA. A failure at any step — unwritable or invalid destination, directory destination, pre-existing or concurrently created destination, aliased `--output-evidence` / `--output-json` destinations, short write, encoding or read-back failure, malformed or differing persisted data, or optional `--output-json` report persistence failure — is a **RAV FAIL with a non-zero exit**; it refuses to replace any pre-existing or concurrently created destination, strips any `qualification_evidence` `PASS` payload from the failed output, and rolls back only outputs created by that invocation (reporting any rollback failure explicitly).
- `ReleaseArtifactVerifier::verify()` is the in-memory engine: calling it with `is_qualifying: false` reports `INSPECTION_ONLY`, and even an in-memory `PASS` is **not** a qualifying lifecycle without durable persistence. Only `verifyQualifying()` (used by the CLI, and also exercised against temporary real-Git fixtures by unit tests such as `ReleaseArtifactQualificationTest`) returns `PASS` after durable persistence; a fixture-scoped `PASS` proves gate behavior in tests and is never actual package release qualification or authorization.

---

## 3. Published Artifact Verification (PAV) — Post-Publication

### 3.1 CLI

```bash
composer release:verify-published-artifact -- --qualification-evidence=<evidence-path> --output-json=<report-path> [options]
```

```bash
php scripts/release/verify-published-artifact.php --qualification-evidence=<evidence-path> --output-json=<report-path> [options]
```

| Option | Required | Description |
|---|---|---|
| `--qualification-evidence=<path>` | **Yes** | RAV qualification evidence (alias `--rav-evidence`). |
| `--output-json=<report-path>` | **Yes** | Durable machine-readable PAV report (see §3.8). Omitting it is a usage failure (exit 2). |
| `--target=<version>` / `--qualified-sha=<sha>` | No | Assertions that must equal the evidence. |
| `--package=<name>` | No | Must equal the evidence package. |
| `--composer-repository=<url>` | No | **Assertion only.** It must equal the approved channel bound in the evidence; otherwise PAV fails. It never selects the channel. |
| `--keep-temp` | No | Retain the isolated workspace for debugging (otherwise it is removed on success *and* failure). |
| `--format=<summary\|json>` | No | Console output format. |

### 3.2 Order of verification

1. **Complete evidence validation** (schema §2.4) — before any network work.
2. **Channel binding & pre-install dist correspondence** — the repository used is the evidence's `approved_distribution_channel`; a differing caller value fails. Default Packagist is explicitly disabled in the consumer manifest so resolution cannot silently use another source. For `dist` delivery, PAV determines the channel-corresponding qualified hash set (`git_archive` for Packagist, whose release-facing path/hash map is proven identical to `composer_archive.release_facing_hashes` and `content_manifest` by the qualification schema) **before** installation (`dist_correspondence_binding`), failing closed if absent, ambiguous, or contradictory instead of selecting a matching archive after installation.
3. **Source-only historical chain** (source-only only) — proven before installation (§3.5). Unavailable repository history fails closed.
4. **Isolated Composer installation** (§3.3).
5. **Exact resolved version** (§3.4).
6. **Installation mode, delivery metadata, SHA correspondence** (§3.6).
7. **Installed content correspondence** (§3.7).

#### Releases published before a rule was adopted

A published release is re-verified with the verifier contract at its own qualified commit, together with its retained qualification evidence. For `1.0.0-rc.4` that is the tooling at tag `v1.0.0-rc.4` (`c43dc9d8d9b89d0dc5f439eb721cd51caeba7b61`), whose archive contains the governance assets. Running a later verifier against an earlier release applies rules that did not exist at its release boundary, so such a `FAIL` does not contradict its historical qualification.

The governance-asset prohibition (`COMPOSER_PACKAGE_STANDARD.md` §26) applies to every candidate qualified after its adoption, without a waiver. It changes no published tag, retained evidence, or past result, and adds no gate.

### 3.3 Composer isolation and effective-configuration evidence

PAV runs in a fresh external root with an isolated `HOME`, `COMPOSER_HOME` (containing an explicit empty `config.json`), `COMPOSER_CACHE_DIR`, `COMPOSER_VENDOR_DIR` and `COMPOSER` (root manifest). **The child process inherits nothing**: its environment is built explicitly from those values, `COMPOSER_NO_INTERACTION`, `PATH`, and transport-only settings (`HTTP(S)_PROXY`, `NO_PROXY`, `SSL_CERT_FILE`, `SSL_CERT_DIR`, `CURL_CA_BUNDLE`) that cannot alter repository resolution or install mode. Therefore `COMPOSER_AUTH`, `COMPOSER_ROOT_VERSION`, `COMPOSER_MIRROR_PATH_REPOS`, `COMPOSER_PREFER_STABLE`, `COMPOSER_MINIMAL_CHANGES`, `COMPOSER_WITH_ALL_DEPENDENCIES`, any inherited `COMPOSER_*`, `XDG_*`, `GIT_CONFIG_*` and similar developer-machine policy are cleared. Plugins and scripts are disabled (`--no-plugins --no-scripts`, `allow-plugins: false`). Qualifying PAV uses no credentials.

The report retains non-secret audit evidence: Composer version, effective repository/channel, requested install flag and the effective `preferred-install` configuration, isolated root/home/cache, the controlled variables that were set, the **names** (never values) of inherited variables that were cleared, and the names of transport settings passed through. Credentials, `auth.json`, authorization headers and environment secrets are never persisted; the process environment is never dumped.

#### Required Composer audit evidence (fail closed)

The Composer version and the effective install preference are **qualifying evidence, not informational metadata**. Both are gathered inside the isolated root **before** any installation, recorded as ledger checks that gate PASS, and a failure stops PAV before `composer update` runs:

- `composer_version_evidence` — `composer --version --no-ansi` must exit `0` and print a `Composer version <x.y.z…>` line. A non-zero exit, empty or whitespace-only output, or output that is not recognisably Composer fails. The observed line is retained in `composer_audit.composer_version`.
- `preferred_install_evidence` — `composer config --no-ansi preferred-install` must exit `0` and report `dist`, either as a plain value or as a structured JSON object that has the catch-all `*` entry with every entry `dist`. This is reconciled with the consumer manifest (`preferred-install: dist`) and the `--prefer-dist` flag. Empty, `UNKNOWN`, unparseable, structured-without-catch-all, or contradictory (`source`, `auto`, any non-`dist` entry) values fail. The raw and normalised values are retained in `composer_audit.prefer_install`.

`UNKNOWN` is never retained or accepted as qualifying evidence.

### 3.4 Exact resolved-version proof

The root constraint is not evidence. After installation PAV reads Composer-supported observed metadata from `vendor/composer/installed.json` (required) and `composer.lock` when present (supporting): `installed.json` must expose a single entry whose package name equals the qualified package and whose observed version equals the qualification target (a leading `v` is normalised); when `composer.lock` is present, it must parse cleanly with a single matching package entry whose `version` agrees with the target (when `composer.lock` is absent, `lock_version` is recorded as `null`). Missing, duplicated, mismatching, or ambiguous `installed.json` metadata or contradictory `composer.lock` metadata fails. Requested version, resolved version, lock version, and installed package name are retained. The package's own `composer.json` (which intentionally has no static version) is never used.

### 3.5 Source-only historical chain

PAV consumes the same immutable evidence RAV produced and proves it again from history:

- the retained evidence is **reproduced** from the Decision commit and candidate objects and must equal what was retained (same Decision ID, path, immutable reference, package, channel, scope, target, candidate, timing);
- the candidate is contained in current history, and the Decision remains discoverable in the current Index with the same record path;
- **still `ACTIVE`:** the Index and record agree and the record is unchanged;
- **now `SUPERSEDED`:** the historical record still proves the old state; the current record and Index both say `SUPERSEDED`; the approved declaration and authority were **not rewritten**; the record and Index agree on `Superseded By`; each successor exists in the Index and as a record, agrees between record and Index, and **records that it supersedes** the predecessor (symmetry); cycles are rejected; the chain must end in an `ACTIVE` Decision. Merely checking `Superseded By != None` is insufficient and not accepted;
- repository or history unavailable (for example no Git history), missing or non-discoverable records, a broken or asymmetric chain, or a rewritten record: **FAIL**.

A later legitimate supersession does not invalidate the historical qualification; it also does not make the superseded Decision current authority.

### 3.6 Installation mode, delivery metadata, SHA correspondence

The mode is proven from Composer's installed-package metadata (`installation-source`), never from flags. PAV retains: `installation-source`, `dist` type/URL/reference, `source` type/URL/reference, resolved package and version, and install path. URLs are redacted (userinfo removed, query values masked).

- If `dist` is exposed (installed metadata, or lock — which must agree) and the observed mode is `source`: **FAIL**, even if Composer succeeded, the source content is correct, or a source-only Decision exists.
- If `dist` is not exposed, `source` is exposed and observed, the qualified policy is `source-only`, and the historical chain passes: allowed. Otherwise: FAIL.
- The observed `dist`/`source` reference must equal the qualified candidate SHA. A tag string equal to a caller tag is not accepted.

### 3.7 Content correspondence & fault classification

When `dist` is installed, PAV compares every installed release-facing path against the channel-corresponding qualified hash map bound **before** installation (`dist_correspondence_binding`, determined from the approved channel `https://repo.packagist.org` → VCS/GitHub tag archive `git_archive`, reusing the single equivalent hash map proven identical to `composer_archive.release_facing_hashes` and `content_manifest` under `CI_WORKFLOW_STANDARD.md` §2.6; never selected after installation by choosing whichever archive happens to match). When `source-only` is installed, required files are compared against the qualified `content_manifest` (Git tree blobs). Every manifest path must exist and hash identically, so nested differences or injected files inside `src`/`examples` change the directory hash and fail. The installed package must also contain every required file, reject sensitive/development material, governance assets (in a `dist` installation), generated investigation outputs, and symbolic links, and retain the proprietary license without a static version in `composer.json`.

On PAV `FAIL`, without independent corroborating proof, PAV retains all observed symptoms (`checks`, `delivery_evidence`) and classifies `fault_classification` as `undetermined` (`NOT PASS`). Ordinary operator reconciliation determines whether the cause is a distribution-channel fault (channel repair + re-PAV; no new release required) or an immutable published-content fault (requires a new exact release under `CI_WORKFLOW_STANDARD.md` §2.7; never retagging).

PAV does not own Publication State (`publication_state_disposition` is `NO_AUTO_VERDICT` by default); only when PAV exposes credible contradiction of exact target package availability (exact package identifier not found on the bound channel or coherent Composer metadata resolved a different version for the exact package — never generic 404s, similarly named packages, missing/ambiguous metadata, or local/tool failures), it records `RE-VERIFY` to trigger re-verification under `LIBRARY_PRESENTATION_STANDARD.md` §8.1.2 without automatically declaring Published or Unpublished.

---

### 3.8 Report persistence is part of PASS

CI Workflow §2.6 requires the exact version, resolved source/dist identity, installation mode, installed path/content evidence and result to be retained, so **the public qualifying PAV can report PASS only after its complete report has been persisted**:

- `--output-json=<report-path>` is **mandatory** (usage failure, exit `2`, without it) and follows the same destination rules as §2.7: outside the repository tree, existing parent directory, not already existing, validated before any network work. Temporary isolated Composer roots are never the durable destination.
- The persisted JSON is the complete result: `status`, `fault_classification`, `publication_state_disposition`, `package_name`, `target_version`, `qualified_sha`, `installation_mode`, `installed_path`, `composer_audit` (version, effective channel, install preference, controlled environment), `delivery_evidence` (installation source, dist/source type/redacted URL/reference, resolved package/version/install path), every check (resolved version, installation mode, qualified reference, installed content, forbidden content), `failures` and `verified_at`. When PAV fails verification checks, the `FAIL` report is still durably persisted to `--output-json` with a non-zero exit; by contrast, a pre-persistence or persistence failure (bad/colliding destination, write or read-back failure) refuses to overwrite any pre-existing or concurrently created destination and publishes no new report to `--output-json`.
- Write, read-back or comparison failure turns the result into **FAIL with a non-zero exit**; `OVERALL RESULT: PASS` is printed only after persistence succeeded.
- `PublishedArtifactVerifier::verify()` is the in-memory engine (returning `PASS` or `FAIL` in memory without durable report persistence); the public qualifying lifecycle is `verifyQualifying()`, which returns `PASS` only after durable report persistence.

---

## 4. Qualifying vs. Test-Only Boundaries

| Capability | Qualifying (Actual Release) | Test-Only / Non-Qualifying |
|---|---|---|
| RAV | `ReleaseArtifactVerifier::verifyQualifying()` (the CLI) on the exact `main` candidate SHA **plus** durable evidence persistence (combined with Full Applicable CI on that same SHA for release-SHA qualification after Strict Lead Acceptance; Tag/Publish still require separate Owner release authorization) | In-memory `verify()` results (`PASS`/`FAIL` without durable persistence, or `INSPECTION_ONLY` when `is_qualifying=false`), and real-Git fixture unit tests (`ReleaseArtifactQualificationTest` + `ReleaseRepositoryFixture`) calling `verifyQualifying()` to produce a genuine **fixture-scoped** persisted `PASS` as gate test evidence (never actual package qualification) |
| PAV | `PublishedArtifactVerifier::verifyQualifying()` (the CLI): real isolated Composer resolution from the bound channel **plus** durable report persistence | In-memory `verify()` (returns `PASS` or `FAIL` in memory without a durable qualifying report), and `inspectPreinstalledFixture()` (always returns `INSPECTION_ONLY`, never `PASS`) |
| Repositories | Only the qualification-bound approved channel (`https://repo.packagist.org` for `dist`, or the immutable Decision-bound HTTPS channel for `source-only`) | Temporary real-Git fixtures (`ReleaseRepositoryFixture`) in RAV unit tests can produce a **fixture-scoped** `PASS`; fake/preinstalled Composer fixtures in PAV unit tests (`ComposerAuditEvidenceTest`, etc.) call in-memory `PublishedArtifactVerifier::verify()` (returning `PASS`/`FAIL` as test evidence, never actual published-package qualification), while `inspectPreinstalledFixture()` always returns `INSPECTION_ONLY` |
| Evidence input | Complete schema-valid RAV evidence required for actual qualifying PAV | Intentionally incomplete or malformed evidence is used in negative unit tests—both gate-level fail-before-Composer tests against full `PublishedArtifactVerifier::verify()` (e.g., `PublishedArtifactEvidenceTest::testIncompleteEvidenceFailsBeforeAnyComposerWork()`) and individual `evaluate*` methods |

---

## 5. Automation and CI Policy

1. **Maintained tools:** RAV and PAV are repository-owned tooling under `CI_WORKFLOW_STANDARD.md@10.2.0` (`DEC-065`) and `TESTING_STANDARD.md@5.2.0`; their behavior is covered by the unit suite under `tests/Unit/ReleaseVerification/`.
2. **Deterministic & agnostic:** neither tool is hard-coded to a release version; both accept any valid SemVer target and candidate SHA.
3. **Fail-closed:** qualifying commands have no skip flags.
4. **Execution boundary:** having this tooling (and passing unit tests, including fixture-scoped `verifyQualifying()` tests) establishes gate conformance only. Running RAV or PAV for an actual release occurs only during that release's own preparation and post-publication work units, and RAV alone never substitutes for Full Applicable CI on the exact `main` SHA, Mandatory Pre-Release Strict Lead Acceptance, Owner release authorization, or (before first Stable only) published-RC CVH and two independent real Host validations.
