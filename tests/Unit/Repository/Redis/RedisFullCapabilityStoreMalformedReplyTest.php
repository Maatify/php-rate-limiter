<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Tests\Unit\Repository\Redis;

use Maatify\RateLimiter\DTO\CircuitBreakerStateDTO;
use Maatify\RateLimiter\DTO\GenerationBoundScoreStateDTO;
use Maatify\RateLimiter\Exception\BackendFailureException;
use Maatify\RateLimiter\Exception\RateLimiterException;
use Maatify\RateLimiter\Repository\Redis\CallableRedisCommandExecutor;
use Maatify\RateLimiter\Repository\Redis\RedisFullCapabilityStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RedisFullCapabilityStoreMalformedReplyTest extends TestCase
{
    private const LIFECYCLE_ID = '0123456789abcdef0123456789abcdef';

    /** @return iterable<string, array{mixed}> */
    public static function invalidBinaryFlags(): iterable
    {
        yield 'int 2' => [2];
        yield 'string 2' => ['2'];
        yield 'int -1' => [-1];
        yield 'string -1' => ['-1'];
        yield 'leading zero string 01' => ['01'];
        yield 'leading zero string 00' => ['00'];
        yield 'negative zero string' => ['-0'];
        yield 'bool true' => [true];
        yield 'bool false' => [false];
        yield 'null' => [null];
        yield 'float 1.0' => [1.0];
        yield 'empty array' => [[]];
        yield 'non-numeric string' => ['OK'];
    }

    #[DataProvider('invalidBinaryFlags')]
    public function testSaveIfVersionRejectsMalformedReply(mixed $reply): void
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
    public function testAcquireProbeLeaseRejectsMalformedReply(mixed $reply): void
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

    #[DataProvider('invalidBinaryFlags')]
    public function testClaimPostPunishmentReentryRejectsMalformedReply(mixed $reply): void
    {
        $store = $this->storeReturning($reply);
        try {
            $store->claimPostPunishmentReentryAtMilliseconds('k', null, self::LIFECYCLE_ID, '1700000000000');
            self::fail('Expected RateLimiterException for malformed claim reply.');
        } catch (\Throwable $e) {
            self::assertSame(RateLimiterException::class, $e::class);
        }
    }

    public function testClaimPostPunishmentReentryAcceptsValidBinaryRepresentations(): void
    {
        self::assertFalse($this->storeReturning(0)->claimPostPunishmentReentryAtMilliseconds('k', null, self::LIFECYCLE_ID, '1700000000000'));
        self::assertFalse($this->storeReturning('0')->claimPostPunishmentReentryAtMilliseconds('k', null, self::LIFECYCLE_ID, '1700000000000'));
        self::assertTrue($this->storeReturning(1)->claimPostPunishmentReentryAtMilliseconds('k', null, self::LIFECYCLE_ID, '1700000000000'));
        self::assertTrue($this->storeReturning('1')->claimPostPunishmentReentryAtMilliseconds('k', null, self::LIFECYCLE_ID, '1700000000000'));
    }

    /** @return iterable<string, array{mixed}> */
    public static function malformedHardBlockCycleReplies(): iterable
    {
        yield 'non-array scalar' => [1];
        yield 'truncated 3-tuple' => [[1, 1, 0]];
        yield 'extra 5-tuple' => [[1, 1, 0, 0, 99]];
        yield 'associative array' => [['a' => 1, 'b' => 1, 'c' => 0, 'd' => 0]];
        yield 'invalid cycle flag 2' => [[2, 1, 0, 0]];
        yield 'invalid cycle flag -1' => [[-1, 1, 0, 0]];
        yield 'invalid cycle flag 01' => [['01', 1, 0, 0]];
        yield 'invalid pause flag 2' => [[1, 1, 2, 0]];
        yield 'invalid pause flag -1' => [[1, 1, -1, 0]];
        yield 'negative cycle count' => [[1, -1, 0, 0]];
        yield 'negative pauseUntil' => [[1, 1, 0, -5]];
        yield 'float count' => [[1, 1.5, 0, 0]];
        yield 'null field' => [[1, 1, 0, null]];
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

    public function testBlockWithCycleTrackingAcceptsValidIntAndStringTuples(): void
    {
        $fromInts = $this->storeReturning([1, 2, 1, 1_700_000_600])->blockWithCycleTracking('k', null, 2, 60, 1_700_000_000, 3600, 2, 600, 86400);
        self::assertTrue($fromInts->newCycle);
        self::assertSame(2, $fromInts->cycleCount);
        self::assertTrue($fromInts->pauseActivated);
        self::assertSame(1_700_000_600, $fromInts->pauseUntil);

        $fromStrings = $this->storeReturning(['0', '1', '0', '0'])->blockWithCycleTracking('k', null, 2, 60, 1_700_000_000, 3600, 2, 600, 86400);
        self::assertFalse($fromStrings->newCycle);
        self::assertSame(1, $fromStrings->cycleCount);
        self::assertFalse($fromStrings->pauseActivated);
        self::assertSame(0, $fromStrings->pauseUntil);
    }

    /** @return iterable<string, array{mixed}> */
    public static function malformedLifecycleReadReplies(): iterable
    {
        yield 'non-array scalar' => ['absent'];
        yield 'truncated 6-tuple' => [[1, 1, 1000, 1600, '1', '']];
        yield 'extra 8-tuple' => [[1, 1, 1000, 1600, '1', '', '', 'extra']];
        yield 'associative array' => [['source' => 1, 'value' => 1, 'u' => 1000, 'e' => 1600, 'g' => '1', 'id' => '', 'eu' => '']];
        yield 'source 0' => [[0, 1, 1000, 1600, '1', '', '']];
        yield 'source 3' => [[3, 1, 1000, 1600, '1', '', '']];
        yield 'source -1' => [[-1, 1, 1000, 1600, '1', '', '']];
        yield 'source leading zero 01' => [['01', 1, 1000, 1600, '1', '', '']];
        yield 'negative updatedAt' => [[1, 1, -1, 1600, '1', '', '']];
        yield 'non-positive expiry' => [[1, 1, 0, 0, '1', '', '']];
        yield 'expiry before updatedAt' => [[1, 1, 1700, 1600, '1', '', '']];
        yield 'non-positive generation 0' => [[1, 1, 1000, 1600, '0', '', '']];
        yield 'legacy with evidence' => [[1, 1, 1000, 1600, '', self::LIFECYCLE_ID, '1600']];
        yield 'partial evidence id only' => [[1, 1, 1000, 1600, '1', self::LIFECYCLE_ID, '']];
        yield 'partial evidence until only' => [[1, 1, 1000, 1600, '1', '', '1600']];
        yield 'malformed evidence id' => [[1, 1, 1000, 1600, '1', 'not-a-32-hex-id', '1600']];
        yield 'mismatched evidence expiry' => [[1, 1, 1000, 1600, '1', self::LIFECYCLE_ID, '1601']];
        yield 'null field' => [[1, 1, 1000, 1600, null, '', '']];
    }

    #[DataProvider('malformedLifecycleReadReplies')]
    public function testReadGenerationBoundScoreStateRejectsMalformedReply(mixed $reply): void
    {
        $store = $this->storeReturning($reply);
        try {
            $store->readGenerationBoundScoreStateAtMilliseconds('k', null, '1700000000000');
            self::fail('Expected RateLimiterException for malformed lifecycle read reply.');
        } catch (\Throwable $e) {
            self::assertSame(RateLimiterException::class, $e::class);
        }
    }

    public function testReadGenerationBoundScoreStateAcceptsValidAbsenceCurrentPreviousAndLegacy(): void
    {
        self::assertNull($this->storeReturning([])->readGenerationBoundScoreStateAtMilliseconds('k', null, '1700000000000'));

        $current = $this->storeReturning([1, '5', '1000', '1600', '2', self::LIFECYCLE_ID, '1600'])
            ->readGenerationBoundScoreStateAtMilliseconds('k', null, '1700000000000');
        self::assertNotNull($current);
        self::assertSame(GenerationBoundScoreStateDTO::SOURCE_CURRENT, $current->source);
        self::assertSame(5, $current->value);
        self::assertSame(2, $current->generation);
        self::assertSame(self::LIFECYCLE_ID, $current->postPunishmentReentry?->id);
        self::assertSame(1600, $current->postPunishmentReentry->validUntil);

        $previousLegacy = $this->storeReturning(['2', 3, 1000, 1600, '', '', ''])
            ->readGenerationBoundScoreStateAtMilliseconds('k', 'prev', '1700000000000');
        self::assertNotNull($previousLegacy);
        self::assertSame(GenerationBoundScoreStateDTO::SOURCE_PREVIOUS, $previousLegacy->source);
        self::assertNull($previousLegacy->generation);
        self::assertNull($previousLegacy->postPunishmentReentry);
    }

    /** @return iterable<string, array{mixed}> */
    public static function malformedLifecycleMutateReplies(): iterable
    {
        yield 'non-array scalar' => [0];
        yield 'empty array' => [[]];
        yield 'truncated applied [1]' => [[1]];
        yield 'miss with extra element' => [[0, 1]];
        yield '5-tuple with flag 0' => [[0, 1, 1000, 1100, 1]];
        yield 'invalid flag 2' => [[2, 1, 1000, 1100, 1]];
        yield 'invalid flag -1' => [[-1, 1, 1000, 1100, 1]];
        yield 'invalid flag leading zero 01' => [['01', 1, 1000, 1100, 1]];
        yield 'extra 6-tuple' => [[1, 1, 1000, 1100, 1, 99]];
        yield 'associative miss' => [['flag' => 0]];
        yield 'associative applied' => [['f' => 1, 'v' => 1, 'u' => 1000, 'e' => 1100, 'g' => 1]];
        yield 'non-positive generation' => [[1, 1, 1000, 1100, 0]];
        yield 'expiry before updatedAt' => [[1, 1, 1200, 1100, 1]];
        yield 'negative updatedAt' => [[1, 1, -1, 1100, 1]];
        yield 'float value' => [[1, 1.5, 1000, 1100, 1]];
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

    public function testMutateGenerationBoundScoreAcceptsValidMissAndAppliedRepresentations(): void
    {
        self::assertFalse($this->storeReturning([0])->mutateGenerationBoundScoreAtMilliseconds('k', null, null, 600, 1, '1700000000000')->applied);
        self::assertFalse($this->storeReturning(['0'])->mutateGenerationBoundScoreAtMilliseconds('k', null, null, 600, 1, '1700000000000')->applied);

        $fromInts = $this->storeReturning([1, 5, 1000, 1600, 2])->mutateGenerationBoundScoreAtMilliseconds('k', null, null, 600, 5, '1700000000000');
        self::assertTrue($fromInts->applied);
        self::assertSame(5, $fromInts->state?->value);
        self::assertSame(2, $fromInts->state->generation);

        $fromStrings = $this->storeReturning(['1', '5', '1000', '1600', '2'])->mutateGenerationBoundScoreAtMilliseconds('k', null, null, 600, 5, '1700000000000');
        self::assertTrue($fromStrings->applied);
        self::assertSame(1600, $fromStrings->state?->expiresAt);
    }

    /** @return iterable<string, array{mixed}> */
    public static function malformedLifecyclePublishReplies(): iterable
    {
        yield 'non-array scalar' => [0];
        yield 'empty array' => [[]];
        yield 'truncated [1]' => [[1]];
        yield 'miss with extra field' => [[0, 0]];
        yield 'associative miss' => [['flag' => 0]];
        yield 'legacy 9-tuple missing block level' => [[1, 1, 0, 0, 1_700_000_060, 1, self::LIFECYCLE_ID, 1_700_000_600, 1]];
        yield 'extra 11-tuple' => [[1, 1, 0, 0, 1_700_000_060, 1, self::LIFECYCLE_ID, 1_700_000_600, 1, 2, 'extra']];
        yield 'applied flag 0 in 10-tuple' => [[1, 1, 0, 0, 1_700_000_060, 0, self::LIFECYCLE_ID, 1_700_000_600, 1, 2]];
        yield 'invalid applied flag 2' => [[1, 1, 0, 0, 1_700_000_060, 2, self::LIFECYCLE_ID, 1_700_000_600, 1, 2]];
        yield 'invalid applied flag -1' => [[1, 1, 0, 0, 1_700_000_060, -1, self::LIFECYCLE_ID, 1_700_000_600, 1, 2]];
        yield 'invalid cycle flag 2' => [[2, 1, 0, 0, 1_700_000_060, 1, self::LIFECYCLE_ID, 1_700_000_600, 1, 2]];
        yield 'invalid pause flag 2' => [[1, 1, 2, 0, 1_700_000_060, 1, self::LIFECYCLE_ID, 1_700_000_600, 1, 2]];
        yield 'invalid block level 1' => [[1, 1, 0, 0, 1_700_000_060, 1, self::LIFECYCLE_ID, 1_700_000_600, 1, 1]];
        yield 'invalid block level 7' => [[1, 1, 0, 0, 1_700_000_060, 1, self::LIFECYCLE_ID, 1_700_000_600, 1, 7]];
        yield 'malformed lifecycle id' => [[1, 1, 0, 0, 1_700_000_060, 1, 'bad-id', 1_700_000_600, 1, 2]];
        yield 'non-positive block expiry' => [[1, 1, 0, 0, 0, 1, self::LIFECYCLE_ID, 1_700_000_600, 1, 2]];
        yield 'non-positive score expiry' => [[1, 1, 0, 0, 1_700_000_060, 1, self::LIFECYCLE_ID, 0, 1, 2]];
        yield 'non-positive generation' => [[1, 1, 0, 0, 1_700_000_060, 1, self::LIFECYCLE_ID, 1_700_000_600, 0, 2]];
        yield 'negative cycle count' => [[1, -1, 0, 0, 1_700_000_060, 1, self::LIFECYCLE_ID, 1_700_000_600, 1, 2]];
        yield 'negative pause expiry' => [[1, 1, 0, -1, 1_700_000_060, 1, self::LIFECYCLE_ID, 1_700_000_600, 1, 2]];
    }

    #[DataProvider('malformedLifecyclePublishReplies')]
    public function testBlockWithPunishmentLifecycleTrackingRejectsMalformedReply(mixed $reply): void
    {
        $store = $this->storeReturning($reply);
        try {
            $store->blockWithPunishmentLifecycleTrackingAt('k', null, 1, self::LIFECYCLE_ID, 2, 60, 3600, 2, 600, 86400, 1_700_000_000);
            self::fail('Expected RateLimiterException for malformed lifecycle publication reply.');
        } catch (\Throwable $e) {
            self::assertSame(RateLimiterException::class, $e::class);
        }
    }

    public function testBlockWithPunishmentLifecycleTrackingAcceptsValidMissAndActualRetainedBlockTuple(): void
    {
        self::assertFalse(
            $this->storeReturning([0])->blockWithPunishmentLifecycleTrackingAt('k', null, 1, self::LIFECYCLE_ID, 2, 60, 3600, 2, 600, 86400, 1_700_000_000)->applied,
        );
        self::assertFalse(
            $this->storeReturning(['0'])->blockWithPunishmentLifecycleTrackingAt('k', null, 1, self::LIFECYCLE_ID, 2, 60, 3600, 2, 600, 86400, 1_700_000_000)->applied,
        );

        // D40: reply carries actual retained L3/1700000300 even though requested candidate was L2/60s.
        $applied = $this->storeReturning(['0', '1', '0', '0', '1700000300', '1', self::LIFECYCLE_ID, '1700000600', '1', '3'])
            ->blockWithPunishmentLifecycleTrackingAt('k', null, 1, self::LIFECYCLE_ID, 2, 60, 3600, 2, 600, 86400, 1_700_000_000);
        self::assertTrue($applied->applied);
        self::assertFalse($applied->cycle?->newCycle);
        self::assertSame(3, $applied->block?->level);
        self::assertSame(1_700_000_300, $applied->block->expiresAt);
        self::assertSame(self::LIFECYCLE_ID, $applied->postPunishmentReentry?->id);
        self::assertSame(1_700_000_600, $applied->postPunishmentReentry->validUntil);
    }

    /** @return iterable<string, array{string, callable(RedisFullCapabilityStore): mixed}> */
    public static function allSevenCommandPaths(): iterable
    {
        $state = new CircuitBreakerStateDTO('CLOSED', [], 0, 0, 0, [], 0);
        yield 'saveIfVersion' => ['saveIfVersion', static fn(RedisFullCapabilityStore $s): bool => $s->saveIfVersion('login', '', $state)];
        yield 'acquireProbeLease' => ['acquireProbeLease', static fn(RedisFullCapabilityStore $s): bool => $s->acquireProbeLease('login', 1_700_000_000, 30)];
        yield 'claimPostPunishmentReentry' => ['claimPostPunishmentReentry', static fn(RedisFullCapabilityStore $s): bool => $s->claimPostPunishmentReentryAtMilliseconds('k', null, self::LIFECYCLE_ID, '1700000000000')];
        yield 'blockWithCycleTracking' => ['blockWithCycleTracking', static fn(RedisFullCapabilityStore $s): mixed => $s->blockWithCycleTracking('k', null, 2, 60, 1_700_000_000, 3600, 2, 600, 86400)];
        yield 'readGenerationBoundScoreState' => ['readGenerationBoundScoreState', static fn(RedisFullCapabilityStore $s): mixed => $s->readGenerationBoundScoreStateAtMilliseconds('k', null, '1700000000000')];
        yield 'mutateGenerationBoundScore' => ['mutateGenerationBoundScore', static fn(RedisFullCapabilityStore $s): mixed => $s->mutateGenerationBoundScoreAtMilliseconds('k', null, null, 600, 1, '1700000000000')];
        yield 'blockWithPunishmentLifecycleTracking' => ['blockWithPunishmentLifecycleTracking', static fn(RedisFullCapabilityStore $s): mixed => $s->blockWithPunishmentLifecycleTrackingAt('k', null, 1, self::LIFECYCLE_ID, 2, 60, 3600, 2, 600, 86400, 1_700_000_000)];
    }

    /** @param callable(RedisFullCapabilityStore): mixed $call */
    #[DataProvider('allSevenCommandPaths')]
    public function testGenuineBackendFailureAndUnknownThrowablePropagateUnchanged(string $label, callable $call): void
    {
        $backendError = new BackendFailureException('redis connection lost');
        $backendStore = $this->storeThrowing($backendError);
        try {
            $call($backendStore);
            self::fail($label . ': expected BackendFailureException.');
        } catch (\Throwable $e) {
            self::assertSame($backendError, $e, $label);
        }

        $unknownError = new \RuntimeException('unexpected driver error');
        $unknownStore = $this->storeThrowing($unknownError);
        try {
            $call($unknownStore);
            self::fail($label . ': expected RuntimeException.');
        } catch (\Throwable $e) {
            self::assertSame($unknownError, $e, $label);
        }
    }

    private function storeReturning(mixed $reply): RedisFullCapabilityStore
    {
        return new RedisFullCapabilityStore(
            new CallableRedisCommandExecutor(static fn(array $command): mixed => $reply),
            'd41-test',
        );
    }

    private function storeThrowing(\Throwable $exception): RedisFullCapabilityStore
    {
        return new RedisFullCapabilityStore(
            new CallableRedisCommandExecutor(static function (array $command) use ($exception): never {
                throw $exception;
            }),
            'd41-test',
        );
    }
}
