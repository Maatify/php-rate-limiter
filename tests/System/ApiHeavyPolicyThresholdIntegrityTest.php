<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Tests\System;

use Maatify\RateLimiter\Command\RateLimitCommand;
use Maatify\RateLimiter\Config\ApiHeavyProtectionPolicy;
use Maatify\RateLimiter\Config\BlockPolicyInterface;
use Maatify\RateLimiter\Config\FailureFallbackConfigurationProviderInterface;
use Maatify\RateLimiter\Config\PolicyCapabilityProviderInterface;
use Maatify\RateLimiter\Config\RateLimiterConfig;
use Maatify\RateLimiter\DTO\BudgetConfigDTO;
use Maatify\RateLimiter\DTO\DeviceIdentityDTO;
use Maatify\RateLimiter\DTO\FailureFallbackConfigurationDTO;
use Maatify\RateLimiter\DTO\PolicyThresholdsDTO;
use Maatify\RateLimiter\DTO\RateLimitContextDTO;
use Maatify\RateLimiter\DTO\RateLimitResultDTO;
use Maatify\RateLimiter\DTO\ScoreDeltasDTO;
use Maatify\RateLimiter\DTO\ScoreThresholdsDTO;
use Maatify\RateLimiter\Enum\FailureFallbackProfileEnum;
use Maatify\RateLimiter\Enum\PolicyCapabilityEnum;
use Maatify\RateLimiter\Service\CircuitBreaker;
use Maatify\RateLimiter\Service\DecayCalculator;
use Maatify\RateLimiter\Service\DeviceIdentityResolverInterface;
use Maatify\RateLimiter\Service\E1AccountScopeKeyDeriver;
use Maatify\RateLimiter\Service\EvaluationPipeline;
use Maatify\RateLimiter\Service\FailureModeResolver;
use Maatify\RateLimiter\Service\RateLimiterEngine;
use Maatify\RateLimiter\Tests\Support\CircuitBreaker\InMemoryCircuitBreakerStore;
use Maatify\RateLimiter\Tests\Support\Clock\FixedClock;
use Maatify\RateLimiter\Tests\Support\Correlation\StatefulInMemoryCorrelationStore;
use Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout;
use Maatify\RateLimiter\Tests\Support\FailureSignal\RecordingFailureSignalEmitter;
use Maatify\RateLimiter\Tests\Support\NonAccountKeyOracle;
use Maatify\RateLimiter\Tests\Support\RateLimiter\InMemoryRateLimitStore;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('php32')]
final class ApiHeavyPolicyThresholdIntegrityTest extends TestCase
{
    private const SECRET = 'test_secret';
    private const ENV = 'prod';
    private const IP = '203.0.113.42';
    private const UA = 'Mozilla/5.0 (D43)';
    private const FP = 'd43-device-fingerprint-hash';

    public function testOfficialApiHeavyUpdateAtNativeMaxEnforcesLockedScopeLevels(): void
    {
        $clock = new FixedClock('2025-01-01 12:00:00');
        $store = new InMemoryRateLimitStore($clock);
        $correlation = new StatefulInMemoryCorrelationStore($clock);
        $policy = new ApiHeavyProtectionPolicy();
        $engine = $this->createEngine($store, $correlation, $clock, $policy, $this->fixedDeviceResolver('HIGH'));

        $context = new RateLimitContextDTO(self::IP, self::UA, 'acct_d43');
        $result = $engine->limit($context, RateLimitCommand::recordSuccess($policy->getName(), PHP_INT_MAX));

        // Aggregate K1 L3 is legitimate; verify each persisted scope individually.
        self::assertSame(RateLimitResultDTO::DECISION_HARD_BLOCK, $result->decision);
        self::assertSame(3, $result->blockLevel);

        $keys = $this->apiKeys($policy->getName());
        self::assertSame(3, ExpectedStoreLayout::forKey($store, $keys['k1'])->checkBlock($keys['k1'])?->level);
        self::assertSame(1, ExpectedStoreLayout::forKey($store, $keys['k2'])->checkBlock($keys['k2'])?->level);
        self::assertSame(2, ExpectedStoreLayout::forKey($store, $keys['k3'])->checkBlock($keys['k3'])?->level);

        $k4Key = (new E1AccountScopeKeyDeriver(self::ENV))->derive('k4', $policy->getName(), 'acct_d43', self::SECRET);
        $k5Key = (new E1AccountScopeKeyDeriver(self::ENV))->derive('k5', $policy->getName(), 'acct_d43', self::SECRET, self::FP);
        self::assertNull(ExpectedStoreLayout::forKey($store, $k4Key)->checkBlock($k4Key));
        self::assertNull(ExpectedStoreLayout::forKey($store, $k5Key)->checkBlock($k5Key));
    }

