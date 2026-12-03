<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Tests\Unit\Service;

use DateTimeImmutable;
use DateTimeZone;
use Maatify\RateLimiter\Config\ApiHeavyProtectionPolicy;
use Maatify\RateLimiter\Config\BlockPolicyInterface;
use Maatify\RateLimiter\Config\FailureFallbackConfigurationProviderInterface;
use Maatify\RateLimiter\Contract\FailureSignalEmitterInterface;
use Maatify\RateLimiter\DTO\BudgetConfigDTO;
use Maatify\RateLimiter\DTO\BudgetStateDTO;
use Maatify\RateLimiter\DTO\CircuitBreakerStateDTO;
use Maatify\RateLimiter\DTO\FailureFallbackConfigurationDTO;
use Maatify\RateLimiter\DTO\FailureFallbackRuleDTO;
use Maatify\RateLimiter\DTO\FailureSignalDTO;
use Maatify\RateLimiter\DTO\FailureStateDTO;
use Maatify\RateLimiter\DTO\PolicyThresholdsDTO;
use Maatify\RateLimiter\DTO\RateLimitStateDTO;
use Maatify\RateLimiter\DTO\ScoreDeltasDTO;
use Maatify\RateLimiter\DTO\ScoreThresholdsDTO;
use Maatify\RateLimiter\Enum\FailureFallbackDimensionEnum;
use Maatify\RateLimiter\Exception\RateLimiterException;
use Maatify\RateLimiter\Repository\CircuitBreakerStoreInterface;
use Maatify\RateLimiter\Repository\RateLimitStoreInterface;
use Maatify\RateLimiter\Service\BudgetTracker;
use Maatify\RateLimiter\Service\CircuitBreaker;
use Maatify\RateLimiter\Service\EvaluationPipeline;
use Maatify\RateLimiter\Service\LocalFallbackLimiter;
use Maatify\RateLimiter\Service\RateLimitOperationalReader;
use Maatify\SharedCommon\Contracts\ClockInterface;
use PHPUnit\Framework\TestCase;

final class Group4BudgetCircuitFallbackTest extends TestCase
{
    public function testD42CooldownRemainingArithmeticAvoidsIntermediateOverflowNearNativeMax(): void
    {
        $readerMethod = new \ReflectionMethod(RateLimitOperationalReader::class, 'remainingCooldownSeconds');
        $pipelineMethod = new \ReflectionMethod(EvaluationPipeline::class, 'remainingCooldownSeconds');

        $now = PHP_INT_MAX - 10;
        self::assertSame(3600, $readerMethod->invoke(null, $now, 3600, $now));
        self::assertSame(3600, $pipelineMethod->invoke(null, $now, 3600, $now));
        self::assertSame(1, $readerMethod->invoke(null, $now - 3599, 3600, $now));
        self::assertSame(0, $readerMethod->invoke(null, $now - 3600, 3600, $now));
    }

