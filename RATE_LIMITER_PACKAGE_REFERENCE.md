# Maatify Rate Limiter Package Reference

**Package:** RateLimiter
**Namespace:** `Maatify\RateLimiter`
**Status:** LOCKED — Architecture Contract
**Location:** `src/`

This document explains **why** the RateLimiter package is designed the way it is.
It is an architectural contract intended to prevent accidental weakening, incorrect refactors, or scope creep.

Behavioral rules are specified in:
- `docs/DECISION_MATRIX.md`
- `docs/POLICIES.md`
- `docs/DEVICE_FINGERPRINT.md`
- `docs/KEY_STRATEGY.md`
- `docs/FAILURE_SEMANTICS.md`
- `docs/SIMPLE_THROTTLING.md`

The [Usage Guide](docs/guides/USAGE_GUIDE.md) is the consumer-facing walkthrough, [`examples/basic-rate-limit.php`](examples/basic-rate-limit.php) is the runnable consumer assembly, [`examples/admission-hardening.php`](examples/admission-hardening.php) demonstrates the unified Admission setup and rotation/revocation lifecycle, and [`examples/infrastructure-failure.php`](examples/infrastructure-failure.php) demonstrates the failure boundary. This root document remains the canonical package contract and complete public runtime inventory.

## Package Fit and Boundaries

`maatify/php-rate-limiter` is a standalone, framework-agnostic Composer package for deterministic, multi-signal rate-limit decisions. It protects host-selected operations such as login, OTP/step-up, and API-heavy access. The package owns enforcement evaluation, its bounded state semantics, and the optional official Redis full-capability persistence implementation. The Host owns account/session truth, transport behavior, the Redis client and connection lifecycle when using that implementation, custom storage implementations when selecting another backend, authorization, logging destinations, and cross-domain reporting.

