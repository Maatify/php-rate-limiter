<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Tests\Integration\Redis;

use Maatify\RateLimiter\Exception\RateLimiterException;
use Maatify\RateLimiter\Repository\Redis\CallableRedisCommandExecutor;
use Maatify\RateLimiter\Repository\Redis\RedisFullCapabilityStore;
use Maatify\RateLimiter\Tests\Support\Redis\ExactDecimal;
use Maatify\RateLimiter\Tests\Support\Redis\RespRedisCommandExecutor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Unit 20 (D69 / D70): real Redis conformance for bounded correlation rotation
 * invariants and direct adapter snapshot replies across supported client shapes.
 */
#[Group('php32')]
final class BoundedCorrelationRotationConformanceRedisTest extends TestCase
{
    private const NAMESPACE = 'u5-unit20-d69-d70';
    private const NOW_SECONDS = 1_000;
    private const NOW_MS = '1000000';

    private RespRedisCommandExecutor $admin;
    private string $host;
    private int $port;

    protected function setUp(): void
    {
        $host = getenv('REDIS_INTEGRATION_HOST');
        $port = getenv('REDIS_INTEGRATION_PORT');
        if ($host === false || $port === false) {
            self::markTestSkipped('Real Redis integration orchestration is required for this suite.');
        }

        $this->host = $host;
        $this->port = (int) $port;
        $this->admin = new RespRedisCommandExecutor($this->host, $this->port);
        $this->admin->execute(['FLUSHDB']);
    }

    /** @return array<string, array{string}> */
    public static function clientShapes(): array
    {
        return [
            'resp' => ['resp'],
            'phpredis' => ['phpredis'],
        ];
    }

    private function storeForShape(string $shape): RedisFullCapabilityStore
    {
        if ($shape === 'phpredis') {
            if (! class_exists(\Redis::class)) {
                self::markTestSkipped('ext-redis is required for phpredis client-shape verification.');
            }
            $redis = new \Redis();
            self::assertTrue($redis->connect($this->host, $this->port, 2.0));
            $executor = new CallableRedisCommandExecutor(
                static function (array $command) use ($redis): mixed {
                    $name = (string) array_shift($command);

                    return $redis->rawCommand($name, ...$command);
                },
            );

            return new RedisFullCapabilityStore($executor, self::NAMESPACE);
        }

        return new RedisFullCapabilityStore(
            new RespRedisCommandExecutor($this->host, $this->port),
            self::NAMESPACE,
        );
    }

    private function raw(string $family, string $logical): string
    {
        return 'maatify:rate-limiter:v1:' . hash('sha256', self::NAMESPACE) . ':' . $family . ':' . hash('sha256', $logical);
    }

    /** @return list<string|false> */
    private function dumpSet(string $logical): array
    {
        $set = $this->admin->execute(['DUMP', $this->raw('distinct', $logical)]);
        $meta = $this->admin->execute(['DUMP', $this->raw('distinct-meta', $logical)]);
        self::assertIsString($set);
        self::assertIsString($meta);

        return [$set, $meta];
    }

    private function expiryAt(string $key): string
    {
        return ExactDecimal::fromReply($this->admin->execute(['PEXPIRETIME', $key]));
    }

    /**
     * D69 primary witness: when Current is already at cap=1 and Previous holds a
     * known member, rotation must not grow Current beyond cap=1, and the next
     * ordinary bounded call on Current must succeed normally.
     */
    #[DataProvider('clientShapes')]
    public function testKnownPreviousMemberDoesNotGrowFullDistinctCurrentPastCapacity(string $shape): void
    {
        $store = $this->storeForShape($shape);

        $currentSeed = $store->addDistinctBoundedWithSnapshotAt('current', 'other', 600, 1, self::NOW_SECONDS);
        self::assertSame(1, $currentSeed->count);
        self::assertTrue($currentSeed->accepted);
        self::assertTrue($currentSeed->added);

        $previousSeed = $store->addDistinctBoundedWithSnapshotAt('previous', 'old', 600, 1, self::NOW_SECONDS);
        self::assertSame(1, $previousSeed->count);
        self::assertTrue($previousSeed->accepted);
        self::assertTrue($previousSeed->added);

        $previousDump = $this->dumpSet('previous');
        $previousExpiry = $this->expiryAt($this->raw('distinct', 'previous'));
        $currentDump = $this->dumpSet('current');

        $rotated = $store->addDistinctBoundedWithSnapshotAcrossRotationAtMilliseconds(
            'current',
            'bridge',
            'previous',
            'new-alias',
            'old',
            600,
            1,
            self::NOW_MS,
        );

        self::assertSame(1, $rotated->count);
        self::assertTrue($rotated->accepted);
        self::assertFalse($rotated->added);
        self::assertSame(['old'], $rotated->members);
        self::assertSame(self::NOW_SECONDS + 600, $rotated->expiresAt);

        self::assertSame(1, $this->admin->execute(['SCARD', $this->raw('distinct', 'current')]));
        self::assertSame($currentDump, $this->dumpSet('current'));
        self::assertSame(0, $this->admin->execute(['EXISTS', $this->raw('distinct', 'bridge')]));
        self::assertSame($previousDump, $this->dumpSet('previous'));
        self::assertSame($previousExpiry, $this->expiryAt($this->raw('distinct', 'previous')));

        // Next ordinary bounded observation on Current must succeed (not fail as malformed over-cap).
        $ordinaryKnown = $store->addDistinctBoundedWithSnapshotAt('current', 'other', 600, 1, self::NOW_SECONDS);
        self::assertSame(1, $ordinaryKnown->count);
        self::assertTrue($ordinaryKnown->accepted);
        self::assertFalse($ordinaryKnown->added);
        self::assertSame(['other'], $ordinaryKnown->members);

        $ordinaryRejected = $store->addDistinctBoundedWithSnapshotAt('current', 'third', 600, 1, self::NOW_SECONDS);
        self::assertSame(1, $ordinaryRejected->count);
        self::assertFalse($ordinaryRejected->accepted);
        self::assertFalse($ordinaryRejected->added);
        self::assertSame(['other'], $ordinaryRejected->members);
    }

