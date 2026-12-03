<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Tests\Unit\Repository\Redis;

use Maatify\RateLimiter\DTO\CircuitBreakerStateDTO;
use Maatify\RateLimiter\Exception\RateLimiterException;
use Maatify\RateLimiter\Repository\Redis\CallableRedisCommandExecutor;
use Maatify\RateLimiter\Repository\Redis\RedisFullCapabilityStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RedisFullCapabilityStoreMalformedReplyTest extends TestCase
{
    /** @return iterable<string, array{mixed}> */
    public static function invalidBinaryFlags(): iterable
    {
        yield 'int 2' => [2];
        yield 'string 2' => ['2'];
        yield 'int -1' => [-1];
        yield 'string -1' => ['-1'];
    }

    #[DataProvider('invalidBinaryFlags')]
    public function testSaveIfVersionRejectsNonBinaryIntegerReply(mixed $reply): void
    {
        $store = $this->storeReturning($reply);
        try {
            $store->saveIfVersion('login', '', new CircuitBreakerStateDTO('CLOSED', [], 0, 0, 0, [], 0));
            self::fail('Expected RateLimiterException for malformed saveIfVersion reply.');
        } catch (\Throwable $e) {
            self::assertSame(RateLimiterException::class, $e::class);
        }
    }

    public function testSaveIfVersionAcceptsValidBinaryRepresentations(): void
    {
        $state = new CircuitBreakerStateDTO('CLOSED', [], 0, 0, 0, [], 0);
        self::assertFalse($this->storeReturning(0)->saveIfVersion('login', '', $state));
        self::assertFalse($this->storeReturning('0')->saveIfVersion('login', '', $state));
        self::assertTrue($this->storeReturning(1)->saveIfVersion('login', '', $state));
        self::assertTrue($this->storeReturning('1')->saveIfVersion('login', '', $state));
    }

    #[DataProvider('invalidBinaryFlags')]
    public function testAcquireProbeLeaseRejectsNonBinaryIntegerReply(mixed $reply): void
    {
        $store = $this->storeReturning($reply);
        try {
            $store->acquireProbeLease('login', 1_700_000_000, 30);
            self::fail('Expected RateLimiterException for malformed acquireProbeLease reply.');
        } catch (\Throwable $e) {
            self::assertSame(RateLimiterException::class, $e::class);
        }
    }

    public function testAcquireProbeLeaseAcceptsValidBinaryRepresentations(): void
    {
        self::assertFalse($this->storeReturning(0)->acquireProbeLease('login', 1_700_000_000, 30));
        self::assertFalse($this->storeReturning('0')->acquireProbeLease('login', 1_700_000_000, 30));
        self::assertTrue($this->storeReturning(1)->acquireProbeLease('login', 1_700_000_000, 30));
        self::assertTrue($this->storeReturning('1')->acquireProbeLease('login', 1_700_000_000, 30));
    }

    /** @return iterable<string, array{mixed}> */
    public static function malformedHardBlockCycleReplies(): iterable
    {
        yield 'invalid cycle flag 2' => [[2, 1, 0, 0]];
        yield 'invalid pause flag 2' => [[1, 1, 2, 0]];
        yield 'extra element' => [[1, 1, 0, 0, 99]];
        yield 'associative array' => [['a' => 1, 'b' => 1, 'c' => 0, 'd' => 0]];
    }

    #[DataProvider('malformedHardBlockCycleReplies')]
    public function testBlockWithCycleTrackingRejectsMalformedTuple(mixed $reply): void
    {
        $store = $this->storeReturning($reply);
        try {
            $store->blockWithCycleTracking('k', null, 2, 60, 1_700_000_000, 3600, 2, 600, 86400);
            self::fail('Expected RateLimiterException for malformed hard-block cycle reply.');
        } catch (\Throwable $e) {
            self::assertSame(RateLimiterException::class, $e::class);
        }
    }

    /** @return iterable<string, array{mixed}> */
    public static function malformedLifecycleReadReplies(): iterable
    {
        yield 'source 0' => [[0, 1, 1000, 1600, '1', '', '']];
        yield 'source 3' => [[3, 1, 1000, 1600, '1', '', '']];
        yield 'extra element' => [[1, 1, 1000, 1600, '1', '', '', 'extra']];
    }

    #[DataProvider('malformedLifecycleReadReplies')]
    public function testReadGenerationBoundScoreStateRejectsMalformedSourceOrArity(mixed $reply): void
    {
        $store = $this->storeReturning($reply);
        try {
            $store->readGenerationBoundScoreStateAtMilliseconds('k', null, '1700000000000');
            self::fail('Expected RateLimiterException for malformed lifecycle read reply.');
        } catch (\Throwable $e) {
            self::assertSame(RateLimiterException::class, $e::class);
        }
    }

    /** @return iterable<string, array{mixed}> */
    public static function malformedLifecycleMutateReplies(): iterable
    {
        yield 'truncated applied [1]' => [[1]];
        yield 'invalid flag 2' => [[2, 1, 1000, 1100, 1]];
        yield 'extra element' => [[1, 1, 1000, 1100, 1, 99]];
        yield 'miss with extra element' => [[0, 1]];
    }

    #[DataProvider('malformedLifecycleMutateReplies')]
    public function testMutateGenerationBoundScoreRejectsMalformedReply(mixed $reply): void
    {
        $store = $this->storeReturning($reply);
        try {
            $store->mutateGenerationBoundScoreAtMilliseconds('k', null, null, 600, 1, '1700000000000');
            self::fail('Expected RateLimiterException for malformed lifecycle mutation reply.');
        } catch (\Throwable $e) {
            self::assertSame(RateLimiterException::class, $e::class);
        }
    }

    /** @return iterable<string, array{mixed}> */
    public static function malformedLifecyclePublishReplies(): iterable
    {
        yield 'truncated [1]' => [[1]];
        yield 'legacy 9-tuple missing block level' => [[1, 1, 0, 0, 1700000060, 1, '0123456789abcdef0123456789abcdef', 1700000600, 1]];
        yield 'invalid applied flag 2' => [[1, 1, 0, 0, 1700000060, 2, '0123456789abcdef0123456789abcdef', 1700000600, 1, 2]];
        yield 'invalid cycle flag 2' => [[2, 1, 0, 0, 1700000060, 1, '0123456789abcdef0123456789abcdef', 1700000600, 1, 2]];
        yield 'invalid block level 7' => [[1, 1, 0, 0, 1700000060, 1, '0123456789abcdef0123456789abcdef', 1700000600, 1, 7]];
        yield 'miss with extra field' => [[0, 0]];
    }

    #[DataProvider('malformedLifecyclePublishReplies')]
    public function testBlockWithPunishmentLifecycleTrackingRejectsMalformedReply(mixed $reply): void
    {
        $store = $this->storeReturning($reply);
        try {
            $store->blockWithPunishmentLifecycleTrackingAt('k', null, 1, '0123456789abcdef0123456789abcdef', 2, 60, 3600, 2, 600, 86400, 1_700_000_000);
            self::fail('Expected RateLimiterException for malformed lifecycle publication reply.');
        } catch (\Throwable $e) {
            self::assertSame(RateLimiterException::class, $e::class);
        }
    }

    #[DataProvider('invalidBinaryFlags')]
    public function testClaimPostPunishmentReentryRejectsNonBinaryReply(mixed $reply): void
    {
        $store = $this->storeReturning($reply);
        try {
            $store->claimPostPunishmentReentryAtMilliseconds('k', null, '0123456789abcdef0123456789abcdef', '1700000000000');
            self::fail('Expected RateLimiterException for malformed claim reply.');
        } catch (\Throwable $e) {
            self::assertSame(RateLimiterException::class, $e::class);
        }
    }

    /** @return iterable<string, array{mixed}> */
    public static function malformedBoundedSnapshotReplies(): iterable
    {
        yield 'rejected yet added with member present' => [[1, 0, 1, '1100', 'member']];
        yield 'duplicate members' => [[2, 1, 1, '1100', 'member', 'member']];
        yield 'accepted without member' => [[1, 1, 0, '1100', 'other']];
        yield 'rejected below capacity' => [[1, 0, 0, '1100', 'other']];
        yield 'count exceeds maxDistinct' => [[3, 1, 1, '1100', 'member', 'a', 'b']];
        yield 'associative array' => [['c' => 1, 'a' => 1, 'add' => 1, 'e' => '1100', 'm' => 'member']];
    }

    #[DataProvider('malformedBoundedSnapshotReplies')]
    public function testAddDistinctBoundedWithSnapshotRejectsImpossibleSemantics(mixed $reply): void
    {
        $store = $this->storeReturning($reply);
        try {
            $store->addDistinctBoundedWithSnapshotAt('k', 'member', 600, 2, 1000);
            self::fail('Expected RateLimiterException for impossible bounded snapshot reply.');
        } catch (\Throwable $e) {
            self::assertSame(RateLimiterException::class, $e::class);
        }
    }

    private function storeReturning(mixed $reply): RedisFullCapabilityStore
    {
        return new RedisFullCapabilityStore(
            new CallableRedisCommandExecutor(static fn(array $command): mixed => $reply),
            'd41-test',
        );
    }
}