    public function testD43ApiHeavyDisabledLevelsDoNotActivateAtPhpIntMaxWhileCustomPolicyPreservesMaxThreshold(): void
    {
        $method = new \ReflectionMethod(EvaluationPipeline::class, 'determineLevel');
        $pipeline = (new \ReflectionClass(EvaluationPipeline::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(EvaluationPipeline::class, 'store'))->setValue($pipeline, $this->budgetStore(new BudgetStateDTO(0, 0)));

        $apiHeavy = new ApiHeavyProtectionPolicy();
        self::assertSame(1, $method->invoke($pipeline, PHP_INT_MAX, 'k2', $apiHeavy));
        self::assertSame(2, $method->invoke($pipeline, PHP_INT_MAX, 'k3', $apiHeavy));
        self::assertSame(3, $method->invoke($pipeline, PHP_INT_MAX, 'k1', $apiHeavy));

        $custom = new class () implements BlockPolicyInterface {
            public function getName(): string
            {
                return 'custom_max';
            }

            public function getScoreThresholds(): PolicyThresholdsDTO
            {
                return new PolicyThresholdsDTO(default: new ScoreThresholdsDTO(10, 20, PHP_INT_MAX));
            }

            public function getScoreDeltas(): ScoreDeltasDTO
            {
                return new ScoreDeltasDTO(1, 1);
            }

            public function getFailureMode(): string
            {
                return 'FAIL_OPEN';
            }

            public function getBudgetConfig(): ?BudgetConfigDTO
            {
                return null;
            }
        };
        self::assertSame(3, $method->invoke($pipeline, PHP_INT_MAX, 'k2', $custom));
    }

    public function testD49LocalProbeLeaseAndGuardExpiryRefuseUnrepresentableNativeSum(): void
    {
        $nowLease = PHP_INT_MAX - 60;
        $halfOpen = new CircuitBreakerStateDTO(
            FailureStateDTO::STATE_HALF_OPEN,
            [],
            $nowLease - 120,
            $nowLease - 120,
            $nowLease - 120,
            [],
            0,
        );
        $store = $this->inMemoryCircuitStore($halfOpen);
        /** @var \ArrayObject<int, string> $signals1 */
        $signals1 = new \ArrayObject();
        $cb = new CircuitBreaker($store, $this->recordingEmitter($signals1), $this->fixedClock($nowLease));

        /** @var \ArrayObject<int, bool> $probeCalled */
        $probeCalled = new \ArrayObject();
        try {
            $cb->attemptRecoveryProbeInMemory('login', function () use ($probeCalled): bool {
                $probeCalled->append(true);

                return true;
            });
            self::fail('Expected RateLimiterException for unrepresentable local probe lease expiry.');
        } catch (RateLimiterException) {
            self::assertCount(0, $probeCalled);
        }

        // Guard expiry overflow: now = PHP_INT_MAX - 300 -> 120s lease fits, 600s guard overflows.
        $nowGuard = PHP_INT_MAX - 300;
        $halfOpenGuard = new CircuitBreakerStateDTO(
            FailureStateDTO::STATE_HALF_OPEN,
            [],
            $nowGuard - 120,
            $nowGuard - 120,
            $nowGuard - 120,
            [$nowGuard - 60, $nowGuard - 30],
            0,
        );
        $store2 = $this->inMemoryCircuitStore($halfOpenGuard);
        /** @var \ArrayObject<int, string> $signals2 */
        $signals2 = new \ArrayObject();
        $cb2 = new CircuitBreaker($store2, $this->recordingEmitter($signals2), $this->fixedClock($nowGuard));

        try {
            $cb2->attemptRecoveryProbeInMemory('login', static fn(): bool => false);
            self::fail('Expected RateLimiterException for unrepresentable fail-closed guard expiry.');
        } catch (RateLimiterException) {
            self::assertCount(0, $signals2);
        }
    }

    public function testD51MixedWindowFallbackPopulationRetainsActiveSubjectsAfterShortWindowExpires(): void
    {
        $reflection = new \ReflectionClass(LocalFallbackLimiter::class);
        foreach (['counters', 'trackedSubjects', 'trackedSubjectExpiries'] as $prop) {
            $reflection->getProperty($prop)->setValue(null, []);
        }

        $policy90 = $this->fallbackPolicy('d51-shared', 90);
        $policy60 = $this->fallbackPolicy('d51-shared', 60);
        $clockAt10 = $this->fixedClock(10);

        for ($i = 0; $i < 4095; $i++) {
            self::assertTrue(LocalFallbackLimiter::check($clockAt10, $policy90, 'DEGRADED_MODE', '203.0.113.1', 'acct-' . $i));
        }
        // 4096th subject uses the shorter 60s window in the same bucket 0.
        self::assertTrue(LocalFallbackLimiter::check($clockAt10, $policy60, 'DEGRADED_MODE', '203.0.113.1', 'short-subject'));

        // At t=60, the 60s subject expires while all 4095 90s subjects remain active.
        $clockAt60 = $this->fixedClock(60);
        self::assertTrue(LocalFallbackLimiter::check($clockAt60, $policy90, 'DEGRADED_MODE', '203.0.113.1', 'new-4096th'));

        /** @var array<string, array<string, true>> $tracked */
        $tracked = $reflection->getProperty('trackedSubjects')->getValue();
        $totalTracked = array_sum(array_map('count', $tracked));
        self::assertSame(4096, $totalTracked, 'All 4095 active 90s subjects plus 1 replacement must remain tracked (cap 4096).');

        // A 4097th distinct subject must go to overflow, not grow active tracked subjects beyond 4096.
        self::assertTrue(LocalFallbackLimiter::check($clockAt60, $policy90, 'DEGRADED_MODE', '203.0.113.1', 'overflow-4097th'));
        /** @var array<string, array<string, true>> $trackedAfter */
        $trackedAfter = $reflection->getProperty('trackedSubjects')->getValue();
        self::assertSame(4096, array_sum(array_map('count', $trackedAfter)));
    }

    public function testD105BudgetTrackerEpochComparisonIsExactNearPhpIntMax(): void
    {
        $now = PHP_INT_MAX;
        $liveTracker = new BudgetTracker($this->budgetStore(new BudgetStateDTO(10, $now - 86399)), $this->fixedClock($now));
        self::assertTrue($liveTracker->isExceeded('k', 10));

        $expiredTracker = new BudgetTracker($this->budgetStore(new BudgetStateDTO(10, $now - 86400)), $this->fixedClock($now));
        self::assertFalse($expiredTracker->isExceeded('k', 10));
    }

    private function fixedClock(int $timestamp): ClockInterface
    {
        return new class ($timestamp) implements ClockInterface {
            public function __construct(private readonly int $timestamp) {}

            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable('@' . $this->timestamp);
            }

            public function getTimezone(): DateTimeZone
            {
                return new DateTimeZone('UTC');
            }
        };
    }

