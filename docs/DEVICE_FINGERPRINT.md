# Device Fingerprint — Official Specification

**Package:** maatify/php-rate-limiter
**Namespace:** `Maatify\RateLimiter`
**Status:** LOCKED — Behavioral & Privacy Contract

This document defines the **Device Fingerprint system** used by the Rate Limiter.
It specifies how device identity is derived, normalized, hashed, bounded, and evaluated.

The Device Fingerprint is designed to be:

* Privacy-respecting
* Deterministic
* Storage-agnostic
* Resistant to trivial, synthetic, and replay-based evasion
* Suitable for security decisions (not tracking, not identity)

---

## 1. Purpose

The Device Fingerprint exists to support:

* Rate limiting decisions
* Attack correlation
* Distributed and multi-device attack detection
* Reduction of false positives caused by IP-only checks
* Fair enforcement in shared IP environments

It is **not** intended for:

* User tracking
* Cross-site identification
* Advertising or analytics
* Acting as an authentication factor
* Acting as proof of device ownership

---

## 2. Core Principles (Non-Negotiable)

* Raw headers MUST NOT be stored
* Raw fingerprint components MUST NOT be persisted
* Only hashed fingerprints may be stored or logged
* Fingerprints are probabilistic risk signals, not identities
* Fingerprints MAY change naturally
* Absence of fingerprint data is a security signal, not a fault
* Fingerprints MUST be bounded to prevent storage abuse
* Fingerprints MUST NOT be treated as trusted identifiers
* Account-level signals always override device-level signals
* Passive-only fingerprints MUST NOT be used to trigger global DeviceFP blocks
* “Previously verified for this account” is a **host-proven fact**, never a
  fingerprint-derived inference; fingerprint presence does not equal verified provenance

---

## 3. Fingerprint Levels

The system defines **three fingerprint levels**.
Levels increase confidence but NEVER replace account-level protection.

### 3.1 Level 1 — Passive Fingerprint (Mandatory)

**Source:** Backend-only
**Availability:** Always available

#### Inputs (Normalized)

* User-Agent (major version only)
* Accept-Language (normalized and ordered)
* Platform / OS hints
* HTTP/TLS-level hints (if available)

These are permitted low-entropy passive signal categories, not mandatory inputs
to the default resolver. The default `DeviceIdentityResolver` is intentionally
minimal and deterministic: it consumes the explicit user agent supplied in the
context and does not inspect `RateLimitContextDTO::$headers` or harvest
Accept-Language, platform, HTTP, or TLS material automatically. A custom
`DeviceIdentityResolverInterface` may use allowed low-entropy passive inputs
explicitly supplied by its host, while remaining within this privacy contract.

#### Output

* `passive_fingerprint` (hashed)

#### Properties

* Requires no client-side code
* Available on first request
* Lowest confidence
* Baseline signal only
* MUST NOT be used alone for blocking decisions
* MUST NOT be used for `HARD_BLOCK(DeviceFP)` decisions (see `DECISION_MATRIX.md` 5.3)

---

### 3.2 Level 2 — Client-Assisted Fingerprint (Optional)

**Source:** Minimal client-provided hints
**Availability:** Optional

#### Client Inputs

* Timezone offset (bucketed)
* Screen resolution (bucketed)
* Platform hint
* Browser major version
* Client-generated random ID (local storage)

#### Mandatory Constraints

* Inputs MUST be normalized
* High-entropy fingerprinting (canvas, audio, WebGL, fonts) is FORBIDDEN
* Client ID MUST be random, opaque, and non-derivable
* Client ID MUST NOT be treated as stable identity
* Absence MUST NOT block alone

`clientFingerprint` is a Host-provided, already-normalized/bucketed collection
of low-entropy hints. The package does not collect browser data or invent a
timezone, screen, platform, JavaScript, canvas, audio, WebGL, or font schema.
The default resolver owns only deterministic canonical serialization and HMAC
derivation.

