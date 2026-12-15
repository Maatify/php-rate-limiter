# Rate Limiter — Decision Matrix (Official Specification)

**Package:** maatify/php-rate-limiter
**Namespace:** `Maatify\RateLimiter`
**Status:** LOCKED — Behavioral Contract
**Scope:** Login, OTP, API Heavy Endpoints

This document defines the **deterministic decision rules** used by the Rate Limiter.
It is a **behavioral contract**, not explanatory documentation.

Any implementation, policy, or test MUST comply with this matrix exactly.

---

## 0. Definitions

### Signals (Inputs)

* `IP` — Client IP address (**IPv4** or **IPv6 prefix-aware**)
* `UA` — Normalized User-Agent (major version only)
* `DeviceFP` — Device Fingerprint (passive / client / session)
* `DeviceConfidence` — `{LOW, MEDIUM, HIGH}` derived per `DEVICE_FINGERPRINT.md`
* `AccountID` — Account identifier (blind index or internal ID)
* `CorrelationID` — Optional stable opaque Host-provided subject identity for correlation
* `Action` — Logical action (e.g. `auth.login`, `auth.otp`, `api.heavy`)
* `PreviouslyVerifiedForAccount` — host-provided boolean proving a prior verified device ↔ `AccountID` association (default `false`; see `DEVICE_FINGERPRINT.md` §4.3)

### Decisions (Outputs)

* `ALLOW`
* `SOFT_BLOCK` — Temporary throttle with Retry-After
* `HARD_BLOCK` — Active block for a calculated duration

### Evaluation Keys

* `K1 = IP_PREFIX`
* `K2 = IP_PREFIX + UA`
* `K3 = IP_PREFIX + DeviceFP`
* `K4 = AccountID`
* `K5 = AccountID + DeviceFP`

### Correlation Subject

For credential-spray correlation only:

```text
correlationSubject = CorrelationID if present, else AccountID if present, else null
present(v) = v !== null && v !== ''
```

