<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Tests\Integration\Redis;

use DateTimeImmutable;
use DateTimeZone;
use Maatify\RateLimiter\Builder\RateLimiterBuilder;
use Maatify\RateLimiter\Command\RateLimitCommand;
use Maatify\RateLimiter\Config\RateLimiterConfig;
use Maatify\RateLimiter\Contract\FailureSignalEmitterInterface;
use Maatify\RateLimiter\DTO\FailureSignalDTO;
use Maatify\RateLimiter\DTO\RateLimitContextDTO;
use Maatify\RateLimiter\DTO\RateLimitResultDTO;
use Maatify\RateLimiter\Exception\RateLimiterException;
use Maatify\RateLimiter\Repository\Redis\RedisFullCapabilityStore;
use Maatify\RateLimiter\Tests\Support\Redis\RespRedisCommandExecutor;
use Maatify\SharedCommon\Contracts\ClockInterface;
use PHPUnit\Framework\TestCase;

final class Group2LifecycleAndCorrelationRedisTest extends TestCase
{
    private const NOW = 1_800_000_000;
    private const NAMESPACE = 'u5-g2';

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

    public function testD39LifecycleReadRejectsPresentEmptyGeneration(): void
    {
        $scoreKey = $this->physicalKey('score', 'd39-empty-gen');
        $this->executor->execute(['HSET', $scoreKey, 'value', '5', 'updatedAt', (string) self::NOW, 'generation', '']);
        $this->executor->execute(['EXPIRE', $scoreKey, '600']);

        $this->expectException(RateLimiterException::class);
        $this->store->readGenerationBoundScoreStateAtMilliseconds('d39-empty-gen', null, self::NOW . '000');
    }

    public function testD39LifecycleMutateRejectsMalformedEvidenceGeneration(): void
    {
        $created = $this->store->mutateGenerationBoundScoreAtMilliseconds('d39-mut', null, null, 600, 3, self::NOW . '000');
        self::assertTrue($created->applied);
        $scoreKey = $this->physicalKey('score', 'd39-mut');
        $this->executor->execute([
            'HSET',
            $scoreKey,
            'reentryId',
            str_repeat('a', 32),
            'reentryValidUntil',
            (string) (self::NOW + 600),
            'reentryGeneration',
            '-1',
        ]);

        $this->expectException(RateLimiterException::class);
        $this->store->mutateGenerationBoundScoreAtMilliseconds('d39-mut', null, $created->state, 600, 4, (self::NOW + 1) . '000');
    }

    public function testD40LifecyclePublicationReturnsRetainedStrongerBlockInDto(): void
    {
        $created = $this->store->mutateGenerationBoundScoreAtMilliseconds('d40-key', null, null, 86400, 5, self::NOW . '000');
        self::assertTrue($created->applied);

        $first = $this->store->blockWithPunishmentLifecycleTrackingAt(
            'd40-key',
            null,
            1,
            str_repeat('1', 32),
            3,
            300,
            3600,
            2,
            600,
            86400,
            self::NOW,
        );
        self::assertTrue($first->applied);
        self::assertNotNull($first->block);
        self::assertSame(3, $first->block->level);
        self::assertSame(self::NOW + 300, $first->block->expiresAt);

        // Request weaker L2 for 60s on same generation: stronger L3/NOW+300 is retained.
        $second = $this->store->blockWithPunishmentLifecycleTrackingAt(
            'd40-key',
            null,
            1,
            str_repeat('2', 32),
            2,
            60,
            3600,
            2,
            600,
            86400,
            self::NOW + 5,
        );
        self::assertTrue($second->applied);
        self::assertNotNull($second->block);
        self::assertSame(3, $second->block->level);
        self::assertSame(self::NOW + 300, $second->block->expiresAt);
        self::assertSame(str_repeat('1', 32), $second->postPunishmentReentry?->id);
    }

    public function testD61ConsumedLifecycleIdentityCannotBeReclaimedAcrossOuterSecretRotation(): void
    {
        $id = str_repeat('b', 32);
        $created = $this->store->mutateGenerationBoundScoreAtMilliseconds('k-old', null, null, 86400, 5, self::NOW . '000');
        self::assertTrue($created->applied);
        $pub = $this->store->blockWithPunishmentLifecycleTrackingAt(
            'k-old',
            null,
            1,
            $id,
            2,
            60,
            3600,
            2,
            600,
            86400,
            self::NOW,
        );
        self::assertTrue($pub->applied);

        // Claim BEFORE rotation (block ended at NOW + 60).
        self::assertTrue($this->store->claimPostPunishmentReentryAtMilliseconds('k-old', null, $id, (self::NOW + 61) . '000'));

        // Replay AFTER outer-secret rotation (k-new current, k-old previous): must return false!
        self::assertFalse($this->store->claimPostPunishmentReentryAtMilliseconds('k-new', 'k-old', $id, (self::NOW + 62) . '000'));

        // Positive control: unclaimed Previous lifecycle can be claimed once after rotation, then false on replay.
        $id2 = str_repeat('c', 32);
        $this->store->mutateGenerationBoundScoreAtMilliseconds('k-old-2', null, null, 86400, 5, self::NOW . '000');
        $this->store->blockWithPunishmentLifecycleTrackingAt('k-old-2', null, 1, $id2, 2, 60, 3600, 2, 600, 86400, self::NOW);
        self::assertTrue($this->store->claimPostPunishmentReentryAtMilliseconds('k-new-2', 'k-old-2', $id2, (self::NOW + 61) . '000'));
        self::assertFalse($this->store->claimPostPunishmentReentryAtMilliseconds('k-new-2', 'k-old-2', $id2, (self::NOW + 62) . '000'));
    }

