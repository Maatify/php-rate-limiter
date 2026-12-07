<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Tests\Unit\Service;

use Maatify\RateLimiter\Exception\RateLimiterException;
use Maatify\RateLimiter\Service\DecayCalculator;
use Maatify\RateLimiter\Tests\Support\Clock\FixedClock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * F-185-14 / D47 (#185, LT-185-11a option (a)): the mathematical wait is `remainingPoints * interval - elapsed % interval`
 * plus the remaining active pause, but `secondsUntilBelowThreshold()` does not form that intermediate product. It checks
 * the first partial interval plus `(remainingPoints - 1)` whole intervals, then adds the pause, so any representable
 * final duration is exact and only an unrepresentable final duration saturates at `PHP_INT_MAX`. On `4e90064` a score
 * above `PHP_INT_MAX / interval` overflowed to a float and the `int` return type raised `TypeError`.
 */
#[Group('f-185-14')]
final class DecayRetryAfterSaturationTest extends TestCase
{
    private const NOW = 1_800_000_000;

    /** @return iterable<string, array{int, int, int, int}> score, block level, active pause until, expected seconds */
    public static function boundaries(): iterable
    {
        $ip = intdiv(PHP_INT_MAX, 180);
        $ipLevel2 = intdiv(PHP_INT_MAX, 360);
        yield 'IP, intdiv(PHP_INT_MAX, 180) - 1' => [$ip - 1, 1, 0, ($ip - 1) * 180];
        yield 'IP, intdiv(PHP_INT_MAX, 180)' => [$ip, 1, 0, $ip * 180];
        yield 'IP, intdiv(PHP_INT_MAX, 180) + 1 saturates' => [$ip + 1, 1, 0, PHP_INT_MAX];
        yield 'IP at level 2 (interval 360), intdiv(PHP_INT_MAX, 360)' => [$ipLevel2, 2, 0, $ipLevel2 * 360];
        yield 'IP at level 2, intdiv(PHP_INT_MAX, 360) + 1 saturates' => [$ipLevel2 + 1, 2, 0, PHP_INT_MAX];
        yield 'IP at level 2, intdiv(PHP_INT_MAX, 180) saturates (twice the interval)' => [$ip, 2, 0, PHP_INT_MAX];
        yield 'an active pause that overflows the sum saturates' => [$ip, 1, self::NOW + (PHP_INT_MAX - $ip * 180) + 1, PHP_INT_MAX];
        yield 'an active pause that fits is added' => [$ip, 1, self::NOW + (PHP_INT_MAX - $ip * 180), PHP_INT_MAX];
        yield 'control: a small score is unchanged' => [10, 1, 0, 10 * 180];
    }

    #[DataProvider('boundaries')]
    public function testTheDurationIsExactOrSaturatesWithoutTypeError(int $score, int $level, int $activePauseUntil, int $expected): void
    {
        $calculator = new DecayCalculator(new FixedClock('@' . self::NOW));

        self::assertSame($expected, $calculator->secondsUntilBelowThreshold($score, self::NOW, $level, 'ip', 1, 0, $activePauseUntil));
    }

    /**
     * D47: the first partial interval and the checked product of `remainingPoints - 1` are summed, so a final duration
     * that fits is returned exactly even though `remainingPoints * interval` alone would overflow. Expected values are
     * built from quotient/remainder of `PHP_INT_MAX` without overflowing the expectation.
     *
     * @return iterable<string, array{string, int, int, int, int}> scope, block level, partial interval seconds, extra score steps, expected
     */
    public static function partialIntervalBoundaries(): iterable
    {
        foreach ([['account', 1, 600], ['account', 2, 1200], ['device', 1, 300], ['ip', 1, 180], ['ip', 2, 360]] as [$scope, $level, $interval]) {
            $remainder = PHP_INT_MAX % $interval;
            $label = $scope . ' level ' . $level . ' (interval ' . $interval . ')';
            // score = quotient + 1 gives remainingPoints = quotient + 1, so the duration is (PHP_INT_MAX - PHP_INT_MAX % interval) + partial.
            yield $label . ': partial = PHP_INT_MAX % interval is exactly PHP_INT_MAX' => [$scope, $level, $remainder, 1, PHP_INT_MAX];
            yield $label . ': partial one second more saturates' => [$scope, $level, $remainder + 1, 1, PHP_INT_MAX];
            yield $label . ': partial one second less is exact' => [$scope, $level, $remainder - 1, 1, PHP_INT_MAX - 1];
            yield $label . ': one score less than the boundary is exact' => [$scope, $level, $remainder, 0, PHP_INT_MAX - $interval];
            yield $label . ': one score more than the boundary saturates' => [$scope, $level, $remainder, 2, PHP_INT_MAX];
        }
    }

    #[DataProvider('partialIntervalBoundaries')]
    #[Group('php32')]
    public function testD47PartialIntervalIsSplitFromTheCheckedProduct(string $scope, int $level, int $partial, int $scoreStep, int $expected): void
    {
        $interval = $this->interval($scope, $level);
        $score = intdiv(PHP_INT_MAX, $interval) + $scoreStep;
        $elapsed = $interval - $partial; // elapsed % interval, no completed interval
        $calculator = new DecayCalculator(new FixedClock('@' . self::NOW));

        self::assertSame($expected, $calculator->secondsUntilBelowThreshold($score, self::NOW - $elapsed, $level, $scope, 1));
    }

    #[Group('php32')]
    public function testD47TheDocumentedWitnessReturnsTheExactDuration(): void
    {
        $score = intdiv(PHP_INT_MAX, 600) + 1;
        $expected = PHP_INT_SIZE === 8 ? (int) '9223372036854775801' : 2147483401;
        $calculator = new DecayCalculator(new FixedClock('@' . self::NOW));

        self::assertSame($expected, $calculator->secondsUntilBelowThreshold($score, 1_799_999_401, 1, 'account', 1, 0, 0));
    }

    #[Group('php32')]
    public function testD47ElapsedPauseAndActivePauseStayExactAroundThePartialInterval(): void
    {
        $calculator = new DecayCalculator(new FixedClock('@' . self::NOW));
        $score = intdiv(PHP_INT_MAX, 600) + 1;
        $remainder = PHP_INT_MAX % 600;
        $elapsed = 600 - $remainder;

        // The elapsed pause is subtracted from elapsed before the partial interval is derived.
        self::assertSame(PHP_INT_MAX, $calculator->secondsUntilBelowThreshold($score, self::NOW - $elapsed - 401, 1, 'account', 1, 401));
        // An active pause adds only the remaining wait; zero extra seconds keep the exact bound, one more saturates.
        self::assertSame(PHP_INT_MAX, $calculator->secondsUntilBelowThreshold($score, self::NOW - $elapsed, 1, 'account', 1, 0, self::NOW));
        self::assertSame(PHP_INT_MAX, $calculator->secondsUntilBelowThreshold($score, self::NOW - $elapsed, 1, 'account', 1, 0, self::NOW + 1));
        // Ordinary controls: below threshold is zero; a completed interval plus a partial one is exact.
        self::assertSame(0, $calculator->secondsUntilBelowThreshold(0, self::NOW, 1, 'account', 1));
        self::assertSame(1100, $calculator->secondsUntilBelowThreshold(3, self::NOW - 700, 1, 'account', 1));
        self::assertSame(1100 + 25, $calculator->secondsUntilBelowThreshold(3, self::NOW - 700, 1, 'account', 1, 0, self::NOW + 25));
    }

    /**
     * D77: whole decay points are computed with `intdiv`, not float division, so a large valid native timestamp does not
     * lose precision on a 64-bit build.
     *
     * @return iterable<string, array{string, int, int, int}> scope, block level, now, expected decay
     */
    public static function native64Decay(): iterable
    {
        if (PHP_INT_SIZE !== 8) {
            // Width guard before any wide value is built: one representable placeholder, skipped by the test body.
            yield 'native64 only (skipped on this width)' => ['account', 1, 0, 0];

            return;
        }

        $now = PHP_INT_MAX - 8;
        yield 'account' => ['account', 1, $now, (int) '15372286728091292'];
        yield 'device' => ['device', 1, $now, (int) '30744573456182585'];
        yield 'ip' => ['ip', 1, $now, (int) '51240955760304309'];
        $quotient = (int) '51240955760304309';
        yield 'ip just before the interval boundary' => ['ip', 1, $quotient * 180 - 1, $quotient - 1];
        yield 'ip at the interval boundary' => ['ip', 1, $quotient * 180, $quotient];
        yield 'ip just after the interval boundary' => ['ip', 1, $quotient * 180 + 1, $quotient];
        $level2Quotient = intdiv($quotient, 2); // 360 * level2Quotient <= 180 * quotient, so it stays representable.
        yield 'ip at level 2 (interval 360) boundary' => ['ip', 2, $level2Quotient * 360, $level2Quotient];
        yield 'ip at level 2 just before the boundary' => ['ip', 2, $level2Quotient * 360 - 1, $level2Quotient - 1];
    }

    #[DataProvider('native64Decay')]
    public function testD77DecayUsesExactIntegerDivisionOnNative64(string $scope, int $level, int $now, int $expected): void
    {
        if (PHP_INT_SIZE !== 8) {
            self::markTestSkipped('The precision witness needs a 64-bit native integer.');
        }
        $calculator = new DecayCalculator(new FixedClock('@' . $now));

        self::assertSame($expected, $calculator->calculateDecay(PHP_INT_MAX, 0, $level, $scope));
    }

    /** Valid-range controls on every native width; they are not a float-precision defect witness on 32-bit. The D47 methods above carry the same group so the actual PHP32 lane executes their width-safe fixtures. */
    #[Group('php32')]
    public function testD77ValidRangeControlsAreExactOnEveryNativeWidth(): void
    {
        $now = 2_000_000_000;
        $calculator = new DecayCalculator(new FixedClock('@' . $now));

        self::assertSame(intdiv($now, 600), $calculator->calculateDecay(PHP_INT_MAX, 0, 1, 'account'));
        self::assertSame(intdiv($now, 300), $calculator->calculateDecay(PHP_INT_MAX, 0, 1, 'device'));
        self::assertSame(intdiv($now, 180), $calculator->calculateDecay(PHP_INT_MAX, 0, 1, 'ip'));
        self::assertSame(intdiv($now, 360), $calculator->calculateDecay(PHP_INT_MAX, 0, 2, 'ip'));
        self::assertSame(intdiv($now - 100, 180), $calculator->calculateDecay(PHP_INT_MAX, 0, 1, 'ip', 100));
        self::assertSame(0, $calculator->calculateDecay(0, 0, 1, 'ip'));
        self::assertSame(0, $calculator->calculateDecay(5, $now, 1, 'ip'));
        self::assertSame(0, $calculator->calculateDecay(5, $now - 179, 1, 'ip'));
        self::assertSame(1, $calculator->calculateDecay(5, $now - 180, 1, 'ip'));
    }

    /**
     * D107 / DEC-017: caller-supplied timestamps are non-negative semantic Unix seconds. A negative last-update or
     * active-pause value is rejected with `RateLimiterException`, never silently decayed, treated as "no pause", or
     * allowed to reach native arithmetic (a float elapsed makes `intdiv()` raise `TypeError`).
     */
    #[Group('php32')]
    public function testD107CalculateDecayRejectsANegativeLastUpdateTimestamp(): void
    {
        $calculator = new DecayCalculator(new FixedClock('@180'));

        $this->expectException(RateLimiterException::class);
        $calculator->calculateDecay(5, -1, 1, 'ip');
    }

    #[Group('php32')]
    public function testD107CalculateDecayRejectsANegativeLastUpdateBeforeTheScoreEarlyReturn(): void
    {
        $calculator = new DecayCalculator(new FixedClock('@180'));

        $this->expectException(RateLimiterException::class);
        $calculator->calculateDecay(0, -1, 1, 'ip');
    }

    #[Group('php32')]
    public function testD107CalculateDecayRejectsANegativeLastUpdateAtTheNativeBoundary(): void
    {
        $calculator = new DecayCalculator(new FixedClock('@' . PHP_INT_MAX));

        $this->expectException(RateLimiterException::class);
        $calculator->calculateDecay(5, -1, 1, 'ip');
    }

    #[Group('php32')]
    public function testD107SecondsUntilBelowThresholdRejectsANegativeLastUpdateTimestamp(): void
    {
        $calculator = new DecayCalculator(new FixedClock('@180'));

        $this->expectException(RateLimiterException::class);
        $calculator->secondsUntilBelowThreshold(3, -1, 1, 'ip', 1);
    }

    #[Group('php32')]
    public function testD107SecondsUntilBelowThresholdRejectsANegativeLastUpdateBeforeTheBelowThresholdReturn(): void
    {
        $calculator = new DecayCalculator(new FixedClock('@180'));

        $this->expectException(RateLimiterException::class);
        $calculator->secondsUntilBelowThreshold(0, -1, 1, 'ip', 1);
    }

    #[Group('php32')]
    public function testD107SecondsUntilBelowThresholdRejectsANegativeActivePauseUntil(): void
    {
        $calculator = new DecayCalculator(new FixedClock('@180'));

        $this->expectException(RateLimiterException::class);
        $calculator->secondsUntilBelowThreshold(3, 180, 1, 'ip', 1, 0, -1);
    }

    #[Group('php32')]
    public function testD107ValidZeroEpochAndZeroNoPauseSentinelRemainAccepted(): void
    {
        $calculator = new DecayCalculator(new FixedClock('@180'));

        self::assertSame(1, $calculator->calculateDecay(5, 0, 1, 'ip'));
        self::assertSame(0, $calculator->calculateDecay(0, 0, 1, 'ip'));
        self::assertSame(180, $calculator->secondsUntilBelowThreshold(1, 180, 1, 'ip', 1, 0, 0));
        self::assertSame(0, $calculator->secondsUntilBelowThreshold(0, 0, 1, 'ip', 1, 0, 0));
        // Epoch zero as last update: 180 elapsed = one completed interval, score 3 needs two more points.
        self::assertSame(360, $calculator->secondsUntilBelowThreshold(3, 0, 1, 'ip', 1));
    }

    #[Group('php32')]
    public function testD107TheNonNegativeNativeBoundaryIsStillAccepted(): void
    {
        $calculator = new DecayCalculator(new FixedClock('@' . PHP_INT_MAX));

        self::assertSame(intdiv(PHP_INT_MAX, 180), $calculator->calculateDecay(PHP_INT_MAX, 0, 1, 'ip'));
    }

    #[Group('php32')]
    public function testD107ThresholdStillRejectedFirstAndInvalidThresholdMessageUnchanged(): void
    {
        $calculator = new DecayCalculator(new FixedClock('@180'));

        $this->expectException(RateLimiterException::class);
        $this->expectExceptionMessage('Decay threshold must be greater than zero.');
        $calculator->secondsUntilBelowThreshold(3, -1, 1, 'ip', 0);
    }

    /**
     * D108 / DEC-003 / DecayPauseStateDTO: `elapsedPausedSeconds` is the union duration of retained pause intervals, never
     * a signed adjustment. A negative duration is rejected, not silently turned into extra decay or a native `TypeError`.
     */
    #[Group('php32')]
    public function testD108CalculateDecayRejectsANegativeElapsedPause(): void
    {
        $calculator = new DecayCalculator(new FixedClock('@180'));

        self::assertSame(0, $calculator->calculateDecay(5, 180, 1, 'ip', 0));
        $this->expectException(RateLimiterException::class);
        $calculator->calculateDecay(5, 180, 1, 'ip', -180);
    }

    #[Group('php32')]
    public function testD108CalculateDecayRejectsANegativeElapsedPauseBeforeTheScoreEarlyReturn(): void
    {
        $calculator = new DecayCalculator(new FixedClock('@180'));

        $this->expectException(RateLimiterException::class);
        $calculator->calculateDecay(0, 0, 1, 'ip', -1);
    }

    #[Group('php32')]
    public function testD108CalculateDecayRejectsANegativeElapsedPauseAtTheNativeBoundary(): void
    {
        $calculator = new DecayCalculator(new FixedClock('@' . PHP_INT_MAX));

        $this->expectException(RateLimiterException::class);
        $calculator->calculateDecay(5, 0, 1, 'ip', -1);
    }

    #[Group('php32')]
    public function testD108SecondsUntilBelowThresholdRejectsANegativeElapsedPause(): void
    {
        $calculator = new DecayCalculator(new FixedClock('@180'));

        self::assertSame(540, $calculator->secondsUntilBelowThreshold(3, 180, 1, 'ip', 1, 0, 0));
        $this->expectException(RateLimiterException::class);
        $calculator->secondsUntilBelowThreshold(3, 180, 1, 'ip', 1, -180, 0);
    }

    #[Group('php32')]
    public function testD108SecondsUntilBelowThresholdRejectsANegativeElapsedPauseBeforeTheBelowThresholdReturn(): void
    {
        $calculator = new DecayCalculator(new FixedClock('@180'));

        $this->expectException(RateLimiterException::class);
        $calculator->secondsUntilBelowThreshold(0, 0, 1, 'ip', 1, -1, 0);
    }

    #[Group('php32')]
    public function testD108SecondsUntilBelowThresholdRejectsANegativeElapsedPauseAtTheNativeBoundary(): void
    {
        $calculator = new DecayCalculator(new FixedClock('@' . PHP_INT_MAX));

        $this->expectException(RateLimiterException::class);
        $calculator->secondsUntilBelowThreshold(5, 0, 1, 'ip', 1, -1, 0);
    }

    #[Group('php32')]
    public function testD108NonNegativeExcessPauseStillClampsElapsedToZero(): void
    {
        $calculator = new DecayCalculator(new FixedClock('@180'));

        self::assertSame(0, $calculator->calculateDecay(5, 180, 1, 'ip', 1_000));
        self::assertSame(0, $calculator->calculateDecay(5, 0, 1, 'ip', 180));
    }

    #[Group('php32')]
    public function testD107SecondsUntilBelowThresholdRejectsANegativeActivePauseOnTheBelowThresholdPath(): void
    {
        $calculator = new DecayCalculator(new FixedClock('@180'));

        $this->expectException(RateLimiterException::class);
        $calculator->secondsUntilBelowThreshold(0, 0, 1, 'ip', 1, 0, -1);
    }

    /** D107 extension: the semantic `now` actually read from the supplied clock must be non-negative. */
    #[Group('php32')]
    public function testD107CalculateDecayRejectsANegativeClockTimestamp(): void
    {
        $calculator = new DecayCalculator(new FixedClock('@-1'));

        $this->expectException(RateLimiterException::class);
        $calculator->calculateDecay(1, 0, 1, 'ip');
    }

    #[Group('php32')]
    public function testD107CalculateDecayRejectsTheNativeMinimumClockTimestamp(): void
    {
        $calculator = new DecayCalculator(new FixedClock('@' . PHP_INT_MIN));

        $this->expectException(RateLimiterException::class);
        $calculator->calculateDecay(1, 0, 1, 'ip');
    }

    #[Group('php32')]
    public function testD107SecondsUntilBelowThresholdRejectsANegativeClockTimestamp(): void
    {
        $calculator = new DecayCalculator(new FixedClock('@-1'));

        $this->expectException(RateLimiterException::class);
        $calculator->secondsUntilBelowThreshold(1, 0, 1, 'ip', 1);
    }

    #[Group('php32')]
    public function testD107SecondsUntilBelowThresholdRejectsTheNativeMinimumClockTimestamp(): void
    {
        $calculator = new DecayCalculator(new FixedClock('@' . PHP_INT_MIN));

        $this->expectException(RateLimiterException::class);
        $calculator->secondsUntilBelowThreshold(1, 0, 1, 'ip', 1);
    }

    #[Group('php32')]
    public function testD107ZeroClockIsValidAndEarlyReturnsDoNotReadTheClock(): void
    {
        $zero = new DecayCalculator(new FixedClock('@0'));
        self::assertSame(0, $zero->calculateDecay(1, 0, 1, 'ip'));
        self::assertSame(180, $zero->secondsUntilBelowThreshold(1, 0, 1, 'ip', 1));

        $clock = new class ('@-1') extends FixedClock {
            public int $reads = 0;

            public function now(): \DateTimeImmutable
            {
                $this->reads++;

                return parent::now();
            }
        };
        $calculator = new DecayCalculator($clock);
        $before = $clock->reads;
        self::assertSame(0, $calculator->calculateDecay(0, 0, 1, 'ip'));
        self::assertSame(0, $calculator->secondsUntilBelowThreshold(0, 0, 1, 'ip', 1));
        self::assertSame($before, $clock->reads);
    }

    /**
     * D107 extension: a negative clock date below the native integer minimum (here 1900-01-01, below the 32-bit minimum)
     * is rejected with `RateLimiterException`; the date string avoids any out-of-width integer literal. On a 32-bit
     * build converting that date to a native timestamp would otherwise raise `DateRangeError`.
     */
    #[Group('php32')]
    public function testD107CalculateDecayRejectsANegativeClockDateBelowTheNativeMinimum(): void
    {
        $calculator = new DecayCalculator(new FixedClock('1900-01-01T00:00:00+00:00'));

        $this->expectException(RateLimiterException::class);
        $calculator->calculateDecay(1, 0, 1, 'ip');
    }

    #[Group('php32')]
    public function testD107SecondsUntilBelowThresholdRejectsANegativeClockDateBelowTheNativeMinimum(): void
    {
        $calculator = new DecayCalculator(new FixedClock('1900-01-01T00:00:00+00:00'));

        $this->expectException(RateLimiterException::class);
        $calculator->secondsUntilBelowThreshold(1, 0, 1, 'ip', 1);
    }

    private function interval(string $scope, int $level): int
    {
        $base = match ($scope) {
            'account' => 600,
            'device' => 300,
            default => 180,
        };

        return $level >= 2 ? $base * 2 : $base;
    }
}
