<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Tests\Integration\Redis;

use Maatify\RateLimiter\DTO\BudgetStateDTO;
use Maatify\RateLimiter\Repository\Redis\RedisFullCapabilityStore;
use Maatify\RateLimiter\Tests\Support\Redis\RespRedisCommandExecutor;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * T-5 (DEC-037): the request overlay keeps the behaviour of the production Redis scripts. The same operations run in
 * order against two stores on one Redis: the first calls each store method directly (the scripts run on Redis), the
 * second runs each one inside `transactRequest()` (the same scripts run on the overlay and the commit saves the
 * result). After every operation the returned value, or the exception class and message, and the whole keyspace
 * (type, content, expiry) must be equal.
 */
#[Group('t5-request-atomicity')]
#[Group('php32')]
final class RequestOverlayDifferentialRedisTest extends TestCase
{
    private const EXPIRY_DELTA_MILLISECONDS = 400;

    private const NOW = 1_793_793_600;

    private RespRedisCommandExecutor $executor;

    private RedisFullCapabilityStore $direct;

    private RedisFullCapabilityStore $overlay;

    protected function setUp(): void
    {
        $host = getenv('REDIS_INTEGRATION_HOST');
        $port = getenv('REDIS_INTEGRATION_PORT');
        if ($host === false || $port === false) {
            self::markTestSkipped('Real Redis integration orchestration is required for this suite.');
        }
        $this->executor = new RespRedisCommandExecutor($host, (int) $port);
        $this->executor->execute(['FLUSHDB']);
        $this->direct = new RedisFullCapabilityStore($this->executor, 'diff-direct');
        $this->overlay = new RedisFullCapabilityStore($this->executor, 'diff-overlay');
    }

    /**
     * @return array<string, array{string, mixed, int|string}> keyed by the key with its namespace replaced
     */
    private function state(string $namespace): array
    {
        $prefix = 'maatify:rate-limiter:v1:' . hash('sha256', $namespace) . ':';
        $keys = $this->executor->execute(['KEYS', $prefix . '*']);
        self::assertIsArray($keys);
        sort($keys);
        $state = [];
        foreach ($keys as $key) {
            self::assertIsString($key);
            $reply = $this->executor->execute(['TYPE', $key]);
            $type = is_array($reply) ? ($reply['ok'] ?? '') : $reply;
            self::assertIsString($type);
            $content = match ($type) {
                'string' => $this->executor->execute(['GET', $key]),
                'hash' => $this->hash($this->executor->execute(['HGETALL', $key])),
                'set' => $this->members($this->executor->execute(['SMEMBERS', $key])),
                'zset' => $this->executor->execute(['ZRANGE', $key, 0, -1, 'WITHSCORES']),
                default => self::fail('Unexpected key type ' . $type),
            };
            $expiry = $this->executor->execute(['PEXPIRETIME', $key]);
            self::assertTrue(is_int($expiry) || is_string($expiry), 'PEXPIRETIME replies with an exact integer (a decimal string where it exceeds the native integer).');
            $state['NS:' . substr($key, strlen($prefix))] = [$type, $content, $expiry];
        }

        return $state;
    }

    /** @return list<string> */
    private function members(mixed $values): array
    {
        self::assertIsArray($values);
        $strings = [];
        foreach ($values as $value) {
            self::assertIsString($value);
            $strings[] = $value;
        }
        sort($strings);

        return $strings;
    }

    /** @return array<string, string> */
    private function hash(mixed $flat): array
    {
        self::assertIsArray($flat);
        $map = [];
        for ($i = 0; $i + 1 < count($flat); $i += 2) {
            self::assertIsString($flat[$i]);
            self::assertIsString($flat[$i + 1]);
            $map[$flat[$i]] = $flat[$i + 1];
        }
        ksort($map);

        return $map;
    }

