<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Tests\System;

use Maatify\RateLimiter\Builder\RateLimiterBuilder;
use Maatify\RateLimiter\Command\RateLimitCommand;
use Maatify\RateLimiter\Config\RateLimiterConfig;
use Maatify\RateLimiter\DTO\CircuitBreakerStateDTO;
use Maatify\RateLimiter\DTO\FailureSignalDTO;
use Maatify\RateLimiter\DTO\FailureStateDTO;
use Maatify\RateLimiter\DTO\RateLimitContextDTO;
use Maatify\RateLimiter\DTO\RateLimitResultDTO;
use Maatify\RateLimiter\Service\DeviceIdentityResolver;
use Maatify\RateLimiter\Service\FingerprintHasher;
use Maatify\RateLimiter\Service\RateLimiterInterface;
use Maatify\RateLimiter\Tests\Support\CircuitBreaker\InMemoryCircuitBreakerStore;
use Maatify\RateLimiter\Tests\Support\Clock\FixedClock;
use Maatify\RateLimiter\Tests\Support\Correlation\StatefulInMemoryCorrelationStore;
use Maatify\RateLimiter\Tests\Support\FailureSignal\RecordingFailureSignalEmitter;
use Maatify\RateLimiter\Tests\Support\FullCapability\FullCapabilityInMemoryStore;
use Maatify\RateLimiter\Tests\Support\RateLimiter\InMemoryRateLimitStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RateLimiterFullCapabilityBuilderWorkflowTest extends TestCase
{
    public function testOneFullCapabilityStoreRunsAllDefaultPoliciesThroughPublicApi(): void
    {
        $clock = new FixedClock('2025-01-01 12:00:00');
        $store = new FullCapabilityInMemoryStore($clock);
        $limiter = $this->fullLimiter($clock, $store, new RateLimiterConfig(
            'key-secret',
            'fingerprint-secret',
            'prod',
        ));

        self::assertInstanceOf(RateLimiterInterface::class, $limiter);

        $loginContext = $this->context('aggregate-login', ['device' => 'login']);
        $login = $limiter->limit(
            $loginContext,
            RateLimitCommand::recordFailure('login_protection'),
        );
        self::assertSame(RateLimitResultDTO::DECISION_ALLOW, $login->decision);
        self::assertSame(3, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $this->scopeKey(
            'login_protection',
            'k4',
            $loginContext,
            'key-secret',
            'fingerprint-secret',
        ))->get($this->scopeKey(
            'login_protection',
            'k4',
            $loginContext,
            'key-secret',
            'fingerprint-secret',
        ))?->value);

        $otpContext = $this->context('aggregate-otp', ['device' => 'otp']);
        $otp = $limiter->limit(
            $otpContext,
            RateLimitCommand::recordFailure('otp_protection'),
        );
        self::assertSame(RateLimitResultDTO::DECISION_SOFT_BLOCK, $otp->decision);
        self::assertSame(1, $otp->blockLevel);

        $apiContext = $this->context('aggregate-api', ['device' => 'api']);
        $api = $limiter->limit(
            $apiContext,
            new RateLimitCommand('api_heavy_protection'),
        );
        self::assertSame(RateLimitResultDTO::DECISION_ALLOW, $api->decision);
        self::assertSame(1, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $this->scopeKey(
            'api_heavy_protection',
            'k1',
            $apiContext,
            'key-secret',
            'fingerprint-secret',
        ))->get($this->scopeKey(
            'api_heavy_protection',
            'k1',
            $apiContext,
            'key-secret',
            'fingerprint-secret',
        ))?->value);
    }

    public function testPublicWorkflowUsesBoundedSnapshotRotationAndPreviousReadOnlyState(): void
    {
        $clock = new FixedClock('2025-01-01 12:00:00');
        $store = new FullCapabilityInMemoryStore($clock);
        $oldLimiter = $this->fullLimiter($clock, $store, new RateLimiterConfig(
            'old-key',
            'fingerprint-secret',
            'prod',
        ));
        $account = 'aggregate-rotation';

        for ($index = 1; $index <= 3; $index++) {
            $result = $oldLimiter->limit(
                $this->deviceContext($account, $index),
                RateLimitCommand::checkOnly('login_protection'),
            );
            self::assertSame(RateLimitResultDTO::DECISION_ALLOW, $result->decision);
        }

        $previousScope = $this->distributedDeviceScope('login_protection', $account, 'old-key');
        $previousItems = $store->correlationStore()->distinctItems($previousScope);
        $previousExpiry = $store->correlationStore()->distinctExpiresAt($previousScope);
        self::assertCount(3, $previousItems);
        self::assertNotNull($previousExpiry);

        $currentLimiter = $this->fullLimiter($clock, $store, new RateLimiterConfig(
            'new-key',
            'fingerprint-secret',
            'prod',
            'old-key',
        ));
        $result = $currentLimiter->limit(
            $this->deviceContext($account, 4),
            RateLimitCommand::checkOnly('login_protection'),
        );

        self::assertSame(RateLimitResultDTO::DECISION_HARD_BLOCK, $result->decision);
        self::assertSame(2, $result->blockLevel);
        self::assertSame($previousItems, $store->correlationStore()->distinctItems($previousScope));
        self::assertSame($previousExpiry, $store->correlationStore()->distinctExpiresAt($previousScope));
        self::assertGreaterThan(
            0,
            $store->correlationStore()->distinctCount(
                $this->distributedDeviceScope('login_protection', $account, 'new-key'),
            ),
        );
    }

    /**
     * @param string|null $previousOuter
     * @param string|null $previousFingerprint
     */
    #[DataProvider('rotationShapes')]
    public function testFullCapabilityPathCoversEveryRotationShapeThroughPublicApi(
        string $currentOuter,
        string $currentFingerprint,
        ?string $previousOuter,
        ?string $previousFingerprint,
        string $stateOuter,
        string $stateFingerprint,
    ): void {
        $clock = new FixedClock('2025-01-01 12:00:00');
        $store = new FullCapabilityInMemoryStore($clock);
        $account = 'aggregate-rotation-' . $currentOuter . '-' . $currentFingerprint;
        $oldLimiter = $this->fullLimiter($clock, $store, new RateLimiterConfig(
            $stateOuter,
            $stateFingerprint,
            'prod',
        ));

        for ($index = 1; $index <= 3; $index++) {
            $result = $oldLimiter->limit(
                $this->deviceContext($account, $index),
                RateLimitCommand::checkOnly('login_protection'),
            );
            self::assertSame(RateLimitResultDTO::DECISION_ALLOW, $result->decision);
        }

        $stateScope = $this->distributedDeviceScope('login_protection', $account, $stateOuter);
        $stateItems = $store->correlationStore()->distinctItems($stateScope);
        $stateExpiry = $store->correlationStore()->distinctExpiresAt($stateScope);
        self::assertCount(3, $stateItems);
        self::assertNotNull($stateExpiry);

        $currentLimiter = $this->fullLimiter($clock, $store, new RateLimiterConfig(
            $currentOuter,
            $currentFingerprint,
            'prod',
            $previousOuter,
            $previousFingerprint,
        ));
        $result = $currentLimiter->limit(
            $this->deviceContext($account, 4),
            RateLimitCommand::checkOnly('login_protection'),
        );

        self::assertSame(RateLimitResultDTO::DECISION_HARD_BLOCK, $result->decision);
        self::assertSame(2, $result->blockLevel);

        $currentScope = $this->distributedDeviceScope('login_protection', $account, $currentOuter);
        $currentItems = $store->correlationStore()->distinctItems($currentScope);
        self::assertSame($stateExpiry, $store->correlationStore()->distinctExpiresAt($stateScope));
        if ($previousOuter === null && $previousFingerprint === null) {
            // No rotation: one generation, the fourth device joins the set.
            self::assertCount(4, $currentItems);
            foreach ($stateItems as $stateItem) {
                self::assertContains($stateItem, $currentItems);
            }

            return;
        }
        // #185 F-185-23 (LT-185-23 (b)): with a stable outer key (fingerprint-only) Current is the previous set itself and
        // stays read-only; the fourth device is carried by the bridge. With a new outer key Current holds it.
        self::assertCount($currentOuter === $stateOuter ? 3 : 1, $currentItems);
        self::assertSame($stateItems, $store->correlationStore()->distinctItems($stateScope));
    }

    /**
     * @param string|null $previousOuter
     * @param string|null $previousFingerprint
     */
    #[DataProvider('rotationShapes')]
    public function testFullCapabilityPathWritesCurrentAndLeavesPreviousK5ReadOnly(
        string $currentOuter,
        string $currentFingerprint,
        ?string $previousOuter,
        ?string $previousFingerprint,
        string $stateOuter,
        string $stateFingerprint,
    ): void {
        $clock = new FixedClock('2025-01-01 12:00:00');
        $store = new FullCapabilityInMemoryStore($clock);
        $context = $this->knownDeviceContext('aggregate-k5-' . $currentOuter . '-' . $currentFingerprint);
        $previousKey = $this->scopeKey(
            'login_protection',
            'k5',
            $context,
            $stateOuter,
            $stateFingerprint,
        );
        $currentKey = $this->scopeKey(
            'login_protection',
            'k5',
            $context,
            $currentOuter,
            $currentFingerprint,
        );
        \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $previousKey)->set($previousKey, 2, 86400);

        $limiter = $this->fullLimiter($clock, $store, new RateLimiterConfig(
            $currentOuter,
            $currentFingerprint,
            'prod',
            $previousOuter,
            $previousFingerprint,
        ));
        $result = $limiter->limit(
            $context,
            RateLimitCommand::recordFailure('login_protection'),
        );

        self::assertSame(RateLimitResultDTO::DECISION_ALLOW, $result->decision);
        self::assertSame(4, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $currentKey)->get($currentKey)?->value);
        if ($currentKey !== $previousKey) {
            self::assertSame(2, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $previousKey)->get($previousKey)?->value);
        }

        if ($currentOuter !== $stateOuter && $currentFingerprint !== $stateFingerprint) {
            self::assertNull(\Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $this->scopeKey(
                'login_protection',
                'k5',
                $context,
                $currentOuter,
                $stateFingerprint,
            ))->get($this->scopeKey(
                'login_protection',
                'k5',
                $context,
                $currentOuter,
                $stateFingerprint,
            )));
            self::assertNull(\Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $this->scopeKey(
                'login_protection',
                'k5',
                $context,
                $stateOuter,
                $currentFingerprint,
            ))->get($this->scopeKey(
                'login_protection',
                'k5',
                $context,
                $stateOuter,
                $currentFingerprint,
            )));
        }
    }

    public function testPublicWorkflowMigratesBudgetSeedIntoCurrentGeneration(): void
    {
        $clock = new FixedClock('2025-01-01 12:00:00');
        $store = new FullCapabilityInMemoryStore($clock);
        $context = $this->knownDeviceContext('aggregate-budget');
        $oldLimiter = $this->fullLimiter($clock, $store, new RateLimiterConfig(
            'old-key',
            'fingerprint-secret',
            'prod',
        ));
        $oldLimiter->limit($context, RateLimitCommand::recordFailure('login_protection'));

        $oldBudgetKey = $this->microCapKey($context, 'old-key', 'fingerprint-secret');
        $oldBudget = \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $oldBudgetKey)->getBudget($oldBudgetKey);
        self::assertNotNull($oldBudget);
        self::assertSame(1, $oldBudget->count);

        $currentLimiter = $this->fullLimiter($clock, $store, new RateLimiterConfig(
            'new-key',
            'fingerprint-secret',
            'prod',
            'old-key',
        ));
        $result = $currentLimiter->limit($context, RateLimitCommand::recordFailure('login_protection'));

        self::assertSame(RateLimitResultDTO::DECISION_ALLOW, $result->decision);
        $unchangedOldBudget = \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $oldBudgetKey)->getBudget($oldBudgetKey);
        self::assertNotNull($unchangedOldBudget);
        self::assertSame(1, $unchangedOldBudget->count);
        $currentBudget = \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $this->microCapKey($context, 'new-key', 'fingerprint-secret'))->getBudget($this->microCapKey($context, 'new-key', 'fingerprint-secret'));
        self::assertNotNull($currentBudget);
        self::assertSame(2, $currentBudget->count);
    }

    /**
     * Regression proof for the write/read namespace split: EvaluationPipeline
     * (via the built engine) writes the K5 known-device micro-cap state, and
     * RateLimitOperationalReader (via the same Builder's operational reader)
     * must resolve the identical environment-scoped namespace to observe it.
     * If either side's key derivation omits or diverges on {env} again, this
     * assertion fails because the reader will not find what the pipeline
     * wrote.
     */
    public function testOperationalReaderSurfacesTheSameKnownDeviceMicroCapStateThePipelineWrote(): void
    {
        $clock = new FixedClock('2025-01-01 12:00:00');
        $store = new FullCapabilityInMemoryStore($clock);
        $context = $this->knownDeviceContext('microcap-reader-agreement');
        $builder = RateLimiterBuilder::fromFullCapabilityStore(
            new RateLimiterConfig('key-secret', 'fingerprint-secret', 'prod'),
            $store,
            new RecordingFailureSignalEmitter(),
        )->withClock($clock);
        $limiter = $builder->build();
        $reader = $builder->buildOperationalReader();

        $limiter->limit($context, RateLimitCommand::recordFailure('login_protection'));

        $snapshot = $reader->readScorePolicy($context, 'login_protection');

        self::assertNotNull($snapshot->budget);
        self::assertNotNull($snapshot->budget->knownDeviceMicroCap);
        self::assertSame(1, $snapshot->budget->knownDeviceMicroCap->count);
        self::assertFalse($snapshot->budget->knownDeviceMicroCapFromPreviousGeneration);
    }

    public function testPublicWorkflowPersistsHardBlockCycleState(): void
    {
        $clock = new FixedClock('2025-01-01 12:00:00');
        $store = new FullCapabilityInMemoryStore($clock);
        $limiter = $this->fullLimiter($clock, $store, new RateLimiterConfig(
            'key-secret',
            'fingerprint-secret',
            'prod',
        ));
        $context = $this->context('aggregate-cycle', ['device' => 'cycle']);
        $result = null;

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $result = $limiter->limit(
                $context,
                RateLimitCommand::recordFailure('login_protection'),
            );
        }

        self::assertSame(RateLimitResultDTO::DECISION_HARD_BLOCK, $result->decision);
        $k4 = $this->scopeKey(
            'login_protection',
            'k4',
            $context,
            'key-secret',
            'fingerprint-secret',
        );
        self::assertSame(2, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $k4)->checkBlock($k4)?->level);
        self::assertSame(
            0,
            \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $k4)->readDecayPauseState($k4, null, $clock->now()->getTimestamp() - 86400, $clock->now()->getTimestamp())
                ->elapsedPausedSeconds,
        );
    }

    public function testPublicWorkflowUsesCircuitBreakerProbeLeaseCapability(): void
    {
        $clock = new FixedClock('2025-01-01 12:00:00');
        $store = new FullCapabilityInMemoryStore($clock);
        $limiter = $this->fullLimiter($clock, $store, new RateLimiterConfig(
            'key-secret',
            'fingerprint-secret',
            'prod',
        ));
        $openedAt = $clock->now()->getTimestamp();
        $store->save('api_heavy_protection', new CircuitBreakerStateDTO(
            FailureStateDTO::STATE_OPEN,
            [$openedAt, $openedAt, $openedAt],
            $openedAt,
            $openedAt,
            0,
            [$openedAt],
        ));
        $clock->setNow(new \DateTimeImmutable('@' . ($openedAt + 300)));

        $result = $limiter->limit(
            $this->context('aggregate-probe', ['device' => 'probe']),
            new RateLimitCommand('api_heavy_protection'),
        );

        self::assertSame(RateLimitResultDTO::DECISION_ALLOW, $result->decision);
        self::assertSame('DEGRADED_MODE', $result->failureMode);
        self::assertSame(1, $store->circuitBreakerStore()->probeAcquisitionCount());
        self::assertSame(
            FailureStateDTO::STATE_HALF_OPEN,
            $store->load('api_heavy_protection')?->status,
        );
    }

    #[DataProvider('fullOutagePolicies')]
    public function testProductionDefaultFullCapabilityOutageUsesLockedProcessLocalEmergencyCircuit(
        string $policyName,
        string $initialDecision,
        string $initialFailureMode,
    ): void {
        $clock = new FixedClock('2025-01-01 12:00:00');
        $store = new FullCapabilityInMemoryStore($clock);
        $signals = new RecordingFailureSignalEmitter();
        $persistent = new CircuitBreakerStateDTO(
            FailureStateDTO::STATE_CLOSED,
            [1],
            1,
            0,
            0,
            [1],
        );
        $store->save($policyName, $persistent);
        $persistentSaveCount = $store->circuitBreakerStore()->saveCount();
        $store->available = false;
        $store->circuitBreakerStore()->available = false;
        $limiter = RateLimiterBuilder::fromFullCapabilityStore(
            new RateLimiterConfig('key-secret', 'fingerprint-secret', 'prod'),
            $store,
            $signals,
        )->withClock($clock)->build();
        $context = $this->context('aggregate-outage-' . $policyName, ['device' => 'outage']);
        $command = RateLimitCommand::recordFailure($policyName);

        $first = $limiter->limit($context, $command);
        self::assertSame($initialDecision, $first->decision);
        self::assertSame($initialFailureMode, $first->failureMode);
        self::assertSame($initialDecision, $limiter->limit($context, $command)->decision);
        $trip = $limiter->limit($context, $command);
        self::assertSame(RateLimitResultDTO::DECISION_ALLOW, $trip->decision);
        self::assertSame('DEGRADED_MODE', $trip->failureMode);

        $store->available = true;
        $store->circuitBreakerStore()->available = true;
        $openedAt = $clock->now()->getTimestamp();

        $clock->setNow(new \DateTimeImmutable('@' . ($openedAt + 1)));
        $open = $limiter->limit($context, $command);
        self::assertSame('DEGRADED_MODE', $open->failureMode);
        self::assertSame($persistent, $store->load($policyName));
        self::assertSame($persistentSaveCount, $store->circuitBreakerStore()->saveCount());
        self::assertSame(
            [FailureSignalDTO::TYPE_CB_OPENED],
            array_map(static fn(FailureSignalDTO $signal): string => $signal->type, $signals->getEmitted()),
        );

        $clock->setNow(new \DateTimeImmutable('@' . ($openedAt + 300)));
        $halfOpen = $limiter->limit($context, $command);
        self::assertSame('DEGRADED_MODE', $halfOpen->failureMode);
        self::assertSame($persistent, $store->load($policyName));
        self::assertSame($persistentSaveCount, $store->circuitBreakerStore()->saveCount());
        self::assertCount(1, $signals->getEmitted());

        $clock->setNow(new \DateTimeImmutable('@' . ($openedAt + 419)));
        self::assertSame('DEGRADED_MODE', $limiter->limit($context, $command)->failureMode);
        self::assertSame($persistent, $store->load($policyName));
        self::assertSame($persistentSaveCount, $store->circuitBreakerStore()->saveCount());
        self::assertCount(1, $signals->getEmitted());

        $clock->setNow(new \DateTimeImmutable('@' . ($openedAt + 420)));
        self::assertSame('NORMAL', $limiter->limit($context, $command)->failureMode);
        self::assertSame($persistent, $store->load($policyName));
        self::assertSame($persistentSaveCount, $store->circuitBreakerStore()->saveCount());
        self::assertSame(
            [FailureSignalDTO::TYPE_CB_OPENED, FailureSignalDTO::TYPE_CB_RECOVERED],
            array_map(static fn(FailureSignalDTO $signal): string => $signal->type, $signals->getEmitted()),
        );
        self::assertSame(FailureStateDTO::STATE_CLOSED, $store->load($policyName)->status);
    }

    public function testExistingMultiStoreBuilderConstructorStillRunsPublicWorkflow(): void
    {
        $clock = new FixedClock('2025-01-01 12:00:00');
        $rateLimitStore = new InMemoryRateLimitStore($clock);
        $correlationStore = new StatefulInMemoryCorrelationStore($clock);
        $circuitBreakerStore = new InMemoryCircuitBreakerStore();
        $limiter = (new RateLimiterBuilder(
            new RateLimiterConfig('key-secret', 'fingerprint-secret', 'prod'),
            $rateLimitStore,
            $correlationStore,
            $circuitBreakerStore,
            new RecordingFailureSignalEmitter(),
        ))->withClock($clock)->build();
        $context = $this->context('multi-store-api', ['device' => 'api']);

        $result = $limiter->limit($context, new RateLimitCommand('api_heavy_protection'));

        self::assertSame(RateLimitResultDTO::DECISION_ALLOW, $result->decision);
        self::assertNotNull(\Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($rateLimitStore, $this->scopeKey(
            'api_heavy_protection',
            'k1',
            $context,
            'key-secret',
            'fingerprint-secret',
        ))->get($this->scopeKey(
            'api_heavy_protection',
            'k1',
            $context,
            'key-secret',
            'fingerprint-secret',
        )));
    }

    private function fullLimiter(
        FixedClock $clock,
        FullCapabilityInMemoryStore $store,
        RateLimiterConfig $config,
        ?RecordingFailureSignalEmitter $emitter = null,
    ): RateLimiterInterface {
        return RateLimiterBuilder::fromFullCapabilityStore(
            $config,
            $store,
            $emitter ?? new RecordingFailureSignalEmitter(),
        )->withClock($clock)->build();
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function fullOutagePolicies(): iterable
    {
        yield 'api-heavy' => ['api_heavy_protection', RateLimitResultDTO::DECISION_ALLOW, 'FAIL_OPEN'];
        yield 'login' => ['login_protection', RateLimitResultDTO::DECISION_HARD_BLOCK, 'FAIL_CLOSED'];
        yield 'otp' => ['otp_protection', RateLimitResultDTO::DECISION_HARD_BLOCK, 'FAIL_CLOSED'];
    }

    /**
     * @param array<string, mixed> $fingerprint
     */
    private function context(string $accountId, array $fingerprint): RateLimitContextDTO
    {
        return new RateLimitContextDTO(
            '198.51.100.20',
            'Mozilla/5.0 Chrome/123.0.0.0',
            $accountId,
            $fingerprint,
        );
    }

    private function deviceContext(string $accountId, int $index): RateLimitContextDTO
    {
        return new RateLimitContextDTO(
            '198.51.100.20',
            "Mozilla/5.0 Chrome/{$index}",
            $accountId,
            ['device' => "device-{$index}"],
        );
    }

    private function knownDeviceContext(string $accountId): RateLimitContextDTO
    {
        return new RateLimitContextDTO(
            '198.51.100.40',
            'Mozilla/5.0 Chrome/123.0.0.0',
            $accountId,
            ['device' => 'stable'],
            null,
            false,
            [],
            true,
        );
    }

    private function scopeKey(
        string $policy,
        string $scope,
        RateLimitContextDTO $context,
        string $outerSecret,
        string $fingerprintSecret,
    ): string {
        $fingerprintHash = $this->fingerprintHash($context, $fingerprintSecret);
        if (in_array($scope, ['k4', 'k5'], true)) {
            self::assertNotNull($context->accountId);
            return (new \Maatify\RateLimiter\Service\E1AccountScopeKeyDeriver('prod'))->derive($scope, $policy, $context->accountId, $outerSecret, $scope === 'k5' ? $fingerprintHash : null);
        }

        return match ($scope) {
            'k1' => \Maatify\RateLimiter\Tests\Support\NonAccountKeyOracle::k1($policy, 'prod', $context->ip, $outerSecret),
            'k2' => \Maatify\RateLimiter\Tests\Support\NonAccountKeyOracle::k2($policy, 'prod', $context->ip, DeviceIdentityResolver::normalizeUserAgent($context->ua), $outerSecret),
            'k3' => \Maatify\RateLimiter\Tests\Support\NonAccountKeyOracle::k3($policy, 'prod', $context->ip, $fingerprintHash, $outerSecret),
            default => throw new \InvalidArgumentException("Unsupported scope: {$scope}"),
        };
    }

    private function microCapKey(
        RateLimitContextDTO $context,
        string $outerSecret,
        string $fingerprintSecret,
    ): string {
        return (new \Maatify\RateLimiter\Service\E1AccountScopeKeyDeriver('prod'))->derive('microcap.k5', 'login_protection', ($context->accountId ?? ''), $outerSecret, ($this->fingerprintHash($context, $fingerprintSecret)));
    }

    private function fingerprintHash(RateLimitContextDTO $context, string $secret): string
    {
        $hash = (new DeviceIdentityResolver(new FingerprintHasher($secret)))
            ->resolve($context)
            ->fingerprintHash;
        self::assertNotNull($hash);

        return $hash;
    }

    private function distributedDeviceScope(string $policy, string $account, string $secret): string
    {
        $k4 = (new \Maatify\RateLimiter\Service\E1AccountScopeKeyDeriver('prod'))->derive('k4', ($policy), ($account), $secret);

        return \Maatify\RateLimiter\Tests\Support\NonAccountKeyOracle::derive(
            'correlation.distributed_account_devices.scope',
            $policy,
            'prod',
            $secret,
            $k4,
        );
    }

    /**
     * @return iterable<string, array{string, string, ?string, ?string, string, string}>
     */
    public static function rotationShapes(): iterable
    {
        yield 'no-rotation' => [
            'stable-outer',
            'stable-fingerprint',
            null,
            null,
            'stable-outer',
            'stable-fingerprint',
        ];
        yield 'outer-only' => [
            'new-outer',
            'stable-fingerprint',
            'old-outer',
            null,
            'old-outer',
            'stable-fingerprint',
        ];
        yield 'fingerprint-only' => [
            'stable-outer',
            'new-fingerprint',
            null,
            'old-fingerprint',
            'stable-outer',
            'old-fingerprint',
        ];
        yield 'both-rotated' => [
            'new-outer',
            'new-fingerprint',
            'old-outer',
            'old-fingerprint',
            'old-outer',
            'old-fingerprint',
        ];
    }

    /**
     * D102 System/E2E consumer witness: through the public RateLimiterBuilder
     * and LoginProtectionAdmissionPolicy without passing any internal lane,
     * an unproven request (no admission proof token -> internal lane U) with a
     * mixed K4+K5 score_update must preserve K5's decay-derived retryAfter for
     * both L1 SOFT and L2 HARD matching an independent K5-only Builder oracle,
     * keep K5 persistence duration at the PenaltyLadder value, persist no K4
     * block, and enforce exact early HARD remaining TTL (Decision Matrix §7.2).
     */
    public function testD102PublicBuilderAdmissionUnprovenFlowPreservesK5DecayRetryAfterAndHardBlockTtl(): void
    {
        $baseTs = 1_800_000_000;
        $clock = new FixedClock('@' . $baseTs);
        $oracleClock = new FixedClock('@' . $baseTs);
        $store = new \Maatify\RateLimiter\Tests\Support\Admission\AdmissionInMemoryReferenceStore($clock);
        $oracleStore = new \Maatify\RateLimiter\Tests\Support\Admission\AdmissionInMemoryReferenceStore($oracleClock);

        $config = new RateLimiterConfig(
            keySecret: 'd102-builder-key-secret',
            fingerprintSecret: 'd102-builder-fp-secret',
            environmentScope: 'prod',
            bindingKeySecret: 'd102-builder-binding-secret',
            admissionTrustDomain: 'd102-builder-trust-domain',
            admissionStateSecret: str_repeat('s', RateLimiterConfig::MIN_ADMISSION_STATE_SECRET_BYTES),
        );

        $k5OnlyAdmissionPolicy = new class extends \Maatify\RateLimiter\Config\LoginProtectionPolicy implements \Maatify\RateLimiter\Config\AdmissionReservationPolicyInterface {
            /** @return list<\Maatify\RateLimiter\Enum\PolicyCapabilityEnum> */
            public function getCapabilities(): array
            {
                return [...parent::getCapabilities(), \Maatify\RateLimiter\Enum\PolicyCapabilityEnum::ADMISSION_RESERVATION];
            }

            public function getAdmissionHostMode(): \Maatify\RateLimiter\Enum\AdmissionHostModeEnum
            {
                return \Maatify\RateLimiter\Enum\AdmissionHostModeEnum::PRE_AND_OUT;
            }

            public function getAdmissionBudgetGroup(): string
            {
                return 'login';
            }

            public function getKnownDeviceAccountAllowance(): ?int
            {
                return null;
            }
        };

        $runtime = (new RateLimiterBuilder($config, $store, $store->correlationStore(), new InMemoryCircuitBreakerStore(), new RecordingFailureSignalEmitter()))
            ->withPolicy(new \Maatify\RateLimiter\Config\LoginProtectionAdmissionPolicy())
            ->withClock($clock)
            ->build();
        self::assertInstanceOf(\Maatify\RateLimiter\Service\CompositeRateLimiterRuntime::class, $runtime);
        $runtime->openAdmissionFence('login');
        $oracleRuntime = (new RateLimiterBuilder($config, $oracleStore, $oracleStore->correlationStore(), new InMemoryCircuitBreakerStore(), new RecordingFailureSignalEmitter()))
            ->withPolicy($k5OnlyAdmissionPolicy)
            ->withClock($oracleClock)
            ->build();
        self::assertInstanceOf(\Maatify\RateLimiter\Service\CompositeRateLimiterRuntime::class, $oracleRuntime);
        $oracleRuntime->openAdmissionFence('login');

        $contextForIp = static fn(string $ip): RateLimitContextDTO => new RateLimitContextDTO(
            $ip,
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/126.0.0.0 Safari/537.36',
            'd102-e2e-account',
            null,
            'd102-e2e-device',
            false,
            [],
            true,
            null,
            clientInstanceId: 'd102-e2e-device',
        );

        $setClocks = static function (int $offset) use ($baseTs, $clock, $oracleClock): void {
            $now = new \DateTimeImmutable('@' . ($baseTs + $offset));
            $clock->setNow($now);
            $oracleClock->setNow($now);
        };

        $acquirePermit = static function (RateLimiterInterface $limiter, RateLimitContextDTO $ctx): string {
            $pre = $limiter->limit($ctx, RateLimitCommand::checkOnly('login_protection'));
            self::assertSame(RateLimitResultDTO::DECISION_ALLOW, $pre->decision);
            $permit = $pre->metadata?->permit;
            self::assertNotNull($permit, 'Admission pre-check must issue a permit for the Host outcome call');

            return $permit;
        };

        $failWithPermit = static function (RateLimiterInterface $limiter, RateLimitContextDTO $ctx) use ($acquirePermit): RateLimitResultDTO {
            $permit = $acquirePermit($limiter, $ctx);

            return $limiter->limit($ctx, new RateLimitCommand('login_protection', 1, false, true, false, $permit));
        };

        // Real PRE_AND_OUT Host flow: checkOnly -> permit -> recordFailure (no admission proof token -> internal lane U).
        // Failures 1-8 exhaust the known-device allowance (8) while keeping K5 = 2 and refilling the unproven account bucket.
        $t = 0;
        for ($i = 1; $i <= 8; $i++) {
            $setClocks($t);
            $stepCtx = $contextForIp('198.51.' . (10 + $i) . '.10');
            $failWithPermit($runtime, $stepCtx);
            $failWithPermit($oracleRuntime, $stepCtx);
            if ($i < 8) {
                $t += 1800;
            }
        }
        // Failures 9-10: K5 = 4, 6; K4 = 3, 6 (both ALLOW on lane U because K5 < 8).
        for ($i = 9; $i <= 10; $i++) {
            $stepCtx = $contextForIp('198.51.' . (10 + $i) . '.10');
            $failWithPermit($runtime, $stepCtx);
            $failWithPermit($oracleRuntime, $stepCtx);
        }
        $t += 16;

        // Outcome 1 (Failure 11): K5 = 8 (L1 SOFT, decay retryAfter = 300s > ladder 15s), K4 = 9 (L2 HARD).
        $setClocks($t);
        $burstCtx = $contextForIp('198.51.88.10');
        $uSoft = $failWithPermit($runtime, $burstCtx);
        $oracleSoft = $failWithPermit($oracleRuntime, $burstCtx);

        self::assertSame(RateLimitResultDTO::DECISION_SOFT_BLOCK, $oracleSoft->decision);
        self::assertSame(1, $oracleSoft->blockLevel);
        self::assertSame(300, $oracleSoft->retryAfter);
        self::assertSame($oracleSoft->decision, $uSoft->decision);
        self::assertSame($oracleSoft->blockLevel, $uSoft->blockLevel);
        self::assertSame($oracleSoft->retryAfter, $uSoft->retryAfter, 'Public Builder admission unproven flow must preserve K5 L1 decay retryAfter (300s), not ladder 15s');

        $deriver = new \Maatify\RateLimiter\Service\E1AccountScopeKeyDeriver('prod');
        $resolvedDevice = (new DeviceIdentityResolver(new FingerprintHasher('d102-builder-fp-secret')))->resolve($burstCtx);
        $k5Material = $resolvedDevice->deviceIdHash ?? $resolvedDevice->fingerprintHash;
        self::assertNotNull($k5Material);
        $k4Key = $deriver->derive('k4', 'login_protection', 'd102-e2e-account', 'd102-builder-key-secret');
        $k5Key = $deriver->derive('k5', 'login_protection', 'd102-e2e-account', 'd102-builder-key-secret', $k5Material);

        self::assertNull(\Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $k4Key)->checkBlock($k4Key));
        $k5SoftBlock = \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $k5Key)->checkBlock($k5Key);
        self::assertNotNull($k5SoftBlock);
        self::assertSame(1, $k5SoftBlock->level);
        self::assertSame($baseTs + $t + 15, $k5SoftBlock->expiresAt);

        // Second independent account for L2 HARD (K5 = 12, decay retryAfter = 300s > ladder 60s) + early HARD remaining-TTL control:
        // exhaust allowance (8), seed K5 = 6 and K4 = 6 via failures 9-10 on a fresh bucket, then issue 3 concurrent permits at K5 = 6.
        $hardCtxForIp = static fn(string $ip): RateLimitContextDTO => new RateLimitContextDTO(
            $ip,
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/126.0.0.0 Safari/537.36',
            'd102-e2e-hard-account',
            null,
            'd102-e2e-hard-device',
            false,
            [],
            true,
            null,
            clientInstanceId: 'd102-e2e-hard-device',
        );
        $ht = 0;
        for ($i = 1; $i <= 8; $i++) {
            $setClocks($ht);
            $hCtx = $hardCtxForIp('198.51.' . (40 + $i) . '.10');
            $failWithPermit($runtime, $hCtx);
            $failWithPermit($oracleRuntime, $hCtx);
            $ht += 1800;
        }
        // After +1800s from failure 8, unproven account bucket is full (4 tokens) and allowance is exhausted (8/8).
        // Seed K5 = 6 and K4 = 6 at current timestamp, then issue 3 concurrent permits at K5 = 6 -> outcomes reach K5 = 8, 10, 12 (L2 HARD).
        $setClocks($ht);
        $hardBurstCtx = $hardCtxForIp('198.51.99.10');
        $hardResolved = (new DeviceIdentityResolver(new FingerprintHasher('d102-builder-fp-secret')))->resolve($hardBurstCtx);
        $hardK5Material = $hardResolved->deviceIdHash ?? $hardResolved->fingerprintHash;
        self::assertNotNull($hardK5Material);
        $hardK4Key = $deriver->derive('k4', 'login_protection', 'd102-e2e-hard-account', 'd102-builder-key-secret');
        $hardK5Key = $deriver->derive('k5', 'login_protection', 'd102-e2e-hard-account', 'd102-builder-key-secret', $hardK5Material);
        \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $hardK4Key)->mutateGenerationBoundScore($hardK4Key, null, null, 86400, 6);
        \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $hardK5Key)->set($hardK5Key, 6, 86400);
        \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($oracleStore, $hardK5Key)->set($hardK5Key, 6, 86400);

        $permits = [
            $acquirePermit($runtime, $hardBurstCtx),
            $acquirePermit($runtime, $hardBurstCtx),
            $acquirePermit($runtime, $hardBurstCtx),
        ];
        $oraclePermits = [
            $acquirePermit($oracleRuntime, $hardBurstCtx),
            $acquirePermit($oracleRuntime, $hardBurstCtx),
            $acquirePermit($oracleRuntime, $hardBurstCtx),
        ];

        $runtime->limit($hardBurstCtx, new RateLimitCommand('login_protection', 1, false, true, false, $permits[0]));
        $oracleRuntime->limit($hardBurstCtx, new RateLimitCommand('login_protection', 1, false, true, false, $oraclePermits[0]));
        $runtime->limit($hardBurstCtx, new RateLimitCommand('login_protection', 1, false, true, false, $permits[1]));
        $oracleRuntime->limit($hardBurstCtx, new RateLimitCommand('login_protection', 1, false, true, false, $oraclePermits[1]));

        $uHard = $runtime->limit($hardBurstCtx, new RateLimitCommand('login_protection', 1, false, true, false, $permits[2]));
        $oracleHard = $oracleRuntime->limit($hardBurstCtx, new RateLimitCommand('login_protection', 1, false, true, false, $oraclePermits[2]));

        self::assertSame(RateLimitResultDTO::DECISION_HARD_BLOCK, $oracleHard->decision);
        self::assertSame(2, $oracleHard->blockLevel);
        self::assertSame(300, $oracleHard->retryAfter);
        self::assertSame($oracleHard->decision, $uHard->decision);
        self::assertSame($oracleHard->blockLevel, $uHard->blockLevel);
        self::assertSame($oracleHard->retryAfter, $uHard->retryAfter, 'Public Builder admission unproven flow must preserve K5 L2 decay retryAfter (300s), not ladder 60s');
        self::assertNull(\Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $hardK4Key)->checkBlock($hardK4Key));
        $k5HardBlock = \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $hardK5Key)->checkBlock($hardK5Key);
        self::assertNotNull($k5HardBlock);
        self::assertSame(2, $k5HardBlock->level);
        self::assertSame($baseTs + $ht + 60, $k5HardBlock->expiresAt);

        // Early effective HARD remaining-TTL control (Decision Matrix §7.2): 10s into 60s K5 L2 HARD -> exact 50s.
        $setClocks($ht + 10);
        $checkDuringHard = $runtime->limit($hardBurstCtx, RateLimitCommand::checkOnly('login_protection'));
        self::assertSame(RateLimitResultDTO::DECISION_HARD_BLOCK, $checkDuringHard->decision);
        self::assertSame(2, $checkDuringHard->blockLevel);
        self::assertSame(50, $checkDuringHard->retryAfter);
    }
}
