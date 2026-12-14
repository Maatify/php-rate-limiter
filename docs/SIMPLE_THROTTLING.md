# RateLimiter — Simple Fixed-Window Throttling (Official)

**Package:** maatify/php-rate-limiter
**Namespace:** `Maatify\RateLimiter`
**Status:** LOCKED — Simple Throttling Contract

This document is the canonical contract for the package's generic/simple
fixed-window throttling capability, currently governed by
`docs/decisions/DEC-013_VARIABLE_COST_SIMPLE_FIXED_WINDOW_CONSUMPTION.md`
and the complementary reset-boundary rule in
`docs/decisions/DEC-014_SIMPLE_FIXED_WINDOW_RESET_BOUNDARY_REPRESENTABILITY.md`
and composed into the default runtime by `docs/decisions/DEC-010_COMPOSITE_RATE_LIMITING_COMPOSITION_SURFACE_EVOLUTION.md`.

It is a first-class capability, distinct from the package's score-based
security-policy model (`docs/DECISION_MATRIX.md`, `docs/POLICIES.md`). It
answers one common, reusable requirement:

```
allow up to N events in an interval
then deny until that interval ends
```

---

## 1. Current Scope

```
FIXED WINDOW
cost = positive caller-supplied integer per consume, defaulting to 1
one policy-defined limit
one policy-defined interval
one caller-supplied subject
atomic consume
deterministic fixed reset boundary
FAIL_CLOSED only
```

There is no `check()`/later-`consume()` split, no `peek()`, no `consumeMany()`,
and no reservation operation. Cost is supplied per consume and is not part of
state identity. See §11 for the complete list of non-goals.

## 2. Fixed-Window Semantics

For one `policyName + subject` pair, on a normal completed consume (operational
backend failures return typed `FAIL_CLOSED` with `allowed = false`,
`remaining = 0`, `retryAfter = null`, `resetAt = null` without asserting
persisted state — see §4; contract and store refusals raise exceptions — see
§7):

1. A new fixed window starts only when the atomic mutation takes the
   fresh-epoch branch (no active Current epoch exists and no active Previous
   seed is selected); otherwise the selected active epoch is preserved —
   including when a selected active Previous seed creates the Current key
   while carrying over Previous's existing epoch (§8). A `FAIL_CLOSED` result
   does not prove that the backend did not execute the mutation (for example,
   on a transport failure).
2. A consume is allowed when the resulting persisted count is `<= limit`.
3. A consume is denied when the resulting persisted count is `> limit`, and
   its full positive cost remains persisted. However, if adding `cost` to the
   active Current counter (or to a selected active Previous seed) would exceed
   the native PHP integer bound (`PHP_INT_MAX`), the selected increment/seed
   operation refuses before mutating its target counter state rather than
   overflowing or silently returning a normal quota denial (§7; distinct from
   any expired-entry cleanup permitted on a preflight
   `getBudget()`/`getBudgetAt()` read in §8).
4. A quota-denied consume MUST NOT renew or extend the window: `resetAt` stays
   the window's original fixed end instant (whereas an operational backend
   `FAIL_CLOSED` denial never guesses a window boundary and sets `resetAt` and
   `retryAfter` to `null`; see §4).
5. The next window begins only once the active window's fixed end has passed
   and an atomic mutation takes the fresh-epoch branch (no active Current and
   no selected active Previous seed).
6. `remaining` is `max(0, limit - persistedCount)`; it is clamped at zero
   once the limit is exhausted and never goes negative (on an operational
   backend `FAIL_CLOSED` denial, `remaining` is `0` without asserting
   persisted state; see §4).
7. `resetAt` is `epochStart + intervalSeconds`, the stable end instant of the
   current fixed window. The addition is allowed only when the effective
   boundary is exactly representable as a PHP integer; an unrepresentable
   boundary is rejected before enforcement mutation using an overflow-safe
   comparison. On an operational backend `FAIL_CLOSED` denial, `resetAt` is
   `null` (§4).
8. `retryAfter` on normal quota denial is `max(1, resetAt - now)` using the
   request's sampled caller time `now`, a positive number of seconds; on an
   allowed consume, `retryAfter` is `0`. An operational backend `FAIL_CLOSED`
   denial sets both `retryAfter` and `resetAt` to `null` (see §4).