    public function testOfficialApiHeavyUpdateAtNativeMaxPreservesLowConfidenceK3ToK2Remap(): void
    {
        $clock = new FixedClock('2025-01-01 12:00:00');
        $store = new InMemoryRateLimitStore($clock);
        $correlation = new StatefulInMemoryCorrelationStore($clock);
        $policy = new ApiHeavyProtectionPolicy();
        $engine = $this->createEngine($store, $correlation, $clock, $policy, $this->fixedDeviceResolver('LOW'));

        $context = new RateLimitContextDTO(self::IP, self::UA);
        $result = $engine->limit($context, RateLimitCommand::recordSuccess($policy->getName(), PHP_INT_MAX));

        self::assertSame(RateLimitResultDTO::DECISION_HARD_BLOCK, $result->decision);
        self::assertSame(3, $result->blockLevel);

        $keys = $this->apiKeys($policy->getName());
        self::assertSame(3, ExpectedStoreLayout::forKey($store, $keys['k1'])->checkBlock($keys['k1'])?->level);
        // K3 L2 remaps onto K2 L2 (never L3); K3 itself is not persisted.
        self::assertSame(2, ExpectedStoreLayout::forKey($store, $keys['k2'])->checkBlock($keys['k2'])?->level);
        self::assertNull(ExpectedStoreLayout::forKey($store, $keys['k3'])->checkBlock($keys['k3']));
    }

    public function testOfficialApiHeavyPrecheckAtNativeMaxEnforcesLockedScopeLevels(): void
    {
        $policy = new ApiHeavyProtectionPolicy();
        $context = new RateLimitContextDTO(self::IP, self::UA);
        $keys = $this->apiKeys($policy->getName());

        // K2 only at PHP_INT_MAX -> SOFT_BLOCK L1 (not HARD_BLOCK L3).
        $clock = new FixedClock('2025-01-01 12:00:00');
        $store = new InMemoryRateLimitStore($clock);
        ExpectedStoreLayout::forKey($store, $keys['k2'])->set($keys['k2'], PHP_INT_MAX, 3600);
        $engine = $this->createEngine($store, new StatefulInMemoryCorrelationStore($clock), $clock, $policy, $this->fixedDeviceResolver('HIGH'));
        $k2Result = $engine->limit($context, RateLimitCommand::checkOnly($policy->getName()));

        self::assertSame(RateLimitResultDTO::DECISION_SOFT_BLOCK, $k2Result->decision);
        self::assertSame(1, $k2Result->blockLevel);
        self::assertSame(1, ExpectedStoreLayout::forKey($store, $keys['k2'])->checkBlock($keys['k2'])?->level);

        // K3 only at PHP_INT_MAX (HIGH confidence) -> HARD_BLOCK L2 (not L3).
        $store = new InMemoryRateLimitStore($clock);
        ExpectedStoreLayout::forKey($store, $keys['k3'])->set($keys['k3'], PHP_INT_MAX, 3600);
        $engine = $this->createEngine($store, new StatefulInMemoryCorrelationStore($clock), $clock, $policy, $this->fixedDeviceResolver('HIGH'));
        $k3HighResult = $engine->limit($context, RateLimitCommand::checkOnly($policy->getName()));

        self::assertSame(RateLimitResultDTO::DECISION_HARD_BLOCK, $k3HighResult->decision);
        self::assertSame(2, $k3HighResult->blockLevel);
        self::assertSame(2, ExpectedStoreLayout::forKey($store, $keys['k3'])->checkBlock($keys['k3'])?->level);

        // K3 only at PHP_INT_MAX (LOW confidence) -> HARD_BLOCK L2 persisted on K2, not K3.
        $store = new InMemoryRateLimitStore($clock);
        ExpectedStoreLayout::forKey($store, $keys['k3'])->set($keys['k3'], PHP_INT_MAX, 3600);
        $engine = $this->createEngine($store, new StatefulInMemoryCorrelationStore($clock), $clock, $policy, $this->fixedDeviceResolver('LOW'));
        $k3LowResult = $engine->limit($context, RateLimitCommand::checkOnly($policy->getName()));

        self::assertSame(RateLimitResultDTO::DECISION_HARD_BLOCK, $k3LowResult->decision);
        self::assertSame(2, $k3LowResult->blockLevel);
        self::assertSame(2, ExpectedStoreLayout::forKey($store, $keys['k2'])->checkBlock($keys['k2'])?->level);
        self::assertNull(ExpectedStoreLayout::forKey($store, $keys['k3'])->checkBlock($keys['k3']));

        // K1 only at PHP_INT_MAX -> HARD_BLOCK L3.
        $store = new InMemoryRateLimitStore($clock);
        ExpectedStoreLayout::forKey($store, $keys['k1'])->set($keys['k1'], PHP_INT_MAX, 3600);
        $engine = $this->createEngine($store, new StatefulInMemoryCorrelationStore($clock), $clock, $policy, $this->fixedDeviceResolver('HIGH'));
        $k1Result = $engine->limit($context, RateLimitCommand::checkOnly($policy->getName()));

        self::assertSame(RateLimitResultDTO::DECISION_HARD_BLOCK, $k1Result->decision);
        self::assertSame(3, $k1Result->blockLevel);
        self::assertSame(3, ExpectedStoreLayout::forKey($store, $keys['k1'])->checkBlock($keys['k1'])?->level);
    }