    /**
     * D69 new-member witness: when Previous+Bridge has room (1 < cap=2) but distinct
     * Current is already at cap=2, admitting a new member must write to Bridge only
     * and must not grow Current beyond cap=2.
     */
    #[DataProvider('clientShapes')]
    public function testNewAdmittedMemberDoesNotGrowFullDistinctCurrentPastCapacity(string $shape): void
    {
        $store = $this->storeForShape($shape);

        $store->addDistinctBoundedWithSnapshotAt('current', 'c1', 600, 2, self::NOW_SECONDS);
        $store->addDistinctBoundedWithSnapshotAt('current', 'c2', 600, 2, self::NOW_SECONDS);
        $store->addDistinctBoundedWithSnapshotAt('previous', 'p1', 600, 2, self::NOW_SECONDS);

        $previousDump = $this->dumpSet('previous');
        $previousDataExpiry = $this->expiryAt($this->raw('distinct', 'previous'));
        $previousMetaExpiry = $this->expiryAt($this->raw('distinct-meta', 'previous'));
        $currentDump = $this->dumpSet('current');

        $rotated = $store->addDistinctBoundedWithSnapshotAcrossRotationAtMilliseconds(
            'current',
            'bridge',
            'previous',
            'm3',
            'p3',
            600,
            2,
            self::NOW_MS,
        );

        self::assertSame(2, $rotated->count);
        self::assertTrue($rotated->accepted);
        self::assertTrue($rotated->added);
        self::assertSame(['p1', 'm3'], $rotated->members);
        self::assertSame(self::NOW_SECONDS + 600, $rotated->expiresAt);

        self::assertSame(2, $this->admin->execute(['SCARD', $this->raw('distinct', 'current')]));
        self::assertSame($currentDump, $this->dumpSet('current'));
        self::assertSame(1, $this->admin->execute(['SCARD', $this->raw('distinct', 'bridge')]));
        self::assertSame(1, $this->admin->execute(['SISMEMBER', $this->raw('distinct', 'bridge'), 'm3']));
        self::assertSame($previousDump, $this->dumpSet('previous'));
        self::assertLessThanOrEqual(
            0,
            ExactDecimal::compare(
                $this->expiryAt($this->raw('distinct', 'bridge')),
                ExactDecimal::min([$previousDataExpiry, $previousMetaExpiry]),
            ),
        );

        // Next ordinary bounded call on Current must succeed cleanly.
        $ordinaryRejected = $store->addDistinctBoundedWithSnapshotAt('current', 'c3', 600, 2, self::NOW_SECONDS);
        self::assertSame(2, $ordinaryRejected->count);
        self::assertFalse($ordinaryRejected->accepted);
        self::assertFalse($ordinaryRejected->added);
        self::assertSame(['c1', 'c2'], $ordinaryRejected->members);
    }