Rotation resolution may read both Current and Previous before deciding which
counter-mutating primitive to apply (§8; preflight reads follow §8's capability
dispatch, where legacy `getBudget()`/`getBudgetAt()` may delete expired entries
on read). The single counter-mutating primitive that actually executes — on
custom stores, `incrementBudget()` / `incrementBudgetAt()` on a normal path or
`incrementBudgetWithSeed()` / `incrementBudgetWithSeedAt()` on a migration
path; on the official `RedisFullCapabilityStore`, its package-internal
`incrementSimpleBudgetAt()` (not a public consumer API), which runs the same
atomic `BUDGET_INCREMENT` / `BUDGET_SEED` primitives with DEC-014
selected-epoch reset-boundary checking before writing — is the one atomic
counter-write primitive: there is no read-then-write race window between it and
the quota decision, because the quota decision in `consume()` is derived
entirely from that mutation's own returned state, not from any earlier read.

## 3. Policy Contract

```php
namespace Maatify\RateLimiter\Config;

interface SimpleThrottlePolicyInterface
{
    public function getName(): string;
    public function getLimit(): int;
    public function getIntervalSeconds(): int;
}
```

`SimpleThrottlePolicyInterface` is independent of `BlockPolicyInterface`,
`ScoreThresholdsDTO`, `ScoreDeltasDTO`, and `BudgetConfigDTO`. It defines a
stable policy name, a positive integer limit, and a positive integer
interval in seconds. The current contract accepts a positive caller-supplied
cost per consume; omitting it defaults to `1`. Cost is not policy
configuration and is not part of state identity or key derivation. On a normal
completed consume, a weighted consume that crosses the limit is denied and its
full cost remains persisted with `remaining` clamped at zero; a consume whose
addition would exceed `PHP_INT_MAX` is refused by the selected increment/seed
operation before mutating its target counter state and propagates as an
exception (§7; distinct from any expired-entry cleanup permitted on a preflight
`getBudget()`/`getBudgetAt()` read in §8).

`Maatify\RateLimiter\Config\FixedWindowThrottlePolicy` is the package-owned
immutable convenience implementation. Its constructor requires an explicit
name, limit, and interval and rejects a blank name, a non-positive limit, or
a non-positive interval with a `RateLimiterException`. The package supplies
no default limits and no default simple policies: a Host opts in explicitly
by registering a policy.

This same validation — blank name, non-positive limit, non-positive
interval — is enforced package-side against every
`SimpleThrottlePolicyInterface` implementation, not only
`FixedWindowThrottlePolicy`: `FixedWindowSimpleRateLimiter`'s constructor
validates each supplied policy before indexing it, so a Host directly
implementing the interface on the Advanced Path is rejected just as early,
and always before any storage mutation can occur (§7).

## 4. Result Contract

```php
namespace Maatify\RateLimiter\DTO;

final readonly class SimpleRateLimitResultDTO implements \JsonSerializable
{
    public const NORMAL = 'NORMAL';
    public const FAIL_CLOSED = 'FAIL_CLOSED';

    public function __construct(
        public bool $allowed,
        public int $limit,
        public int $remaining,
        public ?int $retryAfter,
        public ?int $resetAt,
        public string $failureMode,
    ) {}
}
```

`SimpleRateLimitResultDTO` is a dedicated result contract, separate from
`RateLimitResultDTO`: it does not invent a block level, a decision class, or
score metadata that do not exist for this capability.

| Outcome | `allowed` | `remaining` | `retryAfter` | `resetAt` | `failureMode` |
| --- | --- | --- | --- | --- | --- |
| Normal allowed consume | `true` | `max(0, limit - count)` | `0` | fixed epoch end | `NORMAL` |
| Normal quota denial | `false` | `0` | `max(1, resetAt - now)` (caller sample, clamped to `>= 1`) | same stable fixed epoch end | `NORMAL` |
| Operational backend failure (`BackendFailureException`) | `false` | `0` (without asserting persisted state) | `null` | `null` | `FAIL_CLOSED` |

No fake window timing is invented when the backend state cannot be
determined: a `FAIL_CLOSED` result sets `remaining = 0`, `retryAfter = null`,
and `resetAt = null` without asserting persisted state or proving whether the
backend executed the mutation.

## 5. Service Contract

```php
namespace Maatify\RateLimiter\Service;

interface SimpleRateLimiterInterface
{
    public function consume(string $policyName, string $subject, int $cost = 1): SimpleRateLimitResultDTO;
}
```

`consume()` is the only public enforcement operation in the current
simple-throttling contract. An unregistered
`$policyName` or a blank `$subject` raises `RateLimiterException` (§7); it is
never reported as a typed result.