    /**
     * `NOW` in epoch milliseconds plus `$offsetMilliseconds`, as the exact canonical decimal the DEC-039 capabilities take: a current epoch
     * value in milliseconds is above a 32-bit native integer, so it is built from the seconds and a three-digit remainder, never as an `int`.
     */
    private static function ms(int $offsetMilliseconds = 0): string
    {
        self::assertGreaterThanOrEqual(0, $offsetMilliseconds);

        return (string) (self::NOW + intdiv($offsetMilliseconds, 1000)) . str_pad((string) ($offsetMilliseconds % 1000), 3, '0', STR_PAD_LEFT);
    }

    /** @return array{mixed, ?string} the value, or the exception class and message */
    private function outcome(callable $run): array
    {
        try {
            return [$run(), null];
        } catch (\Throwable $e) {
            return [null, $e::class . ': ' . $e->getMessage()];
        }
    }

    /** @param callable(RedisFullCapabilityStore): mixed $operation */
    private function both(string $name, callable $operation): void
    {
        $expected = $this->outcome(fn(): mixed => $operation($this->direct));
        $actual = $this->outcome(fn(): mixed => $this->overlay->transactRequest(fn(): mixed => $operation($this->overlay)));
        self::assertEquals($expected, $actual, $name . ': result');

        $directState = $this->state('diff-direct');
        $overlayState = $this->state('diff-overlay');
        self::assertSame(array_keys($directState), array_keys($overlayState), $name . ': keys');
        foreach ($directState as $key => [$type, $content, $expiry]) {
            self::assertSame($type, $overlayState[$key][0], $name . ': type of ' . $key);
            self::assertSame($content, $overlayState[$key][1], $name . ': content of ' . $key);
            // The two runs are a few milliseconds apart, so a difference of a second in an expiry is a defect.
            self::assertEqualsWithDelta((float) $expiry, (float) $overlayState[$key][2], (float) self::EXPIRY_DELTA_MILLISECONDS, $name . ': expiry of ' . $key);
        }
    }

    /**
     * Positive-scenario counterpart to {@see self::both()}: requires both direct and held executions to succeed
     * (no Throwable) in addition to asserting identical results, keys, bytes, and expiry within tolerance.
     *
     * @param callable(RedisFullCapabilityStore): mixed $operation
     */
    private function bothSucceed(string $name, callable $operation): mixed
    {
        $expected = $this->outcome(fn(): mixed => $operation($this->direct));
        $actual = $this->outcome(fn(): mixed => $this->overlay->transactRequest(fn(): mixed => $operation($this->overlay)));
        self::assertNull($expected[1], $name . ': direct execution must succeed, got ' . (string) $expected[1]);
        self::assertNull($actual[1], $name . ': held execution must succeed, got ' . (string) $actual[1]);
        self::assertEquals($expected, $actual, $name . ': result');

        $directState = $this->state('diff-direct');
        $overlayState = $this->state('diff-overlay');
        self::assertSame(array_keys($directState), array_keys($overlayState), $name . ': keys');
        foreach ($directState as $key => [$type, $content, $expiry]) {
            self::assertSame($type, $overlayState[$key][0], $name . ': type of ' . $key);
            self::assertSame($content, $overlayState[$key][1], $name . ': content of ' . $key);
            self::assertEqualsWithDelta((float) $expiry, (float) $overlayState[$key][2], (float) self::EXPIRY_DELTA_MILLISECONDS, $name . ': expiry of ' . $key);
        }

        return $expected[0];
    }

    /**
     * Raw state surgery applied identically to both namespaces.
     *
     * @param callable(\Closure(string, string): string): void $mutate
     */
    private function surgery(callable $mutate): void
    {
        foreach (['diff-direct', 'diff-overlay'] as $namespace) {
            $mutate(fn(string $family, string $logical): string => 'maatify:rate-limiter:v1:' . hash('sha256', $namespace) . ':' . $family . ':' . hash('sha256', $logical));
        }
    }