    /**
     * D69 pre-existing over-cap active Current must be rejected fail-closed before
     * any Current or Bridge mutation.
     */
    #[DataProvider('clientShapes')]
    public function testExistingOverCapActiveCurrentFailsClosedBeforeMutation(string $shape): void
    {
        $store = $this->storeForShape($shape);

        $store->addDistinctBoundedWithSnapshotAt('current', 'c1', 600, 2, self::NOW_SECONDS);
        $store->addDistinctBoundedWithSnapshotAt('current', 'c2', 600, 2, self::NOW_SECONDS);
        $store->addDistinctBoundedWithSnapshotAt('previous', 'p1', 600, 1, self::NOW_SECONDS);

        $currentDump = $this->dumpSet('current');
        $previousDump = $this->dumpSet('previous');

        $expectedClass = $shape === 'resp' ? RateLimiterException::class : \RedisException::class;

        try {
            $store->addDistinctBoundedWithSnapshotAcrossRotationAtMilliseconds(
                'current',
                'bridge',
                'previous',
                'new-alias',
                'p1',
                600,
                1,
                self::NOW_MS,
            );
            self::fail('Expected ' . $expectedClass . ' for over-cap active Current.');
        } catch (\Throwable $exception) {
            self::assertSame($expectedClass, $exception::class);
            self::assertStringContainsString('malformed current bounded state', $exception->getMessage());
        }

        self::assertSame($currentDump, $this->dumpSet('current'));
        self::assertSame($previousDump, $this->dumpSet('previous'));
        self::assertSame(0, $this->admin->execute(['EXISTS', $this->raw('distinct', 'bridge')]));
    }

    /**
     * D69 control: aliased Current===Previous stays read-only across both client shapes
     * while new members route to Bridge and bounded-count wrapper preserves the same cap.
     */
    #[DataProvider('clientShapes')]
    public function testAliasedRotationStaysReadOnlyAndBoundedCountWrapperPreservesCap(string $shape): void
    {
        $store = $this->storeForShape($shape);

        $store->addDistinctBoundedWithSnapshotAt('aliased', 'old', 600, 2, self::NOW_SECONDS);
        $beforeDump = $this->dumpSet('aliased');
        $beforeExpiry = $this->expiryAt($this->raw('distinct', 'aliased'));

        $known = $store->addDistinctBoundedAcrossRotationAtMilliseconds(
            'aliased',
            'aliased-bridge',
            'aliased',
            'new-alias',
            'old',
            600,
            2,
            self::NOW_MS,
        );
        self::assertSame(1, $known->count);
        self::assertTrue($known->accepted);
        self::assertSame($beforeDump, $this->dumpSet('aliased'));
        self::assertSame($beforeExpiry, $this->expiryAt($this->raw('distinct', 'aliased')));
        self::assertSame(0, $this->admin->execute(['EXISTS', $this->raw('distinct', 'aliased-bridge')]));

        $added = $store->addDistinctBoundedWithSnapshotAcrossRotationAtMilliseconds(
            'aliased',
            'aliased-bridge',
            'aliased',
            'second',
            'second-old',
            600,
            2,
            self::NOW_MS,
        );
        self::assertSame(2, $added->count);
        self::assertTrue($added->accepted);
        self::assertTrue($added->added);
        self::assertSame($beforeDump, $this->dumpSet('aliased'));
        self::assertSame(1, $this->admin->execute(['SCARD', $this->raw('distinct', 'aliased-bridge')]));

        $rejected = $store->addDistinctBoundedAcrossRotationAtMilliseconds(
            'aliased',
            'aliased-bridge',
            'aliased',
            'third',
            'third-old',
            600,
            2,
            self::NOW_MS,
        );
        self::assertSame(2, $rejected->count);
        self::assertFalse($rejected->accepted);
        self::assertSame($beforeDump, $this->dumpSet('aliased'));
        self::assertSame(1, $this->admin->execute(['SCARD', $this->raw('distinct', 'aliased-bridge')]));
    }

