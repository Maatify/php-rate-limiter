# Rate Limiter — Policy Presets (Official)

**Package:** maatify/php-rate-limiter
**Namespace:** `Maatify\RateLimiter`
**Status:** LOCKED — Policy Contract
**Change Class:** Hardening Alignment

This document defines the **official policy presets** provided by the Rate Limiter package.

Policies are **pre-configured, production-ready rule sets** built strictly on top of:

* `DECISION_MATRIX.md`
* `KEY_STRATEGY.md`
* `FAILURE_SEMANTICS.md`
* `DEVICE_FINGERPRINT.md`

Consumers SHOULD use these presets instead of defining custom rules.

These presets, and `BlockPolicyInterface` custom policies in general, are the
score-based security-policy model. The separate generic/simple fixed-window
throttling capability (`Maatify\RateLimiter\Config\SimpleThrottlePolicyInterface`,
DEC-013) is not a score-policy preset and is documented in
`docs/SIMPLE_THROTTLING.md`.

## 0. Policy identity and reusable capabilities

Policy names identify registry entries, state namespaces, observability, and
same-name replacement. They do not grant reusable security behavior.

Custom policies may implement the additive typed
`PolicyCapabilityProviderInterface` and return package-owned
`PolicyCapabilityEnum` values: the four general reusable capabilities
`CREDENTIAL_SPRAY`, `DISTRIBUTED_ACCOUNT`, `TRUSTED_AUTHENTICATION`, and
`API_OVERUSE`, plus the opt-in authentication-related `ADMISSION_RESERVATION`
capability (DEC-024; requires `AdmissionReservationPolicyInterface` with
`PRE_AND_OUT` mode and a non-empty budget group, cannot be combined with
`API_OVERUSE`, and requires admission-capable storage at build time; see §7.2).
A policy without that provider receives only its base score-policy behavior.

The three default official presets retain the names `login_protection`,
`otp_protection`, and `api_heavy_protection` while declaring their non-admission
capabilities explicitly; none of the three default presets declares
`ADMISSION_RESERVATION` (opt-in admission is declared by
`LoginProtectionAdmissionPolicy` and opted custom policies). The
generation-bound K4 `PostPunishmentReentryPolicyInterface` remains a separate
DEC-007 lifecycle opt-in and is validated independently of policy name.

Degraded/failure behavior is a separate typed contract under DEC-011. Policies
that use bounded local fallback implement
`FailureFallbackConfigurationProviderInterface` and return a generic
`FailureFallbackConfigurationDTO` of typed `FailureFallbackRuleDTO` rules
(`ACCOUNT`, `IP_PREFIX`, or `IP_PREFIX_NORMALIZED_USER_AGENT`, each with a
positive limit and window). The official Login, OTP, and API policies resolve
the package-owned `AUTHENTICATION_PRIMARY`, `AUTHENTICATION_STEP_UP`, and
`API_OVERUSE` presets internally and require no Host wiring. A direct custom
reusable policy composes its own bounded configuration through the same
public contract, with numeric values independent of every official preset;
the package validates both identically and applies them through the same
`LocalFallbackLimiter` runtime. Fallback configuration selection never uses
`BudgetConfig` thresholds, route names, or policy names as an inference
input.

---

## 1. Global Policy Principles (Non-Negotiable)

All policies MUST comply with the following rules:

* Decisions are multi-signal (IP, Device, Account)
* Account-level protection is mandatory for authentication flows
* Progressive blocking is mandatory
* Decay is enabled but MUST NOT allow deterministic equilibrium
* Device Fingerprint is evaluated when available
* Correlation rules are enforced with bounded thresholds + near-threshold watch
* Failure semantics are explicitly defined
* **No policy may introduce account-wide hard blocks based solely on attempt counts**
* Budgets MAY increase friction but MUST NOT enable renewable or scheduled denial-of-owner
* Budgets are **decision candidates**, never fail-fast gates: they MUST NOT mask a stronger
  score/correlation `HARD_BLOCK` (`DECISION_MATRIX.md` §2.4.0)
* Budget behavior is expressed through the policy-owned `BudgetConfigDTO`; the Engine MUST
  NOT branch on policy identity (e.g. `if ($policy->getName() === ...)`) to implement budget
  owner-safety

---

## 2. Login Protection Policy

### Policy Identifier

```
login_protection
```

### Intended Use

* Password-based login endpoints
* Username/email + password authentication
* Admin and customer login flows

---

