# RateLimiter — Failure Semantics (Official)

**Package:** maatify/php-rate-limiter
**Namespace:** `Maatify\RateLimiter`
**Status:** LOCKED — Security Contract

This document defines how the RateLimiter behaves when **internal failures occur**.
It specifies when the system must fail closed, fail open, or enter a strictly bounded degraded mode.

Failure semantics are **security-critical** and MUST NOT be altered implicitly.

DEC-015 defines the Gate-11 resilience boundary: operational backend failures
use the explicit package-owned `BackendFailureException` contract. Only that
typed contract enters circuit accounting and bounded fallback. Invalid input,
configuration, capability/contract violations, malformed persisted state,
invariant failures, programming errors, `TypeError`, unknown `Throwable`, and
untyped Host-store exceptions remain explicit exceptions and never become
`FAIL_OPEN` or `DEGRADED_MODE` allowance. If persistent circuit state itself is
unavailable, the package may use a bounded process-local emergency circuit.
While that local state is active it is authoritative for the current runtime:
restored persistence is not read for reconciliation, replacement, or writeback,
and storage recovery is not circuit recovery. Emergency ownership has two
bounded lifecycle forms. A tripped `OPEN`/`HALF_OPEN` episode, or a `CLOSED`
state with active local protection, remains authoritative through the locked
local recovery path until genuine `CLOSED` recovery. A pre-trip `CLOSED`
episode remains authoritative while at least one failure timestamp satisfies
`failureAt >= now - 10` (so `T+10` remains live) or other local protection is
active. Once that pre-trip state is quiescent, the same load path discards it
and resumes normal persistent ownership without an `OPEN`/`HALF_OPEN` recovery
sequence. Locked recovery timings and signals remain unchanged.

Typed bounded backend-failure fallback is governed by DEC-011. It is separate
from normal-runtime `PolicyCapabilityEnum` classification and is declared through
the public `FailureFallbackConfigurationProviderInterface` contract, which
returns a generic `FailureFallbackConfigurationDTO` made of typed
`FailureFallbackRuleDTO` rules (`FailureFallbackDimensionEnum::ACCOUNT`,
`IP_PREFIX`, or `IP_PREFIX_NORMALIZED_USER_AGENT`, each with a positive limit
and window). Official presets and direct custom policies share this exact
same runtime contract and the exact same validated `LocalFallbackLimiter`
evaluation; there is no separate "official" or "custom" fallback code path.

Simple fixed-window configuration/contract failures remain exceptions: an
unrepresentable integer reset boundary under DEC-014 is rejected before
enforcement mutation and is never converted into quota exhaustion or
`FAIL_CLOSED`. An operational backend failure (`BackendFailureException`) keeps the simple
throttle `FAIL_CLOSED` behavior; malformed persisted state and any other throwable propagate (#185,
F-185-21), and Operational Read remains read-only.

The package-owned zero-configuration presets and their locked caps, resolved
internally by the official policies, are:

* `AUTHENTICATION_PRIMARY`: AccountID 3 attempts / 600 seconds; IP prefix 20
  attempts / 600 seconds; maximum degraded level L2.
* `AUTHENTICATION_STEP_UP`: AccountID 2 attempts / 900 seconds; IP prefix 10
  attempts / 900 seconds; maximum degraded level L2.
* `API_OVERUSE`: IP prefix 120 requests / 60 seconds; IP prefix plus normalized
  user-agent 60 requests / 60 seconds.

Official Login, OTP, and API policies resolve those preset values internally
and require no Host wiring or fallback-specific constructor argument. A
direct custom reusable policy may instead compose its own bounded
`FailureFallbackConfigurationDTO` with numeric values entirely independent of
these presets; the package validates it identically (positive limit and
window per rule, no duplicate dimension, and the capability-specific minimum
dimensions below) and never infers it from `BudgetConfigDTO`, route names, or
policy-name string matching. Invalid fallback configurations (non-positive limit/window, duplicate dimension,
or missing capability-required dimensions) are rejected at policy registration
with `RateLimiterException` (DEC-011) and never enter fallback. A supported
policy that declares no fallback configuration (`null`) or an empty rule list—or
whose rules do not apply to the request context—is conservatively denied during
degraded evaluation and never receives an unbounded allowance. Fallback counters are namespaced by policy name
(`BlockPolicyInterface::getName()`), not by configuration content, so two
policies with different policy names — even when they have numerically
identical configurations, including a custom policy that happens to reuse an
official preset's exact numbers — never share counters.

