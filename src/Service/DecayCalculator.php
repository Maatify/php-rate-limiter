<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Service;

use Maatify\RateLimiter\Exception\RateLimiterException;
use Maatify\SharedCommon\Contracts\ClockInterface;

/**
 * Calculates elapsed score decay using scope-specific rates and block level.
 */
class DecayCalculator implements OwnedResources
{
    private const RATE_ACCOUNT = 600; // 10m
    private const RATE_DEVICE = 300;  // 5m
    private const RATE_IP = 180;      // 3m

    /**
     * @param ClockInterface $clock Source of the current timestamp.
     */
    public function __construct(
        private ClockInterface $clock,
    ) {
        $this->clock = HostClock::of($this->clock);
    }

    /**
     * Calculate whole score points to remove since the last update.
     *
     * Whole points use exact integer division of the effective elapsed seconds,
     * so a large valid native timestamp loses no whole point to float rounding.
     * Account, device, and IP scopes use different base rates. L2 and higher
     * blocks halve the effective decay rate; unsupported scope names use the
     * account rate for backward-compatible behavior.
     *
     * Effective elapsed is `max(0, (now - lastUpdateTimestamp) - elapsedPausedSeconds)`; a non-negative last update
     * ahead of now, or an excess non-negative pause, is accepted and clamps elapsed to zero (no decay credit, no
     * negative-elapsed deficit). The return value is the raw non-negative count of whole elapsed intervals. It is not capped by
     * `$currentScore`: a non-positive score returns zero without reading the clock, and a caller that needs the
     * remaining score clamps it itself (`max(0, score - decay)`), as the pipeline and the operational reader do.
     *
     * The consumed clock time must be a non-negative date whose Unix seconds fit a native PHP integer. A date before
     * the epoch is a `RateLimiterException`; a non-negative date whose whole Unix seconds exceed the native
     * integer range (for example 2038-01-19T03:14:08Z, 2147483648, on a 32-bit build) keeps the native `DateRangeError` from the timestamp conversion, which
     * is neither saturated nor mapped. The clock is read once.
     *
     * @param int $lastUpdateTimestamp Non-negative semantic Unix seconds (epoch zero is valid), DEC-017.
     * @param int $elapsedPausedSeconds Non-negative union duration of retained pause intervals (DEC-003), subtracted
     *                                  from the elapsed time; an excess nonnegative pause clamps elapsed to zero.
     *
     * @throws RateLimiterException When `$lastUpdateTimestamp` or `$elapsedPausedSeconds` is negative (checked before
     *                              the non-positive score early return and before the clock is read), or when the
     *                              semantic `now` read from the supplied clock is negative (checked when it is read).
     */
    public function calculateDecay(
        int $currentScore,
        int $lastUpdateTimestamp,
        int $currentBlockLevel,
        string $scope, // 'account', 'device', 'ip'
        int $elapsedPausedSeconds = 0,
    ): int {
        self::assertNonNegativeTimestamp($lastUpdateTimestamp, 'Decay last update timestamp');
        self::assertNonNegativeDuration($elapsedPausedSeconds, 'Decay elapsed paused seconds');

        if ($currentScore <= 0) {
            return 0;
        }

        $now = $this->consumeNow();
        $elapsed = max(0, ($now - $lastUpdateTimestamp) - $elapsedPausedSeconds);

        if ($elapsed <= 0) {
            return 0;
        }

        $decayAmount = intdiv($elapsed, $this->effectiveInterval($scope, $currentBlockLevel));

        return $decayAmount;
    }