#### Output

* `client_fingerprint` (hashed)

#### Properties

* Medium confidence
* Improves differentiation under NAT/VPN only while its values stay stable per client: values
  that vary per request on one IP prefix + UA count toward the churn rule (see
  `DECISION_MATRIX.md` 5.3 and the "Identity inputs" section of `guides/USAGE_GUIDE.md`)
* Fully optional
* Absence increases suspicion weight only

---

### 3.3 Level 3 — Session-Bound Device Identifier (Optional)

**Source:** Server-generated
**Availability:** Post-authentication only

#### Behavior

* Server generates a cryptographically random identifier
* Identifier is:

  * Bound to authenticated AccountID
  * Stored in an HttpOnly, Secure cookie
* **Current-session trust** requires both a non-empty `sessionDeviceId` and the
  host-provided `isSessionTrusted = true`. A request without a valid session
  device identifier is **not** a trusted session device, even when penalties or
  other enforcement history exist from earlier requests.
* **Persistent enforcement history** survives session-identifier rotation or
  loss. Rotation or loss MUST NOT reset account-level penalties, counters,
  scores, blocks, or other rate-limit history.
* **Previously verified for account** remains a separate host-provided fact. It
  is not inferred from a session identifier, is not automatically cleared by
  loss of that identifier, and does not make the current request
  `isTrustedSession = true`.

#### Output

* `session_device_id` (hashed)

#### Properties

* Highest confidence
* Account-scoped
* Advisory only
* NOT proof of device ownership

**Client instance id (admission layer).** `RateLimitContextDTO::$clientInstanceId` is a
separate input from this session-bound identifier. It is an untrusted continuity hint: it does not
establish trust, is not part of the trusted-session definition and is ignored by every policy that
did not opt into `ADMISSION_RESERVATION`.

---

## 4. Device Identity Resolution

All fingerprint levels are combined into a single resolved identity.

### 4.1 DeviceIdentity Components

* Passive fingerprint (mandatory)
* Client fingerprint (optional)
* Session device identifier (optional)
* Client instance identifier (optional untrusted continuity hint for admission K5 material; never raises confidence or trust)
* Confidence level (derived)
* Stability/churn signal (`churnDetected`, default `false`)

The default resolver (`DeviceIdentityResolver`) is stateless and performs no
Host trust verification on its own. It always returns `churnDetected = false`
and does not infer cross-request churn from headers or local history; churn
state remains the responsibility of runtime correlation paths or an explicitly
stateful custom resolver, while `isSessionTrusted` and
`isDevicePreviouslyVerifiedForAccount` remain Host-proven inputs.

### 4.2 Confidence Levels

| Signals Present            | Confidence |
| -------------------------- | ---------- |
| Passive only               | LOW        |
| Passive + Client           | MEDIUM     |
| Passive + trusted Session  | HIGH       |
| Passive + Client + trusted Session | HIGH       |

The trusted session identifier is sufficient for `HIGH`; client-assisted hints
are optional. `isSessionTrusted = true` without a non-empty
`sessionDeviceId` does not create a trusted session. The host remains
responsible for proving that a supplied session identifier is server-issued and
bound to the correct account.

**Rule:**
Confidence affects **scoring weight** and certain correlation enforcement constraints; never authorization.

**The instance id never raises confidence.** For an opted policy the resolver adds the id as a
device component (hashed `"id1|" + id` by the current and previous generation, no user agent and no
`clientFingerprint` in the material); it selects the K5 material and nothing else. Confidence is
computed from the other components exactly as before.

---

### 4.3 Previously Verified for Account (Known Device)

“Known device” and “previously verified device” are **account-scoped** facts, not
fingerprint-presence facts.

* A **trusted session device** is known/verified because it already requires a proven
  association with the `AccountID` (§3.3; `DECISION_MATRIX.md` §0).