    public function testOfficialApiHeavyConfiguredAtNativeMaxHonorsEnabledThresholdsAndWatch(): void
    {
        $policy = new ApiHeavyProtectionPolicy([
            'k1' => PHP_INT_MAX,
            'k2' => PHP_INT_MAX,
            'k3' => PHP_INT_MAX,
        ]);
        $context = new RateLimitContextDTO(self::IP, self::UA);
        $keys = $this->apiKeys($policy->getName());

        // 1) IP-scoped K1 and K2 (RATE_IP = 180s): first hit lands at PHP_INT_MAX - 1 (ALLOW, watch=1).
        $clock = new FixedClock('2025-01-01 12:00:00');
        $store = new InMemoryRateLimitStore($clock);
        $correlation = new StatefulInMemoryCorrelationStore($clock);
        $engine = $this->createEngine($store, $correlation, $clock, $policy, $this->fixedDeviceResolver('HIGH'));

        $first = $engine->limit($context, RateLimitCommand::recordSuccess($policy->getName(), PHP_INT_MAX - 1));
        self::assertSame(RateLimitResultDTO::DECISION_ALLOW, $first->decision);
        self::assertSame(0, $first->blockLevel);
        self::assertSame(PHP_INT_MAX - 1, $this->scoreValue($store, $keys['k1']));
        self::assertSame(PHP_INT_MAX - 1, $this->scoreValue($store, $keys['k2']));

        // Advance 180s (1 IP decay step): K1 and K2 decay to PHP_INT_MAX - 2, then +1 lands on PHP_INT_MAX - 1 again.
        // Neither K1 nor K2 reaches PHP_INT_MAX, so escalation proves WATCH (not ordinary threshold crossing).
        $clock->setNow($clock->now()->modify('+180 seconds'));
        $second = $engine->limit($context, RateLimitCommand::recordSuccess($policy->getName(), 1));

        self::assertSame(RateLimitResultDTO::DECISION_HARD_BLOCK, $second->decision);
        self::assertSame(3, $second->blockLevel);
        self::assertSame(PHP_INT_MAX - 1, $this->scoreValue($store, $keys['k1']));
        self::assertSame(PHP_INT_MAX - 1, $this->scoreValue($store, $keys['k2']));
        self::assertSame(3, $this->blockLevel($store, $keys['k1']));
        self::assertSame(1, $this->blockLevel($store, $keys['k2']));

        // 2) Device-scoped K3 (RATE_DEVICE = 300s): isolated store proving K3 WATCH escalates to L2 (not L3)
        // while K3 score remains strictly below PHP_INT_MAX.
        $k3Clock = new FixedClock('2025-01-01 12:00:00');
        $k3Store = new InMemoryRateLimitStore($k3Clock);
        $k3Correlation = new StatefulInMemoryCorrelationStore($k3Clock);
        $k3Engine = $this->createEngine($k3Store, $k3Correlation, $k3Clock, $policy, $this->fixedDeviceResolver('HIGH'));

        $k3First = $k3Engine->limit($context, RateLimitCommand::recordSuccess($policy->getName(), PHP_INT_MAX - 1));
        self::assertSame(RateLimitResultDTO::DECISION_ALLOW, $k3First->decision);
        self::assertSame(PHP_INT_MAX - 1, $this->scoreValue($k3Store, $keys['k3']));

        // Advance 300s (1 device decay step): K3 decays from PHP_INT_MAX - 1 to PHP_INT_MAX - 2, then +1 lands on PHP_INT_MAX - 1.
        $k3Clock->setNow($k3Clock->now()->modify('+300 seconds'));
        $k3Second = $k3Engine->limit($context, RateLimitCommand::recordSuccess($policy->getName(), 1));

        self::assertSame(RateLimitResultDTO::DECISION_HARD_BLOCK, $k3Second->decision);
        self::assertSame(3, $k3Second->blockLevel);
        self::assertSame(PHP_INT_MAX - 1, $this->scoreValue($k3Store, $keys['k3']));
        self::assertSame(2, $this->blockLevel($k3Store, $keys['k3']));

        // 3) Direct enabled exact-boundary crossing at score === PHP_INT_MAX (independent of WATCH):
        // Single update with cost = PHP_INT_MAX on a clean store persists K1=L3, K2=L1, K3=L2.
        $directClock = new FixedClock('2025-01-01 12:00:00');
        $directStore = new InMemoryRateLimitStore($directClock);
        $directEngine = $this->createEngine($directStore, new StatefulInMemoryCorrelationStore($directClock), $directClock, $policy, $this->fixedDeviceResolver('HIGH'));
        $directUpdate = $directEngine->limit($context, RateLimitCommand::recordSuccess($policy->getName(), PHP_INT_MAX));

        self::assertSame(RateLimitResultDTO::DECISION_HARD_BLOCK, $directUpdate->decision);
        self::assertSame(3, $directUpdate->blockLevel);
        self::assertSame(3, $this->blockLevel($directStore, $keys['k1']));
        self::assertSame(1, $this->blockLevel($directStore, $keys['k2']));
        self::assertSame(2, $this->blockLevel($directStore, $keys['k3']));

        // Isolated per-scope checkOnly precheck at score === PHP_INT_MAX (no WATCH path):
        // K2 -> SOFT_BLOCK L1, K3 -> HARD_BLOCK L2, K1 -> HARD_BLOCK L3.
        foreach ([
            ['key' => $keys['k2'], 'decision' => RateLimitResultDTO::DECISION_SOFT_BLOCK, 'level' => 1],
            ['key' => $keys['k3'], 'decision' => RateLimitResultDTO::DECISION_HARD_BLOCK, 'level' => 2],
            ['key' => $keys['k1'], 'decision' => RateLimitResultDTO::DECISION_HARD_BLOCK, 'level' => 3],
        ] as $case) {
            $scopeStore = new InMemoryRateLimitStore($directClock);
            ExpectedStoreLayout::forKey($scopeStore, $case['key'])->set($case['key'], PHP_INT_MAX, 3600);
            $scopeEngine = $this->createEngine($scopeStore, new StatefulInMemoryCorrelationStore($directClock), $directClock, $policy, $this->fixedDeviceResolver('HIGH'));
            $scopeResult = $scopeEngine->limit($context, RateLimitCommand::checkOnly($policy->getName()));

            self::assertSame($case['decision'], $scopeResult->decision);
            self::assertSame($case['level'], $scopeResult->blockLevel);
            self::assertSame($case['level'], $this->blockLevel($scopeStore, $case['key']));
        }
    }

