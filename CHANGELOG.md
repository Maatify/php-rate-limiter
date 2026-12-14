# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.0.0-rc.4]

This undated section describes the release target `1.0.0-rc.4`. It claims neither its qualification nor its publication. Before publication, the exact commit must pass Full Applicable CI, Release Artifact Verification and the mandatory exact-SHA Strict Lead Acceptance (DEC-053, AI Collaboration §13.1.2), and the Owner must authorize the release separately. After publication, Published Artifact Verification checks the distributed package. Breaking pre-Stable boundaries and the absence of live migration are stated in the entries below.

### Fixed (#339, #334) — Policy threshold integrity and public configuration contracts

- **Official API Heavy disabled-level ceiling across the full legal score domain (D43).** `EvaluationPipeline::determineLevel()` and `EvaluationPipeline::normalizedWatchThresholds()` now exclude the official `ApiHeavyProtectionPolicy` disabled-level sentinels (`k2` L2/L3 and `k3` L3 when `getScoreThresholds()` is inherited from `ApiHeavyProtectionPolicy` and carries `PHP_INT_MAX`) consistently across read/precheck, update, and WATCH paths on both 64-bit and 32-bit PHP. At `score === PHP_INT_MAX`, the official preset now enforces K2 score/WATCH candidate max L1 (distinct from remapped LOW-confidence K3→K2 L2 persistence), K3 max L2, and K1 L3 without activating disabled levels, while enabled official thresholds configured at `PHP_INT_MAX` still fire and watch consistently. Subclasses of `ApiHeavyProtectionPolicy` that override `getScoreThresholds()` and custom `API_OVERUSE` policies retain their own declared thresholds (including real non-sentinel thresholds and explicit `PHP_INT_MAX` thresholds), preventing the #340 class-identity regression and preserving baseline custom WATCH behavior without changing public contracts, DTOs, cost/score limits, decay, or decision aggregation.
- **Public policy configuration and documentation alignment (D18).** Aligned DocBlocks in `ApiHeavyProtectionPolicy`, `BlockPolicyInterface`, `LoginProtectionPolicy`, `OtpProtectionPolicy`, and `EvaluationPipeline` and consumer/contract documentation in `docs/POLICIES.md`, `docs/DECISION_MATRIX.md`, `docs/KEY_STRATEGY.md`, `RATE_LIMITER_PACKAGE_REFERENCE.md`, and `docs/guides/USAGE_GUIDE.md` with current runtime contracts: documenting `ApiHeavyProtectionPolicy` scopes (K1/K2/K3), consumed keys (`k1`/`k2`/`k3`), defaults, partial overrides, registration-time validation, score-threshold scope, and D43 disabled-level semantics; documenting `getCapabilities()` opt-in semantics across the three official presets (`ApiHeavyProtectionPolicy`, `LoginProtectionPolicy`, `OtpProtectionPolicy`); documenting `BlockPolicyInterface::getFailureMode()` exact registration rules (`'FAIL_CLOSED'` / `'FAIL_OPEN'` and `API_OVERUSE` bounded-fallback requirement); documenting `LoginProtectionPolicy::getScoreThresholds()` K4/K5 scopes; completing the five-case `PolicyCapabilityEnum` inventory (including `ADMISSION_RESERVATION` opt-in constraints); separating context `accountId` presence from official `api_heavy_protection` K1/K2/K3-only enforcement and `API_OVERUSE` active-block/update filtering vs custom declared thresholds, normal pre-update `checkThresholds()` candidate evaluation, and effective delta-driven auxiliary marker behavior in `docs/KEY_STRATEGY.md` §5.3; clarifying Login known-device micro-cap strict boundary (`microCount > 8`, starting from the 9th failure) alongside immediate budget eligibility beyond the known-device account allowance and on missing-fingerprint failures, plus OTP Recovery Collision Guard prior-count/qualifying-device/candidate-vs-final-decision rules in `docs/POLICIES.md` and `docs/DECISION_MATRIX.md`; removing the unconditional `ALLOW` promise on `recordSuccess()` budget exclusion in `docs/DECISION_MATRIX.md` §§2.4.3 and 3.3.2; and aligning `docs/DECISION_MATRIX.md` §7.2 (opening, LOW-confidence K3→K2 L2 source-scope `K3` `l2` decay bullet, winning-class max effective `retryAfter` aggregation, and early effective active HARD block precedence) without altering Retry-After semantics.

### Fixed (#339, #334) — Circuit-breaker temporal integrity and recovery contract alignment

- **Local recovery lease and fail-closed guard native-range checks (D49).** `CircuitBreaker::acquireProbeLease()` (emergency/memory-only and typed `BackendFailureException` fallback paths) and `CircuitBreaker::openTransition()` now verify that computed absolute expiry timestamps (`$now + 120` for local probe leases and `$now + 600` for fail-closed guard activation) remain representable as native PHP integers, refusing unrepresentable local lease expiries explicitly with non-backend `RateLimiterException` before recording an invalid local lease or invoking the probe callback, and refusing unrepresentable fail-closed guard expiries explicitly with non-backend `RateLimiterException` before constructing/saving invalid transition state or emitting/holding transition signals (after any earlier probe lease acquisition and probe callback on a `HALF_OPEN` probe failure, without claiming rollback of earlier effects). Exact representable boundaries (`PHP_INT_MAX - 120` and `PHP_INT_MAX - 600`), active-lease suppression, exact expiry equality, non-activating re-entries, unguarded/guarded `CLOSED` fast paths, and locked durations/windows are preserved without saturating absolute expiries or altering concurrency/CAS contracts. Aligned `InMemoryCircuitBreakerStore` and the four standalone example circuit-breaker stores (`examples/basic-rate-limit.php`, `examples/infrastructure-failure.php`, `examples/operational-read.php`, `examples/simple-fixed-window.php`) to refuse unrepresentable probe-lease expiries with `RateLimiterException` rather than storing a float or returning success outside the native integer domain.
- **Circuit-breaker recovery semantic documentation alignment (D32).** Aligned DocBlocks and documentation in `CircuitBreaker`, `RateLimiterEngine`, `docs/FAILURE_SEMANTICS.md`, `docs/guides/USAGE_GUIDE.md`, and `RATE_LIMITER_PACKAGE_REFERENCE.md` with runtime semantics: clarifying that `attemptRecoveryProbe()` returning `true` grants breaker permission to proceed normally (whether via the unguarded `CLOSED` fast path or a leased `HALF_OPEN → CLOSED` probe, not proof a probe ran or a request completion guarantee), distinguishing persistent store state/leases from instance-local emergency state/leases, scoping `getState()` defaults on absent state or typed load failure, distinguishing pre- and post-recovery `FAIL_CLOSED` guard denial (`Retry-After` floored at 1s, no fallback allowance consumed) vs remaining degraded outcomes vs resuming normal evaluation, documenting D49 explicit representability refusal timing separately for local leases vs fail-closed guards (and direct/local vs held-overlay effects), keeping `CB_RE_ENTRY_VIOLATION` (emitted signal type) distinct from `CRITICAL_RE_ENTRY_VIOLATION` (guard-denial result metadata), and accurately stating DEC-015/DEC-031/DEC-041/DEC-051 signal invocation and catch boundaries (fenced CAS after `saveIfVersion()`, held-signal release on confirmed successful return or completed in-memory rerun with unknown-outcome drop semantics and buffer clearing before iteration, and direct non-held emission where `enterOpen()` signals before `saveState()`) without promising global cluster-wide exactly-once delivery.

### Fixed (#339, #334, #185) — Selected live budget-seed validation and Simple Throttling contract alignment

- **Selected live budget-seed count validation before mutation (D44).** `RedisFullCapabilityStore` (`BUDGET_SEED`, shared by `incrementBudgetWithSeed()`, `incrementBudgetWithSeedAt()`, and `incrementSimpleBudgetAt()`) now validates that a selected active seed carries a canonical non-negative `seed.count` (`ARGV[3]`) and a matching canonical non-negative native-integer-representable `seed.count + amount` (`ARGV[5]`) before any `DEL`/`HSET`/`EXPIRE` mutation on both direct and `transactRequest()` overlay paths, rejecting negative selected seeds (whether yielding a negative, zero, or positive sum) via a Redis server error reply (`malformed budget seed count`, propagated per DEC-018) while leaving absent keys absent and logically expired Current keys byte- and expiry-identical. Active Current priority (ignoring unused negative seeds), expired-seed fresh-epoch creation, valid zero/positive seeds, native `PHP_INT_MAX` overflow classification, DEC-014 reset-boundary precedence, and read-only Previous semantics are preserved without changing public signatures or DTO constructors.
- **Simple Throttling consume and rotation contract alignment (D29, D30).** Aligned `docs/SIMPLE_THROTTLING.md`, `RATE_LIMITER_PACKAGE_REFERENCE.md`, `BudgetSeedStoreInterface`, `CallerTimeBudgetSeedStoreInterface`, `SimpleRateLimiterInterface`, and `FixedWindowSimpleRateLimiter` DocBlocks with runtime behavior: scoping window/result arithmetic to normal completed consumes (with `retryAfter` using the request's sampled caller time), separating package-owned configuration/reset-boundary `RateLimiterException` failures from store/executor-level refusals (malformed persisted state during preflight or mutation, and `PHP_INT_MAX` counter overflow / invalid selected seed state refusing at the selected increment/seed operation before mutating its target counter state, propagating per DEC-018) and store-call `BackendFailureException` → typed `FAIL_CLOSED` (`remaining = 0`, `retryAfter = null`, `resetAt = null`), updating the §12 denial example to distinguish `FAIL_CLOSED` from normal quota denial, and aligning §8 rotation documentation with actual atomic mutation priority on both the seeded path and the normal fallback path (Current wins first, then selected active seed, then expired seed judged at the atomic seed mutation's own time authority — distinguishing the official `RedisFullCapabilityStore` internal `incrementSimpleBudgetAt()` path from custom-store public interfaces and per-primitive `CallerTimeBudgetSeedStoreInterface` vs `CallerTimeRateLimitStoreInterface` / store-clock mixed-capability stores) and `CallerTimeStore::enforcementBudget()`'s exact capability/time-authority dispatch order (`peekBudgetAt()` → `getBudgetAt()` → `peekBudget()` → `getBudget()`, noting that `OperationalReadOnlyStoreInterface` is required by `buildOperationalReader()` rather than `build()`).

### Fixed (#339, #334, #281, #185) — Redis request-overlay read completeness, strict delta validation, and binary-safe state transport