    /**
     * D69 control: when distinct Current has room (< cap), carry-forward still writes
     * into Current without refreshing Current's fixed initial TTL, and a logically
     * expired Current is replaced cleanly.
     */
    #[DataProvider('clientShapes')]
    public function testDistinctCurrentWithRoomAndExpiredCurrentControlsHold(string $shape): void
    {
        $store = $this->storeForShape($shape);

        // Seed Current at now=1000 with TTL=900 (expiresAt=1900), 1 of 2 members.
        $store->addDistinctBoundedWithSnapshotAt('current', 'c1', 900, 2, self::NOW_SECONDS);
        $currentInitialExpiry = $this->admin->execute(['HGET', $this->raw('distinct-meta', 'current'), 'expiresAt']);
        self::assertSame('1900', $currentInitialExpiry);

        // Seed Previous at now=1000 with TTL=600 (expiresAt=1600), 1 of 2 members.
        $store->addDistinctBoundedWithSnapshotAt('previous', 'p1', 600, 2, self::NOW_SECONDS);

        // Known member at now=1100 with shorter TTL=60: Current carries forward 'new-alias' without refreshing expiresAt=1900.
        $known = $store->addDistinctBoundedWithSnapshotAcrossRotationAtMilliseconds(
            'current',
            'bridge',
            'previous',
            'new-alias',
            'p1',
            60,
            2,
            '1100000',
        );
        self::assertSame(1, $known->count);
        self::assertTrue($known->accepted);
        self::assertFalse($known->added);
        self::assertSame(['p1'], $known->members);
        self::assertSame(1600, $known->expiresAt);
        self::assertSame(2, $this->admin->execute(['SCARD', $this->raw('distinct', 'current')]));
        self::assertSame('1900', $this->admin->execute(['HGET', $this->raw('distinct-meta', 'current'), 'expiresAt']));

        // Direct call on Current with shorter TTL=60 retains expiresAt=1900 (D70 retained-TTL control).
        $retained = $store->addDistinctBoundedWithSnapshotAt('current', 'c1', 60, 2, 1100);
        self::assertSame(2, $retained->count);
        self::assertTrue($retained->accepted);
        self::assertFalse($retained->added);
        self::assertSame(1900, $retained->expiresAt);

        // Logically expired Current (2 members when cap=1) is replaced cleanly on rotation.
        $store->addDistinctBoundedWithSnapshotAt('expired-cur', 'e1', 50, 2, self::NOW_SECONDS);
        $store->addDistinctBoundedWithSnapshotAt('expired-cur', 'e2', 50, 2, self::NOW_SECONDS);
        $store->addDistinctBoundedWithSnapshotAt('live-prev', 'old', 600, 1, self::NOW_SECONDS);

        $replaced = $store->addDistinctBoundedWithSnapshotAcrossRotationAtMilliseconds(
            'expired-cur',
            'expired-bridge',
            'live-prev',
            'fresh-alias',
            'old',
            600,
            1,
            '1100000',
        );
        self::assertSame(1, $replaced->count);
        self::assertTrue($replaced->accepted);
        self::assertFalse($replaced->added);
        self::assertSame(['old'], $replaced->members);
        self::assertSame(1, $this->admin->execute(['SCARD', $this->raw('distinct', 'expired-cur')]));
        self::assertSame(['fresh-alias'], $this->admin->execute(['SMEMBERS', $this->raw('distinct', 'expired-cur')]));
    }

    /**
     * D70 (F365-R1-01): when Previous is absent or logically expired, the rotation
     * wrapper executes its ordinary-state Current path where `$previousMember` bytes
     * already present in Current are an unrelated ordinary member, not a rotated alias.
     */
    #[DataProvider('clientShapes')]
    public function testRotationWrapperPreservesOrdinaryStateWhenPreviousIsAbsentOrExpired(string $shape): void
    {
        $store = $this->storeForShape($shape);

        // Case 1: Previous is absent; Current holds bytes equal to $previousMember, cap=2.
        $store->addDistinctBoundedWithSnapshotAt('ord-cur', 'previous-bytes', 600, 2, self::NOW_SECONDS);

        $added = $store->addDistinctBoundedWithSnapshotAcrossRotationAtMilliseconds(
            'ord-cur',
            'ord-bridge',
            'absent-prev',
            'current-bytes',
            'previous-bytes',
            600,
            2,
            self::NOW_MS,
        );
        self::assertSame(2, $added->count);
        self::assertTrue($added->accepted);
        self::assertTrue($added->added);
        self::assertSame(['current-bytes', 'previous-bytes'], $added->members);
        self::assertSame(self::NOW_SECONDS + 600, $added->expiresAt);

        $known = $store->addDistinctBoundedWithSnapshotAcrossRotationAtMilliseconds(
            'ord-cur',
            'ord-bridge',
            'absent-prev',
            'current-bytes',
            'previous-bytes',
            600,
            2,
            self::NOW_MS,
        );
        self::assertSame(2, $known->count);
        self::assertTrue($known->accepted);
        self::assertFalse($known->added);
        self::assertSame(['current-bytes', 'previous-bytes'], $known->members);

        // Case 2: Previous is logically expired (TTL=50 at now=1000, queried at now=1100);
        // Current is full at cap=1 holding bytes equal to $previousMember.
        $store->addDistinctBoundedWithSnapshotAt('exp-prev', 'old-prev', 50, 1, self::NOW_SECONDS);
        $store->addDistinctBoundedWithSnapshotAt('exp-cur', 'previous-bytes', 600, 1, self::NOW_SECONDS);

        $rejected = $store->addDistinctBoundedWithSnapshotAcrossRotationAtMilliseconds(
            'exp-cur',
            'exp-bridge',
            'exp-prev',
            'current-bytes',
            'previous-bytes',
            600,
            1,
            '1100000',
        );
        self::assertSame(1, $rejected->count);
        self::assertFalse($rejected->accepted);
        self::assertFalse($rejected->added);
        self::assertSame(['previous-bytes'], $rejected->members);
        self::assertSame(self::NOW_SECONDS + 600, $rejected->expiresAt);
    }
}