    public function testOfficialApiHeavyDefaultLimitsDoNotWatchEscalateDisabledLevelsAtNativeMaxMinusOne(): void
    {
        $policy = new ApiHeavyProtectionPolicy();
        $context = new RateLimitContextDTO(self::IP, self::UA);
        $keys = $this->apiKeys($policy->getName());

        // K2 (RATE_IP = 180s): seed at PHP_INT_MAX - 2, hit PHP_INT_MAX - 1 twice (L1 PenaltyLadder duration is 15s,
        // already expired at +180s so active block level is 0 and 1 IP decay step occurs).
        $clock = new FixedClock('2025-01-01 12:00:00');
        $store = new InMemoryRateLimitStore($clock);
        $correlation = new StatefulInMemoryCorrelationStore($clock);
        $engine = $this->createEngine($store, $correlation, $clock, $policy, $this->fixedDeviceResolver('HIGH'));

        ExpectedStoreLayout::forKey($store, $keys['k2'])->set($keys['k2'], PHP_INT_MAX - 2, 3600);
        $engine->limit($context, RateLimitCommand::recordSuccess($policy->getName(), 1));
        self::assertSame(PHP_INT_MAX - 1, $this->scoreValue($store, $keys['k2']));
        self::assertSame(1, $this->blockLevel($store, $keys['k2']));

        $clock->setNow($clock->now()->modify('+180 seconds'));
        $second = $engine->limit($context, RateLimitCommand::recordSuccess($policy->getName(), 1));

        self::assertSame(RateLimitResultDTO::DECISION_SOFT_BLOCK, $second->decision);
        self::assertSame(1, $second->blockLevel);
        self::assertSame(PHP_INT_MAX - 1, $this->scoreValue($store, $keys['k2']));
        self::assertSame(1, $this->blockLevel($store, $keys['k2']));

        // K3 (RATE_DEVICE = 300s): seed at PHP_INT_MAX - 2, hit PHP_INT_MAX - 1 twice (L2 PenaltyLadder duration is 60s,
        // already expired at +300s so active block level is 0 and 1 device decay step occurs).
        $k3Clock = new FixedClock('2025-01-01 12:00:00');
        $k3Store = new InMemoryRateLimitStore($k3Clock);
        $k3Correlation = new StatefulInMemoryCorrelationStore($k3Clock);
        $k3Engine = $this->createEngine($k3Store, $k3Correlation, $k3Clock, $policy, $this->fixedDeviceResolver('HIGH'));

        ExpectedStoreLayout::forKey($k3Store, $keys['k3'])->set($keys['k3'], PHP_INT_MAX - 2, 3600);
        $k3Engine->limit($context, RateLimitCommand::recordSuccess($policy->getName(), 1));
        self::assertSame(PHP_INT_MAX - 1, $this->scoreValue($k3Store, $keys['k3']));
        self::assertSame(2, $this->blockLevel($k3Store, $keys['k3']));

        $k3Clock->setNow($k3Clock->now()->modify('+300 seconds'));
        $k3Second = $k3Engine->limit($context, RateLimitCommand::recordSuccess($policy->getName(), 1));

        self::assertSame(RateLimitResultDTO::DECISION_HARD_BLOCK, $k3Second->decision);
        self::assertSame(2, $k3Second->blockLevel);
        self::assertSame(PHP_INT_MAX - 1, $this->scoreValue($k3Store, $keys['k3']));
        self::assertSame(2, $this->blockLevel($k3Store, $keys['k3']));
    }