### Signals Used

* K1 — IP Prefix
* K2 — IP + UA
* K3 — IP + DeviceFP
* K4 — AccountID
* K5 — AccountID + DeviceFP

Account-level keys (K4) are authoritative.

---

### Scoring Rules (per `DECISION_MATRIX.md`)

| Scenario                                    | Key | Score |
| ------------------------------------------- | --- | ----- |
| Failed login (same known device)            | K5  | +2    |
| Failed login (new device)                   | K4  | +3    |
| Missing device fingerprint                  | K2  | +4    |
| Repeated missing fingerprint (same account) | K4  | +6    |
| Credential spray (correlation)              | K1  | +5    |

**Notes:**

* Missing fingerprint is treated as an **evasion signal**, not a bypass.
* New device creation is capped per account (see `DEVICE_FINGERPRINT.md`).
* Repeated missing fingerprint requires two consecutive failures within 30 minutes.

---

### Thresholds (Account Score)

| Account Score | Decision         |
| ------------- | ---------------- |
| < 5           | ALLOW            |
| 5 – 7         | SOFT_BLOCK (L1)  |
| 8 – 11        | HARD_BLOCK (L2)  |
| ≥ 12          | HARD_BLOCK (L3+) |

### Known-Device Bound (DEC-026, carrying DEC-021)

| Known-device K5 score | Decision (that account + device only) |
| --------------------- | ------------------------------------- |
| < 8                   | ALLOW                                 |
| 8 – 11                | SOFT_BLOCK (L1)                       |
| 12 – 15               | HARD_BLOCK (L2)                       |
| ≥ 16                  | HARD_BLOCK (L3+)                      |

* A K5 level is persisted on K5 only; it never blocks the account (K4). Repeated K5
  `SOFT_BLOCK`s escalate through the device Anti-Equilibrium watcher to a K5 `HARD_BLOCK`
  L2 on that device only (`DECISION_MATRIX.md` §2.5.3).
* Known-device account allowance: **8** known-device failures per account and fixed 24h
  epoch, independent of the fingerprint. Each further known-device failure also adds +3 to
  K4 like a new device; this is a per-failure scoring rule, not an absolute cap on verifier
  reaches (`DECISION_MATRIX.md` §2.2.2).

---

### Login Failure Budget (Fixed 24h Epoch)

| Condition                                  | Decision                             |
| ------------------------------------------ | ------------------------------------ |
| ≥ 20 failed login attempts within 24 hours | SOFT_BLOCK (Account), minimum **L3** |

**Budget Rules (mandatory):**

* Budget applies at **K4 (AccountID)**.
* Budget uses a **fixed 24h epoch** (no extension; never restarted by cooldown).
* Budget is a **decision candidate**, never a fail-fast gate (`DECISION_MATRIX.md` §2.4.0).
* Budget MUST NOT directly produce `HARD_BLOCK(Account)`; its `SOFT_BLOCK` is never
  persisted via `RateLimitStoreInterface::block()` and is never a level-1 `BlockState`.
* On pre-flight **`checkOnly(login_protection)`**, the budget candidate is eligible only
  when the normal result would be `ALLOW`. A normal `SOFT_BLOCK` or `HARD_BLOCK` makes
  the candidate ineligible, and the budget cooldown MUST NOT be acquired.
* On **`recordFailure(login_protection)`**, after all normal updates, the budget
  candidate may participate when the normal result is `ALLOW` or `SOFT_BLOCK`. With a
  normal `SOFT_BLOCK`, it joins the `SOFT_BLOCK` class aggregation. If a normal or
  recovery `HARD_BLOCK` exists, the budget candidate is ineligible and its cooldown
  MUST NOT be acquired. The budget never applies on `recordSuccess(login_protection)`
  (`DECISION_MATRIX.md` §2.4.3).
* Decision class wins before level or duration. A budget `SOFT_BLOCK` cannot upgrade or
  contribute properties to a winning `HARD_BLOCK`; multiple `SOFT_BLOCK` candidates
  resolve by highest level and longest duration within the `SOFT_BLOCK` class only.
* Requests from **trusted session devices** downgrade the applied level by **one step**,
  never below the trusted floor **L2**.
