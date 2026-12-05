# Contributing to Maatify Rate Limiter

`maatify/php-rate-limiter` is the standalone, framework-agnostic Composer package
with Composer identity `maatify/php-rate-limiter`. It is proprietary and remains
in pre-release development. Runtime code belongs under `src/`; tests belong under
`tests/`; package behavior and boundaries are documented in
[RATE_LIMITER_PACKAGE_REFERENCE.md](RATE_LIMITER_PACKAGE_REFERENCE.md) and the
supporting files under `docs/`.

## Package boundaries

The package owns deterministic rate-limit evaluation, bounded scoring, budgets,
correlation, circuit-breaker behavior, failure modes, the public DTO/service
contracts, and the official Redis persistence semantics. The host owns account and
session truth, the Redis client and connection lifecycle when using the official
Redis store, custom storage and locking when selecting another backend, transport
responses, authorization, logging destinations, and cross-domain reporting. Keep
the runtime framework-agnostic and storage-agnostic at the contract/core level.

The canonical source topology is a single capability:

```text
src/{Builder,Command,Config,Contract,DTO,Enum,Exception,Repository,Service}/
```

Do not introduce capability wrappers, duplicate namespaces, compatibility shims,
or alternate source roots.

## Ways to contribute

- Improve tests, documentation, examples, or verification scripts while keeping
  the current public and behavioral contract intact.
- Propose a focused correction with evidence from the current runtime and tests.
- Discuss security, storage, concurrency, or architecture concerns before coding
  when the change affects a package boundary.

## Architecture discussion

Any change to the public API, behavioral contract, architecture, source topology,
persistence boundary, or security semantics must be discussed and approved before
implementation when it goes beyond a localized, proven fix. A GitHub Issue is not
required for every change; use the appropriate repository discussion or maintainer
approval route for the scope and sensitivity of the proposal.

## Local verification

The repository does not commit `composer.lock`. Run the following from the repository root; dependency resolution may create an ignored temporary lock file.

Dependency-policy verification requires a Composer 2.10-compatible policy model.
Check the local Composer version before running the policy and audit commands:

```bash
composer --version
```

The authoritative local policy verification uses `config.policy` and must not
be replaced by an older Composer release that cannot evaluate that model.

```bash
composer validate --strict
php scripts/ci/check-composer-php-boundary.php
php scripts/ci/check-php-runtime-security.php
bash scripts/ci/composer-update-actual-platform.sh
composer format:check
composer format
composer analyse
composer test
composer test:unit
composer test:integration
composer test:core
composer test:archive
bash scripts/ci/run-phpunit-32bit.sh --group php32
composer audit --no-interaction --abandoned=fail
bash scripts/ci/run-consumer-verification.sh
bash scripts/ci/check-php-syntax.sh
bash scripts/ci/check-readme-examples.sh
bash scripts/ci/run-examples.sh
bash scripts/ci/check-whitespace.sh
ACTIONLINT_BIN=/path/to/actionlint bash scripts/ci/lint-workflows.sh
```

Note on `composer.json` `config.platform.php`: because the repository pins `config.platform.php` to `8.4.0` for lowest-supported floor resolution, plain `composer update` resolves against PHP 8.4.0 rather than the local interpreter. Use `bash scripts/ci/composer-update-actual-platform.sh` to verify latest-compatible dependency resolution against the actual local PHP runtime without leaving `composer.json` modified. `php scripts/ci/check-composer-php-boundary.php` verifies the technical minimum vs security-floor Composer boundary, and `php scripts/ci/check-php-runtime-security.php` verifies the runtime PHP security floor.

`composer format:check` is the complete non-mutating PER Coding Style 3.1
verification command: it checks the PHP-CS-Fixer PER-CS 3.0 baseline and the
repository-owned PER 3.1 delta verifier. `composer format` applies baseline
formatting and then runs the same non-mutating delta verification; any remaining
PER 3.1 delta violation requires a manual mechanical fix.

`composer test` runs the full maintained Unit, Integration, and System suites
through the repository's canonical Redis lifecycle. It therefore requires
Docker with Compose support for the repository-owned disposable Redis 7.0.15
service. `composer test:unit` runs the Unit suite without Redis or Docker, and
`composer test:integration` is the focused canonical entrypoint for the
Integration suite through that same lifecycle. The Integration suite requires
both PHP `ext-pcntl` (for forked PHP worker concurrency proofs) and PHP
`ext-redis` (`RedisFullCapabilityStoreExtRedisIntegrationTest` fails explicitly
if `ext-redis` is absent under Redis orchestration); neither `ext-pcntl`,
`ext-redis`, nor Predis is a package runtime dependency in `composer.json`.
`bash scripts/ci/run-phpunit-32bit.sh --group php32` runs PHPUnit on an actual 32-bit PHP
(`linux/386`) container against an isolated Redis container (requires Docker with
`linux/386` emulation/support). The bare script forwards its arguments to PHPUnit,
so omitting `--group php32` runs the unfiltered suite on the 32-bit runtime rather
than the dedicated CI lane.
System tests are included
in the full `composer test` run and protect end-to-end engine workflows and
behavioral contracts.