    public function testApiHeavySubclassOverridingThresholdsPreservesCustomLevels(): void
    {
        $clock = new FixedClock('2025-01-01 12:00:00');
        $store = new InMemoryRateLimitStore($clock);
        $correlation = new StatefulInMemoryCorrelationStore($clock);
        $policy = new class extends ApiHeavyProtectionPolicy {
            public function getName(): string
            {
                return 'custom_api_heavy_subclass';
            }

            public function getScoreThresholds(): PolicyThresholdsDTO
            {
                return new PolicyThresholdsDTO(
                    k1: new ScoreThresholdsDTO(100, 100, 100),
                    k2: new ScoreThresholdsDTO(1, 2, 3),
                    k3: new ScoreThresholdsDTO(5, 6, 7),
                );
            }
        };
        $engine = $this->createEngine($store, $correlation, $clock, $policy, $this->fixedDeviceResolver('HIGH'));
        $context = new RateLimitContextDTO(self::IP, self::UA);
        $keys = $this->apiKeys($policy->getName());

        // Update path: score=3 reaches K2 L3 (must NOT be dropped to L1 by class identity).
        $updateResult = $engine->limit($context, RateLimitCommand::recordSuccess($policy->getName(), 3));
        self::assertSame(RateLimitResultDTO::DECISION_HARD_BLOCK, $updateResult->decision);
        self::assertSame(3, $updateResult->blockLevel);
        self::assertSame(3, ExpectedStoreLayout::forKey($store, $keys['k2'])->checkBlock($keys['k2'])?->level);

        // Precheck path: stored K3 score=7 reaches K3 L3 (must NOT be dropped to L2).
        $store2 = new InMemoryRateLimitStore($clock);
        ExpectedStoreLayout::forKey($store2, $keys['k3'])->set($keys['k3'], 7, 3600);
        $engine2 = $this->createEngine($store2, new StatefulInMemoryCorrelationStore($clock), $clock, $policy, $this->fixedDeviceResolver('HIGH'));
        $precheckResult = $engine2->limit($context, RateLimitCommand::checkOnly($policy->getName()));

        self::assertSame(RateLimitResultDTO::DECISION_HARD_BLOCK, $precheckResult->decision);
        self::assertSame(3, $precheckResult->blockLevel);
        self::assertSame(3, ExpectedStoreLayout::forKey($store2, $keys['k3'])->checkBlock($keys['k3'])?->level);
    }