* A **previously verified device for this account** (known K5) is a device for which the
  host proves a prior verified association with that `AccountID`, independently of any
  active trusted session (e.g. verified via out-of-band token, a prior successful
  authenticated session, or account settings).

The **public context/device-identity contracts represent** the second case via a
**host-provided signal** carried on `RateLimitContextDTO` and `DeviceIdentityDTO` and
propagated through `DeviceIdentityResolver`:

```
isDevicePreviouslyVerifiedForAccount   // default: false
```

Resolved known-device semantic (owned here, consumed by `DECISION_MATRIX.md` §0):

```
isKnownForAccount = isTrustedSession OR isDevicePreviouslyVerifiedForAccount
```

Rules:

* The **host** is the only authority for proving a previous verified association; the
  RateLimiter performs no independent verification and no inference from `K5` presence,
  `DeviceConfidence = HIGH`, or external storage.
* A previously-verified signal does **not** create a trusted session and does **not**
  raise confidence on its own; `isTrustedSession` and
  `isDevicePreviouslyVerifiedForAccount` are independent contracts.
* The existence of a `K5` counter in RateLimiter storage **does not, by itself**, mean the
  device was previously verified. `K5` presence is a risk-history signal (`§9`), not proof
  of device ownership.
* `DeviceConfidence = HIGH` alone is **not** a substitute for “previously verified”: HIGH
  confidence describes signal strength, not a verified account association.

**On an opted policy, `isDevicePreviouslyVerifiedForAccount` never selects a lane.** The proven
lane is entered only through a verified admission credential. On the unproven lane a known device
is bounded by the account bucket only (DEC-034 5.1).

---

## 5. Fingerprint Hashing

All fingerprints MUST be hashed using a keyed hash (HMAC).

### Hashing Rules

* Plain hashes are forbidden
* Secrets MUST be server-side only
* Hashes MUST be module-scoped
* Hash output MUST be deterministic
* Hash rotation MUST preserve enforcement continuity
* Fingerprint hashes MUST NOT be reused outside RateLimiter

---

### 5.1 Fingerprint-Secret Rotation — Dual-Fingerprint Rotation Contract

The implemented identity layer resolves the fingerprint component of the **current** and of at
most one **previous** generation:

```
fingerprintHash         = HMAC(normalized raw device identity, current fingerprint secret)
previousFingerprintHash = HMAC(normalized raw device identity, previous fingerprint secret)  // when configured
```

Current identity-layer shape:

* `FingerprintHasher` owns a single secret per instance.
* `DeviceIdentityResolver` holds a current hasher plus an optional previous hasher.
* `DeviceIdentityDTO` carries `fingerprintHash`, the nullable `previousFingerprintHash`
  (`null` when no previous hasher is configured), and the subsequent optional
  instance-id hashes `deviceIdHash` (populated whenever `clientInstanceId` is
  present, i.e. non-null and non-empty, independently of whether a previous hasher
  is configured; `null` when absent) and `previousDeviceIdHash` (populated only
  when `clientInstanceId` is present and a previous hasher is configured; `null`
  otherwise).

When the Fingerprint HMAC secret is rotated, **effective derived identity**—not configured secret
byte inequality—determines whether Current and Previous differ:

```
deviceFp_current  = HMAC(rawIdentity, currentFingerprintSecret)
deviceFp_previous = HMAC(rawIdentity, previousFingerprintSecret)
```

Distinct configured secret strings can still be HMAC-equivalent (for example NUL-padded short
keys or a >64-byte key versus its SHA-256 digest, producing the same hash without a
cryptographic collision), in which case existing alias handling applies; conversely, equal
secrets can still yield distinct identities when the normalized raw identity differs under the
existing HMAC-SHA256 cryptographic assumptions (not as an unconditional guarantee). The Host
owns supplying genuinely distinct secrets for rotation, and for distinct effective secrets
`deviceFp_current != deviceFp_previous` in general. This section fixes the **identity-layer
contract** that keeps historical enforcement readable across that rotation.