    public function testScoresBlocksBudgetsAndCountersBehaveAsTheScripts(): void
    {
        $now = self::NOW;
        $this->both('increment 1', fn($s) => $s->incrementAt('score', 3600, 2, $now));
        $this->both('increment 2', fn($s) => $s->incrementAt('score', 3600, 2, $now + 5));
        $this->both('snapshot write', fn($s) => $s->incrementIfSnapshotAt('score', 3600, 4, $now + 5, 7, $now + 9));
        $this->both('stale snapshot write', fn($s) => $s->incrementIfSnapshotAt('score', 3600, 4, $now + 5, 9, $now + 10));
        $this->both('replace', fn($s) => $s->replaceScoreAt('replaced', 9, 3600, $now));
        $this->both('set', fn($s) => $s->setAt('set', 5, 3600, $now));
        $this->both('overflow', fn($s) => $s->incrementAt('score', 3600, PHP_INT_MAX, $now + 11));
        // #227: the intended result is a rejection before any write for the direct store and for the overlay alike, at the caller's native width
        // (not a copy of one into the other): both keep the score the snapshot write left, with its updatedAt.
        foreach (['diff-direct', 'diff-overlay'] as $namespace) {
            $stored = $this->hash($this->executor->execute(['HGETALL', 'maatify:rate-limiter:v1:' . hash('sha256', $namespace) . ':score:' . hash('sha256', 'score')]));
            self::assertSame('7', $stored['value'], $namespace . ': the rejected increment left the score unchanged');
            self::assertSame((string) ($now + 9), $stored['updatedAt'], $namespace . ': ... and its updatedAt');
        }
        $this->both('block', fn($s) => $s->blockAt('block', 2, 60, $now));
        $this->both('block read', fn($s) => $s->checkBlockAt('block', $now + 10));
        $this->both('block peek expired', fn($s) => $s->peekBlockAt('block', $now + 100));
        $this->both('block read expired (cleanup)', fn($s) => $s->checkBlockAt('block', $now + 100));
        $this->both('budget 1', fn($s) => $s->incrementBudgetAt('budget', 3600, 1, $now));
        $this->both('budget 2', fn($s) => $s->incrementBudgetAt('budget', 3600, 3, $now + 7));
        $this->both('budget read', fn($s) => $s->getBudgetAt('budget', $now + 8));
        $this->both('budget next epoch', fn($s) => $s->incrementBudgetAt('budget', 3600, 1, $now + 4000));
        $this->both('budget seeded', fn($s) => $s->incrementBudgetWithSeedAt('seeded', 3600, new BudgetStateDTO(4, $now), 1, $now + 1));
        $this->both('budget read expired (cleanup)', fn($s) => $s->getBudgetAt('budget', $now + 9000));
        $this->both('watch 1', fn($s) => $s->incrementWatchFlagAt('watch', 600, $now));
        $this->both('watch 2', fn($s) => $s->incrementWatchFlagAt('watch', 600, $now + 3));
        $this->both('watch after expiry', fn($s) => $s->incrementWatchFlagAt('watch', 600, $now + 700));
        $this->both('probe lease', fn($s) => $s->acquireProbeLease('policy', $now, 30));
        $this->both('probe lease held', fn($s) => $s->acquireProbeLease('policy', $now + 1, 30));
    }