* **Known-device** failures beyond the known-device account allowance add the
  K4 failure delta and are **immediately** budget-eligible (without waiting to
  exhaust any per-device micro-cap), and missing-fingerprint failures are also
  independently budget-eligible. For the per-device micro-cap branch itself (as
  isolated on the documented custom fixture under DEC-026), the first 8
  known-device failures (`microCount ≤ 8`) within the 24h epoch stay exempt, and
  subsequent failures strictly beyond 8 (`microCount > 8`, starting from the 9th
  failure on that device in the epoch) become budget-eligible via the micro-cap
  (without claiming an official login flow reaches 9 verifier failures
  unaffected by other protections). **New/unverified-device** failures are
  budget-eligible immediately (`DECISION_MATRIX.md` §2.4.1).
* Cooldown: **60 minutes**; budget `retryAfter` = remaining budget cooldown, not the epoch
  remainder. The cooldown is acquired only when a budget `SOFT_BLOCK` can actually be
  issued; an existing `BudgetActive` state alone does not consume it
  (`DECISION_MATRIX.md` §2.4.4).

### Login BudgetConfig (Locked Preset)

| Field                          | Value    |
| ------------------------------ | -------- |
| `threshold`                    | 20       |
| `block_level`                  | L3       |
| `cooldown_seconds`             | 3600     |
| `trusted_session_floor_level`  | L2       |
| `precheck_enforcement`         | true     |
| `known_device_micro_cap`       | 8        |
| `recovery_collision_guard_enabled` | false |

---

### Anti-Equilibrium Gate

Soft events are kept per source scope (`DECISION_MATRIX.md` §2.5.3, DEC-026). On an
eligible `recordFailure` (present account and non-null policy `BudgetConfig`), read only
**prior** actually-issued `SOFT_BLOCK` events **before budget cooldown acquisition**:

* **≥ 3 account-scoped events** for the same account within 6 hours: the current failure
  MUST add `HARD_BLOCK(Account)` (K4) at minimum **L2** as an Anti-Equilibrium candidate.
* **≥ 3 device-scoped events** (K5-only, known device, when the device watcher is eligible
  per `DECISION_MATRIX.md` §2.5.3) for the same account and device within 6 hours: the
  current failure MUST add `HARD_BLOCK` on that account + device (K5) at minimum **L2**.
  Device-scoped events never count toward the account watcher.
* In either case the budget `SOFT_BLOCK` is ineligible and its cooldown MUST NOT be
  acquired.

After final aggregation, when the request is a non-success command with a present account
and non-null `BudgetConfig` whose normal pipeline final decision is `SOFT_BLOCK`, record
exactly one Anti-Equilibrium event, on exactly one watcher: the account watcher whenever
the `SOFT_BLOCK` has any account source (mixed K4 + K5 included), the device watcher only
for a K5-only `SOFT_BLOCK` with an eligible device, and the account watcher otherwise. The
event affects future requests only. The third soft event remains a `SOFT_BLOCK`, and
recording it MUST NOT turn that same request into `HARD_BLOCK`. `ALLOW` and `HARD_BLOCK`
final decisions, budgetless policies, and early/degraded/admission/fallback returns that do
not reach the pipeline's watcher-recording step do not invoke `recordSoftBlock()` (distinct
from inferring no earlier store write or known commit outcome after a runtime failure under
DEC-015/DEC-050).