`fingerprintHash` is the **current-generation** fingerprint component;
`previousFingerprintHash` is the **previous-generation** fingerprint component. The outer key
secret and the fingerprint secret are independently rotatable components, but runtime
continuity is represented as **one coordinated current generation and at most one previous
generation** — never as independent Cartesian combinations of outer-secret and fingerprint
versions. The rotation-generation invariant is locked in §5.1.6.

Implementation status:

```
Dual-fingerprint architecture                          = locked
DeviceIdentityDTO.previousFingerprintHash              = implemented
Default resolver optional previous hasher              = implemented
K3/K5 persistent two-generation pipeline integration  = implemented
K5 micro-cap two-generation migration                  = implemented
Bounded correlation/ephemeral rotation                 = implemented
```

#### 5.1.1 Public Identity Contract

The pipeline MUST NOT rebuild the raw fingerprint or re-hash device material itself. The
normalized raw identity remains owned by `DeviceIdentityResolver` only.

Locked public identity contract:

```
fingerprintHash          // current-generation fingerprint component
previousFingerprintHash  // previous-generation fingerprint component, nullable
deviceIdHash             // optional current-generation instance-id hash, nullable
previousDeviceIdHash     // optional previous-generation instance-id hash, nullable
```

`previousFingerprintHash` is an **additive optional field on `DeviceIdentityDTO`**
(followed by the optional instance-id fields `deviceIdHash` and `previousDeviceIdHash`)
representing the **previous-generation fingerprint component**:

```
public ?string $previousFingerprintHash = null
public ?string $deviceIdHash = null
public ?string $previousDeviceIdHash = null
```

It MUST NOT change the meaning of the existing `fingerprintHash`. It does not stand alone: it
is consumed as one member of the previous generation (`docs/KEY_STRATEGY.md` §4.3.3), paired
with the previous-generation outer secret (`previousKeySecret ?? currentKeySecret`) — never
recombined across generations.

**Instance-id component (admission layer).** `DeviceIdentityDTO` also carries the optional
`deviceIdHash` and `previousDeviceIdHash`: the resolver hashes `"id1|" + clientInstanceId` once by
the current and (when configured) the previous hasher, exactly like the fingerprint. The id is an
untrusted continuity hint: the component **never raises `confidence`** and never sets
`isTrustedSession` or `isDevicePreviouslyVerifiedForAccount`. Only an evaluation call that carries
an admission lane (passed for an opted policy such as `LoginProtectionAdmissionPolicy` while its
fleet fence is open, or for explicit valid permit settlement under `DEC-049` D7 even when the fence
is closed) consumes it, and only for the K5 family (K5 score, K5 micro-cap, device Anti-Equilibrium watcher):
the pipeline **selects** `deviceIdHash` when present and `fingerprintHash` otherwise, and never
re-hashes either. The previous generation of the id material is the same material hashed by the
previous hasher and keyed by the previous outer secret; a device that starts sending an id changes
its K5 material and therefore restarts its K5 (a one-time cost declared by DEC-026; no
transition window reads the fingerprint-derived key). `FingerprintHasher` is unchanged. A call without a lane ignores the id entirely.

#### 5.1.2 Resolver Responsibility

`DeviceIdentityResolverInterface::resolve(RateLimitContextDTO $context): DeviceIdentityDTO`
remains unchanged. The default resolver builds the normalized raw identity **exactly once**:

```
v2|normalizedUa|normalizedClientFp|sessionDeviceId
```

then hashes the **same identity twice**:

```
fingerprintHash         = currentHasher(rawIdentity)
previousFingerprintHash = previousHasher(rawIdentity)   // only when configured
```

The default resolver constructor is additive:

