<div align="center">

# Maatify Rate Limiter

> Pre-Stable breaking changes ([DEC-045](docs/decisions/DEC-045_E1_ONLY_ACCOUNT_SCOPE_KEY_ENCODING.md), [DEC-046](docs/decisions/DEC-046_NON_ACCOUNT_CANONICAL_KEY_FRAMING.md), [DEC-047](docs/decisions/DEC-047_ADMISSION_KEY_FRAMING_TRUST_DOMAIN_DURABLE_STATE_AND_CONTEXT_BOUND_PERMITS.md), [DEC-048](docs/decisions/DEC-048_DURABLE_SHARED_ADMISSION_CONFIGURATION_AND_PROVEN_PENDING_PERMIT_LIMIT.md), [DEC-049](docs/decisions/DEC-049_RETAINED_CORRELATION_POSTURE_AND_CLOSED_FENCE_PERMIT_SETTLEMENT.md)): account keys use E1 only, non-account K1–K3/correlation/adaptive IPv6 keys use canonical `f1` framing, and Admission keys/tokens use canonical `a1` framing (`:adm:a1:*`), explicit `admissionTrustDomain` + stable ≥ 32-byte `admissionStateSecret`, durable revocation/config state, v2 cohort/account-bound credentials, context-bound permits, and closed-fence permit settlement. Non-opted consumers require no Admission configuration; legacy state for affected families is not migrated, and mixed workers or live rollback are unsupported. See [the Usage Guide](docs/guides/USAGE_GUIDE.md#admission-reservation-policies) and [examples/admission-hardening.php](examples/admission-hardening.php). `1.0.0-rc.4` is the exact release target of this artifact. This document claims neither its qualification nor its publication. Before publication, the exact commit must pass Full Applicable CI, Release Artifact Verification and the mandatory exact-SHA Strict Lead Acceptance (DEC-052), and the Owner must authorize the release separately. After publication, Published Artifact Verification checks the distributed package. A first Stable release additionally requires a published RC, the Consumer Verification Harness run on it, and Real Host Validation in two independent projects.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="https://www.maatify.dev/company-profile/maatify_logo_white.svg">
  <source media="(prefers-color-scheme: light)" srcset="https://www.maatify.dev/company-profile/maatify_logo_dark.svg">
  <img alt="Maatify.dev" src="https://www.maatify.dev/company-profile/maatify_logo_dark.svg">
</picture>

[![Status](https://img.shields.io/badge/Status-Release%20Candidate-orange)](CHANGELOG.md)
[![Version](https://img.shields.io/badge/Version-1.0.0--rc.4-orange)](CHANGELOG.md)
[![PHP ^8.4 (verified: 8.4, 8.5, 8.6)](https://img.shields.io/badge/PHP-%5E8.4%20(verified%3A%208.4%2C%208.5%2C%208.6)-777BB4.svg)](composer.json)
[![License: Proprietary](https://img.shields.io/badge/License-Proprietary-red.svg)](LICENSE)
[![PHPStan Level Max](https://img.shields.io/badge/PHPStan-Level%20Max-4F5B93.svg)](phpstan.neon)

[![Registry: Packagist](https://img.shields.io/badge/Registry-Packagist-blue)](https://packagist.org/packages/maatify/php-rate-limiter)
[![Monthly Downloads](https://img.shields.io/packagist/dm/maatify/php-rate-limiter)](https://packagist.org/packages/maatify/php-rate-limiter)
[![Total Downloads](https://img.shields.io/packagist/dt/maatify/php-rate-limiter)](https://packagist.org/packages/maatify/php-rate-limiter)
[![Maatify Ecosystem](https://img.shields.io/badge/Maatify-Ecosystem-blueviolet)](https://github.com/Maatify-ltd)
[![Install 1.0.0-rc.4](https://img.shields.io/badge/Install-1.0.0--rc.4-blue)](https://packagist.org/packages/maatify/php-rate-limiter)

[![Usage Guide](https://img.shields.io/badge/Docs-Usage%20Guide-blue.svg)](docs/guides/USAGE_GUIDE.md)
[![Examples](https://img.shields.io/badge/Docs-Examples-blue.svg)](examples/)
[![Package Reference](https://img.shields.io/badge/Docs-Package%20Reference-blue.svg)](RATE_LIMITER_PACKAGE_REFERENCE.md)
[![Changelog](https://img.shields.io/badge/Docs-Changelog-blue.svg)](CHANGELOG.md)
[![Security Policy](https://img.shields.io/badge/Docs-Security%20Policy-blue.svg)](SECURITY.md)
[![Contributing Guide](https://img.shields.io/badge/Docs-Contributing-blue.svg)](CONTRIBUTING.md)

PHP library for deterministic, multi-signal rate-limit decisions.

</div>

---

## Package Status

This artifact is **Release Candidate `1.0.0-rc.4`**. Publication State at qualification: unpublished; this document does not claim that `1.0.0-rc.4` is externally available until it is Published. The latest externally Published Release Candidate at qualification was `1.0.0-rc.3` (published to Packagist on 2026-10-07). No Published Stable release or Stable support line exists. It is proprietary software; repository visibility and registry presence do not grant open-source or general usage rights. Authorized use requires written authorization or an applicable written license agreement from Maatify.

## Key Features

- Device fingerprinting with bounded device handling.
- Multi-signal rate-limit decisions across IPv4 and IPv6 key strategies.
- Explicit failure modes with circuit-breaker and local fallback contracts.
- DTO- and contract-based public boundaries for deterministic integration.

## Requirements

- PHP Composer install-time technical eligibility: `^8.4` (64-bit; PHP 32-bit is outside the supported and verified scope). Verified PHP minor lines in CI: `8.4`, `8.5`, and `8.6`. Forward Composer eligibility does not claim verified support for future unverified minors, a Stable package support line, or a fixed runtime security patch floor.
- PHP extensions `date`, `filter`, `hash`, `json`, `pcre`, and `random`.
- `maatify/exceptions` `^1.0`.
- `maatify/shared-common` `^1.0`.

## Installation

Install the exact Release Candidate target (available once `1.0.0-rc.4` is Published):

```bash
composer require maatify/php-rate-limiter:1.0.0-rc.4
```

Use remains subject to written authorization or an applicable written license agreement from Maatify.

## Usage

The production default path is one `RateLimiterConfig`, one official Redis
`RedisFullCapabilityStore` or Host implementation of
`FullCapabilityStoreInterface`, and the named Builder convenience path. The
Host retains ownership of the Redis client/connection lifecycle and supplies a
command executor. See the [Usage Guide](docs/guides/USAGE_GUIDE.md) for the
integration contract and [basic runnable example](examples/basic-rate-limit.php)
for a complete official-Redis assembly (executed against a disposable Redis
service via `scripts/ci/run-with-redis-service.sh`).

```php
use Maatify\RateLimiter\Builder\RateLimiterBuilder;
use Maatify\RateLimiter\Config\BlockPolicyInterface;
use Maatify\RateLimiter\Config\RateLimiterConfig;
use Maatify\RateLimiter\Contract\FailureSignalEmitterInterface;
use Maatify\RateLimiter\Repository\FullCapabilityStoreInterface;

// Non-standalone integration excerpt: Host supplies required secrets, store, and
// emitter; $customPolicy is optional (may be omitted or null for the default graph).
// FullCapabilityStoreInterface alone is not sufficient for build(): the concrete
// store must also implement E1KeyspaceStoreInterface (yielding a distinct, stable,
// idempotent e1Keyspace() view preserving required capabilities per DEC-045),
// SnapshotFencedScoreStoreInterface, ScoreReplaceStoreInterface, and
// CircuitBreakerStateCasStoreInterface (RedisFullCapabilityStore implements all
// of them). Any optional $customPolicy passed here must be a non-admission policy
// compatible with this config/store; ADMISSION_RESERVATION policies require the
// documented Admission config fields and Admission store capabilities (DEC-047/048).
/** @var FullCapabilityStoreInterface $fullCapabilityStore */
/** @var FailureSignalEmitterInterface $failureSignalEmitter */
/** @var string $activeKeySecret */
/** @var string $activeFingerprintSecret */
/** @var BlockPolicyInterface|null $customPolicy Optional non-admission policy override. */

$config = new RateLimiterConfig(
    keySecret: $activeKeySecret,
    fingerprintSecret: $activeFingerprintSecret,
    environmentScope: 'production',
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
`CallableRedisCommandExecutor`) and pass that store as `$fullCapabilityStore`.

### Advanced composition path

Consumers that intentionally keep separate storage boundaries may use the
lower-level multi-store constructor:

```php
use Maatify\RateLimiter\Builder\RateLimiterBuilder;
use Maatify\RateLimiter\Command\RateLimitCommand;
use Maatify\RateLimiter\Config\RateLimiterConfig;
use Maatify\RateLimiter\Contract\FailureSignalEmitterInterface;
use Maatify\RateLimiter\DTO\RateLimitContextDTO;
use Maatify\RateLimiter\Repository\CircuitBreakerStoreInterface;
use Maatify\RateLimiter\Repository\CorrelationStoreInterface;
use Maatify\RateLimiter\Repository\RateLimitStoreInterface;

// Non-standalone integration excerpt: Host supplies required secrets, stores,
// and emitter. The constructor parameter types are the base interfaces, which are
// not sufficient alone for build(): $rateLimitStore and $correlationStore must
// satisfy E1KeyspaceStoreInterface (distinct, stable, idempotent e1Keyspace()
// views preserving required capabilities per DEC-045) plus their respective
// Builder preflight capabilities, and $circuitBreakerStore must satisfy its
// Builder preflight capabilities (CircuitBreakerProbeStoreInterface and
// CircuitBreakerStateCasStoreInterface; E1KeyspaceStoreInterface is not required
// on a separate circuit-breaker store). See
// RATE_LIMITER_PACKAGE_REFERENCE.md#build-time-capability-preflight-dec-010.
/** @var RateLimitStoreInterface $rateLimitStore */
/** @var CorrelationStoreInterface $correlationStore */
/** @var CircuitBreakerStoreInterface $circuitBreakerStore */
/** @var FailureSignalEmitterInterface $failureSignalEmitter */
/** @var string $activeKeySecret */
/** @var string $activeFingerprintSecret */

$limiter = new RateLimiterBuilder(
    new RateLimiterConfig($activeKeySecret, $activeFingerprintSecret, 'production'),
    $rateLimitStore,
    $correlationStore,
    $circuitBreakerStore,
    $failureSignalEmitter,
)->build();

$context = new RateLimitContextDTO(
    ip: '203.0.113.10',
    ua: 'Mozilla/5.0 Chrome/123',
    accountId: 'account-123'
);
$result = $limiter->limit($context, RateLimitCommand::checkOnly('login_protection'));

if ($result->isBlocked()) {
    http_response_code(429);
    header('Retry-After: ' . (string) $result->retryAfter);
}
```

`FullCapabilityStoreInterface` adds no methods of its own. The package includes
an official optional `RedisFullCapabilityStore` for one non-clustered Redis
server running **Redis 7.0 or newer**. Redis consumers own the concrete client
and pass commands through `RedisCommandExecutorInterface` or
`CallableRedisCommandExecutor`. Consumers choosing another backend can install
the package without a Redis extension or client.

## Public Runtime API

`RateLimiterInterface::limit()` is the framework-agnostic consumer entrypoint. Hosts provide a `RateLimitContextDTO` and a `RateLimitCommand`, then handle the returned `RateLimitResultDTO` at their transport boundary.

The additive simple fixed-window enforcement path is:

`RateLimiterBuilder` → `withSimpleThrottlePolicy(...)` → `build()` → `CompositeRateLimiterRuntimeInterface` → `SimpleRateLimiterInterface::consume(policyName, subject, cost = 1)` → `SimpleRateLimitResultDTO`.

It is an opt-in weighted quota path governed by DEC-013 and DEC-014; it does not replace the existing score-based `RateLimiterInterface::limit()` path.

The default Login and OTP policies opt into DEC-007 generation-bound K4
post-punishment re-entry. Consumers that need at-most-once claim marker
acceptance before performing a Host-owned application handoff may type-hint
`RateLimiterRuntimeInterface` and call `claimPostPunishmentReentry()` using
only public metadata from a valid `checkOnly` result. API Heavy and non-opt-in
policies retain normal score/decay behavior.

The public runtime surface also includes the `login_protection`, `otp_protection`, and `api_heavy_protection` policy presets; typed context, command, result, identity, state, operational snapshot, and metadata DTOs; `RateLimitOperationalReaderInterface::read()` for point-in-time operational inspection (non-mutating over `OperationalReadOnlyStoreInterface`; see DEC-032 below); and extension contracts for rate-limit storage, the aggregate full-capability storage contract (`FullCapabilityStoreInterface`), atomic L2+ hard-block cycle tracking (`HardBlockCycleStoreInterface`), correlation storage, circuit-breaker state, failure signals, device identity resolution, and custom policies. A base-only rate-limit store remains compatible for reads and L1 writes, but L2+ persistence requires the additive hard-block cycle capability.

`RateLimiterBuilder::buildOperationalReader()` (DEC-012) is the Production Default Read Path for Operational Read: it returns `CompositeRateLimitOperationalReaderInterface`, built from the Builder's own current registered state, so `readScorePolicy(context, policyName)` and `readSimpleThrottle(policyName, subject)` resolve the exact same score/simple policy definitions, clock, device resolver, and key configuration the Builder's `build()` enforces with — no Host reconstruction of policy semantics and no second `BlockPolicyInterface` needed. Under DEC-032, `buildOperationalReader()` requires `OperationalReadOnlyStoreInterface` on the store (root and captured E1 view as applicable) so operational reads are non-mutating. The existing `RateLimitOperationalReaderInterface`/`RateLimitOperationalReader` remain fully available as the Advanced Path, and simple fixed-window persisted state (DEC-013) is inspected via `SimpleRateLimitOperationalReaderInterface`/`SimpleRateLimitOperationalReader` and `SimpleRateLimitOperationalSnapshotDTO` (an operational inspection, not a second enforcement `consume()`). Both Advanced Path readers are non-mutating over a compliant `OperationalReadOnlyStoreInterface` store; when constructed directly over a legacy store without that capability, they retain the legacy `checkBlock()`/`getBudget()` fallback (or caller-time equivalents), which may perform expiry housekeeping.

For DEC-007, the Redis lifecycle primitive atomically couples the generation-bound
K4 score, L2+ block, score-expiry evidence, and generation fence. Reads use a
coherent current/previous snapshot at the request's time (the Host clock, read once per call); active blocks suppress
evidence for every command. The claim does not consume punishment satisfaction
or evidence; it provides at-most-once acceptance of the claim marker for one
retained valid lifecycle identity (including read-only continuity against a
retained Previous marker across one outer-secret rotation, with writes kept
Current-only). Returning `true` authorizes the Host to perform its own
application handoff effect but does not guarantee exactly-once external
completion; returning `false` indicates ordinary non-acceptance or replay and
does not confirm that a Host-side effect completed; an explicit exception
(including a lost reply or post-claim circuit-reporting failure) does not
necessarily prove that no marker was consumed. Custom opt-in authentication policies
must implement the policy marker and lifecycle capability; API Heavy remains
outside this flow.

The [Package Reference](RATE_LIMITER_PACKAGE_REFERENCE.md) contains the complete public interface, command, DTO, concrete service, policy, and extension-boundary inventory. Runtime behavior is defined by the current source and the linked decision, policy, device, key, and failure documents.

## Exception and Error Propagation

Only an explicitly classified operational backend failure represented by
`BackendFailureException` enters the score-runtime circuit and bounded fallback.
Invalid input, configuration, missing capability, malformed or corrupt state,
programming failures, and unknown or untyped throwables retain their explicit
package/contract exception behavior; Host adapters must not reclassify unknown
failures as backend outages. The enforcement path owns the resulting score
failure decision, while the read-only operational reader does not convert
integration failures into an enforcement result. Simple fixed-window storage
failures remain the separate DEC-013 `FAIL_CLOSED` contract.

See [Failure Semantics](docs/FAILURE_SEMANTICS.md) and the [Package Reference](RATE_LIMITER_PACKAGE_REFERENCE.md) for the detailed failure contract.

## Transaction and Concurrency Boundary

The package does not open a general database transaction or own backend locks around `RateLimiterInterface::limit()`. Concrete host store implementations own the transaction, locking, and native atomic primitives required by their backend, and every operation declared atomic by the package contracts must remain atomic.

There is no package-level distributed transaction across the rate-limit, correlation, circuit-breaker, and failure-signal boundaries, and the package does not promise a shared atomic commit with the host application's business transaction.

See the [Package Reference](RATE_LIMITER_PACKAGE_REFERENCE.md) for the full transaction, locking, and concurrency contract.

## Security and Trust Boundaries

The host remains the authority for account, session, authentication, authorization, and previously verified device truth. Device fingerprinting is a bounded risk signal used for rate-limit decisions; it is not authentication, proof of device ownership, or a cross-context tracking identity.

The package keeps transport behavior and host business identity outside its boundary, and its operational read API does not expose raw storage keys, raw fingerprint material, or host-owned records.

**Threat-model limits.** Policies that do not opt into the admission reservation keep the DEC-049 posture (superseding DEC-027): clients that share an IP prefix and user agent behind NAT can be blocked together, and trusted sessions on several accounts are bounded per account but not across accounts. The admission policy (the active decisions DEC-022, DEC-023, DEC-024, DEC-026, DEC-033, DEC-034, DEC-035, DEC-047, DEC-048 and DEC-049, as listed in Decision Matrix §12) is the supported alternative. The limits, with their measured numbers, are in [Decision Matrix §10.1](docs/DECISION_MATRIX.md#101-threat-model-limits-non-guarantees).

See [Device Fingerprint](docs/DEVICE_FINGERPRINT.md), [Failure Semantics](docs/FAILURE_SEMANTICS.md), and the [Package Reference](RATE_LIMITER_PACKAGE_REFERENCE.md) for the detailed contracts.

## Documentation

- [Usage Guide](docs/guides/USAGE_GUIDE.md)
- [Runnable Examples](examples/)
- [Package Reference](RATE_LIMITER_PACKAGE_REFERENCE.md)
- [Future Upgrade Roadmap](docs/ROADMAP.md)
- [Decision Matrix](docs/DECISION_MATRIX.md)
- [Device Fingerprint](docs/DEVICE_FINGERPRINT.md)
- [Failure Semantics](docs/FAILURE_SEMANTICS.md)
- [Key Strategy](docs/KEY_STRATEGY.md)
- [Policy Presets](docs/POLICIES.md)
- [Security Policy](SECURITY.md)
- [Code of Conduct](CODE_OF_CONDUCT.md)

## Quality Status

The repository quality gate covers strict Composer validation, dependency compatibility, platform requirements, PHP syntax, PHPStan at level `max`, the full PHPUnit suite, the focused `composer test:integration` suite, standalone example smoke execution, Composer security auditing, workflow linting, and whitespace verification. The package is a pre-release (Release Candidate) and has no Published Stable release or Stable support line.

## License

This package is proprietary software owned by Maatify. Public repository visibility does not grant an open-source license. Use requires prior written authorization or a separate written license agreement from Maatify (licensing contact: [support@maatify.dev](mailto:support@maatify.dev)). See [LICENSE](LICENSE) for the full terms.

## 👤 Author

Engineered by **Mohamed Abdulalim** ([@megyptm](https://github.com/megyptm))<br>
Backend Lead & Technical Architect<br>
[https://www.maatify.dev](https://www.maatify.dev)

---

<div align="center">

[Built with ❤️ by Maatify.dev — Unified Ecosystem for Modern PHP Libraries](https://www.maatify.dev)

</div>
