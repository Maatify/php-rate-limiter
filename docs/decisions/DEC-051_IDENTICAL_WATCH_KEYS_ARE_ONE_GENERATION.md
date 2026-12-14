# DEC-051 — Identical WATCH Keys Are One Generation

## Decision ID

`DEC-051`

## Status

`ACTIVE` — Owner-approved design A for F-G4-14. Implementation and integration remain subject to Fresh Full Direct Technical Lead Re-Review and separate merge authorization.

## Date

2026-11-29

## Decision Authority

**Project Owner**, explicitly approving in the execution chat: “اعتمد التصميم A، وابدأ تنفيذ F-G4-14 بالنطاق وشروط القبول المذكورة في التعليق، مع توثيق DEC-051 في نفس الـPR. توقّف عند Fresh Full Direct Technical Lead Re-Review دون دمج.” This approves [the Lead's proposed design A](https://github.com/Maatify/php-rate-limiter/issues/281#issuecomment-7247312223); that linked proposal alone was not execution authority. The approval and this record precede the implementation in the same bounded change.

## Scope / Concern

The identity semantics of the public WATCH rotation operation and its caller-time mirror, including custom implementations of the correlation rotation contracts. No public signature, key derivation, DISTINCT/bridge topology, clock authority, ownership, retry or failure policy changes.

## Context

When Current and Previous have identical logical key bytes, there is only one WATCH generation. The pipeline already routes that case to ordinary WATCH. The direct Redis rotation operation previously read the same counter twice: an active value of 1 became 2 but returned 3; self-addition could also reject an increment that fits the caller's native integer range. The reference store repeated the self-addition. These source findings are the reason for this decision; actual regression evidence belongs to the implementation PR.

## Decision

1. Strict byte equality (`$currentKey === $previousKey`) means one generation. `incrementWatchFlagAcrossRotation(k,k,ttl)` is exactly one ordinary `incrementWatchFlag(k,ttl)`. The caller-time mirror is one `incrementWatchFlagAt(k,ttl,now)`, preserving the supplied time.
2. The ordinary operation owns validation, mutation, native result bounds, fixed initial TTL, ACL provenance and failure semantics. Do not sum the counter with itself, create an extra key or bridge, or refresh active state. Do not duplicate the ordinary Lua logic. The existing wrapper reads the Host clock once; a caller-time call does not read it.
3. Different logical bytes retain the existing rotation contract: Current writable, active Previous read-only, and the result is Current after increment plus active Previous. Missing capability or a backend error never permits current-only fallback for a distinct Previous. Equality uses no trimming, case folding, numeric coercion, prefix comparison or hypothetical digest-collision policy; `01` and `1` are different keys.
4. Reference implementations follow the same ordinary-operation delegation. A recording fixture records one mutation, rather than recording rotation and then the delegated ordinary increment a second time. Delegating adapters need no separate alias algorithm.
5. Request overlay/save and ownership compose exactly as for ordinary WATCH. DEC-040/041/044/050 remain binding. Direct ACL preflight and the bounded expiry-cleanup/provenance rules remain the ordinary path's; this decision adds no rollback guarantee for other runtime errors.

## Rationale and Alternatives

Delegation applies the pipeline's one-generation semantics at the public storage boundary without copying validation, TTL or ACL logic. Rejecting equal keys would reject a valid state handled by the pipeline and make consumers reproduce branching. Changing only arithmetic or only dispatch would leave another boundary inconsistent.

## Consequences and Current Owners

`CorrelationRotationStoreInterface` and `CallerTimeCorrelationRotationStoreInterface` own the public contract; `RedisFullCapabilityStore` owns official Redis execution. `docs/KEY_STRATEGY.md` §4.3.4, `docs/guides/USAGE_GUIDE.md` and `docs/FAILURE_SEMANTICS.md` describe it. Stateful/recording reference fixtures and F14 regression tests protect the boundary. Custom adapters must implement the same identity semantics. There is no migration, compatibility layer, key deletion, DISTINCT redesign or pipeline change.

## Relationship to Existing Decisions

DEC-016/017 and `CallerTimeMilliseconds` retain their clock and native-domain contracts; DEC-040 retains ownership; DEC-041/042/044/050 retain request save, direct expiry provenance and error precedence; DEC-046 retains key framing. None is superseded or rewritten.

## Supersedes

None.

## Superseded By

None.
