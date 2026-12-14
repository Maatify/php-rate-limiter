# Maatify Rate Limiter Usage Guide

This guide describes the current consumer contract of <code>maatify/php-rate-limiter</code>. It is a practical entrypoint; the [Package Reference](../../RATE_LIMITER_PACKAGE_REFERENCE.md) remains the canonical inventory and stable contract.

## Package Fit

Use this package when a host application needs deterministic, multi-signal enforcement for login, OTP/step-up, or API-heavy operations. The package evaluates a typed request context, applies a selected policy, and returns a typed decision that the host can enforce at its transport or application boundary.

The package is framework-agnostic and storage-agnostic. It does not require a specific HTTP framework, database, cache, queue, or dependency-injection container.

For IPv6, enforcement remains canonical at `/64`. The bounded `/48` → `/40` →
`/32` hierarchy is internal correlation detection for Spray and Churn only; it
does not create macro score or block keys, and the returned decision persists
only the current `/64` K1 or `/64 + UA` K2 state.

## Requirements

- PHP <code>^8.4</code>.
- PHP extensions <code>date</code>, <code>filter</code>, <code>hash</code>, <code>json</code>, <code>pcre</code>, and <code>random</code>.
- <code>maatify/exceptions</code> <code>^1.0</code>.
- <code>maatify/shared-common</code> <code>^1.0</code>.
- A Host-provided `FailureSignalEmitterInterface` and either the optional official Redis store with a Host-supplied command executor/client lifecycle or Host implementations of the storage contracts listed in [Integration Boundaries](#integration-boundaries).

The package is proprietary and is currently in pre-release development. Follow the applicable authorization or written license agreement before integrating it.

## Non-Goals

The package does not provide permanent bans, WAF/CDN behavior, advanced browser fingerprinting, user tracking across contexts, HTTP controllers, routes, middleware, permissions, UI dashboards, or export formats. It also does not own host account identity, authentication, or business lifecycle state.

## Default Composition

The Production Default Path is a typed `RateLimiterConfig` composed with the
official `RedisFullCapabilityStore` or a Host adapter implementing
`FullCapabilityStoreInterface`, then passed through
`RateLimiterBuilder::fromFullCapabilityStore()`. The Host retains ownership of
the Redis client/connection lifecycle and supplies its command executor. The
package supplies the internal orchestration, UTC default clock, default
identity resolver, and three policy presets.

```php
use Maatify\RateLimiter\Builder\RateLimiterBuilder;
use Maatify\RateLimiter\Config\BlockPolicyInterface;
use Maatify\RateLimiter\Config\RateLimiterConfig;
use Maatify\RateLimiter\Contract\FailureSignalEmitterInterface;
use Maatify\RateLimiter\Repository\FullCapabilityStoreInterface;

// Non-standalone integration excerpt: Host supplies required active secrets,
// store, and emitter; previous rotation secrets and $customPolicy are optional
// (may be omitted or null for the default graph without rotation).
// FullCapabilityStoreInterface alone is not sufficient for build(): the concrete
// store must also implement E1KeyspaceStoreInterface (yielding a distinct, stable,
// idempotent e1Keyspace() view preserving required capabilities per DEC-046),
// SnapshotFencedScoreStoreInterface, ScoreReplaceStoreInterface, and
// CircuitBreakerStateCasStoreInterface (RedisFullCapabilityStore implements all
// of them; see Build-time capability preflight in RATE_LIMITER_PACKAGE_REFERENCE.md).
// Any optional $customPolicy passed here must be a non-admission policy compatible
// with this config/store; ADMISSION_RESERVATION policies require the documented
// Admission config fields and Admission store capabilities (DEC-048/049).
/** @var FullCapabilityStoreInterface $fullCapabilityStore */
/** @var FailureSignalEmitterInterface $failureSignalEmitter */
/** @var string $activeKeySecret */
/** @var string $activeFingerprintSecret */
/** @var string|null $previousKeySecret Optional previous outer key secret for rotation. */
/** @var string|null $previousFingerprintSecret Optional previous fingerprint secret for rotation. */
/** @var BlockPolicyInterface|null $customPolicy Optional non-admission policy override. */

$config = new RateLimiterConfig(
    keySecret: $activeKeySecret,
    fingerprintSecret: $activeFingerprintSecret,
    environmentScope: 'production',
    previousKeySecret: $previousKeySecret ?? null,
    previousFingerprintSecret: $previousFingerprintSecret ?? null,
);

$builder = RateLimiterBuilder::fromFullCapabilityStore(
    $config,
    $fullCapabilityStore,
    $failureSignalEmitter,
);
if (isset($customPolicy)) {
    $builder = $builder->withPolicy($customPolicy); // Optional typed policy extension.
}
$limiter = $builder->build();
```

For the official Redis adapter, construct `RedisFullCapabilityStore` with the
Host-owned `RedisCommandExecutorInterface` (or
`CallableRedisCommandExecutor`) and pass that store as
`$fullCapabilityStore`.

The Host owns the Redis client and connection lifecycle, and the executor
returns the client's native result, for example phpredis `rawCommand()`. The
Host does not normalize phpredis reply semantics: the official Redis store
accepts a `PING` of `'PONG'` or `true`, and reads circuit state through an
internal atomic tagged Redis read so that a missing key and a Redis error stay
distinguishable (DEC-018). Only identified transport outages should be mapped
to `BackendFailureException`; other client exceptions must propagate.

### Advanced multi-store composition

Consumers that intentionally own separate storage boundaries may use the
lower-level multi-store constructor:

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
// idempotent e1Keyspace() views preserving required capabilities per DEC-046; see
// "Account-scope E1 and the breaking pre-Stable boundary (DEC-046)" below) plus
// their Builder preflight capabilities (including rotation and
// BudgetSeedStoreInterface when previous secrets are non-null), while a separate
// $circuitBreakerStore requires CircuitBreakerProbeStoreInterface and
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

`FullCapabilityStoreInterface` is an aggregate contract with no methods of its
own. The package includes an optional built-in non-clustered Redis store; the Host
owns the concrete client and supplies its command executor. No Redis client or
`ext-redis` runtime dependency is added, and the existing multi-store constructor
remains valid.

Secrets are explicit and independently rotatable. `RateLimiterConfig` rejects empty or whitespace-only active, previous, and environment values without trimming valid caller input. The builder does not create a service container or no-op production adapters. Use `withClock()`, `withDeviceIdentityResolver()`, `withPolicy()`, or `withSimpleThrottlePolicy()` only for the targeted overrides defined by the public contract; low-level constructors remain the Advanced Path.

`build()` returns `CompositeRateLimiterRuntimeInterface`, and the result remains assignable to both `RateLimiterRuntimeInterface` and `RateLimiterInterface` for every existing consumer.

## Migrating from an Embedded or Legacy Rate Limiter

Use this bounded migration sequence when replacing an embedded copy or legacy
Host implementation with the package:

1. Remove the embedded PSR-4 mapping and any package shadow copy from the Host.
2. Install `maatify/php-rate-limiter` as the real Composer dependency under the
   Host's approved repository policy.
3. Keep the Host-owned Redis client, connection, lifecycle, credentials, and
   transport/application response handling in the Host.
4. Compose the official `RedisFullCapabilityStore` (or a Host adapter that
   implements `FullCapabilityStoreInterface`) through
   `RateLimiterBuilder::fromFullCapabilityStore()`.
5. Move Host policy differences into the public typed policy extension surfaces
   such as `withPolicy()` and `withSimpleThrottlePolicy()`; do not fork package
   internals or add Host-specific types to the generic contract.
6. Replace copied K4/lifecycle internals with the public DEC-007
   `RateLimiterRuntimeInterface::claimPostPunishmentReentry()` marker claim
   before the Host-owned application handoff (see
   `PostPunishmentReentryClaimInterface`).
7. Replace direct score or internal-key reads with the DEC-012 public
   `buildOperationalReader()` path and its typed operational snapshots.
8. Stop the legacy embedded writer and perform a clean cutover to the
   package-owned persistence namespace.
9. Make the package runtime the only writer; do not reconstruct package keys in
   the Host or copy lifecycle Lua.
10. Run the package Consumer Verification Harness together with the Host's
   integration and production-path verification before removing the legacy
   path.

The package owns the rate-limit policy/runtime contracts, typed DTOs and
results, key and namespace semantics, public lifecycle handoff, operational
read contracts, and the official Redis store implementation. The Host owns
request/account/session truth, Redis client and connection lifecycle, transport
responses, authorization, dashboards, logging destinations, and application
business transactions. Host-specific classes remain integration code; they are
not part of this framework-agnostic consumer contract.

If a real consumer must preserve active legacy enforcement state instead of
performing a clean cutover, do not invent a Host migration. Require a
separately designed and approved migration contract before implementation.

## Simple Fixed-Window Throttling

Beside the score-based model above, the package owns a first-class generic/simple fixed-window throttling capability (see `docs/SIMPLE_THROTTLING.md` for the complete contract). It answers a common, narrower requirement — allow up to N events in an interval, then deny until that interval ends — without translating the request into score thresholds, decay, or the progressive penalty ladder.

```php
use Maatify\RateLimiter\Builder\RateLimiterBuilder;
use Maatify\RateLimiter\Config\FixedWindowThrottlePolicy;
use Maatify\RateLimiter\Config\RateLimiterConfig;
use Maatify\RateLimiter\Contract\FailureSignalEmitterInterface;
use Maatify\RateLimiter\Repository\CircuitBreakerStoreInterface;
use Maatify\RateLimiter\Repository\CorrelationStoreInterface;
use Maatify\RateLimiter\Repository\RateLimitStoreInterface;

// Non-standalone integration excerpt: Host supplies config, stores satisfying
// their respective build() preflight capabilities ($rateLimitStore and
// $correlationStore must also implement E1KeyspaceStoreInterface with distinct,
// stable, idempotent e1Keyspace() views preserving required capabilities per
// DEC-046; a separate $circuitBreakerStore does not require E1KeyspaceStoreInterface),
// emitter, and non-blank customer subject.
/** @var RateLimiterConfig $config */
/** @var RateLimitStoreInterface $rateLimitStore */
/** @var CorrelationStoreInterface $correlationStore */
/** @var CircuitBreakerStoreInterface $circuitBreakerStore */
/** @var FailureSignalEmitterInterface $failureSignalEmitter */
/** @var string $customerId */

$limiter = (new RateLimiterBuilder($config, $rateLimitStore, $correlationStore, $circuitBreakerStore, $failureSignalEmitter))
    ->withSimpleThrottlePolicy(new FixedWindowThrottlePolicy(
        name: 'checkout_attempts',
        limit: 3,
        intervalSeconds: 60,
    ))
    ->withSimpleThrottlePolicy(new FixedWindowThrottlePolicy(
        name: 'api_cost',
        limit: 10,
        intervalSeconds: 60,
    ))
    ->build();

$result = $limiter->consume('checkout_attempts', $customerId);
$weightedResult = $limiter->consume('api_cost', $customerId, 5);
```

`$limiter->consume(string $policyName, string $subject, int $cost = 1): SimpleRateLimitResultDTO` is the one atomic enforcement operation exposed by the current simple-throttling contract. The cost must be positive, defaults to `1`, is supplied per consume, and is not part of state identity; in the example above, each policy is registered explicitly first — on a fresh window, `$result` consumes `1` of `3` units (`allowed: true`, `remaining: 2`, `failureMode: 'NORMAL'`) and `$weightedResult` consumes `5` of `10` units (`allowed: true`, `remaining: 5`, `failureMode: 'NORMAL'`), while a subsequent weighted call exceeding the remaining quota returns `allowed: false` (`failureMode: 'NORMAL'`). There is no default simple policy: a Host opts in explicitly, and registering none leaves the score-based runtime unchanged. `SimpleRateLimitResultDTO` exposes `allowed`, `limit`, `remaining`, `retryAfter`, `resetAt`, and `failureMode` (`NORMAL` or `FAIL_CLOSED`); it is a dedicated result contract, separate from `RateLimitResultDTO`. It does not use score-model semantics or create authentication-budget or correlation semantics, but it persists its own fixed-window state by reusing the existing budget-epoch persistence primitives under a separate namespace. Package-owned contract failures (unregistered policy name, blank subject, non-positive cost, missing `BudgetSeedStoreInterface` for rotation migration, or an unrepresentable fixed reset boundary) raise `RateLimiterException`. Store-level refusals (malformed persisted state or a counter increment exceeding `PHP_INT_MAX`) propagate unchanged according to the store/executor contract (DEC-018) rather than becoming a quota denial or `FAIL_CLOSED`. `FAIL_CLOSED` answers an operational backend failure only — a store call that raises `BackendFailureException` — returning `remaining = 0` and `null` `retryAfter`/`resetAt` without asserting persisted state (see `docs/SIMPLE_THROTTLING.md` §4 and §7). See `examples/simple-fixed-window.php` for a complete runnable example.

## Primary Public Calls

The normal consumer path uses these public types:

1. Build a <code>RateLimitContextDTO</code> from host-owned request and identity signals.
2. Select a <code>RateLimitCommand</code> with <code>checkOnly()</code>, <code>recordFailure()</code>, or <code>recordSuccess()</code>.
3. Call <code>RateLimiterInterface::limit()</code> on the <code>RateLimiterInterface</code> returned by <code>RateLimiterBuilder::build()</code>.
4. Handle the returned <code>RateLimitResultDTO</code> and its <code>decision</code>, <code>blockLevel</code>, <code>retryAfter</code>, <code>failureMode</code>, and optional <code>metadata</code>.

The available policy preset names are <code>login_protection</code>, <code>otp_protection</code>, and <code>api_heavy_protection</code>. The package reference documents the full DTO and extension inventory.

For <code>api_heavy_protection</code>, K2 minor overuse returns at most <code>SOFT_BLOCK</code> L1, K3 moderate overuse returns <code>HARD_BLOCK</code> L2, and K1 severe overuse returns <code>HARD_BLOCK</code> L3. The preset does not enforce account K4 or account/device K5 blocks. When K3 has LOW device confidence, a moderate signal remains a hard L2 decision and is persisted against K2.

## Inputs and Outputs

<code>RateLimitContextDTO</code> accepts the request IP, user agent, optional account identifier, optional host-provided client fingerprint data that is already normalized, bucketed, and low-entropy, optional session device identifier, trust flags, headers, and the host-owned previously-verified-device signal. The default resolver does not automatically collect or inspect request headers.

<code>RateLimitCommand</code> expresses intent rather than transport semantics:

- <code>checkOnly()</code> evaluates without recording a success or failure event. Authentication pre-checks may update bounded credential-correlation state, so this command is not globally read-only.
- <code>recordFailure()</code> evaluates and records the applicable failure signals.
- <code>recordSuccess()</code> records a successful operation and returns the current <code>RateLimitResultDTO</code>; it does not bypass an already active block.

<code>RateLimitResultDTO</code> returns <code>ALLOW</code>, <code>SOFT_BLOCK</code>, or <code>HARD_BLOCK</code>. The host owns the final response, retry handling, logging, and user-facing presentation.

### Identity inputs

These fields apply to every policy. The admission section below adds `clientInstanceId` and `admissionCredential` for policies that opt in.

* **`accountId`**: an account is present when `accountId` is a non-empty string, `"0"` included; `null` and `""` are both absence, and no account scope (K4, K5, the account budget, the account correlation, the account fallback dimension) is derived for them (#185, F-185-03). Every path of the package (evaluation, operational reader, fallback, admission, re-entry) applies this one definition, and the same rule governs `correlationId` and `fingerprintHash`.
* **`clientFingerprint`**: Host-normalized, bucketed, low-entropy fields that stay stable for one client. They enter the DeviceFP. Distinct DeviceFP values on one IP prefix + user agent count toward the churn rule (Decision Matrix §5.3), so values that vary per request make one client look like many. Do not pass per-request or high-entropy values.
* **`sessionDeviceId`**: pass it only after authentication, bound to the authenticated account, and set `isSessionTrusted` only when the Host has verified that binding (Device Fingerprint §3.3). The default resolver folds a non-empty value into the DeviceFP without checking trust, so a value taken from an unauthenticated request lets the caller choose its DeviceFP.
* **`correlationId`**: the stable, opaque subject of an attempt, typically the submitted login identifier. Credential-spray correlation uses `correlationId` when it is present, else `accountId` when it is present, else no subject (Key Strategy §6.1); `null` and `""` are absence for both, so `correlationId` `""` falls back to the account (#185, F-185-04). Supply it whether or not the account exists, and keep it stable for the same submitted identifier.
* **Missing DeviceFP.** The default `DeviceIdentityResolver` always produces a fingerprint, so the Decision Matrix rules for a missing DeviceFP (§2.2, §2.2.1, §2.4.1.2, §3.1, §3.1.1) apply only with a custom resolver that can return none. A custom resolver's `fingerprintHash` follows the same presence rule as `accountId`: `"0"` is a fingerprint, `null` and `""` are a missing DeviceFP (#185, F-185-04).

### Retry-After Semantics

The returned <code>retryAfter</code> has four distinct contracts:

- An active persisted block returns the remaining persisted block TTL. It is authoritative and is not combined with score decay.
- A score-derived <code>SOFT_BLOCK</code> returns the time until the score is below L1. A score-derived <code>HARD_BLOCK</code>, including L3, returns the time until the score is below L2. <code>DecayCalculator</code> uses the package-owned account, device, and IP intervals together with the stored score timestamp and elapsed partial interval. Retained multiple-block-cycle pauses are subtracted from elapsed decay, and an active pause's remaining time is added to score-derived Retry-After only while a decay wait remains. Whole decay points use exact integer division of the effective elapsed seconds.
- A budget result returns the remaining budget cooldown. Correlation, flood, credential-spray, and other non-score decisions retain their own existing retry rules.
- A bounded local-fallback denial (<code>fallback_limit_exceeded</code>) returns the largest remaining fixed-window time among the fallback dimensions that denied the same evaluation. It is a wait hint, not an acceptance guarantee.

Refused requests that reach scoring still count on K2 (API Heavy). In the official API Heavy policy (<code>api_heavy_protection</code>, which declares the <code>API_OVERUSE</code> capability; the policy name, not the capability identifier, is what <code>RateLimitCommand</code> selects), a normal request that reaches the K2 scoring update (for example <code>recordSuccess()</code>) is still scored when a score-derived <code>SOFT_BLOCK</code> refuses it; the refusal does not suppress that eligible update, so scoring continues without a fixed small policy ceiling. <code>checkOnly()</code> is different: it evaluates existing scores and can persist restrictions but does not record K2 scoring, so a refused <code>checkOnly()</code> does not itself increment K2 and was not measured (measured on the official <code>api_heavy_protection</code> preset with <code>recordSuccess('api_heavy_protection')</code> and a K2 threshold of 3: 180 seconds at the first refusal, then +180 per refused request in that sequence, 1,980 seconds at the eleventh). That is a measured sequence, not a per-request growth guarantee: elapsed decay, request cost and timing, saturation, and decision-class changes all affect the wait. This is intended behavior (#98, #183): counting refused attempts prevents probing. Hosts and clients must honor <code>retryAfter</code> and not retry before it. Within the valid native integer domain the wait is computed exactly; it saturates at <code>PHP_INT_MAX</code> only when the exact wait exceeds it, and that saturation of the returned wait does not itself cap or change the stored score. That exactness is of the whole-second duration from the clamped effective elapsed <code>max(0, (now - updatedAt) - elapsedPause)</code> (DEC-003 item 5): a last update ahead of now or an excess pause gives no decay credit, and clock skew or a backward step can move the actual crossing time (FAILURE_SEMANTICS.md §2.5), so it is not an unconditional real-time deadline. The same scoring path for other score keys and policies was not measured in #181. For policies that do not opt into admission, shared-key exposure behind NAT is the DEC-050 posture (superseding DEC-027).

The response retry time is independent from persistence: score-derived results may use a decay wait while the persisted block continues to use the configured <code>PenaltyLadder</code> duration.

## Host-Owned Diagnostic Logging

Writing a diagnostic log line is Host responsibility. In the #263 study, real calls with a full request context wrote nothing to the PHP channels it measured: standard output, the `error_log` file, and PHP notices (S07). That observation covers those calls and channels only. Two Host paths can write a line: the code that handles the returned `RateLimitResultDTO`, and a Host-supplied `FailureSignalEmitterInterface`. The package calls `emit()`, and a line exists only where the Host's emitter is written to produce one (S14).

Two public JSON contracts are different and must not be mixed. `RateLimitContextDTO` serializes with the context fields the Host gave it, such as headers, the fingerprint, and admission inputs (S09). `RateLimitResultDTO` can include diagnostic `metadata` when it is present; in S10, a result with synthetically built metadata carried a permit and a post-punishment re-entry identifier into the serialized line (the metadata was built by hand, so S10 shows what a serialization can carry, not when a real result does). Serializing either object is therefore not a logging format, and the Host chooses the diagnostic record field by field:

- Do not pass the request context, the whole result, `metadata`, headers, fingerprints, identifiers, credentials, or permit and re-entry values to the logger.
- Apply the same explicit field selection inside a Host `FailureSignalEmitterInterface` that writes to a log.
- Take the policy name from Host configuration (the name the Host registered or selected for this call), never from request input.

The record below has exactly five keys. It maps `decision` and `failureMode` through explicit value lists and replaces any other value with `unrecognized`. It keeps `null` as `null` and leaves `retryAfter` in seconds.

```php
use Maatify\RateLimiter\DTO\RateLimitResultDTO;

final class DiagnosticLogRecord
{
    private const DECISIONS = [
        RateLimitResultDTO::DECISION_ALLOW,
        RateLimitResultDTO::DECISION_SOFT_BLOCK,
        RateLimitResultDTO::DECISION_HARD_BLOCK,
    ];

    private const FAILURE_MODES = ['NORMAL', 'DEGRADED_MODE', 'FAIL_OPEN', 'FAIL_CLOSED'];

    /**
     * @param string $policyName A name from Host configuration, never from request input.
     *
     * @return array{policy: string, decision: string, failureMode: string, blockLevel: ?int, retryAfter: ?int}
     */
    public static function fromResult(string $policyName, RateLimitResultDTO $result): array
    {
        return [
            'policy' => $policyName,
            'decision' => \in_array($result->decision, self::DECISIONS, true) ? $result->decision : 'unrecognized',
            'failureMode' => \in_array($result->failureMode, self::FAILURE_MODES, true) ? $result->failureMode : 'unrecognized',
            'blockLevel' => $result->blockLevel,
            'retryAfter' => $result->retryAfter,
        ];
    }
}

// $policyName comes from the Host's own configuration, for example the policy it passed for this call.
$logger->info('rate_limit', DiagnosticLogRecord::fromResult($policyName, $result));
```

This is Host code, not a package class, and it is not a complete logging policy: the destination, retention, and sampling stay with the Host. The study measured the PHP channels above (S07), a synthetic-metadata serialization (S10), and the emitter call versus the Host's line write (S14).

## Integration Boundaries

The package supplies the optional official `RedisFullCapabilityStore` for one logical
non-clustered Redis server running **Redis 7.0 or newer**. Request-atomic storage
uses `PEXPIRETIME`, Redis `TIME` for physical key expiry, and `redis.acl_check_cmd`
before applying the write plan. See [Redis account permissions](../FAILURE_SEMANTICS.md#27-request-save-and-the-redis-acl-dec-042).
Consumers selecting that store provide a
`RedisCommandExecutorInterface` implementation, such as
`CallableRedisCommandExecutor`, backed by a Host-owned Redis client and connection
lifecycle. Consumers selecting another backend supply the following storage
implementations:

- <code>RateLimitStoreInterface</code>: counters, blocks, and budget state with the atomicity and TTL behavior required by the package.
- <code>CorrelationStoreInterface</code>: source-compatible base contract for distinct sets and watch flags.
- <code>BoundedCorrelationStoreInterface</code>: required additive capability for bounded device-cap, churn, dilution, and no-rotation spray observations; the Builder rejects a correlation store missing it at <code>build()</code>, unconditionally.
- <code>BoundedCorrelationRotationStoreInterface</code>: required additive capability when a current/previous generation observation is active; it preserves previous state through a current-only bridge. The Builder rejects a correlation store missing it at <code>build()</code> whenever a previous generation is configured.
- <code>BoundedCorrelationSnapshotStoreInterface</code>: required additive capability for policies declaring <code>PolicyCapabilityEnum::DISTRIBUTED_ACCOUNT</code> (such as the official Login and OTP presets, or an opting-in custom policy) without a previous generation.
- <code>BoundedCorrelationSnapshotRotationStoreInterface</code>: required additive capability for distributed-account snapshots when a previous generation is active. The Builder rejects a correlation store missing the applicable snapshot capability at <code>build()</code> for any policy declaring <code>PolicyCapabilityEnum::DISTRIBUTED_ACCOUNT</code> — official or custom.
- <code>CorrelationRotationStoreInterface</code>: additive capability for rotated WATCH state and the existing credential-spray rotation primitives.
- <code>CircuitBreakerStoreInterface</code>: circuit-breaker state persistence.
- <code>CircuitBreakerProbeStoreInterface</code>: additive atomic per-policy
  recovery-probe lease; required by the Production Default Path, so the Builder
  rejects a circuit-breaker store missing it at <code>build()</code> instead of
  waiting for a recovery probe to become eligible.
- <code>FailureSignalEmitterInterface</code>: Host-owned, non-reentrant sink for circuit-breaker and failure-mode transition signals (`CB_OPENED`, `CB_RECOVERED`, `CB_RE_ENTRY_VIOLATION` — distinct from `CRITICAL_RE_ENTRY_VIOLATION` in guard-denial `RateLimitResultDTO` metadata). Signal delivery does not alter the decision, prove persistence, guarantee cluster-wide exactly-once delivery, or trigger rollback; see [Failure Semantics §5.2–§5.3](../FAILURE_SEMANTICS.md#53-re-entry-guard-action) for path-specific timing and callback throwable boundaries.
- <code>HardBlockCycleStoreInterface</code>: atomic Current-only persistence and transition tracking for every persisted L2+ block, plus read-only Current/Previous decay-pause state. The Builder rejects a rate-limit store missing it at <code>build()</code> unconditionally for the Production Default Path: the score runtime's generic bounded-correlation enforcement (churn, dilution, and related correlation-rule paths) can produce a persisted L2+ candidate independently of any policy's own score thresholds or budget configuration, so this is not something a policy-shape inspection can safely rule out.
- <code>PunishmentLifecycleStoreInterface</code>: generation-bound authentication K4 score, punishment-evidence, and one-shot claim capability.
- <code>FullCapabilityStoreInterface</code>: aggregate contract including the punishment lifecycle capability; custom implementers must add its methods.
- <code>SnapshotFencedScoreStoreInterface</code> (caller-time mirror <code>CallerTimeSnapshotFencedScoreStoreInterface</code>): the score write fenced by its snapshot, for a write that carries a decay credit. It is not part of <code>FullCapabilityStoreInterface</code>; <code>RedisFullCapabilityStore</code> implements it, and <code>build()</code> requires it of a custom store whenever a registered policy writes a score (#185, F-185-08, DEC-030).
- <code>CircuitBreakerStateCasStoreInterface</code> and <code>ScoreReplaceStoreInterface</code> (caller-time mirror <code>CallerTimeScoreReplaceStoreInterface</code>): the circuit-breaker save fenced by the version that was read, and an atomic write that returns the score it replaced (the repeated-missing-fingerprint marker). Neither is part of <code>FullCapabilityStoreInterface</code>; <code>RedisFullCapabilityStore</code> implements both. <strong>Upgrade note for a custom store:</strong> <code>build()</code> requires the first of the circuit-breaker store, and the second of the rate-limit store while a policy with <code>k4_repeated_missing_fp &gt; 0</code> is registered (both package authentication presets), and names the missing interface (#185, F-185-17, F-185-18, DEC-031).
- <code>OperationalReadOnlyStoreInterface</code> (caller-time mirror <code>CallerTimeOperationalReadOnlyStoreInterface</code>): block and budget reads that write nothing, for Operational Read; an expired key is absent and stays where it is. It is not part of <code>FullCapabilityStoreInterface</code>; <code>RedisFullCapabilityStore</code> implements it. <strong>Upgrade note for a custom store:</strong> <code>buildOperationalReader()</code> requires it and names it when it is missing; a store that never deletes on read can return its <code>checkBlock()</code> / <code>getBudget()</code> (#185, F-185-26, DEC-032).
- <code>CallerTimeRateLimitStoreInterface</code>, <code>CallerTimeBudgetSeedStoreInterface</code>, <code>CallerTimeCorrelationStoreInterface</code>, <code>CallerTimeCorrelationRotationStoreInterface</code>, <code>CallerTimeBoundedCorrelationStoreInterface</code>, <code>CallerTimeBoundedCorrelationRotationStoreInterface</code>, <code>CallerTimeBoundedCorrelationSnapshotStoreInterface</code>, <code>CallerTimeBoundedCorrelationSnapshotRotationStoreInterface</code>, <code>CallerTimePunishmentLifecycleStoreInterface</code>: optional additive capabilities, one per contract above that has no time parameter (#153 phase 2, DEC-016 application note). Each method receives the request's time (`$now` in seconds, or `$nowMilliseconds` where the operation derives a millisecond lifetime), which is then the only time the store stores or compares for **logical** timestamps and deadlines (physical key lifetimes stay relative on the Redis clock). The runtime calls them when the store implements them, and the existing methods otherwise. The official Redis store implements all nine. A Host store that does not implement them keeps its own time source: if that time differs from the Host clock, the effects described in [Failure Semantics §2.5](../FAILURE_SEMANTICS.md) apply to that store, with the difference as their bound.
- <code>CallerTimeDecimalMillisecondsCorrelationRotationStoreInterface</code>, <code>CallerTimeDecimalMillisecondsBoundedCorrelationRotationStoreInterface</code>, <code>CallerTimeDecimalMillisecondsBoundedCorrelationSnapshotRotationStoreInterface</code>, <code>CallerTimeDecimalMillisecondsPunishmentLifecycleStoreInterface</code>: optional additive capabilities for the six operations above that take <code>int $nowMilliseconds</code> (DEC-039, #215). A current epoch value in milliseconds does not fit a native integer where <code>PHP_INT_SIZE</code> is 4, so each interface adds the same operation under a separately named method (<code>…AtMilliseconds</code>) that receives the time as a canonical decimal string: <code>0</code> or digits without a leading zero, at most <code>9007199254740991</code>; the second is the decimal without its last three digits (<code>0</code> when it has three digits or fewer). The runtime prefers it. A store that implements only the existing <code>CallerTime…</code> interface is called exactly as before when the value fits a native integer, which on 64-bit PHP is always; on 32-bit PHP, when it does not, the runtime throws <code>RateLimiterException</code> before calling it and never substitutes another clock. A store that implements neither keeps its own clock. <strong>Migration for a custom store:</strong> nothing on 64-bit; to support 32-bit, implement the decimal interface that mirrors each caller-time interface already implemented and keep the existing methods, which stay valid. The official Redis store implements all four.
- <code>RequestAtomicStoreInterface</code>: optional capability that saves one overlaid evaluation request atomically on that store (<code>transactRequest()</code>, DEC-051, superseding DEC-037). <code>RedisFullCapabilityStore</code> implements it, and the pipeline uses it only when the rate-limit store and the correlation store are the same object (there is no cross-store atomicity across separately composed stores—each separate store uses its own write/save semantics—and independent admission outcome settlement stays outside this held save). A custom store that implements it must hold overlaid writes back, save all or none only over a complete provable unchanged read set, run the repeatable evaluation again after a verified conflict in trusted held state within a bound, and throw <code>RateLimitConcurrencyException</code> with held writes unsaved when the bound is reached; an error over state that is still current is thrown unchanged, no rollback is promised if Redis errors after writes begin, and a <code>BackendFailureException</code> is not retried (raised before the save was applied it leaves held writes unsaved; raised while awaiting the save's reply, the save may have been applied in full, so the outcome is unknown, never partial). The limits of the official store (32 evaluations, a pause of up to 16 ms, a 500 ms default budget set by <code>requestRetryBudgetMilliseconds</code>) are its own, not part of the interface. A store that does not implement it keeps sequential writes.

  A callback must not assume that catching an overlay step's error permits saving its other changes. The official Redis
  store rejects normal return after such an incomplete step with its first native/decoding/validation error, without
  verify/retry/commit; observed backend followed by normal return throws the first backend failure. With observed
  backend, a later callback Throwable is thrown unchanged without verify/retry, as are explicit backend/overlap errors.
  Otherwise only a proven conflict in trusted held state permits retry. When verify is reached, only 0/'0' proves
  conflict and 1/'1' means unchanged; other replies throw non-backend
  `RateLimiterException('Malformed request verify response.')` without retry. Executor errors propagate unchanged, and
  verification failure takes precedence over the callback error. Unknown reads alone never
  justify retry or save. A custom store with provable reads may implement that guarantee differently. PING, independent
  admission outcome claims, ownership and unknown outcome after a lost commit reply keep their documented boundaries.
  See [failure semantics](../FAILURE_SEMANTICS.md#261-complete-read-sets-before-request-save-dec-051) and DEC-051.

- <code>ClockInterface</code> from <code>maatify/shared-common</code>: current time and timezone. When composed through <code>RateLimiterBuilder</code>, <code>RequestScopedClock</code> samples the Host clock once per <code>limit()</code>, <code>claimPostPunishmentReentry()</code>, or <code>consume()</code> call and passes that logical sample to caller-time store operations (DEC-016). Stores without the additive <code>CallerTime*</code> capabilities keep their own backend clock (<code>CallerTimeStore</code>), advanced/direct pipelines outside the builder must supply their own request-scoped clock if single-sample enforcement is desired, operational readers (<code>RateLimitOperationalReader</code>, <code>SimpleRateLimitOperationalReader</code>) sample the Host clock independently per read rather than as an atomic cross-key snapshot, and physical Redis key lifetimes/expiry bookkeeping stay on the Redis clock. **Host duty: a fleet that shares one store shares one time source.** The offset between two Hosts' clocks (or a backward clock step) bounds the effects in [Failure Semantics §2.5](../FAILURE_SEMANTICS.md), including a `RateLimiterException` on the bounded correlation snapshot for at most that offset after a window is written.

The host may also provide a custom <code>DeviceIdentityResolverInterface</code> or a custom <code>BlockPolicyInterface</code> through the builder's targeted overrides. A same-name policy replaces the matching default, while a new name is added. A configured previous fingerprint generation is reachable either through <code>RateLimiterConfig::previousFingerprintSecret()</code> (consumed by the package default resolver) or through a Host-supplied custom resolver: <code>DeviceIdentityDTO</code> publicly permits a non-null <code>previousFingerprintHash</code> regardless of which resolver produced it, so the Builder conservatively treats a configured custom resolver as capable of producing one. <code>BudgetSeedStoreInterface</code> is an additive storage capability used when a host store supports atomic budget-epoch seeding during key rotation; the Builder rejects a rate-limit store missing it at <code>build()</code> whenever the configured graph can genuinely reach a previous-generation budget or simple-window migration (a previous outer-key generation with an account-budget policy or a registered simple throttle policy, or a reachable previous fingerprint generation with a known-device-micro-cap policy) — see [Build-time capability preflight](../../RATE_LIMITER_PACKAGE_REFERENCE.md#build-time-capability-preflight-dec-010) for the complete matrix.

The package owns enforcement decisions, key construction, scoring, decay, bounded correlation logic, budget eligibility, circuit-breaker behavior, result semantics, and the official Redis persistence semantics. The Host owns the Redis client and connection lifecycle for that store, custom storage implementations when selecting another backend, account and session truth, transport response behavior, authorization, logging destinations, and cross-domain reporting.

### Generation-bound authentication re-entry

Login and OTP default policies use DEC-007. Build them with a store that
implements `PunishmentLifecycleStoreInterface`; the Builder fails early when
that capability is missing. A valid `checkOnly` ALLOW may contain public
`postPunishmentReentry` metadata, and the package provides at-most-once claim
marker acceptance for that retained valid lifecycle identity through
`RateLimiterRuntimeInterface::claimPostPunishmentReentry()` before the Host
executes its own application handoff effect. Neither the marker nor the boolean
return makes a downstream Host business effect atomic with the package or
guarantees exactly-once external completion. Hosts must not reconstruct package
keys or generation state. API Heavy and custom non-opt-in policies are
unaffected.

This is a public workflow, not a storage recipe: `checkOnly()` may return
`postPunishmentReentry` metadata only after a coherent unblocked generation
check, and the host passes that metadata to
`claimPostPunishmentReentry()`. For one retained valid lifecycle identity
(including across the supported single Previous outer-secret generation, while
keeping writes Current-only and Previous read-only), an accepted claim returns
`true` at most once while leaving evidence intact, and an ordinary miss or
replay returns `false` without confirming that a Host-side effect completed.
Explicit failures (ineligible policy, circuit/guard refusal, missing capability,
malformed state, or operational backend failure) raise an exception; an
exception after the store marker may have committed (such as a lost reply or a
post-claim `reportSuccess()` failure) leaves marker consumption unknown rather
than proven unconsumed. A newer mutation, rotation mismatch, or active K4 block
suppresses metadata. The Redis store judges these checks at the request's time
(the Host clock, read once per call) inside one atomic publication primitive,
so hosts must not reproduce them with separate reads and writes.

The base <code>CorrelationStoreInterface</code> keeps its existing signatures, while bounded
distinct observations (device-cap, churn, dilution, and no-rotation spray) require the additive
<code>BoundedCorrelationStoreInterface</code> even without a previous key secret. Its concrete
implementation must establish the first window TTL atomically and must not refresh that TTL on
later writes. During key-secret rotation, distinct observations use
<code>BoundedCorrelationRotationStoreInterface</code>. WATCH requires
<code>CorrelationRotationStoreInterface</code> only for a distinct Previous: Current is writable
and Previous is read-only. Byte-identical WATCH keys perform one ordinary increment at the same
caller time, without double counting, an extra capability requirement in the pipeline, or
refreshing an active TTL (DEC-052). DISTINCT rotation keeps its existing current-secret bridge
and read-only Previous contract (at distinct physical keys, observing a Previous member causes
no logical growth or Previous-TTL refresh while permitted Current carry-forward may populate
Current within the cap; active aliased Previous sets remain strictly read-only); bridge TTL is
capped by the previous remaining TTL. Bounded device-cap windows are 900 seconds with caps of
10 members per account+IP scope (optional, derived in `EvaluationPipeline` from K4 and K1
anchors when an account is present) and 50 IP-scope members (observed on non-`P`-lane
requests with a fingerprint); spray, churn, and dilution are capped at 5, 3, and 6.
Without rotation, duplicates are admitted without mutation or TTL refresh, while new members at
a cap are rejected without set growth. Policies declaring
<code>PolicyCapabilityEnum::DISTRIBUTED_ACCOUNT</code> (such as the official Login and OTP
presets, or an opting-in custom policy) additionally require a snapshot capability on
<code>checkOnly()</code> outside admission lane `P`. Their 600-second snapshot is capped at four
canonical K5 members and returns the complete logical member set plus fixed expiry; three
members create a 30-minute WATCH, and the second qualifying WATCH or fourth member qualifies
the window into an account-scoped candidate (`occurrenceSnapshot.added === true` for a new
retained occurrence includes all involved snapshot K5s plus any absent current non-ephemeral K5
at L2; `added === false`—whether a repeated same-window qualification or a new occurrence
rejected because the 3-member set is full—preserves historical K5 TTLs and includes only the
current non-ephemeral K5), and whenever the retained 24-hour occurrence count reaches
<code>count &gt;= 3</code> (never at 1 or 2), the candidate upgrades to <code>HARD_BLOCK</code>
K4 at L4 for 1800 seconds (a subsequent eligible pre-check after an earlier 1800-second block
expires can again produce an L4 candidate while the 86400-second window retains count 3;
distinct from active-block fail-fast and never timer-triggered). On admission lane `U`, the
bounded observations are retained, but `finalizeDecision()` filters out purely account-scoped
candidates (so this distributed-account candidate does not publish K5/K4 blocks or return K4
L4 on `U`; other eligible device-scoped candidates on `U` remain governed by
`DECISION_MATRIX.md` §12); on `lane === null`
(retained S0 posture), the candidate participates in normal aggregation and eligible publication
(distinct from guaranteed persistent save under DEC-029/DEC-051).
<code>API_OVERUSE</code>, admission lane `P`, and requests missing account, fingerprint, or real
K4/K5 do not observe this rule. A missing capability or corrupt previous state fails explicitly
rather than silently resetting enforcement. Store keys and members are opaque keyed-HMAC
references; raw account, IP, correlation, and fingerprint values never cross the boundary. The
package includes the optional official Redis full-capability store; other backends continue
through <code>FullCapabilityStoreInterface</code> or the existing fine-grained interfaces. Redis
remains optional and is not the core abstraction.

The snapshot operation is part of the pre-check lifecycle: <code>checkOnly()</code> does not
record a success or failure, but it may update bounded distributed-correlation state. A later
<code>recordFailure()</code> or <code>recordSuccess()</code> for the same host lifecycle does not
observe the distributed window again. During rotation, previous state and its TTL remain
unchanged, new members are owned by the current generation and bridge, and outer-only,
fingerprint-only, and both-rotated inputs never form Cartesian generation pairs.

## Concurrency, Sharing and Schedulers (DEC-041)

**One call at a time per graph.** A runtime graph and the store objects and package-owned resources behind it (the rate-limit, correlation and circuit-breaker stores, its circuit breaker, and package-owned clock resources such as `RequestScopedClock` or a `DecayCalculator`'s reported `HostClock` wrapper) serve one independent call at a time. A call that begins while another is in flight on the same graph, or on a shared owned resource the graph shares with another graph, throws `Maatify\RateLimiter\Exception\OverlappingRequestException` before it changes or consumes anything. Sharing only a raw Host clock object across independent stores and separate package-owned calculators/wrappers does not trigger overlap refusal. Sequential use, including several runtimes taking turns on one store, is unchanged.

**What is safe.**

* Plain PHP (FPM, CLI, workers): one call at a time per process is the normal case; nothing to do.
* Fibers and other schedulers: use **one graph (with its own store object, connection and package-owned collaborators) per concurrent execution context**. Graphs that share only the Redis server are independent; their conflicts are handled by the request atomicity of DEC-051 (superseding DEC-037).
* PHP Fibers are recognised without any configuration. A scheduler whose contexts are not Fibers can supply `ExecutionContextProviderInterface` through `RateLimiterBuilder::withExecutionContextProvider()` (and the optional last argument of `RedisFullCapabilityStore`): share **one provider instance** among every graph and store of that scheduler; building a graph over a resource already bound to another provider (or to the default Fiber domain) fails with a configuration error. The provider must be synchronous, must not call the library, suspend or throw, and must return a stable key that is unique among live contexts.
* Operational readers follow the same rule: a reader built over a store or other owned resource (such as a shared `DecayCalculator`'s reported clock resource) that a call is using is refused while that call is in flight. Give monitoring its own graph, store object, connection and package-owned collaborators.
* The outcome claim of an admission policy is unchanged: it is its own atomic Redis command inside the call that makes it, and a caller outside that call is refused like any other.

**Limits to know.** A custom store that does not belong to the package is protected at every graph entry (by object identity) but not when it is called directly outside a graph. Two graphs that wrap one store in two different decorator objects are not recognised as sharing it: share the object itself. A call that is suspended and never destroyed keeps its resources owned (destroying the Fiber releases them); there is no timeout release. A non-Fiber scheduler without a provider is covered for switches inside the guarded Host crossings: the executor, the signal emitter, the clock (the runtime's, the store's own, and the readers'), the device resolver and the policy getters (`BlockPolicyInterface`, `SimpleThrottlePolicyInterface` and the extended policy contracts). A call into the library that a Host callback makes from the stack of the call it is serving is a re-entry and is refused with `OverlappingRequestException`; only the operations the library itself performs for that call are nested. A policy getter that is evaluated while a runtime or reader is being built is not part of a call and is not marked. A graph assembled by hand from the package classes over a raw Host clock gets the same protection as a Builder graph: clock-consuming package services (such as `DecayCalculator`, `EvaluationPipeline`, `CircuitBreaker`, `BudgetTracker`, `AntiEquilibriumGate`, `EphemeralBucket`, and `AdmissionRuntime`) wrap a raw Host clock one-to-one in an internal `HostClock` resource that is adopted with the graph, while `RateLimitOperationalReader` and `SimpleRateLimitOperationalReader` retain the raw observation clock directly and guard their direct observation reads by marking the Host crossing against the owned store (and `RateLimitOperationalReader` also adopts its `DecayCalculator`'s reported clock resource; a raw Host clock is not added to the resource set by clock role alone, while an object also supplied as a store remains protected in that role; the number of readings and the time authority are unchanged). If Host code runs during a build (a policy getter, for instance) and builds another graph over the same store and provider, a failure or incomplete unwind (including destruction of a suspended Fiber) of the first build does not unbind what the second graph is using: a build's rollback runs on any incomplete unwind before composite construction finishes and undoes a provider binding only when nobody stands on it (distinct from active-call release, where a suspended call keeps its resources owned until it unwinds, with no timeout release). A binding is a generation of its own: the binding a build records is released by that build's incomplete unwind, an entry class that Host code builds from inside the build (a Builder graph or a class built by hand) stands on the binding it adopts and stays valid, a binding that replaced a vacated one returns to the vacated state if its build does not complete, and a direct call that is active during the rollback keeps its domain until its last release, when the overdue rollback happens. Which entry classes belong to which build is not tracked by any state shared between execution contexts: each entry class records the hold it took on a binding against its own object, and a build that fails releases the holds of the entry classes it constructed itself and of no others. A build suspended inside a policy getter, a Builder that Host code runs from inside a getter, and builds interleaved by any scheduler (Fibers, coroutines of an extension, a provider-defined scheduler) therefore cannot change one another's rollback. The registry keeps one binding record per resource however many graphs replaced one another on it.

## Capability Map

| Consumer capability | Public contract | Walkthrough | Example |
| --- | --- | --- | --- |
| Check a request before an operation | <code>RateLimiterInterface::limit()</code> + <code>RateLimitCommand::checkOnly()</code> | [Pre-check](#walkthrough-pre-check) | [basic-rate-limit.php](../../examples/basic-rate-limit.php) |
| Accept a one-shot post-punishment re-entry claim marker (before Host-owned handoff) | <code>RateLimiterRuntimeInterface::claimPostPunishmentReentry()</code> | [Post-punishment re-entry](#walkthrough-post-punishment-re-entry) | [basic-rate-limit.php](../../examples/basic-rate-limit.php) |
| Record a failed login or OTP attempt | <code>RateLimitCommand::recordFailure()</code> | [Failure recording](#walkthrough-failure-recording) | [basic-rate-limit.php](../../examples/basic-rate-limit.php) |
| Record a successful operation | <code>RateLimitCommand::recordSuccess()</code> | [Success recording](#walkthrough-success-recording) | [basic-rate-limit.php](../../examples/basic-rate-limit.php) |
| Select a policy preset or register a custom policy | Default <code>RateLimiterBuilder</code> policy registry + <code>RateLimiterBuilder::withPolicy()</code> | [Policy selection](#walkthrough-policy-selection) | [basic-rate-limit.php](../../examples/basic-rate-limit.php) |
| Observe infrastructure failures | <code>FailureSignalEmitterInterface</code> + <code>RateLimitResultDTO::failureMode</code> | [Failure boundary](#walkthrough-failure-boundary) | [infrastructure-failure.php](../../examples/infrastructure-failure.php) |
| Inspect current operational rate-limit state (Production Default Read Path) | <code>RateLimiterBuilder::buildOperationalReader()</code> + <code>CompositeRateLimitOperationalReaderInterface::readScorePolicy()</code> | [Operational read](#walkthrough-operational-read) | [operational-read.php](../../examples/operational-read.php) |
| Inspect current operational rate-limit state (Advanced Path) | <code>RateLimitOperationalReaderInterface::read()</code> | [Operational read](#walkthrough-operational-read) | [operational-read.php](../../examples/operational-read.php) |
| Inspect persisted simple fixed-window state | <code>CompositeRateLimitOperationalReaderInterface::readSimpleThrottle()</code> | [Operational read](#walkthrough-operational-read) | [simple-fixed-window.php](../../examples/simple-fixed-window.php) |
| Apply simple fixed-window throttling | <code>SimpleRateLimiterInterface::consume(policyName, subject, cost = 1)</code> | [Simple fixed-window consume](#walkthrough-simple-fixed-window-consume) | [simple-fixed-window.php](../../examples/simple-fixed-window.php) |
| Opt into Admission-Reservation with v2 credentials & durable revocation | <code>LoginProtectionAdmissionPolicy</code> + <code>AdmissionCredentialCodec::fromConfig()</code> | [Admission-Reservation Policies](#admission-reservation-policies) | [admission-hardening.php](../../examples/admission-hardening.php) |

## Admission-Reservation Policies

A policy that declares `ADMISSION_RESERVATION` changes what `checkOnly` means **while the policy is healthy and its fleet fence is open**. Under those conditions, an allowed `checkOnly` takes one all-or-nothing admission reservation (source, failure set, account bucket, or the proven-lane counters) and returns a v2 permit; it is **not read-only** (a Host that probes with `checkOnly` before the real attempt spends one admission per allowed probe). While the fleet fence is closed, `checkOnly` and permit-less outcomes follow the non-opted path (no admission reservation, no lane, no permit issued; explicit permit-bearing outcomes of a healthy opted policy still route to permit settlement under `DEC-050`). Policies that did not opt in keep the non-opted pre-check contract: `checkOnly` evaluates without recording scoring success or failure, but authentication pre-checks may still update bounded correlation state, so it is **not globally read-only** (for non-enforcing inspection without admission or correlation writes, use Operational Read via `RateLimiterBuilder::buildOperationalReader()`, `DEC-012` / `DEC-032`).

**Opting in** (`DEC-024`, `DEC-026`, `DEC-048`, `DEC-049`, `DEC-050`; `POLICIES.md` §7.2): register `LoginProtectionAdmissionPolicy`
with `withPolicy()` (within an already-compatible homogeneous fleet on the current E1/`f1`/`a1` key formats, it replaces `login_protection` under the same name so prior account and device state is read on; this does not migrate legacy pre-E1/pre-`f1`/pre-G3 state), configure `bindingKeySecret`, `admissionTrustDomain` (non-blank authority identifier shared solely by workers and the Host issuer for that state), and `admissionStateSecret` (a stable random high-entropy secret of **at least 32 bytes**, generated once and stored outside source code) on `RateLimiterConfig`, construct the Host credential codec from the same config via `AdmissionCredentialCodec::fromConfig($config)`, use a
store implementing `AdmissionReservationStoreInterface` and `AtomicAdmissionPermitStoreInterface` (plus `SharedAdmissionConfigStoreInterface` when `withProvenPendingPermitLimit()` is configured, `DEC-049`; all provided by `RedisFullCapabilityStore`),
and open the fleet fence once every worker in the homogeneous compatible fleet runs this version ("Operating the admission fence" below).
Non-opted consumers require none of these Admission parameters. `RateLimiterBuilder::build()` rejects any opted policy with missing `bindingKeySecret`, `admissionTrustDomain`, or `admissionStateSecret` before issuing any backend command.
The admission budgets and permit timing (`D`, `G`) are package constants (`DEC-033`, `DEC-034`, `DEC-035`), with **one** optional Host-configured bound: `RateLimiterBuilder::withProvenPendingPermitLimit()` (`DEC-049`). Under DEC-033, windowed counters and
failure sets use sliding sorted sets scored by expiration. Short windows run for W (600 s) and
daily windows for Day (86400 s). Only a Host that calls `checkOnly` and then records every outcome
(`pre+out`) may opt in (DEC-023). The figures recorded in DEC-034 (for example the co-located office replay, legitimate refusals 26/61 and capped attacker reach 40 under sliding windows, against 21/61 and 72 under the fixed windows of DEC-025) are measured trade-offs of registered replays that the Owner accepted (#220). They are not production guarantees: the bounds a deployment gets are the package constants (plus the optional Host-configured proven pending-permit limit when set, `DEC-049`), and its own traffic can measure differently. See [examples/admission-hardening.php](../../examples/admission-hardening.php) for the runnable consumer walkthrough (offline codec/config mode by default, plus deliberate disposable-only live Redis mode via `bash scripts/ci/run-with-redis-service.sh php examples/admission-hardening.php --live`; never run live mode against a production or shared Redis instance).

Inputs (all optional on `RateLimitContextDTO`; ignored by every policy that did not opt in):

* `clientInstanceId`: an untrusted continuity hint, separate from `sessionDeviceId` (trust) and
  `clientFingerprint`. It never selects the proven lane by itself.
* `admissionCredential`: the opaque **v2** credential the Host minted with `AdmissionCredentialCodec::fromConfig($config)` (embedding both explicit `account` and effective `subject`; `encode()` requires JSON-encodable UTF-8 claim strings and throws `\JsonException` on serialization failure, and enforces the `4096`-character `MAX_LENGTH` ceiling on the full signed token by throwing `RateLimiterException` with a fixed message that exposes no claims or secrets).
  The library verifies format (`v = 2`), cohort/trust-domain-scoped signature, account, subject, budget group, instance, expiry and the account's
  durable binding epoch. Legacy v1 credentials are unconditionally rejected. **Any failed check is the unproven lane**, never an error or a refusal by itself.
  Nothing else selects the proven lane: not `isDevicePreviouslyVerifiedForAccount`, not a trusted
  session, not an instance id.

Outputs and duties:

* An admitted `checkOnly` (healthy opted policy, open fleet fence, pre-check allowed) carries an opaque **v2** `permit` (`RateLimitMetadataDTO::$permit`, at most 512
  characters, cryptographically bound to the trust cohort, budget group, operation, canonical source IP, account, effective subject, client instance, and credential digest under `DEC-048` D6). **The Host must send it back on the outcome command** via the permit-bearing constructor path
  (`new RateLimitCommand(policyName: $policy, isFailure: $isFailure, isSuccess: $isSuccess, permit: $permit)`; the static factories `RateLimitCommand::recordFailure()` and `RateLimitCommand::recordSuccess()` create permit-less commands).
  An outcome without a permit for an opted policy while the fence is open violates the Host contract and raises
  `RateLimiterException`.
* The outcome must be sent with **the same admission context** as the pre-check: same canonical source (`IPv4` or `IPv6 /64` via `SourcePrefix`), account, effective subject, client instance, operation, budget group, and credential digest (`AdmissionKeyDeriver::permitContextCommitment()`). A mismatched commitment returns `permit_rejected` before touching the store, scores nothing, and leaves the original permit claimable once.
* **Conditional Host duty (`DEC-023` A-2):** every `checkOnly` that is admitted with a permit (healthy opted policy, open fleet fence, pre-check allowed) must be followed by an outcome command carrying its
  permit, using the constructor path above **before** the permit's deadline (`now < deadline`, where `deadline = t0 + D` and `D = 30 s`, `DEC-035`). `G = 600 s` is the retention window for verdict classification, not a settlement window (`DEC-050`). Outcome verification runs in two distinct stages:
  - **Runtime pre-store validation (`AdmissionRuntime::applyOutcome()`):** decodes and authenticates the v2 permit token and payload (`permit_unknown` on invalid token or payload), then checks the permit's `permitContextCommitment` (`permit_rejected` on mismatch), before touching the store.
  - **Store claim verdict precedence (`CLAIM` / `CLAIM_WITH_OUTCOME`):**
    1. missing record or `now >= deadline + grace` (`630 s` after issuance) → `permit_unknown`;
    2. lane, subject/context, or operation mismatch → `permit_rejected`;
    3. already `CLAIMED` (while `now < deadline + grace`, even if `now >= deadline`) → `permit_duplicate` (same outcome) or `permit_conflict` (opposite outcome);
    4. unclaimed (`ISSUED`) and matching with `deadline <= now < deadline + grace` → `permit_late`;
    5. unclaimed (`ISSUED`) and matching with `now < deadline` → `accepted`.
  Non-`accepted` verdicts write no admission state and are never scored, so a late outcome costs what a dropped one costs. The library does not compensate for dropped outcomes: an admission whose outcome never
  arrives is a tombstone and changes no bound (the success refund never happens and the failure is
  never recorded). A Host that drops outcomes runs those attempts as a `pre` Host does, within the
  bounds of `pre` only, which are wider than those of `pre+out` for attackers that spread failures
  over accounts; a Host that probes with extra allowed `checkOnly` calls while the fence is open spends a reservation per probe that
  no success refunds.
* A permit is claimed at most once (only an eligible `accepted` claim commits admission settlement). `permit_duplicate`, `permit_conflict`, `permit_rejected`, `permit_late`
  and `permit_unknown` come back as an `ALLOW` result with `blockLevel` 0 and `scope` `permit`;
  nothing is scored and nothing is applied. A late outcome (`now >= deadline` on an unclaimed permit) is not scored.
  The atomic permit claim (`CLAIM_WITH_OUTCOME`, `DEC-036`) is an independent command separate from the subsequent score pipeline (`DEC-051`).
  If the atomic operation did not reach its write phase, an eligible retry with the same permit
  and outcome before the deadline can complete. After the admission operation completes, a
  matching retry that reaches the retained permit returns `permit_duplicate`. An interruption
  before the score pipeline starts can leave no score recorded. An interruption during the pipeline
  can leave partial score state. A duplicate does not replay either case. See
  [admission outage handling](../FAILURE_SEMANTICS.md#45-admission-reservation-policies-dec-015-dec-024-dec-033).
* A capacity refusal is a `SOFT_BLOCK` with `blockLevel` 1. The store reports the first refusing
  scope in request order and the runtime exposes its `retryAfter` hint. The causes are
  `source_capacity`, `source_failure_cap`, `account_bucket`, `proof_capacity`, `new_device_cap`,
  `source_proof_failure_cap` and, only when the option below is set, `source_pending_permits`.
* **Pending proven permits per source (optional, #206)**: `RateLimiterBuilder::withProvenPendingPermitLimit(int $limit)`
  bounds how many proven-lane permits each source holds at once. The supported range is 1 to 9007199254740991 (2^53 − 1,
  the largest integer Lua and Redis represent exactly); the method rejects any other value (0, a negative, or above the maximum, `PHP_INT_MAX`
  included on 64-bit PHP; on 32-bit PHP an `int` argument can reach only `PHP_INT_MAX`) before `build()` and before any Redis access. The limit applies to every source of the budget group
  independently, not to the group as a whole: with a limit of two, two distinct sources may each hold two pending permits. A permit holds one slot from its reservation until its outcome
  is claimed (success or failure) or its deadline (30 s) passes; a request that would exceed `$limit` is refused with the
  cause `source_pending_permits` and writes nothing. The slot is released once: a repeated outcome of the same permit is
  `permit_duplicate` and frees nothing. The limit counts permits, not recorded failures, so it is independent of
  `source_proof_failure_cap`. **When the method is not called there is no limit**: the proven lane is bounded only by the
  recorded-failure cap and the per-account and per-proof counters, as before the option existed. The package ships no
  default value. Choose it above the number of legitimate verifications that overlap behind one source (an office or a
  carrier-grade NAT) and below the number of simultaneous attempts you accept from one source; the measurements and the
  trade-off are in [`investigations/proven-pending-permits-206/RESULTS.md`](../../investigations/proven-pending-permits-206/RESULTS.md).
* **One value for the whole fleet (`DEC-049`, superseding `DEC-038`)**: every worker on one Redis must hold the same pending-permit limit,
  "no limit" included. The shared configuration key (`pcfg`) is keyed solely by the durable `admissionStateSecret` (single durable key, no `previousKey`, no TTL), so the registered limit or `off` survives arbitrary outer `keySecret` rotations even with zero intermediate reservations. The store compares the worker's value with the registered one in the same script as the reservation: a
  worker whose value differs (two different limits, or one worker with a limit and one without) raises
  `AdmissionConfigurationException` before it reserves anything, on either lane, and never changes the shared value itself. The first
  accepted reservation of a budget group registers its value. A limit needs a store that holds the shared configuration
  (`SharedAdmissionConfigStoreInterface`, which `RedisFullCapabilityStore` does); `build()` refuses a limit on any other store.
  * **Changing the value**: every change follows the same steps; what each guarantees is stated per transition below.
    1. **Pause** new reservations of the budget group on every worker (your maintenance or routing switch; the package has no
       pause call, and closing the fence is not one). Note `T_pause`: the latest moment any worker still accepted a reservation.
    2. **Isolate** every worker that can pass the check: remove from rotation or stop any worker on a version that predates the
       option (it carries no value and is not compared, so it would keep reserving under the old value or under "no limit").
       Workers of the current version holding another value fail with `AdmissionConfigurationException` and are replaced in the roll.
    3. **Wait** until every permit issued before the pause has been claimed or has expired: the last ends by `T_pause + 30 s`
       (add the clock skew between your workers). You can rely on the clock: once a permit is past its deadline, no new
       accepted settlement can occur (following the runtime validation and store claim precedence documented above) and it
       applies nothing, so it neither holds nor frees a slot. The permits issued during "no limit" have ended when
       `T_pause + 30 s` (plus skew) has passed or every one of them has been claimed.
    4. **Rebind**: from one worker that already carries the agreed value and has an admission runtime configured (backed by a `SharedAdmissionConfigStoreInterface` store), call `rebindAdmissionSharedConfig($budgetGroup)`
       (`instanceof AdmissionSharedConfigControlInterface`; note that `CompositeRateLimiterRuntime` and `RateLimiterEngine` always implement this interface, so `instanceof` checks interface shape only and does not prove that an admission runtime is configured — calling it without a configured admission runtime raises `RateLimiterException`, and calling it on a store without `SharedAdmissionConfigStoreInterface` raises `AdmissionConfigurationException`). Deploy the new value to every worker of the group first.
    5. **Resume** reservations.
    * **"No limit" to an effective limit**: permits issued while there is no limit hold no slot, so step 3 is required. When steps
      1 to 3 completed before the rebind, the first reservation after the resume counts against the limit of its own
      source, the real pending count of each source is bounded by the limit from then on, and a reservation above its source's
      limit is refused with `source_pending_permits`. If you rebind before step 3 has ended, nothing is guaranteed: the real
      count of a source can exceed the limit by that source's permits still outstanding.
    * **One effective limit to another**: both count the same counter, so step 3 is not needed for counting. Raising makes room at
      once. Lowering revokes no permit: the existing permits stay, the pending count may remain above the new limit, and new
      reservations are refused until it falls below the new limit (permits leave by outcome or at their 30 s deadline). No
      guarantee is made that the count is under the new limit at the resume.
    * **An effective limit to "no limit"**: disabling stops enforcing the limit. The counter is ignored, and permits reserved
      while it is off hold no slot.
* **Password change or recovery**: on a runtime built with an opted admission policy, call `revokeAccountBinding($accountId)` (it bumps the account's
  durable epoch; every older credential stops verifying), read the new epoch with `bindingEpoch($accountId)`
  and issue a credential to the device that performed the change. Both are reached through
  `instanceof AdmissionBindingControlInterface` / `AdmissionBindingEpochInterface` (both interfaces are always implemented by `CompositeRateLimiterRuntime` and `RateLimiterEngine`, so `instanceof` checks interface shape only; calling either without a configured admission runtime raises `RateLimiterException`).
* **The subject** is `correlationId` when present, else `accountId` when present, else `null`
  (presence as in Identity inputs; #185, F-185-04), and must exist whether or not the account exists,
  so that a refusal never reveals whether an account exists.
* **Issuing credentials is the Host's job** (lifetime, renewal, who gets one). The package ships the
  credential verifier and codec (`AdmissionCredentialCodec::encode()` / `verify()`), not an issuance policy;
  `AdmissionCredentialCodec::signPermitToken()` and `verifyPermitToken()` are package-runtime-owned permit-envelope MAC helpers, not a Host permit issuance or acceptance contract (Hosts treat permits as opaque tokens returned by `checkOnly()` and echoed back on outcome commands).
* **Renew a credential before its absolute expiry** (for example on every verified success, a sliding
  renewal). An owner whose credential expires in the middle of a burst of typing errors falls to the
  unproven door, where the account bucket (4 takes, one take refilled every 30 minutes) can refuse the success
  that would have re-issued it, and keep refusing until the bucket refills (study G8, F-G8-06).
* Degraded and `FAIL_OPEN` paths admit nothing and read no credential, epoch or fence.
* A pre-check refused by the admission stage keeps the observations the pipeline wrote before that
  stage (`DECISION_MATRIX.md` §12).

### Operating the admission fence

The fleet fence (contract M2; `KEY_STRATEGY.md` §4.6; `DEC-048` D3–D4; `DEC-050`) keeps new admission reservations off for a budget group
until every worker can reserve. While it is closed, `checkOnly` and permit-less outcomes of an opted policy run the exact path of a policy
that did not opt in (no admission reservation, no lane, no permit issued). However, under **`DEC-050` (D7)**, an explicit **permit-bearing outcome** of a healthy opted policy is always routed through permit verification and atomic claim even after the fence closes: a valid outstanding permit settles once before its deadline `D` (`30 s`) on its recorded lane (while `G = 600 s` retains the record to classify late, duplicate, or conflicting claims), whereas an old, invalid, or foreign-context permit returns `permit_unknown` / `permit_late` / `permit_rejected` and **never** scores in S0.

1. **Activate opt-in across a homogeneous, already-compatible fleet.** This fence activation procedure applies **within a homogeneous fleet already running the current E1/`f1`/`a1` artifact and key formats** (after satisfying the pre-Stable breaking boundaries of `DEC-046`, `DEC-047`, and `DEC-048` below; mixed pre-E1/E1, pre-`f1`/`f1`, or pre-G3/post-G3 workers, live migration, and live rollback remain unsupported). Deploy the opted policy configuration to every worker serving the budget group before opening the fence. *(Historical context: the original NM-7 study measured the weaker `UNPROVEN` bound when some workers in a compatible fleet were not yet reserving before opening the fence; that measurement is preserved as historical context only and is not a supported cross-format rolling-upgrade recipe.)*
2. **Open the fence once per budget group** through a composite runtime built with an opted admission policy:
   `if ($runtime instanceof AdmissionFenceControlInterface) { $runtime->openAdmissionFence('login'); }`.
   It returns the fence value (at least 1 means open). Note that `CompositeRateLimiterRuntime` and `RateLimiterEngine` always implement `AdmissionFenceControlInterface`: `instanceof` checks interface shape only and does not prove that an admission runtime is configured or that the budget group is opted in (calling it without a configured admission runtime raises `RateLimiterException`).
3. **Cost.** On the healthy evaluation path of an opted policy (not on degraded, `FAIL_OPEN`, active re-entry guard, or early validation-failure returns), every request reads the fence from the store — except an explicit permit-bearing outcome, which routes directly to permit verification and atomic settlement under `DEC-050` — both while the fence is open and while it is closed;
   an outage of that read takes the typed backend-failure path (`FAILURE_SEMANTICS.md` §4.5).
4. **Key-secret rotation.** The fence is read under the active outer `keySecret` and, when configured,
   `previousKeySecret`, so a rotation does not close it. Re-open it under the new secret (step 2) **before**
   the previous secret is withdrawn; otherwise the next rotation closes it and new `checkOnly` / permit-less calls fall
   back to the S0 path. Routine outer `keySecret` and `bindingKeySecret` rotations are independent of `admissionStateSecret` and never revive revoked account epochs or clear durable `pcfg`.
5. **Closing.** No package operation closes the fence. To close it, let two outer key-secret rotations pass without re-opening
   it (it is then read under neither outer secret it was opened under), or establish a fresh isolated scope when required. After it
   closes, the counters, sets, buckets and permits expire by their TTLs; the durable binding epochs, durable `pcfg`, and the
   fence have no TTL (`KEY_STRATEGY.md` §4.8).

## Admission canonical `a1` framing, durable state, and breaking boundary (DEC-048, DEC-049, DEC-050)

All Admission logical keys, token MACs, permit context commitments, and Redis physical two-field wrappers use canonical checked `u32be` framing (`a1` / `v2`) under the explicit physical layout `maatify:rate-limiter:v1:{sha256(namespace)}:adm:a1:*`, with strictly separated `:fence:` and `:epoch:` families and a closed 12-purpose registry (`AdmissionScopePurpose`).

* **Secret roles:** `admissionStateSecret` (≥ 32 random bytes, stored outside source code) is **stable** for the lifetime of durable revocation epochs and `pcfg`; it is **not** rotated during routine outer `keySecret`, `fingerprintSecret`, or `bindingKeySecret` rotations.
* **Loss of persistence continuity:** If Redis/store continuity is lost (or when retiring an old trust domain), **never reuse the previous `admissionStateSecret`**. Establish a **fresh isolated scope** with a new `admissionTrustDomain` and a newly generated ≥ 32-byte `admissionStateSecret`, ensuring credentials from the lost scope cannot verify as epoch 0.
* **Unsupported operations:** Mixed pre-G3 / post-G3 workers, live rollback, cross-version v1/v2 credential or permit acceptance, live migration, dual-read/dual-write, Redis data deletion, and re-issuing credentials from legacy claims are unsupported. Non-opted consumers, E1 account keys (`e1:`), non-account `f1` keys (`v1:`), simple fixed-window keys (`v1:budget`), and `LocalFallbackLimiter` are unaffected.

## Account-scope E1 and the breaking pre-Stable boundary (DEC-046)

The account-bearing keys always use E1. Do not call `withKeyScopeEncoding()` or use `KeyScopeEncodingEnum`: both are removed. Use the ordinary Builder and `buildOperationalReader()`; they agree on E1 automatically.

The rate-limit and correlation roots used by the score runtime must implement `E1KeyspaceStoreInterface`, returning distinct stable idempotent views of those roots. Required operation and caller-time capabilities must be preserved on the actual views. The reader requires only its rate-store/view and read-only capabilities, not unused correlation or mutation capabilities. Custom adapters must prove layout, shared transaction and ownership semantics; a type check alone proves none of them.

The Pipeline creates its own account BudgetTracker/Gate and root EphemeralBucket. Advanced construction no longer accepts those helpers or a deriver. Its clock dependencies are explicit: evaluation clock, required budget clock, nullable Gate clock and nullable Bucket clock, followed by the optional previous key secret. Null retains backend-time operations. Standalone helper APIs do not change; no time authority is silently substituted.

For new traffic use an isolated namespace/environment with no prior V2 state for those accounts and homogeneous workers. Grant the required v1 and e1 key-pattern reads/writes and commands before traffic. With v1-only access a request fails at entry; with read access but an incomplete write plan it fails at commit with DEC-042 NOPERM before any save. No automatic Redis probing or cleanup is performed during composition.

A package update does not migrate live traffic safely. V2 account blocks, scores, budgets and history are not read by E1; derivative Set B identities also differ. Mixed V2/E1 workers and live rollback are unsupported. Do not infer old-block expiry from a namespace change. No dual-read, seeding across encodings or deletion of Redis state is provided. Secret/material Current/Previous rotation **inside E1** remains supported and atomic.

Direct root store methods still place every plain string, even an E1-shaped one, in layout v1. The explicit account view accepts only the registered E1 families and key grammar.

## Non-account canonical key framing (`f1`) and breaking boundary (DEC-047)

K1–K3, correlation (`device_cap_ip`, `device_cap_account`, `churn`, `dilution`, distributed account device/occurrence scopes, bridges, watches, and dilution confirmations), and adaptive IPv6 keys use canonical length-prefixed framing (`maatify.rate-limiter.non-account.f1\x00`) with a closed internal purpose registry and dedicated HMAC key domain (`maatify.rate-limiter.key-domain.non-account.f1`). They remain under the physical `v1` root layout (`maatify:rate-limiter:v1:...`) with no `e1.` prefix and no new public API. Writer and operational reader share one immutable implementation for K1–K3 and one shared checked `u32be` implementation for simple fixed-window throttling.

E1 account state (`e1:`) and simple fixed-window state (`v1:budget`) retain byte-identical keys with no intended reset. For affected non-account families and K1-dependent credential-spray scopes/bridges/watches, start new traffic in an isolated namespace/environment with homogeneous workers; existing traffic loses visibility of prior state in those families until old TTLs expire. Mixed workers, live rollback, cross-format block preservation, migration/dual-read/write layers, and Redis data deletion are unsupported. Current/Previous secret and material rotation **inside `f1`** remains supported. Admission canonical `a1` framing, durable revocation/config state, and v2 tokens are governed separately under `DEC-048`, `DEC-049`, and `DEC-050` above.

## Walkthrough: Pre-Check

    Input → RateLimitContextDTO + RateLimitCommand::checkOnly('login_protection')
          → Public Call → RateLimiterInterface::limit()
          → Result → RateLimitResultDTO with ALLOW, SOFT_BLOCK, or HARD_BLOCK
          → Boundary → Host permits the operation or returns its own retry response

The pre-check is appropriate immediately before a protected host operation. A blocked result is an observable decision; the package does not send an HTTP response or throw a transport-specific exception for an ordinary block.

## Walkthrough: Simple Fixed-Window Consume

    Input → Explicitly registered simple policy, subject, and optional positive weighted cost
          → Public Call → $limiter->consume($policyName, $subject, $cost = 1)
          → Result → SimpleRateLimitResultDTO with allowed, remaining, retryAfter, resetAt, and failureMode
          → Boundary → Host permits/denies its operation and handles retry timing; the package owns quota and fixed-window persistence

The package call is reached through `RateLimiterBuilder::withSimpleThrottlePolicy(...)` and `build()` on the composite runtime. The default cost is `1`; on a normal completed consume, a caller-supplied positive cost is persisted in the same fixed-window state. A normal quota denial is not a score-based block, while an operational backend failure from a store call (`BackendFailureException`) returns `FAIL_CLOSED` (`remaining = 0`, `retryAfter = null`, `resetAt = null`). Package-owned contract failures (such as an unrepresentable reset boundary) raise `RateLimiterException`, whereas store-level refusals (malformed persisted state or a counter increment exceeding `PHP_INT_MAX`) propagate unchanged per the store/executor contract (DEC-018; see `docs/SIMPLE_THROTTLING.md` §7). Transport responses and application authorization remain Host-owned.

## Walkthrough: Post-Punishment Re-entry

    Input → The same RateLimitContextDTO and RateLimitCommand::checkOnly('otp_protection') after the host has served the active punishment
          → Public Call → RateLimiterInterface::limit($context, $command), then RateLimiterRuntimeInterface::claimPostPunishmentReentry($context, 'otp_protection', $opaqueId)
          → Result → ALLOW may include postPunishmentReentry metadata; the claim accepts the marker at most once (true) and returns false on ordinary miss or replay
          → Boundary → The package guarantees at-most-once marker acceptance for one retained valid lifecycle identity; the Host owns executing and completing its own application handoff effect after an accepted claim

The claim is not required for the rate limiter to return `ALLOW`. Re-entry metadata is exposed only after a coherent served-punishment state: the relevant generation evidence remains valid, the hard block has expired, and no newer mutation or active block has invalidated it. The metadata `id` is opaque; the Host passes it back unchanged and never reconstructs a generation or physical key.

The claim provides at-most-once marker acceptance within DEC-007, not an exactly-once guarantee for external Host application effects and not a request to reproduce package lifecycle logic. Distinguish the four outcomes: (1) `true` means the package atomically accepted and recorded the claim marker, after which the Host owns its downstream handoff effect; (2) `false` means ordinary non-acceptance (account-less, stale, expired, mismatched, absent, active-block-suppressed, or already claimed) and does not confirm that a Host-side effect completed; (3) explicit failures — malformed or corrupt persisted state (package/state failure), unavailable required capability, or ineligible policy / circuit refusal — and explicitly classified operational backend failures raise exceptions rather than returning `false`; and (4) an exception raised after the store marker may have committed (for example, a lost command reply or a failure during post-claim circuit `reportSuccess()`) leaves the outcome unknown and does not prove that the marker remains unconsumed. The package provides no generic retry, compensation, or reset API and no external transaction protocol.

## Walkthrough: Failure Recording

    Input → Host records that the authentication or step-up attempt failed
          → Public Call → RateLimiterInterface::limit($context, RateLimitCommand::recordFailure($policy))
          → Result → RateLimitResultDTO plus updated state through the selected store adapter
          → Boundary → The selected store persists state and the Host applies the returned decision

Use the policy that matches the protected operation. The package keeps the decision and persistence semantics inside its engine; the host does not reproduce scoring or key rules.

## Walkthrough: Success Recording

    Input → Host confirms a successful protected operation
          → Public Call → RateLimiterInterface::limit($context, RateLimitCommand::recordSuccess($policy))
          → Result → RateLimitResultDTO reflecting the current enforcement state
          → Boundary → Host continues its success flow only when the returned decision permits it

## Walkthrough: Policy Selection

    Input → Protected operation category: login, OTP/step-up, API-heavy, or custom domain
          → Public Call → Select one of the builder's default policy names or register a custom policy via RateLimiterBuilder::withPolicy()
          → Result → The command's policy name selects the configured policy at evaluation time
          → Boundary → Host maps the result to the operation's own response contract

The builder registers `login_protection`, `otp_protection`, and `api_heavy_protection` automatically. Use `withPolicy()` before `build()` to replace a same-name policy or add a differently named policy (demonstrated together in [examples/basic-rate-limit.php](../../examples/basic-rate-limit.php)). The policy presets are production runtime classes. Do not invent policy behavior from test fixtures.

Reusable behavior is selected by typed capability opt-in, not by policy name. A
custom policy can implement `PolicyCapabilityProviderInterface` and return
`PolicyCapabilityEnum` enum cases for credential spray, distributed-account
correlation, trusted-authentication advisory behavior, API overuse, or opt-in
authentication-related `ADMISSION_RESERVATION` (DEC-024; also requires
`AdmissionReservationPolicyInterface` and admission-capable storage, cannot be
combined with `API_OVERUSE`, and is not declared by the three default presets). A custom
policy that does not opt in receives base behavior only. `PostPunishmentReentryPolicyInterface`
is a separate DEC-007 lifecycle capability; it requires K4, monotonic positive
K4 thresholds, fail-closed semantics, and lifecycle-capable storage regardless
of the policy's name.

A custom policy's thresholds set only its score-derived decision. For eligible policies (those
defining a non-null `BudgetConfig`, which authentication-related capabilities require; budgetless
base policies are supported and do not read or record either Anti-Equilibrium watcher), changing
thresholds does not disable the budget, the correlation rules, or the fixed Anti-Equilibrium gate
(three prior `SOFT_BLOCK` events within six hours), and does not give an exact number of attempts
before `HARD_BLOCK`; an eligible `checkOnly` (non-success command with a present account and
non-null `BudgetConfig` reaching normal pipeline finalization) answered with `SOFT_BLOCK` counts
toward the gate, whereas budgetless policies and early/degraded/admission/fallback returns that
never reach the pipeline's watcher-recording step do not invoke `recordSoftBlock()` (which is
distinct from inferring that no earlier store write occurred or that a commit outcome is known
after a runtime failure under DEC-015/DEC-051). See
[Policies §6](../POLICIES.md#changing-thresholds-and-what-they-do-not-control) and the worked
example in [Policies, Anti-Equilibrium Gate](../POLICIES.md#anti-equilibrium-gate).

Backend-failure fallback is a separate typed DEC-011 concern from normal-runtime
capabilities, declared through `FailureFallbackConfigurationProviderInterface`.

**Ready-to-use (recommended):** `new LoginProtectionPolicy()`,
`new OtpProtectionPolicy()`, and `new ApiHeavyProtectionPolicy()` resolve their
official locked fallback caps internally. No fallback-specific constructor
argument, builder call, or Host wiring is required to get this behavior.

**Advanced:** a direct custom reusable policy may implement
`FailureFallbackConfigurationProviderInterface` itself and return its own
`FailureFallbackConfigurationDTO` — a list of `FailureFallbackRuleDTO` values,
each pairing a `FailureFallbackDimensionEnum` (`ACCOUNT`, `IP_PREFIX`, or
`IP_PREFIX_NORMALIZED_USER_AGENT`) with a positive limit and window in
seconds. The values are entirely the policy's own and independent of every
official preset; the package validates them with the same rules (positive,
non-duplicate, and the minimum dimensions its declared capabilities require)
and evaluates them through the same `LocalFallbackLimiter` runtime the
official presets use — there is no separate "official" or "custom" fallback
code path. The fallback namespace includes policy identity, so differently
named reusable policies never share process-local counters, even when their
configured numbers are identical.

## Walkthrough: Failure Boundary

    Input → An explicitly classified operational backend failure is raised as BackendFailureException
          → Public Call → RateLimiterEngine::limit() applies the score-runtime failure semantics
          → Result → RateLimitResultDTO with the resolved failureMode; signals go to FailureSignalEmitterInterface
          → Boundary → Host observes, logs, and applies its own transport or incident handling

Configuration, capability, malformed-state, programming, unknown, and
untyped failures propagate through their explicit exception contracts; they do
not enter score-runtime fallback. Host adapters must classify only known
operational backend failures as `BackendFailureException`. Login and OTP
policies are security-oriented and use fail-closed semantics with bounded
degraded behavior. API-heavy protection may use fail-open semantics with local
guardrails. Simple fixed-window failures remain the separate DEC-013
`FAIL_CLOSED` contract. See [Failure Semantics](../FAILURE_SEMANTICS.md) for
the detailed contract.

### Circuit-breaker recovery

The engine consults the circuit breaker before resolving device identity or
running normal evaluation. An active fail-closed guard returns a `FAIL_CLOSED`
guard denial immediately (with `Retry-After` floored at `1` second and no local
fallback allowance consumed). Otherwise, when preflight observes `OPEN` or
`HALF_OPEN`, the request enters recovery preflight (reading circuit state and,
when eligible and leased, running the read-only health probe), after which the
engine re-checks the guard before testing the boolean permission return: an
active guard returns `FAIL_CLOSED` without charging local fallback; `true`
grants breaker permission to proceed to normal evaluation (either because
`loadState()` observes an unguarded `CLOSED` state on the fast path, or because
a leased `HALF_OPEN` probe closes the circuit — not a guarantee that the request
itself will complete); and `false` routes to the degraded decision (where
`FAIL_CLOSED` consumes no local fallback allowance and `FAIL_OPEN` /
`DEGRADED_MODE` use the bounded local fallback). Persistent circuit state and
probe leases follow the shared store supplied by the Host, whereas emergency
fallback state and process-local probe leases (used during emergency/memory-only
recovery or a typed `BackendFailureException` on lease acquisition) are scoped
per `CircuitBreaker` instance and are never written back.

After the 300-second minimum `OPEN` duration, an eligible request requires
`CircuitBreakerProbeStoreInterface` to attempt acquiring the 120-second probe
lease and, if acquired, invoke `EvaluationPipeline::isBackendHealthy()`, which
delegates only to `RateLimitStoreInterface::isHealthy()` without reading or
writing scores, blocks, budgets, correlation state, or device state.
`attemptRecoveryProbe()` returning `true` grants permission to proceed with
normal evaluation — including the unguarded `CLOSED` fast path, which does not
acquire a lease or run the probe callback — so `true` is not proof that a probe
ran. Similarly, `getState()` defaults to `CLOSED` when persistent state is
absent or a typed load failure occurs with no retained emergency state, so
`getState()` alone is not proof of backend health.

The first healthy probe enters `HALF_OPEN` and returns `false` (remaining
degraded with no `CB_RECOVERED` signal). After a further 120-second healthy
interval, the second healthy probe closes the circuit, signals `CB_RECOVERED`,
and returns `true` so that same request may continue normal evaluation. A missing
`CircuitBreakerProbeStoreInterface` at eligibility raises
`RateLimiterException`; the package never probes without a lease. If a required
local probe-lease expiry (`now + 120`) exceeds native PHP integer range,
`CircuitBreaker` refuses explicitly with a non-backend `RateLimiterException`
before recording an invalid local lease or invoking the probe callback; if
activating the fail-closed guard (`transitionAt + 600`) after an unhealthy
`HALF_OPEN` probe (or on a trip) exceeds native PHP integer range,
`CircuitBreaker` refuses explicitly with a non-backend `RateLimiterException`
before constructing/saving invalid transition state or emitting/holding
transition signals (on a direct/local path any earlier acquired lease is not
rolled back, while on a held `transactRequest()` path that attempt's deferred
overlay writes remain unsaved without rolling back prior direct effects). The
re-entry guard has precedence over every circuit state (including `CLOSED`),
blocks both probing and normal backend evaluation without consuming local
fallback allowance, returns `max(1, remaining)` as `Retry-After` with
`CRITICAL_RE_ENTRY_VIOLATION` in guard-denial result metadata, and signals
`CB_RE_ENTRY_VIOLATION` to `FailureSignalEmitterInterface` at guard activation
(following DEC-031 fenced saves, held-signal release on confirmed successful
return from `transactRequest()` or completed in-memory recovery reruns — where
pre-write rejection, callback abort, or conflict exhaustion leaves held writes
unsaved, while dropping a held batch does not prove no persistent save occurred
on a lost commit reply and no rollback is promised for runtime errors after
writes begin per DEC-051 — or direct non-held emission where `enterOpen()`
signals before `saveState()`, without promising global cluster-wide
exactly-once delivery).

## Runnable Examples

Install dependencies from the repository root first:

    composer install --no-interaction --prefer-dist --no-progress

### Offline synthetic examples (no Redis or Docker required)

    php examples/admission-hardening.php
    php examples/infrastructure-failure.php

- [admission-hardening.php](../../examples/admission-hardening.php) (default offline mode; performs no Redis I/O even when Redis env vars exist) exercises `RateLimiterConfig` validation, `AdmissionCredentialCodec::fromConfig($config)` minting/verification, independent `bindingKeySecret` rotation, and isolated trust-domain/state-secret verification without touching Redis.
- [infrastructure-failure.php](../../examples/infrastructure-failure.php) uses intentionally narrow deterministic fault-injection scaffolding (not a production storage adapter; rate-limit and correlation stubs throw `BackendFailureException` while the circuit-state fixture remains functional) to prove `FAIL_CLOSED` handling, `CB_OPENED` signal emission, and bounded `DEGRADED_MODE` fallback deterministically.

### Live official-Redis examples (disposable Redis only)

The official-composition examples require PHP `ext-redis` and Docker, and run against a repository-managed disposable Redis container via `scripts/ci/run-with-redis-service.sh` (which starts an isolated container, exports `REDIS_INTEGRATION_HOST`/`REDIS_INTEGRATION_PORT`, and tears down the container and its volumes on exit). **Never point live example commands at a production or shared Redis instance**; per-run random key prefixes only isolate keys inside the disposable container and do not imply expiry or cleanup of durable state (`bindingEpoch`, `pcfg`).

    bash scripts/ci/run-with-redis-service.sh php examples/basic-rate-limit.php
    bash scripts/ci/run-with-redis-service.sh php examples/simple-fixed-window.php
    bash scripts/ci/run-with-redis-service.sh php examples/operational-read.php
    bash scripts/ci/run-with-redis-service.sh php examples/admission-hardening.php --live

- [basic-rate-limit.php](../../examples/basic-rate-limit.php) uses `RateLimiterBuilder::fromFullCapabilityStore()` + `RedisFullCapabilityStore` to demonstrate `login_protection`, `otp_protection` with one-shot `claimPostPunishmentReentry()` and replay rejection, `api_heavy_protection`, and custom policy registration via `withPolicy()`, emitting only explicit safe summary fields (no raw `metadata` or opaque IDs).
- [simple-fixed-window.php](../../examples/simple-fixed-window.php) demonstrates ordinary and weighted `consume()` (DEC-013), normal quota denial (`failureMode = NORMAL`, not an executed backend outage), and Builder-composed `readSimpleThrottle()` (DEC-012 / DEC-032).
- [operational-read.php](../../examples/operational-read.php) seeds state through the normal supported Builder runtime and demonstrates selected score-field parity (K3/K4 effective scores, policy name, and backend health) between the Production Default Read Path (`RateLimiterBuilder::buildOperationalReader()`) and the Advanced Path (`RateLimitOperationalReader`), alongside repeated observation stability (authoritative DEC-032 non-mutating-read storage proofs live in the Redis integration suite).
- [admission-hardening.php](../../examples/admission-hardening.php) (explicit `--live` mode; default offline mode performs no Redis I/O even with ambient Redis env vars, and `--live` fails closed if prerequisites are absent without silent downgrade) executes the full live Admission-Reservation flow (`DEC-048`, `DEC-049`, `DEC-050`): fence opening, `checkOnly` + permit-bound settlement, authoritative `bindingEpoch()` reading (assuming independent Host authentication/authorization before credential issuance or re-issuance), account revocation surviving outer `keySecret` rotation, and lane-P vs exhausted lane-U verification.

To run the full offline + live example suite together (matching CI):

    bash scripts/ci/run-examples.sh

## Operational Read / Reporting Boundary

This package is **In Scope** for Operational Read / Reporting because it owns the persisted operational semantics of score state, temporary blocks, account budgets, known-device micro-caps, budget cooldowns, circuit-breaker state, and simple fixed-window state (DEC-013/DEC-012), including the optional official Redis persistence implementation. The Host supplies the Redis client and connection lifecycle for that implementation or a custom persistence backend when selecting another store, along with account/session source of truth, HTTP/transport, permissions, dashboards/UI, cross-package aggregation, and exports.

The recommended, Builder-coordinated entrypoint is <code>RateLimiterBuilder::buildOperationalReader(): CompositeRateLimitOperationalReaderInterface</code> (DEC-012). It is built from the same Builder instance's current registered state — score-policy registry, simple-policy registry, effective clock, effective device identity resolver, active/previous key configuration, environment scope, rate-limit store, and circuit-breaker store — so a Host customizing a policy through <code>withPolicy()</code>/<code>withSimpleThrottlePolicy()</code> gets that exact registered policy resolved by name, with no need to reconstruct or re-supply the policy object to read it. Building the reader enforces <code>OperationalReadOnlyStoreInterface</code> on the store (root and captured E1 view as applicable, DEC-032) for non-mutating reads and does not run <code>build()</code>'s mutation-only capability preflight.

The stable, framework-agnostic score-read contract remains <code>RateLimitOperationalReaderInterface::read()</code>, implemented by <code>RateLimitOperationalReader</code> (the Advanced Path; unchanged public signature). It accepts a <code>RateLimitContextDTO</code> and <code>BlockPolicyInterface</code>, returns a typed <code>RateLimitOperationalSnapshotDTO</code>, and performs a point-in-time operational observation (not an alternate enforcement API). Under DEC-032, non-mutating reads are guaranteed through <code>buildOperationalReader()</code> or a compliant store implementing <code>OperationalReadOnlyStoreInterface</code> (root and captured E1 view as applicable); a directly constructed Advanced Path reader over a store without that capability retains the legacy <code>checkBlock()</code>/<code>getBudget()</code> fallback, which may perform expiry housekeeping (such as deleting expired state), and a directly constructed composite reader inherits its underlying collaborator's contract. It is separate from <code>RateLimiterInterface::limit()</code>, which remains the consumer enforcement API.

Simple fixed-window persisted state is inspected through <code>CompositeRateLimitOperationalReaderInterface::readSimpleThrottle()</code> (or directly via <code>SimpleRateLimitOperationalReaderInterface::read()</code>), returning a typed <code>SimpleRateLimitOperationalSnapshotDTO</code>. This is an operational inspection of persisted state — it is **not** a second enforcement <code>check()</code>/<code>peek()</code>, not reservation or pre-authorization, and does not mutate state when composed through <code>buildOperationalReader()</code> or backed by a compliant <code>OperationalReadOnlyStoreInterface</code> store (a directly constructed <code>SimpleRateLimitOperationalReader</code> over a store without that capability likewise retains the legacy <code>getBudget()</code> fallback, which may perform expiry housekeeping under DEC-032). Current always wins when its epoch is active; Previous is used only as a read-only fallback when Current is absent (<code>fromPreviousGeneration = true</code>), and there is never a <code>max()</code>/sum() merge.

Correlation distinct-set members, watch-flag internals, churn sets, and dilution sets are intentionally unsupported because they are internal bounded enforcement structures without a stable operational reporting semantic. The read surface has no mutation/reset/unblock, global listing, arbitrary key lookup, raw-key exposure, historical audit store, Host joins, cross-package reporting, correlation-set inspection, or generic reporting/statistics API.

## Walkthrough: Operational Read

    Host context + policy name
        → RateLimiterBuilder::buildOperationalReader()
        → CompositeRateLimitOperationalReaderInterface::readScorePolicy() / readSimpleThrottle()
        → Package-owned read-only state resolution, by name, against the Builder's own registry
        → RateLimitOperationalSnapshotDTO / SimpleRateLimitOperationalSnapshotDTO
        → Host monitoring or operations boundary

The operational reader reads current real enforcement keys and applies the documented single previous-generation fallback where configured. It does not call <code>EvaluationPipeline::process()</code>, <code>RateLimiterEngine::limit()</code>, <code>EphemeralBucket</code>, correlation mutation methods, circuit-breaker mutation methods, or the simple fixed-window's <code>incrementBudget()</code>/<code>incrementBudgetWithSeed()</code> mutation primitives, and it never exposes raw storage keys, secrets, fingerprints, the raw subject, or Host data. In the returned budget snapshot, <code>accountBudgetActive</code> and <code>cooldownRemainingSeconds</code> are point-in-time semantic observations — not physical TTLs, command eligibility, or an issued budget block's <code>retryAfter</code> — and negative consumed timestamps (DEC-017) or an unrepresentable final cooldown remaining duration fail explicitly with a non-backend <code>RateLimiterException</code> rather than fallback or saturation (see [Package Reference](../../RATE_LIMITER_PACKAGE_REFERENCE.md) and [Failure Semantics](../FAILURE_SEMANTICS.md)).

## Further Reading

- [Package Reference](../../RATE_LIMITER_PACKAGE_REFERENCE.md)
- [Decision Matrix](../DECISION_MATRIX.md)
- [Policy Presets](../POLICIES.md)
- [Device Fingerprint](../DEVICE_FINGERPRINT.md)
- [Key Strategy](../KEY_STRATEGY.md)
- [Failure Semantics](../FAILURE_SEMANTICS.md)
- [Simple Fixed-Window Throttling](../SIMPLE_THROTTLING.md)