    public function testDistinctSetsSnapshotsAndRotationBehaveAsTheScripts(): void
    {
        $now = self::NOW;
        foreach (['a', 'b', 'a', 'c'] as $i => $member) {
            $this->both('distinct ' . $i, fn($s) => $s->addDistinctAt('distinct', $member, 600, $now + $i));
        }
        foreach (['a', 'b', 'c', 'a'] as $i => $member) {
            $this->both('bounded ' . $i, fn($s) => $s->addDistinctBoundedAt('bounded', $member, 600, 2, $now + $i));
        }
        foreach (['a', 'b', 'b'] as $i => $member) {
            $this->both('snapshot ' . $i, fn($s) => $s->addDistinctBoundedWithSnapshotAt('snapshot', $member, 600, 3, $now + $i));
        }
        $this->both('bounded expired', fn($s) => $s->addDistinctBoundedAt('bounded', 'z', 600, 2, $now + 700));
        foreach (['a', 'b', 'c'] as $i => $member) {
            $this->both('rotated ' . $i, fn($s) => $s->addDistinctBoundedWithSnapshotAcrossRotationAtMilliseconds('rot-cur', 'rot-bridge', 'rot-prev', $member, 'p' . $member, 600, 5, self::ms($i)));
        }
        $this->surgery(function (\Closure $key): void {
            $this->executor->execute(['SADD', $key('distinct', 'rot-prev'), 'pa', 'pz']);
            $this->executor->execute(['EXPIRE', $key('distinct', 'rot-prev'), '500']);
            $this->executor->execute(['HSET', $key('distinct-meta', 'rot-prev'), 'expiresAt', (string) (self::NOW + 500)]);
            $this->executor->execute(['EXPIRE', $key('distinct-meta', 'rot-prev'), '500']);
        });
        $this->both('rotated over a live previous', fn($s) => $s->addDistinctBoundedWithSnapshotAcrossRotationAtMilliseconds('rot-cur', 'rot-bridge', 'rot-prev', 'new', 'pnew', 600, 5, self::ms(9)));
        $this->both('rotated bounded', fn($s) => $s->addDistinctBoundedAcrossRotationAtMilliseconds('rot2-cur', 'rot2-bridge', 'rot-prev', 'q', 'pq', 600, 3, self::ms(10)));
        $this->both('rotated alias', fn($s) => $s->addDistinctBoundedWithSnapshotAcrossRotationAtMilliseconds('rot-prev', 'alias-bridge', 'rot-prev', 'fresh', 'pfresh', 600, 5, self::ms(11)));
        $this->both('rotated distinct', fn($s) => $s->addDistinctAcrossRotationAtMilliseconds('rot3-cur', 'rot3-bridge', 'rot-prev', 'x', 'px', 600, self::ms(12)));
        $this->both('rotated watch', fn($s) => $s->incrementWatchFlagAcrossRotationAt('watch-cur', 'watch-prev', 600, $now));
        $this->both('device-cap pair', fn($s) => $s->addDeviceCapPairAt('cap-account', 'device-1', 10, 'cap-source', 'device-1', 10, 60, $now));
        $this->both('device-cap pair again', fn($s) => $s->addDeviceCapPairAt('cap-account', 'device-2', 10, 'cap-source', 'device-1', 10, 60, $now + 1));
        $this->both('observation group', fn($s) => $s->commitBoundedObservationGroup(static function () use ($s, $now): array {
            [$snapshot, $plan] = $s->readBoundedObservationPlanAt('group', 'member', 3, 600, $now);
            [$watch, $watchPlan] = $s->readWatchObservationPlanAt('group-watch', 1800, $now);

            return [[$snapshot->count, $watch], [$plan, $watchPlan]];
        }));
    }