## 6. Key and Privacy Contract

The raw subject never crosses the `RateLimitStoreInterface` boundary. The
package derives one physical storage key per `policyName + limit +
intervalSeconds + environmentScope + subject` combination using canonical,
collision-safe, length-prefixed component encoding, HMAC-SHA256'd with the
package's configured key secret. See `docs/KEY_STRATEGY.md` §4.7 for the
exact locked preimage order and encoding.

Including `limit` and `intervalSeconds` in the key derivation is
intentional: reconfiguring a policy's limit or interval changes its semantic
state namespace. A reconfigured policy therefore never reinterprets a
persisted epoch under new specifications; it starts a fresh window under its
own distinct key.

The simple-throttling key namespace (`simple_fixed_window`) is
package-owned and structurally distinct from every K1-K5 score/budget
namespace, so a Host reusing a score-policy name for a simple policy still
gets fully isolated state (§10).

## 7. Failure Contract

Three outcomes are kept strictly separate:

* **Normal quota exhaustion** is not a failure. It is a typed
  `SimpleRateLimitResultDTO` with `failureMode = NORMAL` and `allowed =
  false` (§4).
* **Operational backend failure** — a store call that raises
  `BackendFailureException` (DEC-015 provenance) at its own call site while
  reading or incrementing the window — is a typed `FAIL_CLOSED` denial (§4).
  Store-level refusals (including malformed persisted state and native counter
  overflow, detailed below) and any other throwable a store call raises are
  **not** backend failures: they propagate unchanged according to the
  store/executor contract (DEC-018; #185, F-185-21 — before F-185-21 every
  throwable from a store call was converted into `FAIL_CLOSED`). There is no
  `FAIL_OPEN` mode and no `DEGRADED_MODE` for simple throttling in the current
  simple-throttling contract; see `docs/FAILURE_SEMANTICS.md` §4.4.
* **Package-owned configuration/contract failures** raise
  `Maatify\RateLimiter\Exception\RateLimiterException` and MUST NOT be
  converted into a normal quota decision or a typed `FAIL_CLOSED` result:

  * an unregistered policy name;
  * a blank subject;
  * a non-positive consume cost (`$cost < 1`);
  * an invalid policy — a blank name, a non-positive limit, or a
    non-positive interval — checked package-side against every
    `SimpleThrottlePolicyInterface` implementation at construction, before
    any storage mutation, not only against `FixedWindowThrottlePolicy`;
  * a required key-rotation migration whose store does not implement
    `BudgetSeedStoreInterface` (see §8 below and `docs/KEY_STRATEGY.md`
    §4.7). This check is never wrapped by the storage-failure handling
    above, so it always raises `RateLimiterException` even though it sits
    between two store calls in the rotation path (§8);
  * an effective fixed reset boundary that cannot be represented as a PHP
    integer (DEC-014).

* **Store/executor-level refusals (native counter representability and
  malformed persisted state)** also remain exceptions and MUST NOT be
  converted into a normal quota decision or a typed `FAIL_CLOSED` result:

  * malformed persisted state may be refused during a preflight read (before
    any mutation is selected or invoked) or during the increment/seed
    mutation;
  * when a counter increment (`count + cost`, whether on active Current or
    when seeding from an active Previous epoch) would exceed `PHP_INT_MAX`
    (or a selected seed state is invalid), the selected increment/seed
    operation refuses before mutating its target counter state (distinct from
    any expired-entry cleanup permitted on a preflight
    `getBudget()`/`getBudgetAt()` read in §8).

  Each such store refusal propagates unchanged according to the store/executor
  contract (`RateLimiterException` where the store raises it, or on Redis
  executors the configured client/executor's own exception type for Redis
  server error replies per DEC-018 — without unifying Redis client exceptions
  into a single class).

`simple consume() ≠ score limit()`. Quota denial is not `HARD_BLOCK`; a
fixed-window policy is not a `BlockPolicyInterface`.

## 8. Rotation Contract

Simple throttling reuses the package's existing atomic budget-epoch
persistence primitives — no new backend family is introduced:

