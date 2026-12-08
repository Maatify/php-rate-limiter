<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Tests\System;

use Maatify\RateLimiter\Config\ApiHeavyProtectionPolicy;
use Maatify\RateLimiter\Config\LoginProtectionPolicy;
use Maatify\RateLimiter\Command\RateLimitCommand;
use Maatify\RateLimiter\DTO\BudgetConfigDTO;
use Maatify\RateLimiter\DTO\BudgetStateDTO;
use Maatify\RateLimiter\DTO\CircuitBreakerStateDTO;
use Maatify\RateLimiter\DTO\BoundedDistinctResultDTO;
use Maatify\RateLimiter\DTO\FailureStateDTO;
use Maatify\RateLimiter\DTO\RateLimitContextDTO;
use Maatify\RateLimiter\DTO\RateLimitOperationalKeyStateDTO;
use Maatify\RateLimiter\DTO\RateLimitStateDTO;
use Maatify\RateLimiter\Exception\BackendFailureException;
use Maatify\RateLimiter\Exception\RateLimiterException;
use Maatify\RateLimiter\Repository\CircuitBreakerStoreInterface;
use Maatify\RateLimiter\Repository\BoundedCorrelationStoreInterface;
use Maatify\RateLimiter\Service\CircuitBreaker;
use Maatify\RateLimiter\Service\DecayCalculator;
use Maatify\RateLimiter\Service\DeviceIdentityResolver;
use Maatify\RateLimiter\Service\EvaluationPipeline;
use Maatify\RateLimiter\Service\FailureModeResolver;
use Maatify\RateLimiter\Service\FingerprintHasher;
use Maatify\RateLimiter\Service\RateLimitOperationalReader;
use Maatify\RateLimiter\Service\RateLimiterEngine;
use Maatify\RateLimiter\Tests\Support\Clock\FixedClock;
use Maatify\RateLimiter\Tests\Support\FailureSignal\RecordingFailureSignalEmitter;
use Maatify\RateLimiter\Tests\Support\RateLimiter\InMemoryRateLimitStore;
use PHPUnit\Framework\TestCase;

final class TrackingCircuitBreakerStore implements CircuitBreakerStoreInterface
{
    /** @var array<string, CircuitBreakerStateDTO> */
    private array $states = [];

    public int $loadCalls = 0;
    public int $saveCalls = 0;

    public function load(string $policyName): ?CircuitBreakerStateDTO
    {
        $this->loadCalls++;

        return $this->states[$policyName] ?? null;
    }

    public function save(string $policyName, CircuitBreakerStateDTO $state): void
    {
        $this->saveCalls++;
        $this->states[$policyName] = $state;
    }

    public function seed(string $policyName, CircuitBreakerStateDTO $state): void
    {
        $this->states[$policyName] = $state;
    }
}

final class TrackingCorrelationStore implements BoundedCorrelationStoreInterface, \Maatify\RateLimiter\Repository\E1KeyspaceStoreInterface
{
    use \Maatify\RateLimiter\Tests\Support\E1View;

    public int $operations = 0;

    public function addDistinct(string $key, string $item, int $ttlSeconds): int
    {
        $this->operations++;

        return 0;
    }

    public function addDistinctBounded(string $key, string $item, int $ttlSeconds, int $maxDistinct): BoundedDistinctResultDTO
    {
        $this->operations++;

        return new BoundedDistinctResultDTO(1, true);
    }

    public function incrementWatchFlag(string $key, int $ttlSeconds): int
    {
        $this->operations++;

        return 0;
    }

    public function getWatchFlag(string $key): int
    {
        $this->operations++;

        return 0;
    }
}