    /** D104: direct/held parity for arbitrary opaque byte members including multi-step resume, rotation, snapshot, and abort. */
    public function testRequestOverlayPreservesOpaqueByteMembersAcrossSingleStepMultiStepRotationAndAbort(): void
    {
        $now = self::NOW;

        // 1. Single-step parity for non-UTF-8, duplicate, NUL, valid UTF-8, ASCII, and bounded snapshot (all must succeed).
        self::assertSame(1, $this->bothSucceed('non-utf8 0xff member', fn($s) => $s->addDistinctAt('d104-distinct', "\xff", 600, $now)));
        self::assertSame(2, $this->bothSucceed('non-utf8 0xc3 member', fn($s) => $s->addDistinctAt('d104-distinct', "\xc3", 600, $now)));
        self::assertSame(2, $this->bothSucceed('duplicate 0xff member', fn($s) => $s->addDistinctAt('d104-distinct', "\xff", 600, $now)));
        self::assertSame(3, $this->bothSucceed('nul byte member', fn($s) => $s->addDistinctAt('d104-distinct', "a\x00b", 600, $now)));
        self::assertSame(4, $this->bothSucceed('valid utf8 member', fn($s) => $s->addDistinctAt('d104-distinct', "\xc3\xa9", 600, $now)));
        self::assertSame(5, $this->bothSucceed('ascii member', fn($s) => $s->addDistinctAt('d104-distinct', 'member', 600, $now)));

        $b1 = $this->bothSucceed('bounded snapshot 0xff', fn($s) => $s->addDistinctBoundedWithSnapshotAt('d104-bounded', "\xff", 600, 4, $now));
        $b2 = $this->bothSucceed('bounded snapshot 0xc3', fn($s) => $s->addDistinctBoundedWithSnapshotAt('d104-bounded', "\xc3", 600, 4, $now));
        $b3 = $this->bothSucceed('bounded snapshot nul', fn($s) => $s->addDistinctBoundedWithSnapshotAt('d104-bounded', "\x00", 600, 4, $now));
        $b4 = $this->bothSucceed('bounded snapshot duplicate 0xff', fn($s) => $s->addDistinctBoundedWithSnapshotAt('d104-bounded', "\xff", 600, 4, $now));
        self::assertInstanceOf(\Maatify\RateLimiter\DTO\BoundedDistinctSnapshotDTO::class, $b1);
        self::assertInstanceOf(\Maatify\RateLimiter\DTO\BoundedDistinctSnapshotDTO::class, $b2);
        self::assertInstanceOf(\Maatify\RateLimiter\DTO\BoundedDistinctSnapshotDTO::class, $b3);
        self::assertInstanceOf(\Maatify\RateLimiter\DTO\BoundedDistinctSnapshotDTO::class, $b4);
        self::assertSame([1, 2, 3, 3], [$b1->count, $b2->count, $b3->count, $b4->count]);
        $b4Members = $b4->members;
        sort($b4Members, SORT_STRING);
        self::assertSame(["\x00", "\xc3", "\xff"], $b4Members);

        // 2. Direct seed of non-UTF-8 bytes followed by held read/mutation.
        $this->direct->addDistinctBoundedWithSnapshotAt('d104-seeded', "\xff\xfe", 600, 3, $now);
        $this->overlay->addDistinctBoundedWithSnapshotAt('d104-seeded', "\xff\xfe", 600, 3, $now);
        $seeded = $this->bothSucceed('held read/mutate over direct non-utf8 seed', fn($s) => $s->addDistinctBoundedWithSnapshotAt('d104-seeded', "\xc3\x28", 600, 3, $now));
        self::assertInstanceOf(\Maatify\RateLimiter\DTO\BoundedDistinctSnapshotDTO::class, $seeded);
        self::assertSame(2, $seeded->count);
        $seededMembers = $seeded->members;
        sort($seededMembers, SORT_STRING);
        self::assertSame(["\xc3\x28", "\xff\xfe"], $seededMembers);

        // 3. Multi-step resume inside ONE transaction: step 1 encodes binary state, step 2 & 3 decode/mutate/re-encode before commit.
        $multi = $this->bothSucceed('multi-step binary distinct and snapshot in one transaction', static function (RedisFullCapabilityStore $s) use ($now): array {
            $c1 = $s->addDistinctAt('d104-multi', "\xff\x01", 600, $now);
            $c2 = $s->addDistinctAt('d104-multi', "\xff\x02", 600, $now + 1);
            $c3 = $s->addDistinctAt('d104-multi', "\xff\x01", 600, $now + 2);
            $snap1 = $s->addDistinctBoundedWithSnapshotAt('d104-multi-snap', "\xc3\x28", 600, 4, $now);
            $snap2 = $s->addDistinctBoundedWithSnapshotAt('d104-multi-snap', "\xff\x80", 600, 4, $now + 1);
            $snap3 = $s->addDistinctBoundedWithSnapshotAt('d104-multi-snap', "\xc3\x28", 600, 4, $now + 2);
            $members = $snap3->members;
            sort($members, SORT_STRING);

            return [$c1, $c2, $c3, $snap1->count, $snap2->count, $snap3->count, $members];
        });
        self::assertSame([1, 2, 2, 1, 2, 2, ["\xc3\x28", "\xff\x80"]], $multi);

        // 4. Multi-step binary rotation and snapshot across previous + current generations inside ONE transaction.
        $this->surgery(function (\Closure $key): void {
            $this->executor->execute(['SADD', $key('distinct', 'd104-rot-prev'), "\xff\xaa", "\xc3\xbb"]);
            $this->executor->execute(['EXPIRE', $key('distinct', 'd104-rot-prev'), '500']);
            $this->executor->execute(['HSET', $key('distinct-meta', 'd104-rot-prev'), 'expiresAt', (string) (self::NOW + 500)]);
            $this->executor->execute(['EXPIRE', $key('distinct-meta', 'd104-rot-prev'), '500']);
        });
        $rot = $this->bothSucceed('multi-step binary rotation and snapshot in one transaction', static function (RedisFullCapabilityStore $s): array {
            $r1 = $s->addDistinctBoundedWithSnapshotAcrossRotationAtMilliseconds('d104-rot-cur', 'd104-rot-bridge', 'd104-rot-prev', "\xfe\x01", "\xff\xaa", 600, 5, self::ms(1));
            $r2 = $s->addDistinctBoundedWithSnapshotAcrossRotationAtMilliseconds('d104-rot-cur', 'd104-rot-bridge', 'd104-rot-prev', "\xfe\x02", "\xfe\x99", 600, 5, self::ms(2));
            $r3 = $s->addDistinctBoundedAcrossRotationAtMilliseconds('d104-rot2-cur', 'd104-rot2-bridge', 'd104-rot-prev', "\x80\x81", "\xc3\xbb", 600, 5, self::ms(3));
            $r2Members = $r2->members;
            sort($r2Members, SORT_STRING);

            return [$r1->count, $r2->count, $r2Members, $r3->count, $r3->accepted];
        });
        self::assertSame([2, 3, ["\xc3\xbb", "\xfe\x02", "\xff\xaa"], 2, true], $rot);

        // 5. Subsequent rejection after staging binary held writes inside transactRequest() must leave no partial held save
        // across the entire overlay namespace (data keys, metadata keys, and expiries).
        $beforeAbort = $this->state('diff-overlay');
        $stagedDistinctCount = null;
        $stagedSnapshotCount = null;
        $caughtAbort = null;
        try {
            $this->overlay->transactRequest(function () use ($now, &$stagedDistinctCount, &$stagedSnapshotCount): void {
                $stagedDistinctCount = $this->overlay->addDistinctAt('d104-abort', "\xff\xee", 600, $now);
                $stagedSnapshotCount = $this->overlay->addDistinctBoundedWithSnapshotAt('d104-abort-snap', "\xc3\x28", 600, 4, $now)->count;
                throw new \RuntimeException('abort after binary held writes');
            });
        } catch (\RuntimeException $e) {
            $caughtAbort = $e;
        }
        self::assertSame(1, $stagedDistinctCount);
        self::assertSame(1, $stagedSnapshotCount);
        self::assertSame('abort after binary held writes', $caughtAbort->getMessage());
        self::assertSame($beforeAbort, $this->state('diff-overlay'));
    }