```
new DeviceIdentityResolver(
    FingerprintHasher $currentHasher,
    ?FingerprintHasher $previousHasher = null
)
```

The old single-hasher constructor remains valid.

Rules:

* There MUST be no normalization difference between the two hashes; normalization is
  identical for the current and the previous version.
* `normalizedClientFp` uses deterministic JSON serialization: associative-map keys are
  sorted lexicographically at every depth and encoded as JSON objects, list order is
  preserved, and scalar/null types are preserved. This preserves map/list structural
  identity. A null or empty client payload is omitted from the identity.
* A non-serializable client payload MUST raise a package-owned exception. It MUST NOT
  become an empty string or silently downgrade `MEDIUM` confidence to `LOW`.
* `FingerprintHasher` stays single-secret: each instance is responsible for exactly one
  secret. The resolver applies both hashers to the same normalized raw identity.
* Raw fingerprint material MUST NOT leave the resolver, MUST NOT be stored, MUST NOT be
  logged, and MUST NOT appear in `DeviceIdentityDTO`.

#### 5.1.3 Host Responsibility During Fingerprint-Secret Rotation

If the host rotates the Fingerprint HMAC secret itself, the host/default resolver MUST
provide the previous fingerprint hasher — and therefore `previousFingerprintHash` — during
the rotation window. The library does not guess whether the host rotated the fingerprint
secret or not.

If the host does not rotate the fingerprint secret, `previousFingerprintHash = null` is the
expected value, and the previous generation reuses the current fingerprint component as a
compatibility behavior (`docs/KEY_STRATEGY.md` §4.3.3). `previousFingerprintHash` exists only
to represent the fingerprint component of a genuinely previous generation.

#### 5.1.4 Trust & Confidence Independence

Adding `previousFingerprintHash` MUST NOT change any of:

```
confidence
isTrustedSession
isDevicePreviouslyVerifiedForAccount
isKnownForAccount
```

`previousFingerprintHash` MUST NOT be interpreted as a trusted device or a known device. It
is only a **rotation-compatibility alias** for the same resolved device material.

#### 5.1.5 Correlation / Ephemeral Boundary

`fingerprintHash` is used by `EphemeralBucket`, churn distinct sets, dilution keys, and
new-device/flood correlation state through opaque, domain-separated package references.
Raw account identifiers, IP values, correlation subjects, and fingerprint values MUST NOT
cross a correlation-store member or key boundary.

The bounded correlation contract is additive and preserves the unchanged
`CorrelationStoreInterface`:

* `BoundedCorrelationStoreInterface::addDistinctBounded()` admits a duplicate without
  mutation, admits a new member only below the fixed cap, and returns
  `BoundedDistinctResultDTO(count, accepted)`.
* `BoundedCorrelationRotationStoreInterface::addDistinctBoundedAcrossRotation()` writes
  only current-generation state, reads previous state without mutation, and uses a
  current-secret bridge for new logical members.
* The current and bridge TTLs are fixed and the bridge TTL cannot exceed the remaining
  previous-generation TTL. A missing capability, invalid TTL, invalid cap, missing previous
  TTL, over-cap state, or corrupt overlap fails explicitly; there is no unbounded fallback.
* The device-cap window is 900 seconds, with a maximum of 10 distinct members per
  account+IP scope (anchored by K4 and K1 when an account is present) and 50 distinct
  IP-scope members. Rejected new members do not grow the set.

