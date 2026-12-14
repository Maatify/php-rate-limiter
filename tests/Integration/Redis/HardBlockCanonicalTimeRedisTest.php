<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Tests\Integration\Redis;

use Maatify\RateLimiter\Repository\Redis\RedisFullCapabilityStore;
use Maatify\RateLimiter\Tests\Support\Redis\ExactDecimal;
use Maatify\RateLimiter\Tests\Support\Redis\NativeDomain;
use Maatify\RateLimiter\Tests\Support\Redis\RespRedisCommandExecutor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * F-185-20 (#185, the Lead's adv6/r5): HARD_BLOCK stores its cycle and pause members as the caller time in canonical
 * decimal text. On `e513638` they went through Lua's `tostring()` (`%.14g`): a caller time of 1e14 or more, which the
 * script accepts (up to 2^53), was stored as "1e+14", and the next call read its own history as malformed.
 */
#[Group('f-185-20')]
#[Group('php32')]
final class HardBlockCanonicalTimeRedisTest extends TestCase
{
    private const NAMESPACE = 'f185-20';

    private RespRedisCommandExecutor $executor;

    private RedisFullCapabilityStore $store;

    protected function setUp(): void
    {
        $host = getenv('REDIS_INTEGRATION_HOST');
        $port = getenv('REDIS_INTEGRATION_PORT');
        if ($host === false || $port === false) {
            self::markTestSkipped('Real Redis integration orchestration is required for this suite.');
        }
        $this->executor = new RespRedisCommandExecutor($host, (int) $port);
        $this->executor->execute(['FLUSHDB']);
        $this->store = new RedisFullCapabilityStore($this->executor, self::NAMESPACE);
    }

    private function key(string $family, string $logical): string
    {
        return 'maatify:rate-limiter:v1:' . hash('sha256', self::NAMESPACE) . ':' . $family . ':' . hash('sha256', $logical);
    }

    /** @return list<string> */
    private function members(string $family, string $logical): array
    {
        $members = $this->executor->execute(['ZRANGE', $this->key($family, $logical), '0', '-1']);
        self::assertIsArray($members);

        return array_values(array_map(static fn(mixed $member): string => is_string($member) ? $member : '', $members));
    }

    private function absoluteExpiryMilliseconds(string $family, string $logical): string
    {
        $expiry = ExactDecimal::fromReply($this->executor->execute(['PEXPIRETIME', $this->key($family, $logical)]));
        self::assertSame(1, ExactDecimal::compare($expiry, '0'));

        return $expiry;
    }

    /**
     * Caller times as exact decimals. The first four are the 14-to-16-digit values where Lua's `%.14g` once wrote "1e+14"; they are above a 32-bit
     * `int` and are skipped there, per case (see `time()`). The last is a control a 32-bit caller can give (2147000000: `now + 300 + 86400` — the pause and its retention — and
     * `now + 400` stay native): it runs on every width and keeps the canonical-text and next-call-reads-it contract covered on 32-bit, where no
     * native time reaches the 1e14 range at which the defect lived.
     *
     * @return iterable<string, array{string}>
     */
    public static function times(): iterable
    {
        yield 'control 99999999999999 (14 digits)' => ['99999999999999'];
        yield '1e14' => ['100000000000000'];
        yield 'about 1.2e15' => ['1234567890123456'];
        yield '2^53 - 100000 (the retention window still fits)' => ['9007199254640992'];
        yield 'a 32-bit-native control (10 digits)' => ['2147000000'];
    }

    private static function time(string $decimal): int
    {
        return NativeDomain::int($decimal, 'the "a 32-bit-native control" data set of this class (canonical member text and the next call reading it).');
    }

    #[DataProvider('times')]
    public function testTheCycleMemberIsCanonicalAndTheNextCallReadsIt(string $nowText): void
    {
        $now = self::time($nowText);
        $first = $this->store->blockWithCycleTracking('hb', null, 2, 60, $now, 600, 3, 300, 86400);

        self::assertTrue($first->newCycle);
        self::assertSame([(string) $now], $this->members('cycle', 'hb'), 'The member is the caller time in canonical text.');
        $next = $this->store->blockWithCycleTracking('hb', null, 2, 60, $now + 1, 600, 3, 300, 86400);
        self::assertFalse($next->newCycle, 'The live block is the same cycle.');
        self::assertSame(1, $next->cycleCount);
        self::assertSame(0, $this->store->readDecayPauseState('hb', null, $now, $now + 1)->elapsedPausedSeconds);
    }

    #[DataProvider('times')]
    public function testThePauseMemberIsCanonical(string $nowText): void
    {
        $now = self::time($nowText);
        // A threshold of one cycle activates the pause on the first block.
        $first = $this->store->blockWithCycleTracking('hb', null, 2, 60, $now, 600, 1, 300, 86400);

        self::assertTrue($first->pauseActivated);
        self::assertSame($now + 300, $first->pauseUntil);
        self::assertSame([$now . ':' . ($now + 300)], $this->members('pause', 'hb'));
        $this->store->blockWithCycleTracking('hb', null, 2, 60, $now + 61, 600, 1, 300, 86400);
        self::assertSame(300, $this->store->readDecayPauseState('hb', null, $now, $now + 400)->elapsedPausedSeconds);
    }

    /**
     * D72 (#367): multi-interval pause union near Lua's exact integer limit (2^53 - 1 = 9007199254740991).
     *
     * Each entry defines [previousStart, previousPauseSeconds, currentIntervals, now, expectedElapsed], where
     * `currentIntervals` is a list of [start, pauseSeconds] pairs published on the current key. The first two cases
     * exceed PHP_INT_MAX on 32-bit builds and are skipped per case via `NativeDomain::int()`; the third is a
     * 32-bit-native control that runs on every width.
     *
     * @return iterable<string, array{string, int, list<array{string, int}>, string, int}>
     */
    public static function disjointPauseUnionCases(): iterable
    {
        yield 'D72 exact 2-interval witness near 2^53 - 1 (final union flush)' => [
            '9007199254568187',
            86402,
            [['9007199254654590', 1]],
            '9007199254654591',
            86403,
        ];
        yield 'D72 3-interval witness near 2^53 - 1 (interior and final union flush)' => [
            '9007199254568181',
            86404,
            [['9007199254654586', 3], ['9007199254654590', 1]],
            '9007199254654591',
            86408,
        ];
        yield 'a 32-bit-native multi-interval control' => [
            '2147000000',
            86402,
            [['2147086403', 1]],
            '2147086404',
            86403,
        ];
    }

    /**
     * @param list<array{string, int}> $currentIntervals
     */
    #[DataProvider('disjointPauseUnionCases')]
    public function testDisjointPauseUnionPreservesExactDurationAndDoesNotMutateState(
        string $previousStartText,
        int $previousPauseSeconds,
        array $currentIntervals,
        string $nowText,
        int $expectedElapsed,
    ): void {
        $equivalent = 'the "a 32-bit-native multi-interval control" data set of this class and testPauseUnionPreservesOverlapAdjacencyDisjointRetentionActiveAndReadOnlySemantics().';
        $previousStart = NativeDomain::int($previousStartText, $equivalent);
        $now = NativeDomain::int($nowText, $equivalent);

        $previousResult = $this->store->blockWithCycleTracking('prev', null, 2, 1, $previousStart, 1, 1, $previousPauseSeconds, 86400);
        self::assertTrue($previousResult->pauseActivated);

        foreach ($currentIntervals as [$startText, $pauseSeconds]) {
            $start = NativeDomain::int($startText, $equivalent);
            $currentResult = $this->store->blockWithCycleTracking('curr', null, 2, 1, $start, 1, 1, $pauseSeconds, 86400);
            self::assertTrue($currentResult->pauseActivated);
        }

        $dbSizeBefore = $this->executor->execute(['DBSIZE']);
        $prevMembersBefore = $this->members('pause', 'prev');
        $currMembersBefore = $this->members('pause', 'curr');
        $prevExpiryBefore = $this->absoluteExpiryMilliseconds('pause', 'prev');
        $currExpiryBefore = $this->absoluteExpiryMilliseconds('pause', 'curr');

        $state = $this->store->readDecayPauseState('curr', 'prev', $previousStart, $now);

        self::assertSame($expectedElapsed, $state->elapsedPausedSeconds);
        self::assertSame(0, $state->activePauseUntil);
        self::assertSame($dbSizeBefore, $this->executor->execute(['DBSIZE']));
        self::assertSame($prevMembersBefore, $this->members('pause', 'prev'));
        self::assertSame($currMembersBefore, $this->members('pause', 'curr'));
        self::assertSame($prevExpiryBefore, $this->absoluteExpiryMilliseconds('pause', 'prev'));
        self::assertSame($currExpiryBefore, $this->absoluteExpiryMilliseconds('pause', 'curr'));
    }

    public function testPauseUnionPreservesOverlapAdjacencyDisjointRetentionActiveAndReadOnlySemantics(): void
    {
        $base = 2147000000;

        // Empty / unknown keys must report zero and create no Redis keys.
        $empty = $this->store->readDecayPauseState('missing-curr', 'missing-prev', $base, $base + 100);
        self::assertSame(0, $empty->elapsedPausedSeconds);
        self::assertSame(0, $empty->activePauseUntil);
        self::assertSame(0, $this->executor->execute(['DBSIZE']));

        // Previous: [base, base+100), [base+100, base+150) (adjacent), [base+200, base+260) (disjoint).
        self::assertTrue($this->store->blockWithCycleTracking('prev-u', null, 2, 1, $base, 1, 1, 100, 86400)->pauseActivated);
        self::assertTrue($this->store->blockWithCycleTracking('prev-u', null, 2, 1, $base + 100, 1, 1, 50, 86400)->pauseActivated);
        self::assertTrue($this->store->blockWithCycleTracking('prev-u', null, 2, 1, $base + 200, 1, 1, 60, 86400)->pauseActivated);

        // Current: [base+120, base+220) (overlaps both Previous ranges), [base+300, base+350) (disjoint and active at base+320).
        self::assertTrue($this->store->blockWithCycleTracking('curr-u', null, 2, 1, $base + 120, 1, 1, 100, 86400)->pauseActivated);
        self::assertTrue($this->store->blockWithCycleTracking('curr-u', null, 2, 1, $base + 300, 1, 1, 50, 86400)->pauseActivated);

        $dbSizeBefore = $this->executor->execute(['DBSIZE']);
        $prevMembersBefore = $this->members('pause', 'prev-u');
        $currMembersBefore = $this->members('pause', 'curr-u');
        $prevExpiryBefore = $this->absoluteExpiryMilliseconds('pause', 'prev-u');
        $currExpiryBefore = $this->absoluteExpiryMilliseconds('pause', 'curr-u');

        // Union in [base, base+320): [base, base+260) (260s) + [base+300, base+320) (20s) = 280s, active until base+350.
        $activeState = $this->store->readDecayPauseState('curr-u', 'prev-u', $base, $base + 320);
        self::assertSame(280, $activeState->elapsedPausedSeconds);
        self::assertSame($base + 350, $activeState->activePauseUntil);

        // Zero-width read window (from == now) still reports activePauseUntil with 0 elapsed.
        $zeroWindow = $this->store->readDecayPauseState('curr-u', 'prev-u', $base + 320, $base + 320);
        self::assertSame(0, $zeroWindow->elapsedPausedSeconds);
        self::assertSame($base + 350, $zeroWindow->activePauseUntil);

        // Retention boundary: at now = base+350+86399 only [base+300, base+350) has finish > now - 86400.
        $withinRetention = $this->store->readDecayPauseState('curr-u', 'prev-u', $base, $base + 350 + 86399);
        self::assertSame(50, $withinRetention->elapsedPausedSeconds);
        self::assertSame(0, $withinRetention->activePauseUntil);

        // At exact retention cutoff now = base+350+86400 (finish == now - 86400), all pauses are outside retention.
        $atRetentionCutoff = $this->store->readDecayPauseState('curr-u', 'prev-u', $base, $base + 350 + 86400);
        self::assertSame(0, $atRetentionCutoff->elapsedPausedSeconds);
        self::assertSame(0, $atRetentionCutoff->activePauseUntil);

        // Read-only invariant: no key creation, member mutation, or absolute expiry change.
        self::assertSame($dbSizeBefore, $this->executor->execute(['DBSIZE']));
        self::assertSame($prevMembersBefore, $this->members('pause', 'prev-u'));
        self::assertSame($currMembersBefore, $this->members('pause', 'curr-u'));
        self::assertSame($prevExpiryBefore, $this->absoluteExpiryMilliseconds('pause', 'prev-u'));
        self::assertSame($currExpiryBefore, $this->absoluteExpiryMilliseconds('pause', 'curr-u'));
    }
}
