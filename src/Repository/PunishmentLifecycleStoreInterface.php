<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Repository;

use Maatify\RateLimiter\DTO\GenerationBoundScoreMutationDTO;
use Maatify\RateLimiter\DTO\GenerationBoundScoreStateDTO;
use Maatify\RateLimiter\DTO\PunishmentLifecycleTransitionDTO;

/**
 * Atomic storage capability for the generation-bound authentication K4 lifecycle.
 *
 * Implementations select Current physically first and then apply logical
 * expiry: reads and mutations consult Previous as a read-only fallback only
 * when Current has no physically live record (absent or with no remaining
 * physical lifetime), while a persistent Current missing its required physical
 * deadline fails explicitly. Legacy state with an absent `generation` field
 * remains readable and is upgraded on its first real mutation without
 * resetting its score or remaining TTL; a present-empty or non-positive
 * `generation` field is malformed persisted state, not legacy state. Generated
 * state must carry authoritative expiry. Mutation methods use optimistic state
 * identity: a stale snapshot returns an unapplied result, whereas structurally
 * malformed persisted state raises an explicit non-backend failure (in the
 * official Redis adapter, if the Host `RedisCommandExecutorInterface` throws a
 * native exception for a Lua `redis.error_reply(...)`, that thrown exception
 * propagates unchanged under DEC-018, whereas if the executor returns a bare
 * `false` or any other malformed raw reply on these command-specific paths,
 * the adapter decoder rejects it with a non-backend `RateLimiterException`)
 * — both distinct from known operational `BackendFailureException` outages
 * (neither proves storage rollback or that the original native server error
 * text is available, and inside held-request transactions outward precedence
 * follows DEC-050). Lifecycle publication atomically couples the hard block,
 * cycle/pause accounting, and generation evidence; the later public claim
 * writes only an independent Current-only one-shot marker (not deleted on
 * success), while also inspecting any retained Previous-generation marker
 * read-only when Previous is the selected score source so a consumed lifecycle
 * identity cannot be claimed again across one outer-secret rotation.
 */
interface PunishmentLifecycleStoreInterface extends HardBlockCycleStoreInterface
{
    /**
     * Reads one coherent current/previous K4 snapshot without mutating state.
     *
     * Source selection is physical Current first, followed by logical expiry
     * judgement on that selected source: Previous is consulted as a read-only
     * fallback only when Current has no physically live record (absent or with
     * no remaining physical lifetime; a persistent Current without a required
     * physical deadline fails explicitly). If Current is physically live and
     * structurally valid in its core/generation/expiry fields but logically
     * expired, the read returns `null` without falling back to Previous. `null`
     * represents absence of live state on the selected source; it is never used
     * to signal a storage problem.
     *
     * A malformed core score field (an unparsable or non-integer `value` or
     * `updatedAt`) or a persisted record missing its required physical
     * deadline is an explicit failure. A stored generation that is present
     * but not a positive integer is an explicit failure; a generated score
     * additionally requires an authoritative `expiresAt`, and a missing,
     * non-integer, non-positive, or before-`updatedAt` expiry is an explicit
     * failure (a difference between a live record's finite physical lifetime
     * and its logical `expiresAt` is not itself corruption). Once the selected
     * source passes physical liveness and logical expiry checks, lifecycle
     * evidence is inspected and must be either wholly absent or a complete,
     * structurally valid tuple; a partial or otherwise malformed tuple is an
     * explicit failure, and so is complete, structurally valid evidence
     * attached to a generation-less (legacy) score — that combination is
     * impossible persisted state, not hidden evidence. None of this is
     * confused with an ordinary, structurally valid but stale, expired,
     * mismatched, or block-suppressed evidence tuple, which is simply omitted
     * from the returned snapshot rather than raising a failure.
     *
     * @return ?GenerationBoundScoreStateDTO Snapshot from physically live
     * Current (or read-only Previous only when Current has no physically live
     * record), or null when the selected source has no live state.
     */
    public function readGenerationBoundScoreState(string $currentKey, ?string $previousKey): ?GenerationBoundScoreStateDTO;

    /**
     * Applies one score mutation fenced by the supplied snapshot.
     *
     * A null expected state means create-from-empty and conflicts are reported
     * by an unapplied DTO. Applied mutations write only current state, advance
     * the generation, preserve legacy remaining TTL, and return the new state.
     *
     * The source is chosen as `readGenerationBoundScoreState()` chooses it
     * (#185, F-185-09): Previous only when Current has no physically live
     * record (absent or with no remaining physical lifetime), and a source
     * only while its logical `expiresAt` is ahead of the caller's time.
     * A structurally valid source that is logically expired is absent: a null
     * expected state then creates generation 1 on Current — over a Current
     * still physically present, without deleting it and without looking at
     * Previous, dropping its lifecycle evidence and claim marker — and leaves
     * Previous untouched.
     *
     * An ordinary stale optimistic snapshot — the observed state no longer
     * matches `$expectedState` — is reported as `applied=false`, never an
     * exception. That is distinct from structurally malformed persisted
     * state, which always raises an exception regardless of whether it
     * happens to also be stale: a persisted record missing its required
     * physical deadline, a malformed core field (`value`/`updatedAt`), a
     * stored generation that is present but not a positive integer, a
     * malformed, missing, or before-`updatedAt` generated-score expiry (a
     * difference between a live record's finite physical lifetime and its
     * logical `expiresAt` is not itself corruption), a malformed lifecycle
     * evidence tuple, and a generation-less (legacy) score carrying complete
     * lifecycle evidence are all explicit failures, not conflicts.
     *
     * @return GenerationBoundScoreMutationDTO Applied state or an optimistic
     * concurrency miss; structurally malformed persisted state raises an
     * exception instead.
     */
    public function mutateGenerationBoundScore(
        string $currentKey,
        ?string $previousKey,
        ?GenerationBoundScoreStateDTO $expectedState,
        int $ttlSeconds,
        int $newValue,
    ): GenerationBoundScoreMutationDTO;