The pipeline constructs one real current generation and at most one previous generation
(using instance-id material for K5 on lane-bearing admission calls when present, §5.1).
When a device fingerprint is present and the request is not on admission lane `P`, the
pipeline runs `EphemeralBucket::check()` before score evaluation—a mutating bounded
observation of the IP scope and, when an account is present, the optional account+IP
scope (derived by the pipeline from both K4 and K1 anchors; `EphemeralBucket` itself
consumes opaque caller-supplied scopes, using `RedisFullCapabilityStore::addDeviceCapPairAt()`
only for non-rotating two-scope Redis calls with a caller clock, and separate bounded
operations otherwise; omitting the account+IP scope reports `accountDeviceCount = 0`).
Admission lane `P` and fingerprint-less requests skip device-cap observation entirely. Ephemeral mode is a routing classification
(not an independent enforcement decision or a synthetic persistent identity): it removes
K3/K5 from normal scoring writes while keeping real enforcement keys, never creates a
synthetic overflow key or separate overflow TTL, does not erase applicable active blocks,
continues K4/flood handling, and leaves bounded churn correlation available when collective
correlation applies. In ephemeral mode, per-fingerprint dilution state and confirmation are
not created.

#### 5.1.6 Rotation-Generation Invariant (No Overlapping Generations)

The architecture supports only a **current generation plus at most one previous generation**.
The following invariant is locked:

```
A second secret rotation affecting either component MUST NOT begin
while an earlier previous generation still needs enforcement continuity.
```

* A new rotation (outer key secret, fingerprint secret, or both) MUST NOT begin until the
  previous-generation enforcement window has ended or the required state has been migrated or
  expired according to its contract.
* This prevents more than one historical cumulative state — in particular for the K5
  micro-cap, whose cumulative budget state cannot be merged safely across multiple
  generations (never `max(v1, v2)`; `docs/KEY_STRATEGY.md` §4.3.1 / §4.5.2).
* Overlapping or multi-generation rotation is outside the supported model.

**K5-material migration is a generation event (admission layer).** The step from the
fingerprint material to the instance-id material changes the K5 key of a device (a one-time K5
restart for that device). It must not start while a fingerprint-secret or outer-secret rotation still
needs its previous generation, and a rotation must not start during it: the pipeline would otherwise
read the Cartesian combination (old material by old secret, new material by old secret, new material
by new secret) that this section forbids. The old material is never `max()`-combined with the new.

---

## 6. Normalization Rules

To ensure stability and collision resistance:

* UA normalized to major version only
* Languages normalized, ordered, and truncated
* Screen resolution bucketed coarsely
* Platform identifiers canonicalized
* Missing values normalized explicitly (never omitted)
* Normalization rules MUST be versioned

The default resolver's canonical user-agent output is one of:

```text
chrome/<major>
firefox/<major>
edge/<major>
opera/<major>
safari/<major>
other/0
```

Opera and Edge tokens are matched before Chrome; Safari uses the browser
`Version/<major>` token and never its `Safari/<build>` token. Unknown user agents
use `other/0` and never retain a raw substring.

---

## 7. Churn, Evasion & Flood Protection

### 7.1 Churn Detection (Mandatory)

The system MUST detect:

* Rapid fingerprint changes under same IP + UA
* Fingerprint disappearance after prior presence
* Excessive “first-seen” fingerprints on auth endpoints
* Same fingerprint reused across many IP prefixes
* Oscillation between present/missing fingerprints

---

### 7.2 Mandatory Responses

Detected churn or evasion MUST trigger:

* Increased scoring weight
* Accelerated escalation
* Correlation-based enforcement

Churn MUST NOT create unlimited keys.

---

### 7.3 New Device Flood Guard (Mandatory) — Ephemeral Bucket Contract

To prevent storage exhaustion and account poisoning:

* Hard caps MUST exist on:

  * New fingerprints per (AccountID, IP prefix) scope (anchored by K4 and K1 when an account is present)
  * New fingerprints per IP prefix
* Caps MUST be time-windowed and bounded
* After cap is exceeded:

  * DO NOT create new fingerprint keys
* Route attempts to an **ephemeral device bucket**

#### 7.3.1 Ephemeral Routing Properties (LOCKED)

Ephemeral routing MUST:

