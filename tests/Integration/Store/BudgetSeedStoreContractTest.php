<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Tests\Integration\Store;

use Maatify\RateLimiter\DTO\BudgetStateDTO;
use Maatify\RateLimiter\Exception\BackendFailureException;
use Maatify\RateLimiter\Exception\RateLimiterException;
use Maatify\RateLimiter\Repository\BudgetSeedStoreInterface;
use Maatify\RateLimiter\Tests\Support\Clock\FixedClock;
use Maatify\RateLimiter\Tests\Support\RateLimiter\InMemoryRateLimitStore;
use PHPUnit\Framework\TestCase;

final class BudgetSeedStoreContractTest extends TestCase
{
    private FixedClock $clock;
    private BudgetSeedStoreInterface $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->clock = new FixedClock('2025-01-01 12:00:00');
        $this->store = new InMemoryRateLimitStore($this->clock);
    }

    public function testValidPreviousEpochSeedInitializesBudgetPreservingEpochStart(): void
    {
        $now = $this->clock->now()->getTimestamp();
        $seed = new BudgetStateDTO(7, $now - 3600);

        $result = $this->store->incrementBudgetWithSeed('key-a', 86400, $seed, 1);

        $this->assertSame(8, $result->count);
        $this->assertSame($seed->epochStart, $result->epochStart);

        $stored = $this->store->getBudget('key-a');
        $this->assertNotNull($stored);
        $this->assertSame(8, $stored->count);
        $this->assertSame($seed->epochStart, $stored->epochStart);
    }

    public function testExistingV2BudgetIgnoresSeed(): void
    {
        $now = $this->clock->now()->getTimestamp();
        $existing = $this->store->incrementBudget('key-b', 86400, 3);
        $seed = new BudgetStateDTO(100, $now - 86400);

        $result = $this->store->incrementBudgetWithSeed('key-b', 86400, $seed, 1);

        $this->assertSame(4, $result->count);
        $this->assertSame($existing->epochStart, $result->epochStart);
        $this->assertSame($now, $result->epochStart);
    }

    public function testRepeatedSeedCallsDoNotReseedExistingState(): void
    {
        $now = $this->clock->now()->getTimestamp();
        $seed = new BudgetStateDTO(7, $now - 3600);

        $first = $this->store->incrementBudgetWithSeed('key-c', 86400, $seed, 1);
        $second = $this->store->incrementBudgetWithSeed('key-c', 86400, $seed, 1);

        $this->assertSame(8, $first->count);
        $this->assertSame($seed->epochStart, $first->epochStart);
        $this->assertSame(9, $second->count);
        $this->assertSame($seed->epochStart, $second->epochStart);
    }

    public function testExpiredSeedStartsANewEpoch(): void
    {
        $now = $this->clock->now()->getTimestamp();
        $seed = new BudgetStateDTO(7, $now - 7200);

        $result = $this->store->incrementBudgetWithSeed('key-d', 3600, $seed, 5);

        $this->assertSame(5, $result->count);
        $this->assertSame($now, $result->epochStart);
    }

    public function testSeedExpiringExactlyAtTheBoundaryStartsANewEpoch(): void
    {
        $now = $this->clock->now()->getTimestamp();
        $seed = new BudgetStateDTO(7, $now - 3600);

        $result = $this->store->incrementBudgetWithSeed('key-e', 3600, $seed, 3);

        $this->assertSame(3, $result->count);
        $this->assertSame($now, $result->epochStart);

        $stored = $this->store->getBudget('key-e');
        $this->assertNotNull($stored);
        $this->assertSame(3, $stored->count);
        $this->assertSame($now, $stored->epochStart);
    }

    public function testFixedEpochRemainsFixedAfterANormalIncrement(): void
    {
        $now = $this->clock->now()->getTimestamp();
        $seed = new BudgetStateDTO(7, $now - 3600);

        $this->store->incrementBudgetWithSeed('key-f', 86400, $seed, 1);

        $result = $this->store->incrementBudget('key-f', 86400, 1);

        $this->assertSame(9, $result->count);
        $this->assertSame($seed->epochStart, $result->epochStart);
    }

    public function testD44RejectsNegativeSelectedLiveSeedWithoutWriteAndPreservesControls(): void
    {
        $now = $this->clock->now()->getTimestamp();
        $store = new InMemoryRateLimitStore($this->clock);

        foreach ([[-5, 1], [-1, 1], [-1, 5]] as [$seedCount, $amount]) {
            $writesBefore = $store->writeCount();
            try {
                $store->incrementBudgetWithSeed('key-neg-' . $seedCount . '-' . $amount, 86400, new BudgetStateDTO($seedCount, $now - 60), $amount);
                $this->fail('Expected RateLimiterException for negative selected budget seed.');
            } catch (BackendFailureException $e) {
                $this->fail('Raised BackendFailureException instead of contract refusal: ' . $e->getMessage());
            } catch (RateLimiterException) {
                $this->assertSame($writesBefore, $store->writeCount());
                $this->assertNull($store->getBudget('key-neg-' . $seedCount . '-' . $amount));
            }
        }

        // Valid zero seed is accepted
        $zero = $store->incrementBudgetWithSeed('key-zero-seed', 86400, new BudgetStateDTO(0, $now - 60), 1);
        $this->assertSame(1, $zero->count);
        $this->assertSame($now - 60, $zero->epochStart);

        // Active Current ignores unused negative seed
        $existing = $store->incrementBudget('key-active-cur', 86400, 2);
        $afterActive = $store->incrementBudgetWithSeed('key-active-cur', 86400, new BudgetStateDTO(-5, $now - 60), 1);
        $this->assertSame(3, $afterActive->count);
        $this->assertSame($existing->epochStart, $afterActive->epochStart);

        // Expired negative seed starts a fresh epoch
        $fresh = $store->incrementBudgetWithSeed('key-expired-neg', 3600, new BudgetStateDTO(-5, $now - 3600), 2);
        $this->assertSame(2, $fresh->count);
        $this->assertSame($now, $fresh->epochStart);
    }

    public function testR9aRejectsNativeCountOverflowBeforeMutationOnNormalAndSeededPaths(): void
    {
        $now = $this->clock->now()->getTimestamp();
        $store = new InMemoryRateLimitStore($this->clock);

        // 1. Positive control: reaching PHP_INT_MAX exactly on incrementBudget() succeeds.
        $atMax = $store->incrementBudget('key-max', 86400, PHP_INT_MAX - 1);
        $this->assertSame(PHP_INT_MAX - 1, $atMax->count);
        $atMax = $store->incrementBudget('key-max', 86400, 1);
        $this->assertSame(PHP_INT_MAX, $atMax->count);

        // 2. Overflow on incrementBudget() refuses before mutation and leaves state + writeCount unchanged.
        $writesBefore = $store->writeCount();
        try {
            $store->incrementBudget('key-max', 86400, 1);
            $this->fail('Expected RateLimiterException on incrementBudget() overflow.');
        } catch (BackendFailureException $e) {
            $this->fail('Raised BackendFailureException instead of contract refusal: ' . $e->getMessage());
        } catch (RateLimiterException) {
            $this->assertSame($writesBefore, $store->writeCount());
            $stored = $store->getBudget('key-max');
            $this->assertNotNull($stored);
            $this->assertSame(PHP_INT_MAX, $stored->count);
        }

        // 3. Overflow on active Current branch of incrementBudgetWithSeed() refuses before mutation.
        $writesBefore = $store->writeCount();
        try {
            $store->incrementBudgetWithSeed('key-max', 86400, new BudgetStateDTO(1, $now - 60), 1);
            $this->fail('Expected RateLimiterException on active-Current incrementBudgetWithSeed() overflow.');
        } catch (BackendFailureException $e) {
            $this->fail('Raised BackendFailureException instead of contract refusal: ' . $e->getMessage());
        } catch (RateLimiterException) {
            $this->assertSame($writesBefore, $store->writeCount());
            $stored = $store->getBudget('key-max');
            $this->assertNotNull($stored);
            $this->assertSame(PHP_INT_MAX, $stored->count);
        }

        // 4. Overflow on selected active seed branch of incrementBudgetWithSeed() refuses before mutation.
        $writesBefore = $store->writeCount();
        try {
            $store->incrementBudgetWithSeed('key-seed-max', 86400, new BudgetStateDTO(PHP_INT_MAX, $now - 60), 1);
            $this->fail('Expected RateLimiterException on selected-seed incrementBudgetWithSeed() overflow.');
        } catch (BackendFailureException $e) {
            $this->fail('Raised BackendFailureException instead of contract refusal: ' . $e->getMessage());
        } catch (RateLimiterException) {
            $this->assertSame($writesBefore, $store->writeCount());
            $this->assertNull($store->getBudget('key-seed-max'));
        }
    }
}