The Host owns the stable opaque `CorrelationID`. `"0"` is a present value and `""` is absence (#185, F-185-04). When neither value is present (each is `null` or `""`), the package does not create a spray observation. The package derives a domain-separated keyed-HMAC member from the subject before calling `CorrelationStoreInterface`; raw account, username, email, or correlation values are never stored as members. `AccountID` remains the enforcement identity for K4/K5.

### Trusted Session Device (Definition)

A request is considered from a **trusted session device** only if:

* A **Level 3 session-bound device identifier** is present (per `DEVICE_FINGERPRINT.md`), **and**
* It is bound to the same `AccountID`, **and**
* It matches the server’s stored association for that account.

No other “trust” signal is allowed *for the trusted-session definition*.

### Known Device for Account (Definition)

A device is **known for an account** (`isKnownForAccount`) if either:

* It is a **trusted session device** for that account (definition above), **or**
* It is a **previously verified device for this account** — the host proves a prior
  verified association between the device and the `AccountID`
  (`PreviouslyVerifiedForAccount = true`, host-provided).

```
isKnownForAccount = isTrustedSession OR isDevicePreviouslyVerifiedForAccount
```

Rules:

* The **host** is the only authority for proving a previous verified association.
* The existence of a `K5` counter in RateLimiter storage is NOT, by itself, proof that the
  device was previously verified.
* `DeviceConfidence = HIGH` alone is NOT a substitute for “previously verified”.
* Full device semantics are owned by `DEVICE_FINGERPRINT.md` §4.3.

---

## 1. Decision Evaluation (Orchestration)

Evaluation order is **strict and non-negotiable**:

1. Resolve device/account signals (trusted session, previously-verified device, confidence).
2. Resolve **active HARD_BLOCK state** on all relevant keys (`K4`/`K5`/`K3`/`K1`/`K2`).
   An active `HARD_BLOCK` fails fast and terminates evaluation.
3. Load effective `V2`/`V1` budget state (count + epoch start). Loading is **non-enforcing**.
4. Evaluate normal scores / thresholds / correlation (`K4`, `K5`, `K3`, `K1`/`K2`).
5. On failure, process **all** score, correlation, and eligible budget updates
   (`recordFailure` MUST continue even while `BudgetActive`).
6. Apply the OTP **Recovery Collision Guard** if the exact transition qualifies.
7. On `recordFailure`, when the request carries an account and the policy defines a
   non-null `BudgetConfig` (budgetless base policies do not read or record either
   watcher), evaluate Anti-Equilibrium escalation using **only** soft-block events
   recorded by prior requests, per source scope (§2.5.3). If at least 3 prior
   actually-issued account-scoped `SOFT_BLOCK` events exist within 6 hours, add an
   Anti-Equilibrium `HARD_BLOCK(Account)` candidate (K4) at minimum L2. If the device
   watcher is also eligible (§2.5.3) and at least 3 prior actually-issued device-scoped
   (K5-only) `SOFT_BLOCK` events exist within 6 hours for the same account and device,
   add an Anti-Equilibrium `HARD_BLOCK` candidate on that account + device (K5) at
   minimum L2. Device-scoped events never count as account evidence. The current
   request MUST NOT count toward either prerequisite.
8. Resolve the normal, Recovery Guard, and Anti-Equilibrium candidate class.
   If any `HARD_BLOCK` candidate exists, the budget `SOFT_BLOCK` is ineligible and
   budget cooldown MUST NOT be acquired.
9. Otherwise, if `BudgetActive` and the command is eligible, atomically acquire the
   budget cooldown. If acquired, add the budget `SOFT_BLOCK` candidate.
10. Aggregate by decision class first:

   ```
   HARD_BLOCK > SOFT_BLOCK > ALLOW
   ```

   Then resolve the highest level and longest duration **only among candidates in the
   winning class**.
11. After final aggregation, if and only if the request is a non-success command with
    a present account and a non-null `BudgetConfig` whose normal pipeline final
    decision is `SOFT_BLOCK`, record exactly one Anti-Equilibrium soft event (on the
    eligible device watcher or the account watcher per §2.5.3) for future requests.
    Budgetless policies, `ALLOW`/`HARD_BLOCK` decisions, and early/degraded/admission/fallback
    returns that do not reach the pipeline's watcher-recording step do not invoke
    `recordSoftBlock()` (which is distinct from inferring no earlier store write or known
    commit outcome after a runtime failure under DEC-015/DEC-050). A current request MUST
    NOT record a soft event and then read that same event to become hard.

**The budget is a decision candidate, not a fail-fast gate.** An active budget MUST NOT
short-circuit stages 4–6. Normative budget behavior is defined in §2.4, §2.5, §3.3.

---

## 2. Login / Password Attempts

### 2.1 Pre-Attempt Hard Block Check

During normal pipeline evaluation (`EvaluationPipeline::checkActiveBlocks()`), active
hard blocks on the applicable real keys are checked before scoring or ephemeral routing:

| Condition                            | Key | Decision   | Applicability |
| ------------------------------------ | --- | ---------- | ------------- |
| Active block on account              | K4  | HARD_BLOCK | Skipped on `API_OVERUSE` |
| Active block on account+device       | K5  | HARD_BLOCK | Skipped on `API_OVERUSE` |
| Active block on device               | K3  | HARD_BLOCK | Skipped on admission lane `P` |
| Active block on IP prefix + norm. UA | K2  | HARD_BLOCK | Skipped on admission lane `P` |
| Active block on IP / IP prefix       | K1  | HARD_BLOCK | Skipped for trusted sessions under `TRUSTED_AUTHENTICATION` and on admission lane `P` |

**Invariant:** Within normal pipeline evaluation, ephemeral routing MUST NOT bypass
applicable active-block checks (`DEVICE_FINGERPRINT.md` §7.3.2). Genuinely early
guard/degraded/verification boundaries in `RateLimiterEngine` (such as circuit-open
fail-closed/fallback, re-entry guard, or early permit-outcome settlement rejection) may
short-circuit before normal pipeline store reads rather than promising shared-store block
reads during an outage. By contrast, on an open-fence admission `checkOnly`, normal
pipeline evaluation (`pipeline->process()`) runs **before** admission reservation
(`admission->reserve()`, §12).

---

### 2.2 Failed Login Scoring

| Scenario                                    | Key | Score Delta | Notes                  |
| ------------------------------------------- | --- | ----------- | ---------------------- |
| Failure from same known device              | K5  | +2          | Lower risk, not safe   |
| Failure from new / unverified device        | K4  | +3          | Suspicious             |
| Missing device fingerprint                  | K2  | +4          | Evasion indicator      |
| Repeated missing fingerprint (same account) | K4  | +6          | Accelerated escalation |
| IP attempts multiple accounts               | K1  | +5          | Credential spray       |

The missing-fingerprint rows (and §2.2.1) are reachable only with a custom resolver that returns
no fingerprint; the default resolver (`DeviceIdentityResolver`) always produces one.

#### 2.2.1 “Repeated missing fingerprint” Rule (Deterministic)

A “Repeated missing fingerprint (same account)” event applies if:

* `DeviceFP` is missing, **and**
* The **previous failed login** for the same `AccountID` and the same policy flow within the last **30 minutes** was also missing `DeviceFP`.

The marker is policy-scoped: Login history MUST NOT satisfy the OTP rule, and OTP history
MUST NOT satisfy the Login rule. API Heavy has no repeated-missing-fingerprint contract and
MUST NOT create or read this marker.

---

#### 2.2.2 Known-Device Verifier Bound (DEC-026, carrying DEC-021)

A known device (`isKnownForAccount`) is scored on K5, and K5 is bounded:

| K5 score | Decision on that account + device |
| -------- | --------------------------------- |
| < 8      | ALLOW                             |
| 8 – 11   | SOFT_BLOCK (L1)                   |
| 12 – 15  | HARD_BLOCK (L2)                   |
| ≥ 16     | HARD_BLOCK (L3+)                  |

* A level derived from K5 is persisted on the **K5 key only**, never on K4, for every
  policy. Levels derived from other keys keep their K4 persistence. The owner's other
  devices on the same account are not blocked by a K5 level.
* **Known-device account allowance** (`KnownDeviceAccountAllowancePolicyInterface`;
  Login = 8): while active, every known-device failure consumes one unit of a
  fingerprint-independent account counter with a fixed 24-hour epoch (`KEY_STRATEGY.md`
  §4.6, purpose `known_device_allowance`). Every known-device failure beyond the allowance
  **also** adds the new-device delta (+3) to K4 and is budget-eligible (§2.4.1). This is a
  per-failure K4 scoring rule, not an absolute cap on verifier reaches: K4 protection
  decays and depends on recorded outcomes, and pre-checks reserve nothing. Ephemeral and
  missing-fingerprint failures keep their existing K4 scoring and do not consume it.
* The opt-in is an authentication capability: all authentication prerequisites apply,
  `API_OVERUSE` cannot be combined with it, and an active allowance requires a positive
  `k5_failure` and positive monotonic K5 thresholds. A `null` allowance disables it.
* K5 L1 decisions are actually-issued `SOFT_BLOCK`s with **device** scope: they count
  toward the device Anti-Equilibrium watcher (§2.5.3), whose escalation is a K5 `HARD_BLOCK`
  L2 on that device only, not toward the account watcher.
* A backend failure while consuming the allowance is a typed backend failure (DEC-015);
  it is never converted into a normal-mode allowance.

### 2.3 Login Thresholds (Per Account Score)

| Account Score | Decision   | Block Level |
| ------------- | ---------- | ----------- |
| < 5           | ALLOW      | —           |
| 5 – 7         | SOFT_BLOCK | L1          |
| 8 – 11        | HARD_BLOCK | L2          |
| ≥ 12          | HARD_BLOCK | L3+         |

---

### 2.4 Login Failure Budget (24h) — Anti-Harassment Contract

A budget exists to stop low-and-slow abuse **without enabling remote permanent lockout**.

| Condition                                  | Decision                                                 |
| ------------------------------------------ | -------------------------------------------------------- |
| ≥ 20 failed login attempts within 24 hours | **SOFT_BLOCK (Account)** with **minimum block level L3** |

#### 2.4.0 Budget Is a Decision Candidate (Not Fail-Fast)

* An active login budget is a **candidate** in the final aggregation (§1, §8) only.
* It MUST NOT hide a stronger decision: K4/K5 score thresholds and correlation
  `HARD_BLOCK` still apply and win over the budget `SOFT_BLOCK`.
* Decision class wins before level or duration. A budget `SOFT_BLOCK` MUST NOT
  contribute its level, duration, `retryAfter`, or persistence to a winning
  `HARD_BLOCK` candidate; it can never upgrade hard-block semantics directly or
  indirectly.
* `checkOnly()` MUST evaluate normal score/correlation state before selecting the final result.
* `recordFailure()` MUST continue normal failure scoring, correlation, and budget counting
  even while `BudgetActive`.
* The budget MUST NOT stop `processUpdates()`.

**Budget-issued `SOFT_BLOCK` is not `BlockState`:**

* The budget `SOFT_BLOCK` is not stored through `RateLimitStoreInterface::block()`.
* It does not create a K4 hard block and is not a level-1 `BlockState` cooldown marker.
* It does not change the semantics of an active hard block.
* Its repetition is governed by the **independent budget cooldown** state (§2.4.4).
* Normal score / anti-equilibrium `HARD_BLOCK` keeps using `BlockState` as usual.

#### 2.4.1 Budget Eligibility (Deterministic)

##### 2.4.1.1 Known-Device vs New-Device Classification

Login failures are **classified**, not all scored with K4 + K5 together:

| Classification              | Scoring                                      | Budget eligibility                                        |
| --------------------------- | -------------------------------------------- | --------------------------------------------------------- |
| **Known device failure**    | K5 score delta applies (**+2**); K4 “new device” delta does **NOT** apply within the known-device account allowance (§2.2.2) and **also** applies beyond it | **Immediately** budget-eligible once beyond the known-device account allowance (because K4 delta applies directly); within the allowance, the first 8 failures (`microCount ≤ 8`) stay exempt from the per-device micro-cap and subsequent failures strictly beyond 8 (`microCount > 8`, starting from the 9th) become budget-eligible via the micro-cap |
| **New / unverified device failure** | K4 new-device delta applies (**+3**) | Budget-eligible immediately |

* “Known device” means `isKnownForAccount` (§0; `DEVICE_FINGERPRINT.md` §4.3).
* Missing-fingerprint rules (§2.2) remain an independent contract and are neither removed
  nor weakened by this classification.

##### 2.4.1.2 Budget Counter Composition

Budget counters are counted at **K4 (AccountID)** and include:

* Any failed login that increments **K4** (new/unverified device, repeated missing
  fingerprint), and
* Any failed login **without DeviceFP** (K2 missing fingerprint), and
* Any failed login from a **known device (K5)** **after** a per-device micro-cap:

    * The micro-cap governs only its own budget-eligibility branch (as isolated on the
      documented custom fixture under DEC-026): the first 8 known-device failures within
      the 24h epoch (`microCount ≤ 8`) stay within the micro-cap, and subsequent failures
      from that same `K5` strictly beyond 8 (`microCount > 8`, starting from the 9th)
      become budget-eligible via the micro-cap.
    * Independent eligibility branches still apply immediately without waiting to exhaust
      any per-device micro-cap: any failure that adds a K4 delta (including known-device
      failures beyond the known-device account allowance) and any missing-fingerprint
      failure are budget-eligible directly (without claiming an official login flow reaches
      9 verifier failures unaffected by other protections).

This prevents “same-device equilibrium” from bypassing the budget indefinitely.

#### 2.4.2 Budget Epoch (Fixed Window, No Extension)

To prevent “rolling-window prisoning”, the budget uses a fixed **Budget Epoch**:

* The epoch starts at the timestamp of the **first budget-eligible failure** that contributes to the threshold crossing.
* Once the threshold is crossed, the epoch becomes **BudgetActive** and ends exactly **24h** after epoch start.
* **Additional failures MUST NOT extend the epoch end time.**
* **No cooldown, key rotation, or Recovery Collision Guard MAY move `epochStart` or extend
  the epoch end.**
* The budget counter MAY continue counting for analytics, but **must not** extend enforcement.

> This is a behavioral guarantee: “44 attempts cannot stretch a 24h prison into an infinite prison.”

#### 2.4.3 Command Eligibility (Explicit)

While **BudgetActive**, the budget `SOFT_BLOCK` candidate is permitted **only** on:

* `recordFailure(login_protection)` — a failed login attempt, and
* `checkOnly(login_protection)` — an unauthenticated attempt/preflight that would have
  become `ALLOW` were it not for the active budget.

For `checkOnly(login_protection)`, the budget candidate is eligible only when the
normal result is `ALLOW`. If the normal result is `SOFT_BLOCK` or `HARD_BLOCK`, the
budget candidate MUST NOT be attempted and its cooldown MUST NOT be acquired.
For `recordFailure(login_protection)`, the budget candidate may participate after all
normal updates: it may join a normal `SOFT_BLOCK` in the `SOFT_BLOCK` class, may be
issued when the normal result is `ALLOW`, and MUST NOT be attempted when a normal or
recovery `HARD_BLOCK` exists.

The budget candidate is excluded from:

* `recordSuccess(login_protection)` — a successful login MUST NOT be blocked by an account
  budget candidate. This rule excludes only the budget candidate; it is not an unconditional
  `ALLOW` guarantee and does not bypass independent early active-block checks, normal
  pipeline evaluation, or healthy opted-in admission outcome boundaries.

The budget MUST NOT re-issue on a timer.

#### 2.4.4 Cooldown (Anti-Spam Guard)

A budget-issued `SOFT_BLOCK(Account)` has an enforcement cooldown:

* Login budget cooldown: **60 minutes** (`BudgetConfigDTO.cooldown_seconds = 3600`).

Cooldown semantics:

* Cooldown belongs to **Budget enforcement**, not to the budget epoch.
* The cooldown marker represents an actually issued budget `SOFT_BLOCK`, not merely
  the presence of `BudgetActive`. It may be acquired only after the normal/recovery
  candidate is resolved and the budget candidate can participate in the winning
  `SOFT_BLOCK` result.
* While `BudgetActive`, the first eligible budget issuance outside cooldown MAY produce
  the budget `SOFT_BLOCK`; during cooldown, the budget alone MUST NOT re-issue it.
* If cooldown acquisition fails or loses the atomic race, the budget `SOFT_BLOCK` is
  not issued and the normal/recovery candidate is not altered.
* During (and after) cooldown, the request still completes normal score/correlation/failure
  processing; any normal `HARD_BLOCK` still wins (§8).
* Cooldown MUST NOT **extend** the budget epoch and MUST NOT **restart** it.
* Cooldown acquisition is atomic (see `KEY_STRATEGY.md` §4.5).

**Budget-issued `retryAfter` = remaining/current budget cooldown** — not the remaining 24h
epoch. The 24h epoch is the **lifetime** of the budget state; it is not a client
retry-prevention window.

#### 2.4.5 Trusted Session Downgrade

If a request is from a **trusted session device**:

* The budget decision MUST be downgraded by one level (e.g., L3 → L2),
* but never below the **trusted-session floor level L2** while BudgetActive.

---

### 2.5 Anti-Equilibrium Gate (Deterministic)

To prevent mathematically planned “low-and-slow” equilibrium:

#### 2.5.1 Read / Escalation

On the current `recordFailure`, when the request carries an account and the policy defines
a non-null `BudgetConfig` (budgetless base policies do not read or record either watcher),
and **before budget cooldown acquisition**, read only Anti-Equilibrium soft events from
**prior requests** for the same `AccountID` and the same policy flow. Only account-scoped
events are recorded there; device-scoped events have their own watcher and escalation
(§2.5.3).

If **≥ 3 actually-issued `SOFT_BLOCK` events within 6 hours** exist in that prior
history:

* Add `HARD_BLOCK (Account)` at **minimum level L2** as an Anti-Equilibrium candidate.
* The current request MUST NOT count toward the three-event prerequisite.
* This `HARD_BLOCK` candidate makes the budget `SOFT_BLOCK` ineligible; budget cooldown
  MUST NOT be acquired.

The Anti-Equilibrium read/escalation operation is separate from recording the current
request. It occurs before budget cooldown acquisition so an eligible prior history
cannot be bypassed by a budget soft. Login and OTP histories are independent.

#### 2.5.2 Write / Record

After final aggregation, if and only if the request is a non-success command with a
present account and a non-null `BudgetConfig` whose normal pipeline final decision is
`SOFT_BLOCK`, record exactly one Anti-Equilibrium event, on the watcher selected by its
source scope (§2.5.3). This event affects future requests only. Budgetless policies,
`ALLOW`/`HARD_BLOCK` decisions, and early/degraded/admission/fallback returns that never
reach the pipeline's watcher-recording step do not invoke `recordSoftBlock()` (which is
distinct from inferring no earlier store write or known commit outcome after a runtime
failure under DEC-015/DEC-050).