    public function testD69RotatedSnapshotNeverGrowsCurrentBeyondConfiguredCapacity(): void
    {
        $this->store->addDistinctBoundedWithSnapshotAt('d69-cur', 'other', 600, 1, self::NOW);
        $this->store->addDistinctBoundedWithSnapshotAt('d69-prev', 'old', 600, 1, self::NOW);

        $rotated = $this->store->addDistinctBoundedWithSnapshotAcrossRotationAtMilliseconds(
            'd69-cur',
            'd69-bridge',
            'd69-prev',
            'new-alias',
            'old',
            600,
            1,
            self::NOW . '000',
        );
        self::assertTrue($rotated->accepted);
        self::assertFalse($rotated->added);
        self::assertSame(1, $rotated->count);

        // Subsequent ordinary bounded call on Current with cap=1 must NOT fail as malformed over-cap state.
        $ordinary = $this->store->addDistinctBoundedWithSnapshotAt('d69-cur', 'other', 600, 1, self::NOW);
        self::assertTrue($ordinary->accepted);
        self::assertSame(1, $ordinary->count);
    }

    public function testD72PauseUnionArithmeticPreservesExactSecondsNearLuaIntegerBound(): void
    {
        if (PHP_INT_SIZE < 8) {
            self::markTestSkipped('64-bit integer bound test.');
        }

        $prevStart = 9_007_199_254_568_187;
        $curStart = 9_007_199_254_654_590;
        $now = 9_007_199_254_654_591;

        $this->store->blockWithCycleTracking('d72-prev', null, 2, 1, $prevStart, 1, 1, 86402, 86400);
        $this->store->blockWithCycleTracking('d72-cur', null, 2, 1, $curStart, 1, 1, 1, 86400);

        $pause = $this->store->readDecayPauseState('d72-cur', 'd72-prev', $prevStart, $now);
        self::assertSame(86403, $pause->elapsedPausedSeconds);
    }

    public function testD100LogicallyExpiredK4ScoreDoesNotResurrectRawScoreInLoginPolicy(): void
    {
        $clock = new class (self::NOW) implements ClockInterface {
            public function __construct(public int $timestamp) {}

            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable('@' . $this->timestamp);
            }

            public function getTimezone(): DateTimeZone
            {
                return new DateTimeZone('UTC');
            }
        };

        $runtime = RateLimiterBuilder::fromFullCapabilityStore(
            new RateLimiterConfig('secret-d100', 'fp-d100', 'test'),
            $this->store,
            new class () implements FailureSignalEmitterInterface {
                public function emit(FailureSignalDTO $signal): void {}
            },
        )
            ->withClock($clock)
            ->build();

        $context = new RateLimitContextDTO(
            ip: '203.0.113.55',
            ua: 'TestAgent/1.0',
            accountId: 'd100-user',
            clientFingerprint: ['screen' => '1920x1080'],
        );

        // First failure at NOW creates K4 generation 1 with score=3 and expiresAt=NOW+86400.
        $first = $runtime->limit($context, RateLimitCommand::recordFailure('login_protection'));
        self::assertSame(RateLimitResultDTO::DECISION_ALLOW, $first->decision);

        // Advance caller clock past logical expiry (NOW + 86401) while Redis physical TTL is still live.
        $clock->timestamp = self::NOW + 86401;

        // Second failure must treat logically expired K4 as empty (0 + 3 = 3 < threshold 5 -> ALLOW),
        // NOT resurrect 3 + 3 = 6 (>= 5 -> BLOCK).
        $second = $runtime->limit($context, RateLimitCommand::recordFailure('login_protection'));
        self::assertSame(RateLimitResultDTO::DECISION_ALLOW, $second->decision);
    }

    private function physicalKey(string $type, string $logicalKey): string
    {
        return 'maatify:rate-limiter:v1:' . hash('sha256', self::NAMESPACE) . ':' . $type . ':' . hash('sha256', $logicalKey);
    }
}