    /**
     * Calculate the time from now until the score is strictly below a threshold.
     *
     * The stored score and timestamp are used together so completed decay
     * intervals and the partial current interval are both reflected. The
     * duration is the first partial interval plus a checked product of the
     * remaining whole intervals, so any final duration that fits a PHP int is
     * exact. Elapsed time is net of the elapsed paused seconds; the remaining
     * active pause (`$activePauseUntil > now`) is added only while a wait remains.
     * The result saturates at `PHP_INT_MAX` only when the exact duration exceeds
     * it (#185, F-185-14); saturating the wait does not cap the stored score. A non-positive
     * threshold is invalid because score values are clamped at zero and cannot
     * produce a meaningful "below threshold" wait.
     *
     * The wait is computed from the clamped effective elapsed
     * `max(0, (now - lastUpdateTimestamp) - elapsedPausedSeconds)`. A non-negative `$lastUpdateTimestamp` ahead of
     * now, or an excess non-negative pause, is accepted and clamps elapsed to zero: it gives no decay credit and no
     * negative-elapsed deficit is added to the wait. Exactness and saturation concern that defined whole-second
     * duration; clock skew or a backward step can change when a later evaluation actually crosses the threshold
     * (FAILURE_SEMANTICS.md §2.5), so the result is not an unconditional real-time deadline.
     *
     * The consumed clock time must be a non-negative date whose Unix seconds fit a native PHP integer. A date before
     * the epoch is a `RateLimiterException`; a non-negative date whose whole Unix seconds exceed the native
     * integer range (for example 2038-01-19T03:14:08Z, 2147483648, on a 32-bit build) keeps the native `DateRangeError` from the timestamp conversion, which
     * is outside the wait saturation and is not mapped. The clock is read once, and only when a wait must be computed.
     *
     * @param int $lastUpdateTimestamp Non-negative semantic Unix seconds (epoch zero is valid), DEC-017.
     * @param int $activePauseUntil Non-negative semantic Unix seconds; zero is the "no active pause" sentinel.
     * @param int $elapsedPausedSeconds Non-negative union duration of retained pause intervals (DEC-003), subtracted
     *                                  from the elapsed time; an excess nonnegative pause clamps elapsed to zero.
     *
     * @throws RateLimiterException When the threshold is not positive, or `$lastUpdateTimestamp`,
     *                              `$elapsedPausedSeconds` or `$activePauseUntil` is negative (checked before the
     *                              below-threshold early return), or when the semantic `now` read from the supplied
     *                              clock is negative (checked when it is read). Input rejection is never treated as
     *                              wait saturation.
     */
    public function secondsUntilBelowThreshold(
        int $currentScore,
        int $lastUpdateTimestamp,
        int $currentBlockLevel,
        string $scope,
        int $threshold,
        int $elapsedPausedSeconds = 0,
        int $activePauseUntil = 0,
    ): int {
        if ($threshold <= 0) {
            throw new RateLimiterException('Decay threshold must be greater than zero.');
        }

        self::assertNonNegativeTimestamp($lastUpdateTimestamp, 'Decay last update timestamp');
        self::assertNonNegativeTimestamp($activePauseUntil, 'Decay active pause until timestamp');
        self::assertNonNegativeDuration($elapsedPausedSeconds, 'Decay elapsed paused seconds');

        if ($currentScore < $threshold) {
            return 0;
        }

        $interval = $this->effectiveInterval($scope, $currentBlockLevel);
        $now = $this->consumeNow();
        $elapsed = max(0, ($now - $lastUpdateTimestamp) - $elapsedPausedSeconds);
        $completedIntervals = intdiv($elapsed, $interval);
        $pointsToLose = $currentScore - $threshold + 1;
        $remainingPoints = $pointsToLose - $completedIntervals;

        if ($remainingPoints <= 0) {
            return 0;
        }

        // #185 F-185-14 / D47: the mathematical wait is `remainingPoints * interval - elapsed % interval` plus the remaining
        // active pause. That product alone can exceed `PHP_INT_MAX` while the final wait still fits, so it is never formed:
        // the first partial interval plus `(remainingPoints - 1)` whole intervals are checked, then the pause is added.
        // Only an unrepresentable final duration saturates at `PHP_INT_MAX`; any representable result is exact.
        try {
            $firstPartialInterval = $interval - ($elapsed % $interval);
            $remainingFull = ScoreArithmetic::product($remainingPoints - 1, $interval, 'decay retry-after');
            $remaining = ScoreArithmetic::sum($remainingFull, $firstPartialInterval, 'decay retry-after');

            return ScoreArithmetic::sum($remaining, max(0, $activePauseUntil - $now), 'decay retry-after');
        } catch (RateLimiterException) {
            return PHP_INT_MAX;
        }
    }

    /**
     * Reads the supplied clock once and returns its non-negative semantic Unix seconds.
     *
     * A date before the epoch is rejected by comparing instants, before any native integer conversion: on a 32-bit
     * build converting a date below the native minimum would otherwise raise `DateRangeError` instead of the documented
     * `RateLimiterException`. Non-negative dates are converted as before; one beyond the native integer range keeps the
     * native `DateRangeError` (not saturated, not mapped, no second clock read).
     *
     * @throws RateLimiterException When the clock instant is before the Unix epoch.
     */
    private function consumeNow(): int
    {
        $instant = $this->clock->now();

        if ($instant < new \DateTimeImmutable('@0')) {
            throw new RateLimiterException('Decay clock timestamp must be a non-negative Unix timestamp.');
        }

        $now = $instant->getTimestamp();
        self::assertNonNegativeTimestamp($now, 'Decay clock timestamp');

        return $now;
    }

    private static function assertNonNegativeTimestamp(int $timestamp, string $what): void
    {
        if ($timestamp < 0) {
            throw new RateLimiterException($what . ' must be a non-negative Unix timestamp.');
        }
    }

    private static function assertNonNegativeDuration(int $seconds, string $what): void
    {
        if ($seconds < 0) {
            throw new RateLimiterException($what . ' must be a non-negative duration.');
        }
    }

    private function effectiveInterval(string $scope, int $currentBlockLevel): int
    {
        $baseInterval = match ($scope) {
            'account' => self::RATE_ACCOUNT,
            'device' => self::RATE_DEVICE,
            'ip' => self::RATE_IP,
            default => self::RATE_ACCOUNT,
        };

        return $currentBlockLevel >= 2 ? $baseInterval * 2 : $baseInterval;
    }

    /** @return list<object> */
    public function ownedResources(): array
    {
        return OwnershipRegistry::collect([], [], [$this->clock]);
    }
}