The third `SOFT_BLOCK` remains a `SOFT_BLOCK`; recording it MUST NOT turn that same
request into `HARD_BLOCK`. When the normal pipeline final decision before later failure
handling is `ALLOW` or `HARD_BLOCK`, `recordSoftBlock()` is not invoked (without implying
a universal no-persistence guarantee after a runtime failure under DEC-015/DEC-050).

Therefore, Anti-Equilibrium has two distinct operations (both gated on a present account
and non-null `BudgetConfig` in normal pipeline evaluation):

```text
READ / ESCALATION:
  eligible recordFailure (account + non-null BudgetConfig)
    → read prior soft-event history → may add HARD_BLOCK L2

WRITE / RECORD:
  eligible non-success normal-pipeline final SOFT_BLOCK (account + non-null BudgetConfig)
    → record exactly one event on the selected watcher for future requests
```

This is deterministic, testable, and breaks stable decay arithmetic.

#### 2.5.3 Source Scope (DEC-026, carrying DEC-021)

Each eligible normal-pipeline `SOFT_BLOCK` carries the scopes of its winning `SOFT_BLOCK`
candidates:

* **device** — the candidate's level comes from K5 alone (known-device score);
* **account** — every other source (K4 score, budget, flood, Recovery Guard, other keys).
  This is the conservative default and keeps the §2.5.1 / §2.5.2 behavior.

Recording (§2.5.2) writes exactly **one** event per eligible issued `SOFT_BLOCK` (non-success
command with present account and non-null `BudgetConfig` reaching normal pipeline recording),
on one watcher:

* the **account** watcher whenever any winning candidate has account scope, including a
  `SOFT_BLOCK` that aggregates a K5 level with an account level (the stronger, existing
  account protection);
* the **device** watcher for the same account and device (`KEY_STRATEGY.md` §4.6, purpose
  `anti_equilibrium_device`) only when every winning candidate is device-scoped (K5 alone)
  and the device watcher is eligible;
* the **account** watcher otherwise (for example a device-only `SOFT_BLOCK` without a durable
  device identity).

The device watcher exists only for a policy that the account watcher also covers (a
budgeted policy), that is not `API_OVERUSE`, and that defines K5 thresholds; otherwise it
is never read, written, or escalated, even if events are stored under the same policy name.
With a single write there is no two-key partial publication; an operational exception
around that one write keeps the existing store semantics (DEC-015).

Escalation (§2.5.1) on an eligible `recordFailure` (present account and non-null
`BudgetConfig`) reads the account watcher and, when the device watcher is also eligible
(non-`API_OVERUSE`, K5 thresholds defined, non-ephemeral request, and durable device
fingerprint), reads the device watcher: three prior account events add
`HARD_BLOCK (Account)` L2 on K4 as before; three prior device events add `HARD_BLOCK` L2 on
that account + device (K5) only. Both watchers follow outer-secret rotation (current is
writable, previous is read-only); the device watcher also follows the previous fingerprint
generation.

---

## 3. OTP / Step-Up Verification

OTP actions are **stricter** than password attempts.

### 3.1 Failed OTP Scoring

| Scenario                                  | Key | Score Delta |
| ----------------------------------------- | --- | ----------- |
| OTP failure from same device              | K5  | +4          |
| OTP failure from new device               | K4  | +5          |
| OTP failure without device fingerprint    | K2  | +6          |
| Repeated OTP failures without fingerprint | K4  | +8          |

#### 3.1.1 “Repeated OTP failures without fingerprint” Rule (Deterministic)

Applies if:

* `DeviceFP` is missing, **and**
* The **previous OTP failure** for the same `AccountID` and the OTP policy flow within the last **30 minutes** was also missing `DeviceFP`.

---


#### 3.1.2 Known-Device Verifier Bound (DEC-026, carrying DEC-021)