* **Preflight read** via `CallerTimeStore::enforcementBudget()`, dispatched in
  strict capability/time-authority order (DEC-014, DEC-016, DEC-032):
  1. `CallerTimeOperationalReadOnlyStoreInterface::peekBudgetAt()` (read-only
     at the caller's sampled `$now`; used by `RedisFullCapabilityStore`,
     leaving expired entries untouched);
  2. `CallerTimeRateLimitStoreInterface::getBudgetAt()` (caller-time authority
     takes precedence over non-caller-time `OperationalReadOnlyStoreInterface`,
     so a caller-time store without `CallerTimeOperationalReadOnlyStoreInterface`
     uses `getBudgetAt()`, which may delete expired entries on read);
  3. `OperationalReadOnlyStoreInterface::peekBudget()` (store-clock read-only,
     leaving expired entries untouched);
  4. `RateLimitStoreInterface::getBudget()` (store-clock fallback, which may
     delete expired entries on read).
  `RateLimiterBuilder::build()` constructs `FixedWindowSimpleRateLimiter` with
  the Host's store without requiring `OperationalReadOnlyStoreInterface` (that
  explicit read-only requirement belongs to `buildOperationalReader()`,
  DEC-032).
* **Normal increment:** on custom stores,
  `RateLimitStoreInterface::incrementBudget()` (or
  `CallerTimeRateLimitStoreInterface::incrementBudgetAt()` when supported); on
  the official `RedisFullCapabilityStore`, its package-internal
  `incrementSimpleBudgetAt()` (not a public consumer API), which runs the same
  atomic `BUDGET_INCREMENT` primitive at `$now` with DEC-014 selected-epoch
  reset-boundary verification before writing.
* **Seeded rotation increment:** on custom stores,
  `BudgetSeedStoreInterface::incrementBudgetWithSeed()` (or
  `CallerTimeBudgetSeedStoreInterface::incrementBudgetWithSeedAt()` when
  supported) when rotation migration is required; on the official
  `RedisFullCapabilityStore`, its package-internal `incrementSimpleBudgetAt()`
  with `$seed` (not a public consumer API), which runs the same atomic
  `BUDGET_SEED` primitive at `$now` with DEC-014 selected-epoch reset-boundary
  verification before writing.

When `previousKeySecret === null`, only the current-generation key is used.
When a previous key generation is configured, `consume()` samples a single
caller time `$now` for the request:

1. Read Current. If Current holds a valid (non-expired) epoch, Current is
   authoritative and is incremented normally; Previous is not read.
