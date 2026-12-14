<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Repository;

use Maatify\RateLimiter\DTO\DecayPauseStateDTO;
use Maatify\RateLimiter\DTO\HardBlockCycleResultDTO;

/**
 * Additive capability for atomic hard-block cycle and decay-pause state (DEC-003).
 */
interface HardBlockCycleStoreInterface extends RateLimitStoreInterface
{
    /**
     * Persist a hard block and update its logical cycle state atomically (DEC-003; `docs/DECISION_MATRIX.md` §7.4).
     *
     * `$level` MUST be a hard-block level (`2..6`, L2–L6). `$durationSeconds`,
     * `$cycleWindowSeconds`, `$cycleThreshold`, `$pauseSeconds`, and
     * `$pauseHistoryRetentionSeconds` MUST be positive integers, and boundary
     * arithmetic against `$now` must remain representable as native integers.
     *
     * `$now` is a caller-supplied semantic Unix timestamp and is
     * caller-time authoritative per DEC-016. Per DEC-017 it MUST be a
     * non-negative Unix timestamp (`$now >= 0`); a negative value fails
     * explicitly before any backend mutation.
     *
     * Cycle and pause semantics:
     * - A new cycle is recorded only when no hard block at L2+ is already
     *   active at `$now` (`expiresAt === $now` is expired); refreshing or
     *   escalating an already active hard block updates the block without
     *   counting a new cycle.
     * - Cycle-window retention uses an inclusive timestamp cutoff
     *   (`timestamp >= $now - $cycleWindowSeconds`), whereas completed pause
     *   retention uses a strict finish cutoff
     *   (`finish > $now - $pauseHistoryRetentionSeconds`).
     * - Only a new cycle whose retained cycle count meets `$cycleThreshold`
     *   starts one fixed half-open decay pause (`[$now, $now + $pauseSeconds)`)
     *   when no pause is currently active (`pauseUntil === 0`); an active pause
     *   is never extended by another cycle, refresh, or escalation. `0` is the
     *   sentinel for no active pause.
     * - `$previousKey` (when distinct from `$currentKey`) is read-only for
     *   rotation continuity; writes target `$currentKey` only.
     */
    public function blockWithCycleTracking(
        string $currentKey,
        ?string $previousKey,
        int $level,
        int $durationSeconds,
        int $now,
        int $cycleWindowSeconds,
        int $cycleThreshold,
        int $pauseSeconds,
        int $pauseHistoryRetentionSeconds,
    ): HardBlockCycleResultDTO;

    /**
     * Read retained decay-pause time without mutating persistence (DEC-003).
     *
     * Computes the union of retained half-open pause intervals across
     * `$currentKey` and read-only `$previousKey` overlapping
     * `[$fromTimestamp, $now]` (`elapsedPausedSeconds`) and the absolute end
     * Unix timestamp of any active pause at `$now` (`activePauseUntil`, where
     * `0` is the sentinel for no active pause).
     *
     * `$fromTimestamp` and `$now` are caller-supplied semantic Unix
     * timestamps and are caller-time authoritative per DEC-016. Per
     * DEC-017 both MUST be non-negative Unix timestamps (`>= 0`); a
     * negative value fails explicitly before relying on it in arithmetic.
     */
    public function readDecayPauseState(
        string $currentKey,
        ?string $previousKey,
        int $fromTimestamp,
        int $now,
    ): DecayPauseStateDTO;
}