OTP uses the §2.2.2 contract with the OTP deltas: K5 thresholds `8 / 12 / 16` (L1 at the
2nd known-device failure, L2 at the 3rd, L3 at the 4th), K5 levels persisted on K5 only,
and a known-device account allowance of **2** per fixed 24-hour epoch, beyond which the
OTP new-device delta (+5) also applies to K4. OTP budget eligibility (§3.3) is unchanged.

### 3.2 OTP Thresholds

| Score | Decision   | Block Level |
| ----- | ---------- | ----------- |
| < 4   | ALLOW      | —           |
| 4 – 6 | SOFT_BLOCK | L1          |
| 7 – 9 | HARD_BLOCK | L2          |
| ≥ 10  | HARD_BLOCK | L3+         |

---

### 3.3 OTP Failure Budget (24h) — Anti-Weaponization

| Condition                         | Decision                                                 |
| --------------------------------- | -------------------------------------------------------- |
| ≥ 10 OTP failures within 24 hours | **SOFT_BLOCK (Account)** with **minimum block level L4** |

#### 3.3.0 Budget Is a Decision Candidate (Not Fail-Fast)

* The same non-short-circuit rules as §2.4.0 apply to the OTP budget.
* The OTP budget MUST NOT prevent `recordFailure(otp_protection)` from continuing normal
  OTP failure scoring, correlation, and budget counting.
* Decision class wins before level or duration; the OTP budget `SOFT_BLOCK` cannot
  contribute properties to a winning `HARD_BLOCK` candidate.
* The OTP budget-issued `SOFT_BLOCK` is **not stored as hard-block persistence** and is
  not a level-1 `BlockState` cooldown marker.

#### 3.3.1 Budget Eligibility & Epoch

* **Every OTP failure is budget-eligible** at K4; there is **no Login-style K5 micro-cap**
  for OTP.
* OTP budget uses the same **fixed Budget Epoch** rules as §2.4.2
  (`epochStart` fixed inside the 24h epoch; failures never extend the epoch end).

#### 3.3.2 Command Eligibility (Owner Safety)

While OTP BudgetActive, the budget `SOFT_BLOCK` candidate is permitted **only** on:

* `recordFailure(otp_protection)`.

Budget candidate enforcement is **forbidden** on:

* `checkOnly(otp_protection)`, and
* `recordSuccess(otp_protection)` — a successful OTP MUST NOT be blocked by an account
  budget candidate. This excludes only the budget candidate; it is not an unconditional
  `ALLOW` guarantee and does not bypass independent early active-block checks or normal
  pipeline evaluation.

#### 3.3.3 Cooldown

* OTP budget cooldown: **120 minutes** (`BudgetConfigDTO.cooldown_seconds = 7200`).
* Cooldown semantics are identical to §2.4.4 (enforcement-owned; no epoch extension or
  restart; budget `retryAfter` = remaining budget cooldown, not the epoch remainder).

#### 3.3.4 Trusted Session Downgrade

Trusted session devices downgrade by one level, never below the **trusted-session floor
level L3** while BudgetActive.

#### 3.3.5 Recovery Collision Guard (Deterministic)

To mitigate “preload 9 then wait for victim” attacks:

If the **effective OTP budget count before failure = 9** within the epoch, and the failing
request is from:

* a device with `DeviceConfidence = HIGH` (session-bound device), OR
* a device **previously verified for this `AccountID`** (`isKnownForAccount`, §0),

THEN the atomic budget increment returns `count = 10`, but:

* **BudgetActive MUST NOT start on this request.**
* Instead, apply `SOFT_BLOCK (L2)` **once**; the count stays `10` inside the same epoch.
* The **next** failure (`count = 11`) activates `BudgetActive` normally.

Decision rule — no persistent Recovery-Guard flag is needed because the trigger keys off
the **atomic returned budget count**:

```
returned count == threshold (10) AND qualifying recovery device
```

Because it keys off the atomic increment result, exactly **one** request is guarded even
under concurrency (concurrent initializations cannot duplicate the guard).

Duration:

* The Recovery Guard `SOFT_BLOCK (L2)` uses the **PenaltyLadder L2 duration** (60 s), NOT
  the OTP budget cooldown (BudgetActive has not started yet).
* The Recovery Guard is a normal `SOFT_BLOCK` candidate and MUST NOT acquire the budget
  cooldown. If a normal or Anti-Equilibrium `HARD_BLOCK` is also present, `HARD_BLOCK`
  wins without budget cooldown acquisition; otherwise it aggregates with other
  `SOFT_BLOCK` candidates by the class-local rule in §8.

---

## 4. API Heavy / Brute-Force Endpoints

### 4.1 Rate Enforcement

| Condition               | Key | Decision / maximum level |
| ----------------------- | --- | ------------------------ |
| Minor limit exceeded    | K2  | SOFT_BLOCK / L1          |
| Moderate limit exceeded | K3  | HARD_BLOCK / L2          |
| Severe limit exceeded   | K1  | HARD_BLOCK / L3          |

API Heavy persists each scope's own enforcement candidate. The official
`api_heavy_protection` preset (`ApiHeavyProtectionPolicy`) does not create K4 or
K5 thresholds, candidates, or blocks, and does not activate the account-only
repeated-missing-fingerprint auxiliary marker; active current or previous K4 or
K5 blocks do not block an `API_OVERUSE` request on early active-block checks. A
LOW-confidence moderate K3 signal remains `HARD_BLOCK` L2 but is persisted
against K2, never K3. For the official `ApiHeavyProtectionPolicy` preset (and
subclasses inheriting its `getScoreThresholds()`, with effective `API_OVERUSE`
capability for API-heavy routing and persistence), the locked per-scope
score/WATCH candidate ceilings (K2 score/WATCH candidate max L1 — distinct from
remapped LOW-confidence K3→K2 L2 persistence — K3 max L2, K1 L3) hold across the
full legal native-integer score domain (including `score === PHP_INT_MAX`) across
precheck, update, and WATCH paths; disabled K2 L2/L3 and K3 L3 sentinels never
activate at `PHP_INT_MAX`, while custom policies and overriding subclasses retain
their own declared thresholds.

---

## 5. Correlation Rules (Attack Detection)

> **Interim posture ([DEC-049](decisions/DEC-049_RETAINED_CORRELATION_POSTURE_AND_CLOSED_FENCE_PERMIT_SETTLEMENT.md), which superseded DEC-027 on 2026-11-26):** for every policy that
> does not opt into the admission reservation, and for `checkOnly` / permit-less outcomes of an opted policy while its fleet fence is
> closed, the correlation rules in this section remain the shipped behavior under the
> Owner-approved interim Security-first posture (while explicit permit-bearing outcomes of a healthy opted policy still settle through permit verification/claim under DEC-049). That posture
> is not a fix: although tracking issues #97 (LOW passive-UA), #100 (K2 shared-NAT churn), and #106 (K1 spray
> on shared NAT) were closed as `completed` on 2026-11-03, the underlying S0 shared-NAT/UA availability harm and limits remain unresolved for those policies, and legitimate shared-NAT users can still be
> denied. A policy that opts in follows §12, DEC-022, and DEC-047 instead. This note changes no rule,
> threshold, or table.

### 5.0 Near-Threshold Watch (Mandatory Anti N-1 Gaming)

Many rules use thresholds. To prevent stable `N-1` bypass:

* If a correlation metric reaches **(threshold − 1)** within a window,
    * set a **WATCH flag** for the same scope (key) with TTL **30 minutes**.
* If the same WATCH flag is observed **twice** within its TTL,
    * upgrade the decision to the same action as if the threshold were met.

Credential-spray observation is performed on `checkOnly()` only for policies declaring
`PolicyCapabilityEnum::CREDENTIAL_SPRAY` (such as the official Login and OTP presets, or
an opting-in custom policy) when collective correlation applies (`lane === null`).
`recordFailure()` and `recordSuccess()` do not repeat that observation for the same command
lifecycle; `checkOnly()` therefore is not globally read-only because bounded correlation
state may be updated during the pre-check.