final class RateLimitOperationalReaderTest extends TestCase
{
    public function testReadExposesEngineStateAndDoesNotMutateRuntimeStores(): void
    {
        $clock = new FixedClock('2025-01-01 12:00:00');
        $store = new InMemoryRateLimitStore($clock);
        $correlationStore = new TrackingCorrelationStore();
        $circuitBreakerStore = new TrackingCircuitBreakerStore();
        $emitter = new RecordingFailureSignalEmitter();
        $engine = $this->createEngine($clock, $store, $correlationStore, $circuitBreakerStore, $emitter);
        $context = new RateLimitContextDTO(
            '203.0.113.10',
            'Mozilla/5.0 Chrome/123',
            'account-123',
            ['platform' => 'web'],
        );

        $engine->limit($context, RateLimitCommand::recordSuccess('api_heavy_protection'));
        $deviceResolver = new DeviceIdentityResolver(new FingerprintHasher('test-secret'));
        $reader = new RateLimitOperationalReader(
            $deviceResolver,
            $store,
            $circuitBreakerStore,
            new DecayCalculator($clock),
            $clock,
            'test-secret',
            'prod',
        );

        $writesBefore = $store->writeCount();
        $correlationOperationsBefore = $correlationStore->operations;
        $circuitSavesBefore = $circuitBreakerStore->saveCalls;
        $circuitLoadsBefore = $circuitBreakerStore->loadCalls;
        $snapshot = $reader->read($context, new ApiHeavyProtectionPolicy());

        self::assertSame('api_heavy_protection', $snapshot->policyName);
        self::assertSame($clock->now()->getTimestamp(), $snapshot->observedAt);
        self::assertTrue($snapshot->backendHealthy);
        self::assertSame(1, $snapshot->scopes->k1->score?->value);
        self::assertSame(1, $snapshot->scopes->k2->score?->value);
        self::assertSame(1, $snapshot->scopes->k3?->score?->value);
        self::assertInstanceOf(RateLimitOperationalKeyStateDTO::class, $snapshot->scopes->k4);
        self::assertInstanceOf(RateLimitOperationalKeyStateDTO::class, $snapshot->scopes->k5);
        self::assertNull($snapshot->scopes->k4->score);
        self::assertNull($snapshot->scopes->k5->score);
        self::assertNull($snapshot->budget);
        self::assertNull($snapshot->circuitBreaker);
        self::assertSame($writesBefore, $store->writeCount());
        self::assertSame($correlationOperationsBefore, $correlationStore->operations);
        self::assertSame($circuitSavesBefore, $circuitBreakerStore->saveCalls);
        self::assertSame($circuitLoadsBefore + 1, $circuitBreakerStore->loadCalls);
    }

    /**
     * D77: the actual reader applies exact integer decay at a large valid native64 timestamp. The score is seeded at
     * epoch 0 with a maximal TTL (a supported synthetic store; real Redis does not support this clock domain) and the
     * clock then advances to `PHP_INT_MAX - 8`. Independent expected quotient: `intdiv(PHP_INT_MAX - 8, 180)`.
     */
    public function testReaderAppliesExactIntegerDecayAtALargeNative64Timestamp(): void
    {
        if (PHP_INT_SIZE !== 8) {
            self::markTestSkipped('The witness needs a 64-bit native integer.');
        }

        $clock = new FixedClock('@0');
        $store = new InMemoryRateLimitStore($clock);
        $context = new RateLimitContextDTO('203.0.113.10', 'Mozilla/5.0');
        $resolver = new DeviceIdentityResolver(new FingerprintHasher('test-secret'));
        $k1 = $this->key('api_heavy_protection', 'k1', 'prod', '203.0.113.10', 'test-secret');
        $quotient = (int) '51240955760304309';
        $layout = \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $k1);
        $layout->set($k1, $quotient + 1, PHP_INT_MAX);
        $observedAt = PHP_INT_MAX - 8;
        $clock->setNow(new \DateTimeImmutable('@' . $observedAt));
        $writesBefore = $store->writeCount();
        $expiresBefore = $store->expiresAt($k1);

        $snapshot = $this->reader($clock, $store, $resolver, new TrackingCircuitBreakerStore(), 'test-secret', null)
            ->read($context, new ApiHeavyProtectionPolicy());