    private function fallbackPolicy(string $name, int $windowSeconds): BlockPolicyInterface
    {
        return new class ($name, $windowSeconds) implements BlockPolicyInterface, FailureFallbackConfigurationProviderInterface {
            public function __construct(private readonly string $name, private readonly int $windowSeconds) {}

            public function getName(): string
            {
                return $this->name;
            }

            public function getScoreThresholds(): PolicyThresholdsDTO
            {
                return new PolicyThresholdsDTO(default: new ScoreThresholdsDTO(10, 20, 30));
            }

            public function getScoreDeltas(): ScoreDeltasDTO
            {
                return new ScoreDeltasDTO(1, 1);
            }

            public function getFailureMode(): string
            {
                return 'FAIL_SOFT';
            }

            public function getBudgetConfig(): ?BudgetConfigDTO
            {
                return null;
            }

            public function getFailureFallbackConfiguration(): FailureFallbackConfigurationDTO
            {
                return new FailureFallbackConfigurationDTO([
                    new FailureFallbackRuleDTO(FailureFallbackDimensionEnum::ACCOUNT, 10, $this->windowSeconds),
                ]);
            }
        };
    }

    private function inMemoryCircuitStore(?CircuitBreakerStateDTO $initial): CircuitBreakerStoreInterface
    {
        return new class ($initial) implements CircuitBreakerStoreInterface {
            public function __construct(public ?CircuitBreakerStateDTO $state) {}

            public function load(string $policyName): ?CircuitBreakerStateDTO
            {
                return $this->state;
            }

            public function save(string $policyName, CircuitBreakerStateDTO $state): void
            {
                $this->state = $state;
            }
        };
    }

    /** @param \ArrayObject<int, string> $signals */
    private function recordingEmitter(\ArrayObject $signals): FailureSignalEmitterInterface
    {
        return new class ($signals) implements FailureSignalEmitterInterface {
            /** @param \ArrayObject<int, string> $signals */
            public function __construct(private readonly \ArrayObject $signals) {}

            public function emit(FailureSignalDTO $signal): void
            {
                $this->signals->append($signal->type);
            }
        };
    }

    private function budgetStore(BudgetStateDTO $state): RateLimitStoreInterface
    {
        return new class ($state) implements RateLimitStoreInterface {
            public function __construct(private readonly BudgetStateDTO $state) {}

            public function increment(string $key, int $ttlSeconds, int $amount = 1): int
            {
                return 0;
            }

            public function get(string $key): ?RateLimitStateDTO
            {
                return null;
            }

            public function set(string $key, int $value, int $ttlSeconds): void {}

            public function block(string $key, int $level, int $durationSeconds): void {}

            public function checkBlock(string $key): ?\Maatify\RateLimiter\DTO\BlockStateDTO
            {
                return null;
            }

            public function incrementBudget(string $key, int $epochDurationSeconds, int $amount = 1): BudgetStateDTO
            {
                return $this->state;
            }

            public function getBudget(string $key): BudgetStateDTO
            {
                return $this->state;
            }

            public function isHealthy(): bool
            {
                return true;
            }
        };
    }
}