All distinct correlation observations (device-cap, churn, dilution, and credential spray)
require the additive bounded capability even without rotation: the no-rotation path requires
`BoundedCorrelationStoreInterface`, and a current/previous distinct observation requires
`BoundedCorrelationRotationStoreInterface` (base `CorrelationStoreInterface` alone is not
sufficient for bounded distinct state). Rotated WATCH state requires
`CorrelationRotationStoreInterface` only when a distinct Previous WATCH key is active;
byte-identical WATCH keys delegate to one ordinary WATCH increment without requiring the
rotation interface or refreshing an active TTL (DEC-051). `BoundedDistinctResultDTO` reports
the logical count and whether the member was accepted. Without rotation, duplicates are
accepted without mutation or TTL refresh, while new members at the cap are rejected
atomically without set growth; during rotation at distinct physical keys, observing a member
already known in Previous produces no logical growth or Previous-TTL refresh while permitted
Current carry-forward may populate Current within the logical cap, and an active aliased
Previous set remains strictly read-only (Unit 20 / D69–D70). Bounded scopes use
purpose/version/environment-separated keyed-HMAC references; raw account, IP, correlation,
and fingerprint values never cross the store boundary. Missing required capability, corrupt
previous state, or a previous state without a valid TTL is an explicit failure through the
normal engine failure semantics; it must not fall back to unbounded operations or a
current-only reset.

IPv6 hierarchy activation is a separate scope-activation primitive and does not
inherit the `N-1` WATCH rule: `/48` requires `2/2` participating `/64`s, `/40`
requires `4/4` active `/48`s, and `/32` requires `8/8` active `/40`s. These
thresholds produce no decision, level, retry-after, score, or block persistence.

Distributed-account device observations (for policies declaring
`PolicyCapabilityEnum::DISTRIBUTED_ACCOUNT`) additionally require the additive
`BoundedCorrelationSnapshotStoreInterface` (or `BoundedCorrelationSnapshotRotationStoreInterface`
when a previous generation is active). The snapshot returns the complete bounded logical
member set, fixed expiry, and separate `accepted`/`added` flags; the pipeline validates
count, uniqueness, membership, expiry, and flag consistency before using it for enforcement.
Snapshot members are canonical opaque K5 keys and are applied to the involved-device block
candidate persistence list (subject to lane eligibility and publication boundaries in §5.2.1,
§8, and §12).

This is deterministic and testable (no randomness), and blocks “hover forever at N-1”.

---

### 5.1 Credential Spray Detection (IP-Based)

| Rule                      | Condition                                   | Decision        |
| ------------------------- | ------------------------------------------- | --------------- |
| IP attempts many correlation subjects | `distinct(correlationSubject) ≥ 5 within 10 minutes` | HARD_BLOCK (IP) |

**Advisory Constraint:**
IP-only K1 blocks and K1 score-derived/spray candidates are advisory for **trusted session
devices** under policies declaring `PolicyCapabilityEnum::TRUSTED_AUTHENTICATION` (such as
the official Login and OTP presets, or an opting-in custom policy) on applicable lanes
(`lane === null` for collective credential spray; admission lanes `U` and `P` exclude
collective spray per §12 / DEC-022). The K1 state remains stored and active for untrusted
traffic; K2/K3/K4/K5 remain authoritative. IPv6 macro scopes are detection-only and never
create an IP block state of their own.

During key-secret rotation, the previous K1 spray set is read-only. The current K1
uses current-secret HMAC members, and a current bridge namespace
`credential_spray:bridge:{currentK1}` carries only subjects absent from the previous
set. While the previous window is active, the distinct count is previous cardinality
plus bridge cardinality; the differently-keyed current and previous sets are never
unioned or added directly. The current and bridge windows have fixed TTLs, with the
bridge capped by the previous remaining TTL, and the previous set and WATCH flag are
never written or extended.

The spray distinct set is capped at five members in its 600-second window. This cap is a
storage-safety invariant as well as an enforcement threshold; rejected new subjects do not
create additional members or keys.

For IPv6, each active `/48`, `/40`, or `/32` detection scope has an independent
bounded spray set with the same `5/5` threshold and 600-second window. Every
macro observation is completed before a candidate is selected, while the only
persisted enforcement key remains the current canonical `/64` K1. A trusted
session treats macro K1 spray as advisory exactly as base K1 spray: state is
stored for untrusted traffic, but the trusted request is not rejected solely by
that macro signal. Macro scopes never create RateLimitStore score or block state.

---

### 5.2 Distributed Account Attack (Device Rotation)

| Rule                               | Condition                                  | Candidate (subject to §5.2.1 lane/publication rules) |
| ---------------------------------- | ------------------------------------------ | ---------------------------------------------------- |
| Account accessed from many devices | `distinct(DeviceFP) ≥ 4 within 10 minutes` | `HARD_BLOCK` L2 candidate for eligible involved K5s  |

**IMPORTANT:**

* The AccountID MUST NOT be hard-blocked immediately by this rule.
* On the first or second qualifying occurrence, the candidate targets only the eligible
  **involved devices for that account** (K5 persistence entries per §5.2.1).
* Account-wide K4 escalation requires **repeated occurrences** (see the operational contract
  in §5.2.1 for lane eligibility and publication boundaries).

#### 5.2.1 Repeated Occurrence (Account Escalation Gate)

When the condition in §5.2 qualifies with retained occurrence `count >= 3` within 24 hours
for the same `AccountID`, the distributed-account candidate upgrades to **`HARD_BLOCK`
(Account, K4) at minimum level L4** (subject to the operational contract, lane filtering,
and publication boundaries below).

This is the only correlation-based path that may produce an account-wide K4 hard-block
candidate.

Operational contract:

* The device window is a 600-second fixed-TTL bounded set capped at four logical K5 members.
* Three members create a 30-minute account watch marker. The second qualifying three-member
  observation is equivalent to the threshold; the fourth member meets it directly.
* `new retained occurrence (occurrenceSnapshot.added === true) → all involved snapshot K5s`:
  when `occurrenceSnapshot.added === true`, add every member in the complete bounded snapshot
  to the candidate's HARD L2 persistence list, plus the current non-ephemeral K5 if it is not
  already in the snapshot.
* `not newly added (occurrenceSnapshot.added === false) → current non-ephemeral K5 only`:
  when `occurrenceSnapshot.added === false` (either a repeated qualification of the same
  logical device window, or a new occurrence rejected because the 3-member occurrence set is
  already full), do not refresh historical K5 TTLs; add only the current non-ephemeral K5 to
  the candidate's HARD L2 persistence list. An Ephemeral request adds no new K5 entry. The
  distributed set remains capped at four members.
* These involved-device candidates do not escalate K4 on the first or second occurrence.
* A qualifying device snapshot contributes exactly one account-only occurrence member derived
  from that snapshot's fixed expiry. The occurrence window is 86400 seconds and is capped at
  three members; rejected overflow does not create a fourth member.
* When the retained occurrence count reaches `count >= 3` (never at occurrence 1 or 2, i.e.,
  `N-1`), a qualifying observation upgrades the account-scoped candidate to `HARD_BLOCK` K4
  at L4 for 1800 seconds (adding K4 to its persistence list). Because the fixed 86400-second
  occurrence window retains `count = 3` at its cap, a subsequent eligible pre-check
  evaluation after an earlier 1800-second K4 block expires can again produce a `HARD_BLOCK`
  K4 L4 candidate (distinct from active-block fail-fast while the block is still live, and
  never an automatic timer-triggered decision).
* **Observation vs. candidate eligibility and publication (§8, §12):** any policy declaring
  `PolicyCapabilityEnum::DISTRIBUTED_ACCOUNT` (such as the official Login and OTP presets, or
  an opting-in custom policy) observes this rule on `checkOnly()` outside admission lane `P`
  when an account, a fingerprint, and real K4/K5 keys are present. On admission lane `U`, the
  bounded observations are retained, but `finalizeDecision()` applies `deviceScopedOnly()`
  filtering and drops purely account-scoped candidates, so this distributed-account
  candidate does **not** publish K5/K4 blocks or return K4 L4 on lane `U` (other eligible
  device-scoped candidates on lane `U` remain governed by §12). On `lane === null` (non-admission policies and closed-fence
  permit-less requests, retained S0 posture), the candidate participates in normal
  aggregation and eligible publication; producing a candidate is distinct from guaranteed
  persistent save (DEC-029 deferral/drop, DEC-050 overlay commit, no cross-store atomicity).
  `API_OVERUSE`, admission lane `P`, missing account or fingerprint, and missing real K4/K5
  do not observe this rule or require its capability.