2. If Current is absent, read Previous.
3. If Previous holds a valid epoch, the atomic seeded mutation is invoked
   (`RedisFullCapabilityStore`'s internal `incrementSimpleBudgetAt()` with
   `$seed` on the official Redis store, or `incrementBudgetWithSeed()` /
   `CallerTimeBudgetSeedStoreInterface::incrementBudgetWithSeedAt()` on custom
   stores) to atomically resolve and update Current in strict priority order,
   where `now` below is the time authority evaluated by that atomic seed
   mutation itself (the sampled caller `$now` on the official
   `RedisFullCapabilityStore` and on custom stores implementing
   `CallerTimeBudgetSeedStoreInterface`, or the store's own clock otherwise):
   * **Current wins first:** if a valid Current epoch already exists when the
     atomic seed mutation executes (for example, created by a concurrent
     caller), the seed is ignored and Current is incremented directly
     (`current.count + cost`), preserving Current's fixed `epochStart`.
   * **Selected active seed:** otherwise, if the seed is still inside its
     epoch (`now < seed.epochStart + intervalSeconds`), Current is initialized
     with `count = previous.count + cost` and `epochStart = previous.epochStart`,
     preserving the fixed epoch end exactly.
   * **Expired seed:** otherwise (`now >= seed.epochStart + intervalSeconds`),
     a fresh Current epoch starts (`count = cost`, `epochStart = now`).
     Caller-time capability is dispatched per primitive: preflight read and
     normal increment use `$now` via `CallerTimeOperationalReadOnlyStoreInterface`
     / `CallerTimeRateLimitStoreInterface`, while seeded increment uses `$now`
     only via `CallerTimeBudgetSeedStoreInterface` (which extends
     `CallerTimeRateLimitStoreInterface`, not vice versa). When the store
     implements `CallerTimeBudgetSeedStoreInterface`, preflight and seeded
     mutation within one `consume()` call evaluate at the same sampled `$now`;
     the expired-seed branch applies when a store-clock or mixed-capability
     backend evaluates `incrementBudgetWithSeed()` using its own clock after
     crossing the epoch boundary, or when a direct store caller supplies an
     expired seed.
   * The quota decision in `consume()` is derived strictly from the mutation's
     returned state, not from the preflight read.
   * Valid Previous state is never written to. Whether an expired Previous
     entry is left untouched or may be deleted during preflight follows the
     exact `CallerTimeStore::enforcementBudget()` read dispatch above
     (`peekBudgetAt()`/`peekBudget()` never delete; `getBudgetAt()`/`getBudget()`
     may delete expired entries on read).
4. If Previous is absent or expired, the normal increment path executes
   (`RedisFullCapabilityStore`'s internal `incrementSimpleBudgetAt()` without
   a seed on the official Redis store, or `incrementBudget()` /
   `incrementBudgetAt()` on custom stores, subject to the DEC-014
   reset-boundary check): if a concurrent caller created a valid Current epoch
   before that atomic mutation executes, Current is preserved and incremented
   (`current.count + cost`); a fresh Current epoch starts (`count = cost`,
   `epochStart = now`) only when no active Current epoch exists at mutation
   time.

There is no `max(current, previous)` and no `sum(current, previous)` merge.
A store that lacks `BudgetSeedStoreInterface` when a valid Previous
migration is genuinely required raises `RateLimiterException` (§7) rather
than silently resetting the window. The atomic seed primitive itself is
responsible for resolving races on Current's initialization.

## 9. Composition Contract

`docs/decisions/DEC-010_COMPOSITE_RATE_LIMITING_COMPOSITION_SURFACE_EVOLUTION.md`
governs how this capability is reached. `RateLimiterBuilder` remains the
single package-owned default composition owner:

```
RateLimiterBuilder
    |
    +-- score-based BlockPolicyInterface registry (unchanged)
    |
    +-- simple fixed-window policy registry (new, starts empty)
    |
    +-- one build()
            |
            +-- one CompositeRateLimiterRuntime
                    |
                    +-- RateLimiterRuntimeInterface  (delegates to the existing RateLimiterEngine)
                    +-- SimpleRateLimiterInterface    (delegates to FixedWindowSimpleRateLimiter)
```

```php
public function withSimpleThrottlePolicy(SimpleThrottlePolicyInterface $policy): self;
```

A matching policy name replaces the existing registration; a new name is
appended. The registry starts empty: there are no package-default simple
policies, because limit and interval are use-case-specific.

`RateLimiterBuilder::build()` returns
`Maatify\RateLimiter\Service\CompositeRateLimiterRuntimeInterface`, which
extends both the existing `RateLimiterRuntimeInterface` and the new
`SimpleRateLimiterInterface`. The result remains assignable to
`RateLimiterRuntimeInterface` for every existing consumer, so registering no
simple policy leaves the score-based runtime fully source-compatible and
unaffected. `RateLimiterEngine`'s constructor and public methods are
unchanged; `CompositeRateLimiterRuntime` is a thin delegating object and
does not re-implement either collaborator's behavior.

## 10. Isolation from the Score-Based Model

Simple throttling MUST NOT create K1-K5 score state, call `DecayCalculator`
or `PenaltyLadder`, create `BlockState`, create a `BudgetConfigDTO`, use
`BlockPolicyInterface`, observe correlation sets, create DEC-007 lifecycle
state, or modify authentication budgets or the score-policy failure
fallback. Its key namespace stays independent of the authentication budget
namespace even though it reuses the same underlying budget-epoch persistence
primitive (§8) — including when a Host reuses a score-policy name as a
simple-policy name.

A Host may use both models together when they protect different concerns;
the package never automatically translates, merges, or escalates state
between them.

## 11. Non-Goals

Explicitly out of scope for this contract:

* sliding window, token bucket, or leaky bucket algorithms
* burst capacity or burst/refill models
* a non-mutating `check()` prior to `consume()`, or `consumeMany()`
* manual reset or unblock operations
* generic statistics, aggregate reporting, historical reporting, and
  dashboard-style reporting beyond DEC-012's typed point-in-time Operational
  Read
* PSR middleware/framework adapters
* Redis Cluster portability
* a new storage backend family
* `FAIL_OPEN` or `DEGRADED_MODE` for simple throttling
* a local fallback model
* package-default simple policies

## 12. Examples

```php
use Maatify\RateLimiter\Builder\RateLimiterBuilder;
use Maatify\RateLimiter\Config\FixedWindowThrottlePolicy;
use Maatify\RateLimiter\Config\RateLimiterConfig;
use Maatify\RateLimiter\Contract\FailureSignalEmitterInterface;
use Maatify\RateLimiter\DTO\SimpleRateLimitResultDTO;
use Maatify\RateLimiter\Repository\CircuitBreakerStoreInterface;
use Maatify\RateLimiter\Repository\CorrelationStoreInterface;
use Maatify\RateLimiter\Repository\RateLimitStoreInterface;

// Non-standalone integration excerpt: Host supplies config, stores satisfying
// build() preflight and E1KeyspaceStoreInterface requirements (see
// docs/guides/USAGE_GUIDE.md and RATE_LIMITER_PACKAGE_REFERENCE.md), emitter,
// and a non-blank customer subject.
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
    ->build();

$result = $limiter->consume('checkout_attempts', $customerId);

if (! $result->allowed) {
    if ($result->failureMode === SimpleRateLimitResultDTO::FAIL_CLOSED) {
        // Operational backend failure: remaining is 0 without asserting persisted state; retryAfter and resetAt are null
    } else {
        // Normal quota denial: retryAfter is a positive caller-sample hint (max(1, resetAt - now), clamped to >= 1) until $result->resetAt
    }
}
```

See `examples/simple-fixed-window.php` for a complete runnable example, and
`examples/basic-rate-limit.php` for the score-based model this capability
coexists with on the same composite runtime.

## 13. Operational Read

`docs/decisions/DEC-012_COORDINATED_OPERATIONAL_READ_COMPOSITION.md` adds
package-owned typed read-only inspection of persisted simple fixed-window
state, alongside the existing score-based Operational Read
(`RateLimitOperationalReaderInterface`).

```php
namespace Maatify\RateLimiter\Service;

interface SimpleRateLimitOperationalReaderInterface
{
    public function read(string $policyName, string $subject): SimpleRateLimitOperationalSnapshotDTO;
}
```

This is strictly a point-in-time inspection of persisted state. It is **not**
a second enforcement operation: it is not `check()`, not `peek()` deciding
whether a future `consume()` is allowed, and not reservation or
pre-authorization. `SimpleRateLimitOperationalReader` derives the exact same
DEC-013 state identity `FixedWindowSimpleRateLimiter` writes (§6 above) and
never invokes `incrementBudget()`, `incrementBudgetWithSeed()`, `block()`,
`set()`, or another enforcement mutation primitive. Under DEC-032,
`RateLimiterBuilder::buildOperationalReader()` requires
`OperationalReadOnlyStoreInterface`, so reads use `peekBudget()` /
`peekBudgetAt()` (plus `RateLimitStoreInterface::isHealthy()`) and never mutate
persisted state; a directly constructed Advanced Path reader backed by a legacy
store that does not implement `OperationalReadOnlyStoreInterface` falls back to
`getBudget()` / `getBudgetAt()`, which may perform store-side expired-key
cleanup.

`SimpleRateLimitOperationalSnapshotDTO` exposes: `policyName`, `observedAt`,
`backendHealthy`, `limit`, `intervalSeconds`, `count`, `remaining`,
`epochStart`, `resetAt`, `fromPreviousGeneration`. `count` is the persisted
count of the effective active fixed window (`0` if no active window exists);
`remaining` is `max(0, limit - count)`; `epochStart`/`resetAt` are `null`
when no active window exists. It never exposes the raw subject, key secrets,
or physical storage keys.

Resolution order matches the rotation contract in §8, but read-only: derive
Current, read Current; if Current's epoch is active, Current wins. Otherwise,
if a previous key secret is configured, read Previous; if Previous's epoch is
active, report it with `fromPreviousGeneration = true`. Current always wins
when present; there is never a `max()`/sum() merge, and reading Previous
never creates Current, never increments Previous, and never changes an
existing epoch's start or reset boundary.

The recommended path is
`RateLimiterBuilder::buildOperationalReader(): CompositeRateLimitOperationalReaderInterface`,
which coordinates this reader together with the score-based Advanced Path
from the Builder's own current registered state:

```php
$reader = $builder->buildOperationalReader();
$snapshot = $reader->readSimpleThrottle('checkout_attempts', $customerId);
```

`readSimpleThrottle()` resolves the exact simple policy registered via
`withSimpleThrottlePolicy()` by name; an unregistered name raises
`RateLimiterException`, with no fallback to a policy the Host supplies again.
See `examples/simple-fixed-window.php`, which reuses one Builder instance for
both `build()` and `buildOperationalReader()` and proves that the operational
read after the consume demonstration does not itself create a new consume.

---

**This document is authoritative.
Simple throttling semantics, its key contract, and its failure contract MUST NOT be altered without explicit versioning.**