    public function testHardBlocksLifecycleAndGenerationScoresBehaveAsTheScripts(): void
    {
        $now = self::NOW;
        for ($i = 0; $i < 3; $i++) {
            $this->both('hard block ' . $i, fn($s) => $s->blockWithCycleTracking('hard', 'hard-prev', 2, 60, $now + $i * 70, 600, 2, 300, 900));
        }
        $this->both('decay pause', fn($s) => $s->readDecayPauseState('hard', 'hard-prev', $now, $now + 200));
        $this->both('generation read (absent)', fn($s) => $s->readGenerationBoundScoreStateAtMilliseconds('k4', null, self::ms()));
        $this->both('generation mutate (create)', fn($s) => $s->mutateGenerationBoundScoreAtMilliseconds('k4', null, null, 86400, 3, self::ms()));
        $state = $this->direct->readGenerationBoundScoreStateAtMilliseconds('k4', null, self::ms());
        $this->both('generation read', fn($s) => $s->readGenerationBoundScoreStateAtMilliseconds('k4', null, self::ms(1000)));
        $this->both('generation mutate (fenced)', fn($s) => $s->mutateGenerationBoundScoreAtMilliseconds('k4', null, $state, 86400, 6, self::ms(1000)));
        $this->both('generation mutate (stale)', fn($s) => $s->mutateGenerationBoundScoreAtMilliseconds('k4', null, $state, 86400, 9, self::ms(2000)));
        $id = str_repeat('a1', 16);
        $this->both('lifecycle block', fn($s) => $s->blockWithPunishmentLifecycleTrackingAt('k4', null, 1, $id, 2, 60, 600, 2, 300, 900, $now + 3));
        $this->both('lifecycle block again', fn($s) => $s->blockWithPunishmentLifecycleTrackingAt('k4', null, 2, str_repeat('b2', 16), 2, 60, 600, 2, 300, 900, $now + 90));
        $this->both('claim', fn($s) => $s->claimPostPunishmentReentryAtMilliseconds('k4', null, $id, self::ms(91_000)));
        $this->both('claim replay', fn($s) => $s->claimPostPunishmentReentryAtMilliseconds('k4', null, $id, self::ms(92_000)));
    }