        $k1State = $snapshot->scopes->k1;
        self::assertSame($observedAt, $snapshot->observedAt);
        self::assertTrue($snapshot->backendHealthy);
        self::assertNotNull($k1State->score);
        self::assertSame($quotient + 1, $k1State->score->value);
        self::assertSame(0, $k1State->score->updatedAt);
        self::assertSame(1, $k1State->effectiveScore);
        self::assertSame($writesBefore, $store->writeCount());
        self::assertSame($expiresBefore, $store->expiresAt($k1));
        // Independent persisted-state observation: the stored score and update time are unchanged after the read.
        $persisted = $layout->get($k1);
        self::assertNotNull($persisted);
        self::assertSame($quotient + 1, $persisted->value);
        self::assertSame(0, $persisted->updatedAt);
    }

    public function testReaderUsesNullableCanonicalScopesWithoutCreatingState(): void
    {
        $clock = new FixedClock();
        $store = new InMemoryRateLimitStore($clock);
        $circuitBreakerStore = new TrackingCircuitBreakerStore();
        $reader = new RateLimitOperationalReader(
            new DeviceIdentityResolver(new FingerprintHasher('test-secret')),
            $store,
            $circuitBreakerStore,
            new DecayCalculator($clock),
            $clock,
            'test-secret',
            'prod',
        );

        $ipv4 = $reader->read(new RateLimitContextDTO('203.0.113.10', 'Mozilla/5.0'), new ApiHeavyProtectionPolicy());
        self::assertInstanceOf(RateLimitOperationalKeyStateDTO::class, $ipv4->scopes->k1);
        self::assertInstanceOf(RateLimitOperationalKeyStateDTO::class, $ipv4->scopes->k2);
        self::assertInstanceOf(RateLimitOperationalKeyStateDTO::class, $ipv4->scopes->k3);
        self::assertNull($ipv4->scopes->k4);
        self::assertNull($ipv4->scopes->k5);

        $ipv6 = $reader->read(
            new RateLimitContextDTO('2001:db8:1234:5678::10', 'Mozilla/5.0', 'account-123', ['platform' => 'web']),
            new ApiHeavyProtectionPolicy(),
        );
        self::assertInstanceOf(RateLimitOperationalKeyStateDTO::class, $ipv6->scopes->k3);
        self::assertInstanceOf(RateLimitOperationalKeyStateDTO::class, $ipv6->scopes->k4);
        self::assertInstanceOf(RateLimitOperationalKeyStateDTO::class, $ipv6->scopes->k5);
    }

    public function testBudgetOwningPolicyWithoutAccountOmitsAccountScopesAndBudgetWithoutMutation(): void
    {
        $clock = new FixedClock();
        $store = new InMemoryRateLimitStore($clock);
        $correlationStore = new TrackingCorrelationStore();
        $circuitBreakerStore = new TrackingCircuitBreakerStore();
        $reader = new RateLimitOperationalReader(
            new DeviceIdentityResolver(new FingerprintHasher('test-secret')),
            $store,
            $circuitBreakerStore,
            new DecayCalculator($clock),
            $clock,
            'test-secret',
            'prod',
        );
        $context = new RateLimitContextDTO('203.0.113.10', 'Mozilla/5.0');
        $writesBefore = $store->writeCount();
        $circuitSavesBefore = $circuitBreakerStore->saveCalls;
        $correlationOperationsBefore = $correlationStore->operations;

        $snapshot = $reader->read($context, new LoginProtectionPolicy());

        self::assertNull($snapshot->scopes->k4);
        self::assertNull($snapshot->scopes->k5);
        self::assertNull($snapshot->budget);
        self::assertSame($writesBefore, $store->writeCount());
        self::assertSame($circuitSavesBefore, $circuitBreakerStore->saveCalls);
        self::assertSame($correlationOperationsBefore, $correlationStore->operations);
    }

    public function testRotationUsesCurrentStateBeforePreviousFallbackWithoutMerging(): void
    {
        $clock = new FixedClock();
        $context = new RateLimitContextDTO('203.0.113.10', 'Mozilla/5.0', 'account-123', ['platform' => 'web']);
        $resolver = new DeviceIdentityResolver(
            new FingerprintHasher('current-fingerprint'),
            new FingerprintHasher('previous-fingerprint'),
        );
        $device = $resolver->resolve($context);
        $store = new InMemoryRateLimitStore($clock);
        $circuitBreakerStore = new TrackingCircuitBreakerStore();

        $previousK4 = $this->key('login_protection', 'k4', 'prod', 'account-123', 'previous-outer');
        $currentK4 = $this->key('login_protection', 'k4', 'prod', 'account-123', 'current-outer');
        \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $previousK4)->set($previousK4, 9, 86400);
        \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $currentK4)->set($currentK4, 4, 86400);
        $reader = $this->reader($clock, $store, $resolver, $circuitBreakerStore, 'current-outer', 'previous-outer');
        $currentWins = $reader->read($context, new LoginProtectionPolicy());

        $currentK4State = $currentWins->scopes->k4;
        self::assertNotNull($currentK4State);
        self::assertSame(4, $currentK4State->score?->value);
        self::assertFalse($currentK4State->scoreFromPreviousGeneration);

        $fallbackStore = new InMemoryRateLimitStore($clock);
        \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($fallbackStore, $previousK4)->set($previousK4, 9, 86400);
        $previousK4Block = $previousK4;
        \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($fallbackStore, $previousK4Block)->block($previousK4Block, 2, 600);
        \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($fallbackStore, $previousK4)->incrementBudget($previousK4, 86400, 20);
        $previousMicro = $this->microCapKey('login_protection', 'account-123', $device->previousFingerprintHash, 'previous-outer');
        \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($fallbackStore, $previousMicro)->incrementBudget($previousMicro, 86400, 9);
        $previousCooldown = $this->cooldownKey('login_protection', 'account-123', 'prod', 'previous-outer');
        \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($fallbackStore, $previousCooldown)->increment($previousCooldown, 3600);
        $fallbackWritesBefore = $fallbackStore->writeCount();

        $fallbackReader = $this->reader(
            $clock,
            $fallbackStore,
            $resolver,
            new TrackingCircuitBreakerStore(),
            'current-outer',
            'previous-outer',
        );
        $fallback = $fallbackReader->read($context, new LoginProtectionPolicy());

        $fallbackK4State = $fallback->scopes->k4;
        self::assertNotNull($fallbackK4State);
        self::assertSame(9, $fallbackK4State->score?->value);
        self::assertTrue($fallbackK4State->scoreFromPreviousGeneration);
        self::assertNotNull($fallbackK4State->activeHardBlock);
        self::assertTrue($fallbackK4State->blockFromPreviousGeneration);
        $fallbackBudget = $fallback->budget;
        self::assertNotNull($fallbackBudget);
        self::assertSame(20, $fallbackBudget->accountBudget?->count);
        self::assertTrue($fallbackBudget->accountBudgetFromPreviousGeneration);
        self::assertTrue($fallbackBudget->accountBudgetActive);
        self::assertSame(9, $fallbackBudget->knownDeviceMicroCap?->count);
        self::assertTrue($fallbackBudget->knownDeviceMicroCapFromPreviousGeneration);
        self::assertTrue($fallbackBudget->knownDeviceMicroCapExceeded);
        self::assertTrue($fallbackBudget->cooldownFromPreviousGeneration);
        self::assertSame(3600, $fallbackBudget->cooldownRemainingSeconds);
        self::assertSame($fallbackWritesBefore, $fallbackStore->writeCount());
    }

    public function testCurrentBudgetWinsAndCircuitBreakerStateIsReadOnly(): void
    {
        $clock = new FixedClock();
        $store = new InMemoryRateLimitStore($clock);
        $resolver = new DeviceIdentityResolver(new FingerprintHasher('current-fingerprint'));
        $context = new RateLimitContextDTO('203.0.113.10', 'Mozilla/5.0', 'account-123', ['platform' => 'web']);
        $currentK4 = $this->key('login_protection', 'k4', 'prod', 'account-123', 'current-outer');
        $previousK4 = $this->key('login_protection', 'k4', 'prod', 'account-123', 'previous-outer');
        \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $currentK4)->incrementBudget($currentK4, 86400, 2);
        \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $previousK4)->incrementBudget($previousK4, 86400, 20);
        $circuitBreakerStore = new TrackingCircuitBreakerStore();
        $state = new CircuitBreakerStateDTO(FailureStateDTO::STATE_OPEN, [100], 100, 100, 0, [100], 700);
        $circuitBreakerStore->seed('login_protection', $state);
        $reader = $this->reader(
            $clock,
            $store,
            $resolver,
            $circuitBreakerStore,
            'current-outer',
            'previous-outer',
        );

        $before = $circuitBreakerStore->load('login_protection');
        $snapshot = $reader->read($context, new LoginProtectionPolicy());
        $after = $circuitBreakerStore->load('login_protection');

        $budget = $snapshot->budget;
        self::assertNotNull($budget);
        self::assertSame(2, $budget->accountBudget?->count);
        self::assertFalse($budget->accountBudgetFromPreviousGeneration);
        self::assertFalse($budget->accountBudgetActive);
        self::assertEquals($state, $snapshot->circuitBreaker);
        self::assertEquals($before, $after);
        self::assertSame(3, $circuitBreakerStore->loadCalls);
        self::assertSame(0, $circuitBreakerStore->saveCalls);
    }

    public function testOperationalJsonDoesNotExposeSecretsFingerprintsOrKeys(): void
    {
        $clock = new FixedClock();
        $store = new InMemoryRateLimitStore($clock);
        $reader = new RateLimitOperationalReader(
            new DeviceIdentityResolver(new FingerprintHasher('fingerprint-secret')),
            $store,
            new TrackingCircuitBreakerStore(),
            new DecayCalculator($clock),
            $clock,
            'outer-key-secret',
            'prod',
        );
        $context = new RateLimitContextDTO(
            '203.0.113.10',
            'Mozilla/5.0 Chrome/123',
            'account-123',
            ['platform' => 'web'],
            'session-device-123',
        );
        $snapshot = $reader->read($context, new LoginProtectionPolicy());
        $json = json_encode($snapshot, JSON_THROW_ON_ERROR);
        $device = (new DeviceIdentityResolver(new FingerprintHasher('fingerprint-secret')))->resolve($context);

        self::assertStringNotContainsString('outer-key-secret', $json);
        self::assertStringNotContainsString('fingerprint-secret', $json);
        self::assertStringNotContainsString((string) $device->fingerprintHash, $json);
        self::assertStringNotContainsString('session-device-123', $json);
        self::assertStringNotContainsString(
            $this->key('login_protection', 'k4', 'prod', 'account-123', 'outer-key-secret'),
            $json,
        );
    }

    public function testAccountBudgetEpochMembershipStaysExactAtNativeBoundaryAndControls(): void
    {
        $policy = new LoginProtectionPolicy(); // threshold = 20
        $context = new RateLimitContextDTO('203.0.113.10', 'Mozilla/5.0', 'd105-account', ['platform' => 'web']);
        $resolver = new DeviceIdentityResolver(
            new FingerprintHasher('current-fingerprint'),
            new FingerprintHasher('previous-fingerprint'),
        );
        $currentK4 = $this->key('login_protection', 'k4', 'prod', 'd105-account', 'current-outer');
        $previousK4 = $this->key('login_protection', 'k4', 'prod', 'd105-account', 'previous-outer');

        // Note: live cases deliver valid active BudgetStateDTOs via the captured E1 view;
        // expired/equality cases deliberately return an unfiltered DTO from the test-local
        // store as defensive predicate controls (a conforming RateLimitStoreInterface/DEC-032
        // store returns null once an epoch expires).
        $cases = [
            // Valid live state — native max boundary: PHP64 overflow witness (elapsed = 86399 < 86400 -> active)
            'native_max_one_second_before_expiry' => [PHP_INT_MAX, new BudgetStateDTO(20, PHP_INT_MAX - 86399), true],
            // Defensive predicate control — exact expiration equality at native max (elapsed = 86400 -> inactive)
            'native_max_exact_expiry' => [PHP_INT_MAX, new BudgetStateDTO(20, PHP_INT_MAX - 86400), false],
            // Valid live state — native max same second (elapsed = 0 -> active)
            'native_max_same_second' => [PHP_INT_MAX, new BudgetStateDTO(20, PHP_INT_MAX), true],
            // Native32 boundary controls (valid live + defensive predicate equality)
            'native32_one_second_before_expiry' => [2147483647, new BudgetStateDTO(20, 2147483647 - 86399), true],
            'native32_exact_expiry' => [2147483647, new BudgetStateDTO(20, 2147483647 - 86400), false],
            // Ordinary active (valid live) and expired (defensive predicate control)
            'ordinary_active' => [100_000, new BudgetStateDTO(20, 50_000), true],
            'ordinary_expired' => [100_000, new BudgetStateDTO(20, 13_600), false],
            // Valid live state — future epoch (clock skew: epochStart > now -> active)
            'future_epoch' => [1_000, new BudgetStateDTO(20, 5_000), true],
            'future_epoch_at_native_max' => [PHP_INT_MAX - 1, new BudgetStateDTO(20, PHP_INT_MAX), true],
            // Epoch zero (DEC-017 valid live; exact expiry is defensive predicate control)
            'epoch_zero_same_second' => [0, new BudgetStateDTO(20, 0), true],
            'epoch_zero_one_second_before_expiry' => [86399, new BudgetStateDTO(20, 0), true],
            'epoch_zero_exact_expiry' => [86400, new BudgetStateDTO(20, 0), false],
            // Valid live state — below threshold inside active epoch -> inactive
            'below_threshold_at_native_max' => [PHP_INT_MAX, new BudgetStateDTO(19, PHP_INT_MAX - 86399), false],
            // Valid conforming absent/expired store state -> inactive
            'absent_state' => [PHP_INT_MAX, null, false],
        ];

        foreach ($cases as $label => [$now, $budget, $expectedActive]) {
            $clock = new FixedClock('@' . $now);
            $budgetLookups = new \ArrayObject();
            $store = $this->customArithmeticStore(
                $clock,
                $budget !== null ? [$currentK4 => $budget] : [],
                [],
                $budgetLookups,
            );
            $reader = $this->reader($clock, $store, $resolver, new TrackingCircuitBreakerStore(), 'current-outer', 'previous-outer');
            $writesBefore = $store->writeCount();

            $snapshot = $reader->read($context, $policy);

            self::assertNotNull($snapshot->budget, $label);
            self::assertSame($expectedActive, $snapshot->budget->accountBudgetActive, $label);
            self::assertFalse($snapshot->budget->accountBudgetFromPreviousGeneration, $label);
            self::assertSame($writesBefore, $store->writeCount(), $label);
            self::assertContains($currentK4, $budgetLookups->getArrayCopy(), $label);
        }

        // Previous-generation parity at native boundary: Previous active & expired, and Current wins when both exist.
        $clock = new FixedClock('@' . PHP_INT_MAX);
        $prevActiveLookups = new \ArrayObject();
        $prevActiveStore = $this->customArithmeticStore($clock, [$previousK4 => new BudgetStateDTO(20, PHP_INT_MAX - 86399)], [], $prevActiveLookups);
        $prevActive = $this->reader($clock, $prevActiveStore, $resolver, new TrackingCircuitBreakerStore(), 'current-outer', 'previous-outer')->read($context, $policy);
        self::assertNotNull($prevActive->budget);
        self::assertTrue($prevActive->budget->accountBudgetFromPreviousGeneration);
        self::assertTrue($prevActive->budget->accountBudgetActive);
        self::assertSame(0, $prevActiveStore->writeCount());
        self::assertContains($previousK4, $prevActiveLookups->getArrayCopy());

        $prevExpiredStore = $this->customArithmeticStore($clock, [$previousK4 => new BudgetStateDTO(20, PHP_INT_MAX - 86400)], []);
        $prevExpired = $this->reader($clock, $prevExpiredStore, $resolver, new TrackingCircuitBreakerStore(), 'current-outer', 'previous-outer')->read($context, $policy);
        self::assertNotNull($prevExpired->budget);
        self::assertTrue($prevExpired->budget->accountBudgetFromPreviousGeneration);
        self::assertFalse($prevExpired->budget->accountBudgetActive);
        self::assertSame(0, $prevExpiredStore->writeCount());

        $bothStore = $this->customArithmeticStore($clock, [
            $currentK4 => new BudgetStateDTO(19, PHP_INT_MAX - 86399),
            $previousK4 => new BudgetStateDTO(20, PHP_INT_MAX - 86399),
        ], []);
        $both = $this->reader($clock, $bothStore, $resolver, new TrackingCircuitBreakerStore(), 'current-outer', 'previous-outer')->read($context, $policy);
        self::assertNotNull($both->budget);
        self::assertFalse($both->budget->accountBudgetFromPreviousGeneration);
        self::assertFalse($both->budget->accountBudgetActive);
        self::assertSame(0, $bothStore->writeCount());

        // DEC-017: negative epochStart or negative clock now fails explicitly with non-backend RateLimiterException and zero writes.
        $negEpochCircuit = new TrackingCircuitBreakerStore();
        $negEpochStore = $this->customArithmeticStore($clock, [$currentK4 => new BudgetStateDTO(20, -1)], []);
        $negEpochReader = $this->reader($clock, $negEpochStore, $resolver, $negEpochCircuit, 'current-outer', 'previous-outer');
        try {
            $negEpochReader->read($context, $policy);
            self::fail('Expected RateLimiterException for negative budget epochStart.');
        } catch (\Throwable $e) {
            self::assertNotInstanceOf(BackendFailureException::class, $e);
            self::assertInstanceOf(RateLimiterException::class, $e);
            self::assertSame('Budget epochStart timestamp must be a non-negative Unix timestamp.', $e->getMessage());
            self::assertSame(0, $negEpochStore->writeCount());
            self::assertSame(0, $negEpochCircuit->saveCalls);
        }

        $negClock = new FixedClock('@-1');
        $negClockCircuit = new TrackingCircuitBreakerStore();
        $negClockStore = $this->customArithmeticStore($negClock, [$currentK4 => new BudgetStateDTO(20, 0)], []);
        $negClockReader = $this->reader($negClock, $negClockStore, $resolver, $negClockCircuit, 'current-outer', 'previous-outer');
        try {
            $negClockReader->read($context, $policy);
            self::fail('Expected RateLimiterException for negative clock timestamp.');
        } catch (\Throwable $e) {
            self::assertNotInstanceOf(BackendFailureException::class, $e);
            self::assertInstanceOf(RateLimiterException::class, $e);
            self::assertSame('Budget clock timestamp must be a non-negative Unix timestamp.', $e->getMessage());
            self::assertSame(0, $negClockStore->writeCount());
            self::assertSame(0, $negClockCircuit->saveCalls);
        }
    }

    public function testCooldownRemainingDurationHandlesNativeBoundaryFutureSkewClampAndRangeRefusal(): void
    {
        $policy = new LoginProtectionPolicy(); // cooldown_seconds = 3600
        $context = new RateLimitContextDTO('203.0.113.10', 'Mozilla/5.0', 'd42-custom-account', ['platform' => 'web']);
        $resolver = new DeviceIdentityResolver(
            new FingerprintHasher('current-fingerprint'),
            new FingerprintHasher('previous-fingerprint'),
        );
        $currentCooldownKey = $this->cooldownKey('login_protection', 'd42-custom-account', 'prod', 'current-outer');
        $previousCooldownKey = $this->cooldownKey('login_protection', 'd42-custom-account', 'prod', 'previous-outer');

        $cases = [
            // Native max: updatedAt + 3600 overflows intermediate sum on both 32-bit and 64-bit, result is exact int 3600
            'native_max_zero_elapsed' => [PHP_INT_MAX, PHP_INT_MAX, 3600],
            'native_max_one_second_before_expiry' => [PHP_INT_MAX, PHP_INT_MAX - 3599, 1],
            'native_max_exact_expiry' => [PHP_INT_MAX, PHP_INT_MAX - 3600, 0],
            'native_max_past_expiry' => [PHP_INT_MAX, PHP_INT_MAX - 4000, 0],
            // Future marker / clock skew: representable
            'future_marker_ordinary' => [1_000, 1_010, 3610],
            // Future marker where updatedAt + 3600 overflows intermediate sum, but final result is exact PHP_INT_MAX
            'future_marker_exact_native_max_result' => [3600, PHP_INT_MAX, PHP_INT_MAX],
            // Epoch zero
            'epoch_zero' => [0, 0, 3600],
        ];

        foreach ($cases as $label => [$now, $updatedAt, $expectedRemaining]) {
            $clock = new FixedClock('@' . $now);
            $store = $this->customArithmeticStore($clock, [], [$currentCooldownKey => new RateLimitStateDTO(1, $updatedAt)]);
            $reader = $this->reader($clock, $store, $resolver, new TrackingCircuitBreakerStore(), 'current-outer', 'previous-outer');

            $snapshot = $reader->read($context, $policy);

            self::assertNotNull($snapshot->budget, $label);
            self::assertSame($expectedRemaining, $snapshot->budget->cooldownRemainingSeconds, $label);
            self::assertFalse($snapshot->budget->cooldownFromPreviousGeneration, $label);
            self::assertSame(0, $store->writeCount(), $label);
        }

        // Previous-generation fallback at native max
        $clock = new FixedClock('@' . PHP_INT_MAX);
        $prevStore = $this->customArithmeticStore($clock, [], [$previousCooldownKey => new RateLimitStateDTO(1, PHP_INT_MAX)]);
        $prevSnap = $this->reader($clock, $prevStore, $resolver, new TrackingCircuitBreakerStore(), 'current-outer', 'previous-outer')->read($context, $policy);
        self::assertNotNull($prevSnap->budget);
        self::assertTrue($prevSnap->budget->cooldownFromPreviousGeneration);
        self::assertSame(3600, $prevSnap->budget->cooldownRemainingSeconds);
        self::assertSame(0, $prevStore->writeCount());

        // Future marker whose FINAL remaining duration exceeds PHP_INT_MAX -> explicit non-backend RateLimiterException and zero writes
        $overflowClock = new FixedClock('@1000');
        $overflowCircuit = new TrackingCircuitBreakerStore();
        $overflowStore = $this->customArithmeticStore($overflowClock, [], [$currentCooldownKey => new RateLimitStateDTO(1, PHP_INT_MAX)]);
        $overflowReader = $this->reader($overflowClock, $overflowStore, $resolver, $overflowCircuit, 'current-outer', 'previous-outer');
        try {
            $overflowReader->read($context, $policy);
            self::fail('Expected RateLimiterException when final cooldown remaining exceeds native int.');
        } catch (\Throwable $e) {
            self::assertNotInstanceOf(BackendFailureException::class, $e);
            self::assertInstanceOf(RateLimiterException::class, $e);
            self::assertSame('Score arithmetic overflow: cooldown remaining is not representable as a PHP integer.', $e->getMessage());
            self::assertSame(0, $overflowStore->writeCount());
            self::assertSame(0, $overflowCircuit->saveCalls);
        }

        // Negative cooldown_seconds with future marker must preserve clamp to 0 (never return negative)
        $negDurationPolicy = new class extends LoginProtectionPolicy {
            public function getBudgetConfig(): BudgetConfigDTO
            {
                return new BudgetConfigDTO(20, 3, -10);
            }
        };
        $skewClock = new FixedClock('@1000');
        $clampedStore = $this->customArithmeticStore($skewClock, [], [$currentCooldownKey => new RateLimitStateDTO(1, 1005)]);
        $clampedSnap = $this->reader($skewClock, $clampedStore, $resolver, new TrackingCircuitBreakerStore(), 'current-outer', 'previous-outer')->read($context, $negDurationPolicy);
        self::assertNotNull($clampedSnap->budget);
        self::assertSame(0, $clampedSnap->budget->cooldownRemainingSeconds);

        $positiveRemainderStore = $this->customArithmeticStore($skewClock, [], [$currentCooldownKey => new RateLimitStateDTO(1, 1015)]);
        $positiveRemainderSnap = $this->reader($skewClock, $positiveRemainderStore, $resolver, new TrackingCircuitBreakerStore(), 'current-outer', 'previous-outer')->read($context, $negDurationPolicy);
        self::assertNotNull($positiveRemainderSnap->budget);
        self::assertSame(5, $positiveRemainderSnap->budget->cooldownRemainingSeconds);

        // DEC-017: negative updatedAt or negative clock now fails explicitly with non-backend RateLimiterException and zero writes
        $negUpdatedCircuit = new TrackingCircuitBreakerStore();
        $negUpdatedStore = $this->customArithmeticStore($skewClock, [], [$currentCooldownKey => new RateLimitStateDTO(1, -1)]);
        try {
            $this->reader($skewClock, $negUpdatedStore, $resolver, $negUpdatedCircuit, 'current-outer', 'previous-outer')->read($context, $policy);
            self::fail('Expected RateLimiterException for negative cooldown updatedAt.');
        } catch (\Throwable $e) {
            self::assertNotInstanceOf(BackendFailureException::class, $e);
            self::assertInstanceOf(RateLimiterException::class, $e);
            self::assertSame('Cooldown updatedAt timestamp must be a non-negative Unix timestamp.', $e->getMessage());
            self::assertSame(0, $negUpdatedStore->writeCount());
            self::assertSame(0, $negUpdatedCircuit->saveCalls);
        }

        $negNowClock = new FixedClock('@-1');
        $negNowCircuit = new TrackingCircuitBreakerStore();
        $negNowStore = $this->customArithmeticStore($negNowClock, [], [$currentCooldownKey => new RateLimitStateDTO(1, 0)]);
        try {
            $this->reader($negNowClock, $negNowStore, $resolver, $negNowCircuit, 'current-outer', 'previous-outer')->read($context, $policy);
            self::fail('Expected RateLimiterException for negative cooldown clock timestamp.');
        } catch (\Throwable $e) {
            self::assertNotInstanceOf(BackendFailureException::class, $e);
            self::assertInstanceOf(RateLimiterException::class, $e);
            self::assertSame('Cooldown clock timestamp must be a non-negative Unix timestamp.', $e->getMessage());
            self::assertSame(0, $negNowStore->writeCount());
            self::assertSame(0, $negNowCircuit->saveCalls);
        }
    }

    /**
     * Test-local custom store delivering exact E1-keyed BudgetStateDTO / RateLimitStateDTO
     * without relying on InMemoryRateLimitStore's internal epoch arithmetic.
     *
     * @param array<string, BudgetStateDTO> $e1Budgets
     * @param array<string, RateLimitStateDTO> $e1Scores
     * @param ?\ArrayObject<int, string> $e1BudgetLookups
     */
    private function customArithmeticStore(
        FixedClock $clock,
        array $e1Budgets,
        array $e1Scores,
        ?\ArrayObject $e1BudgetLookups = null,
    ): InMemoryRateLimitStore {
        return new class ($clock, $e1Budgets, $e1Scores, $e1BudgetLookups) extends InMemoryRateLimitStore {
            private bool $isFixtureAccountView = false;

            /**
             * @param array<string, BudgetStateDTO> $e1Budgets
             * @param array<string, RateLimitStateDTO> $e1Scores
             * @param ?\ArrayObject<int, string> $e1BudgetLookups
             */
            public function __construct(
                FixedClock $clock,
                private readonly array $e1Budgets,
                private readonly array $e1Scores,
                private readonly ?\ArrayObject $e1BudgetLookups,
            ) {
                parent::__construct($clock);
            }

            protected function initializeAccountView(object $view): void
            {
                parent::initializeAccountView($view);
                if ($view instanceof self) {
                    $view->isFixtureAccountView = true;
                }
            }

            public function get(string $key): ?RateLimitStateDTO
            {
                if ($this->isFixtureAccountView && array_key_exists($key, $this->e1Scores)) {
                    return $this->e1Scores[$key];
                }

                return parent::get($key);
            }

            public function getBudget(string $key): ?BudgetStateDTO
            {
                if ($this->isFixtureAccountView) {
                    if ($this->e1BudgetLookups !== null) {
                        $this->e1BudgetLookups->append($key);
                    }

                    return $this->e1Budgets[$key] ?? null;
                }

                return parent::getBudget($key);
            }

            public function getBudgetAt(string $key, int $now): ?BudgetStateDTO
            {
                return $this->getBudget($key);
            }

            public function peekBudget(string $key): ?BudgetStateDTO
            {
                return $this->getBudget($key);
            }

            public function peekBudgetAt(string $key, int $now): ?BudgetStateDTO
            {
                return $this->getBudget($key);
            }
        };
    }

    private function createEngine(
        FixedClock $clock,
        InMemoryRateLimitStore $store,
        TrackingCorrelationStore $correlationStore,
        TrackingCircuitBreakerStore $circuitBreakerStore,
        RecordingFailureSignalEmitter $emitter,
    ): RateLimiterEngine {
        $pipeline = new EvaluationPipeline(
            $store,
            $correlationStore,
            new DecayCalculator($clock),
            'test-secret',
            'prod',
            $clock,
            $clock,
            null,
            null,
        );

        return new RateLimiterEngine(
            new DeviceIdentityResolver(new FingerprintHasher('test-secret')),
            $pipeline,
            new CircuitBreaker($circuitBreakerStore, $emitter, $clock),
            new FailureModeResolver(),
            $emitter,
            $clock,
            [new ApiHeavyProtectionPolicy(), new LoginProtectionPolicy()],
        );
    }

    private function reader(
        FixedClock $clock,
        InMemoryRateLimitStore $store,
        DeviceIdentityResolver $resolver,
        TrackingCircuitBreakerStore $circuitBreakerStore,
        string $currentSecret,
        ?string $previousSecret,
    ): RateLimitOperationalReader {
        return new RateLimitOperationalReader(
            $resolver,
            $store,
            $circuitBreakerStore,
            new DecayCalculator($clock),
            $clock,
            $currentSecret,
            'prod',
            $previousSecret,
        );
    }

    private function key(string $policy, string $scope, string $environment, string $value, string $secret): string
    {
        return \Maatify\RateLimiter\Tests\Support\FixtureKeys::scope(($scope), ($policy), ($environment), ($value), $secret);
    }

    private function microCapKey(string $policy, string $accountId, ?string $fingerprint, string $secret): string
    {
        self::assertNotNull($fingerprint);

        return (new \Maatify\RateLimiter\Service\E1AccountScopeKeyDeriver('prod'))->derive('microcap.k5', ($policy), ($accountId), $secret, ($fingerprint));
    }

    private function cooldownKey(string $policy, string $accountId, string $environment, string $secret): string
    {
        return (new \Maatify\RateLimiter\Service\E1AccountScopeKeyDeriver(($environment)))->derive('budget_cooldown', ($policy), ($accountId), $secret);
    }
}