How to read the gate (the detailed owner is [`DECISION_MATRIX.md` §2.5](DECISION_MATRIX.md#25-anti-equilibrium-gate-deterministic);
this section restates nothing it does not state):

* **Fixed values vs. applicability.** The gate's parameters are fixed: three prior events within
  six hours (`AntiEquilibriumGate`: window 21600 s, threshold 3). The policy contract has no
  setting to retune them or disable the gate for eligible policies. Eligibility is separate:
  budgetless base policies (`getBudgetConfig() === null`, permitted by `BlockPolicyInterface`)
  do not read or record either watcher, while authentication-related capabilities retain their
  mandatory budget configuration at registration (`RateLimiterEngine`).
* **Applicability (the source conditions).** The account watcher reads and records only when the
  request carries an account and the policy's budget configuration is not `null`; no
  authentication capability is checked there. It reads on `recordFailure` only (a `checkOnly`
  never reads it) and records on a non-success command whose normal pipeline final decision is
  `SOFT_BLOCK` (early/degraded/admission/fallback returns that do not reach the pipeline's
  watcher-recording step do not invoke `recordSoftBlock()`, which is distinct from inferring no
  earlier store write or known commit outcome after a runtime failure under DEC-015/DEC-050).
  The device watcher has additional conditions: the same account and non-null budget
  configuration, a K5 level in `getScoreThresholds()`, a policy that is not `API_OVERUSE`, a
  non-ephemeral request, and a durable device fingerprint
  ([`DECISION_MATRIX.md` §2.5.3](DECISION_MATRIX.md#25-anti-equilibrium-gate-deterministic)).
* **Recording includes eligible `checkOnly`.** Any non-success command that reaches normal
  pipeline finalization with an account and non-null `BudgetConfig` and produces a final
  `SOFT_BLOCK` records one event, so an eligible pre-check answered with `SOFT_BLOCK` counts.
  An `ALLOW` or `HARD_BLOCK` final decision, a budgetless policy, or an
  early/degraded/admission/fallback return that never reaches the watcher-recording step does
  not invoke `recordSoftBlock()` (without implying a universal no-persistence guarantee after a
  runtime failure).
* **Escalation happens later.** The recorded events affect the next eligible `recordFailure`,
  not the request that recorded the third one.
* **Two watchers.** A `SOFT_BLOCK` with any account-scoped source (K4, budget, flood, Recovery
  Guard, a K5 level mixed with one of them) is recorded on the account watcher and escalates to
  `HARD_BLOCK(Account)` L2. A `SOFT_BLOCK` whose every winning candidate is a K5 level of a known
  device (K5-only), with a durable device identity, is recorded on the device watcher and
  escalates to a `HARD_BLOCK` L2 on that account + device only (DEC-026).

Changing a threshold does not change any of this: see [Changing thresholds](#changing-thresholds-and-what-they-do-not-control).

**Worked example** (the `login_protection` preset: K4 thresholds 5 / 8 / 12, a new-device
failure adds 3; one account, one new device) as in the system test
`RateLimiterBudgetOwnerSafetyTest::testAntiEquilibriumThirdSoftStaysSoftAndNextFailureBecomesHard`.
The K4 scores in the table are **test fixture state**: the test writes 5 into the store before the
first command and writes 0 before the fourth; decay is not modelled and the example does not claim that
a score decays that fast. It counts commands and events, not user attempts: four of the five commands
are pre-checks and only one failure is reported.

| # | Command | K4 score before | Final decision | Soft event recorded |
| - | ------- | --------------- | -------------- | ------------------- |
| 1 | `checkOnly` | 5 | `SOFT_BLOCK` L1 | 1st |
| 2 | `checkOnly` | 5 | `SOFT_BLOCK` L1 | 2nd |
| 3 | `checkOnly` | 5 | `SOFT_BLOCK` L1 (the third event is recorded; this request stays soft) | 3rd |
| 4 | `checkOnly`, after the test sets the K4 score to 0 (fixture state, not decay) | 0 | `ALLOW` | none |
| 5 | `recordFailure` from a new device (K4 would become 3, below the L1 threshold 5) | 0 | `HARD_BLOCK` L2 from the Anti-Equilibrium candidate (the test asserts that no budget cooldown is stored) | none |

Command 5 reads the three prior events (all within six hours) before budget acquisition, so a
failure whose score alone is `ALLOW` is already a `HARD_BLOCK`. The block is below the K4 `HARD_BLOCK`
threshold of 8, which is why a K4 threshold is not a cap on the attempts before `HARD_BLOCK`.

---

### Progressive Blocking

Uses the global penalty ladder defined in `DECISION_MATRIX.md`.

**Account-level blocks persist regardless of device rotation.**

---

### Decay Rules

Uses `DECISION_MATRIX.md` decay rules + deterministic modifiers.

For a score-derived result, `retryAfter` is calculated by the package-owned
`DecayCalculator` until the score exits the current decision class: below L1
for `SOFT_BLOCK`, or below L2 for every `HARD_BLOCK` level. An active persisted
block returns its remaining TTL, and persistence continues to use the
`PenaltyLadder` duration. After two real persisted L2+ cycles for the same
policy/key-type/logical identity, score decay pauses for a fixed 600 seconds;
completed pause intervals remain part of lazy decay accounting for 24 hours.

---

### Failure Semantics

```
FAIL_CLOSED
```

(Handled strictly per `FAILURE_SEMANTICS.md`.)

---

## 3. OTP / Step-Up Protection Policy

### Policy Identifier

```
otp_protection
```

### Intended Use

* OTP verification endpoints
* Step-Up authentication
* Sensitive confirmation actions

---

### Signals Used

* K4 — AccountID
* K5 — AccountID + DeviceFP
* K2 — IP + UA

IP-only signals are advisory only.

---

### Scoring Rules

| Scenario                                 | Key | Score |
| ---------------------------------------- | --- | ----- |
| OTP failure from same device             | K5  | +4    |
| OTP failure from new device              | K4  | +5    |
| OTP failure without fingerprint          | K2  | +6    |
| Repeated OTP failure without fingerprint | K4  | +8    |

---

### Thresholds

| Score | Decision         |
| ----- | ---------------- |
| < 4   | ALLOW            |
| 4 – 6 | SOFT_BLOCK (L1)  |
| 7 – 9 | HARD_BLOCK (L2)  |
| ≥ 10  | HARD_BLOCK (L3+) |

### Known-Device Bound (DEC-026, carrying DEC-021)

* Known-device K5 thresholds `8 / 12 / 16` (L1 at the 2nd known-device OTP failure, L2 at
  the 3rd, L3 at the 4th), persisted on K5 only.
* Known-device account allowance: **2** per account and fixed 24h epoch; further
  known-device OTP failures are also scored on K4 (+5) (`DECISION_MATRIX.md` §3.1.2).

---

### OTP Failure Budget (Fixed 24h Epoch)

| Condition                         | Decision                             |
| --------------------------------- | ------------------------------------ |
| ≥ 10 OTP failures within 24 hours | SOFT_BLOCK (Account), minimum **L4** |

**Rules:**

* Budget is account-scoped and uses a fixed epoch (no extension; never restarted by cooldown).
* **Every OTP failure is budget-eligible** at K4; there is **no Login-style K5 micro-cap**.
* Budget candidate applies on **`recordFailure(otp_protection)`** only — **never** on
  `checkOnly(otp_protection)` or `recordSuccess(otp_protection)`
  (`DECISION_MATRIX.md` §3.3.2).
* Trusted session devices downgrade one level, never below the trusted floor **L3**.
* Cooldown: **120 minutes**; budget `retryAfter` = remaining budget cooldown, not the epoch
  remainder; it is acquired only for an actually issued budget `SOFT_BLOCK`, not merely
  because `BudgetActive` exists (`DECISION_MATRIX.md` §3.3.3).
* Includes the **Recovery Collision Guard** from `DECISION_MATRIX.md` §3.3.5:
  triggers only when the prior effective OTP budget count in the epoch is
  `threshold - 1` (`9`), the atomic increment returns `count == threshold`
  (`10`), and the failing request comes from a qualifying recovery device
  (`DeviceConfidence = HIGH` or `isKnownForAccount`). It emits a one-shot normal
  `SOFT_BLOCK (L2)` **candidate** using PenaltyLadder L2 duration without
  acquiring the budget cooldown; it is not a guaranteed final `SOFT_BLOCK` when
  a stronger `HARD_BLOCK` candidate is also present.

### OTP BudgetConfig (Locked Preset)

| Field                          | Value    |
| ------------------------------ | -------- |
| `threshold`                    | 10       |
| `block_level`                  | L4       |
| `cooldown_seconds`             | 7200     |
| `trusted_session_floor_level`  | L3       |
| `precheck_enforcement`         | false    |
| `known_device_micro_cap`       | null     |
| `recovery_collision_guard_enabled` | true  |

---

### Decay Rules

OTP follows `DECISION_MATRIX.md` decay rules (no custom OTP-only decay in policies).
(OTP strictness is driven by higher score deltas + budget + thresholds.)

---

### Failure Semantics

```
FAIL_CLOSED
```

---

## 4. API Heavy / Brute-Force Protection Policy

### Policy Identifier

```
api_heavy_protection
```

### Intended Use

* Public APIs
* Resource-intensive endpoints
* Export, search, bulk operations

---

### Signals Used

* K2 — IP + UA
* K3 — IP + DeviceFP
* K1 — IP Prefix

---

### Rate Enforcement

| Condition        | Scope | Decision / maximum level |
| ---------------- | ----- | ------------------------ |
| Minor overuse    | K2    | SOFT_BLOCK / L1          |
| Moderate overuse | K3    | HARD_BLOCK / L2          |
| Severe overuse   | K1    | HARD_BLOCK / L3          |

API Heavy has no K4 or K5 enforcement contract. A LOW-confidence moderate K3
signal remains a `HARD_BLOCK` L2 decision, but its persisted enforcement target
is K2 rather than K3. For the official `ApiHeavyProtectionPolicy` preset (and
subclasses inheriting its `getScoreThresholds()`, with effective `API_OVERUSE`
capability for API-heavy routing and persistence), these per-scope score/WATCH
candidate ceilings (K2 score/WATCH candidate max L1 — distinct from remapped
LOW-confidence K3→K2 L2 persistence — K3 max L2, K1 L3) hold across the full
legal native-integer score domain — including `score === PHP_INT_MAX` — on
read/precheck, update, and WATCH paths; disabled K2 L2/L3 and K3 L3 sentinels
never activate at `PHP_INT_MAX`. Custom policies and subclasses overriding
`getScoreThresholds()` retain their own declared thresholds.

The API Heavy maximum enforced block level is **L3**.

---

### Decay Rules

* IP score: −1 per full 3 minutes since the score's last write (intended behavior; see
  DECISION_MATRIX.md §7)

L2 and higher uses the package modifier of a doubled effective interval. The
multiple-block-cycle pause is additive to this modifier and never changes
block TTL, penalty duration, budget, correlation, fallback, or circuit-breaker
timers.

For a normal API Heavy request that reaches the K2 scoring update (for example
`recordSuccess`), a score-derived refusal does not suppress that eligible
score-recording update, and scoring continues without a fixed small policy
ceiling (#98, #183; USAGE_GUIDE.md Retry-After Semantics). `checkOnly` is
different: it evaluates the existing scores and can persist restrictions, but it
does not record K2 scoring, so a refused `checkOnly` does not itself increment
K2. The measured sequence used `recordSuccess` (K2 threshold 3): 180 seconds at
the first refusal, +180 per refused request in that sequence, and 1,980 seconds
at the eleventh; refused `checkOnly` was not measured. That is a measurement,
not a per-request growth guarantee: elapsed decay, request cost and
timing, saturation, and decision-class changes all affect the wait, and the
same scoring path for other score keys and policies was not measured in #181.
Within the valid native integer domain the wait is computed exactly; it
saturates at `PHP_INT_MAX` only when the exact wait exceeds it, and that
saturation of the returned wait does not itself cap or change the stored score.
That exactness is of the whole-second duration from the clamped effective elapsed
`max(0, (now - updatedAt) - elapsedPause)` (DEC-003 item 5); it is not an
unconditional real-time deadline, because clock skew or a backward step can move
the actual crossing time (FAILURE_SEMANTICS.md §2.5).

---

### Failure Semantics

```
FAIL_OPEN
```

**Constraints:**

* FAIL_OPEN MUST NOT allow unlimited throughput.
* Implementations MUST apply coarse local throttles during outage (see `FAILURE_SEMANTICS.md`).

---

## 5. Correlation Rules (Applied to All Policies)

Correlation rules are mandatory and enforced per `DECISION_MATRIX.md`, including:

* Near-threshold WATCH flags (anti N-1 gaming)
* Confidence constraints for DeviceFP dilution blocks

For every policy that does not opt into the admission reservation (§7.2), and for `checkOnly` and
permit-less outcomes of an opted policy while its fleet fence is closed, these rules remain the shipped
behavior under the Owner-approved interim Security-first posture, recorded in
[DEC-049](decisions/DEC-049_RETAINED_CORRELATION_POSTURE_AND_CLOSED_FENCE_PERMIT_SETTLEMENT.md) (superseding DEC-027, while explicit permit-bearing outcomes of a healthy opted policy still settle through permit verification/claim).
That posture is not a fix: although tracking issues #97, #100, and #106 were closed as `completed` on 2026-11-03,
the underlying S0 shared-NAT/UA false-positive harm remains unresolved for those policies. No rule or threshold changes. A policy that opts in
follows `DECISION_MATRIX.md` §12, DEC-022, and DEC-047.

---

## 6. Custom Policies (Restricted)

Custom policies MAY exist, but:

* MUST pass validation
* MUST include:

  * Account-level protection and a valid `BudgetConfig` when declaring authentication-related
    capabilities (enforced at registration by `RateLimiterEngine`; budgetless base policies
    returning `getBudgetConfig() === null` are supported by `BlockPolicyInterface`)
  * Device awareness
  * Decay, plus budgets and the Anti-Equilibrium gate whenever `getBudgetConfig()` is non-null
    (and required for authentication-related policies)
  * Explicit failure semantics
* MUST NOT weaken defaults
* MUST NOT introduce renewable denial-of-owner vectors

Invalid policies MUST be rejected at runtime.

### Changing thresholds and what they do not control

`BlockPolicyInterface::getScoreThresholds()` (`PolicyThresholdsDTO`, which maps the K1 to K5 scopes and a
default; for an authentication policy such as Login the K4 account and K5 known-device levels are the ones
this section is about) sets the **score-derived** candidates. It is one source of decisions among several, and the final
decision is the aggregation of all eligible candidates (`DECISION_MATRIX.md` §8): the budget, the
correlation rules, Recovery Guard and the Anti-Equilibrium gate are separate mechanisms with their
own state and are not read from the thresholds. Therefore:

* **Changing a K4 or K5 threshold does not disable any other protection.** Raising it leaves the
  budget, the correlation rules, the penalty ladder and the Anti-Equilibrium gate in force, and
  lowering it does not replace them.
* **It does not give an exact number of attempts before `HARD_BLOCK`.** Either an eligible score
  level or an eligible Anti-Equilibrium history can produce a `HARD_BLOCK`, and the count depends on
  which commands were pre-checks, which were failures, the account's earlier state and its decay.
  No single formula (for example "the lower of the K4 threshold and the gate") describes the
  decision.
* **The Anti-Equilibrium gate parameters are fixed (distinct from eligibility).** Three prior
  `SOFT_BLOCK` events within six hours, as stated under [Anti-Equilibrium Gate](#anti-equilibrium-gate);
  for any policy with a non-null `BudgetConfig` (including all authentication-related policies),
  the contract offers no setting that disables or retunes the gate. A request for one is a design
  change for the Owner, not a policy option. A budgetless base policy (`getBudgetConfig() === null`)
  is outside the gate's applicability and neither reads nor records either watcher.

An eligible `SOFT_BLOCK` (non-success command on a policy with a non-null `BudgetConfig` and a
present account, reaching normal pipeline finalization) answered to a `checkOnly` counts toward
the gate exactly as one answered to a `recordFailure` does; see the worked example in the
Anti-Equilibrium section. Budgetless policies and early/degraded/admission/fallback returns that
never reach the pipeline's watcher-recording step do not invoke `recordSoftBlock()` (distinct
from inferring no earlier store write or known commit outcome after a runtime failure under
DEC-015/DEC-050).

---

## 7. Versioning & Stability

* Policy behavior is part of the public contract
* Any change requires:

  * Policy version bump
  * Changelog entry
  * Security review

Policy identifiers MUST remain stable.

---

**This document is authoritative.
Any deviation requires explicit approval and versioning.**

## 7.1 Generation-Bound Re-Entry Opt-In

`login_protection` and `otp_protection` implement the generation-bound K4
post-punishment re-entry marker and require `PunishmentLifecycleStoreInterface`;
the builder fails fast when the capability is absent. `api_heavy_protection`
does not opt in. A custom policy must explicitly implement the marker and pass
the same validated authentication-policy requirements before using this
lifecycle; a custom name alone is not sufficient.

---

## 7.2 Admission-Reservation Opt-In (DEC-022, DEC-023, DEC-024, DEC-026, DEC-033, DEC-034, DEC-035)

**Status: active since 2026-10-20.** `RateLimiterBuilder::build()` constructs the admission runtime,
with the package constants of DEC-035 (`AdmissionBudgetsDTO::packageDefaults()`), when a registered policy declares the capability. No Host
input sets those package constants; the **only** Host-configurable admission bound is the optional proven-lane pending-permit limit (`RateLimiterBuilder::withProvenPendingPermitLimit()`, `DEC-048`). No default preset declares it: `login_protection`, `otp_protection` and
`api_heavy_protection` keep today's behaviour. The figures recorded in DEC-034 (for example the co-located office replay, legitimate refusals 26/61 and capped attacker reach 40 under sliding windows, against 21/61 and 72 under the fixed windows of DEC-025) are measured trade-offs of registered replays that the Owner accepted (#220). They are not production guarantees: the bounds a deployment gets are the package constants (plus the optional Host-configured proven pending-permit limit when set, `DEC-048`), and its own traffic can measure differently.

* **The official opt-in variant: `LoginProtectionAdmissionPolicy` (Login only).** It is
  `LoginProtectionPolicy` with the same name `login_protection`, the same values, thresholds,
  deltas, budget, fallback and DEC-007 lifecycle, plus the capability, the `pre+out` mode and the
  budget group `login`. A Host selects it explicitly (`withPolicy(new LoginProtectionAdmissionPolicy())`);
  within an already-compatible homogeneous fleet on the current E1/`f1`/`a1` key formats (`DEC-045`, `DEC-046`, `DEC-047`),
  it replaces the default Login preset under the same name so prior account and device state is read on
  (this does not migrate incompatible pre-Stable key formats or support mixed-format workers or live rollback).
  There is no OTP variant: OTP was never measured under the admission
  reservation. The measured costs a Host accepts with it are recorded in DEC-022 (Decision 4, at
  activation), DEC-034 and DEC-026.

* **S1.** `PolicyCapabilityEnum::ADMISSION_RESERVATION` is one capability for the whole measured
  assembly (source ceiling, failure cap, account bucket, proven-lane caps, new-device cap, the
  cross-account failure rule, the K5 family split). There are no sub-capabilities: only the whole
  assembly was measured. It is authentication-related, so every authentication prerequisite of §1
  and §6 applies, and it cannot be combined with `API_OVERUSE`.
* **S2.** A policy that declares it also implements `AdmissionReservationPolicyInterface`
  (`getAdmissionHostMode()`, `getAdmissionBudgetGroup()`). The only eligible Host mode is `pre+out`
  (DEC-023): a Host that calls `checkOnly` and then records the outcome. `pre` (check only) and `out`
  (record only) are not representable. The budget group names the verifier class shared by login,
  re-authentication and password change; admission counters are keyed by it, never by the policy
  name.
* **The `pre+out` declaration is a conditional Host duty (DEC-023 A-2).** Every **admitted** `checkOnly`
  that issues a permit (healthy opted policy, open fleet fence, pre-check allowed) is followed by one
  outcome command carrying its permit (`new RateLimitCommand(..., permit: $permit)`) before the permit's
  deadline `D = 30 s` (`G = 600 s` retention is for late/duplicate/conflict classification, not settlement;
  `DEC-035`, `DEC-049`). While the fleet fence is closed, `checkOnly` and permit-less outcomes follow the
  non-opted S0 path (no reservation, no permit), whereas an explicit permit-bearing outcome of a healthy
  opted policy still routes through permit verification and atomic claim (`DEC-049`). The library claims
  each valid permit at most once (preventing duplicate scoring via `CLAIM_WITH_OUTCOME`), while the atomic
  permit claim is independent of subsequent score-pipeline persistence (`DEC-036`, `DEC-050`): on a
  `RequestAtomicStoreInterface` held save, a pre-commit rejection or abort leaves none of that save's held
  score writes saved (while a lost commit reply leaves an unknown outcome and no rollback is promised for
  runtime Redis errors after writes begin; see `FAILURE_SEMANTICS.md` §4.5), whereas on separately composed
  or direct/non-atomic stores an interruption during scoring can leave partial score effects; in either case
  a duplicate does not replay scoring.
  The library cannot recover an outcome that never arrives: an admission without an outcome is a tombstone
  and changes no bound, and a Host that drops outcomes runs those attempts with the bounds of a `pre` Host
  only. The library does not compensate for it (`USAGE_GUIDE.md`).
* **Custom policies and staged validation.** `RateLimiterBuilder::build()` validates store capabilities
  (`AdmissionReservationStoreInterface`, `AtomicAdmissionPermitStoreInterface`, and—when
  `withProvenPendingPermitLimit()` is configured—conditionally `SharedAdmissionConfigStoreInterface` per
  `DEC-048`) and `RateLimiterConfig` admission parameters (`bindingKeySecret`, `admissionTrustDomain`,
  `admissionStateSecret` ≥ 32 bytes, `DEC-047`), while `RateLimiterEngine` policy registration validates
  policy declaration and prerequisites with a typed `RateLimiterException`: the capability without the
  interface (and the interface without the capability), an empty budget group, `API_OVERUSE` combined,
  `FAIL_OPEN`, a missing `BudgetConfig`, missing `ACCOUNT` / `IP_PREFIX` fallback dimensions, and an
  engine with no admission runtime.
* **Owner safety (replaces the unproven-owner caveat of §1 for opted policies).** A request is
  proven only through a verified account-bound credential; every other request, including an
  owner without one, is unproven and is bounded by the source ceiling, the net failure cap and the
  account bucket. A proven owner is never refused by a stranger's source budget. A capacity refusal
  is a non-persisted `SOFT_BLOCK`; it is never a block, never a cycle and never an escalation.
  The package does not issue credentials: the Host does (`USAGE_GUIDE.md`).