    /**
     * The legacy native-integer millisecond methods stay for the values a native integer holds on every build: here a time that fits
     * 32 bits, in its own test and not in place of the exact fixtures above. A current epoch value does not fit, and on a 32-bit build the
     * runtime refuses to hand it to such a store (`CallerTimeStoreDecimalMillisecondsDispatchTest`, `CallerTimeDecimalMillisecondsRedisTest`).
     */
    public function testTheLegacyIntegerMillisecondMethodsStillBehaveTheSameForAValueThatFitsEveryBuild(): void
    {
        $fits = 1_700_000_000;
        $this->both('legacy generation read (absent)', fn($s) => $s->readGenerationBoundScoreStateAt('legacy', null, $fits));
        $this->both('legacy generation mutate (create)', fn($s) => $s->mutateGenerationBoundScoreAt('legacy', null, null, 86400, 3, $fits));
        $this->both('legacy claim', fn($s) => $s->claimPostPunishmentReentryAt('legacy', null, str_repeat('c3', 16), $fits + 1000));
        $this->both('legacy rotation', fn($s) => $s->addDistinctAcrossRotationAt('legacy-cur', 'legacy-bridge', 'legacy-prev', 'm', 'pm', 600, $fits));
    }

    public function testClassifiedRejectionsOfMalformedStateAreTheSameAndWriteNothing(): void
    {
        $now = self::NOW;
        $this->both('watch', fn($s) => $s->incrementWatchFlagAt('bad-watch', 600, $now));
        $this->both('bounded', fn($s) => $s->addDistinctBoundedWithSnapshotAt('bad-set', 'a', 600, 3, $now));
        $this->both('score', fn($s) => $s->incrementAt('bad-score', 3600, 1, $now));
        $this->both('block', fn($s) => $s->blockAt('bad-block', 2, 60, $now));
        $this->surgery(function (\Closure $key): void {
            $this->executor->execute(['DEL', $key('watch-meta', 'bad-watch')]);
            $this->executor->execute(['DEL', $key('distinct-meta', 'bad-set')]);
            $this->executor->execute(['HDEL', $key('score', 'bad-score'), 'updatedAt']);
            $this->executor->execute(['HSET', $key('block', 'bad-block'), 'expiresAt', 'not-a-number']);
        });
        $this->both('watch (meta deleted)', fn($s) => $s->incrementWatchFlagAt('bad-watch', 600, $now + 1));
        $this->both('bounded (meta deleted)', fn($s) => $s->addDistinctBoundedWithSnapshotAt('bad-set', 'b', 600, 3, $now + 1));
        $this->both('score (field deleted)', fn($s) => $s->incrementAt('bad-score', 3600, 1, $now + 1));
        $this->both('block (bad expiry)', fn($s) => $s->checkBlockAt('bad-block', $now + 1));
        $this->both('block publish (bad expiry)', fn($s) => $s->blockAt('bad-block', 3, 60, $now + 1));
    }
}