    /**
     * Atomically publishes a hard block with DEC-003 cycle/pause accounting
     * and generation-bound post-punishment evidence.
     *
     * Publication requires a Current generated score as its source; Previous
     * is historical, read-only input and is never itself a publishable
     * source. `$expectedGeneration` must be a positive integer, `$level`
     * must be L2 or higher, and `$durationSeconds`, `$cycleWindowSeconds`,
     * `$cycleThreshold`, `$pauseSeconds`, and `$pauseHistoryRetentionSeconds`
     * must all be positive; any violation is an explicit contract-precondition
     * failure before any storage access.
     *
     * Source-race semantics: structural validation of the persisted state
     * always runs before any optimistic comparison. When Current is present
     * and structurally valid, a stored generation that simply does not match
     * `$expectedGeneration` is an ordinary, non-exceptional unapplied
     * conflict — never a backend-health or corruption failure — and writes
     * no partial state. When Current is absent, the absence of any live
     * source, and a structurally valid Previous (generated or legacy) alike,
     * are the same ordinary unapplied conflict: Previous being read-only
     * history rather than a publishable source is not itself a programming
     * failure, and Previous is left untouched either way. Only structurally
     * malformed persisted state is an explicit failure rather than a
     * conflict: a Current record persisted without a required physical
     * deadline; a stored Current generation that is missing, non-integer, or
     * not a positive integer; a malformed core score field; a malformed,
     * non-positive, or before-`updatedAt` expiry (a difference between a live
     * record's finite physical lifetime and its logical `expiresAt` is not
     * itself corruption); partial lifecycle evidence; a generation-less
     * (legacy) score carrying complete lifecycle evidence; and, when Current
     * is physically absent, a Previous that is itself persisted without a
     * physical deadline. When Current is physically absent, a physically live
     * Previous is structurally validated (physical deadline presence, core
     * fields, generation, `expiresAt` validity, and lifecycle evidence
     * structure and legacy-impossibility; unlike publishable Current, a live
     * Previous may be a structurally valid legacy score without `generation`
     * or `expiresAt`) before returning an ordinary conflict; a Previous that
     * fails any of those checks raises an explicit failure rather than being
     * silently downgraded to an ordinary conflict, whereas a non-live Previous
     * is not inspected further. (When Current is physically present,
     * publication stays on the Current validation and expiry path rather than
     * inspecting Previous.)
     *
     * Stable lifecycle identity: when the resolved Current source already
     * carries valid lifecycle evidence for this same exact generation (its
     * `validUntil` still equals the score's authoritative expiry), a
     * republication for that generation preserves the existing lifecycle
     * identity and does not adopt `$proposedLifecycleId`. A publication for
     * a different (newer) generation always establishes a new identity. When
     * a stronger or same-level-longer live Current hard block is retained
     * without downgrade, the applied transition's `block` reports that actual
     * retained persisted block rather than the requested candidate.
     */
    public function blockWithPunishmentLifecycleTracking(
        string $currentKey,
        ?string $previousKey,
        int $expectedGeneration,
        string $proposedLifecycleId,
        int $level,
        int $durationSeconds,
        int $cycleWindowSeconds,
        int $cycleThreshold,
        int $pauseSeconds,
        int $pauseHistoryRetentionSeconds,
    ): PunishmentLifecycleTransitionDTO;

    /**
     * Claims one published lifecycle identity by recording a Current-only
     * one-shot claim marker (created/recorded on success, not deleted).
     *
     * When read-only Previous is the selected score source (and distinct from
     * Current), any retained Previous-generation claim marker is also inspected
     * read-only: a matching retained Previous marker returns `false` without
     * mutating Previous or creating a Current marker, while a malformed or
     * inconsistent inspected marker fails explicitly.
     *
     * Stale, expired, mismatched, absent, or already-claimed evidence returns
     * false without mutating score, block, cycle, budget, or generation state.
     * Structural corruption on inspected state raises an explicit non-backend
     * failure (in the official Redis adapter, a native exception thrown by the
     * Host `RedisCommandExecutorInterface` for a Lua `redis.error_reply(...)`
     * is rethrown unchanged under DEC-018 — preserving that thrown object's own
     * information without guaranteeing the original Redis server error text was
     * supplied in it — whereas a bare `false` or any other malformed raw
     * backend reply returned by the executor is rejected by the adapter decoder
     * with a non-backend `RateLimiterException` that cannot recover original
     * server error text; neither is `BackendFailureException` or an ordinary
     * `false` miss, neither proves storage rollback, and inside
     * `transactRequest()` a bare `false` at the outer overlay envelope is an
     * incomplete-overlay failure while a malformed semantic reply after a
     * complete overlay delta follows DEC-050).
     */
    public function claimPostPunishmentReentry(string $currentKey, ?string $previousKey, string $lifecycleId): bool;
}