- **Incomplete live-load tracking across `pcall`-wrapped overlay reads (D67).** `RedisRequestOverlay` now tracks failed live-state loads (`__incompleteLoad`) around `__loadLive()` without altering native error propagation (including ACL refusals) when errors escape directly from Redis, emitting `{"incomplete":true}` instead of a partial delta when a `redis.pcall`-wrapped script (such as `CIRCUIT_READ` hitting an unsupported Redis type or ACL refusal) catches a live-load failure and returns a tagged reply. `RedisFullCapabilityStore::evalInRequest()` rejects that marker before importing any delta by raising an adapter-constructed non-backend `RateLimiterException` carrying the tagged error text (distinct from a genuine `Throwable` raised directly by the Host executor, which continues to propagate unchanged under DEC-018), records that first incomplete-overlay failure, blocks verify/retry/commit on normal callback return (even with zero held writes), and keeps DEC-051 backend/overlap/conflict-retry precedence and complete-read semantic errors unchanged.
- **Complete overlay envelope and delta validation before import (D68).** `RedisFullCapabilityStore::evalInRequest()` now requires an exact 2-element outer list `[deltaJson, innerResult]` (leaving inner values such as `null`/`false` to the command's parser after complete import), decodes `deltaJson` with `$associative = false` so non-empty JSON objects (including sequential numeric keys) and object-shaped pairs are rejected while empty `{}` and `[]` deltas remain valid, verifies that every entry is a 2-string pair whose key is declared in the step's `KEYS` and unique within that delta, and publishes all entries atomically (all-or-none) without exposing any prefix or altering prior trusted state on failure.
- **Binary-safe transport of arbitrary byte strings in request-overlay state (D104).** `RedisRequestOverlay` now encodes serialized key entries containing non-UTF-8 bytes into an ASCII hex transport wrapper carrying the dirty flag `d` and decodes them back to exact bytes on subsequent steps inside the same `transactRequest()` and at verify/commit. Arbitrary byte members (including `0xFF`, `0xC3`, `NUL`, valid UTF-8, and ASCII) now preserve direct/held parity for byte transport, operation results, stored state, and expiry (within the differential oracle's expiry tolerance) across single-step, multi-step resume, bounded snapshot, rotation, and dirty detection in `commitRequest()`, while an evaluation callback abort before sending commit leaves no partial held save in the overlay namespace (distinct from unknown commit-reply outcomes or post-write Redis errors), without changing physical keys, storage format, or public contracts.

### Fixed (#339, #334, #281, #185) — Redis circuit-breaker write validation and persisted-state CAS verification

- **Circuit-breaker write-path domain validation (D48).** `RedisFullCapabilityStore::save()` and `RedisFullCapabilityStore::saveIfVersion()` now enforce the same value domain as `decodeCircuitState()` locally in PHP after admitting request ownership (preserving DEC-041 `OverlappingRequestException` precedence for overlapping independent callers) and before any Redis command or deferred request mutation: `status` must be `'CLOSED'`, `'OPEN'`, or `'HALF_OPEN'`, and all scalar timestamps plus every element of `failures` and `reEntries` must be non-negative native PHP integers (`0` and `PHP_INT_MAX` accepted, preserving history order and valid representations). Invalid inputs raise an explicit non-backend `RateLimiterException` without mutating or staging storage.
- **Circuit-breaker CAS persisted-state validation before version comparison (D71).** `RedisFullCapabilityStore::saveIfVersion()` (`CIRCUIT_SAVE_IF_VERSION`) now distinguishes an absent Redis key from a persisted empty string (`""`) and validates any existing persisted JSON payload atomically in Lua before comparing raw version bytes or writing, matching the PHP reader's exact integer-token rules (rejecting float/scientific literals such as `1.0` and `1e0`) and native `PHP_INT_MAX` bounds on both 32-bit and 64-bit PHP. Absent keys write only when `$expectedVersion === ''`; valid states apply only on exact raw-byte match (returning `false` without mutating value or expiry on byte mismatch or disappeared key; inside an open `transactRequest()`, `true` means the write was accepted into the deferred held changes until request verification and commit); empty or malformed persisted payloads emit a Redis server error reply (`malformed circuit-breaker state`) before version comparison even when `$expectedVersion` is stale, preserving existing bytes and expiry. Under DEC-018, a server error reply propagates unchanged as whatever exception the Host `RedisCommandExecutorInterface` raises for server error replies (`RateLimiterException` through `RespRedisCommandExecutor`, or the client's own native exception through a native bridge). For raw non-binary replies: on a direct call, `binaryFlag()` rejects bare `false` and other non-`0`/`1` replies with `RateLimiterException` (D41) while `0`/`'0'` remains the legitimate mismatch reply; inside `transactRequest()`, a bare `false` in place of the outer overlay envelope is rejected by `evalInRequest()` before `binaryFlag()` and records an incomplete-overlay failure blocking commit (DEC-051), whereas an invalid inner CAS result after a valid complete overlay envelope is rejected by `binaryFlag()` after delta import without by itself blocking conditional commit if caught.

### Fixed (#339, #334, #281, #185) — Lifecycle state integrity, actual retained block reporting, canonical zero block expiry, and command-specific Redis reply validation

- **Lifecycle transition DTO invariant (D11).** `PunishmentLifecycleTransitionDTO::__construct()` now enforces all-present state when `$applied === true` and all-null state when `$applied === false`, rejecting all 14 partial/mismatched combinations with `\InvalidArgumentException` while preserving the public signature and JSON serialization shape for both valid states.
- **Persisted lifecycle generation and evidence validation (D39).** `RedisFullCapabilityStore` now distinguishes an absent `generation` hash field (legacy compatibility, preserving DEC-040 and Current-physical-then-logical selection) from a present-empty `generation` field (`""`) in `LIFECYCLE_READ`, rejecting it via Lua `redis.error_reply(...)` (when the Host `RedisCommandExecutorInterface` throws a native exception for that Redis server error it is rethrown unchanged under DEC-018 — preserving that thrown object's own information without guaranteeing the original Redis server error text was supplied in it; if an executor returns a bare `false` instead of throwing, the command-specific decoder rejects it with a non-backend `RateLimiterException` that cannot recover original server error text; neither outcome proves storage rollback). In `LIFECYCLE_MUTATE`, persisted `reentryGeneration` now requires a canonical positive integer (`validPositiveInteger`), rejecting signed or leading-zero representations (`-1`, `01`, `00`) before optimistic comparison or expired-source overwrite without mutating state or physical deadlines.
- **Canonical zero block expiry in lifecycle read and claim (D109).** `RedisFullCapabilityStore` Lua scripts `LIFECYCLE_READ` and `LIFECYCLE_CLAIM` now align inspected hard-block `expiresAt` validation with DEC-017, `BLOCK_VALIDATE`, `BLOCK_SET`, and `HARD_BLOCK` by accepting canonical `'0'` (treating a finite-TTL block hash carrying `expiresAt: "0"` as logically expired rather than malformed, without mutating state on read and allowing claim to proceed through the expired-block rule to create/record only the permitted Current-only claim marker), while retaining strict positive constraints on score `expiresAt`, `generation`, and lifecycle evidence fields and still rejecting negative, non-canonical, above-maximum, or persistent (`PTTL == -1`) block state.
- **Actual retained hard-block reporting (D40).** `RedisFullCapabilityStore::blockWithPunishmentLifecycleTrackingAt()` now derives and returns the actual persisted block level and exact decimal expiry (without passing retained expiries through Lua double precision) from the same atomic `HARD_BLOCK` primitive when a stronger or same-level-longer live Current hard block is retained without downgrade, without post-read or rewriting the retained block/TTL and while preserving DEC-029 P3 request decisions, stable lifecycle identity, and cycle/pause accounting. Native integer representability of the actual returned block expiry is checked before the first write on lifecycle publication (including 32-bit rejection of retained expiries above `PHP_INT_MAX`) without narrowing `blockWithCycleTracking()`.
- **Command-specific Redis reply decoding (D41).** `RedisFullCapabilityStore` now enforces exact binary (`0`/`'0'`, `1`/`'1'`), arity, list-shape, canonical-decimal, and deterministic request/reply contract validation (including claim success requiring a matchable 32-char lowercase hex `$lifecycleId` without pre-dispatch short-circuit, mutation rejecting applied `SOURCE_PREVIOUS` when `$previousKey === null`, create-from-empty exact expiry, publication inputs staying within Lua's `2^53 - 1` preflight domain without narrowing an unused 32-bit candidate when a stronger block is retained, native-overflow non-waiver on applied branches, backend decimal block-expiry maximum `9223372036854775`, Lua exact pause-retention bound `pauseUntil + pauseHistoryRetentionSeconds <= 9007199254740991`, cycle-threshold pause activation, and `newCycle` vs retained-block and Lua exact cycle-window (`now + cycleWindowSeconds <= 9007199254740991`) consistency) before DTO construction across circuit-breaker CAS (`saveIfVersion()`), probe lease (`acquireProbeLease()`), lifecycle claim (`claimPostPunishmentReentryAtMilliseconds()`), ordinary hard-block cycle (`blockWithCycleTracking()`), lifecycle read (`readGenerationBoundScoreStateAtMilliseconds()`), lifecycle mutation (`mutateGenerationBoundScoreAtMilliseconds()`), and lifecycle publication (`blockWithPunishmentLifecycleTrackingAt()`), raising an adapter-generated non-backend `RateLimiterException` instead of silent conflicts/misses or DTO `InvalidArgumentException` while preserving DEC-018 native representations: thrown native server exceptions, genuine `BackendFailureException`, and unknown executor throwables are rethrown unchanged (preserving the thrown object's own information without guaranteeing the original Redis server error text was supplied in it), whereas a bare `false` returned by an executor on these command-specific paths is rejected with non-backend `RateLimiterException` that cannot recover original server error text (neither outcome proves storage rollback; inside `transactRequest()`, a bare `false` at the outer overlay envelope is an incomplete-overlay failure while a malformed semantic reply after a complete overlay delta follows DEC-051).

### Fixed (#339, #334) — Exact account-budget epoch membership and cooldown remaining arithmetic

- **Cooldown remaining duration (D42).** `RateLimitOperationalReader` and `EvaluationPipeline::acquireBudgetCooldown()` now compute `max(0, updatedAt + cooldown_seconds - now)` without forming the overflowing intermediate sum `updatedAt + cooldown_seconds`. On `RateLimitOperationalReader`, when every input and the remaining duration fit a native PHP integer (such as `now = updatedAt = 2147483600` with `cooldown_seconds = 3600` on 32-bit PHP), `RateLimitOperationalBudgetDTO::$cooldownRemainingSeconds` stays an exact native `int` instead of overflowing to `float` and failing DTO construction with `TypeError`. In `EvaluationPipeline::acquireBudgetCooldown()`, the private Current/Previous `issued = false` branches (whose `retryAfter` is not consumed by the public result) now also return exact native `int` values, and on an eligible cooldown-acquisition path an existing future cooldown marker whose exact remaining duration exceeds native `int` (or a negative consumed timestamp under DEC-017) raises an explicit non-backend `RateLimiterException` in that attempt without issuing a new cooldown, saturating, or falling back (inside `transactRequest()`, final outward outcome follows DEC-051 verified-conflict/verification precedence). Expiry equality (`0`), non-negative clamp, and representable future-marker clock skew are preserved.
- **24-hour account-budget epoch membership (D105).** `BudgetTracker::isExceeded()` and `RateLimitOperationalReader` now evaluate 24-hour epoch membership as `$now < $epochStart || ($now - $epochStart) < 86400` without forming `$epochStart + 86400`, preventing 64-bit integer-to-float rounding from dropping an active budget at `PHP_INT_MAX` (`epochStart = PHP_INT_MAX - 86399`). Exact expiration at elapsed `86400`, future non-negative epochs, and epoch zero are preserved, and DEC-017 non-negative timestamp rejection is enforced in this arithmetic when `epochStart` and the clock timestamp are actually consumed (stores retain independent validation obligations).

### Fixed (#281; #303–#316; DEC-051, DEC-052) — Complete request saves, Redis ACL refusals before the first write, and isolation boundaries

- **Admission credentials (#303).** `AdmissionCredentialCodec::encode()` enforces the `MAX_LENGTH = 4096` limit on the full signed token. An oversized token throws `RateLimiterException` with a fixed message that exposes no claims or secrets. Claim strings must be JSON-encodable UTF-8; a serialization failure throws `\JsonException`.
- **Direct operations check the Redis ACL before the first write (#304, #312, #313, #314, #316).** On Redis 7+, the direct (non-request) operations below read and validate their required state first, then derive their actual ordered write plan. They check every planned command with `redis.acl_check_cmd` and execute that same plan:
  - admission reservation `reserveAdmission()` and outcome `applyAdmissionOutcome()`, alongside the existing `claimAdmissionPermitWithOutcome()`;
  - the non-rotating `addDistinctBounded*` snapshot, `addDeviceCapPairAt()`, `commitBoundedObservationGroup()` and `commitDeviceCapPlans()`;
  - hard-block publication: `blockWithCycleTracking()` and `blockWithPunishmentLifecycleTrackingAt()`;
  - DISTINCT/WATCH correlation mutations and their rotated variants;
  - the direct state mutations: score increment, snapshot-fenced write, replace/set, budget increment/seed, block set, probe lease, and lifecycle mutate/claim.
- **How an actual-write-plan refusal looks.** When this preflight finds a planned write command the account may not run, the operation answers a native `NOPERM <operation>: the account may not run <COMMAND> (plan step <n> of <m>)` server error before any write or expiry change. It names only the command and its position, never a key or a value. It is not a `BackendFailureException`, so it causes no retry, failure signal, circuit report or fallback consumption. It reaches the Host as the executor raises server errors (DEC-018).
  - Other ACL refusals keep their earlier behavior: a refused `EVAL` or key pattern still fails at `EVAL` (`NOPERM`), and a refused read fails inside Lua (`ERR`). These carry no plan position.
  - Only the **write** commands of the branch actually taken need permission. `EVAL`, key access and the read commands an operation uses are still required. `docs/FAILURE_SEMANTICS.md` documents each operation's contract, and §2.8 lists what each admission operation needs.
  - `applyAdmissionOutcome()` is not idempotent.
  - Inside `transactRequest()`, an operation the request holds back skips this direct check, and DEC-042 checks the final request save instead. `claimAdmissionPermitWithOutcome()` is never held back: it runs as its own atomic command, with its own preflight, even during a request, and its committed effects remain when the evaluation after it is rejected or recalculated (DEC-036, DEC-051 item 9).
  - This is not a rollback for other Redis runtime errors. The DEC-043 cleanup of created keys after a non-ACL expiry error keeps its bounded scope.
- **Returned native fields (#316).** Score replacement checks the previous value and `updatedAt` it returns against the calling PHP worker's native integer range, and an active Current budget increment checks the returned `epochStart` the same way. Both checks run before any write. An unrepresentable field raises the existing `RateLimiterException` (`Malformed score value.`, `Malformed score updatedAt.` or `Malformed budget epochStart.`) without writing. These messages do not mean that valid Redis data is corrupt. No clamping, DTO widening or fallback is introduced, and the refusal itself causes no retry. In a held request the refused operation contributes no mutation. A proven conflict keeps the existing bounded re-evaluation, and a callback that catches the refusal and continues can still save its other valid held work.
- **Complete request saves (#308, #310; DEC-051, superseding DEC-037).** `transactRequest()` saves only when every read the evaluation needed is provable and unchanged.
  - Catching an overlay step's error no longer lets the request save its other changes when that step left its reads unprovable. Unless a backend failure was observed (next item), a normal callback return throws that first error, without verification, retry or save.
  - A backend failure that the transaction recorded during the evaluation prevents verification, re-evaluation and the save, even when the callback catches it. A normal return throws the first recorded backend failure, and a later callback error is thrown unchanged. A connection failure handled by `isHealthy()` (`PING`) is not recorded by the transaction and keeps its failed-health-check meaning.
  - Without such a failure, a thrown callback error permits the bounded re-evaluation only when verification proves a conflict in trusted held state. When verification is reached, only the integer or string `0` proves a conflict and only `1` or `'1'` means unchanged. Any other reply, including booleans and floats, throws `RateLimiterException('Malformed request verify response.')` without retry. An executor error during verification propagates unchanged and takes precedence over the callback error.
  - The unknown outcome after a lost save reply is unchanged, and no rollback is promised for other Redis errors. `docs/FAILURE_SEMANTICS.md` §2.6.1 states the full precedence.
- **Request save plan validation (#311).** Before its first write, the request save validates the whole held plan. Sorted-set scores must be full decimal or scientific values or explicit infinities; NaN, overflow and underflow to zero are refused. Every hash field must appear exactly once. A refusal is the existing `request commit: malformed plan for <key>` server error with nothing written. It is not a conflict or a backend failure.
- **Isolation and ownership (#306, #307).**
  - A cloned root `RedisFullCapabilityStore` is an independent store: it does not inherit the original's E1 view, active request state, observed backend failure or request-bound admission helpers. A cloned E1 view stays bound to its root. Sharing one executor does not make two stores one transaction.
  - While a Host provider lookup runs on an owned resource, re-entry through any other resource of the same owner is refused (DEC-041) until the lookup ends.
- **Pending-permit release (#305).** When the previous outer key secret derives the same pending-permit key as the current one (for example, identical secrets), an accepted outcome now releases the slot once instead of failing on a duplicate key.
- **WATCH identity (#315, DEC-052).** `incrementWatchFlagAcrossRotation()` with byte-identical Current and Previous keys performs exactly one ordinary WATCH increment, with the same caller time for the caller-time variant. It no longer counts the key twice; before, an active count of 1 became 2 but returned 3. Distinct keys keep the read-only Previous rotation contract.
- **Documentation corrections (#305).** The Package Reference, `docs/KEY_STRATEGY.md`, `docs/DEVICE_FINGERPRINT.md`, `docs/POLICIES.md` and `docs/DECISION_MATRIX.md` now state the U/P lane key families, permit settlement under a closed fence, the previous generation of the K5 material and the status of #97/#100/#106 accurately. No runtime change.
- Test-only (#308, #309): an E1/V1 parity test no longer compares an expiry derived from a live clock. No runtime change.

### Documentation (DEC-053) — Consumer-first library quality and release integrity

- Recorded DEC-053, the project's quality and release-integrity principle. It is not a runtime feature and does not change the license: `LICENSE` stays the Maatify Proprietary License and `composer.json` stays `proprietary`.

### Changed (#284, #281, DEC-048, DEC-049, DEC-050) — Breaking: Admission canonical `a1` framing, trust domain, durable revocation/config state, v2 credentials/permits, and closed-fence settlement (G3)

- Added explicit optional trailing `admissionTrustDomain` and `#[\SensitiveParameter] admissionStateSecret` (minimum 32 bytes, `RateLimiterConfig::MIN_ADMISSION_STATE_SECRET_BYTES`) to `RateLimiterConfig`, required **only** when a policy declaring `PolicyCapabilityEnum::ADMISSION_RESERVATION` is registered. Non-opted consumers require zero Admission configuration and retain identical keys and behavior. Added unified `AdmissionCredentialCodec::fromConfig(RateLimiterConfig)` so the Host issuer and `RateLimiterBuilder` derive the exact same trust cohort from one `RateLimiterConfig`.
- Replaced NUL-delimited Admission preimages (`A1`) and shared fence/epoch physical keys (`A2`) with canonical checked `u32be` length-prefixed framing (`AdmissionKeyDeriver`, `KeyPreimageFraming::encodeTuple()`), a closed 12-purpose scope/member registry (`AdmissionScopePurpose`), explicit physical Redis layout `:adm:a1:*`, framed two-field physical wrappers for scope/pending/config keys in `RedisAdmissionOperations`, and strictly separated `:adm:a1:fence:` vs `:adm:a1:epoch:` families backed by `readAdmissionFence`/`bumpAdmissionFence` and single-key `readBindingEpoch`/`bumpBindingEpoch` on `AdmissionReservationStoreInterface` (with overflow checked before the first write on both 32-bit and 64-bit PHP).
- Moved account-wide `binding_epoch` (`A3`, `DEC-048` D4) and shared admission configuration `pcfg` (`DEC-049`, superseding `DEC-038`; `previousKey` removed from `AdmissionSharedConfigDTO`) onto the durable `admissionStateSecret`, ensuring revocations and registered pending-permit limits survive arbitrary outer `keySecret` rotations without intermediate requests, bumps, or reservations. Fleet fence remains outer-keyed (`current` else `previous`).
- Upgraded `AdmissionCredentialCodec` to `v = 2` only (unconditionally rejecting legacy `v = 1` credentials and permits), binding credentials to `(cohort, env, trustDomain)` with explicit `account` + `subject` verification (`AdmissionCredentialDTO::$account`, `AdmissionCredentialVerdictEnum::WRONG_ACCOUNT`) and binding permits (`<= 512` bytes) via a keyed `permitContextCommitment` (`ctx`) and opaque derived `permitRecordId` (`a1.permit.<64hex>`) verified before any store claim or scoring, removing the `NO_SUBJECT = '-'` sentinel and eliminating raw identity storage in permit hashes.
- Under `DEC-050` (D7, superseding `DEC-027`), explicit permit-bearing outcomes of a healthy opted policy continue to settle through permit verification/claim even after the fleet fence closes (so a valid outstanding permit settles once, and only before `D` (30 s), while invalid/v1/foreign permits return `permit_*` and never score in S0); `checkOnly` and permit-less outcomes under a closed fence remain on S0.
- Preserved E1 account bytes (`e1:`, `DEC-046`), non-account `f1` bytes (`v1:`, `DEC-047`), simple fixed-window bytes (`v1:budget`), `LocalFallbackLimiter`, `DeviceIdentityResolver` / `FingerprintHasher`, admission budget constants, and atomic claim/request-overlay/ownership/ACL/expiry guarantees. Added runnable example `examples/admission-hardening.php` and extended `consumer-verification/verify.php` (CVH-7).
- Breaking pre-Stable boundary: Admission storage (`:adm:a1:*`) and `v = 2` tokens start a fresh isolated scope; mixed pre-G3/post-G3 workers, live rollback, cross-version tokens, live migration, dual-read/dual-write, Redis data deletion, re-issuing from legacy claims, and reusing `admissionStateSecret` after persistence loss are unsupported.

### Changed (#284, #281, DEC-047) — Breaking: Canonical `f1` framing for non-account keys and checked `u32be` bounds (G2)

- Replaced colon-delimited preimages for K1–K3, correlation (`device_cap_ip`, `device_cap_account`, `churn`, `dilution`, distributed account devices/occurrences, watches, bridges, and confirmations), and adaptive IPv6 keys with checked `u32be` length-prefixed framing (`maatify.rate-limiter.non-account.f1\x00`), a closed 33-purpose internal registry (`NonAccountScopePurpose`), and a dedicated HMAC subkey domain (`maatify.rate-limiter.key-domain.non-account.f1`) under the existing physical `v1` root layout. Writer and operational reader share one immutable internal derivation implementation for K1–K3.
- Introduced shared checked `u32be` framing (`KeyPreimageFraming`) rejecting lengths and tuple counts outside `0..4294967295` before `pack('N')`/HMAC on 64-bit and 32-bit PHP, reused across E1 (`DEC-046`), non-account `f1`, and consolidated simple fixed-window writer/reader derivation (`SimpleFixedWindowKeyDeriver`).
- Preserved E1 account bytes (`e1:`), simple fixed-window bytes (`v1:budget`), single-field `credential_spray:subject:v1:` and fixed K1/watch wrappers, `LocalFallbackLimiter` (`DEC-011`/`DEC-015`), `DeviceIdentityResolver` / `FingerprintHasher`, policy thresholds, TTLs, caps, and Current/Previous rotation semantics.
- Breaking pre-Stable boundary: affected non-account families and K1-dependent credential-spray wrappers/watches start a fresh isolated traffic space; existing traffic loses visibility of prior state in those families until old TTLs expire. Mixed workers, live rollback, cross-format block preservation, migration/dual-read/write layers, and Redis data deletion are unsupported. Admission framing (`A1`–`A3`) and epoch/cohort are covered by the G3 entry above.

### Changed (#284, DEC-046) — Breaking: E1-only account composition

- Removed V2 account derivation, KeyScopeEncodingEnum, withKeyScopeEncoding and injected derivation strategies. Existing E1 bytes/vectors, root plain-string methods, Set B/C scope, secret/material rotation and Redis request/ownership/ACL/expiry contracts remain.
- Closed Pipeline composition: BudgetTracker/Gate use the exact validated account views; EphemeralBucket uses the root. Advanced callers provide evaluation/budget/nullable Gate/nullable Bucket clocks explicitly. Reader composition requires no unused correlation/mutation capability. Custom adapter semantics need conformance evidence.
- Existing V2 traffic loses visibility of account blocks/scores/budgets/history and derivative identities on transfer. This is not a live migration, mixed-worker or rollback facility. Start new isolated traffic after capability/ACL setup. No Redis state or historical evidence is deleted. G2/G3 framing and epoch/cohort work are covered by the separate entries above.

Historical opt-in implementation/acceptance remains recorded under DEC-044 and KEY_SCOPE_ENCODING_E1 §12; it does not qualify G1.

### Fixed (#286) — Validate the intent of a command carrying an admission permit

- `RateLimitCommand` accepts a non-blank `permit` only for a success or failure outcome. Constructing a regular command or a pre-check with a permit throws `RateLimiterException`.

### Fixed (#287) — A request commit never rewrites an inherited Redis expiry (DEC-045)

- `transactRequest()` read a key's physical expiry through Lua, which holds integers exactly only below 2^53. A save over a key with an expiry at or above 2^53 milliseconds wrote it up to hundreds of milliseconds off, and a rival that changed only that expiry went unnoticed. A request that writes is now refused (`request commit: … expiry beyond the exactly readable range …`) before its first write when any key it read has such an expiry, after the fingerprint comparison, so a changed state is still a conflict first and the request is evaluated again, and before the write plan is validated. Reads (DEC-040), a request that writes nothing, expiries below 2^53 ms and keys without an expiry are unchanged; the ACL check of the write plan (DEC-042) is unchanged. A direct `incrementAt()` can create an expiry above the range on a 64-bit build (policy durations never do).

### Fixed (#285) — Local fallback `Retry-After` stays exact on PHP 32-bit

- The local fallback no longer forms the end instant of a fixed window. A window that ends beyond `PHP_INT_MAX` (for example a 600-second window at `2147483647` on a 32-bit build) turned the end into a float, so the evaluation failed with a `TypeError` instead of returning `Retry-After`. Each counter now keeps the instant it was created and the seconds that were left in its window then, so neither window bound is formed (this also covers a window that starts below the 32-bit `int` minimum) and `Retry-After` and cleanup always follow the counter's own window, exactly as before. The remaining time is an exact integer on both integer widths (353 seconds in that example). Counter cleanup, new windows at the limit, the largest wait among rejecting rules and the single charge per evaluation are unchanged; 64-bit results are identical.

### Fixed (#283) — Local fallback never allows a request that no rule applied to (DEC-011, DEC-015)

- A degraded or fail-open evaluation now grants the local fallback allowance only after at least one rule of the policy's fallback configuration has been applied to the request context. When none applies (for example an `ACCOUNT`-only configuration and a request without an account) the existing conservative windowless refusal is returned (`HARD_BLOCK`, level 2, `retryAfter` 60) and no fallback counter is consumed; before, that request was allowed. Policies with an applicable rule, the official presets and their values, the `Retry-After` of an exhausted allowance and the single charge per final answer are unchanged.

### Fixed — One clock sample per simple fixed-window consume

- `consume()` uses the same caller time when resolving and validating the
  window, writing through a caller-time store, and calculating `retryAfter`.
  The fixed reset boundary is checked against the time used for a new window.

### Changed (#270, DEC-043) — Direct Redis expiry errors distinguish missing permissions

- A direct expiry command refused by Redis ACL now returns `NOPERM` when the
  ACL check is available. Genuine range failures keep `expiry not representable`.
  Hosts matching expiry errors should match the `NOPERM` code for permission
  refusals.

### Fixed (#282) — Direct outcome settlement: ACL preflight of the actual write plan (DEC-036)

- The direct outcome settlement (`claimAdmissionPermitWithOutcome()`) no longer leaves the permit `CLAIMED` or a scope half-written when the Redis account may not run one of its write commands. Before the first write it derives its actual write plan and checks the whole of it with `redis.acl_check_cmd`; a refusal is a `NOPERM admission outcome settlement: …` error reply naming the command and plan position (no key, value or permit id), the permit stays `ISSUED`, and keys, values and absolute expiries are unchanged. Success, failure, duplicate, conflict, late and timeout behaviour are unchanged. Hosts must grant the write commands of the plan their outcomes use (see `docs/FAILURE_SEMANTICS.md` §2.8).

### Fixed (#261) — Request save: ACL preflight of the actual write plan (DEC-042)
- The request save no longer leaves a partial state when the Redis account may not run one of the write commands of the save. Before the first write, `commit` derives its actual write plan (commands, keys, arguments, order, batches and expiry branch) and checks the whole of it with `redis.acl_check_cmd` (Redis 7.0, the existing minimum of this path); a refused command raises a `NOPERM request commit: the account may not run <COMMAND> (plan step <n> of <m>)` error reply with nothing written, deleted or re-expired. Before this change a refused `SET`, `HSET`, `SADD`, `ZADD` or `PEXPIREAT` (not `DEL`) left earlier keys written and the refused key deleted or rewritten without an expiry.
- The refusal is a server error reply, not a `BackendFailureException`: no failure signal, circuit report or fallback consumption, and no re-evaluation because of it. A real conflict still recalculates first. No change to `EVAL`, the public interfaces, the defaults or the supported Redis versions. The Host permissions the save needs are documented in `docs/FAILURE_SEMANTICS.md` §2.7.

### Added (#260) — Exclusive request ownership and explicit refusal of overlapping calls (DEC-041)
- A runtime graph and the store objects it is built on now serve one independent call at a time. An independent call that begins while another is in flight on the same graph, or on a store, request clock or circuit breaker shared with another graph, throws `OverlappingRequestException` (a `RateLimiterException`) before it reads a clock, touches the breaker, sends a command or changes what the call in flight holds. Before this change such a call was silently held in the other call's request (answered before it was saved and lost if the other call was rejected), used its Host clock reading, shared its backend-failure flag and could release its recovery signals; none of that is possible now.
- Ownership is per resource object in an internal coordinator, acquired all-or-none (a provider-free reservation first, then the execution-context lookup) at every public entry (`limit()`, `consume()`, `claimPostPunishmentReentry()`, the admission controls, the operational readers) and for every direct `RedisFullCapabilityStore` capability, the outcome claim and the health check included. Legitimate nesting inside one call is unchanged (one commit, one clock reading); the `RequestAtomicStoreInterface` nested-call sentence now says that only a call from the owner's execution context with no Host crossing open joins the request.
- New, all optional: `Maatify\RateLimiter\Contract\ExecutionContextProviderInterface`, `RateLimiterBuilder::withExecutionContextProvider()` and a trailing optional `?ExecutionContextProviderInterface $executionContext` argument of `RedisFullCapabilityStore`. PHP Fibers need none of them. Graphs that own their store, clock and breaker are unaffected and remain independent callers of the same Redis. A Host that overlapped calls on one graph or store must use one graph per concurrent context. See the usage guide ("Concurrency, Sharing and Schedulers") for the declared limits.

- Corrections after review (#260): policy getters evaluated inside a call (`BlockPolicyInterface`, `SimpleThrottlePolicyInterface` and the extended contracts), the store's own clock, the readers' clock and device resolver are Host crossings, so a library call made from them on the same stack is refused; `RedisFullCapabilityStore`'s clock-reading wrappers and `save()` admit the call before the clock or the held state is read; a failed `buildOperationalReader()` leaves no provider binding of its own; the resource inventory trusts only package-declared `ownedResources()` and registers any other object, including a Host store with a method of that name, by identity.

- Second correction after review (#260): a failed `build()` or `buildOperationalReader()` no longer unbinds a store that a graph built meanwhile from Host code is using (bindings are counted; the last build standing on a binding is the one whose rollback undoes it); a graph assembled by hand over a raw Host clock is protected like a Builder graph (the package classes wrap a raw clock one-to-one in an internal pass-through, so a library call made from the clock on the same stack is refused). No public method, interface or constructor parameter was added.

- Third correction after review (#260): the provider binding of a failed build is decided per binding generation, not by a counter that follows the resource. An entry class that Host code builds from inside a build stands on the binding it adopts; a failed build that replaced a vacated binding returns it to the vacated state; and a direct call that is active during the rollback keeps its domain until its last release, when the overdue rollback happens. No public method, interface or constructor parameter was added.

- Fourth correction after review (#260): the hold an entry class takes on a binding names its resource only weakly and releases itself when the entry is gone, so an entry that died never pins a binding and the registry never keeps a store alive through an entry that points back at it; no build state is shared between execution contexts. Each entry class records the hold it took on a binding against its own object and a failed build releases the holds of the entry classes it constructed itself, so a build suspended in a policy getter, a Builder run from a getter of another build, or builds interleaved by any scheduler (Fibers, coroutines of an extension, a provider-defined scheduler) no longer change a rollback; and the registry no longer chains older binding records, so a long-lived worker that rebinds one store repeatedly keeps one record per store. No public method, interface or constructor parameter was added.

- Fifth correction after review (#339, D66/D78): `RateLimiterBuilder::build()` and `RateLimiterBuilder::buildOperationalReader()` now run per-build adoption release and binding-ledger rollback from a completion-flagged `finally` block (marking completion only after the composite object is constructed), so destroying a suspended `Fiber` inside a policy getter rolls back unbound or vacated bindings and defers rollback for active direct calls just like a thrown failure (distinct from active-call release, with no timeout release or new scheduler support). `RateLimiterBuilder::buildOperationalReader()` also constructs `DecayCalculator` once before `bindGraph()`, includes its reported package-owned clock resource(s) in the binding union, and passes that same instance to `RateLimitOperationalReader`, which includes the calculator's reported package-owned clock resources in its adopted/acquired resource set for both Builder and hand-assembled readers — while operational readers continue to retain the raw observation clock directly with store-marked `hostNow()` crossings (a raw Host clock is not added by clock role alone; sample count and time authority are unchanged). No public method, interface or constructor parameter was added.

### Fixed (#259) — Local fallback allowance consumed once per public call during a circuit recovery
- The recovery evaluation charged the process-local fallback counters on every evaluation of the call, and a Redis conflict at the save of the recovery step, a failed save repeated in the process, or the retries up to the bound repeat that evaluation (one conflict consumed 2 units, a call that exhausted its retries up to 32, against an allowance of 3 per account in 600 s). The call is now charged once, with its final answer, after the evaluation has ended; a call answered by the concurrency block or by a normal evaluation consumes none. Dimensions, the 4096 population bound, the overflow bucket, `retryAfter` and the failure provenance are unchanged.

### Fixed (#258) — Outcome claim of an admission policy while the circuit recovers
- During a circuit recovery the outcome claim (`CLAIM_WITH_OUTCOME`) was held back with the recovery step, so an evaluation rejected after it left the permit `ISSUED`, and a recalculation after a Redis conflict could claim twice. The claim is now its own command in every circuit state (DEC-036, DEC-037 item 7); the probe lease and the state change are still saved with the request: not by a rejected evaluation, not by an attempt abandoned for a Redis conflict, and by the final evaluation that completes. A Host that retried a rejected outcome with the same permit during a recovery now receives `permit_duplicate`.

### Added (#206) — Optional pending-permit limit on the proven admission lane
- `RateLimiterBuilder::withProvenPendingPermitLimit(int $limit)` bounds the proven-lane permits one source holds between
  reservation and outcome (or the 30 s deadline). The surplus is refused with the cause `source_pending_permits`. Success and
  failure outcomes release the slot once; expiry releases it without an outcome. The limit is independent of the recorded-failure
  sets. The supported range is 1 to 9007199254740991 (2^53 − 1; on 32-bit PHP the `int` argument reaches only `PHP_INT_MAX`); other values are rejected by the method. Without the call there is no
  limit and behaviour is unchanged. The package supplies no default.
- A slot reserved before a key-secret rotation is freed by the outcome recorded after it, in the atomic claim of DEC-036; a replay frees no second slot.
- Shared configuration (DEC-038): every worker of a budget group on one Redis holds the same limit, "no limit" included.
  A worker whose value differs raises `AdmissionConfigurationException` before reserving; the value changes only through
  `AdmissionSharedConfigControlInterface::rebindAdmissionSharedConfig()`. `build()` refuses a limit on a store that cannot hold it.
  The change procedure (pause, isolate, wait for permits issued under "no limit", rebind, resume) and when the limit starts to bound
  the real pending count are in the usage guide and DEC-038.

### Fixed (#213) — Redis Admission arithmetic on 32-bit PHP
- The account-bucket bound `capacity × take cost ≤ 2^53 − 1` no longer divides the `2^53 − 1` literal with `intdiv()`. On 32-bit PHP that
  literal is a `float`, so every reservation with a bucket scope raised a `TypeError`. The bound is now decided exactly on both widths
  and a request outside it is still rejected with `RateLimiterException` before any Redis command. 64-bit behaviour is unchanged.
- A Redis integer reply that a native `int` cannot hold (a 64-bit value on 32-bit PHP) is rejected as malformed instead of being
  saturated by a cast.
- `AdmissionRuntime::reserve()` rejects a permit deadline `now + D` that overflows a native `int` with `RateLimiterException`, not a `TypeError`.
- `scripts/ci/run-phpunit-32bit.sh` runs PHPUnit on an actual 32-bit PHP (`PHP_INT_SIZE === 4`, `linux/386`) against an isolated Redis;
  CI runs the `php32` test group there (bucket reservation and settlement, the exact bucket bound, the shared configuration at the
  highest native Builder limit, native-integer replies and permit deadline).
- The millisecond caller-time limitation noted when this fix was made is addressed by #215 below.

### Fixed (#215) — Caller time in milliseconds on 32-bit PHP (K4, K4P and the rotation bridge)
- The runtime no longer builds the caller's time with `(int) $now->format('Uv')`. On 32-bit PHP that cast saturated a current epoch
  millisecond value at `PHP_INT_MAX` without an error, so the K4/K4P generation-bound score path and the correlation-rotation bridge
  judged a frozen clock (`ALLOW, ALLOW, ALLOW, ALLOW` where 64-bit gives `ALLOW, SOFT_BLOCK, HARD_BLOCK, HARD_BLOCK`).
- Added (additive, optional; DEC-039): `CallerTimeDecimalMillisecondsCorrelationRotationStoreInterface`,
  `CallerTimeDecimalMillisecondsBoundedCorrelationRotationStoreInterface`,
  `CallerTimeDecimalMillisecondsBoundedCorrelationSnapshotRotationStoreInterface` and
  `CallerTimeDecimalMillisecondsPunishmentLifecycleStoreInterface`. Each adds the same operation under a separately named method
  (`…AtMilliseconds`) that takes the time as a canonical decimal string (0 to 9007199254740991). No existing interface, method or
  signature changes.
- The runtime prefers the decimal method. A store that implements only the existing caller-time interface is called exactly as before
  when the value fits a native integer (always, on 64-bit PHP); on 32-bit PHP, when it does not, `RateLimiterException` is raised
  before the store is called, instead of a truncated or substituted clock. A store with its own clock is unchanged.
- `RedisFullCapabilityStore` implements the four interfaces; its existing methods, and the methods that use the store's own clock, now
  pass the exact value. Custom stores that support 32-bit PHP should implement the decimal capability (see the usage guide).
- `scripts/ci/run-phpunit-32bit.sh --group php32` (job `php-32bit`) now also runs the K4, K4P and rotation regressions through the
  public Builder on an actual 32-bit PHP and an isolated Redis.

### Fixed (#217) — Request retry budget on 32-bit PHP (DEC-037; subsequently superseded by DEC-051 for request-save/incomplete-overlay semantics)
- `RedisFullCapabilityStore::transactRequest()` saved the first-conflict monotonic sample as `(int) hrtime(true)` and subtracted it from a
  later uncast sample. Where `PHP_INT_SIZE` is 4, `hrtime(true)` is a float of about 7 × 10^14 ns after eight days of uptime and the cast
  wraps it (measured: `-1152606418` for `693610295893806`), so the elapsed time was meaningless: the budget looked spent at once (retries
  ended after the guaranteed second evaluation) or never. The sample is now kept as `hrtime()` returns it. The monotonic clock, the
  first-conflict origin, the guaranteed second evaluation, the 32-evaluation ceiling, the budget, the atomic commit and the classified
  `RateLimitConcurrencyException` are unchanged; 64-bit behaviour is unchanged.
- New regression `RequestRetryBudgetRedisTest` (groups `integration` and `php32`, so the `php-32bit` job keeps it) covers both conflict
  paths through the store entry point and the public builder: a commit whose state comparison fails, and an evaluation error over state
  that changed before the error was returned.

### Changed (#220, DEC-034, DEC-035) — Sliding admission budgets and permit timing are the active decisions
- The Owner accepted the measured sliding-window trade-off on #220 (co-located office replay: legitimate refusals 26/61 where fixed windows gave 21/61, capped attacker reach 40 where they gave 72). DEC-034 and DEC-035 are `ACTIVE` and supersede DEC-025 and DEC-028 in full (Decision Governance §9); DEC-025 and DEC-028 are `SUPERSEDED`, with their text and rationale kept. DEC-033 keeps its authority over the sliding mechanism, and the optional pending-permit limit of DEC-038 remains the one Host-set admission bound.
- No behaviour change: every numeric budget and the permit timing (`D` 30 s, `G` 600 s) are unchanged, and the PHP token stream of the changed source files is identical. References to DEC-025 and DEC-028 as the current authority in the package reference, the usage guide, `POLICIES.md`, `DECISION_MATRIX.md`, `KEY_STRATEGY.md`, `DEVICE_FINGERPRINT.md`, `README.md` and the source comments now name DEC-034 and DEC-035; historical records, investigations and changelog entries keep their historical references. The current documents state that the replay figures are measured trade-offs, not production guarantees.

### Documentation (#221) — Public store contracts
- `RequestAtomicStoreInterface::transactRequest()` now states the DEC-037 contract at the interface (historical at #221; subsequently superseded by DEC-051 for complete-read-set / incomplete-overlay semantics): held-back writes, an all-or-none save over unchanged read state, a repeatable evaluation run again after a conflict, a bounded recalculation that ends in `RateLimitConcurrencyException` with nothing saved, an error over current state thrown unchanged, and an error over changed state that an implementation may retry. A `BackendFailureException` leaves nothing saved when raised before the save is applied, but raised while awaiting the save's reply the save may have been applied in full (unknown outcome, never partial). The 32-evaluation, 16 ms and `requestRetryBudgetMilliseconds` limits are documented as those of `RedisFullCapabilityStore`.
- DEC-039's rationale for separately named decimal-millisecond methods no longer conflates an implementation widening its own parameter (allowed by PHP) with widening the published interface (which breaks existing int-only implementations). The decision is unchanged.
- The six decimal-millisecond methods reference the contracts they extend and document the validation failure raised before any backend command; the package reference lists them with their input domain, together with `RequestAtomicStoreInterface`, the nine caller-time mirrors, the shared admission configuration types and `KnownDeviceAccountAllowancePolicyInterface`.
- The admission store methods (`reserveAdmission`, `applyAdmissionOutcome`, the binding epoch pair, `claimAdmissionPermit`, `claimAdmissionPermitWithOutcome`) and `AdmissionPermitClaimEnum` document their semantics. No behaviour change.
- Five DocBlocks that had been separated from their declaration by a later insertion are attached again: `EvaluationPipeline::process()` (which also states the DEC-037 request-atomic path), `AdmissionRuntime::fenceOpen()`, `CircuitBreaker::reportFailure()` and `reportSuccess()`, and the `CIRCUIT_READ` script constant. Comments only; the PHP token stream of every changed file is identical to `main`.

### Documentation (#185)
- Clarified DEC-032 Operational Read authority, effective score, and the scope of request atomicity under DEC-036 and DEC-037.
- Recorded DEC-034 and DEC-035 as proposals. DEC-025 and DEC-028 remain active pending explicit activation.

### Changed (#185, F-185-36) — Atomic admission outcome recording
- The opt-in admission runtime claims a permit and applies its admission outcome in one store
  operation. `RateLimiterBuilder::build()` requires the additive
  `AtomicAdmissionPermitStoreInterface` for opted-in policies. `RedisFullCapabilityStore` provides it.
- The score pipeline runs after the admission outcome commits. A duplicate outcome does not replay
  that pipeline. The [failure semantics](docs/FAILURE_SEMANTICS.md#45-admission-reservation-policies-dec-015-dec-024-dec-033)
  and the [usage guide](docs/guides/USAGE_GUIDE.md) describe the three interruption cases.

### Fixed (#185, F-185-38) — Canonical source for IPv4-mapped IPv6
- IPv4-mapped IPv6 and its embedded IPv4 address now share source state across enforcement, admission, local fallback,
  and Operational Read. Mapped addresses stay outside adaptive IPv6 aggregation.

### Fixed (#185, F-185-39) — Redis Lua validation of missing metadata
- Lua validators in `RedisFullCapabilityStore` check that a value is a string before applying string operations.
  When Redis returns a non-string value for missing metadata, the affected operations report a classified
  malformed-state error before writing.
- Invalid cycle or pause history returns a classified Redis error reply. Hard-block and punishment lifecycle writes
  validate the relevant history before changing persisted state (#185, F-185-43).

### Fixed (#185, T-5) — One evaluation request is one atomic save on Redis
- `EvaluationPipeline::process()` now runs the whole request through `RequestAtomicStoreInterface::transactRequest()`
  when the store offers it (`RedisFullCapabilityStore`). Every store script of the request runs against a request
  overlay in Lua that never writes to Redis; each step sees the results of the earlier steps, including key rotation,
  expired-record cleanup and the writes of the policy decision. When the decision is final, one commit script compares
  every key the request read with the state it was built on and, only if all of them still match, applies every change
  in one batch. If another request changed a key in between, nothing is saved and the request is calculated again from
  a fresh read (up to 32 evaluations or 500 ms of recalculating, a `RedisFullCapabilityStore` constructor argument,
  then `RateLimitConcurrencyException`, which the engine answers with its existing concurrency block).
- For a policy with an open admission fence the lane, the evaluation and the reservation of an allowed `checkOnly` are
  one request (the admission scripts run through the same overlay). The recovery step of a circuit that is not closed
  (probe lease, half-open/closed transition) is saved with the request it belongs to, so a rejected request leaves it
  unsaved and its transition signals are not emitted; two requests that probe at once recover the circuit once. The
  permit claim of an outcome command stays its own atomic operation, recorded in DEC-037.
- A request in which a step met a backend failure and went on without it is not saved (`transactRequest()` throws the
  failure), and a recovery step whose request save failed is repeated as one save of probe lease and circuit state, or
  kept in memory only: a probe lease is never stored without the state change it belongs to.
- The expiry of a rotation bridge (`ROTATED_SNAPSHOT`) is one absolute time applied with `PEXPIREAT` to the bridge's data and
  metadata keys: the earliest of Previous's expiry, Previous-metadata's expiry, the authoritative Previous expiry and the
  requested lifetime, on the script's clock. A relative lifetime applied at another clock reading ended the bridge 1 ms
  after Previous in about one run in thirty on Redis 7.0.15 (measured: 8 of 600 rotations). A Previous that ends above 2^53 ms
  (read by Lua as a rounded double) is bounded by its lower bound, so the bridge can only end earlier; a bridge that cannot be
  bounded safely (no exact lifetime, one within 10 s of 2^53, or a clock that disagrees with Previous's rounded expiry) is refused
  before any write; no relative expiry is ever applied to a bridge key. The other bounds,
  including the exact-integer-range rule, are unchanged.
- A classified validation failure anywhere in the request leaves Redis byte for byte unchanged, including the earlier
  observations of the same request (measured before the change on `942d7cf`: a request rejected after its device-cap
  observations were prepared left 4 keys changed).
- Stores that do not implement `RequestAtomicStoreInterface`, or a runtime whose `store` and `correlationStore` differ,
  keep the sequential writes. The circuit-breaker state is part of the request save only for the recovery step of a circuit
  that is not closed (above); a backend failure reported to the circuit breaker after the request, the success that closes
  a circuit, and the permit claim of an outcome command are separate operations outside it (DEC-037, item 7).

### Fixed (#185, DEC-033) — Sliding windows for the admission layer (counters and failure sets)
- Under fixed tumbling windows (DEC-025, DEC-028), admission windowed counters and failure sets used epoch-bucketed keys (`w<intdiv(t,W)>` and `d<intdiv(t,DAY)>`) with TTLs of 2W / 2·DAY. An adversary crossing a boundary could double their burst allowance within a narrow burst window (e.g. 8 failures allowed within 14 seconds across a boundary instead of 4, 48 requests instead of 24, etc.).
- Windowed counters (`source_capacity`, `proof_account_window`, `proof_account_day`, `proof_proof_window`, `proof_proof_day`) and failure sets (`source_failure_cap`, `source_proof_failure_cap`) now operate strictly as sliding windows (DEC-033).
- Keys no longer contain nominal window tags (`:w` / `:d`), and elements are stored as Redis sorted sets (`zset`) scored by member expiration timestamp (`now + ttl`). For counters, each member is the permit ID; active count is evaluated as `ZCOUNT (now +inf)`. For failure sets, members are the failing subjects scored by `now + W`.
- Bounded capacity enforcement across any continuous sliding interval: $U_{\text{src}} \le 24$, $U_{\text{fail}} \le 4$, $U_{\text{pfail}} \le 4$, $P_{\text{acct}} \le 10$, $P_{\text{proof}} \le 6$ across any sliding window of length $W = 600\text{ s}$, and $P_{\text{acct, day}} \le 60$, $P_{\text{proof, day}} \le 30$ across any sliding window of length $\text{Day} = 86400\text{ s}$.
- Preserves the core admission contract: a refusal writes nothing, never prunes, and leaves key TTL untouched. Admitted reservations and failure outcomes prune expired elements (`score <= now`), write new elements, and refresh key TTL. Proof refunds (`ZREM <permit id>`) remove the member if present and are no-ops if absent. Account bucket and token bucket scopes (`account_bucket`) and non-persisted mechanisms ($N_P$) are unchanged.
- Full 100% parity between `RedisAdmissionOperations` and `AdmissionInMemoryReferenceStore`. Pre-registered measurements and derivations documented in `investigations/sliding-admission-windows-185/RESULTS.md`.
- Enforced counter admission scope contract (F-185-30): a counter scope requires either an explicit member on the scope DTO or a permit ID on the reservation request. Reserving a counter scope without both throws `RateLimiterException` ("A counter admission scope requires a member.") before any write across both Redis and in-memory reference stores, removing implicit synthetic member generation.
- Preserved frozen detector fixture (F-185-31): restored `PreSettlementReferenceStore` byte-for-byte to its `d6aea4d` baseline, introducing `PreSettlementReferenceStoreSliding` as the dedicated DEC-033 sliding in-memory parity fixture following the twin pattern of `MergedAdmissionOperations` and `MergedAdmissionOperationsSliding` (LT-185-29).

### Fixed (#185, F-185-26, DEC-032) — Operational Read no longer deletes expired blocks and budgets
- `RateLimitOperationalReader` and `SimpleRateLimitOperationalReader` are documented read-only, but read blocks and budgets
  through `checkBlock()` / `getBudget()`, whose Redis scripts (`BLOCK_GET`, `BUDGET_GET`) delete a logically expired key as
  they read it. Reading a snapshot at a block's expiry removed the block key; reading a simple throttle after its interval
  removed the budget key. The readers now read through `OperationalReadOnlyStoreInterface` (`peekBlock()` / `peekBudget()`,
  caller-time mirror `CallerTimeOperationalReadOnlyStoreInterface`): the same validation (malformed state is the same error),
  an expired key is absent, and nothing is written. `RedisFullCapabilityStore` implements it with `BLOCK_PEEK` /
  `BUDGET_PEEK`, which share their validation with the runtime scripts; the runtime reads keep deleting (LT-P2-03) and their
  scripts are byte-identical.
- **Upgrade note for a custom store:** `buildOperationalReader()` requires `OperationalReadOnlyStoreInterface` of the rate-limit
  store and fails with `Operational Read requires a store implementing OperationalReadOnlyStoreInterface (#185, DEC-032).`
  until it is implemented; there is no fallback to the deleting reads. A store that never deletes on read can return its
  `checkBlock()` / `getBudget()`. `build()` does not require it, and a reader built through its own constructor over a store
  without it keeps the previous reads (DEC-012 §4).
- Tests: `OperationalReadOnlyReadsRedisTest` (the Lead's adv8/r5 through the score reader and the simple reader, the store-level
  reads, the same-error validation, and the control that the runtime reads still delete; six of its seven cases fail on
  `23501a2`) and `OperationalReadOnlyPreflightTest`.

### Fixed (#185, F-185-24, F-185-25) — budget amounts and counter overflow are checked before any write
- `RedisFullCapabilityStore::incrementBudget()` / `incrementBudgetAt()` accepted an amount below 1: an amount of -5 created a
  budget with count -5 that every later read rejected as `malformed budget state`. An amount below 1 is now
  `RateLimiterException` (`Budget amount must be positive.`) before any write, and `BUDGET_INCREMENT` itself accepts only a
  canonical positive amount (`malformed budget amount`). The same rule holds on the seeded path
  (`incrementBudgetWithSeed()` / `incrementBudgetWithSeedAt()`, `BUDGET_SEED`): one rule for every budget increment. No
  package path passes less than 1 (F-185-24).
- An increment past the PHP integer range surfaced Redis's raw `ERR increment or decrement would overflow` from
  `BUDGET_INCREMENT`, `WATCH_INCREMENT` and the rotated watch. It is now a classified error that writes nothing —
  `budget count overflow` (also on the active epoch of `BUDGET_SEED`) and `watch count overflow` — as `SCORE_INCREMENT`
  answers `score integer overflow`. The rotated watch also checks the count it answers (Current after the increment plus
  Previous) before any write, where a sum past the range created Current and then failed as a malformed reply (F-185-25).
- Test: `NumericBoundsRedisTest` (the Lead's adv8/r4; 19 of its 22 cases fail on `78526b5`, the three controls pass on both).

### Fixed (#185, F-185-23, LT-185-23) — a fingerprint-only rotation carries new correlation members through the bridge
- With a previous fingerprint secret and no previous key secret, Current and Previous of a bounded correlation rotation are
  one key. A special branch for that alias answered "accepted, added" for a new member and wrote it nowhere, so the set never
  grew: a cap of 10 accepted every member, and the account correlation count of `login_protection` stayed at 2 where the
  non-rotated and fully rotated configurations reach 3. The branch is removed (LT-185-23 (b)): the alias takes the general
  rotation path, in which the aliased set is the previous generation and stays read-only (no write, no TTL refresh), a new
  member is written to the bridge (lifetime no longer than Previous), and the logical count is Previous plus bridge. A member
  known in either form, current or previous, in either set is not written again. The read-only previous-generation rule of the
  rotation interfaces holds without exception; `docs/KEY_STRATEGY.md` states the aliased case.
- Tests: `RotatedAliasBoundedRedisTest` (the Lead's adv8/r1, r1b, r1c, with the non-rotated and fully rotated controls; five
  of its seven cases fail on `78526b5`); the alias cases of `RedisFullCapabilityStoreIntegrationTest`,
  `BoundedCorrelationCoverageTest`, `Ipv6AdaptiveAggregationTest` and `RateLimiterFullCapabilityBuilderWorkflowTest`, and
  the in-memory reference
  (`StatefulInMemoryCorrelationStore`), now expect the bridge.

### Fixed (#185, F-185-27) — the re-entry claim validates the score before a live block answers
- `claimPostPunishmentReentryAt()` returned "no claim" on a live L2+ block before it read the score hash, so malformed score
  state (a non-canonical value, partial or malformed lifecycle evidence, evidence on a legacy score) was hidden under the block
  while the same state without it, and `readGenerationBoundScoreStateAt()` with it, raised `malformed …`. The score hash is now
  validated first (the F-185-10 order); malformed state is the same error with or without the block and is left as it is
  (DEC-017), and a live block over a valid score still answers false. Test: `ClaimValidatesBeforeLiveBlockRedisTest` (the
  Lead's adv8/r2; its four malformed cases fail on `78526b5`).

### Fixed (#185, F-185-17, F-185-18, DEC-031) — the circuit-breaker failure report and the missing-fingerprint marker are fenced
- `CircuitBreaker::reportFailure()` loaded the state, appended one failure and saved it with a plain `SET`: three concurrent
  backend failures that read the same state each saved one failure and the circuit stayed `CLOSED` (one after the other it
  opens). The save now goes through `CircuitBreakerStateCasStoreInterface::saveIfVersion()` on the version that was read; a
  miss reads again, at most three attempts; the open signals are emitted after a save that applied; when every attempt misses,
  this one failure is dropped without an exception (F-185-18).
- The `last_missing_fp` marker was read (`get`) and written later (`set`), the delta decided between them: two concurrent
  failures without a fingerprint both read "no marker" (K4 = 6, `SOFT_BLOCK` L1, against 12 and `HARD_BLOCK` L3). It is now
  written and its previous value returned in one atomic step by `ScoreReplaceStoreInterface::replaceScore()` (caller-time
  mirror `CallerTimeScoreReplaceStoreInterface`), with a fresh TTL on every write as `set()` gave (F-185-17).
- **Upgrade note for a Host store:** `build()` now requires `CircuitBreakerStateCasStoreInterface` of the circuit-breaker store
  and, while a policy with `k4_repeated_missing_fp > 0` is registered (`login_protection` and `otp_protection` are),
  `ScoreReplaceStoreInterface` of the rate-limit store, with a message naming the missing interface. Neither is part of
  `FullCapabilityStoreInterface`; `RedisFullCapabilityStore` implements both, as do the in-memory stores of
  `examples/basic-rate-limit.php` and `examples/simple-fixed-window.php`.
- Tests: `CircuitBreakerRaceRedisTest` (the Lead's adv6/r3; 20 / 20 rounds `CLOSED` with one failure on `e513638`, `OPEN` with
  three after), `MissingFingerprintMarkerRedisTest` (adv6/r2; K4 = 6 on `e513638`, 12 after; and the TTL case),
  `FencedAuxiliaryStoreRedisTest`, `FencedAuxiliaryWriteTest`. The exhaustion measurement (N = 2 / 4 / 8) is in
  `investigations/fenced-auxiliary-writes-185/`.

### Fixed (#185, F-185-16, LT-185-16) — a block write never downgrades a live block
- `BLOCK_SET` and `HARD_BLOCK` (Phase C) wrote `level` / `expiresAt` unconditionally: a request paused before its L1 write while
  another published L2 (60 s) replaced it with L1 (15 s); 20 s later the account was evaluated again (K5 12 to 14) and a second
  DEC-003 cycle was counted. A block write now leaves a live block (`expiresAt` ahead of the caller's time) that is stronger —
  a higher level, or the same level ending no earlier — as it is, fields and TTL; each request keeps its own computed decision
  (DEC-029 P3, LT-185-16). The cycle logic is unchanged: with the live L2+ block kept, no new cycle is counted. `BLOCK_SET` now
  validates the existing block first, so a malformed block is `malformed block state` instead of being overwritten (DEC-017).
  Test: `BlockNoDowngradeRedisTest` (the Lead's adv6/r1, 50 rounds against the sequential control; L2 over a live L3 in
  `HARD_BLOCK`; the same level never shortened; a logically expired block replaced; four of its six cases fail on `e513638`).

### Changed (#185, F-185-21, LT-185-21) — simple throttling answers FAIL_CLOSED for a backend failure only
- `FixedWindowSimpleRateLimiter::consume()` caught every `\Throwable` a store call raised and answered `FAIL_CLOSED`, so a
  structurally malformed persisted window (`malformed budget state`, DEC-017) and any untyped error came back as a plain
  denial, while the store itself raised them. It now catches `BackendFailureException` only (DEC-015 provenance), which keeps
  the typed `FAIL_CLOSED` result; `RateLimiterException` for malformed state and every other throwable propagate unchanged,
  as in the score runtime. An expiry the backend cannot represent is reported as `RateLimiterException` accordingly. This
  changes `docs/FAILURE_SEMANTICS.md` §4.4 and `docs/SIMPLE_THROTTLING.md` (the Owner's decision on LT-185-21 is the security
  approval §10 requires; this entry is its versioning). Test: `SimpleMalformedBudgetRedisTest` (the malformed case fails on
  the F-185-19 head; a backend failure is the `FAIL_CLOSED` control); the six `FixedWindowSimpleRateLimiterTest` cases and
  the two Redis expiry cases that asserted the old conversion now assert the new contract.

### Fixed (#185, F-185-19) — persisted block levels, watch counts and budget counts are used only when canonical
- `BLOCK_GET`, `LIFECYCLE_READ`, `LIFECYCLE_CLAIM` and `HARD_BLOCK` read a block `level` through `tonumber()`, so `"02"`,
  `"2.0"`, `"0x2"`, `" 2"`, `"2e0"` and `"+2"` were read as level 2. `WATCH_GET` and `WATCH_INCREMENT` accepted any
  `tonumber()` integer or left the check to `INCR`, so a watch count of `"-5"` was returned and incremented to `-4`, and other
  forms failed with a raw Redis error. The `BUDGET_*` scripts accepted a count matching `^%-?%d+$`, so `"-5"`, `"05"` and
  `"-0"` were used. A level is now one canonical digit 1..6 (L1-L6, the store contract), and the watch and budget counts are
  canonical non-negative integers (`0` or no leading zero), each checked before use; anything else is `malformed block state` /
  `malformed hard-block state` / `malformed watch value` / `malformed budget state` from the script, and the state is left
  unchanged (DEC-017: no delete, no repair). Test: `CanonicalStoredValueRedisTest` (18 of its 27 cases fail on `e513638`; the
  others are forms it already rejected and the controls `"0"`, `"5"`, levels `"1"`, `"2"`, `"6"`).

### Fixed (#185, F-185-20) — hard-block cycle and pause members keep the caller time exact
- `HARD_BLOCK` stored each cycle member as `tostring(now)` and each pause member as `tostring(now) .. ':' ..
  tostring(pauseUntil)`. Lua formats those with `%.14g`, so a caller time of 10^14 or more, which the script accepts up to
  2^53, was stored as `1e+14` (and a pause end of 10^14 or more likewise), and the next call read its own history as `malformed
  cycle history`. The cycle member is now the caller time as it arrived (`ARGV[5]`, canonical decimal text) and the pause end is
  formatted with `%.0f`, exact over the checked range. Test: `HardBlockCanonicalTimeRedisTest` (seven of its eight cases fail
  on `e513638`; the 14-digit cycle member is the control).

### Fixed (#185, F-185-08, DEC-030) — a score write that carries a decay credit is fenced by its snapshot
- `EvaluationPipeline::processUpdates()` computed each K1 / K2 / K3 / K5 net change (`decayed + delta − stored`) on a snapshot read
  outside any atomic operation and sent it to `increment()`. Two concurrent requests on the same decayed snapshot applied the same
  decay credit twice: K5 = 5, 1500 s old, and two concurrent failures (+2 each) gave −1 instead of 4. Only K4 was fenced (its
  generation path). A write that carries a decay credit (`netChange < delta`) now goes through the new
  `SnapshotFencedScoreStoreInterface::incrementIfSnapshot()` (caller-time mirror `CallerTimeSnapshotFencedScoreStoreInterface`),
  which sets the score only while the stored `(value, updatedAt)` equals the snapshot; on a miss the score is read again and its
  decay computed again, at most three attempts; when they are exhausted the request adds its delta alone, with no exception, no
  block and no `FAIL_CLOSED` (DEC-029 P1). Every write without a credit stays `increment()`: before the change, 0 of 9,750 benign
  concurrent writes carried a credit while up to 98.5 % found the snapshot changed (LT-185-08). `RedisFullCapabilityStore`
  implements the capability (`SCORE_SET_IF_SNAPSHOT`, with the structural checks of `SCORE_INCREMENT`).
- **Upgrade note for a Host store:** `build()` now requires `SnapshotFencedScoreStoreInterface` whenever a registered policy writes
  a score (every package preset does) and fails with `Policy <name> writes scores and requires SnapshotFencedScoreStoreInterface
  (#185, DEC-030).`. It is not part of `FullCapabilityStoreInterface`; a Host store adds `incrementIfSnapshot()` (and
  `incrementIfSnapshotAt()` for the caller's time), as the two in-memory stores of `examples/basic-rate-limit.php` and
  `examples/simple-fixed-window.php` now do. The operational reader does not require it.
- Tests: `ScoreRaceRedisTest` (the two-process barrier, 50 rounds: K5 = −1 and K1 = 5 in every round on `4e90064`; K5 = 4 and
  K1 = 10 after; the sequential control 4 / 10 on both), `SnapshotFencedScoreWriteRedisTest`, `SnapshotFencedScoreCapabilityTest`.
  The second measurement (the credit scenario, N = 2 / 4 / 8) is in `investigations/fenced-score-write-185/`.

### Fixed (#185, F-185-09) — the generation-bound mutation chooses its source as the read does
- `mutateGenerationBoundScore()` took Current as its source whenever its `PTTL` was positive, while
  `readGenerationBoundScoreState()` treats a score whose logical `expiresAt` has passed as absent (LT-P2-02). With the caller's
  clock ahead of Redis's, the read returned null, three `expected = null` mutations were unapplied, and `recordFailure` returned
  `HARD_BLOCK` with cause `k4_concurrency_conflict` with no competing writer. The mutation now applies the read's rule
  (LT-185-09): Previous is consulted only when Current has no positive remaining PTTL (`PTTL <= 0`, absent or finite zero), and a structurally valid source whose logical
  expiry has passed is absent. A logically expired Current is overwritten with generation 1, without deleting the key
  (DEC-017) and without looking at Previous; its lifecycle evidence and claim marker are dropped, as an applied mutation drops
  them. A logically expired Previous leaves Current to be created and Previous untouched. Malformed state still fails before
  the expiry is judged. Test: `MutationSourceRedisTest` (four of its six cases fail on `4e90064`, including `recordFailure`
  with the caller's clock ahead).

### Fixed (#185, F-185-11, F-185-14) — score arithmetic is checked for overflow before any score write; the decay duration saturates
- `access * cost` (`EvaluationPipeline` L3038), `decayed + delta` (L1739) and the net change sent to `increment()` (L1760)
  were plain PHP arithmetic: an overflow became a `float` that the `(int)` cast at L1760 narrowed to an arbitrary value, which
  was stored (a negative K1 / K2 / K3, with ALLOW). An internal helper, `ScoreArithmetic`, now checks each bound explicitly
  (`cost > intdiv(PHP_INT_MAX, access)`, `delta > PHP_INT_MAX - decayed`, the difference in both signs) and raises
  `RateLimiterException`, an input-contract failure and never `BackendFailureException`; the `(int)` casts are removed.
  `access * cost` is rejected in `RateLimiterEngine::evaluate()` before any I/O. The decayed-score sums of every key are
  checked after the scores are read and before the first write of the update step (the known-device allowance, the
  repeated-missing-fingerprint marker, the scores), on a K4 bound that includes the allowance and repeated-missing-fingerprint
  increments; the K4 generation retry checks its re-read result. `RateLimitCommand` keeps `cost >= 1` and gains no cap
  (LT-185-11). `ScoreDeltasDTO` rejects a negative increment at construction. Tests: `ScoreOverflowRedisTest` (cases A-C fail
  on `4e90064`, D is the control) and `ScoreArithmeticTest` (the six negative-delta cases fail on `4e90064`).
- `DecayCalculator::secondsUntilBelowThreshold()` computed `remainingPoints * interval`: a representable score above
  `PHP_INT_MAX / interval` (about 5.1 × 10^16 for an IP scope) overflowed to a `float` and the `int` return type raised
  `TypeError` after the request's write, and again on every later `checkOnly` of that scope. The product, the remainder and the
  active-pause sum now use `ScoreArithmetic`, and the duration saturates at `PHP_INT_MAX` (LT-185-11a option (a)); no score is
  capped and every representable duration is unchanged (F-185-14). Tests: `DecayRetryAfterSaturationTest` and
  `DecayRetryAfterSaturationRedisTest` (five of their eleven cases raise `TypeError` on the first F-185-11 head).

### Fixed (#185, F-185-10, F-185-12, F-185-13) — lifecycle evidence is validated before the optimistic comparison; counters are returned exactly
- `RedisFullCapabilityStore::blockWithPunishmentLifecycleTracking()` compared the stored generation and the logical expiry
  with the caller's expectation before it read the Current score's lifecycle evidence, so partial or malformed evidence came
  back as an ordinary unapplied conflict when the generation differed or the score had logically expired. The evidence is now
  validated with the other structural checks, before either comparison, as `PunishmentLifecycleStoreInterface` states:
  malformed evidence is a malformed-state failure in every branch and leaves every key byte-identical (F-185-10).
- The score increment returned `HINCRBY`'s result, and the watch-flag increments `INCR`'s, through a Lua number, exact only
  up to 2^53: a score of 2^53 incremented by 1 was stored as 2^53 + 1 and returned as 2^53. The score and the watch-flag
  increments now return the stored decimal string, and the rotated watch flag sums the current and previous counts as
  decimal strings (F-185-12). The rotated watch flag accepts only a canonical count (`0` or no leading zero) for the current
  and the previous value and raises `malformed current watch value` / `malformed previous watch value` otherwise; it had
  accepted `"5.0"`, `"+5"` and `" 5"` through `tonumber()`, which `getWatchFlag()` rejects (F-185-13). The keys, the stored
  values and every other reply are unchanged. Tests: `LifecycleEvidenceValidationRedisTest` (8 of its 13 cases fail on
  `4e90064`) and `ExactCounterReplyRedisTest` (4 of its 12 counter cases fail on `4e90064`, and the 6 non-canonical cases on
  the first F-185-12 head).

### Fixed (#185, F-185-05, F-185-06) — the correlation subject in the docs follows the presence rule
- Three current documents still gave the correlation subject as `correlationId ?? accountId`, which treats `""` as a present
  value, and a fourth fell back to `accountId` without its presence (F-185-06). They now state the rule `IdentityPresence::subject()` applies since F-185-04: `correlationId` when present, else
  `accountId` when present, else `null`, where present means `!== null && !== ''` (`"0"` is present, `""` is absence), and no
  spray observation without a subject. `docs/guides/USAGE_GUIDE.md` (the admission subject), `docs/KEY_STRATEGY.md` §6.1 and
  `docs/DECISION_MATRIX.md` (Correlation Subject); `RATE_LIMITER_PACKAGE_REFERENCE.md` (Package Fit and Boundaries, F-185-06).
  Docs only; no code, test or decision record changes.

### Fixed (#185, F-185-03, F-185-04) — one definition of a present identity string; `"0"` is present, `""` is absent
- `EvaluationPipeline`, `RateLimitOperationalReader`, `RateLimiterEngine`, `LocalFallbackLimiter` and `AdmissionRuntime` used four
  definitions of a present account: truthiness, `!== null`, `=== null` and `!== null && !== ''`. An account id of `"0"` or `""`
  therefore built no K4 / K5 key but still an account correlation observation, and the first `checkOnly` threw `Missing current
  opaque anchor for device_cap_account correlation state.`. One internal helper, `IdentityPresence`, now carries the single
  definition `accountId !== null && accountId !== ''` and replaces every presence check (eight truthiness and seven null checks in
  the pipeline, the reader's budget and K4 / K5 keys, the re-entry claim, the fallback account dimension, the admission lane, and
  the three `correlationId ?? accountId` subjects). `"0"` is a present identifier and takes the path of `"1"` (4 of 25 failed
  logins reach the verifier, then `SOFT_BLOCK`, K5 visible to the reader); `""` is absence and behaves as `null`. The keys derived
  for a present identifier are unchanged; no DTO, interface or key shape changes. The same rule now governs `fingerprintHash` and
  `correlationId` (F-185-04): the six truthiness / `empty()` and seven strict fingerprint checks of the pipeline, the reader's K3
  / K5 keys and the admission device-member scope go through the helper, so a Host resolver (`withDeviceIdentityResolver()`)
  returning `"0"` gets K3 / K5 derived alike by enforcement and by the reader, and `""` is a missing fingerprint as `null` is; the
  three correlation subjects are `correlationId` when present, else the account when present, so `correlationId` `""` falls back
  to the account. Tests: `AccountPresenceRedisTest` (four of its eight tests fail on `b3e77e4`), `IdentityPresenceRedisTest` (all
  four fail on the account-only fix) and `IdentityPresenceTest`. The `RateLimitContextDTO` and `DeviceIdentityDTO` docblocks and
  `docs/guides/USAGE_GUIDE.md` Identity inputs state the definition.

### Fixed (#185, F-185-01, DEC-017) — admission sorted-set scores are validated before the first write
- `RedisFullCapabilityStore` admission scripts: the scores of the device-member sets (current and previous generation) and of the
  pending set of a settling failure set were read with `tonumber()` alone. A score of `-1` or `-inf` was left out of the gate and
  then deleted silently by the prune of the admitted write; `0.5`, a fractional deadline, `inf` and `1e21` counted as live. Every
  score the reservation reads, and the pending score of an outcome's own member, is now checked as a canonical non-negative
  integer before any write; any other score is malformed state. Malformed stored state is a Lua error reply `malformed admission
  state: …`, returned before any write. The reference test executor (`RespRedisCommandExecutor`) raises it as
  `RateLimiterException`; a Host executor whose client throws on an error reply (phpredis: `RedisException`) propagates that
  exception unchanged, as `RedisCommandExecutorInterface` requires. It is never a `BackendFailureException` and never a fallback.
  The member, its key, its TTL, the other scopes, the counters and the permit stay unchanged. A canonical score behaves as before.
  No DTO, interface or contract shape changes. Cost: the reservation now reads every member of the sets it validates, about 0.8 µs
  of Redis time per member on Redis 7.0.15 (+23 µs per call at the default 10 new devices per day); the measurement is in
  `investigations/admission-score-validation-185/`. Tests: `AdmissionStoreScoreValidationRedisTest` (40 malformed arms, 7
  controls). DEC-017 application note, `docs/KEY_STRATEGY.md` §4.8, `docs/FAILURE_SEMANTICS.md` §4.5.

### Documentation (#183, governance closure item 6) — measured behavior written as the contract
- Decay contract: whole intervals since the score's last write; steady traffic at a spacing shorter than the interval does not
  decay a score (intended behavior, #121, #183). `docs/DECISION_MATRIX.md` §7 table and a paragraph with the measured K1
  example (4 against 6 at t = 500), and `docs/POLICIES.md` API Heavy Decay Rules.
- Retry-After on K2 (API Heavy): a request refused by a score-derived `SOFT_BLOCK` is still scored on K2, so `retryAfter` grows
  by 180 seconds per refused request with no cap (1,980 at the eleventh refusal, measured in #181) (intended behavior, #98,
  #183; current-contract context: the #181 measurement stands as recorded, while current native `Retry-After` arithmetic
  saturates at `PHP_INT_MAX` rather than overflowing, see `DecayCalculator` and `docs/POLICIES.md`). `docs/guides/USAGE_GUIDE.md` Retry-After Semantics and `docs/POLICIES.md` API Heavy; the other score keys and policies
  were not measured.
- Threat-model limits: new `docs/DECISION_MATRIX.md` §10.1 (collective harm behind NAT under DEC-027; trusted sessions on several
  accounts, TMUA 36 and TMSd 2 in 200 without admission, TMSd 40 in 200 declared with admission; what is not protected)
  (#120, #100, #106, #97), with a pointer from `README.md` Security and Trust Boundaries.
- Fingerprint churn rule (F-HMCI-02): `docs/DECISION_MATRIX.md` §5.3 states the implemented condition (≥ 3 distinct DeviceFP on
  one K2 within 600 s, or a second observation of 2 distinct DeviceFP within 1,800 s → `HARD_BLOCK` L2 on K2, 60 s).
  `docs/DEVICE_FINGERPRINT.md` §3.2 Properties: differentiation under NAT/VPN holds only while values stay stable per client.
- Identity inputs (F-HMCI-01/03/04): new `docs/guides/USAGE_GUIDE.md` "Identity inputs" (`clientFingerprint`,
  `sessionDeviceId`, `correlationId`, missing DeviceFP), and one sentence in `docs/DECISION_MATRIX.md` §2.2: the
  missing-fingerprint rows are reachable only with a custom resolver.
- `docs/ROADMAP.md`: new "Post-RC Security and Contract Candidates" (rate-based score decay, admission-path TMUA measurement,
  new / unknown users and Day 0).
- `docs/DECISION_MATRIX.md` and `docs/DEVICE_FINGERPRINT.md` carry no version line, so there is no version to bump; this entry is
  the changelog record their footers require. No `src`, tests or decision record changes.

### Fixed (#160, F-172-02, DEC-029 implementation fix, PR #174) — a dropped K4 keeps the other keys' own retryAfter
- `EvaluationPipeline`: when the K4 punishment publication is dropped because the re-read K4 level is below 2 (DEC-029 b2), the
  decision is recomputed without the K4 contribution. A candidate that also persisted another key (the mixed K4 + K5 shape: a
  known device on an untrusted session after the known-device allowance is spent) took the kept block's ladder duration as its
  `retryAfter`, dropping that key's own decay-derived value: 599 against 1,199 for the same K5 state without K4. Each persistence
  entry now carries the `retryAfter` of its own key's contribution, and the recomputation takes the longest among the kept entries,
  so the result equals the same request without K4 (DEC-029 P3). The level is unchanged. No DTO, interface or contract shape
  changes; the b2 path had no natural case in the 2,000 runs of step S. Tests: two in `PublicationDeferralTest`.

### Fixed (#160, PR #171, #180; DEC-016 application note) — one authority for a legacy score's expiry
- `RedisFullCapabilityStore::mutateGenerationBoundScore()`: a legacy generation-bound score (no stored `expiresAt`) is fenced by
  its value and `updatedAt` alone. The expiry is no longer derived a second time from the key's remaining life with the
  mutation's caller time and compared with the snapshot's. The first applied mutation writes the snapshot's `expiresAt` — the
  one the read observed — as the logical expiry. A valid legacy snapshot is no longer rejected when a second boundary falls
  between the read and the mutation. Measured on E-CI: 0 not applied in 300,000 natural legacy mutations (78 before), 0 in
  200,000 with a held caller reading (41 before), 0 in 10,000 at a deadline 1 ms into a second (24.29 % before).
- Contract: a change of a legacy key's TTL alone between the read and the mutation is not staleness. A legacy snapshot
  expiry that is not a canonical positive integer, or is before the observed `updatedAt`, fails before any write; it has no
  upper bound. Read, claim, hard-block publication, interfaces and DTOs are unchanged, and so are `InMemoryRateLimitStore` and
  the example store. `docs/FAILURE_SEMANTICS.md`, `RATE_LIMITER_PACKAGE_REFERENCE.md` and the DEC-016 application note state it.

### Changed (#160, DEC-029) — no concurrency exception after a committed K4/K5 write
- `EvaluationPipeline`: the K4 punishment publication behind the generation fence no longer throws
  `RateLimitConcurrencyException('K4 punishment publication conflict budget exhausted.')` once the request's K4 mutation
  and K5 increment are committed. It makes at most four publication calls and three snapshot reads (one final attempt on the
  generation read after the third failure). If the publication is still not applied, the request returns the decision of the
  state it wrote (same level and duration) with `RateLimitMetadataDTO::cause = 'k4_publication_deferred'` (context reason
  `k4_publication_deferred`, scope `k4`; no DTO shape changes) and the block is persisted by the first later publisher that
  succeeds; if the re-read K4 level is below 2, the K4 contribution is dropped and the decision is recomputed without it.
  The remaining blocks of the request are always persisted. A Host built with `RateLimiterBuilder` previously saw
  `HARD_BLOCK`, level 2, `retryAfter 1`, cause `k4_concurrency_conflict` for this case; it now sees the written state's decision.
- Unchanged: the K4 mutation budget at L1741 (`K4 generation mutation conflict budget exhausted.`) still throws, and is still
  reported by the Engine as `k4_concurrency_conflict`; no write of that request to K4/K5 exists at that point. The DEC-007
  fence is untouched. `docs/FAILURE_SEMANTICS.md` §10.1, `docs/DECISION_MATRIX.md` and `RATE_LIMITER_PACKAGE_REFERENCE.md` state
  the contract; the decision is `docs/decisions/DEC-029_NO_CONCURRENCY_EXCEPTION_AFTER_A_COMMITTED_WRITE.md` (ACTIVE).

### Fixed (#160, test only)
- `RedisFullCapabilityStoreIntegrationTest::testGenerationBoundLifecycleIsAtomicAndClaimDoesNotConsumeEvidence` blocks for 60 seconds, not 1:
  a one-second block can end between the block call and the claim call. No change under `src/`.

### Fixed (#160)
- `EvaluationPipeline::addBoundedSnapshot()` reads the clock once and passes the same reading to the
  store and to the snapshot validator. A pipeline built directly, with a clock that is read per call,
  could reject its own snapshot when a second boundary fell between the two readings (measured at
  8 per 100,000 set-creating calls on a directly built pipeline). A pipeline built by `RateLimiterBuilder` was already protected by
  `RequestScopedClock`.

### Fixed (#153, #155; PR #158; DEC-016 application note) — one time authority: the caller's clock
- Consumers of the published `1.0.0-rc.3` reported this as #180. Together with the legacy-expiry fix above (PR #171), this is
  the correction #180 asks to be in a published release. #180 stays open until a published release containing both is verified.
- `RedisFullCapabilityStore` uses the caller's time for logical deadlines.
  Physical key lifetimes use the Redis clock, including when tracked by the
  request overlay or applied at commit. This removes the
  `RateLimiterException('Bounded correlation store returned an invalid snapshot.')` that reached
  the Host when the application clock was behind Redis, or when a request crossed a second boundary
  (#153). It also removes the silent decision shifts measured in #156 (decay, L2+ block, budget,
  re-entry) and the `malformed … metadata` error in a key's last fraction of a second (#155).
- Nine additive capability interfaces `CallerTime*` in `Maatify\RateLimiter\Repository`, one per
  existing storage contract without a time parameter. The runtime calls them when a store implements
  them, else the existing methods. No existing interface or signature changes. A Host store that does
  not implement them keeps its own time source.
- The runtime reads the Host `ClockInterface` once per `limit()` and per
  `claimPostPunishmentReentry()`, and passes that value to every store operation.
- A logically expired window that is still physically present is expired, not malformed (#155). A
  generated score is judged by its logical `expiresAt` alone; the five physical-deadline consistency
  checks and the four physical caps are removed. `LIFECYCLE_MUTATE` rejects a non-positive stored
  generation, as the other lifecycle operations already did.
- An expiry Redis cannot represent is refused with the server error `expiry not representable`. The Host receives it as
  its executor raises server errors (DEC-018): a `RateLimiterException` from an executor that raises one, or the client's own
  exception through a native bridge. In the direct scripts that apply `EXPIRE` / `PEXPIRE` / `PEXPIREAT` through the shared
  expiry judge, the failing call deletes the keys it created. It does not restore a key it had already rewritten or deleted,
  and the keyspace is evidenced as unchanged only for the measured states. This cleanup does not extend to other expiry
  paths, such as WATCH `SET … EX`. Under DEC-043, the error is `NOPERM` only when a successful ACL check proves that the
  account may not run the expiry command. An absent or failing check keeps `expiry not representable`. The actual-write-plan
  preflight at the top of this section is a separate mechanism. Neither is a rollback for other Redis runtime errors. See
  `docs/FAILURE_SEMANTICS.md` (LT-P2-12).
- `RedisFullCapabilityStore` takes an optional trailing `?ClockInterface $clock` (default
  `SystemClock(UTC)`), used only when an existing method is called directly without a caller time.
- Host duty, documented in `docs/FAILURE_SEMANTICS.md` §2.5 and `docs/guides/USAGE_GUIDE.md`: a fleet
  that shares one store shares one time source; the offset between Hosts bounds the residual effects.

### Changed (DEC-022, DEC-026, DEC-027, DEC-028) — the admission reservation is active
- `RateLimiterBuilder::build()` constructs the admission runtime when a registered policy declares
  `PolicyCapabilityEnum::ADMISSION_RESERVATION`, with the package constants
  `AdmissionBudgetsDTO::packageDefaults()` (the DEC-025 values; permit deadline 30 s and grace 600 s,
  DEC-028) and the configured key and binding secrets. No Host input sets a budget. A composition
  without such a policy is unchanged byte for byte and has no admission runtime.
- New official opt-in variant `LoginProtectionAdmissionPolicy`: `LoginProtectionPolicy` under the same
  name `login_protection`, plus the capability, the `pre+out` mode and the budget group `login`. A Host
  selects it explicitly with `withPolicy()`. `login_protection`, `otp_protection` and
  `api_heavy_protection` do not opt in.
- New `AdmissionFenceControlInterface::openAdmissionFence()` on the engine and the composite runtime;
  the fleet fence is read under the current key secret, else the previous one, so a key rotation does
  not close it. No package operation closes it (`docs/guides/USAGE_GUIDE.md`).
- Decision records: DEC-026 `ACTIVE` (supersedes DEC-021 entirely), DEC-022 `ACTIVE` for the policies
  that opt in, DEC-027 `ACTIVE` (supersedes DEC-019; its posture is kept for every policy that does not
  opt in), DEC-028 `ACTIVE`. LOCKED amendments of `docs/KEY_STRATEGY.md` §2, §3.4, §3.5 and §4.6.
- The entries below that call the admission shapes, the store operations, the runtime or the
  pipeline's lane split "dormant, not selectable through the builder" describe the state before this
  activation.

### Changed (DEC-021)
- Login and OTP bound known devices (trusted session or previously verified device):
  K5 thresholds `8 / 12 / 16`, and a fingerprint-independent known-device account
  allowance (Login 8, OTP 2 per fixed 24h epoch); each known-device failure beyond it also
  adds the K4 new-device delta. This is a per-failure scoring rule, not an absolute cap.
  A trusted session failing on its own account now reaches the verifier 4 times in a 72 s
  Login burst instead of 25; a stable known device failing every 300 s for 24 h reaches it
  44 times instead of 268 (an unknown device: 37).
- A score level derived from K5 is persisted on the K5 key only and no longer on the account
  key K4. This also applies to custom policies that define K5 thresholds.
- Anti-Equilibrium is source-scoped with one event per issued `SOFT_BLOCK`: a
  `SOFT_BLOCK` that comes from K5 alone counts on a device watcher and escalates to a K5
  `HARD_BLOCK` L2 on that device only; every `SOFT_BLOCK` with an account source (mixed
  included) keeps the account-wide escalation on K4.

### Added
- The admission runtime and the engine integration (DEC-023, DEC-024, DEC-025), **dormant, not selectable through
  the builder**: lane resolution from a verified credential (any failed check is the unproven lane), the
  all-or-nothing reservation at an allowed `checkOnly`, the capacity refusal (`SOFT_BLOCK`, `blockLevel` 1, six
  causes), a permit on every admission (opaque, at most 512 characters) that the outcome commands must carry (each
  outcome is scored once and only with its permit; an admission whose outcome never arrives changes no bound, a Host
  duty of DEC-023 A-2; a success on the proven door never removes a cross-account failure), the
  fleet fence, `revokeAccountBinding()` and the new read side `AdmissionBindingEpochInterface::bindingEpoch()` on the
  engine and the composite runtime. New internal shapes: `AdmissionBudgetsDTO`, `AdmissionLaneDTO`,
  `SourcePrefix`; two additive methods on `AdmissionCredentialCodec` (`signPermitToken`, `verifyPermitToken`).
  `EvaluationPipeline` delegates its source derivation to `SourcePrefix` with no behaviour change.
- Settlement of expired admission permits in the admission store is **optional per set-size scope and off by default** (optional trailing `AdmissionScopeDTO::$settlesOnExpiry`, default `false`; without it the store keeps the tombstone semantics of 5-b2 and the pending key family `p` is neither written nor read). When enabled (dormant, no policy can opt in): a reservation that carries a permit records a pending member in each failure set it names, and the member counts as one failure from the permit `deadline` (never before, never twice); an explicit failure counts at once, a success cancels a not-yet-due member, counters and buckets are untouched. New optional trailing `AdmissionScopeDTO::$successKeepsSettled` (default `false`, set-size scopes only) and a reserved `p` key family. No interface method was added or changed.
- `KnownDeviceAccountAllowancePolicyInterface` (opt-in, authentication capability) for
  custom authentication policies. An active allowance requires positive K5 failure delta
  and K5 thresholds; `API_OVERUSE` cannot be combined with it; `null` disables it.
- Admission-reservation shapes (DEC-023, DEC-024, DEC-025), all **dormant, not selectable
  through the builder**: no official preset declares them, `RateLimiterBuilder::build()` never
  composes an admission runtime, and registering a policy that declares the capability fails.
  Existing behavior is unchanged byte for byte. Each shape is additive:
  - `PolicyCapabilityEnum::ADMISSION_RESERVATION` (authentication-related; cannot be combined
    with `API_OVERUSE`).
  - `AdmissionReservationPolicyInterface` (`getAdmissionHostMode()`, `getAdmissionBudgetGroup()`)
    and `AdmissionHostModeEnum` with the single case `PRE_AND_OUT`. `BlockPolicyInterface` is
    unchanged.
  - Store interfaces `AdmissionReservationStoreInterface`, `AdmissionPermitStoreInterface` and
    `AdmissionCapableFullStoreInterface`, with their DTOs and enums. `RedisFullCapabilityStore`
    implements them (below); nothing in the engine or the pipeline calls them yet.
    `FullCapabilityStoreInterface` is unchanged.
  - `RateLimitContextDTO`: optional trailing `clientInstanceId` and `admissionCredential`,
    serialized only when present and ignored by every policy that did not opt in.
  - `DeviceIdentityDTO`: optional trailing `deviceIdHash` and `previousDeviceIdHash`, produced by
    `DeviceIdentityResolver` when an instance id is supplied; consumed only by the evaluation
    pipeline for a call that carries an admission lane (below), which nothing passes yet.
  - `AdmissionCredentialCodec` and `AdmissionCredentialDTO` (encode and verify only; the Host
    decides when to issue), with `RateLimiterConfig` optional trailing `bindingKeySecret` and
    `previousBindingKeySecret`.
  - `AdmissionBindingControlInterface` (`revokeAccountBinding()`), interface only.
  - `RateLimitCommand` optional trailing `permit` (outcome commands only) and
    `RateLimitMetadataDTO` optional trailing `permit`, shapes only.
- `EvaluationPipeline::process()` and `claimPostPunishmentReentry()` take an optional last
  parameter, the admission lane (`Enum\AdmissionLaneEnum`, internal: `U`, `P`), and
  `RateLimitOperationalReader::read()` (the concrete class only; its interface and the composite
  are unchanged) takes the same optional lane. `null`, the default, is today's behaviour byte for
  byte and ignores any instance id; **no production code passes a lane yet** (the engine and the
  builder are untouched), and a lane is refused for a policy that did not declare the admission
  capability. With a lane the pipeline applies, as explicit rules: no collective churn,
  dilution or credential-spray rule on either lane; on `U` no account-scoped refusal or
  persistence and no 24 h budget candidate (device-scoped K5 parts kept); on `P` its own account
  key `k4p` (rule A, not cleared) and device key `k5p`, the `_p` purposes of the known-device
  allowance, device and account Anti-Equilibrium watchers and budget cooldown, the `k5p`
  micro-cap, and no device-cap observation, flood or K1/K2/K3 block, threshold or level. K5
  material is the instance-id component when present, else the fingerprint component, selected
  without re-hashing; `FingerprintHasher` is unchanged. See `docs/KEY_STRATEGY.md` §3.4 and §3.5.
- `RedisFullCapabilityStore` implements `AdmissionCapableFullStoreInterface` and
  `AdmissionPermitStoreInterface` (DEC-024), still **dormant**: nothing calls the new operations,
  the builder composes no admission runtime, and no existing Lua script, store method or test
  changed. One Lua script per operation, the caller's `now` as a parameter, relative TTLs, no
  `TIME` call:
  - `reserveAdmission`: validates the type and fields of every key before the first write, then
    admits or refuses all scopes together (counter gates with an optional previous generation that
    is summed and never written, a device-member gate over a current and a previous set, set-size
    gates, a credit bucket, and the permit record). A refusal writes and prunes nothing and names
    the first refusing scope in request order.
  - `applyAdmissionOutcome`: a failure adds the account to the failure set; a success removes it
    and refunds the bucket or the counters (never below zero). No idempotency is claimed.
  - `readBindingEpoch` / `bumpBindingEpoch`: one integer per account, current else previous else 0;
    a bump writes the current key as `max(current, previous) + 1`.
  - `claimAdmissionPermit`: one compare-and-set per claim, answering `accepted`, `duplicate`,
    `conflict`, `rejected`, `late` or `unknown`.
  - Malformed stored state is a `RateLimiterException`; an outage reaches the caller as the
    executor's own `BackendFailureException`; other throwables propagate unchanged; no fallback.
  - `docs/KEY_STRATEGY.md` §4.6 (the `binding_epoch` purpose and the reserved `_p` purposes) and
    the new §4.8 (admission keys) describe the key layout.

### Fixed
- Bounded local-fallback denials (`fallback_limit_exceeded`) no longer return a
  constant `retryAfter` of 60. The value is now the largest remaining
  fixed-window time among the dimensions that denied the evaluation, on both the
  typed backend-failure path and the open-circuit degraded path. Quotas,
  denial decisions, failure modes, and public contracts are unchanged.

## [1.0.0-rc.3] - 2026-10-07

### Added
- Maintained Release Artifact Verification tooling (`composer release:verify-artifact`)
  that verifies a candidate commit against the release contract and produces
  fail-closed qualification evidence.
- Maintained Published Artifact Verification tooling
  (`composer release:verify-published-artifact`) that verifies the artifact
  actually delivered for a published version against its qualified evidence.
- Release verification documentation in `docs/RELEASE_VERIFICATION.md`.

### Changed
- Upgraded the selective pinned engineering standards adoption to the current
  pinned upstream commit.
- Release qualification and publication-integrity verification now fail closed:
  inspection-only and caller-supplied values never produce a qualifying result.

The public runtime API and runtime behavior of the package are unchanged from
`1.0.0-rc.2`.

## [1.0.0-rc.2] - 2026-10-06

### Fixed
- The official Redis adapter now interprets native `ext-redis`/phpredis
  `rawCommand()` replies without Host normalization (Issue #91, DEC-018): a
  healthy `PING` is exactly `'PONG'` or exactly `true`, which restores
  circuit-breaker recovery and `RateLimitOperationalSnapshotDTO::$backendHealthy`;
  circuit state is read through an internal atomic tagged Redis read, so the
  first request on an empty Redis works through direct phpredis while a Redis
  error such as `WRONGTYPE` stays an explicit failure instead of being treated
  as absent state. Any other reply shape is still unhealthy/malformed, failure
  provenance is unchanged, and generic storage contracts are unchanged.

## [1.0.0-rc.1] - 2026-09-30

### Added
- Added Builder-coordinated Production Default Operational Read (DEC-012):
  `RateLimiterBuilder::buildOperationalReader()` returns the typed
  `CompositeRateLimitOperationalReaderInterface`, including simple fixed-window
  operational inspection with Current-before-Previous, read-only resolution and
  no migration or mutation during reads. The existing
  `RateLimitOperationalReaderInterface` remains the Advanced Path.
- Added DEC-013 weighted simple fixed-window consumption. `consume()` now
  accepts a positive caller-supplied `$cost = 1`; existing two-argument calls
  remain compatible, while third-party interface implementers must accept the
  evolved optional parameter. Weighted costs accumulate in the same fixed
  window, including over-limit costs, and preserve the existing rotation,
  FAIL_CLOSED, and operational-read semantics.
- Added a first-class generic/simple fixed-window throttling capability
  (DEC-009): `Config\SimpleThrottlePolicyInterface`,
  `Config\FixedWindowThrottlePolicy`, `DTO\SimpleRateLimitResultDTO`,
  `Service\SimpleRateLimiterInterface`, and its production implementation
  `Service\FixedWindowSimpleRateLimiter`. The initial simple-throttling
  capability was fixed-window, unit cost, one policy-defined limit and interval,
  one atomic `consume()`, and
  FAIL_CLOSED only; it reuses the existing atomic budget-epoch persistence
  primitives (`RateLimitStoreInterface::getBudget()`/`incrementBudget()`,
  `BudgetSeedStoreInterface::incrementBudgetWithSeed()` for rotation
  continuity) under a distinct package-owned key namespace, so no new storage
  backend family is introduced and simple-throttle state cannot collide with
  score/budget state.
- Evolved the default composition surface (DEC-010, supersedes DEC-004):
  `RateLimiterBuilder::withSimpleThrottlePolicy(SimpleThrottlePolicyInterface)`
  registers simple policies with the same same-name-replace/new-name-append
  semantics as `withPolicy()`; the registry starts empty. `build()` now
  returns the new `Service\CompositeRateLimiterRuntimeInterface`
  (implemented by `Service\CompositeRateLimiterRuntime`), which extends both
  the existing `RateLimiterRuntimeInterface` and the new
  `SimpleRateLimiterInterface` and remains assignable to
  `RateLimiterRuntimeInterface` for every existing consumer.
  `RateLimiterEngine` and its constructor are unchanged. See the new
  `docs/SIMPLE_THROTTLING.md` for the complete contract,
  `examples/simple-fixed-window.php` for a runnable example, and
  `docs/KEY_STRATEGY.md` §4.7 for the key contract.

### Changed
- Enforced exact PHP-integer representability for simple fixed-window reset
  boundaries (DEC-014): unrepresentable boundaries and backend-impossible
  expiries are rejected before enforcement state changes, and Operational Read
  applies the same checked arithmetic. Public DTO and storage signatures remain
  unchanged.
- Reconciled semantic clock authority (DEC-016): capabilities receiving
  caller-supplied semantic `now` use it as the time authority and Redis Lua does
  not substitute Redis `TIME`; primitives without caller semantic time may
  remain Redis-time authoritative. Public interfaces and custom/fixed Clock
  behavior remain coherent.
- Enforced the non-negative semantic Unix timestamp domain (DEC-017): negative
  caller timestamps fail before backend mutation or use, persisted semantic
  timestamps are validated as canonical non-negative integers, epoch `0`
  remains valid where applicable, and malformed persisted temporal state fails
  explicitly without silent repair or overwrite.
- Clarified the failure contract (DEC-015): public
  `BackendFailureException` is the explicit provenance for operational backend
  failures that may enter score-runtime circuit/fallback; configuration,
  unknown, corrupt-state, and programming failures retain explicit exception
  propagation. The package retains a bounded process-local emergency circuit
  when persistent circuit state is unavailable, caps local fallback subjects,
  and preserves corrected circuit re-entry accounting and rolling failure-count
  semantics. Simple fixed-window failures remain governed separately by
  DEC-013.
- Hardened official Redis budget persistence to use exact signed-integer arithmetic
  instead of Lua floating-point count arithmetic, covering weighted Current
  increments, the rotation seed path, exact large-count readback, overflow handling,
  and existing seed branch precedence. Public API: unchanged by this Redis
  hardening. Storage interfaces: unchanged.
- Added the typed `PolicyCapabilityEnum` extension contract for reusable custom
  policies, and replaced the initial closed-enum `FailureFallbackProfileEnum`
  fallback contract with a generic typed
  `FailureFallbackConfigurationProviderInterface` returning a
  `FailureFallbackConfigurationDTO` of `FailureFallbackRuleDTO` values
  (`FailureFallbackDimensionEnum::ACCOUNT`, `IP_PREFIX`, or
  `IP_PREFIX_NORMALIZED_USER_AGENT`, each with a positive limit and window).
  `LoginProtectionPolicy`, `OtpProtectionPolicy`, and `ApiHeavyProtectionPolicy`
  remain zero-configuration: they resolve their official locked caps
  internally from the retained `FailureFallbackProfileEnum` factory, now an
  internal preset resolver rather than the public contract. A direct custom
  reusable policy may compose its own bounded fallback configuration with
  values independent of every official preset, validated and evaluated
  through the exact same `LocalFallbackLimiter` runtime — there is no
  separate official/custom fallback code path, and `LocalFallbackLimiter` no
  longer holds a duplicate hard-coded copy of the official numeric values.
  Fallback state remains namespaced by policy identity only. See DEC-011
  (amended) for the full rationale.

### Added
- Added DEC-007 generation-bound authentication K4 lifecycle for opt-in Login
  and OTP policies, including typed lifecycle storage, bounded public claims,
  early Builder capability validation, and the composite runtime surface.
- Custom `FullCapabilityStoreInterface` implementations must add the
  `PunishmentLifecycleStoreInterface` methods. Pre-DEC-007 writers must not
  concurrently write the same logical namespace during migration.

### Changed
- Added the official optional built-in Redis full-capability store. It uses a
  Host-supplied command executor, supports one logical non-clustered Redis
  server, preserves the backend-agnostic aggregate contract, and adds no Redis
  client or `ext-redis` runtime dependency.
- Added full-capability storage composition. `FullCapabilityStoreInterface`
  aggregates the budget-seed, bounded snapshot-rotation, circuit-probe, and
  hard-block-cycle contracts without adding methods, and
  `RateLimiterBuilder::fromFullCapabilityStore()` composes one host store across
  those boundaries while keeping the failure-signal emitter separate. The
  existing multi-store constructor remains source-compatible, and the aggregate
  storage contract remains backend-agnostic.
- Implemented multiple-block-cycle decay pause. Persisted L2+ blocks now
  use the additive `HardBlockCycleStoreInterface` for atomic Current-only block
  persistence, real cycle classification, rolling six-hour K1/K2/K3/K4/K5
  histories, fixed 600-second pauses, rotation adoption, and read-only lazy
  decay accounting. Base-only stores remain compatible for reads and L1 writes
  but fail explicitly before an L2+ block write. `DecayCalculator` preserves
  source compatibility through trailing pause arguments.
- Implemented IPv6 adaptive aggregation. IPv6 enforcement now uses
  canonical `/64` K1 only; bounded `/48`, `/40`, and `/32` correlation scopes
  activate at exact `2/2`, `4/4`, and `8/8` child thresholds within a fixed
  600-second window, without hierarchy WATCH decisions or macro RateLimitStore
  score/block state. Spray and Churn observe active macro scopes while persisting
  only current `/64` K1 or `/64 + UA` K2 enforcement. Hierarchy keys and members
  are policy/environment/version/purpose-separated HMAC references with bounded
  outer-key rotation continuity; Dilution remains canonical `/64`-member based.
- Documented the public operational API contraction from serialized
  `k1,k2,k3,k4,k5,k1_48,k1_40,k1_32` to `k1,k2,k3,k4,k5`. The removed macro
  fields were enforcement-scope projections; `/48`, `/40`, and `/32` remain
  internal correlation-detection state only.
- Follow-up hardening: New Device Flood now evaluates from the sixth
  admitted/account-scope observation through the rejected overflow path, while only
  admitted devices may persist K5 state. All bounded distinct-store results are validated
  centrally before classification; malformed counts or rejected-before-cap results fail
  explicitly with a package-owned exception.
- Completed bounded ephemeral and fingerprint-correlation hardening. The additive
  `BoundedCorrelationStoreInterface` and `BoundedCorrelationRotationStoreInterface` now
  provide atomic fixed-TTL distinct admission with `BoundedDistinctResultDTO`; device-cap,
  churn, dilution, and credential-spray scopes use opaque domain-separated HMAC references
  and explicit caps. Current/previous generation observations use read-only previous state
  and a TTL-capped current bridge. Ephemeral overflow performs one real-key observation,
  never creates a fake K3/K5 identity, preserves active-block checks and K4/flood handling,
  and suppresses per-fingerprint dilution state while retaining bounded churn.
- Isolated account/policy auxiliary state for repeated missing fingerprints, Anti-Equilibrium,
  and New Device Flood with the locked policy/environment/version HMAC namespace. Current
  generation is writable, previous outer-key state is read-only, raw AccountID no longer
  crosses storage boundaries, and API Heavy does not create a repeated-missing marker.

### Added
- Implemented the default composition surface. Added the immutable
  `RateLimiterConfig` contract and package-wide `RateLimiterBuilder`, which
  require the four Host integration boundaries, compose the existing runtime
  graph with a shared UTC default clock, register the Login/OTP/API Heavy policy
  presets, and preserve independent outer/fingerprint rotation inputs.
- Implemented Circuit Breaker state-machine recovery: OPEN requests
  short-circuit shared-backend work, recovery uses leased read-only health probes
  through HALF_OPEN, and the rolling re-entry guard is authoritative across all
  circuit states with exactly-once transition signals and remaining Retry-After.
  Added the additive `CircuitBreakerProbeStoreInterface`; the existing
  `CircuitBreakerStoreInterface` remains source-compatible.
- Implemented distributed account-attack correlation for Login and OTP pre-checks.
  The new snapshot DTO and additive snapshot store capabilities return the complete bounded
  logical K5 member set with fixed expiry, validate it fail-closed, preserve one previous
  generation through a current-only bridge, and keep previous state read-only. The 600-second
  four-device window blocks every involved K5 at HARD L2; its 30-minute N-1 WATCH prevents
  stable three-device gaming; and exactly the third 24-hour occurrence adds HARD L4 on K4.
  API Heavy, missing identity, and non-pre-check commands do not observe the rule. Flood state
  still advances and a distributed HARD candidate wins a concurrent flood SOFT candidate.
- Rotation-safe credential-spray correlation for Login and OTP pre-checks: the unchanged
  `CorrelationStoreInterface` remains the no-rotation base contract, while
  `CorrelationRotationStoreInterface` preserves previous history through current-secret bridge
  members, fixed TTLs, read-only previous state, and explicit
  missing-capability/corrupt-state failures.
- Credential-spray correlation for Login and OTP pre-checks using the optional opaque
  `correlationId` with `accountId` fallback, domain-separated HMAC members, a fixed K1 window,
  mandatory N-1 WATCH escalation, and trusted-session advisory K1 semantics.
- Standards-compliant read-only operational state API with point-in-time inspection that does not couple consumers to raw storage keys.
- Implemented the locked two-generation runtime integration for persistent K3/K5 active-block
  lookup and score fallback, and for K5 micro-cap current-authoritative atomic migration across
  outer-only, fingerprint-only, and both-rotated generations. `BudgetSeedStoreInterface` is
  required only when a valid Previous micro-cap must be migrated; missing capability continues
  through the existing failure semantics. Correlation/ephemeral fingerprint-secret rotation
  is implemented. Budget Owner-Safety orchestration is implemented for
  command eligibility, cooldown, known-device eligibility, Recovery Collision Guard, decision
  aggregation, and fail-fast removal.
- Standalone Composer package foundation for `maatify/php-rate-limiter`
- Initial package metadata and CI quality gate
- Locked Budget Owner-Safety architecture and public-contract decisions:
  - Budget is a decision candidate, never a fail-fast gate; aggregation stays `HARD_BLOCK > SOFT_BLOCK > ALLOW`
  - Budget-issued `SOFT_BLOCK` is decoupled from `RateLimitStoreInterface::block()` (not `BlockState`)
  - Explicit command eligibility: Login `recordFailure`/`checkOnly` only; OTP `recordFailure` only
  - Enforcement-owned budget cooldown (Login 3600s / OTP 7200s); budget `retryAfter` = remaining cooldown
  - Key-rotation survival for all budget state (K4 epoch/count, K5 micro-cap, cooldown marker) — no `max(v1,v2)` merge
  - Recovery Collision Guard keyed off the atomic returned budget count (one-shot L2, concurrency-safe)
- Declared additive capability interface `BudgetSeedStoreInterface::incrementBudgetWithSeed()` (extends `RateLimitStoreInterface`) for atomic budget-epoch hand-off across key rotation; the capability interface is additive and does not change `RateLimitStoreInterface`
- Implemented `BudgetSeedStoreInterface::incrementBudgetWithSeed()` with the locked `KEY_STRATEGY.md` §4.3.2 seeding semantics (existing V2 state wins, seed carries the epoch on first-time initialization, expired seed starts a fresh epoch); the test-support and consumer-verification stores expose the capability while `ThrowingRateLimitStore` remains base-contract only
- Added `BudgetSeedStore` contract and capability tests covering valid/expired/boundary seeds, no double-seeding, fixed-epoch preservation, and additive-capability compatibility
- K4 account budget now preserves its fixed 24h epoch and cumulative count across key rotation: budget reads are V2-first with V1 fallback (never `max(v1,v2)`), and a V1→V2 migration on writes uses the atomic `BudgetSeedStoreInterface::incrementBudgetWithSeed()` hand-off; when a migration is required but the store lacks the capability, the pipeline fails explicitly through the existing failure semantics instead of silently resetting the previous-secret budget. Persistent K3/K5 two-generation continuity and K5 micro-cap migration are now implemented across the coordinated current/previous generation model; correlation/ephemeral fingerprint-secret rotation is implemented.
- Locked the dual-fingerprint (fingerprint-secret rotation) architecture and the **additive** `previousFingerprintHash` contract (nullable, end-of-DTO, `DeviceIdentityDTO::previousFingerprintHash`) as the **previous-generation fingerprint component**, while `DeviceIdentityResolverInterface::resolve()` stays unchanged; the default resolver hashes the same normalized raw identity once with the current hasher and once with an optional previous hasher. Key continuity is modeled as **one coordinated current generation plus at most one previous generation** — previous outer `??` current outer, previous fingerprint `??` current fingerprint, previous generation present when `previousKeySecret` or `previousFingerprintHash` is non-null — covering outer-only, fingerprint-only, and both-rotated cases. Probing or merging arbitrary Cartesian historical combinations is forbidden, and overlapping generations are forbidden (a second rotation must not begin while the previous generation still needs enforcement continuity, `docs/DEVICE_FINGERPRINT.md` §5.1.6). Write-current / read-previous. K5 micro-cap becomes current/previous with current-authoritative atomic seeding and no `max()` merge. K3/K5 fingerprint-secret rotation and K5 micro-cap fingerprint-secret rotation = implemented. Correlation/ephemeral fingerprint-secret rotation = implemented. Normative ownership: `docs/DEVICE_FINGERPRINT.md` §5.1, `docs/KEY_STRATEGY.md` §4.3.3 / §4.5.2.
- Implemented the dual-fingerprint **public identity contract** (`docs/DEVICE_FINGERPRINT.md` §5.1). `DeviceIdentityDTO::previousFingerprintHash` is implemented as the nullable, additive last serialized field; the default `DeviceIdentityResolver` accepts an optional `?FingerprintHasher $previousHasher = null` after the current hasher. The default resolver builds the normalized raw identity exactly once (`v2|normalizedUa|normalizedClientFp|sessionDeviceId`), hashes it with both the current and (when configured) the previous hasher, and returns both hashes on the DTO; raw material is never stored, logged, or exposed on the DTO. Current implementation status: dual-fingerprint architecture = locked; `DeviceIdentityDTO.previousFingerprintHash` = implemented; default resolver optional previous hasher = implemented; K3/K5 pipeline generation integration = implemented; K5 micro-cap generation integration = implemented; correlation/ephemeral rotation = implemented. The old single-hasher constructor and the consumer integration API remain unchanged; `previousFingerprintHash` never alters `confidence`, `isTrustedSession`, `isDevicePreviouslyVerifiedForAccount`, or `isKnownForAccount` (`docs/DEVICE_FINGERPRINT.md` §5.1.4).
- Implemented host-provided signal `isDevicePreviouslyVerifiedForAccount` (default `false`) on `RateLimitContextDTO` and `DeviceIdentityDTO`, propagated by `DeviceIdentityResolver`, for known-device-for-account semantics without a trusted session; the host remains the sole authority and the RateLimiter performs no inference (no `K5` presence check, no `HIGH` confidence inference, no external storage query)

### Fixed
- Fixed fallback UA double-normalization so local fallback receives raw UA and applies normalization once.
- Fixed local fallback GC so cleanup removes only expired fixed-window buckets and preserves active buckets until natural rollover.

### Changed
- Reconciled the Device Fingerprint, Key Strategy, and Package Reference contracts:
  trusted sessions are `HIGH` without
  client hints, the default resolver uses bounded canonical browser-major UA
  values and no automatic header harvesting, client-fingerprint serialization
  is recursively deterministic with explicit package exceptions on failure, and
  the normalized identity schema is now `v2|...`; local fallback K2 uses the same
  UA source of truth.
- Corrected API Heavy enforcement semantics: K2 is limited to SOFT_BLOCK L1, K3 to HARD_BLOCK L2, and K1 to HARD_BLOCK L3; each API scope persists independently, K4/K5 are not enforced, equal N-1 thresholds are observed once at the highest represented level, and LOW-confidence moderate K3 enforcement targets K2.
- Score-threshold decisions now derive `retryAfter` from the package-owned `DecayCalculator`: active persisted block TTL remains authoritative, L3 hard decisions exit below L2, and `PenaltyLadder` persistence durations remain unchanged. The multiple-block-cycle pause is implemented.
- Normalized the pre-stable public namespaces and source topology to the canonical
  Single Capability layout (`Builder`, `Command`, `Config`, `Contract`, `DTO`, `Enum`,
  `Exception`, `Repository`, and `Service`) without changing runtime behavior or adding
  compatibility shims.
- Clarified the locked Budget Owner-Safety architecture:
  decision class wins before level/duration, a budget `SOFT_BLOCK` cannot upgrade hard
  properties, budget cooldown is tied to actual budget-soft issuance, Login `checkOnly`
  requires a would-be `ALLOW`, Recovery Collision Guard does not consume budget cooldown,
  and Anti-Equilibrium reads prior soft history before cooldown, then records only the
  final issued `SOFT_BLOCK` for future requests.
- Package licensing established as proprietary by Owner Decision before first release
- Expanded `BudgetConfigDTO` to the full policy-owned contract (threshold, block level, cooldown seconds, trusted-session floor, pre-check enforcement, known-device micro-cap, Recovery Collision Guard toggle) with defaults preserving current runtime semantics (`cooldown_seconds = 0`, `trusted_session_floor_level = 2`, `precheck_enforcement = true`, `known_device_micro_cap = 8`, `recovery_collision_guard_enabled = false`); locked Login/OTP preset values live in the policy objects, with the full contract in `docs/POLICIES.md`. Normative Budget Owner-Safety behavior is implemented in the runtime and covered by regression tests. Normative behavior lives in `docs/DECISION_MATRIX.md`.

[1.0.0-rc.3]: https://github.com/Maatify/php-rate-limiter/releases/tag/v1.0.0-rc.3
[1.0.0-rc.2]: https://github.com/Maatify/php-rate-limiter/compare/v1.0.0-rc.1...v1.0.0-rc.2
[1.0.0-rc.1]: https://github.com/Maatify/php-rate-limiter/releases/tag/v1.0.0-rc.1
