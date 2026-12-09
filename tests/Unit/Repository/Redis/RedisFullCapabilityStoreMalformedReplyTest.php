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
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

final class RedisFullCapabilityStoreMalformedReplyTest extends TestCase
{
    private const LIFECYCLE_ID = '0123456789abcdef0123456789abcdef';

    private const NOW = 1_700_000_000;

    private const NOW_MS = '1700000000000';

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
            $store->acquireProbeLease('login', self::NOW, 30);
            self::fail('Expected RateLimiterException for malformed acquireProbeLease reply.');
        } catch (\Throwable $e) {
            self::assertSame(RateLimiterException::class, $e::class);
        }
    }

    public function testAcquireProbeLeaseAcceptsValidBinaryRepresentations(): void
    {
        self::assertFalse($this->storeReturning(0)->acquireProbeLease('login', self::NOW, 30));
        self::assertFalse($this->storeReturning('0')->acquireProbeLease('login', self::NOW, 30));
        self::assertTrue($this->storeReturning(1)->acquireProbeLease('login', self::NOW, 30));
        self::assertTrue($this->storeReturning('1')->acquireProbeLease('login', self::NOW, 30));
    }

    #[DataProvider('invalidBinaryFlags')]
    public function testClaimPostPunishmentReentryRejectsMalformedReply(mixed $reply): void
    {
        $store = $this->storeReturning($reply);
        try {
            $store->claimPostPunishmentReentryAtMilliseconds('k', null, self::LIFECYCLE_ID, self::NOW_MS);
            self::fail('Expected RateLimiterException for malformed claim reply.');
        } catch (\Throwable $e) {
            self::assertSame(RateLimiterException::class, $e::class);
        }
    }

    public function testClaimPostPunishmentReentryAcceptsValidBinaryRepresentations(): void
    {
        self::assertFalse($this->storeReturning(0)->claimPostPunishmentReentryAtMilliseconds('k', null, self::LIFECYCLE_ID, self::NOW_MS));
        self::assertFalse($this->storeReturning('0')->claimPostPunishmentReentryAtMilliseconds('k', null, self::LIFECYCLE_ID, self::NOW_MS));
        self::assertTrue($this->storeReturning(1)->claimPostPunishmentReentryAtMilliseconds('k', null, self::LIFECYCLE_ID, self::NOW_MS));
        self::assertTrue($this->storeReturning('1')->claimPostPunishmentReentryAtMilliseconds('k', null, self::LIFECYCLE_ID, self::NOW_MS));

        // R6-a: normal false miss with unmatchable id stays false (no pre-dispatch short-circuit).
        self::assertFalse($this->storeReturning(0)->claimPostPunishmentReentryAtMilliseconds('k', null, 'bad-id', self::NOW_MS));
        self::assertFalse($this->storeReturning('0')->claimPostPunishmentReentryAtMilliseconds('k', null, 'bad-id', self::NOW_MS));
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function contradictoryClaimReplies(): iterable
    {
        yield 'int 1 with non-hex id' => [1, 'bad-id'];
        yield 'string 1 with non-hex id' => ['1', 'bad-id'];
        yield 'int 1 with uppercase hex id' => [1, strtoupper(self::LIFECYCLE_ID)];
        yield 'string 1 with short hex id' => ['1', '0123456789abcdef'];
    }

    #[DataProvider('contradictoryClaimReplies')]
    public function testClaimPostPunishmentReentryRejectsSuccessForUnmatchableLifecycleId(mixed $reply, string $lifecycleId): void
    {
        $store = $this->storeReturning($reply);
        try {
            $store->claimPostPunishmentReentryAtMilliseconds('k', null, $lifecycleId, self::NOW_MS);
            self::fail('Expected RateLimiterException when claim returns 1 for an unmatchable lifecycle id.');
        } catch (\Throwable $e) {
            self::assertSame(RateLimiterException::class, $e::class);
        }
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
        yield 'pauseActivated without newCycle and zero pauseUntil' => [[0, 1, 1, 0]];
        yield 'pauseActivated with newCycle but zero pauseUntil' => [[1, 2, 1, 0]];
        yield 'pauseActivated without newCycle even with future pauseUntil' => [[0, 2, 1, self::NOW + 600]];
        yield 'pauseActivated with cycleCount below threshold' => [[1, 1, 1, self::NOW + 600]];
        yield 'pauseActivated with mismatched pauseUntil' => [[1, 2, 1, self::NOW + 599]];
        yield 'newCycle with zero cycleCount' => [[1, 0, 0, 0]];
        yield 'expired positive pauseUntil at now' => [[0, 1, 0, self::NOW]];
        yield 'expired positive pauseUntil before now' => [[0, 1, 0, self::NOW - 1]];
        yield 'newCycle reaching threshold without active pause or activation' => [[1, 2, 0, 0]];
        yield 'non-canonical leading-zero cycleCount' => [[1, '01', 0, 0]];
        yield 'non-canonical leading-zero pauseUntil' => [[0, 1, 0, '0' . (self::NOW + 600)]];
    }

    #[DataProvider('malformedHardBlockCycleReplies')]
    public function testBlockWithCycleTrackingRejectsMalformedTuple(mixed $reply): void
    {
        $store = $this->storeReturning($reply);
        try {
            $store->blockWithCycleTracking('k', null, 2, 60, self::NOW, 3600, 2, 600, 86400);
            self::fail('Expected RateLimiterException for malformed hard-block cycle reply.');
        } catch (\Throwable $e) {
            self::assertSame(RateLimiterException::class, $e::class);
        }
    }

    public function testBlockWithCycleTrackingAcceptsValidIntStringAndExistingActivePauseTuples(): void
    {
        $activated = $this->storeReturning([1, 2, 1, self::NOW + 600])->blockWithCycleTracking('k', null, 2, 60, self::NOW, 3600, 2, 600, 86400);
        self::assertTrue($activated->newCycle);
        self::assertSame(2, $activated->cycleCount);
        self::assertTrue($activated->pauseActivated);
        self::assertSame(self::NOW + 600, $activated->pauseUntil);

        $fromStrings = $this->storeReturning(['0', '1', '0', '0'])->blockWithCycleTracking('k', null, 2, 60, self::NOW, 3600, 2, 600, 86400);
        self::assertFalse($fromStrings->newCycle);
        self::assertSame(1, $fromStrings->cycleCount);
        self::assertFalse($fromStrings->pauseActivated);
        self::assertSame(0, $fromStrings->pauseUntil);

        // Existing active pause preserved with pauseActivated=false
        $existingPause = $this->storeReturning([0, 2, 0, self::NOW + 450])->blockWithCycleTracking('k', null, 2, 60, self::NOW, 3600, 2, 600, 86400);
        self::assertFalse($existingPause->newCycle);
        self::assertFalse($existingPause->pauseActivated);
        self::assertSame(self::NOW + 450, $existingPause->pauseUntil);

        // On 64-bit, pauseUntil at exact Lua ZSET retention boundary (9007199254740991 - 86400) is accepted, while 1 above or > exactMax is rejected.
        if (PHP_INT_SIZE >= 8) {
            $atRetentionMax = $this->storeReturning([0, 1, 0, '9007199254654591'])->blockWithCycleTracking('k', null, 2, 60, self::NOW, 3600, 2, 600, 86400);
            self::assertSame(9_007_199_254_654_591, $atRetentionMax->pauseUntil);

            foreach (['9007199254654592', '9007199254740992'] as $outOfDomain) {
                try {
                    $this->storeReturning([0, 1, 0, $outOfDomain])->blockWithCycleTracking('k', null, 2, 60, self::NOW, 3600, 2, 600, 86400);
                    self::fail('Expected RateLimiterException for ordinary-cycle pauseUntil outside Lua exact retention domain: ' . $outOfDomain);
                } catch (\Throwable $e) {
                    self::assertSame(RateLimiterException::class, $e::class);
                }
            }
        }
    }

    /** @return iterable<string, array{mixed, ?string}> */
    public static function malformedLifecycleReadReplies(): iterable
    {
        $liveExpiry = (string) (self::NOW + 600);
        $updated = (string) self::NOW;
        yield 'non-array scalar' => ['absent', null];
        yield 'truncated 6-tuple' => [[1, '1', $updated, $liveExpiry, '1', ''], null];
        yield 'extra 8-tuple' => [[1, '1', $updated, $liveExpiry, '1', '', '', 'extra'], null];
        yield 'associative array' => [['source' => 1, 'value' => 1, 'u' => self::NOW, 'e' => self::NOW + 600, 'g' => '1', 'id' => '', 'eu' => ''], null];
        yield 'source 0' => [[0, '1', $updated, $liveExpiry, '1', '', ''], null];
        yield 'source 3' => [[3, '1', $updated, $liveExpiry, '1', '', ''], null];
        yield 'source -1' => [[-1, '1', $updated, $liveExpiry, '1', '', ''], null];
        yield 'source leading zero 01' => [['01', '1', $updated, $liveExpiry, '1', '', ''], null];
        yield 'source previous when previousKey is null' => [[2, '1', $updated, $liveExpiry, '1', '', ''], null];
        yield 'source previous when previousKey equals currentKey' => [[2, '1', $updated, $liveExpiry, '1', '', ''], 'k'];
        yield 'logically expired at caller clock' => [[1, '1', (string) (self::NOW - 10), (string) self::NOW, '1', '', ''], null];
        yield 'logically expired before caller clock' => [[1, '1', '1000', '1600', '1', '', ''], null];
        yield 'negative updatedAt' => [[1, '1', '-1', $liveExpiry, '1', '', ''], null];
        yield 'non-positive expiry' => [[1, '1', '0', '0', '1', '', ''], null];
        yield 'expiry before updatedAt' => [[1, '1', (string) (self::NOW + 700), $liveExpiry, '1', '', ''], null];
        yield 'non-positive generation 0' => [[1, '1', $updated, $liveExpiry, '0', '', ''], null];
        yield 'non-canonical generation 01' => [[1, '1', $updated, $liveExpiry, '01', '', ''], null];
        yield 'non-canonical score value 01' => [[1, '01', $updated, $liveExpiry, '1', '', ''], null];
        yield 'non-canonical updatedAt 00' => [[1, '1', '00', $liveExpiry, '1', '', ''], null];
        yield 'non-canonical expiry leading zero' => [[1, '1', $updated, '0' . $liveExpiry, '1', '', ''], null];
        yield 'legacy with evidence' => [[1, '1', $updated, $liveExpiry, '', self::LIFECYCLE_ID, $liveExpiry], null];
        yield 'partial evidence id only' => [[1, '1', $updated, $liveExpiry, '1', self::LIFECYCLE_ID, ''], null];
        yield 'partial evidence until only' => [[1, '1', $updated, $liveExpiry, '1', '', $liveExpiry], null];
        yield 'malformed evidence id' => [[1, '1', $updated, $liveExpiry, '1', 'not-a-32-hex-id', $liveExpiry], null];
        yield 'mismatched evidence expiry' => [[1, '1', $updated, $liveExpiry, '1', self::LIFECYCLE_ID, (string) (self::NOW + 601)], null];
        yield 'null field' => [[1, '1', $updated, $liveExpiry, null, '', ''], null];
    }

    #[DataProvider('malformedLifecycleReadReplies')]
    public function testReadGenerationBoundScoreStateRejectsMalformedReply(mixed $reply, ?string $previousKey): void
    {
        $store = $this->storeReturning($reply);
        try {
            $store->readGenerationBoundScoreStateAtMilliseconds('k', $previousKey, self::NOW_MS);
            self::fail('Expected RateLimiterException for malformed lifecycle read reply.');
        } catch (\Throwable $e) {
            self::assertSame(RateLimiterException::class, $e::class);
        }
    }

    public function testReadGenerationBoundScoreStateAcceptsValidAbsenceCurrentPreviousAndLegacy(): void
    {
        self::assertNull($this->storeReturning([])->readGenerationBoundScoreStateAtMilliseconds('k', null, self::NOW_MS));

        $liveExpiry = self::NOW + 600;
        $current = $this->storeReturning([1, '5', (string) self::NOW, (string) $liveExpiry, '2', self::LIFECYCLE_ID, (string) $liveExpiry])
            ->readGenerationBoundScoreStateAtMilliseconds('k', null, self::NOW_MS);
        self::assertNotNull($current);
        self::assertSame(GenerationBoundScoreStateDTO::SOURCE_CURRENT, $current->source);
        self::assertSame(5, $current->value);
        self::assertSame(self::NOW, $current->updatedAt);
        self::assertSame($liveExpiry, $current->expiresAt);
        self::assertSame(2, $current->generation);
        self::assertSame(self::LIFECYCLE_ID, $current->postPunishmentReentry?->id);
        self::assertSame($liveExpiry, $current->postPunishmentReentry->validUntil);

        $previousLegacy = $this->storeReturning(['2', 3, self::NOW, $liveExpiry, '', '', ''])
            ->readGenerationBoundScoreStateAtMilliseconds('k', 'prev', self::NOW_MS);
        self::assertNotNull($previousLegacy);
        self::assertSame(GenerationBoundScoreStateDTO::SOURCE_PREVIOUS, $previousLegacy->source);
        self::assertSame(3, $previousLegacy->value);
        self::assertNull($previousLegacy->generation);
        self::assertNull($previousLegacy->postPunishmentReentry);
    }

    /** @return iterable<string, array{mixed, ?GenerationBoundScoreStateDTO}> */
    public static function malformedLifecycleMutateReplies(): iterable
    {
        $liveExpiry = self::NOW + 600;
        $expectedGen1 = new GenerationBoundScoreStateDTO(GenerationBoundScoreStateDTO::SOURCE_CURRENT, 4, self::NOW, $liveExpiry, 1);
        $expectedLegacy = new GenerationBoundScoreStateDTO(GenerationBoundScoreStateDTO::SOURCE_CURRENT, 4, self::NOW, $liveExpiry, null);
        $expectedPrevious = new GenerationBoundScoreStateDTO(GenerationBoundScoreStateDTO::SOURCE_PREVIOUS, 4, self::NOW - 10, $liveExpiry, 1);

        yield 'non-array scalar' => [0, null];
        yield 'empty array' => [[], null];
        yield 'truncated applied [1]' => [[1], null];
        yield 'miss with extra element' => [[0, 1], null];
        yield '5-tuple with flag 0' => [[0, 5, self::NOW, $liveExpiry, 1], null];
        yield 'invalid flag 2' => [[2, 5, self::NOW, $liveExpiry, 1], null];
        yield 'invalid flag -1' => [[-1, 5, self::NOW, $liveExpiry, 1], null];
        yield 'invalid flag leading zero 01' => [['01', 5, self::NOW, $liveExpiry, 1], null];
        yield 'extra 6-tuple' => [[1, 5, self::NOW, $liveExpiry, 1, 99], null];
        yield 'associative miss' => [['flag' => 0], null];
        yield 'associative applied' => [['f' => 1, 'v' => 5, 'u' => self::NOW, 'e' => $liveExpiry, 'g' => 1], null];
        yield 'non-positive generation' => [[1, 5, self::NOW, $liveExpiry, 0], null];
        yield 'generation 2 when expectedState is null' => [[1, 5, self::NOW, $liveExpiry, 2], null];
        yield 'generation 2 when expectedState is legacy' => [[1, 5, self::NOW, $liveExpiry, 2], $expectedLegacy];
        yield 'generation 3 when expectedState is gen 1' => [[1, 5, self::NOW, $liveExpiry, 3], $expectedGen1];
        yield 'applied Previous source when previousKey is null' => [[1, 5, self::NOW, $liveExpiry, 2], $expectedPrevious];
        yield 'mismatched value' => [[1, 99, self::NOW, $liveExpiry, 1], null];
        yield 'mismatched updatedAt' => [[1, 5, self::NOW - 1, $liveExpiry, 1], null];
        yield 'create-from-empty wrong expiry off by +1s' => [[1, 5, self::NOW, $liveExpiry + 1, 1], null];
        yield 'create-from-empty wrong expiry off by -1s' => [[1, 5, self::NOW, $liveExpiry - 1, 1], null];
        yield 'expired expiresAt at caller clock' => [[1, 5, self::NOW, self::NOW, 1], null];
        yield 'mismatched expiresAt on fenced mutation' => [[1, 5, self::NOW, $liveExpiry + 1, 2], $expectedGen1];
        yield 'expiry before updatedAt' => [[1, 5, self::NOW, self::NOW - 10, 1], null];
        yield 'negative updatedAt' => [[1, 5, -1, $liveExpiry, 1], null];
        yield 'non-canonical generation 01' => [[1, 5, self::NOW, $liveExpiry, '01'], null];
        yield 'non-canonical value 05' => [[1, '05', self::NOW, $liveExpiry, 1], null];
        yield 'float value' => [[1, 5.0, self::NOW, $liveExpiry, 1], null];
    }

    #[DataProvider('malformedLifecycleMutateReplies')]
    public function testMutateGenerationBoundScoreRejectsMalformedReply(mixed $reply, ?GenerationBoundScoreStateDTO $expectedState): void
    {
        $store = $this->storeReturning($reply);
        try {
            $store->mutateGenerationBoundScoreAtMilliseconds('k', null, $expectedState, 600, 5, self::NOW_MS);
            self::fail('Expected RateLimiterException for malformed lifecycle mutation reply.');
        } catch (\Throwable $e) {
            self::assertSame(RateLimiterException::class, $e::class);
        }
    }

    public function testMutateGenerationBoundScoreAcceptsValidMissAndAppliedRepresentations(): void
    {
        self::assertFalse($this->storeReturning([0])->mutateGenerationBoundScoreAtMilliseconds('k', null, null, 600, 5, self::NOW_MS)->applied);
        self::assertFalse($this->storeReturning(['0'])->mutateGenerationBoundScoreAtMilliseconds('k', null, null, 600, 5, self::NOW_MS)->applied);

        $liveExpiry = self::NOW + 600;
        $created = $this->storeReturning([1, 5, self::NOW, $liveExpiry, 1])
            ->mutateGenerationBoundScoreAtMilliseconds('k', null, null, 600, 5, self::NOW_MS);
        self::assertTrue($created->applied);
        self::assertSame(5, $created->state?->value);
        self::assertSame(self::NOW, $created->state->updatedAt);
        self::assertSame($liveExpiry, $created->state->expiresAt);
        self::assertSame(1, $created->state->generation);

        // Subsecond caller clock rounds create-from-empty expiry up by 1s.
        $createdSubsecond = $this->storeReturning([1, 5, self::NOW, $liveExpiry + 1, 1])
            ->mutateGenerationBoundScoreAtMilliseconds('k', null, null, 600, 5, '1700000000001');
        self::assertTrue($createdSubsecond->applied);
        self::assertSame($liveExpiry + 1, $createdSubsecond->state?->expiresAt);

        $expectedGen1 = new GenerationBoundScoreStateDTO(GenerationBoundScoreStateDTO::SOURCE_CURRENT, 4, self::NOW - 10, $liveExpiry, 1);
        $advanced = $this->storeReturning(['1', '5', (string) self::NOW, (string) $liveExpiry, '2'])
            ->mutateGenerationBoundScoreAtMilliseconds('k', null, $expectedGen1, 600, 5, self::NOW_MS);
        self::assertTrue($advanced->applied);
        self::assertSame(2, $advanced->state?->generation);
        self::assertSame($liveExpiry, $advanced->state->expiresAt);

        $expectedLegacy = new GenerationBoundScoreStateDTO(GenerationBoundScoreStateDTO::SOURCE_CURRENT, 4, self::NOW - 10, $liveExpiry, null);
        $upgraded = $this->storeReturning(['1', '5', (string) self::NOW, (string) $liveExpiry, '1'])
            ->mutateGenerationBoundScoreAtMilliseconds('k', null, $expectedLegacy, 600, 5, self::NOW_MS);
        self::assertTrue($upgraded->applied);
        self::assertSame(1, $upgraded->state?->generation);

        // R6-b controls: Previous expectedState with previousKey=null keeps ordinary [0] conflict, while supplying previousKey succeeds.
        $expectedPrevious = new GenerationBoundScoreStateDTO(GenerationBoundScoreStateDTO::SOURCE_PREVIOUS, 4, self::NOW - 10, $liveExpiry, 1);
        self::assertFalse(
            $this->storeReturning([0])->mutateGenerationBoundScoreAtMilliseconds('k', null, $expectedPrevious, 600, 5, self::NOW_MS)->applied,
        );
        $fromPrevious = $this->storeReturning([1, 5, self::NOW, $liveExpiry, 2])
            ->mutateGenerationBoundScoreAtMilliseconds('k', 'prev', $expectedPrevious, 600, 5, self::NOW_MS);
        self::assertTrue($fromPrevious->applied);
        self::assertSame(2, $fromPrevious->state?->generation);
    }

    public function testMutateGenerationBoundScoreRejectsUnroundedCreateExpiryOnSubsecondClock(): void
    {
        $store = $this->storeReturning([1, 5, self::NOW, self::NOW + 600, 1]);
        try {
            $store->mutateGenerationBoundScoreAtMilliseconds('k', null, null, 600, 5, '1700000000001');
            self::fail('Expected RateLimiterException when create-from-empty expiry omits subsecond ceil.');
        } catch (\Throwable $e) {
            self::assertSame(RateLimiterException::class, $e::class);
        }
    }

    /** @return iterable<string, array{mixed, int}> reply, requestedLevel */
    public static function malformedLifecyclePublishReplies(): iterable
    {
        $blockExp = self::NOW + 60;
        $scoreExp = self::NOW + 600;
        yield 'non-array scalar' => [0, 2];
        yield 'empty array' => [[], 2];
        yield 'truncated [1]' => [[1], 2];
        yield 'miss with extra field' => [[0, 0], 2];
        yield 'associative miss' => [['flag' => 0], 2];
        yield 'legacy 9-tuple missing block level' => [[1, 1, 0, 0, $blockExp, 1, self::LIFECYCLE_ID, $scoreExp, 1], 2];
        yield 'extra 11-tuple' => [[1, 1, 0, 0, $blockExp, 1, self::LIFECYCLE_ID, $scoreExp, 1, 2, 'extra'], 2];
        yield 'applied flag 0 in 10-tuple' => [[1, 1, 0, 0, $blockExp, 0, self::LIFECYCLE_ID, $scoreExp, 1, 2], 2];
        yield 'invalid applied flag 2' => [[1, 1, 0, 0, $blockExp, 2, self::LIFECYCLE_ID, $scoreExp, 1, 2], 2];
        yield 'invalid applied flag -1' => [[1, 1, 0, 0, $blockExp, -1, self::LIFECYCLE_ID, $scoreExp, 1, 2], 2];
        yield 'invalid cycle flag 2' => [[2, 1, 0, 0, $blockExp, 1, self::LIFECYCLE_ID, $scoreExp, 1, 2], 2];
        yield 'invalid pause flag 2' => [[1, 1, 2, 0, $blockExp, 1, self::LIFECYCLE_ID, $scoreExp, 1, 2], 2];
        yield 'invalid block level 1' => [[1, 1, 0, 0, $blockExp, 1, self::LIFECYCLE_ID, $scoreExp, 1, 1], 2];
        yield 'invalid block level 7' => [[1, 1, 0, 0, $blockExp, 1, self::LIFECYCLE_ID, $scoreExp, 1, 7], 2];
        yield 'mismatched published generation 2 when expected 1' => [[1, 1, 0, 0, $blockExp, 1, self::LIFECYCLE_ID, $scoreExp, 2, 2], 2];
        yield 'downgraded block level L2 when L3 requested' => [[1, 1, 0, 0, $blockExp, 1, self::LIFECYCLE_ID, $scoreExp, 1, 2], 3];
        yield 'same-level shorter block expiry' => [[1, 1, 0, 0, self::NOW + 30, 1, self::LIFECYCLE_ID, $scoreExp, 1, 2], 2];
        yield 'expired block at caller now' => [[1, 1, 0, 0, self::NOW, 1, self::LIFECYCLE_ID, $scoreExp, 1, 3], 2];
        yield 'expired score at caller now' => [[1, 1, 0, 0, $blockExp, 1, self::LIFECYCLE_ID, self::NOW, 1, 2], 2];
        yield 'pauseActivated without newCycle and zero pauseUntil' => [[0, 1, 1, 0, $blockExp, 1, self::LIFECYCLE_ID, $scoreExp, 1, 2], 2];
        yield 'pauseActivated with newCycle and zero pauseUntil' => [[1, 2, 1, 0, $blockExp, 1, self::LIFECYCLE_ID, $scoreExp, 1, 2], 2];
        yield 'newCycle reaching threshold without active pause or activation' => [[1, 2, 0, 0, $blockExp, 1, self::LIFECYCLE_ID, $scoreExp, 1, 2], 2];
        yield 'newCycle with stronger retained block contradicts active block' => [[1, 1, 0, 0, $blockExp, 1, self::LIFECYCLE_ID, $scoreExp, 1, 3], 2];
        yield 'newCycle with same-level longer expiry contradicts active block' => [[1, 1, 0, 0, $blockExp + 10, 1, self::LIFECYCLE_ID, $scoreExp, 1, 2], 2];
        yield 'expired positive pauseUntil' => [[0, 1, 0, self::NOW, $blockExp, 1, self::LIFECYCLE_ID, $scoreExp, 1, 2], 2];
        yield 'non-canonical generation 01' => [[1, 1, 0, 0, $blockExp, 1, self::LIFECYCLE_ID, $scoreExp, '01', 2], 2];
        yield 'non-canonical block level 02' => [[1, 1, 0, 0, $blockExp, 1, self::LIFECYCLE_ID, $scoreExp, 1, '02'], 2];
        yield 'malformed lifecycle id' => [[1, 1, 0, 0, $blockExp, 1, 'bad-id', $scoreExp, 1, 2], 2];
        yield 'non-positive block expiry' => [[1, 1, 0, 0, 0, 1, self::LIFECYCLE_ID, $scoreExp, 1, 2], 2];
        yield 'non-positive score expiry' => [[1, 1, 0, 0, $blockExp, 1, self::LIFECYCLE_ID, 0, 1, 2], 2];
        yield 'non-positive generation' => [[1, 1, 0, 0, $blockExp, 1, self::LIFECYCLE_ID, $scoreExp, 0, 2], 2];
        yield 'negative cycle count' => [[1, -1, 0, 0, $blockExp, 1, self::LIFECYCLE_ID, $scoreExp, 1, 2], 2];
        yield 'negative pause expiry' => [[1, 1, 0, -1, $blockExp, 1, self::LIFECYCLE_ID, $scoreExp, 1, 2], 2];
    }

    #[DataProvider('malformedLifecyclePublishReplies')]
    public function testBlockWithPunishmentLifecycleTrackingRejectsMalformedReply(mixed $reply, int $requestedLevel): void
    {
        $store = $this->storeReturning($reply);
        try {
            $store->blockWithPunishmentLifecycleTrackingAt('k', null, 1, self::LIFECYCLE_ID, $requestedLevel, 60, 3600, 2, 600, 86400, self::NOW);
            self::fail('Expected RateLimiterException for malformed lifecycle publication reply.');
        } catch (\Throwable $e) {
            self::assertSame(RateLimiterException::class, $e::class);
        }
    }

    public function testBlockWithPunishmentLifecycleTrackingAcceptsValidMissIntAndStringAppliedTuples(): void
    {
        self::assertFalse(
            $this->storeReturning([0])->blockWithPunishmentLifecycleTrackingAt('k', null, 1, self::LIFECYCLE_ID, 2, 60, 3600, 2, 600, 86400, self::NOW)->applied,
        );
        self::assertFalse(
            $this->storeReturning(['0'])->blockWithPunishmentLifecycleTrackingAt('k', null, 1, self::LIFECYCLE_ID, 2, 60, 3600, 2, 600, 86400, self::NOW)->applied,
        );

        // Native int applied control (with newly activated pause)
        $fromInts = $this->storeReturning([1, 2, 1, self::NOW + 600, self::NOW + 60, 1, self::LIFECYCLE_ID, self::NOW + 3600, 1, 2])
            ->blockWithPunishmentLifecycleTrackingAt('k', null, 1, self::LIFECYCLE_ID, 2, 60, 3600, 2, 600, 86400, self::NOW);
        self::assertTrue($fromInts->applied);
        self::assertTrue($fromInts->cycle?->newCycle);
        self::assertTrue($fromInts->cycle->pauseActivated);
        self::assertSame(self::NOW + 600, $fromInts->cycle->pauseUntil);
        self::assertSame(2, $fromInts->block?->level);
        self::assertSame(self::NOW + 60, $fromInts->block->expiresAt);

        // String-reply applied control with stronger retained L3 (shorter expiry than requested L2 is valid when level > requested) and existing active pause
        $fromStrings = $this->storeReturning(['0', '2', '0', (string) (self::NOW + 500), (string) (self::NOW + 30), '1', self::LIFECYCLE_ID, (string) (self::NOW + 3600), '1', '3'])
            ->blockWithPunishmentLifecycleTrackingAt('k', null, 1, self::LIFECYCLE_ID, 2, 60, 3600, 2, 600, 86400, self::NOW);
        self::assertTrue($fromStrings->applied);
        self::assertFalse($fromStrings->cycle?->newCycle);
        self::assertFalse($fromStrings->cycle->pauseActivated);
        self::assertSame(self::NOW + 500, $fromStrings->cycle->pauseUntil);
        self::assertSame(3, $fromStrings->block?->level);
        self::assertSame(self::NOW + 30, $fromStrings->block->expiresAt);
        self::assertSame(self::LIFECYCLE_ID, $fromStrings->postPunishmentReentry?->id);
        self::assertSame(self::NOW + 3600, $fromStrings->postPunishmentReentry->validUntil);

        // On 64-bit, retained block expiry beyond backend decimal max (9223372036854775) is rejected while exact max is accepted.
        if (PHP_INT_SIZE >= 8) {
            $atBackendMax = $this->storeReturning([0, 1, 0, 0, '9223372036854775', 1, self::LIFECYCLE_ID, self::NOW + 3600, 1, 3])
                ->blockWithPunishmentLifecycleTrackingAt('k', null, 1, self::LIFECYCLE_ID, 2, 60, 3600, 2, 600, 86400, self::NOW);
            self::assertTrue($atBackendMax->applied);
            self::assertSame(9_223_372_036_854_775, $atBackendMax->block?->expiresAt);

            try {
                $this->storeReturning([0, 1, 0, 0, '9223372036854776', 1, self::LIFECYCLE_ID, self::NOW + 3600, 1, 3])
                    ->blockWithPunishmentLifecycleTrackingAt('k', null, 1, self::LIFECYCLE_ID, 2, 60, 3600, 2, 600, 86400, self::NOW);
                self::fail('Expected RateLimiterException for block expiry above backend decimal max.');
            } catch (\Throwable $e) {
                self::assertSame(RateLimiterException::class, $e::class);
            }

            // PauseUntil exact Lua ZSET retention boundary (9007199254740991 - 86400) is accepted, while 1 above or > exactMax is rejected.
            $atPauseRetentionMax = $this->storeReturning([0, 1, 0, '9007199254654591', self::NOW + 60, 1, self::LIFECYCLE_ID, self::NOW + 3600, 1, 2])
                ->blockWithPunishmentLifecycleTrackingAt('k', null, 1, self::LIFECYCLE_ID, 2, 60, 3600, 2, 600, 86400, self::NOW);
            self::assertTrue($atPauseRetentionMax->applied);
            self::assertSame(9_007_199_254_654_591, $atPauseRetentionMax->cycle?->pauseUntil);

            foreach (['9007199254654592', '9007199254740992'] as $outOfDomain) {
                try {
                    $this->storeReturning([0, 1, 0, $outOfDomain, self::NOW + 60, 1, self::LIFECYCLE_ID, self::NOW + 3600, 1, 2])
                        ->blockWithPunishmentLifecycleTrackingAt('k', null, 1, self::LIFECYCLE_ID, 2, 60, 3600, 2, 600, 86400, self::NOW);
                    self::fail('Expected RateLimiterException for publication pauseUntil outside Lua exact retention domain: ' . $outOfDomain);
                } catch (\Throwable $e) {
                    self::assertSame(RateLimiterException::class, $e::class);
                }
            }

            // R6-c / R7-b: publication inputs that deterministically fail Lua's 2^53 - 1 preflight (now + duration > 9007199254740991)
            // cannot produce a valid applied reply OR an ordinary [0]/['0'] miss.
            foreach ([
                'applied stronger retained' => [0, 1, 0, 0, self::NOW + 30, 1, self::LIFECYCLE_ID, self::NOW + 600, 1, 3],
                'ordinary int miss [0]' => [0],
                'ordinary string miss ["0"]' => ['0'],
            ] as $caseLabel => $impossibleReply) {
                try {
                    $this->storeReturning($impossibleReply)
                        ->blockWithPunishmentLifecycleTrackingAt('k', null, 1, self::LIFECYCLE_ID, 2, 9_007_199_254_740_991, 3600, 2, 600, 86400, self::NOW);
                    self::fail('Expected RateLimiterException when publication duration overflows Lua exact domain (' . $caseLabel . ').');
                } catch (\Throwable $e) {
                    self::assertSame(RateLimiterException::class, $e::class, $caseLabel);
                }
            }

            // R6-c / R7-b controls: exact boundary now + duration === 9007199254740991 remains valid for both applied stronger-retained L3 and ordinary [0]/['0'] miss.
            $atLuaExactBoundary = $this->storeReturning([0, 1, 0, 0, self::NOW + 30, 1, self::LIFECYCLE_ID, self::NOW + 600, 1, 3])
                ->blockWithPunishmentLifecycleTrackingAt('k', null, 1, self::LIFECYCLE_ID, 2, 9_007_199_254_740_991 - self::NOW, 3600, 2, 600, 86400, self::NOW);
            self::assertTrue($atLuaExactBoundary->applied);
            self::assertSame(3, $atLuaExactBoundary->block?->level);

            self::assertFalse(
                $this->storeReturning([0])
                    ->blockWithPunishmentLifecycleTrackingAt('k', null, 1, self::LIFECYCLE_ID, 2, 9_007_199_254_740_991 - self::NOW, 3600, 2, 600, 86400, self::NOW)->applied,
            );
            self::assertFalse(
                $this->storeReturning(['0'])
                    ->blockWithPunishmentLifecycleTrackingAt('k', null, 1, self::LIFECYCLE_ID, 2, 9_007_199_254_740_991 - self::NOW, 3600, 2, 600, 86400, self::NOW)->applied,
            );

            // R14 (D41): when applied publication declares newCycle=true, HARD_BLOCK guarantees latestCycle >= now and
            // enforces latestCycle + cycleWindowSeconds <= 9007199254740991 before write; exact boundary is accepted,
            // first value above boundary is rejected, while ordinary [0]/['0'] conflict and applied retained-block
            // newCycle=false remain valid.
            $cycleWindowAtMax = 9_007_199_254_740_991 - self::NOW;
            $cycleWindowAboveMax = $cycleWindowAtMax + 1;

            $newCycleAtMax = $this->storeReturning([1, 1, 0, 0, self::NOW + 60, 1, self::LIFECYCLE_ID, self::NOW + 3600, 1, 2])
                ->blockWithPunishmentLifecycleTrackingAt('k', null, 1, self::LIFECYCLE_ID, 2, 60, $cycleWindowAtMax, 2, 600, 86400, self::NOW);
            self::assertTrue($newCycleAtMax->applied);
            self::assertTrue($newCycleAtMax->cycle?->newCycle);

            try {
                $this->storeReturning([1, 1, 0, 0, self::NOW + 60, 1, self::LIFECYCLE_ID, self::NOW + 3600, 1, 2])
                    ->blockWithPunishmentLifecycleTrackingAt('k', null, 1, self::LIFECYCLE_ID, 2, 60, $cycleWindowAboveMax, 2, 600, 86400, self::NOW);
                self::fail('Expected RateLimiterException when newCycle=true and now + cycleWindowSeconds exceeds 2^53 - 1.');
            } catch (\Throwable $e) {
                self::assertSame(RateLimiterException::class, $e::class);
            }

            self::assertFalse(
                $this->storeReturning([0])
                    ->blockWithPunishmentLifecycleTrackingAt('k', null, 1, self::LIFECYCLE_ID, 2, 60, $cycleWindowAboveMax, 2, 600, 86400, self::NOW)->applied,
            );
            self::assertFalse(
                $this->storeReturning(['0'])
                    ->blockWithPunishmentLifecycleTrackingAt('k', null, 1, self::LIFECYCLE_ID, 2, 60, $cycleWindowAboveMax, 2, 600, 86400, self::NOW)->applied,
            );

            $retainedNoNewCycleAboveWindow = $this->storeReturning([0, 1, 0, 0, self::NOW + 30, 1, self::LIFECYCLE_ID, self::NOW + 3600, 1, 3])
                ->blockWithPunishmentLifecycleTrackingAt('k', null, 1, self::LIFECYCLE_ID, 2, 60, $cycleWindowAboveMax, 2, 600, 86400, self::NOW);
            self::assertTrue($retainedNoNewCycleAboveWindow->applied);
            self::assertFalse($retainedNoNewCycleAboveWindow->cycle?->newCycle);
            self::assertSame(3, $retainedNoNewCycleAboveWindow->block?->level);
        }
    }

    #[Group('php32')]
    public function testNativeOverflowDoesNotWaiveAppliedResultConditionsOnActual32BitPhp(): void
    {
        $nearMax32 = 2_147_483_600;
        $max32 = 2_147_483_647;
        $blockExpiry10 = 2_147_483_610;

        if (PHP_INT_SIZE < 8) {
            // Same-level publication where now + duration (2147483660) overflows 32-bit int cannot validly return a 32-bit expiry.
            try {
                $this->storeReturning([0, 1, 0, 0, $max32, 1, self::LIFECYCLE_ID, $max32, 1, 2])
                    ->blockWithPunishmentLifecycleTrackingAt('k', null, 1, self::LIFECYCLE_ID, 2, 60, 3600, 2, 600, 86400, $nearMax32);
                self::fail('Expected RateLimiterException for same-level publication when requested expiry overflows native int.');
            } catch (\Throwable $e) {
                self::assertSame(RateLimiterException::class, $e::class);
            }

            // Stronger retained L3 block whose own expiry fits 32-bit int stays valid even when unused requested L2 expiry overflows.
            $strongerRetained = $this->storeReturning([0, 1, 0, 0, $max32, 1, self::LIFECYCLE_ID, $max32, 1, 3])
                ->blockWithPunishmentLifecycleTrackingAt('k', null, 1, self::LIFECYCLE_ID, 2, 60, 3600, 2, 600, 86400, $nearMax32);
            self::assertTrue($strongerRetained->applied);
            self::assertSame(3, $strongerRetained->block?->level);
            self::assertSame($max32, $strongerRetained->block->expiresAt);

            // Coherent publication tuple isolating activated-pause overflow: block level/expiry match requested (L2, now+10=2147483610),
            // generation=1, scoreExpiry=max32, newCycle=true/count=2/activated=true; ONLY now+pauseSeconds (now+60) overflows 32-bit int.
            try {
                $this->storeReturning([1, 2, 1, $max32, $blockExpiry10, 1, self::LIFECYCLE_ID, $max32, 1, 2])
                    ->blockWithPunishmentLifecycleTrackingAt('k', null, 1, self::LIFECYCLE_ID, 2, 10, 3600, 2, 60, 86400, $nearMax32);
                self::fail('Expected RateLimiterException for activated pause when now + pauseSeconds overflows native int.');
            } catch (\Throwable $e) {
                self::assertSame(RateLimiterException::class, $e::class);
            }

            // Coherent representable activated-pause positive control on 32-bit (now + 47 = 2147483647 fits 32-bit int).
            $validActivated = $this->storeReturning([1, 2, 1, $max32, $blockExpiry10, 1, self::LIFECYCLE_ID, $max32, 1, 2])
                ->blockWithPunishmentLifecycleTrackingAt('k', null, 1, self::LIFECYCLE_ID, 2, 10, 3600, 2, 47, 86400, $nearMax32);
            self::assertTrue($validActivated->applied);
            self::assertTrue($validActivated->cycle?->pauseActivated);
            self::assertSame($max32, $validActivated->cycle->pauseUntil);
            self::assertSame(2, $validActivated->block?->level);
            self::assertSame($blockExpiry10, $validActivated->block->expiresAt);

            // Create-from-empty mutation where now + ttl overflows 32-bit int cannot validly return a 32-bit expiry.
            try {
                $this->storeReturning([1, 5, $nearMax32, $max32, 1])
                    ->mutateGenerationBoundScoreAtMilliseconds('k', null, null, 600, 5, '2147483600000');
                self::fail('Expected RateLimiterException for create-from-empty mutation when expected expiry overflows native int.');
            } catch (\Throwable $e) {
                self::assertSame(RateLimiterException::class, $e::class);
            }
        } else {
            // 64-bit controls: stronger retained L3 with shorter expiry and representable activated pause both succeed.
            $strongerRetained = $this->storeReturning([0, 1, 0, 0, $max32, 1, self::LIFECYCLE_ID, $max32, 1, 3])
                ->blockWithPunishmentLifecycleTrackingAt('k', null, 1, self::LIFECYCLE_ID, 2, 60, 3600, 2, 600, 86400, $nearMax32);
            self::assertTrue($strongerRetained->applied);
            self::assertSame(3, $strongerRetained->block?->level);
            self::assertSame($max32, $strongerRetained->block->expiresAt);

            $validActivated = $this->storeReturning([1, 2, 1, $max32, $blockExpiry10, 1, self::LIFECYCLE_ID, $max32, 1, 2])
                ->blockWithPunishmentLifecycleTrackingAt('k', null, 1, self::LIFECYCLE_ID, 2, 10, 3600, 2, 47, 86400, $nearMax32);
            self::assertTrue($validActivated->applied);
            self::assertTrue($validActivated->cycle?->pauseActivated);
            self::assertSame($max32, $validActivated->cycle->pauseUntil);
        }
    }

    /** @return iterable<string, array{string, callable(RedisFullCapabilityStore): mixed}> */
    public static function allSevenCommandPaths(): iterable
    {
        $state = new CircuitBreakerStateDTO('CLOSED', [], 0, 0, 0, [], 0);
        yield 'saveIfVersion' => ['saveIfVersion', static fn(RedisFullCapabilityStore $s): bool => $s->saveIfVersion('login', '', $state)];
        yield 'acquireProbeLease' => ['acquireProbeLease', static fn(RedisFullCapabilityStore $s): bool => $s->acquireProbeLease('login', self::NOW, 30)];
        yield 'claimPostPunishmentReentry' => ['claimPostPunishmentReentry', static fn(RedisFullCapabilityStore $s): bool => $s->claimPostPunishmentReentryAtMilliseconds('k', null, self::LIFECYCLE_ID, self::NOW_MS)];
        yield 'blockWithCycleTracking' => ['blockWithCycleTracking', static fn(RedisFullCapabilityStore $s): mixed => $s->blockWithCycleTracking('k', null, 2, 60, self::NOW, 3600, 2, 600, 86400)];
        yield 'readGenerationBoundScoreState' => ['readGenerationBoundScoreState', static fn(RedisFullCapabilityStore $s): mixed => $s->readGenerationBoundScoreStateAtMilliseconds('k', null, self::NOW_MS)];
        yield 'mutateGenerationBoundScore' => ['mutateGenerationBoundScore', static fn(RedisFullCapabilityStore $s): mixed => $s->mutateGenerationBoundScoreAtMilliseconds('k', null, null, 600, 1, self::NOW_MS)];
        yield 'blockWithPunishmentLifecycleTracking' => ['blockWithPunishmentLifecycleTracking', static fn(RedisFullCapabilityStore $s): mixed => $s->blockWithPunishmentLifecycleTrackingAt('k', null, 1, self::LIFECYCLE_ID, 2, 60, 3600, 2, 600, 86400, self::NOW)];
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
