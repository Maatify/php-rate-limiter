<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Tests\Integration\Redis;

use Maatify\RateLimiter\DTO\PunishmentLifecycleTransitionDTO;
use Maatify\RateLimiter\DTO\RateLimitResultDTO;
use Maatify\RateLimiter\Exception\BackendFailureException;
use Maatify\RateLimiter\Exception\RateLimiterException;
use Maatify\RateLimiter\Repository\Redis\RedisCommandExecutorInterface;
use Maatify\RateLimiter\Repository\Redis\RedisFullCapabilityStore;
use Maatify\RateLimiter\Tests\Support\BlockRace\BlockRaceSetup;
use Maatify\RateLimiter\Tests\Support\Clock\MonotonicClock;
use Maatify\RateLimiter\Tests\Support\Redis\OverlayWire;
use Maatify\RateLimiter\Tests\Support\Redis\RespRedisCommandExecutor;
use Maatify\RateLimiter\Tests\Support\Redis\StateSnapshot;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * F-185-16 (#185, LT-185-16, the Lead's adv6/r1): a block write never downgrades a live block. On `e513638` `BLOCK_SET`
 * and `HARD_BLOCK` Phase C wrote `level` / `expiresAt` unconditionally: request A, paused before its L1 block write while
 * request B published L2 (60 s), then replaced it with L1 (15 s); 20 s later the account was processed again (K5 12 to
 * 14) and a second DEC-003 cycle was counted. Now the live stronger block stays and each request keeps its own computed
 * decision (DEC-029 P3): the race ends exactly as the two requests do one after the other.
 */
#[Group('f-185-16')]
final class BlockNoDowngradeRedisTest extends TestCase
{
    private const ROUNDS = 50;

    private const NOW = 1_793_793_600;

    private string $host;

    private string $port;

    private RespRedisCommandExecutor $executor;

    protected function setUp(): void
    {
        $host = getenv('REDIS_INTEGRATION_HOST');
        $port = getenv('REDIS_INTEGRATION_PORT');
        if ($host === false || $port === false) {
            self::markTestSkipped('Real Redis integration orchestration is required for this suite.');
        }
        $this->host = $host;
        $this->port = $port;
        $this->executor = new RespRedisCommandExecutor($host, (int) $port);
    }

    /** @return array{score: string, block: string, cycle: string} K5 = 8 before the race. */
    private function seed(): array
    {
        $this->executor->execute(['FLUSHDB']);
        $increment = (new \ReflectionClass(RedisFullCapabilityStore::class))->getConstant('SCORE_INCREMENT');
        self::assertIsString($increment);
        $recorder = new class ($this->executor, $increment) implements RedisCommandExecutorInterface {
            public ?string $k5 = null;

            public function __construct(private RedisCommandExecutorInterface $inner, private string $increment) {}

            /** @param non-empty-list<int|string|float> $command */
            public function execute(array $command): mixed
            {
                if ($command[0] === 'EVAL' && OverlayWire::isScript($command, $this->increment) && (string) ($command[5] ?? '') === '2' && is_string($command[3] ?? null)) {
                    $this->k5 = $command[3];
                }

                return $this->inner->execute($command);
            }
        };
        BlockRaceSetup::fail($recorder);
        $score = $recorder->k5;
        self::assertNotNull($score, 'K5 (+2) is written by the seeding failure.');
        $this->executor->execute(['HSET', $score, 'value', '8']);

        return ['score' => $score, 'block' => str_replace(':score:', ':block:', $score), 'cycle' => str_replace(':score:', ':cycle:', $score)];
    }

    /**
     * @param array{score: string, block: string, cycle: string} $keys
     *
     * @return array{block: mixed, k5: mixed, cycles: mixed, later: RateLimitResultDTO}
     */
    private function outcome(array $keys): array
    {
        $state = ['block' => $this->executor->execute(['HGETALL', $keys['block']]), 'k5' => $this->executor->execute(['HGET', $keys['score'], 'value'])];
        $later = BlockRaceSetup::fail($this->executor, '2026-11-04 12:00:20');

        return [...$state, 'cycles' => $this->executor->execute(['ZRANGE', $keys['cycle'], '0', '-1']), 'later' => $later];
    }

    /** @param array{block: mixed, k5: mixed, cycles: mixed, later: RateLimitResultDTO} $outcome */
    private static function assertTheSequentialResult(array $outcome, string $round): void
    {
        self::assertSame(['level', '2', 'expiresAt', (string) (self::NOW + 60)], $outcome['block'], $round . ': the L2 block stays until +60.');
        self::assertSame('12', $outcome['k5'], $round);
        self::assertSame(RateLimitResultDTO::DECISION_HARD_BLOCK, $outcome['later']->decision, $round . ': at +20 s the request is refused.');
        self::assertSame(40, $outcome['later']->retryAfter, $round);
        self::assertSame([(string) self::NOW], $outcome['cycles'], $round . ': one DEC-003 cycle.');
    }

    public function testALateWeakerBlockWriteDoesNotDowngradeTheLiveBlock(): void
    {
        $worker = dirname(__DIR__, 2) . '/Support/BlockRace/block-race-worker.php';
        for ($round = 0; $round < self::ROUNDS; $round++) {
            $keys = $this->seed();
            $flag = 'f185-16:flag:' . $round;
            $command = implode(' ', array_map(escapeshellarg(...), [PHP_BINARY, '-d', 'xdebug.mode=off', $worker, $this->host, $this->port, $keys['block'], $flag])) . ' 2>&1';
            $handle = popen($command, 'r');
            self::assertNotFalse($handle);
            $started = MonotonicClock::nanoseconds();
            while ($this->executor->execute(['GET', $flag . ':a-at-block']) === null) {
                self::assertLessThan(15.0, MonotonicClock::elapsedSeconds($started), 'Request A never reached its block write.');
                usleep(500);
            }

            $b = BlockRaceSetup::fail($this->executor);
            $this->executor->execute(['SET', $flag . ':b-done', '1']);
            $a = json_decode(trim((string) stream_get_contents($handle)), true);
            self::assertSame(0, pclose($handle));
            $this->executor->execute(['DEL', $flag . ':a-at-block', $flag . ':b-done']);

            // T-5: one request is one atomic save. B saved first, so A's plan was stale, was refused, and A was calculated
            // again after B: the two decisions are the control's two decisions, in the order the saves happened.
            self::assertSame([RateLimitResultDTO::DECISION_SOFT_BLOCK, 1, 900], [$b->decision, $b->blockLevel, $b->retryAfter], 'Round ' . $round . ': B, saved first, is the first failure.');
            self::assertIsArray($a);
            self::assertSame(['HARD_BLOCK', 2], [$a['decision'] ?? null, $a['blockLevel'] ?? null], 'Round ' . $round . ': A, calculated again after B, is the second failure.');
            self::assertTheSequentialResult($this->outcome($keys), 'Round ' . $round);
        }
    }

    public function testControlTheTwoFailuresOneAfterTheOther(): void
    {
        for ($round = 0; $round < self::ROUNDS; $round++) {
            $keys = $this->seed();
            $a = BlockRaceSetup::fail($this->executor);
            $b = BlockRaceSetup::fail($this->executor);

            self::assertSame([RateLimitResultDTO::DECISION_SOFT_BLOCK, 1, 900], [$a->decision, $a->blockLevel, $a->retryAfter]);
            self::assertSame([RateLimitResultDTO::DECISION_HARD_BLOCK, 2], [$b->decision, $b->blockLevel]);
            self::assertTheSequentialResult($this->outcome($keys), 'Round ' . $round);
        }
    }

    private function storeKey(string $family, string $logical): string
    {
        return 'maatify:rate-limiter:v1:' . hash('sha256', 'f185-16-store') . ':' . $family . ':' . hash('sha256', $logical);
    }

    public function testHardBlockDoesNotReplaceALiveL3WithAnL2(): void
    {
        $this->executor->execute(['FLUSHDB']);
        $store = new RedisFullCapabilityStore($this->executor, 'f185-16-store');

        $store->blockWithCycleTracking('k', null, 3, 300, self::NOW, 600, 3, 300, 86400);
        $l2 = $store->blockWithCycleTracking('k', null, 2, 60, self::NOW + 5, 600, 3, 300, 86400);

        self::assertFalse($l2->newCycle, 'The live L3 block is the same cycle.');
        self::assertSame(['level', '3', 'expiresAt', (string) (self::NOW + 300)], $this->executor->execute(['HGETALL', $this->storeKey('block', 'k')]));
        self::assertSame(3, $store->checkBlockAt('k', self::NOW + 5)?->level);
    }

    public function testTheSameLevelExtendsAndNeverShortens(): void
    {
        $this->executor->execute(['FLUSHDB']);
        $store = new RedisFullCapabilityStore($this->executor, 'f185-16-store');

        $store->blockAt('k', 2, 600, self::NOW);
        $store->blockAt('k', 2, 60, self::NOW + 10);
        self::assertSame(self::NOW + 600, $store->checkBlockAt('k', self::NOW + 10)?->expiresAt, 'A shorter block of the same level does not shorten it.');

        $store->blockAt('k', 2, 900, self::NOW + 10);
        self::assertSame(self::NOW + 910, $store->checkBlockAt('k', self::NOW + 10)?->expiresAt, 'A longer block of the same level extends it.');

        $store->blockAt('k', 3, 60, self::NOW + 10);
        self::assertSame(3, $store->checkBlockAt('k', self::NOW + 10)?->level, 'A higher level always replaces it.');
    }

    public function testALogicallyExpiredBlockIsReplaced(): void
    {
        $this->executor->execute(['FLUSHDB']);
        $store = new RedisFullCapabilityStore($this->executor, 'f185-16-store');

        $store->blockAt('k', 3, 600, self::NOW);
        $store->blockAt('k', 1, 15, self::NOW + 601);

        self::assertSame(1, $store->checkBlockAt('k', self::NOW + 601)?->level);
    }

    public function testAMalformedExistingBlockIsAnErrorNotOverwritten(): void
    {
        $this->executor->execute(['FLUSHDB']);
        $store = new RedisFullCapabilityStore($this->executor, 'f185-16-store');
        $store->blockAt('k', 2, 600, self::NOW);
        $this->executor->execute(['HSET', $this->storeKey('block', 'k'), 'level', '02']);
        $before = $this->executor->execute(['DUMP', $this->storeKey('block', 'k')]);

        try {
            $store->blockAt('k', 1, 15, self::NOW);
            self::fail('A malformed block was overwritten.');
        } catch (BackendFailureException $exception) {
            self::fail('Malformed state raised BackendFailureException: ' . $exception->getMessage());
        } catch (RateLimiterException $exception) {
            self::assertStringContainsString('malformed block state', $exception->getMessage());
        }
        self::assertSame($before, $this->executor->execute(['DUMP', $this->storeKey('block', 'k')]));
    }

    /** D40: lifecycle publication returns the actual retained persisted block (direct and held overlay) without rewriting block/TTL or drifting identity/cycle/pause. */
    public function testLifecyclePublicationReturnsActualRetainedBlockAndPersistedStateInDirectAndOverlayPaths(): void
    {
        foreach (['direct' => false, 'overlay' => true] as $pathLabel => $overlay) {
            // 1. Stronger retained block (L3/NOW+300 retained when L2/60s requested at NOW+5)
            $this->executor->execute(['FLUSHDB']);
            $store = new RedisFullCapabilityStore($this->executor, 'f185-16-store');
            $scoreKey = $this->storeKey('score', 'k');
            $blockKey = $this->storeKey('block', 'k');
            $firstId = str_repeat('a', 32);
            $secondId = str_repeat('b', 32);

            $this->executor->execute(['HSET', $scoreKey, 'value', '10', 'updatedAt', (string) self::NOW, 'generation', '1', 'expiresAt', (string) (self::NOW + 3600)]);
            $this->executor->execute(['EXPIRE', $scoreKey, '3600']);

            $first = $store->blockWithPunishmentLifecycleTrackingAt('k', null, 1, $firstId, 3, 300, 600, 3, 300, 86400, self::NOW);
            self::assertTrue($first->applied, $pathLabel);
            self::assertSame(3, $first->block?->level, $pathLabel);
            self::assertSame(self::NOW + 300, $first->block->expiresAt, $pathLabel);
            self::assertSame($firstId, $first->postPunishmentReentry?->id, $pathLabel);
            $blockSnapshotBefore = StateSnapshot::of($this->executor, $blockKey);

            $publishWeaker = static fn(): PunishmentLifecycleTransitionDTO => $store->blockWithPunishmentLifecycleTrackingAt('k', null, 1, $secondId, 2, 60, 600, 3, 300, 86400, self::NOW + 5);
            $second = $overlay ? $store->transactRequest($publishWeaker) : $publishWeaker();
            self::assertTrue($second->applied, $pathLabel . ': stronger retained');
            self::assertFalse($second->cycle?->newCycle, $pathLabel . ': same cycle');
            self::assertSame(1, $second->cycle->cycleCount, $pathLabel);
            self::assertFalse($second->cycle->pauseActivated, $pathLabel);
            self::assertSame(0, $second->cycle->pauseUntil, $pathLabel);
            self::assertSame(3, $second->block?->level, $pathLabel . ': DTO must report retained L3');
            self::assertSame(self::NOW + 300, $second->block->expiresAt, $pathLabel . ': DTO must report retained expiry');
            self::assertSame($firstId, $second->postPunishmentReentry?->id, $pathLabel . ': stable lifecycle ID');
            self::assertSame(['level', '3', 'expiresAt', (string) (self::NOW + 300)], $this->executor->execute(['HGETALL', $blockKey]), $pathLabel);
            self::assertSame($blockSnapshotBefore, StateSnapshot::of($this->executor, $blockKey), $pathLabel . ': retained stronger block bytes and exact PEXPIRETIME must be unchanged');

            // 2. Same-level shorter block (L3/NOW+300 retained when L3/60s requested at NOW+5)
            $publishShorter = static fn(): PunishmentLifecycleTransitionDTO => $store->blockWithPunishmentLifecycleTrackingAt('k', null, 1, $secondId, 3, 60, 600, 3, 300, 86400, self::NOW + 5);
            $third = $overlay ? $store->transactRequest($publishShorter) : $publishShorter();
            self::assertTrue($third->applied, $pathLabel . ': same-level shorter');
            self::assertFalse($third->cycle?->newCycle, $pathLabel);
            self::assertSame(3, $third->block?->level, $pathLabel);
            self::assertSame(self::NOW + 300, $third->block->expiresAt, $pathLabel);
            self::assertSame($firstId, $third->postPunishmentReentry?->id, $pathLabel);
            self::assertSame(['level', '3', 'expiresAt', (string) (self::NOW + 300)], $this->executor->execute(['HGETALL', $blockKey]), $pathLabel);
            self::assertSame($blockSnapshotBefore, StateSnapshot::of($this->executor, $blockKey), $pathLabel . ': retained same-level block bytes and exact PEXPIRETIME must be unchanged');

            // 2b. Retained publication while an active decay pause already exists preserves active pause, stable identity, and exact block bytes/PEXPIRETIME
            $pauseKey = $this->storeKey('pause', 'k');
            $activePauseUntil = self::NOW + 900;
            $this->executor->execute(['ZADD', $pauseKey, (string) self::NOW, self::NOW . ':' . $activePauseUntil]);
            $this->executor->execute(['EXPIRE', $pauseKey, '5000']);
            $publishWithActivePause = static fn(): PunishmentLifecycleTransitionDTO => $store->blockWithPunishmentLifecycleTrackingAt('k', null, 1, $secondId, 2, 60, 600, 3, 300, 86400, self::NOW + 5);
            $withPause = $overlay ? $store->transactRequest($publishWithActivePause) : $publishWithActivePause();
            self::assertTrue($withPause->applied, $pathLabel . ': retained with active pause');
            self::assertFalse($withPause->cycle?->newCycle, $pathLabel);
            self::assertFalse($withPause->cycle->pauseActivated, $pathLabel);
            self::assertSame($activePauseUntil, $withPause->cycle->pauseUntil, $pathLabel . ': existing active pause must be preserved');
            self::assertSame(3, $withPause->block?->level, $pathLabel);
            self::assertSame(self::NOW + 300, $withPause->block->expiresAt, $pathLabel);
            self::assertSame($firstId, $withPause->postPunishmentReentry?->id, $pathLabel . ': stable lifecycle ID with active pause');
            self::assertSame($blockSnapshotBefore, StateSnapshot::of($this->executor, $blockKey), $pathLabel . ': retained block bytes and exact PEXPIRETIME must stay unchanged with active pause');

            // 3. Same-level extension (L3/NOW+300 extended to NOW+605 when L3/600s requested at NOW+5)
            $publishLonger = static fn(): PunishmentLifecycleTransitionDTO => $store->blockWithPunishmentLifecycleTrackingAt('k', null, 1, $secondId, 3, 600, 600, 3, 300, 86400, self::NOW + 5);
            $fourth = $overlay ? $store->transactRequest($publishLonger) : $publishLonger();
            self::assertTrue($fourth->applied, $pathLabel . ': same-level extension');
            self::assertFalse($fourth->cycle?->newCycle, $pathLabel);
            self::assertSame(3, $fourth->block?->level, $pathLabel);
            self::assertSame(self::NOW + 605, $fourth->block->expiresAt, $pathLabel);
            self::assertSame(['level', '3', 'expiresAt', (string) (self::NOW + 605)], $this->executor->execute(['HGETALL', $blockKey]), $pathLabel);

            // 4. Higher level replacement (L4/60s replaces L3/NOW+605)
            $publishHigher = static fn(): PunishmentLifecycleTransitionDTO => $store->blockWithPunishmentLifecycleTrackingAt('k', null, 1, $secondId, 4, 60, 600, 3, 300, 86400, self::NOW + 10);
            $fifth = $overlay ? $store->transactRequest($publishHigher) : $publishHigher();
            self::assertTrue($fifth->applied, $pathLabel . ': higher level replacement');
            self::assertFalse($fifth->cycle?->newCycle, $pathLabel);
            self::assertSame(4, $fifth->block?->level, $pathLabel);
            self::assertSame(self::NOW + 70, $fifth->block->expiresAt, $pathLabel);
            self::assertSame(['level', '4', 'expiresAt', (string) (self::NOW + 70)], $this->executor->execute(['HGETALL', $blockKey]), $pathLabel);

            // 5. Logically expired block replaced as new cycle
            $publishAfterExpiry = static fn(): PunishmentLifecycleTransitionDTO => $store->blockWithPunishmentLifecycleTrackingAt('k', null, 1, $secondId, 2, 60, 600, 3, 300, 86400, self::NOW + 71);
            $sixth = $overlay ? $store->transactRequest($publishAfterExpiry) : $publishAfterExpiry();
            self::assertTrue($sixth->applied, $pathLabel . ': logically expired replacement');
            self::assertTrue($sixth->cycle?->newCycle, $pathLabel);
            self::assertSame(2, $sixth->cycle->cycleCount, $pathLabel);
            self::assertSame(2, $sixth->block?->level, $pathLabel);
            self::assertSame(self::NOW + 131, $sixth->block->expiresAt, $pathLabel);
            self::assertSame(['level', '2', 'expiresAt', (string) (self::NOW + 131)], $this->executor->execute(['HGETALL', $blockKey]), $pathLabel);
        }
    }
}
