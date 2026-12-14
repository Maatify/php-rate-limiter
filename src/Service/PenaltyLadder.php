<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Service;

/**
 * Provides the fixed block-level penalty duration (L1–L6) in seconds.
 *
 * This ladder supplies fixed penalty durations for block levels only; it is distinct
 * from decay-derived `Retry-After` calculations ({@see DecayCalculator}) and does not
 * decide runtime failure mode (`FAIL_CLOSED` vs `FAIL_OPEN`).
 */
class PenaltyLadder
{
    public const L1_DURATION = 15;
    public const L2_DURATION = 60;
    public const L3_DURATION = 300;
    public const L4_DURATION = 1800;
    public const L5_DURATION = 21600;
    public const L6_DURATION = 86400;

    /**
     * Return the fixed penalty duration in seconds for a block level.
     *
     * Values outside L1–L6 return the maximum tier duration (`L6_DURATION`) as the
     * conservative upper-tier default.
     */
    public static function getDuration(int $level): int
    {
        return match ($level) {
            1 => self::L1_DURATION,
            2 => self::L2_DURATION,
            3 => self::L3_DURATION,
            4 => self::L4_DURATION,
            5 => self::L5_DURATION,
            6 => self::L6_DURATION,
            default => self::L6_DURATION,
        };
    }
}