    public function testApiHeavySubclassInheritingThresholdsRetainsOfficialDisabledLevels(): void
    {
        $clock = new FixedClock('2025-01-01 12:00:00');
        $store = new InMemoryRateLimitStore($clock);
        $correlation = new StatefulInMemoryCorrelationStore($clock);
        $policy = new class extends ApiHeavyProtectionPolicy {
            public function getName(): string
            {
                return 'partner_api_heavy';
            }
        };
        $engine = $this->createEngine($store, $correlation, $clock, $policy, $this->fixedDeviceResolver('HIGH'));
        $context = new RateLimitContextDTO(self::IP, self::UA);
        $keys = $this->apiKeys($policy->getName());

        $engine->limit($context, RateLimitCommand::recordSuccess($policy->getName(), PHP_INT_MAX));

        self::assertSame(3, ExpectedStoreLayout::forKey($store, $keys['k1'])->checkBlock($keys['k1'])?->level);
        self::assertSame(1, ExpectedStoreLayout::forKey($store, $keys['k2'])->checkBlock($keys['k2'])?->level);
        self::assertSame(2, ExpectedStoreLayout::forKey($store, $keys['k3'])->checkBlock($keys['k3'])?->level);
    }

    public function testCustomApiOverusePolicyExplicitNativeMaxThresholdRemainsReachable(): void
    {
        $clock = new FixedClock('2025-01-01 12:00:00');
        $store = new InMemoryRateLimitStore($clock);
        $correlation = new StatefulInMemoryCorrelationStore($clock);
        $policy = new class implements BlockPolicyInterface, PolicyCapabilityProviderInterface, FailureFallbackConfigurationProviderInterface {
            public function getName(): string
            {
                return 'custom_native_max_api';
            }

            public function getCapabilities(): array
            {
                return [PolicyCapabilityEnum::API_OVERUSE];
            }

            public function getFailureFallbackConfiguration(): FailureFallbackConfigurationDTO
            {
                return FailureFallbackProfileEnum::API_OVERUSE->configuration();
            }

            public function getScoreThresholds(): PolicyThresholdsDTO
            {
                return new PolicyThresholdsDTO(
                    k1: new ScoreThresholdsDTO(PHP_INT_MAX, PHP_INT_MAX, PHP_INT_MAX),
                    k2: new ScoreThresholdsDTO(10, 20, PHP_INT_MAX),
                    k3: new ScoreThresholdsDTO(10, 20, PHP_INT_MAX),
                );
            }

            public function getScoreDeltas(): ScoreDeltasDTO
            {
                return new ScoreDeltasDTO(access: 1);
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
        $engine = $this->createEngine($store, $correlation, $clock, $policy, $this->fixedDeviceResolver('HIGH'));
        $context = new RateLimitContextDTO(self::IP, self::UA);
        $keys = $this->apiKeys($policy->getName());

        // Precheck path: K2 score=PHP_INT_MAX reaches custom L3=PHP_INT_MAX (not treated as disabled).
        ExpectedStoreLayout::forKey($store, $keys['k2'])->set($keys['k2'], PHP_INT_MAX, 3600);
        $result = $engine->limit($context, RateLimitCommand::checkOnly($policy->getName()));

        self::assertSame(RateLimitResultDTO::DECISION_HARD_BLOCK, $result->decision);
        self::assertSame(3, $result->blockLevel);
        self::assertSame(3, ExpectedStoreLayout::forKey($store, $keys['k2'])->checkBlock($keys['k2'])?->level);

        // Update path: K2 score=PHP_INT_MAX - 1 twice does not WATCH-escalate custom PHP_INT_MAX threshold (unchanged baseline).
        // L2 PenaltyLadder duration is 60s, so at +180s the L2 block is expired (active block level = 0, no first-cycle pause)
        // and IP decay uses base RATE_IP = 180s (decaying by 1 to PHP_INT_MAX - 2 before +1 lands back at PHP_INT_MAX - 1).
        $clock2 = new FixedClock('2025-01-01 12:00:00');
        $store2 = new InMemoryRateLimitStore($clock2);
        $engine2 = $this->createEngine($store2, new StatefulInMemoryCorrelationStore($clock2), $clock2, $policy, $this->fixedDeviceResolver('HIGH'));
        ExpectedStoreLayout::forKey($store2, $keys['k2'])->set($keys['k2'], PHP_INT_MAX - 2, 3600);
        $engine2->limit($context, RateLimitCommand::recordSuccess($policy->getName(), 1));
        self::assertSame(PHP_INT_MAX - 1, $this->scoreValue($store2, $keys['k2']));
        self::assertSame(2, $this->blockLevel($store2, $keys['k2']));

        $clock2->setNow($clock2->now()->modify('+180 seconds'));
        $second = $engine2->limit($context, RateLimitCommand::recordSuccess($policy->getName(), 1));
        self::assertSame(RateLimitResultDTO::DECISION_HARD_BLOCK, $second->decision);
        self::assertSame(2, $second->blockLevel);
        self::assertSame(PHP_INT_MAX - 1, $this->scoreValue($store2, $keys['k2']));
        self::assertSame(2, $this->blockLevel($store2, $keys['k2']));
    }

    /** @phpstan-impure */
    private function blockLevel(InMemoryRateLimitStore $store, string $key): ?int
    {
        return ExpectedStoreLayout::forKey($store, $key)->checkBlock($key)?->level;
    }

    /** @phpstan-impure */
    private function scoreValue(InMemoryRateLimitStore $store, string $key): ?int
    {
        return ExpectedStoreLayout::forKey($store, $key)->get($key)?->value;
    }

    /**
     * @return array{k1: string, k2: string, k3: string}
     */
    private function apiKeys(string $policyName): array
    {
        return [
            'k1' => NonAccountKeyOracle::k1($policyName, self::ENV, self::IP, self::SECRET),
            'k2' => NonAccountKeyOracle::k2($policyName, self::ENV, self::IP, self::UA, self::SECRET),
            'k3' => NonAccountKeyOracle::k3($policyName, self::ENV, self::IP, self::FP, self::SECRET),
        ];
    }

    private function createEngine(
        InMemoryRateLimitStore $store,
        StatefulInMemoryCorrelationStore $correlation,
        FixedClock $clock,
        BlockPolicyInterface $policy,
        DeviceIdentityResolverInterface $resolver,
    ): RateLimiterEngine {
        $emitter = new RecordingFailureSignalEmitter();
        $cb = new CircuitBreaker(new InMemoryCircuitBreakerStore(), $emitter, $clock);
        $pipeline = new EvaluationPipeline(
            $store,
            $correlation,
            new DecayCalculator($clock),
            self::SECRET,
            self::ENV,
            $clock,
            $clock,
            $clock,
            $clock,
        );

        return new RateLimiterEngine(
            $resolver,
            $pipeline,
            $cb,
            new FailureModeResolver(),
            $emitter,
            $clock,
            [$policy],
        );
    }

    private function fixedDeviceResolver(string $confidence): DeviceIdentityResolverInterface
    {
        return new class ($confidence, self::FP) implements DeviceIdentityResolverInterface {
            public function __construct(
                private string $confidence,
                private string $fingerprint,
            ) {}

            public function resolve(RateLimitContextDTO $context): DeviceIdentityDTO
            {
                return new DeviceIdentityDTO(
                    fingerprintHash: $this->fingerprint,
                    confidence: $this->confidence,
                    isTrustedSession: false,
                    normalizedUa: $context->ua,
                );
            }
        };
    }
}