For authentication correlation, the package uses the opaque `correlationId` supplied by the Host when present, else `accountId` when present, else no subject and no observation (presence as defined in #185, F-185-04). The package does not derive subjects from raw usernames or email addresses, and it stores only domain-separated keyed-HMAC correlation members.

The package is currently proprietary and in pre-release development. It is not a published stable Packagist distribution.

## Breaking account composition boundary (DEC-046)

Account-scope derivation is E1 only. The encoding enum/selector, V2 account deriver and injectable deriver interface are removed. Advanced `EvaluationPipeline` construction now takes `(store, correlationStore, decayCalculator, keySecret, envScope, clock, budgetClock, antiEquilibriumClock, ephemeralClock, previousKeySecret = null)`. Budget clock is required; nullable Gate/Bucket clocks preserve backend-time dispatch. Helpers remain available standalone.

Writer/reader capture and retain distinct stable root/account-view pairs before binding; an internal closed binding handoff prevents the Builder reader from querying a mutable provider again. It cannot carry an arbitrary view or another root. Custom adapter storage/transaction conformance remains a separate obligation. Reader composition uses only the rate role and its read-only capabilities; its advanced DEC-032 fallback remains documented.

Existing V2 traffic is not migrated. Switching loses visibility of Set A state and derivative Set B identities; mixed workers and live rollback are unsupported. New isolated traffic needs homogeneous workers, compatible store views and complete v1/e1 ACL grants. Current/Previous secret/material generations remain within E1.

## Breaking non-account key framing boundary (DEC-047)

Non-account keys for K1–K3, correlation (`device_cap_ip`, `device_cap_account`, `churn`, `dilution`, `distributed_account_devices`, `distributed_account_occurrences`, and their bridges/watches/confirmations) and adaptive IPv6 families use canonical checked `u32be` length-prefixed framing (`f1`) with a closed 33-purpose registry and dedicated HMAC domain (`maatify.rate-limiter.key-domain.non-account.f1`). They keep the existing physical `v1` root layout with no `e1.` prefix. Writer and operational reader share one immutable internal implementation for K1–K3 and one shared checked implementation for simple fixed-window throttling.

E1 account bytes (`e1:`) and simple fixed-window bytes (`v1:budget`) are unchanged and have no intended state reset. `LocalFallbackLimiter` and `DeviceIdentityResolver` / `FingerprintHasher` are unchanged. Switching existing traffic starts a fresh isolated key space for affected non-account families and K1-dependent credential-spray wrappers/watches until prior TTLs expire; mixed workers, live rollback, cross-format block preservation, dual-read/write, migration, and Redis data deletion are unsupported. Current/Previous secret and material rotation inside `f1` remains supported.

## Breaking Admission hardening boundary (DEC-048, DEC-049, DEC-050)

Admission logical keys, token MACs, permit context commitments, and Redis physical two-field wrappers use canonical checked `u32be` framing (`a1` / `v2`) with a closed 12-purpose registry (`AdmissionScopePurpose`) under the explicit physical layout `maatify:rate-limiter:v1:{sha256(namespace)}:adm:a1:*`, separating `:adm:a1:fence:` from `:adm:a1:epoch:`. Opted Admission policies require explicit `bindingKeySecret`, `admissionTrustDomain`, and `admissionStateSecret` (≥ 32 random bytes) on `RateLimiterConfig` (validated before any backend command); non-opted consumers require none of them. Account-wide `binding_epoch` (`DEC-048` D4) and shared configuration `pcfg` (`DEC-049`, superseding `DEC-038`) are keyed solely by the durable `admissionStateSecret` and survive arbitrary outer `keySecret` rotations. Credentials and permits require `v = 2` (legacy `v = 1` rejected), binding credentials to `(cohort, env, trustDomain, account, subject)` and binding permits (`<= 512` chars) to full request context (`ctx`) before any store claim or scoring. Explicit permit-bearing outcomes of a healthy opted policy continue to settle even after the fleet fence closes (`DEC-050`, superseding `DEC-027`). Mixed pre-G3/post-G3 workers, live rollback, cross-version tokens, live migration, dual-read/dual-write, Redis deletion, and reusing `admissionStateSecret` after persistence loss are unsupported.

## Source Topology

**Source Topology: Single Capability**

The package exposes one rate-limiting capability. Its canonical runtime roots are:

    src/
    ├── Builder/
    ├── Command/
    ├── Config/
    ├── Contract/
    ├── DTO/
    ├── Enum/
    ├── Exception/
    ├── Repository/
    └── Service/

All public runtime classes and interfaces use the `Maatify\RateLimiter` namespace
under the responsibility that owns them. There are no `Domain`, capability-wrapper,
`Engine`, `Device`, `Penalty`, `Policy`, `DTO/Internal`, or `DTO/Store` runtime roots.

Current ownership within those roots is explicit: `Repository/` owns the base,
rotation, hard-block cycle, punishment-lifecycle, full-capability, and official
Redis storage boundaries; `Config/` owns the block-policy, the simple
fixed-window throttle policy contract and its convenience implementation, and
explicit post-punishment opt-in markers; `Enum/` owns package-owned enums;
`Service/` owns the composite runtime, the simple fixed-window throttle
runtime, post-punishment claim, evaluation, circuit, fallback, identity, and
operational boundaries; and `DTO/` owns the generation-bound score,
punishment-lifecycle, runtime-result, simple-throttle-result, and operational
serialized data shapes listed below.

## Operational Read / Reporting Classification

**Classification: In Scope.**

The package owns persisted operational semantics for the rate limiter and supplies the optional official Redis persistence implementation. A Host may supply a concrete storage implementation when selecting another backend. A point-in-time operational read is therefore a package capability, not a generic dashboard or cross-domain reporting layer.

Package-owned operational concepts are:

- score state;
- temporary block state;
- account budget;
- known-device micro-cap;
- budget cooldown;
- circuit-breaker state; and
- simple fixed-window state (DEC-013/DEC-012).

The Host owns:

- the Redis client and connection lifecycle when using the official Redis store;
- a custom persistence backend when selecting another implementation;
- account and session source of truth;
- HTTP and transport behavior;
- permissions;
- dashboards and UI;
- cross-package aggregation; and
- exports.

The public operational contract is `Maatify\RateLimiter\Service\RateLimitOperationalReaderInterface` and its production implementation `Maatify\RateLimiter\Service\RateLimitOperationalReader`, together with the operational DTOs listed below. The query is:

    RateLimitContextDTO + BlockPolicyInterface
        → RateLimitOperationalReaderInterface::read()
        → RateLimitOperationalSnapshotDTO

This is a point-in-time operational observation and is not an alternate enforcement API; under DEC-032, non-mutating reads are guaranteed through `buildOperationalReader()` or a compliant store implementing `OperationalReadOnlyStoreInterface` (root and captured E1 view as applicable), whereas a directly constructed Advanced Path reader over a store without that capability retains the legacy `checkBlock()`/`getBudget()` fallback, which may perform expiry housekeeping. The operational `effectiveScore` reflects decay of the stored score. Enforcement separately evaluates active post-punishment re-entry (F-185-41). `RateLimiterInterface::limit()` remains the consumer enforcement API.

Within `RateLimitOperationalBudgetDTO`, `accountBudgetActive` is a point-in-time observation that requires both a present account budget reaching `count >= threshold` and membership inside its 24-hour epoch (exact integer check without forming `epochStart + 86400`; future non-negative epochs stay within the epoch and exact elapsed equality at 86400s is outside) — `false` covers absent, below-threshold, or expired state and does not represent cooldown issuance, command eligibility, or a final enforcement decision. `cooldownRemainingSeconds` is the exact non-negative semantic remaining duration (`max(0, updatedAt + cooldown_seconds - now)`) computed without overflowing `updatedAt + cooldown_seconds`; it is neither a backend physical TTL nor the `retryAfter` of an issued budget block (`0` occurs for both an absent marker and a present semantically expired marker, so `0` does not prove physical marker absence or permission to re-issue, while representable future-marker skew is preserved). A negative timestamp actually consumed by those arithmetic checks (DEC-017) or a present future cooldown marker whose exact remaining duration exceeds native `int` raises an explicit non-backend `RateLimiterException` — never `BackendFailureException`, fallback, or score-decay saturation (with no native64 claim for Redis, whose Lua time bounds remain unchanged; see `docs/FAILURE_SEMANTICS.md`).

`Maatify\RateLimiter\Builder\RateLimiterBuilder::buildOperationalReader()` (DEC-012) is the Production Default Read Path: it returns `Maatify\RateLimiter\Service\CompositeRateLimitOperationalReaderInterface`, coordinated from the Builder's own current registered state (score-policy registry, simple-policy registry, effective clock, effective `DeviceIdentityResolverInterface`, active/previous key configuration, environment scope, rate-limit store, circuit-breaker store):

    RateLimitContextDTO + policyName
        → CompositeRateLimitOperationalReaderInterface::readScorePolicy()
        → RateLimitOperationalSnapshotDTO

    policyName + subject
        → CompositeRateLimitOperationalReaderInterface::readSimpleThrottle()
        → SimpleRateLimitOperationalSnapshotDTO

Both methods resolve the named policy from the Builder's own registry, so a Host customizing a policy through `withPolicy()`/`withSimpleThrottlePolicy()` never has to reconstruct or re-supply that policy object to read it back; an unknown name raises `RateLimiterException`. `buildOperationalReader()` does not run `build()`'s mutation-only capability preflight, because read-only construction never invokes a mutation-only primitive. The existing `RateLimitOperationalReaderInterface`/`RateLimitOperationalReader` remain fully source-compatible as the Advanced Path (under DEC-032, `buildOperationalReader()` enforces `OperationalReadOnlyStoreInterface` on the store — root and captured E1 view as applicable — for non-mutating reads, whereas a directly constructed Advanced Path reader over a store without that capability retains the legacy `checkBlock()`/`getBudget()` fallback, which may perform expiry housekeeping, and a directly constructed composite reader inherits its underlying collaborator's contract).

Simple fixed-window persisted state (DEC-013) is inspected through `Maatify\RateLimiter\Service\SimpleRateLimitOperationalReaderInterface`/`Maatify\RateLimiter\Service\SimpleRateLimitOperationalReader`, returning `Maatify\RateLimiter\DTO\SimpleRateLimitOperationalSnapshotDTO`. This is an operational inspection of persisted state — it is not a second enforcement operation, not `check()`/`peek()`, not reservation/pre-authorization, and does not mutate state when composed through `buildOperationalReader()` or backed by a compliant `OperationalReadOnlyStoreInterface` store (a directly constructed `SimpleRateLimitOperationalReader` over a store without that capability likewise retains the legacy `getBudget()` fallback, which may perform expiry housekeeping under DEC-032). Current always wins when its epoch is active; Previous is used only as a read-only fallback when Current is absent, with `fromPreviousGeneration = true` and no `max()`/sum() merge.

Correlation distinct-set members, watch-flag internals, churn sets, and dilution sets are intentionally unsupported reporting dimensions. They are internal bounded enforcement structures without a stable operational reporting semantic. The operational read surface has no mutation/reset/unblock API, global listing, arbitrary key lookup, raw-key exposure, historical audit store, Host joins, cross-package reporting, or correlation-set inspection.

Distributed-account correlation is an enforcement capability, not an operational reporting
surface. The runtime returns bounded K5 member snapshots internally to apply involved-device
blocks; it does not expose correlation members through the operational reader.

## Public Runtime API Inventory

The following inventory describes the current public runtime types. Test and support classes are excluded.

### Public Interfaces

| Type | Responsibility |
| --- | --- |
| `Maatify\RateLimiter\Service\RateLimiterInterface` | Consumer entrypoint contract: `limit(Maatify\RateLimiter\DTO\RateLimitContextDTO, Maatify\RateLimiter\Command\RateLimitCommand): Maatify\RateLimiter\DTO\RateLimitResultDTO`. |
| `Maatify\RateLimiter\Repository\RateLimitStoreInterface` | Atomic counters, blocks, budgets, and backend health boundary. |
| `Maatify\RateLimiter\Repository\BudgetSeedStoreInterface` | Additive capability for atomic budget-epoch seeding across key rotation: active Current wins (ignoring the seed), an expired seed starts a fresh epoch, a selected active seed requires a canonical non-negative `seed.count` and native-integer-representable `seed.count + $amount` before any target write, and Previous remains read-only. |
| `Maatify\RateLimiter\Repository\CorrelationStoreInterface` | Bounded distinct-count and watch-flag boundary. |
| `Maatify\RateLimiter\Repository\CorrelationRotationStoreInterface` | Additive capability for atomic credential-spray continuity across key rotation; previous state is read-only. |
| `Maatify\RateLimiter\Repository\BoundedCorrelationStoreInterface` | Additive bounded distinct operation for device-cap and correlation state; preserves the base contract. |
| `Maatify\RateLimiter\Repository\BoundedCorrelationRotationStoreInterface` | Additive bounded current/previous-generation distinct operation with a current-only bridge. |
| `Maatify\RateLimiter\Repository\BoundedCorrelationSnapshotStoreInterface` | Additive bounded distinct operation returning the complete logical member snapshot and fixed expiry. |
| `Maatify\RateLimiter\Repository\BoundedCorrelationSnapshotRotationStoreInterface` | Snapshot-capable current/previous-generation operation with read-only previous state and a current-only bridge. |
| `Maatify\RateLimiter\Repository\CircuitBreakerStoreInterface` | Circuit-breaker state persistence boundary (`load()` / `save()`). Incoming state must satisfy the circuit-breaker value domain (`CLOSED`/`OPEN`/`HALF_OPEN`, non-negative native `int` scalar and history timestamps, DEC-017). |
| `Maatify\RateLimiter\Repository\CircuitBreakerProbeStoreInterface` | Additive atomic per-policy recovery-probe lease capability. |
| `Maatify\RateLimiter\Repository\HardBlockCycleStoreInterface` | Additive atomic L2+ block, hard-cycle, and decay-pause capability; Previous is read-only. |
| `Maatify\RateLimiter\Repository\PunishmentLifecycleStoreInterface` | Generation-bound K4 mutation, atomic punishment publication, and one-shot claim capability; stale conflicts are non-applied results and malformed generated state fails explicitly. |
| `Maatify\RateLimiter\Repository\FullCapabilityStoreInterface` | Aggregate contract including the punishment lifecycle capability without declaring new methods. |
| `Maatify\RateLimiter\Repository\SnapshotFencedScoreStoreInterface` | Additive snapshot-fenced score write (`incrementIfSnapshot()`, caller-time mirror `CallerTimeSnapshotFencedScoreStoreInterface`) for a K1/K2/K3/K5 write that carries a decay credit; required by `build()` for any policy that writes a score (DEC-030). |
| `Maatify\RateLimiter\Repository\CircuitBreakerStateCasStoreInterface` | Additive circuit-breaker save fenced by the opaque version that was read (`loadWithVersion()` / `saveIfVersion()`, where `''` represents absent state, distinct from a persisted empty/malformed payload): incoming state must satisfy the circuit-breaker value domain (DEC-017), and persisted state is validated before version comparison or overwrite so malformed persisted state fails explicitly even when `$expectedVersion` is stale (DEC-031). In `RedisFullCapabilityStore`, the opaque version is the exact stored raw bytes, incoming-state validation throws `RateLimiterException` locally in PHP after DEC-041 ownership admission, malformed persisted state returns a Redis server error reply propagated unchanged per DEC-018 by the Host `RedisCommandExecutorInterface`, and reply handling follows D41 and DEC-051 (`0`/`'0'` is a valid mismatch; on direct calls bare `false` is rejected by `binaryFlag()`, whereas inside `transactRequest()` a bare `false` outer overlay envelope fails in `evalInRequest()` as an incomplete-overlay step blocking commit, an invalid inner CAS reply after a complete envelope fails in `binaryFlag()` after delta import, and `true` stages the write in held request changes until verification and commit). An applied save avoids stale overwrites rather than guaranteeing every concurrent failure report is persisted. On the normal fenced failure-report path, `CircuitBreaker` makes at most 3 total attempts while `CLOSED` (re-reading on a miss if another attempt remains and returning if no longer `CLOSED`), drops the current report after 3 misses without an exception or transition signal, and emits open signals for that fenced transition only after an applied CAS save (the non-fenced/emergency fallback path under DEC-015 is separate); required by `build()` of the circuit-breaker store (DEC-031; failure accounting remains governed by DEC-015 provenance). |
| `Maatify\RateLimiter\Repository\ScoreReplaceStoreInterface` | Additive atomic write that returns the score it replaced (`replaceScore()`, caller-time mirror `CallerTimeScoreReplaceStoreInterface`), with a fresh TTL as `set()` gives; used for the repeated-missing-fingerprint marker and required by `build()` for a policy with `k4_repeated_missing_fp > 0` (DEC-031). |
| `Maatify\RateLimiter\Repository\E1KeyspaceStoreInterface` | Required capability for score-runtime stores that keeps the account-bearing keys of the E1 derivation under their own physical prefix (DEC-044): `e1Keyspace()` returns a view of the **same** store instance (one request state, one ownership, one `transactRequest()`) that accepts only E1 keys and only the families that hold them. Implemented by `RedisFullCapabilityStore`; required for the rate-limit/correlation roots of the score runtime and for the rate-store root of its reader (DEC-046). No encoding selector exists. |
| `Maatify\RateLimiter\Repository\OperationalReadOnlyStoreInterface` | Additive block and budget reads that write nothing (`peekBlock()` / `peekBudget()`, caller-time mirror `CallerTimeOperationalReadOnlyStoreInterface`): the runtime read's validation, and an expired key is null and stays where it is. Operational Read reads through them; required by `buildOperationalReader()` (DEC-032). |
| `Maatify\RateLimiter\Repository\CallerTimeRateLimitStoreInterface`, `CallerTimeBudgetSeedStoreInterface`, `CallerTimeCorrelationStoreInterface`, `CallerTimeCorrelationRotationStoreInterface`, `CallerTimeBoundedCorrelationStoreInterface`, `CallerTimeBoundedCorrelationRotationStoreInterface`, `CallerTimeBoundedCorrelationSnapshotStoreInterface`, `CallerTimeBoundedCorrelationSnapshotRotationStoreInterface`, `CallerTimePunishmentLifecycleStoreInterface` | Optional additive caller-time mirrors of the storage contracts above (DEC-016, #153 phase 2): the same operations with `$now` in seconds, or `$nowMilliseconds` as a native `int` where the operation derives a millisecond lifetime, as the only time the store stores or compares. The runtime calls them when the store implements them and the existing methods otherwise. A store without them keeps its own clock (effects: [Failure Semantics §2.5](docs/FAILURE_SEMANTICS.md)). On 32-bit PHP the millisecond value does not fit; see the decimal-millisecond mirrors in the next row. |
| `Maatify\RateLimiter\Repository\CallerTimeDecimalMillisecondsCorrelationRotationStoreInterface`, `CallerTimeDecimalMillisecondsBoundedCorrelationRotationStoreInterface`, `CallerTimeDecimalMillisecondsBoundedCorrelationSnapshotRotationStoreInterface`, `CallerTimeDecimalMillisecondsPunishmentLifecycleStoreInterface` | Optional additive decimal-millisecond mirrors of the caller-time interfaces with the same names minus `DecimalMilliseconds`; six `…AtMilliseconds` methods (DEC-039, #215) take `string $nowMilliseconds` where a native `int` cannot hold a current epoch value (`PHP_INT_SIZE` 4). Input domain: `0` or digits without a leading zero, at most `9007199254740991`; a negative, non-canonical or larger value is rejected with `RateLimiterException` before any backend command. A store with only the native-integer interface is called as before when the value fits and rejected before the call when it does not; a store with neither keeps its own clock. Migration steps: [Usage Guide](docs/guides/USAGE_GUIDE.md). |
| `Maatify\RateLimiter\Repository\RequestAtomicStoreInterface` | Additive capability that makes all evaluation writes of a request a single atomic save (`transactRequest()`, DEC-051), except the independent admission operation below where used. The interface owns the guarantees: every evaluation write held back (except where noted), read-your-held-writes, all-or-none save of held writes only over a complete provable unchanged read set, a repeatable `$evaluate` that is run again after a verified conflict in trusted held state, a bounded recalculation that ends in `RateLimitConcurrencyException` with none of the held writes saved, no held save after a thrown error, an error over current state thrown unchanged without a retry, a `BackendFailureException` that is not retried (raised while awaiting the save's reply it can follow a complete held save: unknown outcome, never partial), and a nested call that joins the open request only from the owner's execution context while no Host crossing is open (any other call is refused with `OverlappingRequestException`, DEC-041). Where used, independent admission permit claim and outcome settlement (`AtomicAdmissionPermitStoreInterface::claimAdmissionPermitWithOutcome()`, DEC-036 / DEC-051 item 9) executes directly as its own atomic operation, may commit during evaluation, is not rolled back on rejection, conflict, or exhaustion, and is not repeated on re-evaluation (see [Failure Semantics §4.5](docs/FAILURE_SEMANTICS.md#45-admission-reservation-policies-dec-015-dec-024-dec-033)). The attempt and time limits (32 evaluations, pause up to 16 ms, `requestRetryBudgetMilliseconds` default 500 ms) belong to `RedisFullCapabilityStore`. A store that does not implement it keeps sequential writes. |
| `Maatify\RateLimiter\Repository\Redis\RedisCommandExecutorInterface` | Raw Redis command boundary supplied by the Host/client bridge for the optional official Redis store. |
| `Maatify\RateLimiter\Contract\FailureSignalEmitterInterface` | Host-owned, non-reentrant sink for failure/circuit transition signals (no delivery/persistence/rollback guarantee; distinct from result metadata; see `docs/FAILURE_SEMANTICS.md` §5.2–§5.3). |
| `Maatify\RateLimiter\Contract\ExecutionContextProviderInterface` | Optional Host contract (DEC-041) supplying the opaque identity of the running execution context (`currentContext(): int\|string\|object\|null`) for non-Fiber schedulers (PHP Fibers are recognized without it). One provider instance is shared across all graphs and directly used stores of that scheduler; implementations must be synchronous, cheap, non-reentrant, never suspend/yield/throw, and return a stable key unique among live contexts (`null` for the main stack). |
| `Maatify\RateLimiter\Service\DeviceIdentityResolverInterface` | Device identity resolution boundary. |
| `Maatify\RateLimiter\Service\RateLimitOperationalReaderInterface` | Read-only operational state query boundary (Advanced Path); uses DEC-032 `peekBlock`/`peekBudget` for non-mutating reads over `OperationalReadOnlyStoreInterface` (required by `buildOperationalReader()`) and retains legacy `checkBlock`/`getBudget` fallback on direct construction with a legacy store; samples the Host clock independently during the read (`observedAt` and per-family reads) rather than guaranteeing one atomic cross-key snapshot. |
| `Maatify\RateLimiter\Service\SimpleRateLimitOperationalReaderInterface` | Read-only inspection of persisted simple fixed-window state (DEC-012, DEC-032); uses `peekBudget`/`peekBudgetAt` for non-mutating reads over `OperationalReadOnlyStoreInterface` (required by `buildOperationalReader()`) and retains legacy `getBudget`/`getBudgetAt` fallback on direct construction with a legacy store; samples the Host clock independently (`observedAt` and budget reads) rather than as an atomic snapshot; not a second enforcement operation. |
| `Maatify\RateLimiter\Service\CompositeRateLimitOperationalReaderInterface` | Single Production Default Read Path contract returned by `RateLimiterBuilder::buildOperationalReader()` (DEC-012); resolves registered score and simple policies by name. |
| `Maatify\RateLimiter\Service\PostPunishmentReentryClaimInterface` | Public at-most-once post-punishment claim marker boundary under DEC-007; returns `true` at most once for one retained valid lifecycle identity (Host-owned downstream effects are not guaranteed exactly-once), `false` on ordinary miss/replay (not confirmation of Host-side completion), and exceptions on explicit failure (with unknown commit outcome if raised after marker write may have committed). |
| `Maatify\RateLimiter\Service\RateLimiterRuntimeInterface` | Composite production runtime extending the normal limiter entrypoint with the public lifecycle claim operation. |
| `Maatify\RateLimiter\Service\SimpleRateLimiterInterface` | Consumer entrypoint for generic/simple fixed-window throttling (DEC-013): one atomic `consume(policyName, subject, cost = 1)` operation; cost must be positive and is not part of state identity. Normal completed consumes persist full cost (`retryAfter >= 1` on quota denial using caller time, `0` when allowed); a `BackendFailureException` raised by a store call during preflight read or counter increment/seed returns a typed `FAIL_CLOSED` result with `remaining = 0` and `null` `retryAfter`/`resetAt`; package-owned contract failures raise `RateLimiterException`, while store-level refusals (malformed persisted state during preflight or mutation, or a counter increment exceeding `PHP_INT_MAX` refused by the selected increment/seed operation before mutating its target counter state) propagate unchanged per the store/executor contract (DEC-018, neither quota denial nor `FAIL_CLOSED`). |
| `Maatify\RateLimiter\Service\CompositeRateLimiterRuntimeInterface` | Single runtime contract returned by `RateLimiterBuilder::build()` (DEC-010); extends `RateLimiterRuntimeInterface` and `SimpleRateLimiterInterface` without changing either's semantics. |
| `Maatify\RateLimiter\Config\BlockPolicyInterface` | Policy name, thresholds, score deltas, failure mode, and budget configuration. |
| `Maatify\RateLimiter\Config\SimpleThrottlePolicyInterface` | Simple fixed-window policy contract: stable name, positive limit, positive interval in seconds; independent of `BlockPolicyInterface`. |
| `Maatify\RateLimiter\Config\PolicyCapabilityProviderInterface` | Additive typed opt-in for the finite package-owned reusable capabilities. |
| `Maatify\RateLimiter\Enum\PolicyCapabilityEnum` | `CREDENTIAL_SPRAY`, `DISTRIBUTED_ACCOUNT`, `TRUSTED_AUTHENTICATION`, `API_OVERUSE`, and opt-in authentication-related `ADMISSION_RESERVATION` (DEC-024; requires `AdmissionReservationPolicyInterface`, cannot be combined with `API_OVERUSE`, not declared by the three default presets; see Admission Reservation below). |
| `Maatify\RateLimiter\Config\FailureFallbackConfigurationProviderInterface` | DEC-011 typed declaration of the effective bounded backend-failure fallback configuration; shared by official presets and direct custom policies. |
| `Maatify\RateLimiter\Enum\FailureFallbackDimensionEnum` | `ACCOUNT`, `IP_PREFIX`, and `IP_PREFIX_NORMALIZED_USER_AGENT`; the finite fallback rule scopes. |
| `Maatify\RateLimiter\Enum\FailureFallbackProfileEnum` | Internal package-owned factory (`AUTHENTICATION_PRIMARY`, `AUTHENTICATION_STEP_UP`, `API_OVERUSE`) resolved by the official policies into the generic configuration below; not part of the provider contract itself. |
| `Maatify\RateLimiter\Config\PostPunishmentReentryPolicyInterface` | Explicit opt-in marker for generation-bound K4 lifecycle behavior; builder validation requires the lifecycle storage capability. |
| `Maatify\RateLimiter\Exception\RateLimiterExceptionInterface` | Package exception marker contract. |

### Public Configuration and Composition

| Type | Responsibility |
| --- | --- |
| `Maatify\RateLimiter\Config\RateLimiterConfig` | Immutable active/previous outer, fingerprint, and optional binding secrets, non-empty environment scope, and optional Admission trust pair (`admissionTrustDomain`, `admissionStateSecret` ≥ 32 bytes, `DEC-048`) required only for opted Admission policies. |
| `Maatify\RateLimiter\Builder\RateLimiterBuilder` | Package-wide default composition surface for the engine graph, the three default policy presets, and the opt-in simple fixed-window throttle registry. `buildOperationalReader()` (DEC-012) additively returns the coordinated Production Default Read Path built from this same registered state. |
| `Maatify\RateLimiter\Config\KnownDeviceAccountAllowancePolicyInterface` | Opt-in for a fingerprint-independent account allowance for known-device failures (`getKnownDeviceAccountAllowance(): ?int`, `null` disables it); extends `BlockPolicyInterface`, applies to authentication policies only and cannot be combined with `API_OVERUSE`; when active the runtime rejects a non-positive allowance, a non-positive K5 failure delta and missing or non-monotonic K5 thresholds. |
| `Maatify\RateLimiter\Config\FixedWindowThrottlePolicy` | Package-owned immutable `SimpleThrottlePolicyInterface` convenience implementation; name, limit, and interval remain explicit caller inputs. |

### Admission Reservation (DEC-022, DEC-023, DEC-024, DEC-026, DEC-033, DEC-034, DEC-035)

Active since 2026-10-20 for the policies that opt in. `RateLimiterBuilder::build()` constructs the admission runtime with the package constants (`AdmissionBudgetsDTO::packageDefaults()`, DEC-035) when a registered policy declares `PolicyCapabilityEnum::ADMISSION_RESERVATION`, and only then (with `RateLimiterBuilder::withProvenPendingPermitLimit()` as the single optional Host-configured admission bound, `DEC-049`); a composition without such a policy is unchanged and has no admission runtime. No default preset declares the capability. The figures recorded in DEC-034 (for example the co-located office replay, legitimate refusals 26/61 and capped attacker reach 40 under sliding windows, against 21/61 and 72 under the fixed windows of DEC-025) are measured trade-offs of registered replays that the Owner accepted (#220). They are not production guarantees: the bounds a deployment gets are the package constants (plus the optional Host-configured proven pending-permit limit when set, `DEC-049`), and its own traffic can measure differently. All shapes are additive: no existing signature, default or result changes for a policy that does not opt in.

| Type | Responsibility |
| --- | --- |
| `Maatify\RateLimiter\Config\LoginProtectionAdmissionPolicy` | The official opt-in variant: `LoginProtectionPolicy` under the same name `login_protection`, plus the capability, the `pre+out` mode and the budget group `login`. Selected explicitly with `withPolicy()`. |
| `Maatify\RateLimiter\Service\AdmissionFenceControlInterface` | `openAdmissionFence(string $budgetGroup): int`, the operator's opening of the fleet fence; always implemented by `RateLimiterEngine` and `CompositeRateLimiterRuntime` (`instanceof` checks interface shape only, not that an admission runtime is configured or that `$budgetGroup` is opted in; throws `RateLimiterException` when no admission runtime is configured; backend and store/executor failures propagate per the store/executor contract); no close operation (`docs/guides/USAGE_GUIDE.md`, "Operating the admission fence"). |
| `Maatify\RateLimiter\Service\AdmissionSharedConfigControlInterface` | `rebindAdmissionSharedConfig(string $budgetGroup): void`, the operator's explicit change of the durable shared admission configuration of a budget group (`DEC-049`, superseding `DEC-038`); a separate interface always implemented by `RateLimiterEngine` and `CompositeRateLimiterRuntime` (`instanceof` checks interface shape only); throws `RateLimiterException` when no admission runtime is configured, and `AdmissionConfigurationException` (a `RateLimiterException` subclass) when the store does not implement `SharedAdmissionConfigStoreInterface`; backend and store/executor failures propagate per the store/executor contract. |
| `Maatify\RateLimiter\Repository\SharedAdmissionConfigStoreInterface`, `Maatify\RateLimiter\DTO\AdmissionSharedConfigDTO`, `Maatify\RateLimiter\Exception\AdmissionConfigurationException` | Durable shared admission configuration of a budget group (`DEC-049`, superseding `DEC-038`): the store registers it with the first accepted reservation that carries it and checks it with every later one; `rebindAdmissionConfig()` replaces it and is the only way to change it. The DTO holds one durable opaque `key` (keyed by `admissionStateSecret`, no `previousKey`) and `value` (`off` or a pending-permit limit from 1 up to the DTO's maximum). A worker whose value differs gets `AdmissionConfigurationException` before anything is reserved. |
| `Maatify\RateLimiter\Enum\PolicyCapabilityEnum::ADMISSION_RESERVATION` | Authentication-related typed opt-in; cannot be combined with `API_OVERUSE`. |
| `Maatify\RateLimiter\Config\AdmissionReservationPolicyInterface` | Separate declaration (`getAdmissionHostMode()`, `getAdmissionBudgetGroup()`); `BlockPolicyInterface` is unchanged. |
| `Maatify\RateLimiter\Enum\AdmissionHostModeEnum` | `PRE_AND_OUT`, the only eligible Host mode. |
| `Maatify\RateLimiter\Repository\AdmissionReservationStoreInterface`, `AdmissionPermitStoreInterface`, `AdmissionCapableFullStoreInterface` | Store capabilities for the atomic reservation, the permit and the combined full store. `RedisFullCapabilityStore` implements them (`reserveAdmission`, `applyAdmissionOutcome`, `readAdmissionFence`/`bumpAdmissionFence`, single-key `readBindingEpoch`/`bumpBindingEpoch`, `claimAdmissionPermit`, `claimAdmissionPermitWithOutcome`); see below. |
| `Maatify\RateLimiter\Repository\AtomicAdmissionPermitStoreInterface` | Additive outcome capability extending `AdmissionPermitStoreInterface`. For any registered policy opting into admission, `RateLimiterBuilder::build()` requires it on the rate-limit store. `claimAdmissionPermitWithOutcome()` takes one `AdmissionOutcomeDTO` and claims the permit and applies its admission outcome in one operation. The admission runtime uses this method for outcome commands. The score pipeline is separate. |
| `Maatify\RateLimiter\Repository\Redis\RedisFullCapabilityStore` (admission operations) | One Lua script per operation on Redis 7.0+ under `:adm:a1:*` with checked `u32be` two-field physical wrappers (`DEC-048` D3) and no `TIME` call (`DEC-016`): `RESERVE`, `OUTCOME`, and `CLAIM_WITH_OUTCOME` take the caller's `now` and relative TTLs, `CLAIM` takes the caller's `now` and judges stored `deadline`/`grace` without relative TTLs, and `CONFIG_REBIND` / `MONOTONIC_COUNTER` do not depend on caller `now`. **Direct reservation (`reserveAdmission()`, `RESERVE`)**, **direct outcome (`applyAdmissionOutcome()`, `OUTCOME`, not idempotent)**, and **atomic permit settlement (`claimAdmissionPermitWithOutcome()`, `CLAIM_WITH_OUTCOME`)** each validate the keys, types, expiry invariants, and relevant fields/scores touched by that operation before writing (`CLAIM` validates the permit record; `OUTCOME` and `CLAIM_WITH_OUTCOME` validate relevant touched scopes/scores rather than unrelated state), derive their exact write plan, and check every planned write with `redis.acl_check_cmd` before the first write (`NOPERM admission reservation: …`, `NOPERM admission outcome: …`, `NOPERM admission outcome settlement: …`, command and plan position only); **request-overlay commits (`transactRequest()`)** are separate (`DEC-051` / `DEC-042`, `NOPERM request commit: …`). ACL preflight guarantees zero writes on an ACL refusal, not rollback on other runtime Redis errors (OOM, read-only replica). A refusal writes nothing and never prunes, a previous generation is never written by `RESERVE` (while `OUTCOME` / `CLAIM_WITH_OUTCOME` settlement may release a distinct previous-derived `ppend` pending counter scope when explicitly named per `DEC-049`), and the first refusing scope (request order) is named. Under DEC-033, windowed counters and failure sets are stored as sliding sorted sets scored by member expiration timestamp (`now + ttl`), eliminating fixed-window tumbling reset exploits. On the low-level `applyAdmissionOutcome` / `claimAdmissionPermitWithOutcome` primitive, a failure adds the member to a `SET_SIZE` failure set (and removes any pending entry from `p` when `settlesOnExpiry` is enabled); on success, a `SET_SIZE` scope removes the member from `s` unless `settlesOnExpiry` and `successKeepsSettled` are both `true`, cancels a not-yet-due pending member (`score > now`) from `p` whenever `settlesOnExpiry` is `true` (independently of `successKeepsSettled`), and refunds a supplied bucket or counter (`ZREM` when a counter has a member or the outcome carries a `permitId`, otherwise no counter `ZREM`). `AdmissionRuntime` selects scopes per lane (using default `settlesOnExpiry = false`: sending `ufail` on `U` success, never sending `pfail` D8 on `P` success, and—only when `withProvenPendingPermitLimit()` is configured per `DEC-049`—emitting `ppend` release scopes on either `P` outcome for the current key plus a distinct previous-derived key when applicable). `applyAdmissionOutcome` is not idempotent. `readAdmissionFence` / `bumpAdmissionFence` hold one outer-keyed integer per budget group (`:adm:a1:fence:`, current else previous else 0; bump checks overflow before writing `max + 1` with no TTL). `readBindingEpoch` / `bumpBindingEpoch` hold one durable state-secret-keyed integer per account (`:adm:a1:epoch:`, single key, no TTL, overflow checked before write). `claimAdmissionPermit` is one compare-and-set answering `accepted`, `duplicate`, `conflict`, `rejected`, `late` or `unknown` (precedence: `unknown` → `rejected` → `duplicate`/`conflict` → `late` → `accepted`). The runtime uses `claimAdmissionPermitWithOutcome`, backed by `CLAIM_WITH_OUTCOME`, for the combined claim and outcome; a claim result other than `accepted` writes nothing. Malformed stored state is a Lua error reply `malformed admission state: …`, returned before any write; the reference test executor raises it as `RateLimiterException`, a Host executor whose client throws on an error reply (phpredis: `RedisException`) propagates that exception unchanged (`RedisCommandExecutorInterface`); an outage is the executor's `BackendFailureException`; no fallback. Single, non-clustered Redis. |
| `Maatify\RateLimiter\DTO\AdmissionScopeDTO`, `AdmissionPermitDTO`, `AdmissionReservationRequestDTO`, `AdmissionReservationResultDTO`, `AdmissionOutcomeDTO` and `Maatify\RateLimiter\Enum\AdmissionScopeKindEnum`, `AdmissionOutcomeKindEnum`, `AdmissionPermitClaimEnum` | Store-boundary shapes. |
| `Maatify\RateLimiter\Service\AdmissionCredentialCodec`, `Maatify\RateLimiter\DTO\AdmissionCredentialDTO`, `AdmissionCredentialVerificationDTO`, `Maatify\RateLimiter\Enum\AdmissionCredentialVerdictEnum` | v2 credential format authority and internal permit-envelope helpers (`DEC-048` D5–D6): unified `AdmissionCredentialCodec::fromConfig(RateLimiterConfig)` (or explicit trust constructor). For **Host credentials**, `encode()` and `verify()` (`v = 2` only, explicit `account` + `subject`, cohort-scoped MAC/kid, `WRONG_ACCOUNT` verdict): `encode()` requires JSON-encodable (UTF-8) claim strings (throwing `\JsonException` on serialization failure) and enforces the `4096`-character maximum encoded token length (`MAX_LENGTH = 4096`) by throwing `RateLimiterException` with a fixed message that exposes no claims or secrets, matching `verify()` (`> 4096` -> `MALFORMED`). A failed *credential* check is a verdict, never an exception; an invalid trusted caller input is not a credential verdict: a negative `$now` passed to `verify()` throws `RateLimiterException` before any credential verdict (`DEC-017`; zero stays valid). `EXPIRED` (`now >= exp`) is reached only after the preceding malformed, signature, account, subject, budget-group and instance checks pass; those keep their own verdicts even when `now >= exp`. For **permit tokens**, `signPermitToken()` and `verifyPermitToken()` are **package-runtime-owned permit-envelope MAC helpers**, not a Host permit issuance or acceptance contract (Hosts treat permits as opaque tokens returned by `checkOnly()` and echoed back on outcome commands): `signPermitToken()` frames and authenticates raw bytes within the 512-character ceiling, and `verifyPermitToken()` checks non-empty canonical base64url components, the bounded 512-character envelope, and the framed v2 permit MAC only (never JSON schema or payload version; a MAC-valid payload of another version is returned by the helper and rejected by the runtime); the internal runtime owns permit v2 payload validation (`id` 32 lowercase hex, `j` null for U and 32 lowercase hex for P) and reports a malformed one as `permit_unknown` before any claim, refund or scoring, while a well-formed permit of another context stays `permit_rejected`. The Host decides when to issue credentials. |
| Settlement of expired permits (low-level `SET_SIZE` `settlesOnExpiry` opt-in in `RedisFullCapabilityStore`) | Optional low-level `SET_SIZE` capability (`AdmissionScopeDTO` trailing `$successKeepsSettled` and `$settlesOnExpiry`, both default `false`, distinct from the `DEC-049` `ppend` counter): **`AdmissionRuntime` uses default tombstone semantics and builds no settling scope**, so default runtime traffic never writes or reads key family `p`. When a caller explicitly enables `settlesOnExpiry = true` on a `SET_SIZE` scope, an admitted permit-bearing reservation inserts into `p` **only when the member has no live settled entry in the `s` set** (`score > now`; an expired persisted member is not live membership), prunes expired `p` entries, writes the pending member with earliest-deadline retention (`ZADD LT`) scored by permit `deadline`, and preserves an existing sufficient TTL (with a surviving non-expired entry) or sets/extends physical key lifetime `max(1, deadline - now + ttl)` (up to `deadline + W`). A pending member counts toward the set only when due inside the sliding window `(now - W, now]` and not already present in the active `s` set (deduplicated union, `DEC-033`); an explicit failure settles the member into `s` and removes it from `p`; on success, a not-yet-due pending member (`score > now`) is cancelled from `p` independently of `successKeepsSettled` (a due member stays in `p`), while `successKeepsSettled` controls only whether the settled member in `s` is kept (`true`) or removed (`false`). No store interface changed. |
| `Maatify\RateLimiter\Service\AdmissionBindingControlInterface` | Host-proven revocation of an account's credentials; always implemented by `RateLimiterEngine` and `CompositeRateLimiterRuntime` (`instanceof` checks interface shape only; throws `RateLimiterException` when no admission runtime is configured; backend and store/executor failures propagate per the store/executor contract). |
| `Maatify\RateLimiter\Service\AdmissionRuntime` | `@internal`; lane resolution, reservation, permit, outcome hooks, fleet fence (read under the current key, else the previous one) and the binding epoch. Constructed by the builder with the store, the codec of the configured binding keys, `AdmissionBudgetsDTO::packageDefaults()` (with optional `provenPendingPermitCap` from `withProvenPendingPermitLimit()`, `DEC-049`), the clock and the key secrets. |
| `Maatify\RateLimiter\Service\AdmissionBindingEpochInterface` | `bindingEpoch(string $accountId): int`, the durable epoch a Host embeds in a credential; always implemented by `RateLimiterEngine` and `CompositeRateLimiterRuntime` (`instanceof` checks interface shape only; throws `RateLimiterException` when no admission runtime is configured; backend and store/executor failures propagate per the store/executor contract). |
| `Maatify\RateLimiter\DTO\AdmissionBudgetsDTO`, `AdmissionLaneDTO`, `Maatify\RateLimiter\Service\SourcePrefix` | `@internal` shapes of the runtime (budgets and permit timing, with `packageDefaults()` the only holder of the package constants of DEC-035; lane with claims; the source derivation shared by the pipeline, reader, local fallback limiter, and admission runtime, unwrapping IPv4-mapped IPv6 `::ffff:0:0/96` to the embedded IPv4). |

The evaluation pipeline (`EvaluationPipeline::process()`, `claimPostPunishmentReentry()`) and the concrete `RateLimitOperationalReader::read()` take an optional last `?Enum\AdmissionLaneEnum $lane` (internal; `null` is today's behaviour and ignores an instance id; the pipeline refuses a lane for a policy without the admission capability, whereas the concrete reader's internal parameter does not itself enforce that pipeline guard). With the proven (`P`) lane the pipeline derives the `k4p` / `k5p` key families and the `_p` auxiliary purposes, whereas the unproven (`U`) lane uses the unsuffixed families; any non-null lane drops the collective correlation rules and takes the K5 material from `deviceIdHash` when present (falling back to `fingerprintHash`). The engine passes a lane for a policy that opts in while its fence is open, and also passes the permit's recorded lane for explicit valid permit settlement under `DEC-050` D7 even when the fence is closed (see `docs/KEY_STRATEGY.md` §3.4, §3.5, §4.6 and `docs/DEVICE_FINGERPRINT.md` §5.1.1).

Additive optional trailing inputs on existing types: `RateLimitContextDTO` (`clientInstanceId`, `admissionCredential`), `DeviceIdentityDTO` (`deviceIdHash`, `previousDeviceIdHash`), `RateLimiterConfig` (`bindingKeySecret`, `previousBindingKeySecret`, `admissionTrustDomain`, `admissionStateSecret`), `RateLimitCommand` (`permit`, outcome commands only) and `RateLimitMetadataDTO` (`permit`). The optional DTO members are serialized only when present, and a policy that did not opt in ignores them.

### Public Command

| Type | Contract |
| --- | --- |
| `Maatify\RateLimiter\Command\RateLimitCommand` | Immutable execution intent requiring a non-blank policy name and a positive integer cost, with `checkOnly()`, `recordFailure()`, and `recordSuccess()` factories; `checkOnly()` does not record scoring success/failure but may update bounded pre-check correlation state. Invalid policy name or cost throws `RateLimiterException` at construction. |

### Public DTOs

| Group | Types |
| --- | --- |
| Context and result | `Maatify\RateLimiter\DTO\RateLimitContextDTO`, `Maatify\RateLimiter\DTO\RateLimitResultDTO`, `Maatify\RateLimiter\DTO\RateLimitMetadataDTO`, `Maatify\RateLimiter\DTO\RateLimitContextMetadataDTO`, `Maatify\RateLimiter\DTO\SimpleRateLimitResultDTO` |
| Identity and policy | `Maatify\RateLimiter\DTO\DeviceIdentityDTO`, `Maatify\RateLimiter\DTO\PolicyThresholdsDTO`, `Maatify\RateLimiter\DTO\ScoreThresholdsDTO`, `Maatify\RateLimiter\DTO\ScoreDeltasDTO`, `Maatify\RateLimiter\DTO\BudgetConfigDTO`, `Maatify\RateLimiter\DTO\FailureFallbackRuleDTO`, `Maatify\RateLimiter\DTO\FailureFallbackConfigurationDTO` |
| Runtime state | `Maatify\RateLimiter\DTO\BudgetStatusDTO`, `Maatify\RateLimiter\DTO\EphemeralStateDTO`, `Maatify\RateLimiter\DTO\FailureSignalDTO`, `Maatify\RateLimiter\DTO\FailureStateDTO` |
| Bounded correlation | `Maatify\RateLimiter\DTO\BoundedDistinctResultDTO`, `Maatify\RateLimiter\DTO\BoundedDistinctSnapshotDTO`, `Maatify\RateLimiter\DTO\BoundedCorrelationObservationDTO` |
| Store boundary state | `Maatify\RateLimiter\DTO\RateLimitStateDTO`, `Maatify\RateLimiter\DTO\BlockStateDTO`, `Maatify\RateLimiter\DTO\BudgetStateDTO`, `Maatify\RateLimiter\DTO\CircuitBreakerStateDTO`, `Maatify\RateLimiter\DTO\GenerationBoundScoreStateDTO`, `Maatify\RateLimiter\DTO\GenerationBoundScoreMutationDTO` |
| Hard-block cycle state | `Maatify\RateLimiter\DTO\HardBlockCycleResultDTO`, `Maatify\RateLimiter\DTO\DecayPauseStateDTO` |
| Punishment lifecycle state | `Maatify\RateLimiter\DTO\PostPunishmentReentryStateDTO`, `Maatify\RateLimiter\DTO\PostPunishmentReentryMetadataDTO`, `Maatify\RateLimiter\DTO\PunishmentLifecycleTransitionDTO` |
| Operational read | `Maatify\RateLimiter\DTO\RateLimitOperationalKeyStateDTO`, `Maatify\RateLimiter\DTO\RateLimitOperationalScopesDTO`, `Maatify\RateLimiter\DTO\RateLimitOperationalBudgetDTO`, `Maatify\RateLimiter\DTO\RateLimitOperationalSnapshotDTO`, `Maatify\RateLimiter\DTO\SimpleRateLimitOperationalSnapshotDTO` |

`Maatify\RateLimiter\DTO\PipelineScoreDTO` is an internal composition DTO and is not part of the consumer Public Runtime API.

### Public Concrete Entrypoints, Services, and Policies

| Group | Types | Consumer role |
| --- | --- | --- |
| Default composition | `Maatify\RateLimiter\Builder\RateLimiterBuilder` | Builds the coherent default graph and returns `CompositeRateLimiterRuntimeInterface` (assignable to `RateLimiterRuntimeInterface`) while requiring the host storage and failure-signal boundaries explicitly. |
| Primary entrypoint | `Maatify\RateLimiter\Service\RateLimiterEngine` | Production implementation of `RateLimiterRuntimeInterface`; composes identity resolution, evaluation, circuit-breaker, failure, policy behavior, and the public lifecycle claim. |
| Composite runtime | `Maatify\RateLimiter\Service\CompositeRateLimiterRuntime` | Delegating composition (DEC-010) between the existing score `RateLimiterEngine` and the new `FixedWindowSimpleRateLimiter`; the single object `build()` returns. |
| Simple throttle entrypoint | `Maatify\RateLimiter\Service\FixedWindowSimpleRateLimiter` | Production implementation of `SimpleRateLimiterInterface` (DEC-013); reuses the atomic budget-epoch storage primitives and is FAIL_CLOSED only. See `docs/SIMPLE_THROTTLING.md`. |
| Composition services | `Maatify\RateLimiter\Service\EvaluationPipeline`, `Maatify\RateLimiter\Service\CircuitBreaker`, `Maatify\RateLimiter\Service\FailureModeResolver`, `Maatify\RateLimiter\Service\LocalFallbackLimiter` | Public runtime services used to assemble or extend the engine without coupling it to a storage implementation. `EvaluationPipeline::isBackendHealthy()` is the read-only recovery-probe boundary. `LocalFallbackLimiter` keeps process-local state namespaced by policy name only: runtimes in one process with the same policy name share one fallback namespace even when their `environmentScope` differs (DEC-011; study #272; Owner decision on #262, option A), while distinct policy names never share counters even when their numeric values are identical. The scope enters storage-key derivation, not the fallback namespace. Under the measured identical configuration and clock the allowance is shared per dimension, subject and window; after the 4096 cap new subjects of the same population (policy name, dimension, window bucket) share the overflow bucket (DEC-015). Separate processes do not share it. `LocalFallbackLimiter::check()` expects a supported policy whose effective fallback configuration (when provided) satisfies the DEC-011 bounded rules (semantic validation is owned by `RateLimiterEngine` at policy registration, not by the typed DTO constructors or `LocalFallbackLimiter`, and direct invocation does not require prior registration); it delegates to the `@internal` `evaluate()`, runs expired-entry GC, and in `DEGRADED_MODE`/`FAIL_OPEN` increments every applicable rule once per call (including denied calls), returning `true` only when at least one rule applies and all applied rules remain within limit, and `false` when any applied rule exceeds limit or conservatively when configuration is absent/`null`, empty, or has no rule applicable to the request context (inputs follow the public identity contract: `$ip` maps to the canonical source-prefix scope, `$ua` maps to the canonical browser-major or empty/unrecognized fallback token so `IP_PREFIX_NORMALIZED_USER_AGENT` rules still apply when `''`, and `$accountId` follows `RateLimitContextDTO` presence where `null` and `''` denote absence while every non-empty string including `'0'`, without whitespace trimming, is present and applies `ACCOUNT` rules). It is not a read-only pre-check, must not be used in a check-then-consume pattern, and is not a standalone final policy decision (for modes other than `DEGRADED_MODE`/`FAIL_OPEN`, including `FAIL_CLOSED`, it applies no quota and returns `true`; `RateLimiterEngine` handles `FAIL_CLOSED` without calling `LocalFallbackLimiter`). Circuit state is not part of the fallback namespace: a tripped emergency state is local to its `CircuitBreaker` instance, and persistent state follows the circuit store the Host supplies (the study used one store per runtime). See the fallback paragraphs that open `docs/FAILURE_SEMANTICS.md`. |
| Identity services | `Maatify\RateLimiter\Service\DeviceIdentityResolver`, `Maatify\RateLimiter\Service\FingerprintHasher`, `Maatify\RateLimiter\Service\EphemeralBucket` | Default identity hashing, normalization, bounded device-cap admission, and ephemeral routing without synthetic persistent keys. |
| Operational read | `Maatify\RateLimiter\Service\RateLimitOperationalReader` | Resolves a point-in-time operational snapshot from a typed context and policy without invoking enforcement primitives (Advanced Path); uses DEC-032 `peekBlock`/`peekBudget` (and caller-time mirrors) for non-mutating reads when the store implements `OperationalReadOnlyStoreInterface` (required by `RateLimiterBuilder::buildOperationalReader()`), and falls back to `checkBlock`/`getBudget` (`checkBlockAt`/`getBudgetAt` where applicable, which may clean up expired keys) on direct construction with a legacy store. Takes independent Host-clock samples for `observedAt` and per-family reads rather than an atomic cross-key snapshot. |
| Operational read | `Maatify\RateLimiter\Service\SimpleRateLimitOperationalReader` | Resolves a point-in-time operational snapshot of persisted simple fixed-window state by deriving the exact same DEC-013 state identity `FixedWindowSimpleRateLimiter` writes, using `OperationalReadOnlyStoreInterface::peekBudget()` / `CallerTimeOperationalReadOnlyStoreInterface::peekBudgetAt()` (DEC-032, required on the Builder path) plus `RateLimitStoreInterface::isHealthy()`, or falling back to `getBudget()` / `getBudgetAt()` on direct construction with a legacy store; it never invokes `incrementBudget()`, `incrementBudgetWithSeed()`, `block()`, `set()`, or another enforcement mutation primitive, and takes independent Host-clock samples (`observedAt` and budget reads) rather than an atomic snapshot. |
| Operational read | `Maatify\RateLimiter\Service\CompositeRateLimitOperationalReader` | Thin delegating/composition owner (DEC-012), analogous to `CompositeRateLimiterRuntime`, returned by `RateLimiterBuilder::buildOperationalReader()`; resolves registered score and simple policies by name and delegates to `RateLimitOperationalReaderInterface`/`SimpleRateLimitOperationalReaderInterface`. |
| Decision services | `Maatify\RateLimiter\Service\AntiEquilibriumGate`, `Maatify\RateLimiter\Service\BoundedCorrelationResultValidator`, `Maatify\RateLimiter\Service\BudgetTracker`, `Maatify\RateLimiter\Service\DecayCalculator`, `Maatify\RateLimiter\Service\PenaltyLadder` | Publicly typed services for bounded result validation, penalty, budget, decay, and escalation orchestration. |
| Official Redis storage | `Maatify\RateLimiter\Repository\Redis\CallableRedisCommandExecutor`, `Maatify\RateLimiter\Repository\Redis\RedisFullCapabilityStore` | Optional package-owned store for one logical non-clustered Redis server. It has no `ext-redis` or Predis runtime dependency; the Host owns the client/connection lifecycle and supplies the raw-command executor. Other `FullCapabilityStoreInterface` implementations remain supported. |
| Configuration presets | `Maatify\RateLimiter\Config\LoginProtectionPolicy`, `Maatify\RateLimiter\Config\OtpProtectionPolicy`, `Maatify\RateLimiter\Config\ApiHeavyProtectionPolicy` | Production policy definitions selected by the command policy name. |
| Exception | `Maatify\RateLimiter\Exception\RateLimiterException`, `Maatify\RateLimiter\Exception\RateLimitConcurrencyException`, `Maatify\RateLimiter\Exception\BackendFailureException`, `Maatify\RateLimiter\Exception\OverlappingRequestException` | Package-defined invalid-input/configuration failure, bounded optimistic-concurrency exhaustion, explicit operational backend failure, and the explicit refusal of an independent call that overlaps another call in flight on the same graph or on a shared owned resource (such as a store, circuit breaker, or package-owned clock resource) (`OverlappingRequestException extends RateLimiterException`; never a decision, never retried by the library, DEC-041). `BackendFailureException` uses the installed `maatify/exceptions` system hierarchy and the package marker; stale mutation snapshots remain non-exceptional unapplied results, and only the typed backend failure enters circuit accounting/fallback. |

The recommended consumer construction is `Maatify\RateLimiter\Builder\RateLimiterBuilder`, which returns `CompositeRateLimiterRuntimeInterface` after composing the package-owned graph; the result remains assignable to `RateLimiterRuntimeInterface` for every existing consumer. Consumers receive post-punishment metadata from an unblocked `limit(..., checkOnly(...))` result and pass its opaque ID to `claimPostPunishmentReentry()` for at-most-once marker acceptance before executing any Host-owned application handoff. The low-level service constructors remain available as the Advanced Path for consumers that intentionally need manual control. Their current signatures are stable only as reflected in the source and the contracts above.

## Default Composition Surface

The production default is a typed `RateLimiterConfig` composed with the
official `RedisFullCapabilityStore` or another Host adapter implementing
`FullCapabilityStoreInterface`, then passed through
`RateLimiterBuilder::fromFullCapabilityStore()` with the optional typed policy
extensions before `build()`. The Host owns the Redis client/connection
lifecycle and supplies the command executor. Secrets are caller-provided; the
package does not read environment variables, generate secrets, serialize
secrets, or merge outer and fingerprint rotation into one input.

Native Redis replies (DEC-018): the Host owns the Redis client and its
executor returns the client's native/raw result; the Host is not required to
normalize it. The official Redis adapter (`RedisFullCapabilityStore`) owns the
interpretation of the supported representations it uses. A health `PING` is
healthy only when exactly `'PONG'` or exactly `true` (phpredis
`rawCommand('PING')` returns `bool(true)`); any other value is unhealthy, and
`BackendFailureException` is unhealthy while other throwables propagate.
Circuit state is read with an internal atomic tagged Redis read
(`redis.pcall('GET')` inside one `EVAL`) because a bare native `GET` `false` is
ambiguous: Redis NIL (absent) and Redis ERROR (for example `WRONGTYPE`) stay
distinguishable, and an error is an explicit non-`BackendFailureException`
failure, never absent state. The generic storage contracts stay
backend-independent. Support is claimed only for direct phpredis
`rawCommand()` and string-reply executors.

```php
use Maatify\RateLimiter\Builder\RateLimiterBuilder;
use Maatify\RateLimiter\Config\BlockPolicyInterface;
use Maatify\RateLimiter\Config\RateLimiterConfig;
use Maatify\RateLimiter\Contract\FailureSignalEmitterInterface;
use Maatify\RateLimiter\Repository\FullCapabilityStoreInterface;

// Non-standalone integration excerpt: Host supplies required active secrets,
// store, and emitter; $customPolicy is optional (may be omitted or null for the
// default graph). FullCapabilityStoreInterface alone is not sufficient for
// build(): the concrete store must also implement E1KeyspaceStoreInterface
// (yielding a distinct, stable, idempotent e1Keyspace() view preserving required
// capabilities per DEC-046), SnapshotFencedScoreStoreInterface,
// ScoreReplaceStoreInterface, and CircuitBreakerStateCasStoreInterface
// (RedisFullCapabilityStore implements all of them; see Build-time capability
// preflight below). Any optional $customPolicy passed here must be a
// non-admission policy compatible with this config/store; ADMISSION_RESERVATION
// policies require the documented Admission config fields and Admission store
// capabilities (DEC-048/049).
/** @var FullCapabilityStoreInterface $fullCapabilityStore */
/** @var FailureSignalEmitterInterface $failureSignalEmitter */
/** @var string $activeKeySecret */
/** @var string $activeFingerprintSecret */
/** @var BlockPolicyInterface|null $customPolicy Optional non-admission policy override. */

$builder = RateLimiterBuilder::fromFullCapabilityStore(
    new RateLimiterConfig(
        keySecret: $activeKeySecret,
        fingerprintSecret: $activeFingerprintSecret,
        environmentScope: 'production',
    ),
    $fullCapabilityStore,
    $failureSignalEmitter,
);
if (isset($customPolicy)) {
    $builder = $builder->withPolicy($customPolicy); // Optional typed policy extension.
}
$limiter = $builder->build();
```

The official Redis adapter is constructed with the Host-owned
`RedisCommandExecutorInterface` (or `CallableRedisCommandExecutor`) and has no
Redis client or `ext-redis` runtime dependency.

### Advanced multi-store composition

The lower-level multi-store constructor remains available for consumers that
intentionally own separate storage boundaries:

```php
use Maatify\RateLimiter\Builder\RateLimiterBuilder;
use Maatify\RateLimiter\Config\RateLimiterConfig;
use Maatify\RateLimiter\Contract\FailureSignalEmitterInterface;
use Maatify\RateLimiter\Repository\CircuitBreakerStoreInterface;
use Maatify\RateLimiter\Repository\CorrelationStoreInterface;
use Maatify\RateLimiter\Repository\RateLimitStoreInterface;

// Non-standalone integration excerpt: Host supplies required active secrets,
// stores, and emitter; previous rotation secrets are optional (may be omitted or
// null when rotation is inactive). The base store interfaces in the constructor
// signature are not sufficient alone for build(): $rateLimitStore and
// $correlationStore must implement E1KeyspaceStoreInterface (distinct, stable,
// idempotent e1Keyspace() views preserving required capabilities per DEC-046)
// plus their Builder preflight capabilities below (including rotation and
// BudgetSeedStoreInterface whenever previous secrets are non-null), while a
// separate $circuitBreakerStore requires CircuitBreakerProbeStoreInterface and
// CircuitBreakerStateCasStoreInterface (not E1KeyspaceStoreInterface).
/** @var RateLimitStoreInterface $rateLimitStore */
/** @var CorrelationStoreInterface $correlationStore */
/** @var CircuitBreakerStoreInterface $circuitBreakerStore */
/** @var FailureSignalEmitterInterface $failureSignalEmitter */
/** @var string $activeKeySecret */
/** @var string $activeFingerprintSecret */
/** @var string|null $previousKeySecret Optional previous outer key secret for rotation. */
/** @var string|null $previousFingerprintSecret Optional previous fingerprint secret for rotation. */

$limiter = new RateLimiterBuilder(
    new RateLimiterConfig(
        keySecret: $activeKeySecret,
        fingerprintSecret: $activeFingerprintSecret,
        environmentScope: 'production',
        previousKeySecret: $previousKeySecret ?? null,
        previousFingerprintSecret: $previousFingerprintSecret ?? null,
    ),
    $rateLimitStore,
    $correlationStore,
    $circuitBreakerStore,
    $failureSignalEmitter,
)
    ->build();
```

When one concrete storage adapter implements the full capability contract (plus the required preflight and `E1KeyspaceStoreInterface` capabilities), the
same default graph can be built through the named convenience constructor:

```php
use Maatify\RateLimiter\Builder\RateLimiterBuilder;
use Maatify\RateLimiter\Config\RateLimiterConfig;
use Maatify\RateLimiter\Contract\FailureSignalEmitterInterface;
use Maatify\RateLimiter\Repository\FullCapabilityStoreInterface;

// Non-standalone integration excerpt: Host supplies config, store satisfying
// build() preflight and E1KeyspaceStoreInterface (distinct, stable, idempotent
// e1Keyspace() view preserving required capabilities per DEC-046), and emitter.
/** @var RateLimiterConfig $config */
/** @var FullCapabilityStoreInterface $fullCapabilityStore */
/** @var FailureSignalEmitterInterface $failureSignalEmitter */

$limiter = RateLimiterBuilder::fromFullCapabilityStore(
    $config,
    $fullCapabilityStore,
    $failureSignalEmitter,
)->build();
```

`FullCapabilityStoreInterface` directly extends exactly
`BudgetSeedStoreInterface`, `BoundedCorrelationSnapshotRotationStoreInterface`,
`CircuitBreakerProbeStoreInterface`, and
`PunishmentLifecycleStoreInterface`; `HardBlockCycleStoreInterface` is inherited
transitively through `PunishmentLifecycleStoreInterface`. It declares no
methods of its own. The package also ships the optional official
`Repository\\Redis\\RedisFullCapabilityStore` for one logical non-clustered Redis
server running Redis 7.0 or newer. It has no runtime Redis-client or `ext-redis` dependency: the Host owns
the client and supplies `RedisCommandExecutorInterface` or
`CallableRedisCommandExecutor`. Other full-capability backends remain supported,
and Redis Cluster is not currently claimed.
The existing multi-store constructor remains source-compatible.

`build()` supplies the UTC `SystemClock`, the default identity resolver, the package-owned evaluation graph, and the `login_protection`, `otp_protection`, and `api_heavy_protection` policies. `withClock()`, `withDeviceIdentityResolver()`, `withPolicy()`, `withSimpleThrottlePolicy()`, the optional `withProvenPendingPermitLimit()` (for opted admission policies only, `DEC-049`), and the optional `withExecutionContextProvider()` (`DEC-041`; only for a scheduler whose execution contexts are not PHP Fibers — when unspecified, `bindGraph()` inherits a non-default provider already bound to a graph resource or binds to the default Fiber domain, vacated bindings with no active ownership state are replaceable, and provider callback failures translate to `RateLimiterException`, never `BackendFailureException`; see `Maatify\RateLimiter\Contract\ExecutionContextProviderInterface`) are the targeted builder overrides. A policy with an existing name replaces that policy; a new name is appended without removing defaults. Consumers needing direct control of `EvaluationPipeline` or its internal services retain the existing low-level constructors as the Advanced Path. `RateLimiterConfig` is not the only place this non-blank invariant is enforced: the public Advanced Path key-derivation constructors — `FingerprintHasher`, `EvaluationPipeline`, `RateLimitOperationalReader`, `FixedWindowSimpleRateLimiter`, and `SimpleRateLimitOperationalReader` — reject an empty or whitespace-only active key secret, environment scope, or non-null previous key secret at construction, with the same accepted-value, rotation, and key-format semantics unchanged (`EvaluationPipeline` also requires `E1KeyspaceStoreInterface` on its rate-limit and correlation roots, `DEC-046`).

`build()` returns `CompositeRateLimiterRuntimeInterface`, which extends both `RateLimiterRuntimeInterface` and `SimpleRateLimiterInterface` (DEC-010). This return-type narrowing is source-compatible: existing consumer code that assigns the result to `RateLimiterRuntimeInterface` is unaffected. The simple fixed-window throttle registry starts empty — `withSimpleThrottlePolicy(SimpleThrottlePolicyInterface $policy)` opts in explicitly, with the same same-name-replace/new-name-append semantics as `withPolicy()` — so a Host that registers no simple policy gets an unchanged score-based runtime. The simple path is `withSimpleThrottlePolicy(...) → build() → CompositeRateLimiterRuntimeInterface → SimpleRateLimiterInterface::consume(policyName, subject, cost = 1) → SimpleRateLimitResultDTO`; it is additive and does not replace `RateLimiterInterface::limit()`. DEC-013 governs positive weighted consumption, DEC-014 requires an exactly PHP-integer-representable fixed reset boundary before enforcement mutation (`RateLimiterException`), and store-level refusals (malformed persisted state during preflight or mutation, or counter increments exceeding `PHP_INT_MAX` refused by the selected increment/seed operation before mutating its target counter state) propagate unchanged according to the store/executor contract (DEC-018, not a quota denial or `FAIL_CLOSED`). See `docs/SIMPLE_THROTTLING.md` for the complete simple-throttling contract.

### Build-time capability preflight (DEC-010)

`build()` and `buildOperationalReader()` reject an incompatible production graph before returning a runtime or reader, instead of letting traffic discover a missing storage capability at a later request-time code path. In `build()`, checks run in stages — pre-bind mutation/enforcement capability preflight (`assertCapabilitiesSatisfied()`), E1 account-view capture (`DEC-046`), failure-atomic domain binding (`bindGraph()`, `DEC-041`), and conditional admission runtime construction (`admissionRuntime()`, `DEC-049`) with rollback of this build's adoptions and binding ledger on failure — whereas `buildOperationalReader()` intentionally skips mutation preflight and runs only its read-only E1 + `OperationalReadOnlyStoreInterface` + domain-binding checks. Unconditional graph requirements are checked independently of policy shape, while conditional requirements are derived from the registered policy declarations/capabilities, configured generations, and actual composition — never from an official preset name or a backend/class identity:

- The correlation store must support `BoundedCorrelationStoreInterface` unconditionally (the score runtime always evaluates bounded device-cap/churn/dilution semantics), and `BoundedCorrelationRotationStoreInterface` additionally whenever a previous generation is reachable: a configured `previousKeySecret`, a configured `previousFingerprintSecret`, or a Host-supplied custom `DeviceIdentityResolverInterface`. `DeviceIdentityDTO` publicly permits a non-null `previousFingerprintHash` regardless of which resolver produced it, and the runtime already treats that as an active previous generation, so the Builder cannot prove a custom resolver will never produce one and conservatively treats it as reachable.
- Any registered policy declaring `PolicyCapabilityEnum::DISTRIBUTED_ACCOUNT` requires the correlation store to support `BoundedCorrelationSnapshotStoreInterface`, or `BoundedCorrelationSnapshotRotationStoreInterface` when a previous generation is reachable.
- The rate-limit store must support `HardBlockCycleStoreInterface` (DEC-003) unconditionally for the Production Default Path: `EvaluationPipeline`'s generic bounded-correlation enforcement (churn, dilution, and related `checkCorrelationRules()` paths) can produce a persisted L2+ candidate independently of any policy's own score thresholds or budget configuration, so this is not derivable from the registered policy graph. `PunishmentLifecycleStoreInterface` already satisfies this transitively.
- A `PostPunishmentReentryPolicyInterface` policy still requires `PunishmentLifecycleStoreInterface` (DEC-007, unchanged).
- `BudgetSeedStoreInterface` is required only when the configured graph can genuinely need a previous-generation budget/simple-window migration (DEC-013): a previous outer-key generation combined with an account-budget policy, a reachable previous fingerprint generation (a configured `previousFingerprintSecret` or a custom `DeviceIdentityResolverInterface`) combined with a known-device-micro-cap policy, or a previous outer-key generation combined with any registered simple throttle policy.
- The circuit-breaker store must support `CircuitBreakerProbeStoreInterface` unconditionally, so a missing recovery-probe capability is never discovered only after the circuit has entered recovery.
- Any registered policy declaring `PolicyCapabilityEnum::ADMISSION_RESERVATION` requires (during pre-bind preflight) `AdmissionReservationStoreInterface` and `AtomicAdmissionPermitStoreInterface` on the rate-limit store plus `bindingKeySecret`, `admissionTrustDomain`, and `admissionStateSecret` on `RateLimiterConfig` (`DEC-036`, `DEC-048`), and additionally (after `bindGraph()`, inside `admissionRuntime()`, with rollback on failure) requires `SharedAdmissionConfigStoreInterface` on the rate-limit store when `withProvenPendingPermitLimit()` is configured (`AdmissionConfigurationException`, `DEC-049`; not required when the limit is off or no admission policy is registered).
- The rate-limit store must support `SnapshotFencedScoreStoreInterface` whenever a registered policy writes a score (any positive score delta; every package preset does): a score write that carries a decay credit is fenced by its snapshot, so two concurrent requests cannot apply the same credit (#185, F-185-08, DEC-030). It is not part of `FullCapabilityStoreInterface`: `RedisFullCapabilityStore` implements it, and a Host store must add `incrementIfSnapshot()` (and `incrementIfSnapshotAt()` for the caller's time) or `build()` fails with `Policy <name> writes scores and requires SnapshotFencedScoreStoreInterface (#185, DEC-030).`. The operational reader does not require it.
- The circuit-breaker store must support `CircuitBreakerStateCasStoreInterface` unconditionally, and the rate-limit store `ScoreReplaceStoreInterface` whenever a registered policy has `k4_repeated_missing_fp > 0` (`login_protection` and `otp_protection` do): the circuit-breaker failure report and the missing-fingerprint marker are read-compute-write paths that concurrent requests would otherwise overwrite (#185, F-185-17, F-185-18, DEC-031). Neither is part of `FullCapabilityStoreInterface`: `RedisFullCapabilityStore` implements both, and a Host store must add `loadWithVersion()` / `saveIfVersion()` and `replaceScore()` (`replaceScoreAt()` for the caller's time) or `build()` fails with a message naming the missing interface. The operational reader requires neither.
- **E1 account-view capture (`E1KeyspaceStoreInterface`, `DEC-046`):** before `bindGraph()`, `build()` requires `E1KeyspaceStoreInterface` on both the rate-limit and correlation roots, and `buildOperationalReader()` requires it on the rate-limit root; each root must return a distinct, stable, idempotent E1 account view preserving its required storage/capability interfaces with no backend I/O by a conforming view. It is not part of `FullCapabilityStoreInterface`.
- **Operational Read (`buildOperationalReader()`, `DEC-012` / `DEC-032` / `DEC-046`):** intentionally skips `build()`'s mutation-only capability preflight (`assertCapabilitiesSatisfied()`), and instead requires `E1KeyspaceStoreInterface` on the rate-limit root plus `OperationalReadOnlyStoreInterface` (`peekBlock()` / `peekBudget()`, or `peekBlockAt()` / `peekBudgetAt()` for caller time) on **both** the rate-limit root and its captured E1 account view, with failure-atomic domain binding (`DEC-041`). `OperationalReadOnlyStoreInterface` is not part of `FullCapabilityStoreInterface`, and `build()` does not require it; there is no fallback to `checkBlock()` / `getBudget()`.

`FullCapabilityStoreInterface` is a four-interface convenience aggregate only (`BudgetSeedStoreInterface`, `BoundedCorrelationSnapshotRotationStoreInterface`, `CircuitBreakerProbeStoreInterface`, and `PunishmentLifecycleStoreInterface`, which transitively includes `HardBlockCycleStoreInterface`). Implementing it alone does **not** satisfy the complete Production Default composition graph: `E1KeyspaceStoreInterface`, `SnapshotFencedScoreStoreInterface`, `CircuitBreakerStateCasStoreInterface`, `ScoreReplaceStoreInterface`, `OperationalReadOnlyStoreInterface` (for Operational Read), and—for opted admission policies—`AdmissionReservationStoreInterface`, `AtomicAdmissionPermitStoreInterface`, and conditionally `SharedAdmissionConfigStoreInterface` are separate additive capabilities (`RedisFullCapabilityStore` implements all of them). A Host composing separate stores for each boundary must supply stores implementing the specific capabilities its configured policy graph requires. Each rejection is a `RateLimiterException` (or `AdmissionConfigurationException` for missing `SharedAdmissionConfigStoreInterface`) naming the missing typed capability or validation failure.

## Runtime Workflow

The realistic consumer path is:

    Host Input → Public API → Domain Service → Integration Boundary → Observable Result

Concretely:

    RateLimitContextDTO + RateLimitCommand
        → RateLimiterRuntimeInterface::limit()
        → RateLimiterEngine::limit()
        → DeviceIdentityResolver → EvaluationPipeline
        → RateLimitStoreInterface + CorrelationStoreInterface
          + BoundedCorrelationStoreInterface for bounded observations
          + BoundedCorrelationRotationStoreInterface when a previous generation is present
          + BoundedCorrelationSnapshotStoreInterface for distributed-account snapshots
          + BoundedCorrelationSnapshotRotationStoreInterface for rotated distributed snapshots
          + CorrelationRotationStoreInterface for rotated WATCH state
          + CircuitBreakerStoreInterface + FailureSignalEmitterInterface
        → RateLimitResultDTO and, when applicable, FailureSignalDTO

`FullCapabilityStoreInterface` is a composition contract for the four additive
storage capabilities above. `fromFullCapabilityStore()` passes the same store
object to the rate-limit, correlation, and circuit-breaker boundaries; the
failure-signal emitter remains a separate dependency. The core package does not
assume a shared transaction across those boundaries.

If the shared circuit persistence boundary is unavailable, `CircuitBreaker`
uses the bounded process-local emergency state defined by DEC-015. While that
state is active it is authoritative only for the current runtime; persistent
recovery does not reset, replace, reconcile, or write it back. For a tripped
`OPEN`/`HALF_OPEN` episode or active local guard, the locked local recovery path
reaches `CLOSED` before episode discard. A pre-trip `CLOSED` episode is
retained only while `failureAt >= now - 10` remains live or another local
protection is active; once quiescent, it is discarded without `OPEN`/`HALF_OPEN`
recovery and the same load path resumes persistent ownership. Storage recovery
is not circuit recovery. This does not add Host wiring or a public failure mode.
Infrastructure
adapters must translate only
eligible operational availability/transport/command failures into
`BackendFailureException`; malformed state and invalid input retain their
explicit package exception contracts.

`RateLimiterEngine` selects the policy by the command's policy name. `EvaluationPipeline` resolves applicable active blocks, identity-derived keys, scoring, correlation, budgets, decay, and final aggregation. Credential-spray (`PolicyCapabilityEnum::CREDENTIAL_SPRAY`, when collective correlation applies, i.e. `lane === null`) and distributed-account (`PolicyCapabilityEnum::DISTRIBUTED_ACCOUNT`, outside admission lane `P`) correlation are selected by typed policy capability—official Login and OTP presets are examples, not sole capability owners—and are observed during `checkOnly()` pre-checks only; the later failure/success command does not observe the same lifecycle a second time. The distributed-account path uses a 600-second, four-member bounded snapshot of canonical K5 keys, a 30-minute N-1 watch, and a 24-hour three-occurrence account gate to form an account-scoped candidate: `occurrenceSnapshot.added === true` (new retained occurrence) includes all snapshot K5s plus any absent current non-ephemeral K5 at L2, whereas `added === false` (repeated same-window qualification or new occurrence rejected at cap 3) preserves historical K5 TTLs and includes only the current non-ephemeral K5; retained occurrence `count >= 3` (never 1 or 2, never timer-triggered) upgrades the candidate to `HARD_BLOCK` K4 L4 (1800 s). On admission lane `U`, the bounded observations are retained but `finalizeDecision()` filters out purely account-scoped candidates (so this distributed-account candidate publishes no K5/K4 block and returns no K4 L4 on `U`; other eligible device-scoped candidates on `U` remain governed by `docs/DECISION_MATRIX.md` §12); on `lane === null` (retained S0 posture), the candidate participates in normal aggregation and eligible publication (distinct from guaranteed persistent save under DEC-029/DEC-051). `API_OVERUSE`, admission lane `P`, and requests without the required account/device/K4/K5 inputs do not observe it. The integration boundaries provide the stateful primitives; the result is returned to the Host, which decides how to enforce it at its own transport or application boundary.

`HardBlockCycleStoreInterface::blockWithCycleTracking()` is required for the
first persisted L2+ block. It atomically persists the Current block, classifies
the real hard-block transition, records independent K1/K2/K3/K4/K5 cycle
history, and activates the fixed decay pause. A store that exposes only
`RateLimitStoreInterface` remains valid for normal reads and L1 writes, but an
L2+ persistence attempt fails explicitly before any block write. The additive
`readDecayPauseState()` operation is read-only; Current and Previous form one
logical history, with Current writable and Previous read-only.

`PunishmentLifecycleStoreInterface` is the DEC-007 capability for generation-bound
authentication K4 state. Its official Redis adapter uses one atomic lifecycle
publication primitive for the score generation, L2+ block, and exact score-expiry
evidence; coherent reads are judged at the request's time (the Host clock, read
once per call) and suppress evidence while an active L2+ hard block exists on
Current or Previous, whereas the official Redis adapter's claim primitive
(called with its supplied Current/Previous keys) rejects persistent block keys,
validates hash fields on physically live blocks, and suppresses while any live
L1–L6 block exists on Current or Previous.
Public runtime consumers receive metadata only from an unblocked `checkOnly`
ALLOW and attempt at-most-once claim marker acceptance (writing only Current
while consulting a retained Previous marker read-only when Previous is the
selected score source; see the public lifecycle workflow and
`PostPunishmentReentryClaimInterface` below for the full outcome and
Host-effect boundary). A replay is an expected `false` result (not confirmation
of Host-side completion) and does not consume evidence.
Generation conflicts on the K4 score mutation are retried at most three times before
the transient HARD concurrency failure is returned (no K4 or K5 write of the request
exists at that point). The publication of the L2+ block makes at most four calls and
three reads and never raises `RateLimitConcurrencyException` after the request's K4 and K5 writes in the sequential/committed case (DEC-029): if a re-read yields a generated snapshot whose K4 level is below 2, the K4 contribution is dropped and the decision is recomputed without it; if a re-read yields no usable generation (`null` or a legacy generation-less snapshot — ordinary absence/unusability, not swallowing a read error) or if conflict exhaustion occurs with K4 still at L2+, the decision of the written state is returned with the cause
`k4_publication_deferred` and the block is left to the next successful publisher. Inside `transactRequest()`, K4/K5 writes are held in the request overlay until atomic verification and commit (DEC-051): an uncaught error that terminates the callback triggers bounded re-evaluation only if verification proves a conflict in trusted held state and otherwise throws according to DEC-051's callback/verification precedence (without committing held writes); a caught incomplete-overlay error or observed `BackendFailureException` records its attempt marker and prevents a normal-return save; and a caught pre-dispatch or post-complete-delta semantic PHP error (which leaves no incomplete-overlay or backend-failure marker) does not by itself prevent a normal callback return from reaching commit. In either path, when the backend rejects structurally malformed persisted state via Lua `redis.error_reply(...)`, a native exception thrown by the Host `RedisCommandExecutorInterface` is rethrown unchanged under DEC-018 (preserving that thrown object's own information without guaranteeing the original Redis server error text was supplied in it), whereas a bare `false` or any other malformed direct/inner semantic publication reply returned by the executor is rejected by the adapter decoder with a non-backend `RateLimiterException` (which cannot recover original server error text; inside `transactRequest()`, outer envelope checks before decode, delta JSON decoding (`\JsonException`), decoded delta validation, and tagged incomplete live-load replies follow Request read-set completeness below, while a malformed inner semantic reply after a complete overlay delta follows DEC-051); neither outcome proves storage rollback or whether storage was mutated. When an applied publication retains a stronger or same-level-longer live Current hard block without downgrade, the returned `PunishmentLifecycleTransitionDTO::$block` reports that actual retained persisted block while the request decision itself remains governed by DEC-029 P3. API Heavy does not opt in; custom policies must
explicitly implement the validated opt-in marker.

The public lifecycle workflow is:

    RateLimiterRuntimeInterface::limit(checkOnly)
        → RateLimitMetadataDTO::postPunishmentReentry
        → RateLimiterRuntimeInterface::claimPostPunishmentReentry(context, policy, id)
        → true at most once (accepted marker; Host owns downstream effect),
          false on ordinary miss/replay (does not confirm Host-side completion),
          or explicit exception (post-commit failure leaves marker consumption unknown)

Legacy generation-less Current or Previous state remains compatible for reads and
is upgraded on its first real mutation without resetting score or remaining TTL.
When both `generation` and `expiresAt` are absent, the read derives a legacy
compatibility expiry as `ceil((callerNowMs + remainingPTTL) / 1000)` and the
first real mutation writes that observed snapshot expiry without deriving it a
second time (#160, DEC-016 application note). Generation-less state that already
carries a valid stored `expiresAt` uses that stored expiry directly, and
mutation fences it against that stored `expiresAt` as well.
For the TTL-derived legacy branch (both `generation` and `expiresAt` absent), a
read that returns a validated expiry is exact when the remaining life the script sees is
positive and at most `2^53 − 1` milliseconds (with a valid caller clock and an accurate
remaining life) and the lifetime was captured without loss; inside `transactRequest()` the
overlay can round the absolute expiry before it subtracts, so a true remaining life below
that bound does not by itself make the overlay exact. `2^53 − 1` is the bound of the exact
calculation, not a rejection limit: above it (a remaining life of about 285,000 years) the
original arithmetic remains, even for a remaining life that Lua represents exactly, and
outside the proven-exact conditions the read keeps its existing replies or failures, with
no fixed error bound: it may answer an expiry that is not exact, or be refused by the
existing validation (for a very large value, for example, the answer is formatted in
exponent notation and rejected as malformed even where a 64-bit `int` would hold the
seconds). On a 32-bit build an expiry that does not fit the native `int` is refused with a
classified `RateLimiterException`. There is no new cap or refusal; no guarantee that every
TTL-derived legacy read succeeds or is exact, that bounded arithmetic yields valid state, or that the
native `int` holds the result; the read writes nothing, and this TTL derivation
does not apply to generated state or to generation-less state with a stored
`expiresAt`. The default K4 lifetime never creates such lifetimes, but the read may meet legacy
state that already exists. Owner of the decision:
[DEC-040](docs/decisions/DEC-040_LEGACY_LIFECYCLE_READ_EXPIRY_BEYOND_THE_EXACT_REPRESENTATION_RANGE.md).
Generated state must carry authoritative `expiresAt`; a missing `generation`
field is legacy state, whereas a present-empty or non-positive `generation`,
malformed lifecycle evidence (inspected on `read`/`claim` after the selected
source passes logical expiry, and on `mutate`/`publish` structurally before
optimistic or expiry decisions on their respective inspected branches) raises
an explicit non-backend structural failure (in the official Redis adapter, a
native exception thrown by the Host `RedisCommandExecutorInterface` for a Lua
`redis.error_reply(...)` propagates unchanged under DEC-018, whereas a bare
`false` or any other malformed raw backend reply returned by the executor on
these command-specific paths is rejected by the adapter decoder with a
non-backend `RateLimiterException`; neither is `BackendFailureException` or
ordinary missing evidence, neither proves storage rollback or that the original
native server error text is available, and inside `transactRequest()` outward
precedence follows DEC-051). Previous-generation state is read-only for
lifecycle claims: when Previous is the selected score source (and distinct from
Current), any retained Previous claim marker is also inspected read-only so a
consumed lifecycle identity cannot be claimed again across one outer-secret
rotation (without mutating Previous or creating a Current marker on duplicate),
while a successful claim writes only a Current-only one-shot marker (it is not
deleted on success). The package guarantee is at-most-once marker acceptance for
one retained valid lifecycle identity within DEC-007 — not an exactly-once
guarantee for external Host application effects, with no generic retry,
compensation, or reset API and no external transaction protocol; an exception
after the store marker may have committed (such as a lost reply or a post-claim
circuit-breaker `reportSuccess()` failure) does not prove that no marker was
consumed.

The independent operational path is:

    RateLimitContextDTO + BlockPolicyInterface
        → RateLimitOperationalReaderInterface::read()
        → package-owned score/block/budget/cooldown/circuit-breaker reads
        → RateLimitOperationalSnapshotDTO
        → Host monitoring or operations boundary

The operational reader derives only the real enforcement keys for the supplied context, observes current generation state with the documented previous-generation fallback, and never changes score counters, budgets, cooldowns, blocks, circuit-breaker state, or correlation state.

---

## 1. Goals

### 1.1 Security Goals
- Prevent brute-force attacks on authentication flows (password + OTP/Step-Up)
- Detect credential spray (single IP scope attempting many accounts)
- Detect distributed attacks (single account attacked from many devices/IP scopes)
- Detect fingerprint dilution (same fingerprint reused across many IP scopes)
- Reduce false positives caused by NAT, VPNs, mobile networks, and shared IPs
- Provide deterministic, testable decisions (auditable security behavior)
- Prevent storage exhaustion via adversarial key creation (key explosion)
- Prevent deterministic **equilibrium** and **threshold-gaming** (N-1 attacks)
- Prevent renewable **denial-of-owner** via budget/cooldown arithmetic

### 1.2 Product / UX Goals
- Prefer throttling (`SOFT_BLOCK`) before full blocking where possible
- Progressive penalties with decay **without allowing stable equilibrium**
- Budget friction that cannot be turned into scheduled recurring lockout
- Fast fail for clearly malicious patterns
- Minimal integration burden for host applications

### 1.3 Engineering Goals
- Storage-agnostic core
- Standalone package structure
- Contract-based public API: typed Commands (execution intent) and DTOs (domain data shapes) instead of unstructured domain arrays, while permitting contract-shaped typed collections, maps, tuples, and raw protocol boundaries (such as `PolicyCapabilityProviderInterface::getCapabilities()`, `RateLimitContextDTO::$clientFingerprint` and `$headers`, `BoundedDistinctSnapshotDTO::$members`, `CircuitBreakerStateCasStoreInterface::loadWithVersion()`, and `RedisCommandExecutorInterface::execute()`)
- Clear boundaries between Engine, Policy, Penalty, and Store (testability and replaceability)
- Explicit failure behavior that cannot be weaponized as a kill-switch
- Bounded operations (no scans, no unbounded key creation)

---

## 2. Non-Goals (Explicitly Out of Scope)
- A permanent ban system (account bans, IP bans beyond temporary rate-limiting)
- A WAF replacement (CDN/WAF remains a separate security layer)
- User tracking across sites or contexts
- Advanced browser fingerprinting (canvas/audio/WebGL)
- Risk scoring based on external intelligence feeds

---

### Request read-set completeness and error identity (DEC-051)

A caught failed step does not authorize saving when its required reads cannot be proved. In the official Redis adapter,
a non-backend `RateLimiterException` is thrown for an invalid outer reply before decoding the delta, for an invalid
decoded delta structure, or for a tagged incomplete live-load reply; a delta JSON decoding failure propagates its
`\JsonException` unchanged, and an executor-thrown `Throwable` propagates unchanged (DEC-018). The first
incomplete-step error is retained subject to DEC-051 precedence, the entire delta is validated and staged before
publishing it, and a normal callback return is refused with that first error without verify/retry/commit. An observed
backend failure followed by normal return throws the first backend failure; with observed backend, a later callback
Throwable is thrown unchanged without verify/retry (F-G4-07). Explicit backend/overlap also bypass verification.

Without an observed backend failure, a thrown callback error may trigger bounded retry only after verification proves a
conflict in previously trusted held state. Empty state or verify=1 does not prove unknown reads current and throws the
callback error unchanged. When verify is reached, only 0/'0' proves conflict and 1/'1' means unchanged; any other reply
throws non-backend `RateLimiterException('Malformed request verify response.')` without retry. An executor
Throwable propagates unchanged; verification failure takes precedence over the callback error. Pre-dispatch and post-import semantic validation
are not generically classified as incomplete overlay dispatch. Base/E1, nested evaluation and admission overlay share
the boundary; subsequent attempts, independent requests and root clones start clean. Custom implementations may prove
completeness differently without adopting an adapter-specific marker. Independent claims, PING, failure-mode policy,
ACL/expiry rules and unknown outcome after sending a commit retain their existing limits; there is no new rollback
promise for other Redis errors. DEC-051 replaces DEC-037 for this contract without rewriting its historical references.

## 3. Architectural Principles (Non-Negotiable)

### 3.1 Multi-Signal Decisions (Scoped Single-Signal Boundaries)
Multi-signal evaluation is the default model; source identity is never proven by IP alone
and never triggers account-wide K4 punishment. The package combines:
- IP scope
- User-Agent
- Device Fingerprint (confidence-aware)
- Account Identifier
- Correlation patterns

This reduces false positives and improves detection of distributed attacks. Typed policy,
trust, and admission-lane contracts (DEC-008, DEC-050, DEC-022) govern where shared-scope
K1 enforcement applies: `API_OVERUSE` enforces K1 authoritatively (`docs/DECISION_MATRIX.md`
§4.1), untrusted `CREDENTIAL_SPRAY` enforces K1 `HARD_BLOCK` under the retained S0 posture
(`docs/DECISION_MATRIX.md` §5.1, §10.1), trusted sessions under `TRUSTED_AUTHENTICATION`
treat K1 as advisory only, and admission lane `U` bounds unproven sources with non-persisted
capacity `SOFT_BLOCK`s while lane `P` excludes collective K1/K2/K3 enforcement.

### 3.2 Device Awareness is Mandatory
Device signals are foundational to fairness and attack detection:
- `IP_PREFIX + DeviceFP` is preferred over `IP_PREFIX` alone
- `AccountID + DeviceFP` is required for account-sensitive operations
- Passive-only fingerprints are treated as **LOW confidence** and have explicit enforcement constraints

The fingerprint system is defined in `docs/DEVICE_FINGERPRINT.md`.

### 3.3 Progressive Blocking + Persistence (Anti-Equilibrium)
Blocking MUST be progressive and MUST decay over time.

Additionally, the design MUST include:
- Account-wide persistence (prevents device-rotation ladder resets)
- Hard caps for low-and-slow abuse (fixed budget epochs)
- Deterministic **anti-equilibrium gates** (e.g., “3 soft blocks within 6 hours → next failure hard block”)
- Deterministic **near-threshold watch** to prevent N-1 correlation gaming

Ladder, decay modifiers, budgets, and gates are locked in `docs/DECISION_MATRIX.md`.

The anti-equilibrium gate parameters are fixed: three prior actually-issued `SOFT_BLOCK` events
within six hours escalate the next eligible `recordFailure` (the third event itself stays
`SOFT_BLOCK`), and an eligible `checkOnly` whose normal pipeline final decision is `SOFT_BLOCK`
records an event like any non-success command. Applicability is distinct from those fixed
parameters: reading and recording require a present account and a non-null policy `BudgetConfig`
(budgetless base policies are supported and do not read or record either watcher, while
authentication-related capabilities retain their mandatory budget configuration at registration;
early/degraded/admission/fallback returns that do not reach the pipeline's watcher-recording
step do not invoke `recordSoftBlock()`, which is distinct from inferring no earlier store write
or known commit outcome after a runtime failure under DEC-015/DEC-051). The account watcher and
the K5-only device watcher are separate (DEC-026). Policy thresholds are one source of
decisions: changing them does not disable the gate, the budget or the correlation rules for
eligible policies, and does not give an exact attempt count before `HARD_BLOCK`. Details, the
worked example and the customization guidance: [`docs/POLICIES.md`](docs/POLICIES.md#anti-equilibrium-gate)
and [`docs/POLICIES.md` §6](docs/POLICIES.md#changing-thresholds-and-what-they-do-not-control);
the canonical contract is `docs/DECISION_MATRIX.md` §2.5.

Score-threshold `retryAfter` is the package-owned time until the current score
decays below the threshold that ends the current decision class. `SOFT_BLOCK`
uses L1, while every score-derived `HARD_BLOCK` level uses L2; an L3 score does
not end its hard-block class merely by decaying below L3. The calculation uses
the stored score, its update timestamp, the effective decay interval, and the
elapsed part of the current interval through `DecayCalculator`. The wait is
exact whenever it fits a PHP integer and saturates at `PHP_INT_MAX` only when
the exact duration exceeds it; the remaining active decay pause is added only
while a wait remains. Exactness concerns the whole-second duration computed from
the clamped effective elapsed `max(0, (now - updatedAt) - elapsedPause)` (DEC-003
item 5): a last update ahead of now or an excess pause gives no decay credit, and
clock skew or a backward step can move the actual crossing time
(FAILURE_SEMANTICS.md §2.5), so it is not an unconditional real-time deadline.

An active persisted block remains authoritative and returns its remaining block
TTL. Persistence still uses `PenaltyLadder` durations, so a score-derived
response `retryAfter` and the persisted block duration are separate values.
Budget cooldowns, correlation, flood, credential-spray, and other non-score
candidates retain their existing retry semantics.

### 3.4 Determinism (Without Deterministic Bypass)
Given the same inputs and same stored state, the package MUST produce the same decision.

Determinism MUST NOT create an “attacker roadmap”. Therefore:
- Budgets use fixed epochs (no rolling extension)
- Correlation uses near-threshold watch (anti N-1)
- Same-device failures are budget-eligible after micro-caps

### 3.5 Bounded State (Key Explosion Resistance)
The package MUST NOT allow adversarial traffic to create unbounded keys.
Device-related key creation MUST be capped and aggregated as defined in:
- `docs/KEY_STRATEGY.md`
- `docs/DEVICE_FINGERPRINT.md`

Ephemeral routing is a routing classification (not an independent enforcement decision or
synthetic persistent identity/TTL) driven by the 900-second bounded device-cap observation on
eligible non-`P`-lane requests with a fingerprint; it protects storage **without** bypassing
applicable active-block checks on real enforcement keys during normal pipeline evaluation.

### 3.6 Explicit Failure Behavior (No Silent Bypass, No Kill-Switch)
Failure behavior MUST be explicit, observable, and bounded.

Auth-critical flows MUST remain protected without turning RateLimiter into a global denial lever.

Therefore:
- Login/OTP use FAIL_CLOSED with mandatory bounded DEGRADED_MODE
- API Heavy may FAIL_OPEN, but still must be bounded by local guardrails
- Circuit breaker parameters are locked (3 failures/10 seconds, 300-second minimum OPEN duration, 120-second probe lease, and 120-second healthy interval)

Failure semantics are locked in `docs/FAILURE_SEMANTICS.md`.

### 3.7 Budget Is a Decision Candidate, Not a Fail-Fast Gate (Non-Negotiable)

The Account Budget supports owner-safety without becoming a bypass or a kill-switch.
It is an **aggregation candidate only**:

- An active budget MUST NOT short-circuit the pipeline before the stronger decision is evaluated.
- The locked aggregation rule stays `HARD_BLOCK > SOFT_BLOCK > ALLOW`.
- An active budget MUST NOT hide a `K4`/`K5`/Correlation `HARD_BLOCK`.
- Decision class wins before level or duration; `blockLevel`, duration, and `retryAfter`
  are resolved only among candidates in the winning class. Ordinary block publication persists
  winning-class candidates only, with two scope-specific exceptions in `finalizeDecision()`:
  `API_OVERUSE` policies persist all scope-specific candidates across classes, and
  `trusted_advisory:*` candidates are persisted separately regardless of the final decision
  (including `ALLOW`). Returning a decision is distinct from guaranteed cross-store save
  (DEC-029 bounded K4 publication deferral/recomputation, DEC-051 single-store overlay commit
  boundaries, and no cross-store atomicity across separately composed stores).
- A budget `SOFT_BLOCK` MUST NOT upgrade or contribute properties to a winning
  `HARD_BLOCK`, directly or indirectly.
- On `recordFailure`, Anti-Equilibrium reads only soft events from prior requests before
  budget cooldown acquisition; an eligible history adds a `HARD_BLOCK` candidate and
  makes the budget candidate and cooldown ineligible.
- `checkOnly()` MUST evaluate normal score/correlation state before choosing the final result.
- Login `checkOnly` may attempt budget enforcement only when the normal result would be
  `ALLOW`; normal `SOFT_BLOCK` and `HARD_BLOCK` make the budget candidate ineligible.
- `recordFailure()` MUST continue normal failure scoring, correlation, and budget counting
  even while `BudgetActive`.
- The budget MUST NOT stop `processUpdates()`.

**Budget-issued `SOFT_BLOCK` is not `BlockState`:**
budget enforcement is decoupled from `RateLimitStoreInterface::block()`. It does not create
a K4 hard block, does not use level-1 `BlockState` as a cooldown marker, and does not alter
active hard-block semantics; its repetition is controlled by an **independent budget
cooldown** state. The cooldown marker is acquired only for an actually issuable budget
`SOFT_BLOCK`; it is not consumed merely because `BudgetActive` exists. Normal
score/anti-equilibrium `HARD_BLOCK` keeps using `BlockState`.

Normative Behavior: `docs/DECISION_MATRIX.md` §2.4 / §2.5 / §3.3. Preset values:
`docs/POLICIES.md`. Keys & rotation: `docs/KEY_STRATEGY.md`.

---

## 4. Package Layers and Responsibilities

### 4.1 Contracts and configuration boundaries

The public boundaries are placed under their owning responsibility:

- `Config/` owns `RateLimiterConfig`, `BlockPolicyInterface`, and the three policy presets.
- `Builder/` owns the package-wide default composition surface; it does not replace the low-level Advanced Path or provide a service container.
- `Repository/` owns `RateLimitStoreInterface`, `BudgetSeedStoreInterface`,
  `CorrelationStoreInterface`, `CorrelationRotationStoreInterface`,
  `BoundedCorrelationStoreInterface`, `BoundedCorrelationRotationStoreInterface`,
  `CircuitBreakerStoreInterface`, `HardBlockCycleStoreInterface`,
  `PunishmentLifecycleStoreInterface`, `FullCapabilityStoreInterface`, and the
  Redis command-executor boundary.
- `Service/` owns `RateLimiterInterface`, `RateLimiterRuntimeInterface`,
  `PostPunishmentReentryClaimInterface`, and `DeviceIdentityResolverInterface`.
- `Contract/` retains the general host/outbound `FailureSignalEmitterInterface`.

These interfaces are pure and storage-agnostic. The package also ships the optional
official Redis concrete store; the Host owns its Redis client/connection lifecycle
and the command executor. Custom persistence implementations and signal delivery
implementations remain host-owned.

### 4.2 Commands and DTOs (Public Data Shapes)
**Location:** `Command/` and `DTO/`

All data crossing boundaries MUST be strictly typed:
- Command (`RateLimitCommand`): execution/action intent (non-blank policy + action + positive cost)
- Context DTOs (signals): context/data/state/result snapshots
- Result DTOs (decision + retry-after + block level + failure mode)
- Internal state DTOs (score/level/windows)

Unstructured domain arrays are not used in place of typed Commands and DTOs; PHP arrays appear in public contracts only where explicitly shaped by contract (typed collections/maps, fixed tuples, and raw protocol command lists such as `PolicyCapabilityProviderInterface::getCapabilities()` (`list<PolicyCapabilityEnum>`), `RateLimitContextDTO::$clientFingerprint` / `$headers`, `BoundedDistinctSnapshotDTO::$members` (`list<string>`), `CircuitBreakerStateCasStoreInterface::loadWithVersion()` (`array{0: ?CircuitBreakerStateDTO, 1: string}`), and `RedisCommandExecutorInterface::execute()` (`non-empty-list<int|string|float>`)).

DTO naming MUST end with `DTO`. Commands must clearly represent execution intent.

### 4.3 Services (Decision Orchestration)
**Location:** `Service/`

The services coordinate the package decision:
- Evaluates active hard blocks in strict order (fail-fast)
- Applies scoring rules
- Applies correlation rules (bounded windows + watch flags)
- Applies caps and persistence rules (fixed epochs; anti-equilibrium gates)
- Treats the **budget as a decision candidate** in final aggregation: it never
  short-circuits scoring/correlation/update processing
- Evaluates prior Anti-Equilibrium soft-event history before budget enforcement and
  records a new soft event only after final aggregation for future requests
- Aggregates decisions deterministically by class first (`HARD_BLOCK > SOFT_BLOCK > ALLOW`),
  then resolves level and duration within the winning class only
- Enforces failure semantics explicitly

The Engine MUST NOT depend on specific storage implementations.
Budget owner-safety orchestration is described in `docs/DECISION_MATRIX.md` §1.

### 4.4 Configuration (Policy Presets)
**Location:** `Config/`

Policies are pre-configured rule sets built on the Decision Matrix:
- `login_protection`
- `otp_protection`
- `api_heavy_protection`

Policies define:
- which keys are used
- scoring deltas
- thresholds
- failure semantics mode (including degraded behavior)

Policies MUST remain compliant with `docs/POLICIES.md`. Thresholds set only the score-derived
candidate: they do not disable the budget, the correlation rules or the anti-equilibrium gate, and they
do not fix the number of attempts before `HARD_BLOCK` (see §3.3 and
[`docs/POLICIES.md` §6](docs/POLICIES.md#changing-thresholds-and-what-they-do-not-control)).

The `api_heavy_protection` preset enforces API score scopes independently: K2
produces at most `SOFT_BLOCK` L1, K3 produces at most `HARD_BLOCK` L2, and K1
produces `HARD_BLOCK` L3 at its configured threshold. API Heavy does not enforce
account K4 or account/device K5 blocks. A LOW-confidence moderate K3 signal is
still a hard L2 decision, but its persisted enforcement target is K2 rather than
K3.

### 4.5 Decision services (Escalation + Decay + Caps)
**Location:** `Service/`

Penalty logic is separated to:
- prevent mixing “decision” with “punishment”
- keep escalation rules testable and deterministic
- centralize caps, gates, and epoch rules
- avoid hidden behavioral changes inside Store drivers
- own budget epochs/counts, the **budget cooldown** (enforcement-owned, never level-1
  `BlockState`), and the OTP **Recovery Collision Guard** transition

Account-only auxiliary state is derived by `EvaluationPipeline` from the policy name,
purpose, environment, version, and raw AccountID, then stored only as a keyed HMAC. The
`AntiEquilibriumGate` receives opaque package-derived state keys; it does not know secrets,
environment scope, or raw AccountID. Current-generation auxiliary state is writable, while
one previous outer-key generation is read-only during rotation. The three policy-scoped
purposes are repeated-missing-fingerprint, Anti-Equilibrium, and New Device Flood stage;
fingerprint-secret rotation alone does not create a previous account-only key.

### 4.6 Identity services (Fingerprinting)
**Location:** `Service/`

Device identity is resolved into a single `DeviceIdentityDTO` with:
- hashed fingerprints only
- confidence level
- churn/evasion awareness
- bounded creation rules integration (no key explosion)

The package MUST NOT store raw fingerprint components.

The default `DeviceIdentityResolver` is minimal, deterministic, and stateless:
it canonicalizes the explicit user agent, serializes the explicit Host-provided
low-entropy `clientFingerprint`, and applies the explicit session/trust inputs.
It does not inspect `RateLimitContextDTO::$headers` or harvest passive request
headers. Churn history remains a runtime correlation responsibility or an
explicit custom resolver responsibility. The normalized raw identity uses the
`v2|normalizedUa|normalizedClientFp|sessionDeviceId` schema; current and previous
fingerprint hashers always receive that exact same identity.

Client-fingerprint canonicalization sorts associative keys recursively, preserves
list order and scalar/null types, and raises a package-owned exception when JSON
serialization fails. It never silently downgrades confidence.

**Dual-fingerprint rotation contract:** the identity layer owns the current and previous
fingerprint versions; the pipeline never rebuilds or re-hashes raw fingerprint material.
The outer key secret and the fingerprint secret are independently rotatable components, but
runtime continuity is represented as **one coordinated current generation and at most one
previous generation** (`docs/DEVICE_FINGERPRINT.md` §5.1.6), never as Cartesian combinations
of versions. Public contract (implemented):

- `fingerprintHash` — current-generation fingerprint component (unchanged semantics)
- `previousFingerprintHash` — previous-generation fingerprint component, nullable, additive
  optional field on `DeviceIdentityDTO` (`public ?string $previousFingerprintHash = null`),
  followed by the optional admission instance-id hashes `deviceIdHash` and `previousDeviceIdHash`

`DeviceIdentityResolverInterface::resolve()` stays unchanged; the default resolver applies a
current and (optionally) a previous single-secret `FingerprintHasher` to the **same**
normalized raw identity (`docs/DEVICE_FINGERPRINT.md` §5.1). The identity semantics
(`confidence`, `isTrustedSession`, `isDevicePreviouslyVerifiedForAccount`, `isKnownForAccount`)
are independent of `previousFingerprintHash`.

**Fingerprint-secret rotation implementation status:**

| Concern                                          | Status                                     |
| ------------------------------------------------ | ------------------------------------------ |
| K4 budget rotation runtime                       | implemented                                |
| Dual-fingerprint public contract (identity layer)| implemented                               |
| K3/K5 persistent two-generation rotation         | implemented                                |
| K5 micro-cap two-generation migration            | implemented                                |
| Credential-spray outer-secret rotation           | implemented                                |
| Correlation/ephemeral fingerprint-secret rotation| implemented                                |

Generation resolution and the K5 micro-cap current/previous rule are owned by
`docs/KEY_STRATEGY.md` §4.3.3 / §4.5.2.

### 4.7 Infrastructure (Drivers)

The package owns storage contracts for the required persistence layer and ships the
optional official `RedisFullCapabilityStore` implementation. Consumers provide
implementations of these contracts when selecting a custom backend. The official
Redis store uses a Host-supplied command executor and has no `ext-redis` or Predis
runtime dependency.

**Infrastructure rules for consumers:**
- Drivers MUST provide deterministic, bounded behavior
- Drivers MUST NOT swallow exceptions
- If a backend cannot satisfy required atomicity for an operation, the driver MUST fail explicitly; only an operational backend outage explicitly classified as `BackendFailureException` enters the score-runtime circuit, failure-mode, and bounded-fallback semantics. Capability, contract, malformed-state, and other explicit package failures retain their own exception contracts.
- Drivers must be interchangeable without changing Engine logic
- Drivers provide the atomic, no-extension primitives required by budget owner-safety (§4.8)

For rotated WATCH state and the legacy credential-spray rotation primitives,
`CorrelationRotationStoreInterface` is an additive capability over the unchanged
`CorrelationStoreInterface` (byte-identical WATCH keys delegate to one ordinary WATCH
increment without requiring the rotation interface, DEC-052). Bounded distinct observations—
device-cap, churn, dilution, and no-rotation credential spray—require the additive
`BoundedCorrelationStoreInterface` even without a previous generation (base
`CorrelationStoreInterface` alone is not sufficient for bounded distinct state); a
current/previous distinct observation requires `BoundedCorrelationRotationStoreInterface`.
Distributed-account device windows (for policies declaring
`PolicyCapabilityEnum::DISTRIBUTED_ACCOUNT`) additionally require
`BoundedCorrelationSnapshotStoreInterface`, or
`BoundedCorrelationSnapshotRotationStoreInterface` when a previous generation is active.

The rotation primitives are atomic inside the concrete store: they write only current-generation
state, read the previous generation without modifying its members or TTL, and use
`previous cardinality + bridge cardinality` for active rotated windows. Without rotation, a
duplicate is accepted without mutation or TTL refresh; with rotation at distinct physical keys,
a member already known in Previous produces no logical growth or Previous-TTL refresh while
permitted Current carry-forward may populate Current within the logical cap, whereas an active
aliased Previous set stays strictly read-only (Unit 20 / D69–D70). A current-only fallback is
forbidden; a missing capability remains an explicit capability/contract exception, and malformed
or corrupt previous state remains an explicit package/state exception. Neither enters
score-runtime circuit or bounded fallback semantics; only an explicitly typed operational
backend failure enters that DEC-015 score failure path. The bridge is current-secret-only,
fixed-TTL, and capped by the previous remaining TTL. The core package provides an optional Redis
implementation through its command-executor boundary; Redis remains optional and the physical
key layout is internal rather than a consumer contract.

The distributed-account snapshot returns `count`, `accepted`, `added`, complete logical
`members`, and fixed `expiresAt`; duplicates are accepted without being added, while new
members at the cap are rejected without set growth. The pipeline validates malformed snapshots
fail-closed (`BoundedCorrelationResultValidator`) before using the members as direct K5
enforcement keys. The distributed window is 600 seconds with a cap of four; its occurrence
state is account-only, 86400 seconds, and capped at three (`added === true` includes all
snapshot K5s plus any absent current non-ephemeral K5 at L2; `added === false`—whether from a
repeated same-window qualification or a new occurrence rejected at cap 3—preserves historical
K5 TTLs and includes only the current non-ephemeral K5; retained occurrence `count >= 3`
upgrades the candidate to `HARD_BLOCK` K4 L4; on admission lane `U` observations are retained
but the purely account-scoped candidate is filtered out before publication, while `lane === null`
follows normal aggregation and eligible publication boundaries). Corrupt or over-cap state and
missing capabilities fail explicitly.
All keys and members are opaque purpose/version/environment-separated HMAC references; raw
account, IP, correlation, and fingerprint values do not cross the store boundary.

### 4.8 Budget Owner-Safety — Storage Boundaries

Budget owner-safety relies on **existing and declared** storage primitives:

- **No new enforcement primitive for the budget `SOFT_BLOCK`:** budget enforcement is never
  expressed through `RateLimitStoreInterface::block()`, never creates a K4 hard block, and
  never uses level-1 `BlockState` as a cooldown marker.
- **Budget cooldown marker:** uses the existing atomic fixed-TTL `increment(key, cooldownTTL)`
  on a dedicated HMAC-namespaced auxiliary key (first creation sets TTL; later increments do
  not extend it). `get()+set()` acquisition is forbidden. Key layout:
  `docs/KEY_STRATEGY.md` §4.5.
- **Rotation survival applies to all budget state** (K4 budget epoch/count, K5 micro-cap,
  budget cooldown marker; Current/Previous refer to secret generations, historically named
  V2/V1 in rotation prose, not legacy V2 encoding): writes → Current, reads → Current then
  Previous, never a `max(previous, current)` merge for cumulative counters.
  `docs/KEY_STRATEGY.md` §4.3.1.
- **Atomic budget seeding across rotation:** the base `RateLimitStoreInterface` contract
  cannot move a budget epoch from Previous to Current while preserving `count`, `epochStart`,
  the fixed epoch end, and atomicity. The architecture adopts an **additive capability
  interface** — `BudgetSeedStoreInterface extends RateLimitStoreInterface` with
  `incrementBudgetWithSeed(string $key, int $epochDurationSeconds, BudgetStateDTO $seed,
  int $amount = 1): BudgetStateDTO` — now implemented; locked semantics in
  `docs/KEY_STRATEGY.md` §4.3.2. `RateLimitStoreInterface` itself is unchanged, so
  existing store implementations stay source-compatible. The capability is designed to
  serve both K4 account budget and K5 same-device micro-cap without rotation reset or epoch
  extension. Runtime integration status:
  - **K4 account-budget rotation — integrated** in `EvaluationPipeline`: budget reads
    resolve Current first and fall back to Previous only when no valid Current state exists
    (never a `max(previous, current)` merge), and K4 budget writes migrate a valid Previous
    state into Current atomically via the capability.
  - **K5 micro-cap rotation — integrated.** The pipeline resolves the current and
    previous-generation micro-cap keys, treats Current as authoritative, and atomically seeds
    a valid Previous state into Current through the capability. The Previous state remains
    unchanged; `max(previous, current)` merging is not used.
When a valid previous-secret budget must move to Current and the store is not a
`BudgetSeedStoreInterface`, the path MUST fail explicitly through the existing failure
semantics (`docs/FAILURE_SEMANTICS.md`) — never a silent reset or loss of enforcement.

### 4.8.1 Transaction, Locking, and Concurrency Contract

**Transaction owner.** The package does not open or manage a general database
transaction around `RateLimiterInterface::limit()`. Transaction and backend
atomicity ownership belongs to the concrete repository/store implementation selected
by the consumer—either the package-owned official Redis store or a Host-owned custom
store—when its backend requires one.

**Atomicity boundary.** Every operation declared atomic by
`RateLimitStoreInterface`, `BudgetSeedStoreInterface`, `CorrelationStoreInterface`, or a
bounded correlation capability MUST be atomic inside that concrete implementation.
This includes counter increments, fixed-TTL behavior, budget initialization and
increment, budget seeding across rotation, cooldown acquisition, distinct
correlation updates, bounded-cap admission, and watch-flag increments. Circuit-breaker state persistence
must likewise preserve the state primitive promised by its store implementation.

There is no package-level distributed transaction spanning the rate-limit store,
correlation store, circuit-breaker store, and failure emitter.

**Locking boundary.** The package services do not own backend locks and expose no
lock lifecycle to consumers. A concrete store may use whatever lock or native
atomic primitive its backend requires, provided it preserves the public contract
and does not change the service-visible failure semantics.

**Outer transaction.** `RateLimiterInterface::limit()` does not require a
caller-owned outer transaction and does not promise an atomic commit shared with
the Host's business transaction. A Host adapter may run its own store operations
inside an existing backend transaction only as an implementation detail. It must
not weaken atomic primitives, change failure behavior, make rate-limit correctness
depend on an undeclared transaction, or assume shared atomicity across separate
integration boundaries.

**Concurrency.** Correctness under concurrency depends on the atomic store
primitives above, especially counter increments, fixed-TTL preservation, budget
initialization/increment, budget seeding across rotation, cooldown acquisition,
distinct correlation updates, and watch-flag increments. This contract does not
add a transaction manager or a locking API.

### 4.9 Host-Provided Known-Device Signal (Public Boundary)

The public context/device-identity contracts express:

```
device previously verified for this AccountID (known K5), without a trusted session
```

as a host-provided signal carried on `RateLimitContextDTO` and `DeviceIdentityDTO` and
propagated through `DeviceIdentityResolver`:

```
isDevicePreviouslyVerifiedForAccount   // default: false
```

The host is the sole authority for this value; the RateLimiter MUST NOT infer it from
`K5` presence, from `DeviceConfidence = HIGH`, or by querying external storage.

Resolved semantic:

```
isKnownForAccount = isTrustedSession OR isDevicePreviouslyVerifiedForAccount
```

`isTrustedSession` and `isDevicePreviouslyVerifiedForAccount` remain independent
contracts: a previously-verified signal alone does not raise confidence or create a
trusted session. Device semantics are owned by `docs/DEVICE_FINGERPRINT.md` §4.3.

---

## 5. Key Strategy (Why These Keys Exist)
The package relies on a small, explicit set of evaluation keys:
- `K1 = IP_PREFIX`
- `K2 = IP_PREFIX + UA`
- `K3 = IP_PREFIX + DeviceFP`
- `K4 = AccountID`
- `K5 = AccountID + DeviceFP`

This key set is designed to:
- minimize false positives
- enable correlation detection
- avoid IP-only enforcement
- prevent key explosion via bounded creation rules
- defeat IPv6 boundary spray via hierarchical aggregation

For IPv6, only canonical `/64` is an enforcement K1. The `/48` → `/40` → `/32`
hierarchy is bounded correlation detection state activated at exact `2/2`,
`4/4`, and `8/8` child thresholds within a fixed 600-second window; it has no
macro score or block state, and it never enters `RateLimitStoreInterface`.
Macro Spray and Churn enforce only the current `/64` K1 or `/64 + UA` K2.
Dilution continues to count canonical `/64` members. Hierarchy state uses
policy/environment/version/purpose-separated keyed-HMAC references, with one
read-only previous outer-key generation and a TTL-bounded current bridge.

The public operational snapshot serialized shape is intentionally contracted to
`k1`, `k2`, `k3`, `k4`, and `k5`. The former `k1_48`, `k1_40`, and `k1_32`
serialized fields are removed: adaptive macro hierarchy is internal correlation
detection state, not an operational enforcement scope or public hierarchy API.

Detailed key rules are defined in `docs/KEY_STRATEGY.md`.

---

## 6. Failure Semantics (Security vs Availability)
Rate limiting is security-critical for login and OTP.

When an explicitly classified operational backend failure enters the score-runtime failure path:
- Login/OTP MUST be FAIL_CLOSED with mandatory bounded DEGRADED_MODE
- API Heavy MAY be FAIL_OPEN, but MUST still apply local guardrails
- Circuit breaker parameters are LOCKED to prevent “undefined N/window” exploitation

Rules are defined in `docs/FAILURE_SEMANTICS.md`.

---

## 7. Privacy-by-Design Commitments
The package is designed to support security without tracking, scoped by concrete state family:
- No raw headers persisted by package-derived Redis identities
- No raw fingerprint components stored by package-derived Redis identities
- Package-derived Redis rate-limit, budget, correlation, and admission keys/members persist keyed/hashed identifiers rather than raw account IDs or subjects (not a guarantee over arbitrary Host direct store calls or every physical wrapper; durable admission control keys `cfg`, `fence`, and `epoch` carry no TTL, while permits expire at `deadline + grace`; see `docs/KEY_STRATEGY.md` §4.8 and §9)
- In-process degraded fallback (`LocalFallbackLimiter`, `DEC-011`) keeps temporary in-memory state (not persisted to Redis, namespaced by policy name rather than `environmentScope`): counter keys use `sha256($subject)` or a bounded `overflow` bucket, while its in-process tracking index retains subject material in process memory for the active window
- `RateLimitContextDTO::jsonSerialize()` emits the raw Host-supplied context inputs verbatim and is not a safe logging or redaction contract
- Fingerprints are probabilistic and versioned
- Isolation follows each family's keying and scope authority (policy, environment, trust domain, or shared budget-group authority) rather than a blanket global tracking guarantee

See `docs/DEVICE_FINGERPRINT.md` and `docs/KEY_STRATEGY.md` §9 for full rules.

---

## 8. Testing Strategy (What Must Be Proven)
The package is only acceptable if tests prove:
- Deterministic outcomes for known states
- Correct ladder escalation, persistence, decay modifiers, and anti-equilibrium gates
- Correct budget epoch behavior (no extension) and owner-safety enforcement
- Correct **budget candidate aggregation** (no fail-fast masking of score/correlation
  `HARD_BLOCK`), atomic **cooldown** acquisition, and the OTP **Recovery Collision Guard** transition
- Correct retry-after calculations
- Correct correlation detection triggers with watch flags + confidence constraints
- Key explosion resistance (caps + ephemeral behavior + “no bypass” invariants)
- Failure semantics correctness (including circuit breaker constants and re-entry guard)

Circuit-breaker recovery uses the public `CLOSED`, `OPEN`, and `HALF_OPEN` states.
When preflight observes an active fail-closed guard, the request is denied with
`FAIL_CLOSED` (`Retry-After` floored at `1` second, no local fallback allowance
consumed); when preflight observes `OPEN` or `HALF_OPEN`, the request runs
recovery preflight (reading circuit state and, when eligible and leased, running
the read-only probe through `EvaluationPipeline::isBackendHealthy()`, which
delegates only to `RateLimitStoreInterface::isHealthy()` and performs no score,
block, budget, correlation, or device work), after which the engine re-checks
the guard before testing the permission return: an active guard denies with
`FAIL_CLOSED` (no fallback charge), `true` grants breaker permission to proceed
to normal evaluation (either because `loadState()` observes an unguarded
`CLOSED` state on the fast path, or because a leased `HALF_OPEN` probe closes
the circuit — not a guarantee that the request itself will complete), and
`false` routes to the degraded decision (where `FAIL_CLOSED` consumes no local
fallback allowance and `FAIL_OPEN` / `DEGRADED_MODE` use bounded local
fallback). `CircuitBreaker::attemptRecoveryProbe()`
returning `true` grants permission to proceed normally (including the unguarded
`CLOSED` fast path without acquiring a lease or invoking the probe callback) and
is not proof that a probe ran; `getState()` defaults to `CLOSED` on absent
persistent state or typed load failure with no retained emergency state and is
not proof of backend health. A recovery-eligible request requires the additive
`CircuitBreakerProbeStoreInterface::acquireProbeLease()` capability with a
120-second lease (persistent via the shared store when healthy, or instance-local
during emergency/memory-only recovery or typed lease-acquisition failure); the
unchanged `CircuitBreakerStoreInterface` remains source-compatible. The first
healthy probe enters `HALF_OPEN` while remaining degraded (`false`); a second
healthy probe after 120 seconds closes the circuit, signals `CB_RECOVERED`, and
returns `true`. Failed probes restart or re-enter `OPEN` according to the
state-machine contract. Unrepresentable local probe-lease expiry (`now + 120`)
is refused explicitly with non-backend `RateLimiterException` before recording
an invalid local lease or invoking the probe callback; unrepresentable
fail-closed guard expiry (`now + 600`) is refused explicitly with non-backend
`RateLimiterException` before constructing/saving invalid transition state or
emitting/holding transition signals (after any earlier probe lease acquisition
and probe callback on a `HALF_OPEN` probe failure: on a direct/local path that
lease is not rolled back, while on a held `transactRequest()` path that
attempt's deferred overlay writes remain unsaved without rolling back prior
direct effects). The rolling re-entry guard has precedence over every circuit
state (including `CLOSED`), suppresses probing and normal backend evaluation
without consuming local fallback allowance, returns `max(1, remaining)` as
`Retry-After` (with `CRITICAL_RE_ENTRY_VIOLATION` in guard-denial result
metadata), and signals `CB_RE_ENTRY_VIOLATION` to `FailureSignalEmitterInterface`
at guard activation (following DEC-031 fenced saves, held-signal release on
confirmed successful return from `transactRequest()` or completed in-memory
recovery reruns — where pre-write rejection, callback abort, or conflict
exhaustion leaves held writes unsaved, while dropping a held batch does not
prove no persistent save occurred on a lost commit reply and no rollback is
promised for runtime errors after writes begin per DEC-051 — or direct non-held
emission where `enterOpen()` signals before `saveState()`, without promising
global cluster-wide exactly-once delivery).

---

## 9. Architectural Boundaries
This package maintains strict architectural boundaries:
- No coupling to HTTP frameworks
- No reliance on globals (`$_SERVER`, `$_COOKIE`)
- Contract, Command, and DTO boundaries
- The package supplies the optional official Redis persistence driver; consumers may provide custom infrastructure drivers for other backends

Composer autoload maps:
- `Maatify\RateLimiter\` → `src/`

---

## 10. Stability & Versioning Rules
- Any change to behavior requires:
  - version bump
  - changelog entry
  - updated tests aligned to the Decision Matrix
- Documents in `docs/` are part of the public contract
- Policies are stable identifiers and must not change without explicit versioning

---

**This document is authoritative.
Do not “simplify” this package by removing multi-signal logic, device awareness, bounded state rules, progressive blocking, caps, gates, and determinism.**
