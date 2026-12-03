<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Tests\Unit\Service;

use DateTimeImmutable;
use DateTimeZone;
use Maatify\RateLimiter\Service\DecayCalculator;
use Maatify\SharedCommon\Contracts\ClockInterface;
use PHPUnit\Framework\TestCase;

final class DecayCalculatorPrecisionAndSaturationTest extends TestCase
{
    public function testD47DoesNotPrematurelySaturateRepresentableRetryAfterWithPartialElapsed(): void
    {
        $now = 1_800_000_000;
        $calculator = new DecayCalculator($this->fixedClock($now));
        $interval = 600;
        $score = intdiv(PHP_INT_MAX, $interval) + 1;
        // elapsed = 599 -> exact remaining = score * 600 - 599 <= PHP_INT_MAX
        $expected = (intdiv(PHP_INT_MAX, $interval) * $interval) + ($interval - 599);

        $actual = $calculator->secondsUntilBelowThreshold(
            currentScore: $score,
            lastUpdateTimestamp: $now - 599,
            currentBlockLevel: 1,
            scope: 'account',
            threshold: 1,
        );

        self::assertSame($expected, $actual);
        self::assertLessThan(PHP_INT_MAX, $actual);
    }

    public function testD47SaturatesOnlyWhenFinalMathematicalDurationExceedsPhpIntMax(): void
    {
        $now = 1_800_000_000;
        $calculator = new DecayCalculator($this->fixedClock($now));
        $interval = 600;
        $score = intdiv(PHP_INT_MAX, $interval) + 2;

        $actual = $calculator->secondsUntilBelowThreshold(
            currentScore: $score,
            lastUpdateTimestamp: $now - 1,
            currentBlockLevel: 1,
            scope: 'account',
            threshold: 1,
        );

        self::assertSame(PHP_INT_MAX, $actual);
    }

    public function testD77CalculateDecayUsesExactIntegerDivisionNearNativeMax(): void
    {
        if (PHP_INT_SIZE < 8) {
            $calculator = new DecayCalculator($this->fixedClock(PHP_INT_MAX));
            self::assertSame(intdiv(PHP_INT_MAX, 600), $calculator->calculateDecay(PHP_INT_MAX, 0, 0, 'account'));

            return;
        }

        $now = 9_223_372_036_854_775_799;
        $calculator = new DecayCalculator($this->fixedClock($now));

        self::assertSame(15_372_286_728_091_292, $calculator->calculateDecay(15_372_286_728_091_293, 0, 0, 'account'));
        self::assertSame(51_240_955_760_304_309, $calculator->calculateDecay(PHP_INT_MAX, 0, 0, 'ip'));
        self::assertSame(30_744_573_456_182_585, $calculator->calculateDecay(PHP_INT_MAX, 0, 0, 'device'));
    }

    private function fixedClock(int $timestamp): ClockInterface
    {
        return new class ($timestamp) implements ClockInterface {
            public function __construct(private readonly int $timestamp) {}

            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable('@' . $this->timestamp);
            }

            public function getTimezone(): DateTimeZone
            {
                return new DateTimeZone('UTC');
            }
        };
    }
}