* During rotation, the previous device set is read-only, new logical members belong to the
  current generation and bridge, and the bridge expiry is bounded by the previous expiry.
  Outer-only, fingerprint-only, and both-rotated inputs use one coordinated pair; no
  Cartesian generation pairing is allowed. Fingerprint-only rotation has no prior occurrence
  namespace.

---

### 5.3 Fingerprint Evasion / Churn

| Rule                             | Condition                                                                                                                                 | Decision                            |
| -------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------- | ----------------------------------- |
| Rapid fingerprint changes        | `≥ 3 distinct DeviceFP on one K2 (IP prefix + normalized UA) within 600 s, or a second observation of 2 distinct DeviceFP within 1,800 s` | HARD_BLOCK L2 on K2 (IP + UA), 60 s |
| Same fingerprint across many IPs | `distinct(IP) ≥ 6 within 10 minutes`                                                                                                      | HARD_BLOCK (DeviceFP)               |

**Confidence Constraint (Anti-Passive Poisoning):**

`HARD_BLOCK(DeviceFP)` in 5.3 is allowed only if:

* `DeviceConfidence ≥ MEDIUM` (client-assisted or session-bound), AND
* the dilution is confirmed in a second window (two consecutive 10-minute windows).

If `DeviceConfidence = LOW` (passive-only), the decision MUST downgrade to:

* `HARD_BLOCK (IP + UA)` (K2), not DeviceFP.

Churn uses a bounded 600-second distinct set capped at three members. The third logical
member produces a K2 hard-block candidate, and the second qualifying N-1 WATCH observation
also produces the same candidate. During current/previous generation rotation, the previous
set is read-only and a current-secret bridge is used with its TTL capped by the previous
remaining TTL.

Active IPv6 macro scopes observe churn using an opaque scope-plus-normalized-UA
anchor and current/previous fingerprint members. Their `3/3` threshold and
`2/3` WATCH behavior are independent per macro scope, but enforcement persists
only the current canonical `/64 + UA` K2. Outer-only, fingerprint-only, and
both-rotated requests use the coordinated bounded-generation model without
Cartesian history.

Fingerprint dilution uses a separate bounded 600-second set capped at six IP-scope members.
The fifth member creates a 30-minute WATCH; a second qualifying WATCH or the sixth member
meets the threshold. LOW confidence targets K2 directly. MEDIUM/HIGH confidence requires a
confirmation observation in a second 10-minute window before K3 enforcement. Ephemeral
overflow does not create or update per-fingerprint dilution state or confirmation, but the
bounded churn signal remains active.

---

### 5.4 New Device Flood Protection

| Rule                              | Condition                            | Decision                 |
| --------------------------------- | ------------------------------------ | ------------------------ |
| Excessive new devices per account | `≥ 6 new DeviceFP within 15 minutes` | SOFT_BLOCK (Account)     |
| Continued flood after soft block  | Same window                          | HARD_BLOCK (admitted new K5 only) |

New DeviceFP creation MUST be capped to prevent storage exhaustion.

Flood-stage state is policy-scoped. A Login stage MUST NOT make the first qualifying OTP
flood hard, and an OTP stage MUST NOT make the first qualifying Login flood hard. The stage
uses current-generation writes and may read one active previous outer-key generation.

**Invariant:** Ephemeral routing MUST NOT erase active blocks (see `DEVICE_FINGERPRINT.md`).

Device-cap observations use a 900-second bounded contract: at most 10 distinct account
members and 50 distinct IP-scope members. The pipeline performs the observation once using
the real current/previous generation tuple, routes only rejected new members to ephemeral,
and never creates a fake K3/K5 key. Flood evaluation begins at the sixth logical account
member even when that member is admitted; a rejected overflow remains eligible for the active
flood HARD decision but cannot create or persist new K5 score/block state. When a distributed-
account HARD candidate and the flood SOFT candidate coexist, the HARD candidate wins while
the flood state still advances. A distributed overflow does not admit a new K5 member.

---

## 6. Progressive Blocking (Penalty Ladder)

| Block Level | Duration   |
| ----------- | ---------- |
| L1          | 15 seconds |
| L2          | 60 seconds |
| L3          | 5 minutes  |
| L4          | 30 minutes |
| L5          | 6 hours    |
| L6          | 24 hours   |

Each escalation increases the level.
Levels decay **slower** as severity increases.

---

## 7. Decay Rules (Penalty Persistence)

| Scope         | Base Decay (whole intervals since the last write) |
| ------------- | ------------------------------------------------- |
| Account score | −1 per full 10 minutes                            |
| Device score  | −1 per full 5 minutes                             |
| IP score      | −1 per full 3 minutes                             |

