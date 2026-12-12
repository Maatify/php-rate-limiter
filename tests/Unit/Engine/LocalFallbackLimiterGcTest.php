<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Tests\Unit\Engine;

use Maatify\RateLimiter\Config\BlockPolicyInterface;
use Maatify\RateLimiter\Config\FailureFallbackConfigurationProviderInterface;
use Maatify\RateLimiter\Config\LoginProtectionPolicy;
use Maatify\RateLimiter\Config\OtpProtectionPolicy;
use Maatify\RateLimiter\DTO\BudgetConfigDTO;
use Maatify\RateLimiter\DTO\FailureFallbackConfigurationDTO;
use Maatify\RateLimiter\DTO\FailureFallbackRuleDTO;
use Maatify\RateLimiter\DTO\PolicyThresholdsDTO;
use Maatify\RateLimiter\DTO\ScoreDeltasDTO;
use Maatify\RateLimiter\Enum\FailureFallbackDimensionEnum;
use Maatify\RateLimiter\Service\LocalFallbackLimiter;
use Maatify\RateLimiter\Tests\Support\Clock\FixedClock;
use PHPUnit\Framework\TestCase;

class LocalFallbackLimiterGcTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->resetFallbackState();
    }

    protected function tearDown(): void
    {
        $this->resetFallbackState();
        parent::tearDown();
    }

    private function resetFallbackState(): void
    {
        $reflection = new \ReflectionClass(LocalFallbackLimiter::class);

        $reflection->getProperty('counters')->setValue(null, []);
        $reflection->getProperty('trackedSubjects')->setValue(null, []);
        $reflection->getProperty('trackedSubjectExpiries')->setValue(null, []);
    }

    public function testGcRemovesExpiredBucketsAndPreservesCurrentBuckets(): void
    {
        $clock = new FixedClock('2025-01-01 12:00:00');
        $ip = '198.51.100.40';
        $policy = new OtpProtectionPolicy();

        $this->assertTrue(
            LocalFallbackLimiter::check($clock, $policy, 'DEGRADED_MODE', $ip),
        );
        $namespace = 'fallback:' . hash('sha256', $policy->getName());
        $staleBucketKey = $namespace . ':ip_prefix:' . intdiv($clock->now()->getTimestamp(), 900) . ':subject:' . hash('sha256', $namespace . ':ip_prefix:' . $ip);

        // A new window is created and expired historical state is collected.
        $clock->setNow(new \DateTimeImmutable('2025-01-01 13:00:00'));
        $this->assertTrue(
            LocalFallbackLimiter::check($clock, $policy, 'DEGRADED_MODE', $ip),
        );
        $currentBucketKey = $namespace . ':ip_prefix:' . intdiv($clock->now()->getTimestamp(), 900) . ':subject:' . hash('sha256', $namespace . ':ip_prefix:' . $ip);

        // The current window remains valid while the old one is gone.
        $clock->setNow(new \DateTimeImmutable('2025-01-01 13:00:01'));
        $this->assertTrue(
            LocalFallbackLimiter::check($clock, $policy, 'DEGRADED_MODE', $ip),
        );

        $reflection = new \ReflectionClass(LocalFallbackLimiter::class);
        $countersProperty = $reflection->getProperty('counters');
        /** @var array<string, mixed> $counters */
        $counters = $countersProperty->getValue();
        $bucketKeys = array_keys($counters);

        $this->assertNotContains($staleBucketKey, $bucketKeys);
        $this->assertContains($currentBucketKey, $bucketKeys);
        $this->assertCount(1, $bucketKeys);
    }

    public function testSameProfilePoliciesDoNotShareProcessLocalCounters(): void
    {
        $clock = new FixedClock('2025-01-01 12:00:00');
        $first = new class extends LoginProtectionPolicy {
            public function getName(): string
            {
                return 'custom-primary-one';
            }
        };
        $second = new class extends LoginProtectionPolicy {
            public function getName(): string
            {
                return 'custom-primary-two';
            }
        };

        for ($index = 0; $index < 3; $index++) {
            self::assertTrue(LocalFallbackLimiter::check($clock, $first, 'DEGRADED_MODE', '198.51.100.41', 'shared-account'));
        }
        self::assertFalse(LocalFallbackLimiter::check($clock, $first, 'DEGRADED_MODE', '198.51.100.41', 'shared-account'));
        self::assertTrue(LocalFallbackLimiter::check($clock, $second, 'DEGRADED_MODE', '198.51.100.41', 'shared-account'));
    }

    public function testCapacityUsesConservativeOverflowWithoutEvictingTrackedSubjects(): void
    {
        $clock = new FixedClock('2025-01-01 12:00:00');
        $policy = new class extends LoginProtectionPolicy {
            public function getName(): string
            {
                return 'bounded-fallback-capacity';
            }
        };

        for ($index = 1; $index <= 4096; $index++) {
            self::assertTrue(LocalFallbackLimiter::check(
                $clock,
                $policy,
                'DEGRADED_MODE',
                'subject-' . $index,
                'account-' . $index,
            ));
        }

        self::assertTrue(LocalFallbackLimiter::check(
            $clock,
            $policy,
            'DEGRADED_MODE',
            'subject-4097',
            'account-4097',
        ));
        self::assertTrue(LocalFallbackLimiter::check(
            $clock,
            $policy,
            'DEGRADED_MODE',
            'subject-1',
            'account-1',
        ));

        $reflection = new \ReflectionClass(LocalFallbackLimiter::class);
        $trackedProperty = $reflection->getProperty('trackedSubjects');
        /** @var array<string, array<string, true>> $tracked */
        $tracked = $trackedProperty->getValue();
        self::assertCount(2, $tracked);
        foreach (array_values($tracked) as $subjects) {
            self::assertCount(4096, $subjects);
        }

        for ($index = 0; $index < 120; $index++) {
            LocalFallbackLimiter::check($clock, $policy, 'DEGRADED_MODE', 'overflow-' . $index, 'overflow-' . $index);
        }
        self::assertFalse(LocalFallbackLimiter::check(
            $clock,
            $policy,
            'DEGRADED_MODE',
            'overflow-final',
            'overflow-final',
        ));

        $clock->setNow(new \DateTimeImmutable('2025-01-01 12:15:00'));
        self::assertTrue(LocalFallbackLimiter::check(
            $clock,
            $policy,
            'DEGRADED_MODE',
            'subject-after-rollover',
            'account-after-rollover',
        ));
        $tracked = $trackedProperty->getValue();
        self::assertIsArray($tracked);
        self::assertCount(2, $tracked);
        foreach (array_values($tracked) as $subjects) {
            self::assertIsArray($subjects);
            self::assertCount(1, $subjects);
        }
    }

    public function testMixedWindowPopulationRetainsActiveCountersAndEnforcesCapAfterShortWindowExpiry(): void
    {
        $policyName = 'd51-mixed-lifetime';
        $policy90 = $this->accountFallbackPolicy($policyName, 3, 90);
        $policy60 = $this->accountFallbackPolicy($policyName, 3, 60);
        $clock = new FixedClock('@10');
        $ip = '203.0.113.10';

        // Phase A (t=10): 4095 subjects under 90s rule (bucket 0, expires at 90) + 1 subject under 60s rule (bucket 0, expires at 60).
        for ($index = 0; $index < 4095; $index++) {
            self::assertTrue(LocalFallbackLimiter::check($clock, $policy90, 'DEGRADED_MODE', $ip, 'acct-' . $index));
        }
        // Hit acct-0 a second time to verify count and original lifetime retention after short-window GC.
        self::assertTrue(LocalFallbackLimiter::check($clock, $policy90, 'DEGRADED_MODE', $ip, 'acct-0'));
        self::assertTrue(LocalFallbackLimiter::check($clock, $policy60, 'DEGRADED_MODE', $ip, 'short-subject'));

        $namespace = 'fallback:' . hash('sha256', $policyName);
        $populationKey = $namespace . ':account:0';
        $acct0Subject = $namespace . ':account:acct-0';
        $acct0BucketKey = $populationKey . ':subject:' . hash('sha256', $acct0Subject);
        $shortSubject = $namespace . ':account:short-subject';
        $shortBucketKey = $populationKey . ':subject:' . hash('sha256', $shortSubject);
        $overflowBucketKey = $populationKey . ':overflow';

        [$countersAt10, $trackedAt10] = $this->readFallbackState();
        self::assertCount(4096, $countersAt10);
        self::assertCount(4096, $trackedAt10[$populationKey] ?? []);
        self::assertArrayNotHasKey($overflowBucketKey, $countersAt10);

        // Phase B (t=60): 60s counter expires while all 4095 90s counters remain active until t=90.
        $clock->setNow(new \DateTimeImmutable('@60'));
        self::assertTrue(LocalFallbackLimiter::check($clock, $policy90, 'DEGRADED_MODE', $ip, 'replacement-4096th'));

        [$countersAt60, $trackedAt60] = $this->readFallbackState();
        $trackedPopulation = $trackedAt60[$populationKey] ?? [];
        $activeSubjectCounters = array_filter(
            array_keys($countersAt60),
            static fn(string $key): bool => str_starts_with($key, $populationKey . ':subject:'),
        );

        self::assertArrayNotHasKey($shortBucketKey, $countersAt60, 'Expired short-window counter must be collected.');
        self::assertArrayNotHasKey($shortSubject, $trackedPopulation, 'Expired short-window subject must be reclaimed from population index.');
        self::assertCount(4096, $activeSubjectCounters, 'Active subject counters in the population must remain capped at 4096.');
        self::assertCount(4096, $trackedPopulation, 'Population index must stay aligned with the 4096 active subject counters.');

        // Verify exact 1-to-1 correspondence between the reconciled population index and surviving per-subject counters.
        $expectedTrackedSubjects = [];
        $expectedCounterKeys = [];
        for ($index = 0; $index < 4095; $index++) {
            $subject = $namespace . ':account:acct-' . $index;
            $expectedTrackedSubjects[] = $subject;
            $expectedCounterKeys[] = $populationKey . ':subject:' . hash('sha256', $subject);
        }
        $replacementSubject = $namespace . ':account:replacement-4096th';
        $expectedTrackedSubjects[] = $replacementSubject;
        $expectedCounterKeys[] = $populationKey . ':subject:' . hash('sha256', $replacementSubject);

        $actualTrackedSubjects = array_keys($trackedPopulation);
        $actualCounterKeys = array_values($activeSubjectCounters);
        sort($expectedTrackedSubjects);
        sort($actualTrackedSubjects);
        sort($expectedCounterKeys);
        sort($actualCounterKeys);
        self::assertSame($expectedTrackedSubjects, $actualTrackedSubjects, 'Reconciled population index must match the exact surviving 4095 subjects plus replacement.');
        self::assertSame($expectedCounterKeys, $actualCounterKeys, 'Active per-subject counter keys must correspond 1-to-1 with tracked population members.');

        self::assertArrayHasKey($acct0BucketKey, $countersAt60);
        self::assertArrayHasKey($acct0Subject, $trackedPopulation);
        self::assertSame(['count' => 2, 'createdAt' => 10, 'lifetime' => 80], $countersAt60[$acct0BucketKey]);

        // Still-live subject retains its accumulated count and own-window Retry-After (90 - 60 = 30s).
        self::assertNull(LocalFallbackLimiter::evaluate($clock, $policy90, 'DEGRADED_MODE', $ip, 'acct-0'));
        self::assertSame(30, LocalFallbackLimiter::evaluate($clock, $policy90, 'DEGRADED_MODE', $ip, 'acct-0'));

        // Unseen 4097th+ subjects must route to conservative overflow and never exceed 4096 active subject counters.
        for ($index = 1; $index <= 3; $index++) {
            self::assertNull(LocalFallbackLimiter::evaluate($clock, $policy90, 'DEGRADED_MODE', $ip, 'overflow-' . $index));
        }
        self::assertSame(30, LocalFallbackLimiter::evaluate($clock, $policy90, 'DEGRADED_MODE', $ip, 'overflow-4'));

        [$countersAfterOverflow, $trackedAfterOverflow] = $this->readFallbackState();
        $activeSubjectCountersAfterOverflow = array_filter(
            array_keys($countersAfterOverflow),
            static fn(string $key): bool => str_starts_with($key, $populationKey . ':subject:'),
        );
        self::assertCount(4096, $activeSubjectCountersAfterOverflow, 'Overflow subjects must not create additional per-subject counters beyond 4096.');
        self::assertCount(4096, $trackedAfterOverflow[$populationKey] ?? []);
        self::assertArrayHasKey($overflowBucketKey, $countersAfterOverflow);
        self::assertSame(4, $countersAfterOverflow[$overflowBucketKey]['count']);

        // Existing tracked subject is not evicted or blocked by overflow exhaustion.
        self::assertNull(LocalFallbackLimiter::evaluate($clock, $policy90, 'DEGRADED_MODE', $ip, 'acct-1'));

        // Phase C (t=90): long window expires; all bucket-0 counters and tracked subjects are collected cleanly.
        $clock->setNow(new \DateTimeImmutable('@90'));
        self::assertTrue(LocalFallbackLimiter::check($clock, $policy90, 'DEGRADED_MODE', $ip, 'post-reset-subject'));

        [$countersAt90, $trackedAt90] = $this->readFallbackState();
        self::assertArrayNotHasKey($populationKey, $trackedAt90);
        self::assertCount(1, $countersAt90);
        self::assertCount(1, $trackedAt90);

        // Phase D (identical-config control): single 90s config fills to 4096, overflows, and resets cleanly at t=180.
        $nextPopulationKey = $namespace . ':account:1';
        for ($index = 0; $index < 4095; $index++) {
            self::assertTrue(LocalFallbackLimiter::check($clock, $policy90, 'DEGRADED_MODE', $ip, 'ctrl-' . $index));
        }
        self::assertNull(LocalFallbackLimiter::evaluate($clock, $policy90, 'DEGRADED_MODE', $ip, 'ctrl-overflow-1'));
        [$countersCtrl, $trackedCtrl] = $this->readFallbackState();
        self::assertCount(4096, $trackedCtrl[$nextPopulationKey] ?? []);
        self::assertArrayHasKey($nextPopulationKey . ':overflow', $countersCtrl);

        $clock->setNow(new \DateTimeImmutable('@180'));
        self::assertTrue(LocalFallbackLimiter::check($clock, $policy90, 'DEGRADED_MODE', $ip, 'ctrl-after-reset'));
        [$countersAt180, $trackedAt180] = $this->readFallbackState();
        self::assertArrayNotHasKey($nextPopulationKey, $trackedAt180);
        self::assertCount(1, $countersAt180);
    }

    /**
     * @return array{
     *     0: array<string, array{count: int, createdAt: int, lifetime: int}>,
     *     1: array<string, array<string, true>>
     * }
     */
    private function readFallbackState(): array
    {
        $reflection = new \ReflectionClass(LocalFallbackLimiter::class);
        /** @var array<string, array{count: int, createdAt: int, lifetime: int}> $counters */
        $counters = $reflection->getProperty('counters')->getValue();
        /** @var array<string, array<string, true>> $tracked */
        $tracked = $reflection->getProperty('trackedSubjects')->getValue();

        return [$counters, $tracked];
    }

    private function accountFallbackPolicy(string $name, int $limit, int $windowSeconds): BlockPolicyInterface
    {
        return new class ($name, $limit, $windowSeconds) implements BlockPolicyInterface, FailureFallbackConfigurationProviderInterface {
            public function __construct(
                private readonly string $name,
                private readonly int $limit,
                private readonly int $windowSeconds,
            ) {}

            public function getName(): string
            {
                return $this->name;
            }

            public function getScoreThresholds(): PolicyThresholdsDTO
            {
                return new PolicyThresholdsDTO();
            }

            public function getScoreDeltas(): ScoreDeltasDTO
            {
                return new ScoreDeltasDTO();
            }

            public function getFailureMode(): string
            {
                return 'FAIL_CLOSED';
            }

            public function getBudgetConfig(): ?BudgetConfigDTO
            {
                return null;
            }

            public function getFailureFallbackConfiguration(): FailureFallbackConfigurationDTO
            {
                return new FailureFallbackConfigurationDTO([
                    new FailureFallbackRuleDTO(FailureFallbackDimensionEnum::ACCOUNT, $this->limit, $this->windowSeconds),
                ]);
            }
        };
    }
}