* Be driven by the fixed 900-second bounded device-cap observation (10 distinct members per
  account+IP scope anchored by K4 and K1 when an account is present, 50 per IP scope) on
  eligible requests (a fingerprint is present and the call is not on admission lane `P`),
  with no synthetic overflow key or separate overflow TTL
* NOT inherit historical **penalties**
* NOT create persistent device identities / keys (it is a routing classification, not an
  independent enforcement decision)
* Continue to accumulate **K4 (Account)** scoring and budget signals where applicable
* Escalate **correlation signals** only (bounded sets/counters) where applicable
* Use the real current/previous generation tuple when rotation is configured
* Reject new members atomically at the cap; a known member remains admitted
* Never use raw account, IP, correlation, or fingerprint values at the store boundary

#### 7.3.2 Critical Safety Invariants (Anti “Ephemeral Ghost”)

Ephemeral routing MUST NOT be a bypass:

1. **Applicable active blocks are checked first in normal pipeline evaluation**
  * During normal pipeline evaluation, pre-attempt hard-block checks on the applicable real
    enforcement keys (`EvaluationPipeline::checkActiveBlocks()`, respecting typed policy,
    trust, and lane exclusions: `API_OVERUSE` checks K1/K2/K3 only, `TRUSTED_AUTHENTICATION`
    skips K1 for trusted sessions, and admission lane `P` skips collective K1/K2/K3) MUST run
    **before** deciding to route to ephemeral mode.
  * If a request presents a DeviceFP (or lane-bearing K5 material) that is already under an
    applicable active `HARD_BLOCK` (K3/K5), that block MUST apply.
  * This invariant governs normal pipeline evaluation; degraded/fail-closed/guard paths in
    `RateLimiterEngine` may short-circuit before normal store reads when the backend is
    unavailable rather than promising shared-store block reads during an outage.

2. **Ephemeral routing cannot “erase” an applicable block**
  * Ephemeral mode avoids creating new K3/K5 score writes, but MUST still respect existing
    applicable active block state in normal pipeline evaluation.

3. **Ephemeral routing is scoped**
  * Ephemeral routing applies to the current request's evaluation context (and its bounded
    per-IP / optional per-account cap observations); it MUST NOT become a global synthetic
    “unknown device” key or identity.

---

## 8. Replay, Pollution & Impersonation Resistance

* Fingerprints MUST NOT be treated as secrets
* Replay MUST NOT grant trust or stability
* Captured fingerprints MUST NOT allow impersonation
* Fingerprint dilution MUST NOT permanently block legitimate users
* Account-level signals MUST dominate all outcomes

Device fingerprints accelerate suspicion; they do not define guilt.

---

## 9. Usage in Rate Limiting

Device fingerprints are used to construct:

* `IP_PREFIX + DeviceFP` (K3)
* `AccountID + DeviceFP` (K5; on lane-bearing admission calls, K5 uses the device's
  client-instance id material when present, falling back to `DeviceFP`, §5.1 / DEC-026)

Rules:

* Device-aware keys are preferred over IP-only
* Device-only enforcement MUST NOT override account protection
* Device trust MUST decay naturally
* Absence is less severe than inconsistency
* `K5` presence alone does NOT mean the device was previously verified for the account
  (§4.3); only the host can prove a verified association
* Passive-only fingerprints cannot trigger `HARD_BLOCK(DeviceFP)` (see `DECISION_MATRIX.md` 5.3)

---

## 10. Privacy & Compliance Guarantees

This system guarantees:

* No raw fingerprint inputs stored
* No cross-context or cross-module tracking
* No permanent identifiers
* Mandatory TTL on all fingerprint data
* Privacy-by-design compliance

Frequency analysis MUST NOT be used for identity inference.

---

## 11. Stability & Versioning

* Fingerprint algorithms are versioned
* Any change requires:

  * Version bump
  * Migration strategy
  * Changelog entry
* Published old versions MUST remain readable during transition

---

**This document is authoritative.
Any deviation requires explicit versioning and security approval.**