**How decay is applied (intended behavior, #121, #183).** Decay counts whole intervals since
the score's last write: every write to a score (`updatedAt`) restarts its interval, and any
remainder is dropped. Decay therefore happens during idle periods; steady traffic on a key at
a spacing shorter than its interval does not decay it. Example (K1, IP, 180-second interval):
six writes at t = 0 leave an effective score of 4 at t = 500; six writes at t = 0, 100, …, 500
leave 6. A decay at a true rate (`updatedAt += n × interval`) is a post-1.0 roadmap candidate
with its own decision record.

### 7.1 Deterministic Decay Modifiers

* After reaching **L2 or higher**, decay rate is **halved**
* The multiple-block-cycle pause is a fixed 600-second pause after the second
  retained real hard-block cycle. Its full contract is defined below.
* Budgets (Section 2.4, 3.3) are **fixed 24h epochs** and are **not affected by score decay**

### 7.2 Retry-After Semantics

For a score-threshold candidate when no early effective active **HARD** block
return takes precedence and decay applies, candidate `retryAfter` before
aggregation means the time until the score becomes strictly lower than the
threshold that ends the current decision class:

* **When decay applies vs `PenaltyLadder` fallback:**
  * On the normal/precheck threshold-evaluation path (`checkThresholds()`),
    `DecayCalculator` applies whenever the scope has thresholds, stored score
    state, and a key (otherwise the candidate falls back to `PenaltyLadder`).
  * On the score-update path (`processUpdates()`), the candidate starts with
    `PenaltyLadder` duration and replaces it with `DecayCalculator` only when
    the post-update actual score level is positive (`actualScoreLevel > 0`,
    whether newly crossing or already above threshold), scope thresholds are
    present, the candidate was not WATCH-escalated, and it is not a fresh
    generation-bound K4 lifecycle hard block; WATCH-escalated candidates and
    fresh generation-bound K4 lifecycle hard candidates retain their
    `PenaltyLadder` duration.
* `SOFT_BLOCK` exits below L1.
* `HARD_BLOCK` exits below L2 for both L2 and L3 score levels.
* The calculation uses the raw stored score, `updatedAt`, the current block
  level used by decay, the scope-specific package interval, and elapsed partial
  or complete intervals. `DecayCalculator` is the single source of truth.
* The duration is exact whenever it fits a PHP integer and saturates at
  `PHP_INT_MAX` only when the exact wait exceeds it (saturation of the wait does not cap the stored score);
  the remaining active decay pause is added only while a wait remains.
  Exactness is that of the whole-second duration from the clamped effective
  elapsed `max(0, (now - updatedAt) - elapsedPause)` (DEC-003 item 5); a last
  update ahead of now or an excess pause gives no decay credit, and clock skew
  or a backward step can move the actual crossing time (FAILURE_SEMANTICS.md
  §2.5), so it is not an unconditional real-time deadline.
* A LOW-confidence API Heavy K3 decision reaching L2+ remains `HARD_BLOCK` L2
  (remapped to K2 for persistence, not downgraded to L1). When decay `retryAfter`
  applies under the path conditions above, it is computed from the triggering
  source scope (`K3` score state and `K3`'s `l2` exit threshold). More generally,
  when decay applies to a score candidate, it uses the triggering score's own
  scope and `ScoreThresholdsDTO` (`l2` for `HARD_BLOCK` L2/L3, `l1` for
  `SOFT_BLOCK` L1), without altering `PenaltyLadder` persistence duration.
* If multiple eligible candidates participate in the winning decision class,
  aggregation selects the maximum effective `retryAfter` across all winning-class
  candidates (not decay waits alone when non-decay candidates also participate).

Effective active persisted **HARD** blocks (L2+; L1 is not an early hard-block
return) take precedence on early active-block return and return the longest
remaining TTL across all effective active HARD blocks; this is not combined with
a decay wait. Score-derived response retry time does not change the
`PenaltyLadder` persistence duration. Budget cooldown and all non-score
candidates retain their existing retry semantics.

### 7.3 Multiple-block-cycle Decay Pause

Hard-block cycle history is scoped to the tuple:

```text
policy + canonical enforcement key type + logical enforcement identity
```

K1, K2, K3, K4, and K5 therefore maintain independent cycle histories. A cycle
is recorded only when an operation transitions from no active persisted HARD
BLOCK at L2+ to an active persisted HARD BLOCK at L2+. L1 does not count;
escalation, refresh, and reads while the same hard block is active do not create
another cycle. A block with `expiresAt === now` is expired and does not prevent
a new cycle.

The rolling cycle window is 21,600 seconds (six hours), and the timestamp at
exactly `now - 21600` remains in the window. When a new cycle makes the retained
count reach two, the store starts one fixed 600-second pause when no pause is
active. The pause interval is half-open, `[pauseStartedAt, pauseUntil)`, so
decay resumes at exact `pauseUntil`. Refreshes and escalations do not renew the
pause; a real cycle during an active pause is retained but does not extend it.
After the pause ends, a later real cycle may start another pause when the
rolling condition still holds.

The pause affects score decay only. It does not change persisted block TTLs,
PenaltyLadder durations, budget epochs or cooldowns, correlation/WATCH TTLs,
LocalFallback, or circuit-breaker state. Completed pauses remain part of lazy
decay accounting for 86,400 seconds, and pause intersections are unioned
without double counting. Active persisted-block Retry-After remains
authoritative; score-derived Retry-After uses the same effective elapsed
arithmetic and adds remaining active pause time.

---

## 8. Decision Aggregation Rule

When multiple rules produce decisions:

```
HARD_BLOCK > SOFT_BLOCK > ALLOW
```

* The **budget candidate** participates in final aggregation only; it MUST NOT
  short-circuit earlier evaluation stages (§1, §2.4.0, §3.3.0).
* First select the winning decision class. A `HARD_BLOCK` from normal scoring,
  anti-equilibrium, recovery, or correlation always wins over a budget `SOFT_BLOCK`.
* Lower-ranked candidates MUST NOT contribute `blockLevel`, duration, `retryAfter`,
  or any other winning-class decision property to the winning class.

If multiple blocks apply:

* Among candidates in the winning class only, select the **highest block level**.
* Among candidates in the winning class only, select the **longest duration** or
  `retryAfter` applicable to that class.

Therefore, a budget `SOFT_BLOCK` can never upgrade a `HARD_BLOCK` level or duration,
never uses hard-block persistence (`RateLimitStoreInterface::block()`), and cannot affect
a winning `HARD_BLOCK`'s persistence.

**Decision aggregation vs. scope-specific block publication:**

* **Ordinary publication:** `EvaluationPipeline::finalizeDecision()` persists blocks for
  candidates in the winning decision class only.
* **`API_OVERUSE` scope-specific publication:** for policies declaring
  `PolicyCapabilityEnum::API_OVERUSE`, `finalizeDecision()` passes
  `$persistAllCandidates = true` so scope-specific candidates across classes are persisted
  for their own scopes (§4.1), while the returned `decision`, `blockLevel`, and `retryAfter`
  still come from winning-class aggregation only.
* **Trusted advisory publication:** `trusted_advisory:*` candidates (such as K1 spray state
  for a trusted session under `TRUSTED_AUTHENTICATION`, §5.1) are excluded from the
  decision candidates for the trusted caller and persisted separately regardless of the
  final decision—including when the trusted request returns `ALLOW`—so untrusted traffic
  remains protected.
* **Returned decision vs. persistent save:** returning a decision does not guarantee
  universal cross-store persistence or atomicity: K4 publication behind the DEC-007 fence
  follows DEC-029 bounded deferral/recomputation (`k4_publication_deferred` or dropped K4),
  single-store request-atomic saves follow DEC-050 overlay commit/conflict boundaries, and
  separately composed stores retain their own per-store save semantics.

Account safety always overrides IP convenience.

### 8.1 Normative Examples

#### Example A — Hard class wins over budget soft

```text
Normal HARD L2 / 60s
Budget SOFT L3 / 3600s

Final:
HARD L2 / 60s
No budget cooldown acquired
```

#### Example B — Budget soft joins a normal soft

```text
Normal SOFT L1 / 15s
recordFailure
BudgetActive
Cooldown acquired

Final:
SOFT L3 / 3600s
```

#### Example C — Login checkOnly normal soft is not budget-eligible

```text
Normal SOFT L1
checkOnly(login)
BudgetActive

Final:
SOFT L1
Budget not attempted
No budget cooldown acquired
```

#### Example D — Login checkOnly normal allow can issue budget soft

```text
Normal ALLOW
checkOnly(login)
BudgetActive
Cooldown acquired

Final:
Budget SOFT L3 / 3600s
```

#### Example E — Recovery Collision Guard is a normal soft

```text
Normal ALLOW
recordFailure(otp)
Recovery transition count 9 → 10
qualifying recovery device

Final:
SOFT L2 / 60s
No budget cooldown
BudgetActive suppressed for this request
```

#### Example F — Prior Anti-Equilibrium history blocks budget issuance

```text
Three prior actually-issued SOFT_BLOCK events exist within 6h.

Next recordFailure:
Normal = ALLOW
BudgetActive = true

Anti-Equilibrium candidate:
HARD L2

Final:
HARD L2
Budget not attempted
No budget cooldown acquired
No new Anti-Equilibrium soft event recorded
```

#### Example G — Anti-Equilibrium wins over Recovery Guard

```text
Three prior actually-issued SOFT_BLOCK events exist within 6h.
Recovery Guard = SOFT L2
Anti-Equilibrium = HARD minimum L2

Final:
HARD L2
No budget cooldown acquired
No new Anti-Equilibrium soft event recorded
```

---

## 9. Failure Semantics (Reference)

| Context     | Failure Mode |
| ----------- | ------------ |
| Login / OTP | FAIL_CLOSED  |
| API Heavy   | FAIL_OPEN    |

(See `FAILURE_SEMANTICS.md` for authoritative rules.)

---

## 10. Guarantees

* Multi-signal evaluation is the default model; source identity is never proven by IP alone
  and never triggers account-wide K4 punishment, while typed policy/trust/lane contracts
  govern where shared-scope K1 enforcement is authoritative (`API_OVERUSE` K1 L3, §4.1;
  untrusted `CREDENTIAL_SPRAY` K1 `HARD_BLOCK` under retained S0 posture per DEC-049, §5.1
  and §10.1), where K1 is advisory only (trusted sessions under `TRUSTED_AUTHENTICATION`),
  and where source capacity is a non-persisted `SOFT_BLOCK` (admission lane `U` under
  DEC-022/§12; lane `P` excludes collective K1/K2/K3)
* Remote permanent account lockout via budget-only rules is impossible
* Budget epochs cannot be extended (“no renewable 24h prisons”)
* An active budget never hides a stronger score/correlation `HARD_BLOCK`
* Budget `SOFT_BLOCK` never uses hard-block persistence (`RateLimitStoreInterface::block()`)
* Budget cooldown never extends or restarts the fixed budget epoch
* Same-device equilibrium cannot bypass budgets indefinitely
* Device rotation does not reset account memory
* K4 budget / K5 micro-cap counters are never merged with `max(v1.count, v2.count)` across
  key rotation (`KEY_STRATEGY.md` §4.3.1)
* IP-only signals are never account-wide punishment and are advisory for trusted sessions
  under `TRUSTED_AUTHENTICATION` (a source capacity refusal of a policy that opts into the
  admission reservation is a non-persisted capacity bound, not a block: §12, `KEY_STRATEGY.md` §2,
  DEC-022); untrusted shared-scope K1 enforcement under non-admission/retained S0 posture
  remains bounded by §10.1 and DEC-049, and `API_OVERUSE` enforces K1 per §4.1
* Device awareness is mandatory
* Progressive escalation with persistence
* Deterministic and atomic behavior
* Fully testable and auditable

### 10.1 Threat-Model Limits (Non-Guarantees)

These limits are intended behavior approved by the Owner (#183, 2026-11-03) on the evidence of
#181. They name what the decision model does not protect.

1. **Collective harm behind shared NAT (policies that do not opt into admission).** K1 and K2
   are shared-scope keys (IP prefix; IP prefix + normalized UA). Unrelated clients behind one
   NAT share them, so one client's failures, churn or credential spray can block the others
   (#100, #106). This is the DEC-049 posture (superseding DEC-027). The supported
   alternative is the admission reservation (the active decisions DEC-022, DEC-023, DEC-024, DEC-026, DEC-033, DEC-034, DEC-035, DEC-047, DEC-048 and DEC-049, §12), where K1 credential spray is
   not evaluated and is replaced by the source capacity `U_src` and the net failure cap `F`
   (DEC-022).
2. **Trusted sessions on several accounts (policies that do not opt into admission).** The
   known-device bound (DEC-026) holds per account: at most 3 verifier reaches per account in
   `pre+out` in the measured stream (12 accounts). Across accounts it is weaker by design: an
   attacker holding correctly bound trusted sessions on 12 accounts and rotating 20 browser
   majors reached the verifier 36 times in 200 attempts (TMUA), against 2 in 200 with one
   browser major (TMSd) (#120, measured on `main` in #181). For policies that opt into
   admission, the declared cost is TMSd 40 in 200 (DEC-022).
3. **What is not protected.** The library bounds attempts; it does not authenticate. No limit
   here lets a request pass verification on an account without that account's proof: every
   reach counted above is a verifier attempt that the Host still verifies.

---

**This document is authoritative.
Any deviation requires a version bump and changelog entry.**

## 11. Generation-Bound Authentication Re-Entry (DEC-007)

For opted-in Login and OTP policies, K4 score state and punishment evidence
form one generation-bound lifecycle. A K4 mutation returns the generation and
score expiry atomically; a qualifying L2+ punishment publishes the block and
evidence in one backend atomic primitive. Evidence is valid only for the
selected current/previous score generation and exact score expiry, and active
K4 blocks suppress it for `checkOnly`, `recordFailure`, and `recordSuccess`.

The public `checkOnly` ALLOW may expose metadata. Claiming does not consume
punishment satisfaction or evidence; it provides at-most-once acceptance of an
independent claim marker (writing only Current while consulting a retained
Previous marker read-only when Previous is the selected score source; see
`PostPunishmentReentryClaimInterface`, `PunishmentLifecycleStoreInterface`, and
`RATE_LIMITER_PACKAGE_REFERENCE.md` for the full outcome and Host-effect
boundary). Current is writable, previous is read-only, and a newer mutation
invalidates older evidence. Generation conflicts on the K4 score mutation retry at
most three times; exhaustion, before any K4 or K5 write of the request, is an
explicit transient HARD failure with `RateLimitConcurrencyException` provenance
(unchanged). The publication of the L2+ block makes at most four calls and three
reads and never throws `RateLimitConcurrencyException` for publication conflicts
after the request's K4 and K5 writes (DEC-029; actual persistence, malformed-state,
or backend failures still propagate, and held-save request commits remain governed
by DEC-050): when a publication conflict is still not resolved after the bounded
attempts, the decision of the written/overlaid state is returned with the cause
`k4_publication_deferred` and the block is left to the next successful publisher.

---

## 12. Admission Stage (DEC-022, DEC-023, DEC-024, DEC-026, DEC-033, DEC-034, DEC-035)

Active since 2026-10-20 for the policies that opt in: the official variant
`LoginProtectionAdmissionPolicy` (name `login_protection`, budget group `login`) chosen explicitly by
the Host, and custom policies that declare the capability. No default preset opts in. The builder
constructs the admission runtime with the package constants (`AdmissionBudgetsDTO::packageDefaults()`, DEC-035) when a registered policy
declares the capability, with `RateLimiterBuilder::withProvenPendingPermitLimit()` as the single optional Host-configured bound (`DEC-048`). The figures recorded in DEC-034 (for example the co-located office replay, legitimate refusals 26/61 and capped attacker reach 40 under sliding windows, against 21/61 and 72 under the fixed windows of DEC-025) are measured trade-offs of registered replays that the Owner accepted (#220). They are not production guarantees: the bounds a deployment gets are the package constants (plus the optional Host-configured proven pending-permit limit when set, `DEC-048`), and its own traffic can measure differently. For such a policy, while its fleet fence is open, the evaluation order of
§1 gains one stage:

1. identity resolution, then the **lane** (a verified v2 credential selects the proven lane `P`, anything
   else the unproven lane `U`; while the fleet fence is closed, `checkOnly` and permit-less outcomes run
   the path of a policy that did not opt in, whereas an explicit permit-bearing outcome of a healthy opted policy still settles through permit verification/claim under DEC-049);
2. the pipeline decides `ALLOW` or a block with the lane as a parameter (penalties read first);
3. **admission**, only on an allowed `checkOnly`: all-or-nothing reservation of the lane's scopes. A
   refusal is a non-persisted `SOFT_BLOCK` (`source_capacity`, `source_failure_cap`,
   `account_bucket`, `proof_capacity`, `new_device_cap`, `source_proof_failure_cap`, and—when
   `withProvenPendingPermitLimit()` is configured—`source_pending_permits`);
4. outcomes (constructed with the permit via `new RateLimitCommand(..., permit: $permit)`) atomically
   claim the permit before deadline `D = 30 s` (`G = 600 s` retention is for late/duplicate/conflict
   classification, not settlement; `DEC-049`), and on `accepted` proceed to the separate score pipeline
   (claim completion is independent of later score-save completion per `DEC-036`/`DEC-050`: on a
   `RequestAtomicStoreInterface` held save, a pre-commit rejection or abort leaves none of that save's
   held score writes saved while a lost commit reply leaves an unknown outcome and no rollback is promised
   for runtime Redis errors after writes begin — see `FAILURE_SEMANTICS.md` §4.5 — whereas on separately
   composed or direct/non-atomic stores an interruption during scoring can leave partial score effects; in
   either case a duplicate does not replay scoring). On `U` a failure enters the source's net failure set and a success leaves it and refunds the
   account bucket; on `P` a success refunds the proof counters, a failure enters the cross-account
   failure set (D8, which a success never reduces), and either outcome releases the proven pending-permit
   slot when configured (`DEC-048`). An outcome without an `accepted` claim scores nothing. An
   admission whose outcome never arrives is a tombstone and changes no bound: the Host that drops
   outcomes is held only by the bounds of a `pre` Host (DEC-023 A-2, a conditional Host duty for
   admitted permit-issuing pre-checks; the library does not compensate).

Changes of meaning for opted policies, and only for them:

* **K1 / K2 / K3 collective penalties are not written.** K2 stays an observation: its score is
  written, including the missing-fingerprint deltas; K2 churn and LOW dilution are not observed on
  this path (DEC-022 Decision 2 as amended at activation). On `P` the K1/K2/K3 blocks are not read
  and no K1/K2/K3 candidate is formed; on `U` blocks written before are read until they expire.
* **Observations of a refused pre-check.** A pre-check refused by the admission stage keeps the
  observations the pipeline wrote before that stage; the refusal itself writes no admission state,
  no score, budget, watcher or cycle.
* **Allowance and device watcher by family.** The known-device allowance counter, K5 device state,
  micro-cap and device Anti-Equilibrium watcher are kept per lane (`known_device_allowance_p`,
  `K5p`, `k5p`, `anti_equilibrium_device_p` on `P`; the unsuffixed state on `U`).
* **A known device on `U` is bounded by the account bucket only.** No account-scoped candidate
  persists on `U`; the known-device allowance and K4 overflow enforce nothing there (declared cost
  of DEC-034 5.1 and DEC-026).
* **K4P.** The account key on `P` is a separate key from K4 (rule A: account-wide, not cleared at a
  password change); cycles, pauses and DEC-007 lifecycles of K4 and K4P are independent.
* **Source capacity.** An IP prefix stays an advisory key for identity; as a **source capacity
  ceiling for unproven traffic only** it may refuse (the amendment of §10 and of `KEY_STRATEGY.md`
  §2 under DEC-022). The source is an IPv4 address or an IPv6 `/64`; a `/48` holder has 65,536 such
  sources (the hierarchy is `UNPROVEN`).
* Degraded mode and `FAIL_OPEN` run no admission stage (`FAILURE_SEMANTICS.md` §4.5).