Within one PHP process, runtimes built with the same policy name use one
fallback namespace even when their `environmentScope` differs (DEC-011,
decision on [#262](https://github.com/Maatify/php-rate-limiter/issues/262#issuecomment-7023816557): option A, document the behavior as it is). The scope is part
of the derivation of storage keys; by itself it does not give a runtime an
independent fallback allowance. In the measured scenarios ([#272](https://github.com/Maatify/php-rate-limiter/pull/272)), two runtimes
with identical fallback configuration and clock shared, for the same dimension,
subject and applicable window, one counter: an allowance consumed through one
was visible to the other. The policy name fixes the namespace; a population is
the namespace plus the dimension plus the window bucket computed from the clock
and the rule's window. Below the 4096 cap the counter differs by the subject
that applies to the dimension; after the cap, new subjects of that
population share its overflow bucket across those runtimes too.
The cap, the overflow bucket and the collection of expired windows are
unchanged (DEC-015). Separate PHP processes keep their own local state. The
circuit state is not part of the fallback namespace. A tripped emergency
state is local to the `CircuitBreaker` instance that holds it (DEC-015); the
persistent circuit state is read from the circuit store the Host supplies,
under the policy name, so whether runtimes share it follows that store and its
keys. The study (S05) gave each runtime its own circuit store, and there one
runtime's circuit was `OPEN` while the other's was not, with the allowance
still shared; it did not measure runtimes sharing one circuit store. The
measurement covered identical configurations and a fixed clock; different clocks or different
fallback configurations under one policy name were not measured, so nothing
is concluded for them. This is not an isolation or confidentiality guarantee,
and it is not a general support statement about hosting two environments in
one process. Fallback consumption and the classification of a backend failure
keep their existing contracts.
Study: `investigations/fallback-env-scope-262/README.md` (#272).

Each policy/dimension fallback population tracks at most 4096 active subjects.
There is no active-entry eviction. Once full, previously unseen subjects share
one conservative overflow bucket for the applicable window. The overflow
bucket cannot create allowance or reset any tracked subject, and expired
counters and their population membership are collected during fallback activity
without evicting or forgetting still-active counters in the same population.

A windowed `fallback_limit_exceeded` denial (`HARD_BLOCK`, block level 2) reports
`retryAfter` as the largest remaining fixed-window time among the fallback
dimensions that denied that same evaluation, assuming no further requests
arrive. It is a wait hint, not a guarantee that the next request is accepted,
and it is not a fixed value. Each applicable rule/dimension is consumed exactly
once per completed fallback evaluation (a rule that does not apply to the
request context—such as `ACCOUNT` with no present account—consumes no counter).
This applies identically to the typed backend-failure path and to
the `OPEN`/`HALF_OPEN` degraded path. Distinct from windowed denials, a
windowless conservative refusal (`retryAfter = 60`, consuming no counter, #283)
applies when a supported degraded policy declares no fallback configuration
(`null`), an empty rule list, or no rule applicable to the request context (for
example an `ACCOUNT`-only configuration and a request without an account), or
when `LocalFallbackLimiter` is invoked directly without an applicable rule
(invalid configurations are rejected earlier at policy registration with
`RateLimiterException`). Policies with at least one
applicable rule, including the official presets (their `IP_PREFIX` rule always applies),
are unchanged.

One public call consumes each applicable dimension once, and only when its final answer is the fallback answer. During a circuit
recovery the evaluation can run again (a Redis conflict at the save of the recovery step, a failed save repeated in this process,
DEC-037), and the fallback counters are process memory that no request overlay holds back; so the recovery evaluation never charges
them, and the call is charged once after its evaluation has ended, from the answer that evaluation chose (the mode it carries is used; nothing is resolved or read again after the recovery save, #259). An attempt that is abandoned or repeated consumes nothing;
a call that ends in the concurrency block (`k4_concurrency_conflict`, retries exhausted) or in a normal evaluation after the circuit
recovered consumes none of the fallback allowance; a `FAIL_CLOSED` answer never does. A `pre+out` attempt remains two public calls and
two units.

---

## 1. Purpose

Failure semantics exist to guarantee **security without weaponized denial-of-service**.

They define safe, bounded, and deterministic behavior when:

* Storage backends are unavailable
* Atomic guarantees cannot be upheld
* State cannot be reliably read or written

Goals:

* Preserve authentication security guarantees
* Prevent permanent or attacker-driven lockout
* Prevent silent bypass or unlimited abuse
* Ensure predictable, auditable behavior
* Prevent infrastructure failure from becoming a security primitive

---

## 2. Failure Categories

### 2.1 Storage Failures

* Redis unavailable, timed out, or saturated
* MongoDB operation failure
* PDO transaction failure
* Connection pool exhaustion
* Memory pressure preventing writes

### 2.2 Atomicity Failures

* Partial writes
* Lost updates under concurrency
* Non-atomic read-modify-write
* Backend isolation guarantees violated

### 2.3 Internal Logic Failures

* Invalid or inconsistent policy configuration
* Corrupted stored state
* Algorithm or version mismatch
* Contract violations by host application

### 2.4 Generation-bound lifecycle state integrity

Lifecycle operations distinguish an ordinary stale or expired lifecycle from
backend corruption. A stale, expired, mismatched, already-claimed, or absent
lifecycle does not satisfy a claim and returns the operation's normal negative
result (`false` for the public claim operation). It must not be treated as
evidence.

Malformed generated score or lifecycle state, including a present-empty or
non-positive `generation`, missing authoritative `expiresAt`, malformed expiry,
partial evidence, non-canonical `reentryGeneration`, or structural corruption,
is an explicit non-backend structural failure (distinct from known operational
`BackendFailureException` outages) raised before any write instead of silently
treating corruption as legacy state, a conflict, or missing evidence; in the official Redis adapter, when a Lua `redis.error_reply(...)` occurs, a
native exception thrown by the Host `RedisCommandExecutorInterface` for that
Redis server error is rethrown unchanged (DEC-018, not wrapped into one
exception class — preserving that thrown object's own information without
guaranteeing the original Redis server error text was supplied in it), whereas
if the executor returns a bare `false` (for example `\Redis::rawCommand()` or a
forwarding callable returning `false` with client last-error text instead of
throwing) or any other malformed direct/inner semantic command reply on these
command-specific paths, the PHP decoder rejects it with an adapter-generated
non-backend `RateLimiterException` (which cannot recover original server error
text) rather than an ordinary miss or conflict; neither outcome proves storage
rollback. Inside `transactRequest()`, outer overlay envelope validation before
delta decode, delta JSON decoding (`\JsonException`), decoded delta structure
validation, and tagged incomplete live-load replies follow the incomplete-overlay
boundary in §2.6.1 (DEC-050, rejected all-or-none before delta import), while a
malformed inner semantic reply after a complete overlay delta follows DEC-050's
outward failure/verification precedence. On reads, core score fields, `generation`, and `expiresAt` are
validated on the selected source before logical expiry is judged, whereas
lifecycle evidence is inspected only after the selected source passes physical
liveness and logical expiry checks (a logically expired read returns `null`
without inspecting evidence). Legacy state with both `generation` and
`expiresAt` absent derives its compatibility-read expiry from its backend TTL
(DEC-039), while generation-less state carrying a valid stored `expiresAt` uses
that stored expiry; legacy state is upgraded on its first real mutation. For a
legacy source without a stored `expiresAt`, the compatibility read derives that
expiry once from the key's remaining lifetime and carries it forward in the
snapshot, and the first real mutation writes it as the logical `expiresAt`.
That mutation fences a legacy source without a stored `expiresAt` by its value,
its `updatedAt`, and the absence of a generation alone and never derives the
expiry a second time (#160, DEC-016 application note), so a change of that
key's TTL alone between the read and the mutation is not staleness. Whenever a
stored `expiresAt` exists on the observed source (generated or
generation-less), mutation compares that observed `expiresAt` against the
snapshot as well. A malformed snapshot
expiry (not a canonical positive integer, or before the observed `updatedAt`) is
an explicit contract failure before any write.

A generated score is judged by its logical `expiresAt` alone; its physical
backend lifetime only says whether the key is alive (#153 phase 2, LT-P2-02).
A logical expiry that differs from the physical lifetime is therefore not
corruption.

### 2.5 Time authority and clock skew (#153 phase 2)

**One logical time authority.** Caller-time operations use the Host's
`ClockInterface` to decide logical deadlines. When composed through
`RateLimiterBuilder`, `RequestScopedClock` samples it once for `limit()`,
`claimPostPunishmentReentry()`, and `consume()` and passes that reading to
caller-time store operations (DEC-016). Physical key lifetimes use the Redis
clock; the request overlay/commit (DEC-050, superseding DEC-037) and the
physical rotation-bridge fallback read Redis `TIME` strictly for physical expiry
bookkeeping. Operational readers (`RateLimitOperationalReader`,
`SimpleRateLimitOperationalReader`) sample the Host clock independently during
their reads (`observedAt` and per-family reads) rather than guaranteeing one
atomic cross-key snapshot sample.

`EvaluationPipeline::addBoundedSnapshot()` takes one reading and passes that
same reading to the store and to the snapshot validator (#160); it no longer
reads the clock twice. This does not make the rest of a call single-read: a
pipeline built outside `RateLimiterBuilder` must be given a clock that holds one
reading per call, as the builder does with its `RequestScopedClock`, or the
other readings inside the same call can still differ across a second boundary.

**Host duty: a fleet that shares one Redis shares one time source.** The Host
owns its clock (PACKAGE_BUILDING_STANDARD §2, §25). One Host is consistent with
itself. Across Hosts, a value written by Host W and read by Host R carries the
offset between their clocks. Let δ = W − R, or the size of a backward clock step
on one Host. Then:

* **The bounded correlation snapshot (Login, OTP, every `DISTRIBUTED_ACCOUNT`
  policy).** A window that W created makes R's pre-check fail with
  `RateLimiterException('Bounded correlation store returned an invalid snapshot.')`
  until R's clock reaches the second of the window's creation. That is at most
  δ after the write. The validator has no tolerance, by decision. An exception
  of this kind reaches the Host unchanged: there is no circuit report and no
  fallback (§5).
* **Decay, an L2+ block honoured, the account budget, re-entry, and the decay
  pause.** Each decision taken against a stored boundary moves by δ, in R's time.
  For example, a block ends up to δ early or late.
* **Bound.** Every effect is bounded by δ: by the largest clock offset between
  the Hosts that share the store, or by the largest backward step. With one time
  source for the fleet, δ is the synchronisation error of that source. The
  measured size is in `investigations/clock-skew-153/phase2/RESULTS.md` (the
  two-clock arm).
* **Whole-second resolution.** Stored deadlines have whole-second resolution.
  Two Hosts whose clocks differ by a fraction of a second can differ by one
  decision at a deadline boundary, and by one second in `retryAfter`. When a
  block hands over to a cycle pause, the reported `retryAfter` can differ by the
  length of the pause. The difference in end time is at most one second.

A Host store that does not implement the additive `CallerTime*` capability
interfaces keeps its own time source. For that store, the difference between its
time and the Host clock has the same effects, with δ = that difference.

**Expired, not corrupt (LT-P2-03).** A correlation window, watch flag, or bridge
whose logical `expiresAt` has been reached while its key is still physically
present is **expired**: the operation treats it as absent and starts a new
window. This covers a Host clock ahead of the Redis clock and the last fraction
of a second of every key's life (#155). The documented cost is that a stored
deadline in the past on a live key is no longer detected as corruption. Every
other structural check (format, missing field, missing TTL, capacity, overlap)
still fails explicitly.

**Expiries Redis cannot represent, and expiries the account may not set
(LT-P2-12, DEC-042).** Distinguish two direct-path protections on Redis 7+:
(1) the **scoped direct actual-plan ACL preflights** detailed immediately below
(bounded observation/device-cap plans, hard-block publication, budget/score, and
admission write paths) validate their planned commands with `redis.acl_check_cmd`
**before** the first write; and (2) for remaining direct expiry-command refusals
(where no prior whole-plan ACL preflight rejected the call), the store checks an
expiry against the caller's time first and Redis itself is the final judge through
`EXPIRE` / `PEXPIRE` / `PEXPIREAT` run under `redis.pcall`. When Redis rejects
that expiry, the operation deletes every key that call created. What the caller
then sees depends on **why** Redis refused, which the script decides with
`redis.acl_check_cmd` on the same command and arguments:

| Why Redis refused | Caller sees | Keyspace |
| --- | --- | --- |
| The account may not run the expiry command (ACL) | a `NOPERM` error reply naming the command, never the key or a value | the keys the call created are deleted; see the note below |
| A lifetime Redis cannot represent (range) | `RateLimiterException('expiry not representable')` | the keys the call created are deleted; see the note below |
| `acl_check_cmd` absent (Redis older than 7.0) or failing | `RateLimiterException('expiry not representable')` | the keys the call created are deleted; see the note below |

An expiry refusal is a server reply: it keeps the classification the Host executor gave it
(DEC-018) and is not reclassified into `BackendFailureException`, the typed
operational backend failure of availability, transport and command-execution
failures (DEC-015), which stays for the failures the executor classifies as such,
including a proven connection failure. Inside `transactRequest()` the scripts run
against the request overlay, which hides `acl_check_cmd`: the overlaid
evaluation answers as before, and the save's own ACL preflight is DEC-041.
`SET … EX` is never used as the judge: past Redis's bound, Redis 7.0.15 rejects
it, while Redis 8.10.0 replies `OK` and stores nothing.

**What the cleanup guarantees, and what it does not.** The cleanup deletes the
keys *this call created*. It does not restore a key the branch had already
deleted or rewritten before the refusal (for example a stale pair removed before
its fresh write, or the content of an existing key rewritten before its expiry).
The evidence (`investigations/expiry-provenance-270/`) shows an unchanged
keyspace only for the states it measured: a new key, an existing key, and the
prerequisite states listed there. No claim of blanket rollback, state invariance
beyond those measured states, or whole-plan ACL preflight on every direct
primitive is made.


**Direct bounded snapshot and observation-group ACL refusal (F-G4-11).** On Redis 7+, the non-rotating
`addDistinctBounded*` snapshot operation, `addDeviceCapPairAt`, and the bounded/WATCH plans saved through
`commitBoundedObservationGroup` / `commitDeviceCapPlans` check their entire actual write plan before the first modification.
The check uses the same commands, keys, arguments, order and required operations as execution. A duplicate/full bounded
observation requires no write permission. Group fingerprint comparison and required-TTL validation precede the check;
a genuine conflict retains its existing result without writing. ACL refusal is native `NOPERM bounded observation: …`
with the command and plan position only, never a key/value: no data, metadata or prior scope is changed and no retry or
fallback is caused by this refusal. Other explicit errors retain their own contracts (DEC-015/018).

This direct preflight is absent inside the request overlay; DEC-041 still checks the final actual request save. Relative
expiry commands, retained TTLs, membership/cap/WATCH semantics and clock authority do not change. Only bounded snapshot
EXPIRE operations carrying created-key cleanup metadata keep the DEC-042 pcall judge and cleanup described above.
WATCH SET EX / EXPIRE retain their previous redis.call execution and direct limits, without a pcall judge or created-key
cleanup added to them. This is not rollback for other Redis errors, and does not claim that every direct script has a
whole-plan ACL preflight.

**Direct hard-block publication ACL refusal (F-G4-12).** On Redis 7+, `blockWithCycleTracking()` and
`blockWithPunishmentLifecycleTrackingAt()` read and validate their required state, preserve optimistic-conflict and
native-result-bound precedence — checking native representability of the actual returned block (including a retained
stronger or same-level-longer live Current block) before the first write on `blockWithPunishmentLifecycleTrackingAt()`
without narrowing `blockWithCycleTracking()` — and derive one actual ordered write plan inside HARD_BLOCK. That same list of commands,
keys and arguments is ACL-checked before its first write and then executed. A denial is native
`NOPERM hard-block publication: the account may not run COMMAND (plan step n of m)` without key/value material; it leaves
all state and physical deadlines unchanged and causes no retry or fallback. Only required branch operations are checked.
Current-only publication, Previous read-only history, fixed pauses, stable lifecycle identity, relative TTL authority and
operation order are preserved. Cycle pruning serializes the same validated cutoff as a complete exact decimal with an
exclusive bound: the cutoff member and newer cycles survive, keeping the planned post-prune existence/TTL invariant.
TTL planning includes the loss of a pause key's old TTL when pruning deletes its last
member before reinsertion. Required reads finish before the first write; an unnecessary extension adds no EXPIRE.
The request overlay omits direct ACL checking and DEC-041 governs its final save. Existing expiry pcall/created-key
cleanup retains its DEC-042 limits; this guarantee is not rollback for non-ACL Redis errors, does not prove no write
occurred after a malformed raw reply, and does not cover every direct primitive.

**WATCH identity (DEC-051 / F-G4-14).** Strictly identical logical Current/Previous WATCH keys
use one ordinary WATCH increment at the same caller time, with its native result, validation,
ACL provenance and fixed TTL. There is no distinct Previous to add or preserve in that case;
different keys retain read-only Previous and the existing rotation contract. Overlay commit
remains DEC-041/050, and direct expiry cleanup retains its existing bounded scope.

**Direct state mutation ACL refusal (F-G4-15).** The score increment, snapshot-fenced write, replace/set,
budget increment/seed, block set, probe lease and lifecycle mutate/claim scripts build one actual ordered plan after
required reads, structural validation, native-result and expiry checks. On Redis 7+, the whole list is checked with
`redis.acl_check_cmd` and that same list is executed. A refusal answers
`NOPERM direct state mutation: the account may not run COMMAND (plan step n of m)` before any write or expiry change,
without key/value material, retry or fallback. Only the selected branch's commands are required. HINCRBY remains
HINCRBY; its ACL refusal is not integer overflow. SET KEEPTTL/NX, relative expiry, no-op/conflict results and
Current/Previous semantics retain their existing order and authority. Exact replies derive from validated pre-state
and known arguments rather than unnecessary post-write reads. Each expiry carries an independent created-key snapshot;
DEC-042 cleanup for non-ACL expiry errors remains bounded and is not rollback for other Redis runtime errors.
The request overlay hides direct ACL checking; DEC-041/050 still govern its final save.

**Returned native fields (F-G4-16).** Score replacement checks the previous signed value, then previous updatedAt,
against this PHP worker's exact native integer range before mutation or ACL planning. Active selected Current budget
increments (seeded or unseeded) retain count-overflow and Simple reset-boundary precedence, then check the returned
epochStart before HINCRBY. Clock skew does not require now >= epochStart. Stale Current fields that are not returned
and unused seed fields acquire no new native restriction; fresh/selected seed fields retain their existing contracts.
Tagged non-mutating Lua results become the existing PHP `RateLimiterException` messages `Malformed score value.`,
`Malformed score updatedAt.` or `Malformed budget epochStart.` on both client shapes. These legacy texts do not mean
that valid Redis64 data is structurally corrupt merely because a narrower worker cannot return it. No DTO widening,
clamping, fleet-wide 32-bit limit, fallback, retry or PHP pre-read/rollback is introduced. In a held request, these
semantic PHP refusals follow a complete read delta: an uncaught error over current state saves nothing; a proven
conflict retains the existing bounded re-evaluation rule. Catch/continue can save unrelated valid held work, but no
mutation from the refused operation. A malformed Host reply after a Redis write retains its separate outcome limits.

**Direct correlation mutation ACL refusal (F-G4-13).** DISTINCT/WATCH mutations and the rotated distinct/WATCH
paths validate the required state, native bounds and required TTL/bridge plan before mutation, including stale-pair DEL.
On Redis 7+, one actual ordered command/key/argument plan is ACL-checked and then executed. A refusal answers native
`NOPERM correlation mutation: the account may not run COMMAND (plan step n of m)` without key/value material, before
any write, without retry/fallback. INCR permission refusal is detected before execution and is not watch-count overflow;
other INCR pcall failures keep their prior overflow semantics. Retained windows require no new expiry; successful write
order, fixed relative Current TTL, absolute Bridge deadline, cap/member material and Previous read-only semantics remain.
Required reads finish before mutation; DISTINCT uses its pre-count and SADD result, no-Previous rotated snapshots use
pre-members plus the admitted member, and WATCH uses exact prevalidated decimal counts. Consequently fresh DISTINCT
needs no final SCARD, empty no-Previous snapshots need no SMEMBERS, and fresh rotated WATCH needs no GET of Current;
required reads of retained or Previous state are still enforced. No representative permission check substitutes for these
unneeded reads. The overlay omits direct ACL judgment; DEC-041 remains the sole final-save ACL gate, including required
PEXPIREAT there. Each expiry retains a separate snapshot of its already-created keys and the existing DEC-042 cleanup
limits. No rollback guarantee is added for range/runtime errors after execution begins or for other direct primitives.

---

### 2.6 Overlapping calls (DEC-040)

A runtime graph, together with the store objects and package-owned resources it is built on, serves **one independent call at a time**. A call that begins while another is in flight on the same graph, or on a shared owned resource (a store, circuit breaker, or package-owned clock resource such as a `RequestScopedClock` or a `DecayCalculator`'s reported `HostClock` wrapper) the graph shares with another graph, is **refused** with `OverlappingRequestException` before provider lookup, reading its clock, touching the breaker, sending a Redis command or changing anything the call in flight holds. Sharing only a raw Host clock object (passed in the clock role with independent stores and separate package-owned calculators/wrappers) does not create a shared owned resource, whereas sharing an actual `DecayCalculator` (or other package-owned clock resource) across independent stores does.

* **It is an integration error, not a failure mode.** It is not a `BackendFailureException` (no circuit report, no fallback, no consumed fallback allowance), not a `RateLimitConcurrencyException` (it is never answered by the concurrency block and never retried by the library), and never an `ALLOW`, a block or any other answer of the rate limiter. Retrying is the Host's choice and is safe only after the call in flight has finished.
* **What is nested, and so is not refused.** Everything one call does by itself inside its own request (the recovery step, the pipeline, the admission scripts, the nested store transaction, the outcome claim as its own atomic command, the release of held signals): operations from the owner's execution context while no Host crossing of that call is open.
* **A Host callback is not the call.** The executor, the signal emitter, the clocks, the device resolver and the policy getters are Host code: a library call they make from the stack of the call they serve is a re-entry and is refused, even though it comes from the owner's execution context.
* **Independent graphs are unaffected.** Graphs that own their store object, circuit breaker and package-owned clock resources remain independent callers of the same Redis (sharing only a raw Host clock object with separate package-owned calculators/wrappers does not create a shared owned resource); conflicts between their valid requests stay under DEC-037. There is no lock across workers.
* **Readers are calls too.** The operational readers are refused while a call is in flight on their store or any other shared owned resource (such as a shared `DecayCalculator`'s reported clock resource); concurrent monitoring uses its own graph, store object, connection and package-owned collaborators.
* **Ownership is released by unwinding.** A suspended call that is never resumed and never destroyed keeps its resources, and every later call on a graph that shares them is refused until it is destroyed (destroying a Fiber unwinds it). There is no timeout release.

### 2.6.1 Complete read sets before request save (DEC-050)

`RequestAtomicStoreInterface` permits saving only when every read required by the evaluation is provable and unchanged.
Catching a step failure does not permit saving when that step did not supply a trustworthy read set. A custom store that
can prove the reads need not adopt the official adapter's private mechanism.

The bundled Redis store throws a non-backend `RateLimiterException` for an invalid outer reply before decoding the
delta, for an invalid decoded delta structure, or for a tagged incomplete live-load reply (such as a `pcall`-wrapped
circuit read failing to load live state). A delta JSON decoding failure propagates its `\JsonException` unchanged; an
executor-thrown `Throwable` propagates unchanged (DEC-018). The first incomplete-step error is retained, subject to the
existing DEC-050 precedence. Delta entries are validated (exact outer shape, declared unique
keys, non-object entries) and imported together; a malformed delta's valid prefix never
becomes trusted state. On normal callback return, an observed backend failure takes precedence (F-G4-07); otherwise the
same first incomplete-step error is thrown without verify, retry or commit, even with no held writes. Root/E1/nested and
admission overlay operations share this boundary; each outer attempt and root clone starts without transient failure.

When a Throwable ends the callback, explicit backend/overlap errors propagate unchanged without verify/retry. With an
observed backend failure, a later callback Throwable also propagates unchanged without verify/retry. Otherwise only a
verified conflict in the previously trusted held set permits bounded retry. Empty state or verify=1 throws the same
callback error; partial verification does not prove a failed step's unknown reads current. When verification is reached,
only 0/'0' proves conflict and 1/'1' means unchanged. Other replies throw non-backend
`RateLimiterException('Malformed request verify response.')` without retry. An executor failure propagates unchanged
(including ACL refusal) and takes precedence over the callback error. There is no repair read or
retry merely because an incomplete error was recorded. Pre-dispatch validation and semantic PHP validation after a
complete delta do not mark every callback error as an incomplete overlay operation.

These errors retain their actual exception contracts: only BackendFailureException participates in circuit/fallback
accounting (DEC-015/018). PING's handled unhealthy result, independent outcome claim/settlement, unknown outcome after a
lost commit reply, signals, retry budgets and save ACL/expiry rules are unchanged. This does not extend Redis atomicity
to OOM or read-only-replica errors after writes begin. DEC-050 supersedes DEC-037 for this completeness boundary;
historical references to DEC-037 are read with its successor.

**Account-budget epoch and cooldown remaining arithmetic (D42, D105).** When `BudgetTracker::isExceeded()`,
`RateLimitOperationalReader`, or `EvaluationPipeline::acquireBudgetCooldown()` evaluates 24-hour epoch membership or
cooldown remaining duration, a negative consumed timestamp (DEC-017) or a present future cooldown marker whose exact
final remaining duration exceeds the native PHP integer range raises an explicit non-backend `RateLimiterException`.
The arithmetic error itself is never classified as `BackendFailureException`, never enters fallback/degraded allowance,
never saturates like score decay, and is never itself converted into a normal allow or block decision. On an eligible
`EvaluationPipeline::process()` cooldown-acquisition path, an existing future cooldown marker whose exact remaining
duration exceeds native `int` raises this refusal in that attempt without issuing a new cooldown by that branch. Inside
`transactRequest()`, however, the final outward outcome follows the existing DEC-050 callback-error, verified-conflict,
and verification precedence rules above (including bounded re-evaluation when a conflict is proven in trusted held
state, in which case a later valid evaluation can return normally). Sequential non-atomic custom stores retain their
existing per-step write semantics (no whole-request zero-write guarantee), independent admission settlement is
unchanged, and Redis retains its Lua exact-time bounds (no native64 Redis claim).

### 2.7 Request save and the Redis ACL (DEC-041)

The request save (`transactRequest()`, DEC-037) asks Redis for three different kinds of permission, and they fail in different places. The account of the Host must grant all of them:

| Kind | What the account needs | Where a refusal surfaces | State after a refusal |
| --- | --- | --- | --- |
| **Entering the script and its keys** | `+eval`; **read and write** access to every key the script declares (`~<pattern>`; `%R~` alone and `%W~` alone are refused at `EVAL`). The pattern must also admit the **empty-string placeholder keys** some scripts declare (hard-block and lifecycle reads): a prefix pattern alone refused the first such step on the engine path, and adding the empty pattern `~` admitted it | the `EVAL` itself, a top-level `NOPERM` error reply, before any script runs | unchanged |
| **Reads of the overlay and of the comparison** | `+time` and `+exists` always; `+type` and `+pexpiretime` plus the read of the key's type (`+get`, `+hgetall`, `+smembers`, `+zrange`) **only for keys that already exist**, so a test on an empty Redis understates what a running system needs | inside the script (`ERR The user executing the script can't run this command or subcommand`), during an evaluation step, `verify` or the comparison of `commit` | unchanged (nothing has been written yet) |
| **Save commands** | `+del`, `+set` (string keys), `+hset` (hash keys), `+sadd` (set keys), `+zadd` (sorted-set keys), `+pexpireat` (a key with a future expiry); a plan without expiry or with an expiry already passed needs no `+pexpireat` | the whole plan is checked with `redis.acl_check_cmd` before the first write: `NOPERM request commit: the account may not run <COMMAND> (plan step <n> of <m>)` (command and position only, never a key or a value) | unchanged: nothing is written, deleted or re-expired |

* **Provenance.** Every refusal is a Redis error reply, not a transport failure: it reaches the Host through the executor unchanged (DEC-018), is **not** a `BackendFailureException`, and so raises no failure signal, no circuit report and no fallback consumption (the study measured the local fallback counter directly), and the request is not evaluated again because of it. A real conflict is decided first and recalculates under DEC-037.
* **What this does not guarantee.** The preflight answers the ACL question atomically with the writes. It is not a rollback: other Redis errors during the writes (memory limit, read-only replica, client limits) are not covered, and DEC-037's all-or-none claim is not extended to them.
* **What was tested.** Redis 7.0.15, a single instance, `EVAL`, RESP2; two client shapes (the suite's RESP client and ext-redis 6.3.0 `rawCommand()`); PHP `PHP_INT_SIZE` 4 and 8; the request path (`transactRequest()`) and the engine path for the `login_protection` policy (`tests/Integration/Redis/RequestSaveAclRedisTest.php`). **Not tested in this study**: other Redis versions or Valkey, Cluster/Sentinel, RESP3, Predis, `EVALSHA`, and the recovery and admission paths. For direct expiry commands outside a request see the DEC-042 rules in §2.5.

### 2.8 Admission operations and the Redis ACL (#282, #281, DEC-036, DEC-018)

The admission store operations run on Redis 7.0+ (`redis.acl_check_cmd` is required by the package's supported Redis 7+ baseline). The three write paths (`CLAIM_WITH_OUTCOME`, `RESERVE`, and `OUTCOME`) validate all keys and fields first, derive their **actual write plan** in execution order, and check every planned write command with `redis.acl_check_cmd` before the first write. Request-overlay evaluation commits (`transactRequest()`, DEC-037 / DEC-041) are separate and documented in §2.7 (`NOPERM request commit: …`).

* **Atomic permit settlement (`claimAdmissionPermitWithOutcome()`, `CLAIM_WITH_OUTCOME`):**
  Requires `+eval`, read/write access to declared keys, `+hset` (the permit claim write, which every settlement needs), plus the write commands of the branch each scope actually takes:

  | Scope and outcome | Write commands of the plan |
  | --- | --- |
  | Set-size scope, **failure** | `+zremrangebyscore`, `+zadd`, `+expire`; plus `+zrem` when the scope settles a pending member |
  | Set-size scope that settles pending members, **success** | `+zrem` on the set unless it keeps settled members; plus `+zrem` on the pending set only when that member's pending score is still in the future |
  | Set-size scope that does not settle pending members, **success** | `+zrem` on the set |
  | Counter scope, **success** (or failure when the scope releases on failure) | `+zrem` when it has a member (in `CLAIM_WITH_OUTCOME`, the permit id by default; in direct `OUTCOME`, the permit id if present, otherwise no `ZREM`) |
  | Counter scope, **failure** that does not release | none |
  | Bucket scope, **success** with an existing bucket | `+del` when the refund fills it, otherwise `+hset` and `+expire`; a bucket that is absent needs nothing |
  | Bucket scope, **failure** | none |

  A command no chosen branch issues is not required. Refusal reply: `NOPERM admission outcome settlement: the account may not run <COMMAND> (plan step <n> of <m>)`.

* **Direct reservation (`reserveAdmission()`, `RESERVE`):**
  Requires `+eval`, read/write access to declared keys, and only the write commands of the branches actually taken: `+set` only when registering an unregistered shared configuration; `+zremrangebyscore`, `+zadd`, and `+expire` for counters, newly observed devices (an already-known device needs no write), and settling pending sets (`EXPIRE` on `pending` is omitted when a surviving member already has `TTL >= life`); `+hset` and `+expire` for buckets and issued permits. Gate refusals, `permit_exists`, and shared-configuration mismatches return before Phase 3 and require no write-command permissions (read and `EVAL` key-access permissions are still required). Refusal reply: `NOPERM admission reservation: the account may not run <COMMAND> (plan step <n> of <m>)`.

* **Direct outcome (`applyAdmissionOutcome()`, `OUTCOME`):**
  Does not claim a permit (no permit `+hset`), requires only the scope write commands of the branches actually taken (same scope table as above), and is **not idempotent**. Refusal reply: `NOPERM admission outcome: the account may not run <COMMAND> (plan step <n> of <m>)`.

* **Provenance & state after a refusal.** Every actual-write-plan ACL preflight refusal (`redis.acl_check_cmd`) names only the command and its plan position (never a key, value, or permit id); `EVAL`/key-pattern ACLs still fail at `EVAL` (`NOPERM`) and read ACLs fail inside Lua (`ERR`). Every refusal follows the server-error contract of DEC-018 (a `RateLimiterException` through an executor that raises it such as `RespRedisCommandExecutor`, or the client's own native exception through a Host bridge such as `RedisException`), is **not** a `BackendFailureException`, and raises no failure signal, circuit report, or fallback consumption. Nothing was written: permits stay `ISSUED` (or untouched) and every key, value, and `PEXPIRETIME` remains unchanged, so a permit-bound settlement can be retried once the account is whole and the permit is still within its deadline, and the repeat guard remains intact (`duplicate` / `conflict` after a committed settlement).
* **What this does not guarantee.** The preflight answers the ACL question atomically before the first write. It is **not** a rollback for other runtime Redis errors during execution (such as memory limits or a read-only replica).
* **What was tested (historical study vs. current suite).** Historically verified on Redis 7.0.15, a single instance, `EVAL`, RESP2, PHP `PHP_INT_SIZE` 4 and 8 (including the former `php32` group prior to PHP 32-bit scope withdrawal under #378). Current maintained regressions live in `tests/Integration/Store/AdmissionOutcomeAclPreflightRedisTest.php` and `tests/Integration/Store/AdmissionReservationAclPreflightRedisTest.php` under the supported 64-bit integration suite.

## 3. Failure Modes

The RateLimiter supports **three explicit and mutually exclusive failure modes**.

### 3.1 FAIL_CLOSED (Security First)

**Definition:**

* The action is denied.
* A blocking decision is returned.

**Rules:**

* MUST NOT silently allow actions
* MUST be deterministic
* MUST NOT depend on retries

FAIL_CLOSED is allowed only for security-critical operations and MUST NOT persist indefinitely without bounded fallback.

---

### 3.2 FAIL_OPEN (Availability First)

**Definition:**

* `failureMode` is reported as `FAIL_OPEN` (distinct from the final `decision` field: supported registered `FAIL_OPEN` policies are validated at registration to carry required bounded K1/K2 dimensions per DEC-011—both dimensions always apply—so the Engine returns `ALLOW` within the process-local guardrail budget and returns `HARD_BLOCK` at block level 2 with a positive windowed `retryAfter` and reason `fallback_limit_exceeded` while `failureMode` remains `FAIL_OPEN` once a guardrail cap is exceeded; the windowless `retryAfter = 60` defensive refusal belongs to direct local evaluation without an applicable rule or to supported `DEGRADED_MODE` policies with no applicable rule, not to a registered `FAIL_OPEN` Engine policy).
* Within the process-local guardrail budget, the action is allowed.
* No shared counters are incremented.
* No shared penalties are escalated.

**Constraints:**

* MUST be explicitly declared by policy
* MUST NOT create or mutate shared state
* MUST NOT be applied to authentication or step-up flows

**v1.2.0 Constraint (Anti “Circuit Breaker Hammer”):**

FAIL_OPEN MUST still be **bounded**:

* Implementations MUST apply process-local coarse throttles (per PHP process, not an aggregated multi-worker node cap) on the policy's required bounded dimensions (K1/K2 for `API_OVERUSE` / `FAIL_OPEN` policies),
* using the official static preset caps defined in §4.3 for `ApiHeavyProtectionPolicy` or a valid Host-owned typed `FailureFallbackConfigurationDTO` (DEC-011) for a direct custom policy.

---

### 3.3 DEGRADED_MODE (Bounded Safety Mode)

**Definition:**
A temporary, explicit, and strictly bounded mode entered when the primary backend is unhealthy.

DEGRADED_MODE is **not FAIL_OPEN** and **not FAIL_CLOSED**. `failureMode` is reported as `DEGRADED_MODE`, distinct from the final `decision` field: within the process-local fallback budget the action is `ALLOW`, and once a process-local fallback cap is exceeded—or when a supported policy has no declared fallback configuration (`null`), an empty rule list, or no rule applicable to the request context (conservative `retryAfter = 60`)—the Engine returns `HARD_BLOCK` at block level 2 with a positive `retryAfter` and reason `fallback_limit_exceeded` while `failureMode` remains `DEGRADED_MODE` (invalid configurations are rejected at policy registration with `RateLimiterException`).

**Core Properties:**

* Time-bounded (each process-local counter follows its own fixed-window lifetime and expires naturally at the end of its window; counters are never reset by successful requests or evicted while active)
* Scope-bounded (process-local per PHP process, not aggregated across separate worker processes)
* Non-persistent to shared stores
* Observable
* Exit is mandatory
* Must not create “harvest windows” via unlimited resets

---

## 4. Policy-Based Failure Semantics

Failure semantics are selected **per policy**, never globally.

---

### 4.1 Login Protection Policy

**Primary Mode:**

```
FAIL_CLOSED
```

**Mandatory Degraded Behavior:**

If storage failures persist beyond a short bounded interval:

* Enter `DEGRADED_MODE`
* Apply coarse, process-local, in-memory limits (per PHP process):

  * Per IP prefix (K1)
  * Per AccountID (K4) if resolvable
* Caps MUST be:

  * Lower than normal operation
  * Identical across all nodes (static constants)
  * Independent of historical shared state

**Degraded Caps (LOCKED constants):**

* Per `AccountID` (K4): max **3** login attempts per **10 minutes**
* Per `IP_PREFIX` (K1): max **20** login attempts per **10 minutes**
* Max block level in degraded: **L2**

**Anti-Reset Guard (v1.2.0):**

While in DEGRADED_MODE, process-local in-memory counters MUST NOT reset on successful requests or be prematurely evicted while their fixed window is active (each counter naturally expires at the end of its own fixed window—e.g. 10 minutes for Login—and expired counters and their population membership are collected during fallback activity without forgetting still-active counters). This prevents “clean slate” harvesting within an active degraded window.

**Explicit Guarantees:**

* No unlimited retries
* No permanent account lockout
* No escalation beyond L2 in degraded mode
* No persistence to shared stores
* No timer-based periodic denial (only attempt-based throttling)

**Explicitly Forbidden:**

* Silent FAIL_OPEN
* Infinite retries
* Permanent account blocks
* Carrying degraded penalties back into shared stores

---

### 4.2 OTP / Step-Up Protection Policy

**Primary Mode:**

```
FAIL_CLOSED
```

**Degraded Behavior:**

* DEGRADED_MODE MAY be entered
* Enforcement MUST be stricter than login
* OTP attempts MUST always have:

  * A hard attempt cap
  * Account-level enforcement when AccountID resolvable

**Degraded Caps (LOCKED constants):**

* Per `AccountID` (K4): max **2** OTP attempts per **15 minutes**
* Per `IP_PREFIX` (K1): max **10** OTP attempts per **15 minutes**
* Max block level in degraded: **L2**

**Explicitly Forbidden:**

* FAIL_OPEN
* Unlimited OTP attempts
* OTP bypass due to backend failure

---

### 4.3 API Heavy / Brute-Force Protection Policy

**Primary Mode:**

```
FAIL_OPEN
```

**Constraints:**

* FAIL_OPEN MUST NOT create shared state
* FAIL_OPEN MUST NOT escalate shared penalties
* FAIL_OPEN MUST be observable

**Mandatory Local Guardrails (v1.2.0 — official `ApiHeavyProtectionPolicy` preset):**

Even in FAIL_OPEN, apply process-local coarse throttles (per PHP process, not aggregated across separate worker processes). For the official `ApiHeavyProtectionPolicy` (`API_OVERUSE` preset), the locked caps are:

* Per `IP_PREFIX` (K1): max **120** requests per **minute**
* Per `IP_PREFIX + UA` (K2): max **60** requests per **minute**

Direct custom `FAIL_OPEN` / `API_OVERUSE` policies may declare their own positive bounded K1/K2 caps via a validated `FailureFallbackConfigurationDTO` (DEC-011) instead of reusing these preset numbers. These guardrails are best-effort, stored in static process-local memory, and do not require shared storage. Exceeding a guardrail returns `HARD_BLOCK` (block level 2, positive `retryAfter`, reason `fallback_limit_exceeded`) while `failureMode` remains `FAIL_OPEN`.

**Forbidden:**

* Account-level enforcement in degraded API mode
* Escalation based on degraded data

---

### 4.4 Generic / Simple Fixed-Window Throttling (DEC-013)

**Primary Mode:**

```
FAIL_CLOSED
```

The current simple fixed-window throttling contract (`Maatify\RateLimiter\Service\SimpleRateLimiterInterface`)
is FAIL_CLOSED only. It has no DEGRADED_MODE, no bounded local fallback, and no `FAIL_OPEN`
mode, and it does not participate in the score-model circuit breaker described in §5: it is a
separate, narrower semantic family (DEC-013) and reuses only the atomic budget-epoch storage
primitives, never the score/circuit-breaker machinery.

Two distinct outcomes both surface through `SimpleRateLimiterInterface::consume()`, and they are
never conflated:

* **Normal quota exhaustion** (the resulting persisted count exceeds the fixed-window limit —
  `count > limit`; equality `count <= limit` is allowed per DEC-013) is not a failure. It returns
  a typed `SimpleRateLimitResultDTO` with `allowed = false`, `failureMode =
  SimpleRateLimitResultDTO::NORMAL`, a positive `retryAfter` (`max(1, resetAt - now)` from the
  caller's sampled time), and the stable `resetAt` of the current window.
* **Operational backend failure** — a store call that raises `BackendFailureException` at its own
  call site while reading or incrementing the fixed window (DEC-015 provenance) — returns a typed
  FAIL_CLOSED denial: `allowed = false`, `remaining = 0`, `retryAfter = null`, `resetAt = null`,
  `failureMode = SimpleRateLimitResultDTO::FAIL_CLOSED`. No fake window timing is invented when
  the backend state cannot be determined, and `FAIL_CLOSED` does not prove whether the store
  executed the operation (for example, on a transport failure).
* **Store/executor-level refusals (malformed persisted state, native `PHP_INT_MAX` counter
  overflow, and unclassified throwables)** — malformed persisted state (during preflight read or
  mutation), a counter increment exceeding `PHP_INT_MAX` (or invalid selected seed state), and any
  other non-`BackendFailureException` throwable from a store call propagate unchanged according to
  the store/executor contract (DEC-018, without unifying Redis client exceptions into one class);
  they are never converted into `FAIL_CLOSED` or a normal quota decision (#185, F-185-21; before
  it, every throwable was).

**Explicitly Forbidden:**

* Silent `FAIL_OPEN`
* A `DEGRADED_MODE` or bounded local-fallback path for simple throttling
* Reinterpreting normal quota exhaustion as a backend failure, or vice versa

**Package-owned configuration and contract failures remain exceptions, not results.** An
unregistered policy name, a blank subject, a non-positive consume cost, an invalid policy
(non-positive limit/interval or a blank name — checked package-side against every
`SimpleThrottlePolicyInterface` implementation, not only `FixedWindowThrottlePolicy`), a required
key-rotation migration whose store lacks `BudgetSeedStoreInterface`, or an unrepresentable fixed
reset boundary (DEC-014) all raise `RateLimiterException` rather than becoming a typed
FAIL_CLOSED result or a normal quota decision; see `docs/SIMPLE_THROTTLING.md`.

### 4.5 Admission-Reservation Policies (DEC-015, DEC-024, DEC-033)

* The reservation, the outcome claim and application, the binding-epoch read and the fleet-fence
  read are store operations. A typed outage of any of them is a `BackendFailureException` for the
  **whole request** and takes the existing path: `FAIL_CLOSED` `HARD_BLOCK`, then the open circuit's
  bounded fallback, then `fallback_limit_exceeded`. A transport error by itself does not tell
  the caller whether the backing store completed the operation.
* The opt-in outcome path calls `AtomicAdmissionPermitStoreInterface::claimAdmissionPermitWithOutcome()`.
  The permit claim and admission scope mutations share one Redis script, `CLAIM_WITH_OUTCOME`.
  The separate score pipeline starts only after the store returns an accepted claim.
  The three interruption cases in the DEC-036 integration are:

  | Point of interruption | State retained | Retry with the same outcome and permit |
  | --- | --- | --- |
  | Before the atomic operation reaches its write phase | The permit remains `ISSUED` and admission scope state is unchanged. | If the retry reaches admission before the permit deadline, it can claim and apply the outcome once. |
  | After the atomic operation completes, before the score pipeline starts | Admission scope changes are applied and the permit is `CLAIMED`. No score-pipeline writes have started. | A matching retry that reaches the retained permit returns `permit_duplicate`. |
  | Inside the score pipeline after the admission operation completes | Admission scope changes are applied. Score-pipeline writes that already completed may remain, and later writes may be missing. | A matching retry that reaches the retained permit returns `permit_duplicate`. The score pipeline is not replayed. |

  These cases describe the code boundary under
  [LT-185-36a](https://github.com/Maatify/php-rate-limiter/issues/185#issuecomment-6777464276).
  A typed interruption follows the circuit and fallback rules above. The recorded-outcome
  retry still needs the normal admission path to be available. Integration evidence for the
  interruption cases is tracked in the
  [#203 Lead review](https://github.com/Maatify/php-rate-limiter/pull/203#pullrequestreview-5855986519).
* While the circuit is recovering (`OPEN` past its interval, or `HALF_OPEN`), on the initial `atomicRecovery` path —
  which requires the rate-limit store, correlation store, and circuit-breaker store to be the exact same
  `RequestAtomicStoreInterface` object (`EvaluationPipeline::requestStore()` and `CircuitBreaker::usesStore()`,
  DEC-050) — the recovery step's held writes join the request overlay (a typed `BackendFailureException` during the
  probe or early-answered recovery phase triggers a re-evaluation that uses a separate recovery-only `transactRequest()`
  via `recoverAllOrNothing()` only if recovery is still required after re-checking guard/state and the same-store
  composition still applies, whereas a backend failure during normal processing on a closing request enters
  failure-mode handling, and compositions not sharing one `RequestAtomicStoreInterface` object use direct/sequential
  recovery). On this `atomicRecovery` path, `CLAIM_WITH_OUTCOME` is not held in the overlay: if recovery preflight
  grants permission to proceed (rather than returning early with a guard denial or degraded answer) and evaluation
  reaches an opted-in permit-bearing outcome whose pre-store verification passes without an already-recorded `$settled`
  claim, `CLAIM_WITH_OUTCOME` executes as its own independent atomic command **during the evaluation, before score
  processing** (DEC-036, DEC-050 item 9 — formerly DEC-037 item 7; recovery permission alone does not imply
  `CLAIM_WITH_OUTCOME` is invoked or that score processing completes). Once reached and accepted, that independent
  claim stays `CLAIMED` with its admission effects once regardless of what happens to the held evaluation afterward
  (#258). Beyond a normal returned result whose held writes commit, a non-completing evaluation ends under DEC-050
  boundaries (affecting held writes and held signals only, while any already-committed independent claim remains):
  * **A pre-write rejection or callback abort** (an error over current state before commit): none of the evaluation's
    held writes (held score writes, held probe lease, or held circuit state change) are saved, and its held signals are
    dropped.
  * **A verified Redis conflict** (the save finds that a key in its complete read set changed): that attempt saves none
    of its held writes (neither its held score effects nor its held recovery step). The request is evaluated again from
    fresh state without repeating an independent claim that was already accepted on an earlier attempt. Only a final
    evaluation that completes commits its held writes (its score effects once and, if the circuit still needs it, the
    recovery step with them), and held signals are released only after a confirmed successful return. If a competing
    request has acquired the probe lease or closed the circuit in the meantime, re-evaluation observes the fresh state
    and does not hold a duplicate probe step of its own (DEC-050 item 9).
  * **Retries exhausted** (`RateLimitConcurrencyException`): none of the held writes are saved, held signals are
    dropped, and the engine answers with the concurrency block; if an independent claim already committed during an
    earlier attempt, it stays committed so a matching retry that reaches the retained permit receives
    `permit_duplicate`.
  * **Lost commit reply or post-write runtime error** (DEC-050 §10): a `BackendFailureException` while awaiting the
    commit reply leaves an unknown outcome (held signals are dropped, which does not prove no persistent save
    occurred), and no rollback is promised for Redis runtime errors after writes begin.

  A claim reply lost after the operation completed leaves the permit claimed, as in the second interruption case above.
* Under DEC-033, windowed counters and failure sets operate as sliding sorted sets scored by element
  expiration (`now + ttl`). A refusal writes nothing and never prunes, leaving key TTL and state untouched.
  Admitted reservations and failure outcomes prune expired elements (`score <= now`), write new elements
  scored by expiry, and refresh key `EXPIRE` to `ttl`. A proof refund (`ZREM permitId`) removes the member
  if present and is a no-op if absent.
* In the built-in Redis store, malformed stored state is a Lua error reply `malformed admission
  state: …`, returned before any write. The reference test executor (`RespRedisCommandExecutor`)
  raises it as `RateLimiterException`; a Host executor whose client throws on an error reply
  (phpredis: `RedisException`) propagates that exception unchanged, as
  `RedisCommandExecutorInterface` requires. It is never a `BackendFailureException` and never a
  fallback. This includes a counter member score, failure-set score, device-member or pending score
  that is not a canonical non-negative integer (DEC-017, #185): nothing is pruned, repaired or deleted.
  An unclassified throwable keeps escaping; it never enters the circuit.
* In degraded mode and on a `FAIL_OPEN` path **no admission, no lane resolution and no epoch or
  fence read happens**: the admission bounds are absent there. `LocalFallbackLimiter` is unchanged:
  no new dimension, no new bound, no new tracked subject.
* A `pre+out` attempt uses two fallback units, a `pre` attempt one; a permit claim counts as an
  outcome call.
* On the healthy evaluation path of an opted policy (not on degraded, `FAIL_OPEN`, active re-entry
  guard, or early validation-failure returns), the fleet fence is read on every request while it is
  open and while it is closed (current key, else previous) — **except** an explicit permit-bearing
  outcome, which routes directly to permit verification and atomic settlement without reading the
  fence (`DEC-049`); an outage of a fence read takes the same typed path.

---

## 5. Circuit Breaker Rules (Mandatory)

To prevent exploitation of failure behavior:

* Repeated backend failures MUST trip a circuit breaker
* Circuit breaker MUST:

  * Halt normal evaluation traffic against the shared backend while degraded (preflight still reads circuit state and, when eligible and leased, runs the read-only health probe)
  * Enter DEGRADED_MODE
  * Enforce a minimum degraded duration
* Circuit breaker MUST NOT:

  * Flap rapidly
  * Reset without sustained backend health

### 5.1 LOCKED Circuit Breaker Constants (v1.2.0)

Per policy (persistent state and persistent probe leases follow the shared
`CircuitBreakerStoreInterface` supplied by the Host; emergency fallback state
and process-local probe leases are scoped per `CircuitBreaker` instance in
process memory and are never reconciled or written back):

* **Trip Threshold:** 3 backend failures within 10 seconds
* **Minimum Degraded Duration:** 5 minutes
* **Minimum Healthy Interval (before reset):** 2 minutes of sustained success
* **Re-Entry Guard:** DEGRADED_MODE MUST NOT be re-entered more than **2 times** within **30 minutes** for the same policy.

The initial `CLOSED → OPEN` trip is not a re-entry. Only a genuine
`HALF_OPEN → OPEN` transition consumes a re-entry allowance.

### 5.2 State Machine and Recovery Probes

The circuit uses only the following states:

```text
CLOSED
↓ trip
OPEN --first healthy probe--> HALF_OPEN
HALF_OPEN --second healthy probe after >=120s--> CLOSED
HALF_OPEN --failed probe--> OPEN
```

Normal shared-backend evaluation proceeds when preflight observes an unguarded
`CLOSED` state or when recovery preflight finds no active guard and
`attemptRecoveryProbe()` returns `true` (breaker permission to proceed — either
because `loadState()` observes an unguarded `CLOSED` state on the fast path, or
because a leased healthy `HALF_OPEN` probe closes the circuit; not a guarantee
that the request itself will complete). After `attemptRecoveryProbe()`,
`RateLimiterEngine` re-checks the re-entry guard before checking the permission
return: an active guard returns `FAIL_CLOSED` (`guardResult()`, `Retry-After`
floored at `1` second, no local fallback allowance consumed), while remaining
non-recovered outcomes route to `degradedResult()` (where `FAIL_CLOSED` consumes
no local fallback allowance and `FAIL_OPEN` / `DEGRADED_MODE` use the existing
bounded local fallback). Circuit-breaker preflight itself still reads circuit
state and, when eligible and lease acquisition succeeds, runs the read-only
health probe.

`CircuitBreaker::attemptRecoveryProbe()` returning `true` grants permission to
proceed with normal evaluation — it is **not** proof that a health probe ran or
that a lease was acquired:

* `loadState()` runs first (and may release quiescent pre-trip local emergency
  state/lease or clear a stale local lease after a successful persistent load).
  An active fail-closed guard (`failClosedUntil > now`) then takes precedence
  over every state (including `CLOSED`) and returns `false` without acquiring a
  lease, invoking the probe callback, or performing a state transition.
* When `CLOSED` with no active guard, `attemptRecoveryProbe()` takes the fast
  path and returns `true` without acquiring a lease or invoking the probe
  callback.
* `OPEN` remains degraded for at least 300 seconds, and `HALF_OPEN` requires at
  least 120 seconds since `lastSuccess`; ineligible calls or refused lease
  acquisitions return `false` without invoking the probe callback (eligibility
  alone does not guarantee lease acquisition, and leases are not unified across
  independent stores or emergency instances).
* At eligibility, a request requires `CircuitBreakerProbeStoreInterface` to
  attempt acquiring the 120-second probe lease — atomically through
  `acquireProbeLease()` on the healthy persistent path, or via an
  instance-local in-memory lease during emergency/memory-only recovery or a
  typed `BackendFailureException` on lease acquisition — and, only if acquired,
  invokes the read-only `RateLimitStoreInterface::isHealthy()` boundary. A
  missing `CircuitBreakerProbeStoreInterface` at probe eligibility is an
  explicit `RateLimiterException`; probing without a lease is forbidden.
* If computing a required local probe-lease expiry (`now + 120`) exceeds native
  PHP integer range, `CircuitBreaker` refuses explicitly with a non-backend
  `RateLimiterException` **before** recording an invalid local lease or invoking
  the probe callback (matching the persistent Redis store's native-range lease
  check).

`CircuitBreaker::getState()` observes retained instance-local emergency state
first and otherwise reads persistent state, returning a fresh `CLOSED` default
when persistent state is absent or when a typed `BackendFailureException` occurs
on persistent load with no retained emergency state. Accordingly, `getState()`
returning `CLOSED` alone is neither proof of backend health nor a cluster-wide
snapshot across workers.

The first healthy probe changes `OPEN` to `HALF_OPEN`, records `lastSuccess` as
the healthy-interval anchor, keeps the current request degraded, and returns
`false`. No normal pipeline runs and no `CB_RECOVERED` signal is invoked at that
point. After a further 120 seconds, a second leased healthy probe changes
`HALF_OPEN` to `CLOSED`, clears the active trip/open epoch (and clears local
emergency state/lease if emergency state is still present after `saveState()`),
signals `CB_RECOVERED`, and returns `true` so that same request may continue
through normal evaluation. An explicit `false` result or typed
`BackendFailureException` is a failed probe. Inside `CircuitBreaker::attemptRecoveryProbe()` and `releaseSignals()`, an
unknown/untyped exception, programming error, `TypeError`, or a throwing
`FailureSignalEmitterInterface::emit()` is not caught and propagates out of
those methods without being converted into failed-probe, circuit, or degraded
semantics. (Separately, `CircuitBreaker::reportFailure()` wraps its fenced
`reportFailureFenced()` call — including its post-`saveIfVersion()` `emit()` —
in `catch (BackendFailureException)`, while other throwables escape.) In
`RateLimiterEngine`, emitter throwables do not have one uniform catch or
propagation rule across all routes: on the atomic-recovery path
(`$atomicRecovery`), `releaseSignals()` runs in `finally` inside the `try` block
guarded by `catch (RateLimitConcurrencyException)` and
`catch (BackendFailureException)` (other throwables propagate); on sequential
`recoverAllOrNothing()`, direct non-atomic recovery, and `reportFailure()`
inside the `BackendFailureException` catch block, `evaluate()` adds no extra
catch around emitter throwables.

For the official Redis store, a healthy `PING` is exactly `'PONG'` or exactly
`true` (ext-redis `rawCommand()` representation, DEC-018); any other result is
an unhealthy probe, with no new signal or logging. The same adapter reads circuit
state through an atomic tagged read: a missing key is absent state, while a Redis
error such as `WRONGTYPE` is an explicit `RateLimiterException`, never absent
state, never `BackendFailureException`, and never fallback.

Probe failure while already `OPEN` keeps the circuit `OPEN`, clears the healthy
anchor, restarts `openSince`, and does not append a re-entry or signal another
`CB_OPENED`. Probe failure while `HALF_OPEN` is a genuine transition back to
`OPEN`, appends one entry, signals `CB_OPENED` for that transition, and starts a
fresh 300-second degraded interval.

### 5.3 Re-Entry Guard Action

If the re-entry guard is violated (more than 2 qualifying re-entries within 30
minutes while `failClosedUntil <= now`):

* The policy MUST enter `FAIL_CLOSED` until `failClosedUntil` (`now + 600`
  seconds from activation). If computing `now + 600` (using the transition
  timestamp after an unhealthy `HALF_OPEN` probe, or the failure timestamp on a
  trip) is not representable as a native PHP integer, `CircuitBreaker` refuses
  explicitly with a non-backend `RateLimiterException` **before** constructing
  or saving invalid transition state or emitting/holding transition signals
  (on a `HALF_OPEN` probe path, the earlier probe lease acquisition and probe
  callback have already occurred: on a direct/local path that lease is not
  rolled back, while on a held `transactRequest()` path that attempt's deferred
  overlay writes remain unsaved without implying a held lease became persistent
  or rolling back earlier direct effects).
* And MUST signal `FailureSignalDTO::TYPE_CB_RE_ENTRY_VIOLATION`
  (`CB_RE_ENTRY_VIOLATION`) to `FailureSignalEmitterInterface` for that guard
  activation (distinct from the `CRITICAL_RE_ENTRY_VIOLATION` reason recorded
  in guard-denial `RateLimitResultDTO` metadata).

The active guard is authoritative regardless of whether the circuit state is
`CLOSED`, `OPEN`, or `HALF_OPEN`. It prevents both health probes and normal
backend evaluation, and does not consume local fallback allowance. Guard
denials return `max(1, failClosedUntil - now)` as `Retry-After` (floored at 1
second in `guardResult()`); repeated requests do not reset the duration or
re-invoke the activation signal.

Transition signal boundaries (`DEC-015`, `DEC-031`, `DEC-040`, `DEC-050`):
signal types represent transition events per their path (`CB_OPENED` for
`CLOSED → OPEN` or `HALF_OPEN → OPEN`, `CB_RE_ENTRY_VIOLATION` for guard
activation, and `CB_RECOVERED` for `HALF_OPEN → CLOSED`) and do not by
themselves prove that a transition was persisted; delivery timing is governed
by the path taken:

* **Fenced `reportFailure()` (`DEC-031`):** signals are emitted only after
  `saveIfVersion()` returns `true`; exhausted CAS misses drop the failure
  without emitting. Note that `reportFailure()` catches `BackendFailureException`
  around `reportFailureFenced()` — including post-`saveIfVersion()` `emit()` —
  falling through to the non-fenced path that re-reads via `loadState()` and
  acts on the observed state, while other throwables escape.
* **Held-signal recovery paths (`holdSignals()` / `releaseSignals()`):** used
  both on request-atomic persistent recovery steps (`transactRequest()`,
  DEC-050) and on `RateLimiterEngine::recoverAllOrNothing()`'s in-memory
  fallback rerun. `releaseSignals($saved)` emits the held batch when `$saved`
  is `true` (after a confirmed successful return from `transactRequest()` or
  completion of the local rerun) and drops the held batch when `$saved` is
  `false`. Under `DEC-050` (`RequestAtomicStoreInterface`), pre-write rejection,
  callback abort, or conflict exhaustion leaves held writes unsaved (distinct
  from a normal returned denial, which may still commit), whereas a lost commit
  reply leaves an unknown outcome and no rollback is promised for Redis runtime
  errors after writes begin — so a dropped held batch does not prove no
  persistent save occurred. `releaseSignals()` clears the held buffer before
  iterating, so a throwing emitter stops remaining signals in that batch.
* **Direct non-held and emergency paths:** signals are emitted directly via
  `signal()`. In `enterOpen()`, non-held `CB_OPENED` / `CB_RE_ENTRY_VIOLATION`
  signals are emitted before `saveState()`, so signal invocation alone does not
  prove the transition was persisted; on `HALF_OPEN → CLOSED`, `saveState()`
  runs before `signal(CB_RECOVERED)`. Throwables from
  `FailureSignalEmitterInterface::emit()` are not caught by
  `attemptRecoveryProbe()` or `releaseSignals()`; in `RateLimiterEngine`,
  atomic-recovery `releaseSignals()` sits inside outer
  `RateLimitConcurrencyException` / `BackendFailureException` handlers while
  sequential `recoverAllOrNothing()`, direct non-atomic recovery, and
  `reportFailure()` inside the `BackendFailureException` catch block add no
  extra catch around emitter throwables.

None of these paths promises global cluster-wide exactly-once delivery across
worker crashes, emitter throws, or concurrent emergency instances.

This prevents deliberate “flap to harvest” cycles.

---

## 6. Failure Handling Rules (Non-Negotiable)

* Infrastructure drivers MUST throw on failure
* Failures MUST NOT be swallowed
* The Engine MUST explicitly select a failure mode
* Failure mode selection MUST be deterministic
* Silent fallback behavior is forbidden
* Failure handling MUST be testable

The public `FailureStateDTO::failureCount` is a read-time summary of failure
timestamps still inside the inclusive trip window. Reading it does not persist
state merely to prune expired timestamps.

---

## 7. Observability Requirements

On failure:

* Failure state MUST be visible to host application
* Failure mode MUST be explicit
* DEGRADED_MODE entry and exit MUST be observable
* Circuit breaker trip/reset MUST be observable
* No sensitive internals may be leaked externally

---

## 8. Security Guarantees

This model guarantees:

* Authentication is never silently unprotected
* Infrastructure failure cannot be used as a renewable kill-switch
* RateLimiter cannot be used as a permanent lockout lever
* Abuse during outages is bounded (even under FAIL_OPEN)
* Behavior remains deterministic and auditable

---

## 9. Explicit Non-Guarantees

The RateLimiter does NOT guarantee:

* Protection during total system collapse
* Protection against network-layer DoS
* Correct behavior if host contracts are violated
* Infinite availability under adversarial infrastructure attacks

---

## 10. Versioning Rules

* Any change requires:

  * Version bump
  * Explicit documentation
  * Security review

---

**This document is authoritative.
Failure semantics MUST NOT be altered without explicit versioning and security approval.**

## 10.1 Generation-Bound Lifecycle Failures

Generation conflicts on the K4 score mutation retry at most three times; exhaustion
(before any K4 or K5 write of the request) returns the Login/OTP transient HARD failure
with `RateLimitConcurrencyException` provenance, as before (DEC-029 leaves this site
unchanged). Generation conflicts during L2+ publication make at most four publication
calls and three snapshot reads; in the sequential/committed path, because the
request's K4 mutation and K5 increment are already committed (DEC-029),
concurrency exhaustion does not raise `RateLimitConcurrencyException`: a
re-read yielding a generated snapshot with K4 level below 2 drops the K4
contribution and recomputes the decision without it (no block, no concurrency
exception), whereas a re-read yielding no usable generation (`null` or a legacy
generation-less snapshot — ordinary absence/unusability, not swallowing a read
error) or conflict exhaustion with K4 still at L2+ returns the decision of the
state it wrote with the cause `k4_publication_deferred` (reason
`k4_publication_deferred`, scope `k4`) and leaves the block to the first later
publisher that succeeds. No committed write is rolled back and none is
recorded twice. Inside `transactRequest()` (DEC-050), K4/K5 writes are held in
the request overlay rather than committed before publication: an uncaught error
terminating the callback triggers bounded re-evaluation only if verification
proves a conflict in trusted held state and otherwise throws per DEC-050's
callback/verification precedence (without committing held writes); a caught
incomplete-overlay error or observed `BackendFailureException` records its
attempt marker and blocks a normal-return save; and a caught pre-dispatch or
post-complete-delta semantic PHP error (leaving no incomplete-overlay or
backend-failure marker) does not by itself prevent a normal callback return
from reaching commit. In either path, structurally malformed persisted state or
a malformed publication reply fails explicitly without claiming rollback on a
lost save reply or knowing storage state after a malformed reply. A false one-shot claim is an
expected non-error result: it does not consume evidence, create a backend
failure, or trip the circuit. Missing lifecycle capability, malformed state,
and atomic Redis failures are explicit integration failures and must not fall
back to non-atomic publication. Under DEC-050 (superseding DEC-037), an
uncaught non-conflict error or recorded incomplete-overlay / backend failure in
the Redis request evaluation prevents held writes from being committed, whereas
a verified conflict in trusted held state can trigger bounded re-evaluation and
a caught pre-dispatch or post-complete-delta semantic error without an attempt
marker does not by itself block commit. An independent admission outcome claim already saved under DEC-036 is retained. Stores that do not support request atomicity retain their sequential behavior (F-185-40). Stale, mismatched, expired, or block-suppressed
evidence is treated as absent.
