<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Tests\Integration\Redis;

use Maatify\RateLimiter\DTO\BudgetStateDTO;
use Maatify\RateLimiter\Exception\BackendFailureException;
use Maatify\RateLimiter\Exception\RateLimiterException;
use Maatify\RateLimiter\Repository\Redis\RedisFullCapabilityStore;
use Maatify\RateLimiter\Tests\Support\Redis\RespRedisCommandExecutor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * F-185-24 and F-185-25 (#185), the Lead's adv8 `r4_numeric_bounds.php` on a real Redis.
 *
 * - F-185-24: `incrementBudget()` / `incrementBudgetAt()` and the seeded `incrementBudgetWithSeed()` /
 *   `incrementBudgetWithSeedAt()` reject an amount below 1 with `RateLimiterException` before any write, and
 *   `BUDGET_INCREMENT` / `BUDGET_SEED` themselves accept only a canonical positive amount (one rule for every budget
 *   increment). On `78526b5` an amount of -5 created a budget with count -5 that every later read rejected as
 *   `malformed budget state`.
 * - F-185-25: an increment past the PHP integer range is a classified error that writes nothing: `budget count overflow`
 *   (`BUDGET_INCREMENT`, and the active epoch of `BUDGET_SEED`), `watch count overflow` (`WATCH_INCREMENT`, the rotated
 *   watch, including the answered sum of Current and Previous), as `SCORE_INCREMENT` answers `score integer overflow`. On
 *   `78526b5` the first three surfaced Redis's raw `ERR increment or decrement would overflow`, and the rotated sum created
 *   Current before PHP rejected the reply as malformed.
 */
#[Group('f-185-24')]
#[Group('f-185-25')]
#[Group('php32')]
final class NumericBoundsRedisTest extends TestCase
{
    private const NOW = 1_800_000_000;

    private const NAMESPACE = 'f185-24';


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

    /** The caller's native maximum as a decimal: the range these counters are judged against (#230), so a seed at it is readable on every build. */
    private static function max(): string
    {
        return (string) PHP_INT_MAX;
    }

    private function rawKey(string $family, string $logical): string
    {
        return 'maatify:rate-limiter:v1:' . hash('sha256', self::NAMESPACE) . ':' . $family . ':' . hash('sha256', $logical);
    }

    private function seedBudget(string $logical, string $count): void
    {
        $this->executor->execute(['HSET', $this->rawKey('budget', $logical), 'count', $count, 'epochStart', (string) self::NOW, 'epochDuration', '86400']);
        $this->executor->execute(['EXPIRE', $this->rawKey('budget', $logical), '86400']);
    }

    private function seedWatch(string $logical, string $count): void
    {
        $this->executor->execute(['SET', $this->rawKey('watch', $logical), $count]);
        $this->executor->execute(['EXPIRE', $this->rawKey('watch', $logical), '1800']);
        $this->executor->execute(['HSET', $this->rawKey('watch-meta', $logical), 'expiresAt', (string) (self::NOW + 1800)]);
        $this->executor->execute(['EXPIRE', $this->rawKey('watch-meta', $logical), '1800']);
    }

    /** @return array<string, string> `DUMP` of every key, so "unchanged" is byte-exact. */
    private function dump(): array
    {
        $keys = $this->executor->execute(['KEYS', '*']);
        self::assertIsArray($keys);
        $out = [];
        foreach ($keys as $key) {
            self::assertIsString($key);
            $bytes = $this->executor->execute(['DUMP', $key]);
            self::assertIsString($bytes);
            $out[$key] = $bytes;
        }
        ksort($out);

        return $out;
    }

    /** The call must raise `RateLimiterException` with `$message` and leave every key byte-identical. */
    private function assertRejectedWithoutWrite(string $message, callable $call): void
    {
        $before = $this->dump();
        try {
            $call();
            self::fail('Expected RateLimiterException: ' . $message);
        } catch (BackendFailureException $exception) {
            self::fail('Raised BackendFailureException: ' . $exception->getMessage());
        } catch (RateLimiterException $exception) {
            self::assertStringContainsString($message, $exception->getMessage());
        }
        self::assertSame($before, $this->dump(), $message . ': the state must be left byte-identical.');
    }

    /** @return iterable<string, array{int}> */
    public static function amountsBelowOne(): iterable
    {
        yield '-5' => [-5];
        yield '0' => [0];
    }

    #[DataProvider('amountsBelowOne')]
    public function testABudgetAmountBelowOneIsRejectedBeforeAnyWrite(int $amount): void
    {
        $this->assertRejectedWithoutWrite('Budget amount must be positive.', fn() => $this->store->incrementBudgetAt('fresh', 86400, $amount, self::NOW));
        $this->assertRejectedWithoutWrite('Budget amount must be positive.', fn() => $this->store->incrementBudget('fresh', 86400, $amount));
        self::assertNull($this->store->getBudgetAt('fresh', self::NOW));

        $this->seedBudget('active', '3');
        $this->assertRejectedWithoutWrite('Budget amount must be positive.', fn() => $this->store->incrementBudgetAt('active', 86400, $amount, self::NOW + 1));
    }

    /** The seeded path follows the same rule: fresh, inside a live seed, and on an active Current epoch. */
    #[DataProvider('amountsBelowOne')]
    public function testASeededBudgetAmountBelowOneIsRejectedBeforeAnyWrite(int $amount): void
    {
        $liveSeed = new BudgetStateDTO(4, self::NOW);
        $expiredSeed = new BudgetStateDTO(4, self::NOW - 90000);
        $this->assertRejectedWithoutWrite('Budget amount must be positive.', fn() => $this->store->incrementBudgetWithSeedAt('fresh', 86400, $liveSeed, $amount, self::NOW + 1));
        $this->assertRejectedWithoutWrite('Budget amount must be positive.', fn() => $this->store->incrementBudgetWithSeedAt('fresh', 86400, $expiredSeed, $amount, self::NOW + 1));
        $this->assertRejectedWithoutWrite('Budget amount must be positive.', fn() => $this->store->incrementBudgetWithSeed('fresh', 86400, $liveSeed, $amount));
        self::assertNull($this->store->getBudgetAt('fresh', self::NOW + 1));

        $this->seedBudget('active', '3');
        $this->assertRejectedWithoutWrite('Budget amount must be positive.', fn() => $this->store->incrementBudgetWithSeedAt('active', 86400, $liveSeed, $amount, self::NOW + 1));
    }

    /** @return iterable<string, array{string}> */
    public static function nonCanonicalAmounts(): iterable
    {
        foreach (['-5', '0', '05', '1.5', '', '9223372036854775808'] as $amount) {
            yield var_export($amount, true) => [$amount];
        }
    }

    /** The script checks the amount itself, for a caller that reaches it without the PHP guard. */
    #[DataProvider('nonCanonicalAmounts')]
    public function testTheBudgetScriptRejectsANonCanonicalAmount(string $amount): void
    {
        $script = (new ReflectionClass(RedisFullCapabilityStore::class))->getConstant('BUDGET_INCREMENT');
        self::assertIsString($script);
        $this->seedBudget('active', '3');

        $this->assertRejectedWithoutWrite('malformed budget amount', fn() => $this->executor->execute(['EVAL', $script, '1', $this->rawKey('budget', 'active'), '86400', $amount, (string) (self::NOW + 1)]));
        $this->assertRejectedWithoutWrite('malformed budget amount', fn() => $this->executor->execute(['EVAL', $script, '1', $this->rawKey('budget', 'fresh'), '86400', $amount, (string) (self::NOW + 1)]));
    }

    /** `BUDGET_SEED` checks the amount itself as well (ARGV: duration, seed start, seed count, amount, seeded, overflow, now). */
    #[DataProvider('nonCanonicalAmounts')]
    public function testTheSeedScriptRejectsANonCanonicalAmount(string $amount): void
    {
        $script = (new ReflectionClass(RedisFullCapabilityStore::class))->getConstant('BUDGET_SEED');
        self::assertIsString($script);
        $this->seedBudget('active', '3');

        foreach (['active', 'fresh'] as $logical) {
            $this->assertRejectedWithoutWrite('malformed budget amount', fn() => $this->executor->execute(['EVAL', $script, '1', $this->rawKey('budget', $logical), '86400', (string) self::NOW, '4', $amount, '5', '0', (string) (self::NOW + 1)]));
        }
    }

    /** Control: a positive seeded amount keeps the seeded semantics (count = seed + amount inside the seed's epoch). */
    public function testAPositiveSeededAmountStillApplies(): void
    {
        $state = $this->store->incrementBudgetWithSeedAt('seeded', 86400, new BudgetStateDTO(4, self::NOW), 2, self::NOW + 1);
        self::assertSame([6, self::NOW], [$state->count, $state->epochStart]);
        self::assertSame(7, $this->store->incrementBudgetWithSeedAt('seeded', 86400, new BudgetStateDTO(4, self::NOW), 1, self::NOW + 2)->count);
    }

    /** Control: positive amounts keep the fixed-window semantics. */
    public function testPositiveAmountsStillIncrement(): void
    {
        self::assertSame(2, $this->store->incrementBudgetAt('control', 86400, 2, self::NOW)->count);
        self::assertSame(3, $this->store->incrementBudgetAt('control', 86400, 1, self::NOW + 1)->count);
    }

    public function testABudgetCountOverflowIsClassifiedAndWritesNothing(): void
    {
        $this->seedBudget('full', self::max());
        $this->assertRejectedWithoutWrite('budget count overflow', fn() => $this->store->incrementBudgetAt('full', 86400, 1, self::NOW + 1));
        $this->assertRejectedWithoutWrite('budget count overflow', fn() => $this->store->incrementBudgetWithSeedAt('full', 86400, new BudgetStateDTO(1, self::NOW), 1, self::NOW + 1));
        self::assertSame(PHP_INT_MAX, $this->store->getBudgetAt('full', self::NOW + 1)?->count);
    }

    public function testAWatchCountOverflowIsClassifiedAndWritesNothing(): void
    {
        $this->seedWatch('full', self::max());
        $this->assertRejectedWithoutWrite('watch count overflow', fn() => $this->store->incrementWatchFlagAt('full', 1800, self::NOW));
        $this->assertRejectedWithoutWrite('watch count overflow', fn() => $this->store->incrementWatchFlagAcrossRotationAt('full', 'absent-previous', 1800, self::NOW));
        self::assertSame(PHP_INT_MAX, $this->store->getWatchFlag('full'));
    }

    /** The rotated watch answers Current plus Previous; a sum past the range is rejected before Current is written. */
    public function testARotatedWatchSumPastTheRangeIsClassifiedBeforeCurrentIsWritten(): void
    {
        $this->seedWatch('previous', self::max());
        $this->assertRejectedWithoutWrite('watch count overflow', fn() => $this->store->incrementWatchFlagAcrossRotationAt('current', 'previous', 1800, self::NOW));
        self::assertSame(0, $this->executor->execute(['EXISTS', $this->rawKey('watch', 'current')]));
    }

    /** Controls: one below the bound still reaches it exactly, and the score overflow keeps its message. */
    public function testOneBelowTheBoundStillReachesItExactly(): void
    {
        $belowMax = (string) (PHP_INT_MAX - 1);
        $this->seedBudget('near', $belowMax);
        self::assertSame(PHP_INT_MAX, $this->store->incrementBudgetAt('near', 86400, 1, self::NOW + 1)->count);
        $this->seedWatch('near', $belowMax);
        self::assertSame(PHP_INT_MAX, $this->store->incrementWatchFlagAt('near', 1800, self::NOW));

        $score = 'maatify:rate-limiter:v1:' . hash('sha256', self::NAMESPACE) . ':score:' . hash('sha256', 's');
        $this->executor->execute(['HSET', $score, 'value', self::max(), 'updatedAt', (string) self::NOW]);
        $this->executor->execute(['EXPIRE', $score, '600']);
        $this->assertRejectedWithoutWrite('score integer overflow', fn() => $this->store->incrementAt('s', 600, 1, self::NOW));
    }

    /** @return iterable<string, array{bool}> */
    public static function executionPaths(): iterable
    {
        yield 'direct' => [false];
        yield 'overlay' => [true];
    }

    /**
     * @template T
     * @param callable(): T $call
     * @return T
     */
    private function through(bool $overlay, callable $call): mixed
    {
        return $overlay ? $this->store->transactRequest($call) : $call();
    }

    /**
     * U5-D44: A negative selected live budget seed is rejected before any write on direct and overlay paths,
     * whether Current is absent or logically expired, and whether seed.count + amount is negative, zero, or positive.
     * Existing bytes and expiry are preserved; active Current wins (ignoring unused negative seed), expired negative
     * seed starts a fresh epoch, and valid zero/positive seeds remain accepted.
     */
    #[DataProvider('executionPaths')]
    public function testD44RejectsNegativeSelectedLiveBudgetSeedAndPreservesContracts(bool $overlay): void
    {
        $now = self::NOW + 1;
        $cases = [
            'negative sum (-5 + 1 = -4)' => [new BudgetStateDTO(-5, self::NOW), 1],
            'zero sum (-1 + 1 = 0)' => [new BudgetStateDTO(-1, self::NOW), 1],
            'positive sum (-1 + 5 = 4)' => [new BudgetStateDTO(-1, self::NOW), 5],
            'PHP_INT_MIN seed' => [new BudgetStateDTO(PHP_INT_MIN, self::NOW), 1],
        ];

        // 1. Absent Current: rejected before any write, key remains absent.
        foreach ($cases as $label => [$seed, $amount]) {
            $logical = 'd44-absent-' . ($overlay ? 'ov-' : 'dir-') . md5($label);
            $this->assertRejectedWithoutWrite(
                'malformed budget seed count',
                fn(): BudgetStateDTO => $this->through(
                    $overlay,
                    fn(): BudgetStateDTO => $this->store->incrementBudgetWithSeedAt($logical, 600, $seed, $amount, $now),
                ),
            );
            self::assertSame(0, $this->executor->execute(['EXISTS', $this->rawKey('budget', $logical)]));
            self::assertNull($this->store->getBudgetAt($logical, $now));
        }

        // 2. Logically expired Current still physically present with finite TTL:
        //    rejected before DEL/HSET/EXPIRE, preserving exact bytes (DUMP) and exact absolute expiry (PEXPIRETIME).
        foreach ($cases as $label => [$seed, $amount]) {
            $logical = 'd44-expired-cur-' . ($overlay ? 'ov-' : 'dir-') . md5($label);
            $rawKey = $this->rawKey('budget', $logical);
            $this->executor->execute(['HSET', $rawKey, 'count', '9', 'epochStart', (string) (self::NOW - 600), 'epochDuration', '600']);
            $this->executor->execute(['EXPIRE', $rawKey, '3600']);
            $expiryBefore = $this->executor->execute(['PEXPIRETIME', $rawKey]);
            self::assertTrue(is_int($expiryBefore) || is_string($expiryBefore));
            self::assertNotSame(-1, $expiryBefore);
            self::assertNotSame(-2, $expiryBefore);
            self::assertNotSame('-1', $expiryBefore);
            self::assertNotSame('-2', $expiryBefore);

            $this->assertRejectedWithoutWrite(
                'malformed budget seed count',
                fn(): BudgetStateDTO => $this->through(
                    $overlay,
                    fn(): BudgetStateDTO => $this->store->incrementBudgetWithSeedAt($logical, 600, $seed, $amount, $now),
                ),
            );
            self::assertSame($expiryBefore, $this->executor->execute(['PEXPIRETIME', $rawKey]), 'Logically expired Current absolute PEXPIRETIME must remain unchanged.');
        }

        // 3. Positive control: active Current wins and ignores unused negative seed.
        $activeKey = 'd44-active-cur-' . ($overlay ? 'ov' : 'dir');
        $this->store->incrementBudgetAt($activeKey, 600, 2, self::NOW);
        $afterActive = $this->through(
            $overlay,
            fn(): BudgetStateDTO => $this->store->incrementBudgetWithSeedAt($activeKey, 600, new BudgetStateDTO(-5, self::NOW), 1, $now),
        );
        self::assertSame([3, self::NOW], [$afterActive->count, $afterActive->epochStart]);

        // 4. Positive control: expired negative seed is not selected; fresh epoch starts at amount.
        $expiredSeedKey = 'd44-expired-seed-' . ($overlay ? 'ov' : 'dir');
        $fresh = $this->through(
            $overlay,
            fn(): BudgetStateDTO => $this->store->incrementBudgetWithSeedAt($expiredSeedKey, 600, new BudgetStateDTO(-5, self::NOW - 600), 2, self::NOW),
        );
        self::assertSame([2, self::NOW], [$fresh->count, $fresh->epochStart]);

        // 5. Positive controls: valid zero seed and positive seed both apply and preserve epochStart.
        $zeroSeedKey = 'd44-zero-seed-' . ($overlay ? 'ov' : 'dir');
        $fromZero = $this->through(
            $overlay,
            fn(): BudgetStateDTO => $this->store->incrementBudgetWithSeedAt($zeroSeedKey, 600, new BudgetStateDTO(0, self::NOW), 1, $now),
        );
        self::assertSame([1, self::NOW], [$fromZero->count, $fromZero->epochStart]);

        $posSeedKey = 'd44-pos-seed-' . ($overlay ? 'ov' : 'dir');
        $fromPos = $this->through(
            $overlay,
            fn(): BudgetStateDTO => $this->store->incrementBudgetWithSeedAt($posSeedKey, 600, new BudgetStateDTO(4, self::NOW), 2, $now),
        );
        self::assertSame([6, self::NOW], [$fromPos->count, $fromPos->epochStart]);
    }

    /** U5-D44: Direct Lua `BUDGET_SEED` script also rejects non-canonical seed count and inconsistent/negative precomputed sum. */
    public function testTheSeedScriptRejectsNonCanonicalOrInconsistentSelectedSeedCount(): void
    {
        $script = (new ReflectionClass(RedisFullCapabilityStore::class))->getConstant('BUDGET_SEED');
        self::assertIsString($script);

        $rawKey = $this->rawKey('budget', 'd44-script-direct');
        // Non-canonical seed count ARGV[3]
        foreach (['-5', '-1', '01', '1.5', '', '9223372036854775808'] as $badSeedCount) {
            $this->assertRejectedWithoutWrite(
                'malformed budget seed count',
                fn() => $this->executor->execute(['EVAL', $script, '1', $rawKey, '600', (string) self::NOW, $badSeedCount, '1', '1', '0', self::max(), (string) (self::NOW + 1)]),
            );
        }

        // Valid seed count ARGV[3]=4, amount ARGV[4]=1, but corrupt/mismatched ARGV[5]
        foreach (['-4', '05', '999', ''] as $badSum) {
            $this->assertRejectedWithoutWrite(
                'malformed budget seed count',
                fn() => $this->executor->execute(['EVAL', $script, '1', $rawKey, '600', (string) self::NOW, '4', '1', $badSum, '0', self::max(), (string) (self::NOW + 1)]),
            );
        }
    }
}
