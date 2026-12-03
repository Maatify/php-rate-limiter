<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Tests\Integration\Redis;

use Maatify\RateLimiter\DTO\BudgetStateDTO;
use Maatify\RateLimiter\DTO\CircuitBreakerStateDTO;
use Maatify\RateLimiter\Exception\RateLimiterException;
use Maatify\RateLimiter\Repository\Redis\RedisFullCapabilityStore;
use Maatify\RateLimiter\Tests\Support\Redis\RespRedisCommandExecutor;
use PHPUnit\Framework\TestCase;

final class Group4BudgetAndCircuitRedisTest extends TestCase
{
    private const NOW = 1_800_000_000;
    private const NAMESPACE = 'u5-g4';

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

    public function testD44RejectsNegativeSelectedLiveBudgetSeedWhilePreservingActiveCurrentAndExpiredSeedRules(): void
    {
        // Negative selected seed yielding negative sum (-5 + 1 = -4)
        try {
            $this->store->incrementBudgetWithSeedAt('d44-neg', 600, new BudgetStateDTO(-5, self::NOW), 1, self::NOW + 1);
            self::fail('Expected RateLimiterException for negative selected budget seed.');
        } catch (RateLimiterException) {
            self::assertNull($this->store->getBudgetAt('d44-neg', self::NOW + 1));
        }

        // Negative selected seed laundered to 0 (-1 + 1 = 0)
        try {
            $this->store->incrementBudgetWithSeedAt('d44-zero', 600, new BudgetStateDTO(-1, self::NOW), 1, self::NOW + 1);
            self::fail('Expected RateLimiterException for negative seed summing to 0.');
        } catch (RateLimiterException) {
            self::assertNull($this->store->getBudgetAt('d44-zero', self::NOW + 1));
        }

        // Positive control: active Current wins and ignores unused negative seed.
        $this->store->incrementBudgetAt('d44-active', 600, 2, self::NOW);
        $after = $this->store->incrementBudgetWithSeedAt('d44-active', 600, new BudgetStateDTO(-5, self::NOW), 1, self::NOW + 1);
        self::assertSame(3, $after->count);

        // Positive control: expired negative seed is not selected; fresh epoch starts at amount.
        $fresh = $this->store->incrementBudgetWithSeedAt('d44-expired', 600, new BudgetStateDTO(-5, self::NOW - 600), 1, self::NOW);
        self::assertSame(1, $fresh->count);
    }

    public function testD48CircuitWritesRejectInvalidStatusAndNonIntegerHistoryEntries(): void
    {
        $badStatus = new CircuitBreakerStateDTO('BROKEN', [], 0, 0, 0, [], 0);
        try {
            $this->store->save('d48-status', $badStatus);
            self::fail('Expected RateLimiterException for invalid circuit status on save().');
        } catch (RateLimiterException) {
            self::assertNull($this->store->load('d48-status'));
        }

        /** @phpstan-ignore argument.type */
        $badHistory = new CircuitBreakerStateDTO('CLOSED', [1.5], 0, 0, 0, [], 0);
        try {
            $this->store->saveIfVersion('d48-float', '', $badHistory);
            self::fail('Expected RateLimiterException for float failure timestamp on saveIfVersion().');
        } catch (RateLimiterException) {
            self::assertNull($this->store->load('d48-float'));
        }
    }

    public function testD71CircuitCasRejectsPersistedEmptyStringAndMalformedNonEmptyPayloadBeforeOverwrite(): void
    {
        $circuitKey = 'maatify:rate-limiter:v1:' . hash('sha256', self::NAMESPACE) . ':circuit:' . hash('sha256', 'd71-empty');
        $validState = new CircuitBreakerStateDTO('CLOSED', [], 0, 0, 0, [], 0);

        // Persisted empty string '' must NOT match expectedVersion='' (absent) and must NOT be overwritten.
        $this->executor->execute(['SET', $circuitKey, '']);
        try {
            $this->store->saveIfVersion('d71-empty', '', $validState);
            self::fail('Expected RateLimiterException for persisted empty circuit payload.');
        } catch (RateLimiterException) {
            self::assertSame('', $this->executor->execute(['GET', $circuitKey]));
        }

        // Malformed nonempty string must fail as malformed state even when expectedVersion does not match.
        $this->executor->execute(['SET', $circuitKey, 'not-json']);
        try {
            $this->store->saveIfVersion('d71-empty', '{"status":"CLOSED"}', $validState);
            self::fail('Expected RateLimiterException for malformed nonempty circuit payload.');
        } catch (RateLimiterException) {
            self::assertSame('not-json', $this->executor->execute(['GET', $circuitKey]));
        }
    }
}