`composer test` is the union of two disjoint parts that use the same Redis
lifecycle: `composer test:core` runs every suite except the PHPUnit group
`archive`, and `composer test:archive` runs that group alone. The `archive` group
holds the replays of the `investigations/k2-identity-admission-97` archive through
the real engine (stream, fixture, CGN-B model, G7 and NM-10 replays, including the
NM-10 real-Redis parity test of the Integration suite); it is long-running and
deterministic. `composer test:archive` fails when the group contains no test.

Run the consumer verification harness twice from clean consumer directories:

```bash
bash scripts/ci/run-consumer-verification.sh
```

The harness requires Docker with Compose support and PHP `ext-redis` (the
consumer verification fixture requires `ext-redis` in
`consumer-verification/composer.json.template` and exercises real phpredis
interoperability in `consumer-verification/verify.php`), while the package
itself does not require `ext-redis` or Predis at runtime. It reuses the
repository-owned Redis 7.0.15 Compose contract; each of its two runs creates a
fresh disposable Redis state and cleans it afterward. It validates the package
as an external Composer consumer, including autoloading and the public runtime
surface.

To verify the lowest supported dependency bounds on PHP 8.4, run:

```bash
composer update --prefer-lowest --prefer-stable --no-interaction --prefer-dist --no-progress
composer dump-autoload --optimize --strict-psr
composer check-platform-reqs
composer analyse
composer test
composer test:integration
```

After lowest-supported verification, restore the latest-compatible dependency
state against the actual local PHP platform before continuing work:

```bash
bash scripts/ci/composer-update-actual-platform.sh
```

The CI verification mapping is intentionally split across its gates:

- The `composer test:core` matrix runs on PHP 8.4, 8.5, and 8.6: the full Unit, Integration, and System suite except the `archive` group. It does not include the dedicated 32-bit PHP job.
- The dedicated `php-32bit` job runs only `bash scripts/ci/run-phpunit-32bit.sh --group php32` on an actual `linux/386` PHP 8.4 container; it is not part of the `composer test:core` matrix.
- The `composer test:archive` matrix (Archive Replay Suite) runs the `archive` group on PHP 8.4, 8.5, and 8.6; the Final Gate requires it, so `composer test:core` and `composer test:archive` together are the complete `composer test` in CI.
- The focused `composer test:integration` job runs independently on PHP 8.4 with `ext-redis`; the suite also requires `ext-pcntl` for its forked concurrency proofs.
- The lowest-supported dependency job runs the complete `composer test` as its two parts in sequence, `composer test:core` then `composer test:archive`, the `archive` group included; `composer test:archive` also runs when `composer test:core` fails, so both parts report their failures, as the single `composer test` run did.
- The PHP runtime security floor check runs in every PHP job, including each matrix job, not only on PHP 8.4. PHP syntax, PHPStan, Composer audit, Consumer Verification (with `ext-redis`), the Composer runtime-security/technical-boundary controls, and lowest-supported dependency verification run on PHP 8.4.
- The PHP coding-style gate runs on PHP 8.5.
- Workflow lint and whitespace are repository-level gates, not PHP compatibility-matrix jobs.

The `check-php-runtime-security.php` check is a standalone guard over the technical PHP floor and
the selected security floor, while `test-php-security-and-boundary.php` exercises the boundary controls.
Run both local equivalents directly:

```bash
php scripts/ci/check-php-runtime-security.php
php scripts/ci/test-php-security-and-boundary.php
```

`composer-update-actual-platform.sh` verifies dependency resolution against the actual local PHP platform;
it is not a substitute for the dedicated 32-bit job or for running the Unit suite without Redis/Docker.
`ext-redis` is a verification prerequisite for the Redis-backed Integration and Consumer Verification
gates, and `ext-pcntl` is an additional prerequisite for the Integration suite's forked concurrency
proofs; neither is a package runtime requirement.

Before a release, the `Stability Evidence` workflow (`.github/workflows/stability-evidence.yml`, dispatch only) is run on the
candidate commit. It calls the CI Quality Gate itself (`ci.yml` through `workflow_call`) `repeats` times in parallel (input
`repeats`, 1–25) on that commit (input `ref`, the full SHA, which must be the head of the dispatched branch). Every job of every
repeat is the normal gate, unmodified, so it measures the per-run failure rate of the gate on the release candidate. Its
results, the job outcomes and durations of each repeat, are recorded under `investigations/stability-release/`.

Workflow linting uses actionlint v1.7.12 with a verified checksum; install that version locally or provide its path through `ACTIONLINT_BIN`.

## Pull requests and review expectations

Keep changes within the requested scope, preserve runtime behavior unless a
separately authorized correction is required, and include the exact verification
results in the pull request description. Explain public, architectural, security,
concurrency, or persistence effects explicitly. Do not change pinned standards or
silently expand the package boundary. Do not commit generated dependencies or
local credentials.

## Security reporting

Report sensitive security vulnerabilities to `support@maatify.dev`. Do not publish
exploit details, credentials, or other sensitive vulnerability information in a
public GitHub issue. Use public issues only for non-sensitive defects and general
discussion.

## Composer lock policy

This standalone library intentionally does not commit `composer.lock`. Contributors
must validate both the declared dependency constraints and the supported lowest
dependency bounds locally. CI resolves dependencies from `composer.json`; temporary
lock files created by Composer remain local and must not be added to the repository.
