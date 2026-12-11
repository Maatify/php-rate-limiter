<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Tests\System;

use Maatify\RateLimiter\Command\RateLimitCommand;
use Maatify\RateLimiter\Config\ApiHeavyProtectionPolicy;
use Maatify\RateLimiter\Config\BlockPolicyInterface;
use Maatify\RateLimiter\Config\LoginProtectionPolicy;
use Maatify\RateLimiter\DTO\CircuitBreakerStateDTO;
use Maatify\RateLimiter\DTO\FailureSignalDTO;
use Maatify\RateLimiter\DTO\FailureStateDTO;
use Maatify\RateLimiter\DTO\RateLimitContextDTO;
use Maatify\RateLimiter\Exception\RateLimiterException;
use Maatify\RateLimiter\Exception\BackendFailureException;
use Maatify\RateLimiter\Repository\CircuitBreakerStoreInterface;
use Maatify\RateLimiter\Service\CircuitBreaker;
use Maatify\RateLimiter\Service\DecayCalculator;
use Maatify\RateLimiter\Service\DeviceIdentityResolver;
use Maatify\RateLimiter\Service\EvaluationPipeline;
use Maatify\RateLimiter\Service\FailureModeResolver;
use Maatify\RateLimiter\Service\FingerprintHasher;
use Maatify\RateLimiter\Service\RateLimiterEngine;
use Maatify\RateLimiter\Tests\Support\CircuitBreaker\InMemoryCircuitBreakerStore;
use Maatify\RateLimiter\Tests\Support\Clock\FixedClock;
use Maatify\RateLimiter\Tests\Support\Correlation\NullCorrelationStore;
use Maatify\RateLimiter\Tests\Support\FailureSignal\RecordingFailureSignalEmitter;
use Maatify\RateLimiter\Tests\Support\RateLimiter\InMemoryRateLimitStore;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

final class CircuitBreakerStateMachineTest extends TestCase
{
    private FixedClock $clock;
    private InMemoryCircuitBreakerStore $store;
    private RecordingFailureSignalEmitter $emitter;
    private CircuitBreaker $circuitBreaker;

    protected function setUp(): void
    {
        $this->clock = new FixedClock('2025-01-01 12:00:00');
        $this->store = new InMemoryCircuitBreakerStore();
        $this->emitter = new RecordingFailureSignalEmitter();
        $this->circuitBreaker = new CircuitBreaker($this->store, $this->emitter, $this->clock);
    }

    public function testProbeLeaseIsAtomicAndPolicyScoped(): void
    {
        $now = $this->clock->now()->getTimestamp();

        self::assertTrue($this->store->acquireProbeLease('one', $now, 120));
        self::assertFalse($this->store->acquireProbeLease('one', $now + 119, 120));
        self::assertTrue($this->store->acquireProbeLease('one', $now + 120, 120));
        self::assertTrue($this->store->acquireProbeLease('two', $now, 120));
        self::assertSame($now + 240, $this->store->probeLeaseExpiresAt('one'));
        self::assertSame($now + 120, $this->store->probeLeaseExpiresAt('two'));
        self::assertSame(3, $this->store->probeAcquisitionCount());
    }

    public function testThirdFailureTripsOpenAndSignalsOnce(): void
    {
        $this->circuitBreaker->reportFailure('api');
        $this->circuitBreaker->reportFailure('api');

        self::assertSame(FailureStateDTO::STATE_CLOSED, $this->circuitBreaker->getState('api')->state);

        $this->circuitBreaker->reportFailure('api');

        self::assertSame(FailureStateDTO::STATE_OPEN, $this->circuitBreaker->getState('api')->state);
        self::assertSame([FailureSignalDTO::TYPE_CB_OPENED], $this->signalTypes());
        $state = $this->store->load('api');
        self::assertNotNull($state);
        self::assertCount(0, $state->reEntries);
    }

    public function testFailuresOutsideRollingTenSecondWindowAreDroppedWithoutOpening(): void
    {
        $startedAt = $this->clock->now()->getTimestamp();
        $this->circuitBreaker->reportFailure('api');

        $this->clock->setNow(new \DateTimeImmutable('@' . ($startedAt + 11)));
        $this->circuitBreaker->reportFailure('api');

        $this->clock->setNow(new \DateTimeImmutable('@' . ($startedAt + 22)));
        $this->circuitBreaker->reportFailure('api');

        $state = $this->store->load('api');
        self::assertNotNull($state);
        self::assertSame(FailureStateDTO::STATE_CLOSED, $state->status);
        self::assertSame([$startedAt + 22], $state->failures);
        self::assertSame($startedAt + 22, $state->lastFailure);
        self::assertSame([], $this->signalTypes());
    }

    public function testRollingTenSecondBoundaryRetainsFailureAtInclusiveBoundary(): void
    {
        $startedAt = $this->clock->now()->getTimestamp();
        $this->circuitBreaker->reportFailure('api');

        $this->clock->setNow(new \DateTimeImmutable('@' . ($startedAt + 10)));
        $this->circuitBreaker->reportFailure('api');

        $state = $this->store->load('api');
        self::assertNotNull($state);
        self::assertSame(FailureStateDTO::STATE_CLOSED, $state->status);
        self::assertSame([$startedAt, $startedAt + 10], $state->failures);
        self::assertSame([], $this->signalTypes());
    }

    public function testOpenBeforeMinimumDurationDoesNotAcquireLeaseOrProbe(): void
    {
        $openedAt = $this->clock->now()->getTimestamp();
        $this->store->save('api', new CircuitBreakerStateDTO(
            FailureStateDTO::STATE_OPEN,
            [1, 2, 3],
            $openedAt,
            $openedAt,
            0,
            [],
        ));
        $saveCount = $this->store->saveCount();
        $probeCalls = 0;

        $this->clock->setNow(new \DateTimeImmutable('@' . ($openedAt + 299)));
        self::assertFalse($this->circuitBreaker->attemptRecoveryProbe('api', function () use (&$probeCalls): bool {
            $probeCalls++;

            return true;
        }));

        self::assertSame(0, $probeCalls);
        self::assertSame(0, $this->store->probeAcquisitionCount());
        self::assertSame($saveCount, $this->store->saveCount());
    }

    public function testActiveProbeLeaseSuppressesASecondHealthCallback(): void
    {
        $openedAt = $this->clock->now()->getTimestamp();
        $this->store->save('api', new CircuitBreakerStateDTO(
            FailureStateDTO::STATE_OPEN,
            [1, 2, 3],
            $openedAt,
            $openedAt,
            0,
            [],
        ));
        $this->clock->setNow(new \DateTimeImmutable('@' . ($openedAt + 300)));
        self::assertTrue($this->store->acquireProbeLease('api', $openedAt + 300, 120));
        $saveCount = $this->store->saveCount();
        $probeCalls = 0;

        self::assertFalse($this->circuitBreaker->attemptRecoveryProbe('api', function () use (&$probeCalls): bool {
            $probeCalls++;

            return true;
        }));

        self::assertSame(0, $probeCalls);
        self::assertSame(1, $this->store->probeAcquisitionCount());
        self::assertSame($saveCount, $this->store->saveCount());
    }

    public function testFirstHealthyProbeEntersHalfOpenAndSecondProbeCloses(): void
    {
        $openedAt = $this->clock->now()->getTimestamp();
        $this->store->save('api', new CircuitBreakerStateDTO(
            FailureStateDTO::STATE_OPEN,
            [1, 2, 3],
            $openedAt,
            $openedAt,
            0,
            [],
        ));

        $this->clock->setNow(new \DateTimeImmutable('@' . ($openedAt + 300)));
        self::assertFalse($this->circuitBreaker->attemptRecoveryProbe('api', static fn(): bool => true));
        self::assertSame(FailureStateDTO::STATE_HALF_OPEN, $this->circuitBreaker->getState('api')->state);
        self::assertSame($openedAt + 300, $this->store->load('api')?->lastSuccess);
        self::assertSame([], $this->signalTypes());

        $this->clock->setNow(new \DateTimeImmutable('@' . ($openedAt + 420)));
        self::assertTrue($this->circuitBreaker->attemptRecoveryProbe('api', static fn(): bool => true));
        self::assertSame(FailureStateDTO::STATE_CLOSED, $this->circuitBreaker->getState('api')->state);
        self::assertSame(
            [FailureSignalDTO::TYPE_CB_RECOVERED],
            $this->signalTypes(),
        );
    }

    public function testProbeTransitionsUseCompletionTimestampAndFullHealthyInterval(): void
    {
        $openedAt = $this->clock->now()->getTimestamp();
        $this->store->save('api', new CircuitBreakerStateDTO(
            FailureStateDTO::STATE_OPEN,
            [1, 2, 3],
            $openedAt,
            $openedAt,
            0,
            [$openedAt],
        ));

        $this->clock->setNow(new \DateTimeImmutable('@' . ($openedAt + 300)));
        $probeStartedAt = $this->clock->now()->getTimestamp();
        self::assertFalse($this->circuitBreaker->attemptRecoveryProbe('api', function () use ($probeStartedAt): bool {
            $this->clock->setNow(new \DateTimeImmutable('@' . ($probeStartedAt + 17)));

            return true;
        }));

        $state = $this->store->load('api');
        self::assertNotNull($state);
        self::assertSame($probeStartedAt + 17, $state->lastSuccess);

        $this->clock->setNow(new \DateTimeImmutable('@' . ($probeStartedAt + 17 + 119)));
        $probeCalls = 0;
        self::assertFalse($this->circuitBreaker->attemptRecoveryProbe('api', function () use (&$probeCalls): bool {
            $probeCalls++;

            return true;
        }));
        self::assertSame(0, $probeCalls);

        $this->clock->setNow(new \DateTimeImmutable('@' . ($probeStartedAt + 17 + 120)));
        self::assertTrue($this->circuitBreaker->attemptRecoveryProbe('api', function () use (&$probeCalls): bool {
            $probeCalls++;

            return true;
        }));
        self::assertSame(1, $probeCalls);
        self::assertSame(FailureStateDTO::STATE_CLOSED, $this->circuitBreaker->getState('api')->state);
    }

    public function testPassiveFailureCountAgingIsReadOnly(): void
    {
        $now = $this->clock->now()->getTimestamp();
        $this->store->save('api', new CircuitBreakerStateDTO(
            FailureStateDTO::STATE_CLOSED,
            [$now - 11, $now - 10],
            $now - 10,
            0,
            0,
            [],
        ));
        $saveCount = $this->store->saveCount();

        $state = $this->circuitBreaker->getState('api');

        self::assertSame(1, $state->failureCount);
        self::assertSame($saveCount, $this->store->saveCount());
    }

    public function testProcessLocalEmergencyDoesNotReadOrWritePersistentState(): void
    {
        $now = $this->clock->now()->getTimestamp();
        $persistent = new CircuitBreakerStateDTO(
            FailureStateDTO::STATE_CLOSED,
            [$now - 1],
            $now - 1,
            0,
            0,
            [$now - 1],
        );
        $this->store->save('api', $persistent);
        $saveCount = $this->store->saveCount();

        $this->store->available = false;
        $this->circuitBreaker->reportFailure('api');
        $this->circuitBreaker->reportFailure('api');
        $this->circuitBreaker->reportFailure('api');
        $loadsAtRestore = $this->store->loadCount();
        $this->store->available = true;

        self::assertSame($saveCount, $this->store->saveCount());
        self::assertSame(FailureStateDTO::STATE_OPEN, $this->circuitBreaker->getState('api')->state);
        self::assertSame($loadsAtRestore, $this->store->loadCount());
        self::assertSame(0, $this->store->probeAcquisitionCount());

        $this->clock->setNow(new \DateTimeImmutable('@' . ($now + 300)));
        self::assertFalse($this->circuitBreaker->attemptRecoveryProbe('api', static fn(): bool => true));
        self::assertSame($saveCount, $this->store->saveCount());
        self::assertSame($loadsAtRestore, $this->store->loadCount());
        self::assertSame(0, $this->store->probeAcquisitionCount());

        $this->clock->setNow(new \DateTimeImmutable('@' . ($now + 420)));
        self::assertTrue($this->circuitBreaker->attemptRecoveryProbe('api', static fn(): bool => true));
        self::assertSame($saveCount, $this->store->saveCount());
        self::assertSame($loadsAtRestore, $this->store->loadCount());
        self::assertSame(FailureStateDTO::STATE_CLOSED, $this->circuitBreaker->getState('api')->state);
        self::assertSame($loadsAtRestore + 1, $this->store->loadCount());
        self::assertSame($persistent, $this->store->load('api'));
    }

    public function testPreTripEmergencyClosedStateRetainsLiveEvidenceAndReleasesToPersistentState(): void
    {
        $startedAt = $this->clock->now()->getTimestamp();
        $persistent = new CircuitBreakerStateDTO(
            FailureStateDTO::STATE_OPEN,
            [$startedAt - 1, $startedAt],
            $startedAt,
            $startedAt,
            0,
            [],
            $startedAt + 600,
        );
        $this->store->save('api', $persistent);
        $saveCount = $this->store->saveCount();

        $this->store->available = false;
        $this->circuitBreaker->reportFailure('api');
        $loadsAtRestore = $this->store->loadCount();
        $this->store->available = true;

        $this->clock->setNow(new \DateTimeImmutable('@' . ($startedAt + 1)));
        self::assertSame(FailureStateDTO::STATE_CLOSED, $this->circuitBreaker->getState('api')->state);
        self::assertSame(1, $this->circuitBreaker->getState('api')->failureCount);
        self::assertSame($loadsAtRestore, $this->store->loadCount());
        self::assertSame($saveCount, $this->store->saveCount());

        $this->clock->setNow(new \DateTimeImmutable('@' . ($startedAt + 10)));
        self::assertSame(FailureStateDTO::STATE_CLOSED, $this->circuitBreaker->getState('api')->state);
        self::assertSame(1, $this->circuitBreaker->getState('api')->failureCount);
        self::assertSame($loadsAtRestore, $this->store->loadCount());

        $this->clock->setNow(new \DateTimeImmutable('@' . ($startedAt + 11)));
        $released = $this->circuitBreaker->getState('api');

        self::assertSame(FailureStateDTO::STATE_OPEN, $released->state);
        self::assertTrue($this->circuitBreaker->isReEntryGuardViolated('api'));
        self::assertSame($persistent, $this->store->load('api'));
        self::assertSame($saveCount, $this->store->saveCount());
    }

    public function testThirdFailureInsideLiveEmergencyWindowTripsWithoutPersistentWriteback(): void
    {
        $startedAt = $this->clock->now()->getTimestamp();
        $persistent = new CircuitBreakerStateDTO(FailureStateDTO::STATE_CLOSED, [], 0, 0, 0, []);
        $this->store->save('api', $persistent);
        $saveCount = $this->store->saveCount();
        $this->store->available = false;

        $this->circuitBreaker->reportFailure('api');
        $this->circuitBreaker->reportFailure('api');
        $this->store->available = true;
        $this->clock->setNow(new \DateTimeImmutable('@' . ($startedAt + 1)));
        $this->circuitBreaker->reportFailure('api');

        self::assertSame(FailureStateDTO::STATE_OPEN, $this->circuitBreaker->getState('api')->state);
        self::assertSame($persistent, $this->store->load('api'));
        self::assertSame($saveCount, $this->store->saveCount());
    }

    public function testExpiredPreTripEmergencyEvidenceDoesNotTripLaterFailure(): void
    {
        $startedAt = $this->clock->now()->getTimestamp();
        $persistent = new CircuitBreakerStateDTO(FailureStateDTO::STATE_CLOSED, [], 0, 0, 0, []);
        $this->store->save('api', $persistent);
        $this->store->available = false;

        $this->circuitBreaker->reportFailure('api');
        $this->circuitBreaker->reportFailure('api');
        $this->store->available = true;
        $this->clock->setNow(new \DateTimeImmutable('@' . ($startedAt + 11)));

        self::assertSame(FailureStateDTO::STATE_CLOSED, $this->circuitBreaker->getState('api')->state);
        $this->circuitBreaker->reportFailure('api');

        $state = $this->store->load('api');
        self::assertNotNull($state);
        self::assertSame(FailureStateDTO::STATE_CLOSED, $state->status);
        self::assertSame([$startedAt + 11], $state->failures);
    }

    public function testThrownOpenProbeUsesCompletionTimestampForNewOpenEpoch(): void
    {
        $openedAt = $this->clock->now()->getTimestamp();
        $this->store->save('api', new CircuitBreakerStateDTO(
            FailureStateDTO::STATE_OPEN,
            [1, 2, 3],
            $openedAt,
            $openedAt,
            0,
            [],
        ));
        $this->clock->setNow(new \DateTimeImmutable('@' . ($openedAt + 300)));
        $probeStartedAt = $this->clock->now()->getTimestamp();

        self::assertFalse($this->circuitBreaker->attemptRecoveryProbe('api', function () use ($probeStartedAt): bool {
            $this->clock->setNow(new \DateTimeImmutable('@' . ($probeStartedAt + 23)));
            throw new BackendFailureException('health unavailable');
        }));

        $state = $this->store->load('api');
        self::assertNotNull($state);
        self::assertSame($probeStartedAt + 23, $state->openSince);
        self::assertSame(0, $state->lastSuccess);
        self::assertSame([], $state->reEntries);
        self::assertSame([], $this->signalTypes());
    }

    public function testFailedOpenProbeWaitsFullIntervalFromCompletion(): void
    {
        $openedAt = $this->clock->now()->getTimestamp();
        $this->store->save('api', new CircuitBreakerStateDTO(
            FailureStateDTO::STATE_OPEN,
            [1, 2, 3],
            $openedAt,
            $openedAt,
            0,
            [],
        ));
        $this->clock->setNow(new \DateTimeImmutable('@' . ($openedAt + 300)));
        $probeStartedAt = $this->clock->now()->getTimestamp();

        self::assertFalse($this->circuitBreaker->attemptRecoveryProbe('api', function () use ($probeStartedAt): bool {
            $this->clock->setNow(new \DateTimeImmutable('@' . ($probeStartedAt + 23)));
            throw new BackendFailureException('health unavailable');
        }));

        $state = $this->store->load('api');
        self::assertNotNull($state);
        self::assertSame($probeStartedAt + 23, $state->openSince);
        $probeCalls = 0;
        $this->clock->setNow(new \DateTimeImmutable('@' . ($state->openSince + 299)));
        self::assertFalse($this->circuitBreaker->attemptRecoveryProbe('api', function () use (&$probeCalls): bool {
            $probeCalls++;

            return true;
        }));
        self::assertSame(0, $probeCalls);

        $this->clock->setNow(new \DateTimeImmutable('@' . ($state->openSince + 300)));
        self::assertFalse($this->circuitBreaker->attemptRecoveryProbe('api', function () use (&$probeCalls): bool {
            $probeCalls++;

            return true;
        }));
        self::assertSame(1, $probeCalls);
        $recovered = $this->store->load('api');
        self::assertNotNull($recovered);
        self::assertSame(FailureStateDTO::STATE_HALF_OPEN, $recovered->status);
    }

    public function testOpenProbeFailureRestartsOpenWithoutReEntry(): void
    {
        $openedAt = $this->clock->now()->getTimestamp();
        $this->store->save('api', new CircuitBreakerStateDTO(
            FailureStateDTO::STATE_OPEN,
            [1, 2, 3],
            $openedAt,
            $openedAt,
            0,
            [],
        ));

        $this->clock->setNow(new \DateTimeImmutable('@' . ($openedAt + 300)));
        self::assertFalse($this->circuitBreaker->attemptRecoveryProbe('api', static fn(): bool => false));

        $state = $this->store->load('api');
        self::assertNotNull($state);
        self::assertSame(FailureStateDTO::STATE_OPEN, $state->status);
        self::assertSame($openedAt + 300, $state->openSince);
        self::assertSame([], $state->reEntries);
        self::assertSame([], $this->signalTypes());
    }

    public function testUnknownProbeThrowablePropagatesWithoutCircuitMutation(): void
    {
        $openedAt = $this->clock->now()->getTimestamp();
        $this->store->save('api', new CircuitBreakerStateDTO(
            FailureStateDTO::STATE_OPEN,
            [1, 2, 3],
            $openedAt,
            $openedAt,
            0,
            [],
        ));
        $this->clock->setNow(new \DateTimeImmutable('@' . ($openedAt + 300)));

        $this->expectException(\RuntimeException::class);
        try {
            $this->circuitBreaker->attemptRecoveryProbe('api', static function (): bool {
                throw new \RuntimeException('unknown health failure');
            });
        } finally {
            $state = $this->store->load('api');
            self::assertNotNull($state);
            self::assertSame($openedAt, $state->openSince);
            self::assertSame([], $this->signalTypes());
        }
    }

    public function testProbeTypeErrorPropagatesWithoutCircuitMutation(): void
    {
        $openedAt = $this->clock->now()->getTimestamp();
        $this->store->save('api', new CircuitBreakerStateDTO(
            FailureStateDTO::STATE_OPEN,
            [1, 2, 3],
            $openedAt,
            $openedAt,
            0,
            [],
        ));
        $this->clock->setNow(new \DateTimeImmutable('@' . ($openedAt + 300)));

        $this->expectException(\TypeError::class);
        try {
            $this->circuitBreaker->attemptRecoveryProbe('api', static function (): bool {
                throw new \TypeError('programming failure');
            });
        } finally {
            $state = $this->store->load('api');
            self::assertNotNull($state);
            self::assertSame($openedAt, $state->openSince);
            self::assertSame([], $this->signalTypes());
        }
    }

    public function testHalfOpenFailureUsesCompletionTimestampAndStartsOneFreshOpenEpoch(): void
    {
        $openedAt = $this->clock->now()->getTimestamp();
        $this->store->save('api', new CircuitBreakerStateDTO(
            FailureStateDTO::STATE_HALF_OPEN,
            [1, 2, 3],
            $openedAt,
            $openedAt,
            $openedAt,
            [],
        ));
        $this->clock->setNow(new \DateTimeImmutable('@' . ($openedAt + 120)));
        $probeStartedAt = $this->clock->now()->getTimestamp();

        self::assertFalse($this->circuitBreaker->attemptRecoveryProbe('api', function () use ($probeStartedAt): bool {
            $this->clock->setNow(new \DateTimeImmutable('@' . ($probeStartedAt + 19)));

            return false;
        }));

        $state = $this->store->load('api');
        self::assertNotNull($state);
        self::assertSame(FailureStateDTO::STATE_OPEN, $state->status);
        self::assertSame($probeStartedAt + 19, $state->openSince);
        self::assertSame(0, $state->lastSuccess);
        self::assertSame([$probeStartedAt + 19], $state->reEntries);
        self::assertSame([FailureSignalDTO::TYPE_CB_OPENED], $this->signalTypes());

        $signals = $this->signalTypes();
        $reEntries = $state->reEntries;
        $this->clock->setNow(new \DateTimeImmutable('@' . ($state->openSince + 1)));
        self::assertFalse($this->circuitBreaker->attemptRecoveryProbe('api', static fn(): bool => true));
        self::assertSame($reEntries, $this->store->load('api')?->reEntries);
        self::assertSame($signals, $this->signalTypes());

        $probeCalls = 0;
        $this->clock->setNow(new \DateTimeImmutable('@' . ($state->openSince + 299)));
        self::assertFalse($this->circuitBreaker->attemptRecoveryProbe('api', function () use (&$probeCalls): bool {
            $probeCalls++;

            return true;
        }));
        self::assertSame(0, $probeCalls);

        $this->clock->setNow(new \DateTimeImmutable('@' . ($state->openSince + 300)));
        self::assertFalse($this->circuitBreaker->attemptRecoveryProbe('api', function () use (&$probeCalls): bool {
            $probeCalls++;

            return true;
        }));
        self::assertSame(1, $probeCalls);
        /** @var CircuitBreakerStateDTO $recovered */
        $recovered = $this->store->load('api');
        self::assertSame(FailureStateDTO::STATE_HALF_OPEN, $recovered->status);
    }

    #[DataProvider('guardedStates')]
    public function testCircuitBreakerGuardBlocksRecoveryForEveryPersistedState(string $status): void
    {
        $now = $this->clock->now()->getTimestamp();
        $this->store->save('api', new CircuitBreakerStateDTO(
            $status,
            $status === FailureStateDTO::STATE_OPEN ? [1, 2, 3] : [],
            0,
            $status === FailureStateDTO::STATE_OPEN ? $now - 300 : 0,
            $status === FailureStateDTO::STATE_HALF_OPEN ? $now - 120 : 0,
            [],
            $now + 600,
        ));
        $before = $this->store->load('api');
        $saveCount = $this->store->saveCount();
        $probeCalls = 0;

        self::assertFalse($this->circuitBreaker->attemptRecoveryProbe('api', function () use (&$probeCalls): bool {
            $probeCalls++;

            return true;
        }));

        self::assertSame(0, $probeCalls);
        self::assertSame(0, $this->store->probeAcquisitionCount());
        self::assertSame($saveCount, $this->store->saveCount());
        self::assertSame($before, $this->store->load('api'));
        self::assertSame([], $this->signalTypes());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function guardedStates(): iterable
    {
        yield 'CLOSED' => [FailureStateDTO::STATE_CLOSED];
        yield 'OPEN' => [FailureStateDTO::STATE_OPEN];
        yield 'HALF_OPEN' => [FailureStateDTO::STATE_HALF_OPEN];
    }

    public function testActiveGuardPrecedesMissingProbeCapability(): void
    {
        $now = $this->clock->now()->getTimestamp();
        $store = new BaseOnlyCircuitBreakerStore();
        $store->save('api', new CircuitBreakerStateDTO(
            FailureStateDTO::STATE_CLOSED,
            [],
            0,
            0,
            0,
            [],
            $now + 600,
        ));
        $before = $store->load('api');
        $probeCalls = 0;
        $circuitBreaker = new CircuitBreaker($store, $this->emitter, $this->clock);

        self::assertFalse($circuitBreaker->attemptRecoveryProbe('api', function () use (&$probeCalls): bool {
            $probeCalls++;

            return true;
        }));

        self::assertSame(0, $probeCalls);
        self::assertSame($before, $store->load('api'));
    }

    public function testReportSuccessCannotRecoverOpenOrHalfOpen(): void
    {
        $now = $this->clock->now()->getTimestamp();
        $this->store->save('api', new CircuitBreakerStateDTO(
            FailureStateDTO::STATE_OPEN,
            [1, 2, 3],
            $now,
            $now,
            0,
            [$now],
        ));

        $this->circuitBreaker->reportSuccess('api');
        self::assertSame(FailureStateDTO::STATE_OPEN, $this->circuitBreaker->getState('api')->state);

        $this->store->save('api', new CircuitBreakerStateDTO(
            FailureStateDTO::STATE_HALF_OPEN,
            [1, 2, 3],
            $now,
            $now,
            $now,
            [$now],
        ));
        $this->circuitBreaker->reportSuccess('api');

        self::assertSame(FailureStateDTO::STATE_HALF_OPEN, $this->circuitBreaker->getState('api')->state);
    }

    public function testMissingProbeCapabilityFailsOnlyWhenRecoveryIsEligible(): void
    {
        $baseStore = new BaseOnlyCircuitBreakerStore();
        $baseStore->save('api', new CircuitBreakerStateDTO(
            FailureStateDTO::STATE_OPEN,
            [],
            0,
            $this->clock->now()->getTimestamp(),
            0,
            [],
        ));
        $circuitBreaker = new CircuitBreaker($baseStore, $this->emitter, $this->clock);
        $before = $baseStore->load('api');
        $probeCalls = 0;

        self::assertFalse($circuitBreaker->attemptRecoveryProbe('api', function () use (&$probeCalls): bool {
            $probeCalls++;

            return false;
        }));

        $this->clock->setNow(new \DateTimeImmutable('@' . ($this->clock->now()->getTimestamp() + 300)));
        $this->expectException(RateLimiterException::class);
        try {
            $circuitBreaker->attemptRecoveryProbe('api', function () use (&$probeCalls): bool {
                $probeCalls++;

                return true;
            });
        } finally {
            self::assertSame(0, $probeCalls);
            self::assertSame($before, $baseStore->load('api'));
        }
    }

    public function testEngineShortCircuitsBeforeDeviceResolutionAndResumesAfterRecovery(): void
    {
        $store = new TrackingRateLimitStore($this->clock);
        $resolver = new TrackingDeviceIdentityResolver(new FingerprintHasher('test_secret'));
        $engine = $this->createEngine($store, $resolver);
        $openedAt = $this->clock->now()->getTimestamp();
        $this->store->save('api_heavy_protection', new CircuitBreakerStateDTO(
            FailureStateDTO::STATE_OPEN,
            [1, 2, 3],
            $openedAt,
            $openedAt,
            0,
            [$openedAt],
        ));

        $this->clock->setNow(new \DateTimeImmutable('@' . ($openedAt + 300)));
        $first = $engine->limit(
            new RateLimitContextDTO('198.51.100.50', 'Mozilla/5.0', 'api-account'),
            RateLimitCommand::checkOnly('api_heavy_protection'),
        );

        self::assertSame('DEGRADED_MODE', $first->failureMode);
        self::assertSame(1, $store->healthCalls);
        self::assertSame(0, $resolver->resolveCalls);

        $this->clock->setNow(new \DateTimeImmutable('@' . ($openedAt + 420)));
        $second = $engine->limit(
            new RateLimitContextDTO('198.51.100.50', 'Mozilla/5.0', 'api-account'),
            RateLimitCommand::checkOnly('api_heavy_protection'),
        );

        self::assertSame('NORMAL', $second->failureMode);
        self::assertSame(2, $store->healthCalls);
        self::assertSame(1, $resolver->resolveCalls);
        self::assertSame(1, count(array_filter(
            $this->emitter->getEmitted(),
            static fn(FailureSignalDTO $signal): bool => $signal->type === FailureSignalDTO::TYPE_CB_RECOVERED,
        )));
    }

    public function testSubsequentOpenApiRequestsDoNotTouchNormalBackend(): void
    {
        $store = new TrackingRateLimitStore($this->clock);
        $store->healthy = false;
        $resolver = new TrackingDeviceIdentityResolver(new FingerprintHasher('test_secret'));
        $engine = $this->createEngine($store, $resolver);
        $openedAt = $this->clock->now()->getTimestamp();
        $this->store->save('api_heavy_protection', new CircuitBreakerStateDTO(
            FailureStateDTO::STATE_OPEN,
            [1, 2, 3],
            $openedAt,
            $openedAt,
            0,
            [$openedAt],
        ));

        $context = new RateLimitContextDTO('198.51.100.52', 'Mozilla/5.0', 'api-open-account');
        $request = RateLimitCommand::checkOnly('api_heavy_protection');

        $this->clock->setNow(new \DateTimeImmutable('@' . ($openedAt + 300)));
        $first = $engine->limit($context, $request);
        self::assertSame('DEGRADED_MODE', $first->failureMode);
        self::assertSame(1, $store->healthCalls);
        self::assertSame(0, $resolver->resolveCalls);

        $this->clock->setNow(new \DateTimeImmutable('@' . ($openedAt + 301)));
        $second = $engine->limit($context, $request);
        self::assertSame('DEGRADED_MODE', $second->failureMode);
        self::assertSame(1, $store->healthCalls);
        self::assertSame(0, $resolver->resolveCalls);
    }

    public function testFailureModeResolverMatrix(): void
    {
        $now = $this->clock->now()->getTimestamp();
        $resolver = new FailureModeResolver();
        /** @var list<array{string, BlockPolicyInterface, string, int, string}> $cases */
        $cases = [
            ['guarded-closed', new ApiHeavyProtectionPolicy(), FailureStateDTO::STATE_CLOSED, $now + 600, 'FAIL_CLOSED'],
            ['guarded-open', new ApiHeavyProtectionPolicy(), FailureStateDTO::STATE_OPEN, $now + 600, 'FAIL_CLOSED'],
            ['guarded-half-open', new ApiHeavyProtectionPolicy(), FailureStateDTO::STATE_HALF_OPEN, $now + 600, 'FAIL_CLOSED'],
            ['open-no-guard', new ApiHeavyProtectionPolicy(), FailureStateDTO::STATE_OPEN, 0, 'DEGRADED_MODE'],
            ['half-open-no-guard', new ApiHeavyProtectionPolicy(), FailureStateDTO::STATE_HALF_OPEN, 0, 'DEGRADED_MODE'],
            ['closed-fail-open', new ApiHeavyProtectionPolicy(), FailureStateDTO::STATE_CLOSED, 0, 'FAIL_OPEN'],
            ['closed-fail-closed', new LoginProtectionPolicy(), FailureStateDTO::STATE_CLOSED, 0, 'FAIL_CLOSED'],
        ];

        foreach ($cases as [$label, $policy, $status, $failClosedUntil, $expected]) {
            $this->store->save($policy->getName(), new CircuitBreakerStateDTO(
                $status,
                $status === FailureStateDTO::STATE_OPEN ? [1, 2, 3] : [],
                0,
                $status === FailureStateDTO::STATE_OPEN ? $now : 0,
                $status === FailureStateDTO::STATE_HALF_OPEN ? $now : 0,
                [],
                $failClosedUntil,
            ));

            self::assertSame(
                $expected,
                $resolver->resolve($policy, $this->circuitBreaker),
                $label,
            );
        }
    }

    public function testReEntryWindowPrunesOldEntriesWithoutFalseGuardActivation(): void
    {
        $now = $this->clock->now()->getTimestamp();
        $this->store->save('api', new CircuitBreakerStateDTO(
            FailureStateDTO::STATE_HALF_OPEN,
            [1, 2, 3],
            $now,
            $now,
            $now - 120,
            [$now - 1801, $now - 1800],
        ));

        self::assertFalse($this->circuitBreaker->attemptRecoveryProbe('api', static fn(): bool => false));

        $state = $this->store->load('api');
        self::assertNotNull($state);
        self::assertSame(FailureStateDTO::STATE_OPEN, $state->status);
        self::assertSame([$now - 1800, $now], $state->reEntries);
        self::assertFalse($this->circuitBreaker->isReEntryGuardViolated('api'));
        self::assertSame([], array_filter(
            $this->signalTypes(),
            static fn(string $type): bool => $type === FailureSignalDTO::TYPE_CB_RE_ENTRY_VIOLATION,
        ));
    }

    public function testGuardIsAuthoritativeAndRetryAfterCountsDown(): void
    {
        $this->tripAndOpen();
        $this->completeHealthyIntervalAndFailProbe();
        $this->completeHealthyIntervalAndFailProbe(17);
        $thirdReEntry = $this->completeHealthyIntervalAndFailProbe(23);

        $state = $this->store->load('api');
        self::assertNotNull($state);
        self::assertSame(FailureStateDTO::STATE_OPEN, $state->status);
        self::assertSame($thirdReEntry['transitionAt'] + 600, $state->failClosedUntil);
        self::assertTrue($this->circuitBreaker->isReEntryGuardViolated('api'));
        self::assertSame(600, $this->circuitBreaker->getReEntryGuardRemaining('api'));
        self::assertCount(1, array_filter(
            $this->signalTypes(),
            static fn(string $type): bool => $type === FailureSignalDTO::TYPE_CB_RE_ENTRY_VIOLATION,
        ));

        $saveCount = $this->store->saveCount();
        $leaseCount = $this->store->probeAcquisitionCount();
        $signals = $this->signalTypes();
        $probeCalls = 0;
        self::assertFalse($this->circuitBreaker->attemptRecoveryProbe('api', function () use (&$probeCalls): bool {
            $probeCalls++;

            return true;
        }));
        self::assertFalse($this->circuitBreaker->attemptRecoveryProbe('api', function () use (&$probeCalls): bool {
            $probeCalls++;

            return true;
        }));
        self::assertSame(0, $probeCalls);
        self::assertSame($saveCount, $this->store->saveCount());
        self::assertSame($leaseCount, $this->store->probeAcquisitionCount());
        self::assertSame($signals, $this->signalTypes());

        $this->clock->setNow(new \DateTimeImmutable('@' . ($this->clock->now()->getTimestamp() + 540)));
        self::assertSame(60, $this->circuitBreaker->getReEntryGuardRemaining('api'));
        $this->circuitBreaker->reportSuccess('api');
        self::assertSame(60, $this->circuitBreaker->getReEntryGuardRemaining('api'));
    }

    public function testOpenRecoveryEligibilityReturnsAfterGuardExpires(): void
    {
        $now = $this->clock->now()->getTimestamp();
        $this->store->save('api', new CircuitBreakerStateDTO(
            FailureStateDTO::STATE_OPEN,
            [1, 2, 3],
            $now,
            $now,
            0,
            [$now],
            $now + 600,
        ));

        $probeCalls = 0;
        self::assertFalse($this->circuitBreaker->attemptRecoveryProbe('api', function () use (&$probeCalls): bool {
            $probeCalls++;

            return true;
        }));
        self::assertSame(0, $probeCalls);
        self::assertSame(0, $this->store->probeAcquisitionCount());

        $this->clock->setNow(new \DateTimeImmutable('@' . ($now + 600)));
        self::assertFalse($this->circuitBreaker->attemptRecoveryProbe('api', function () use (&$probeCalls): bool {
            $probeCalls++;

            return true;
        }));
        self::assertSame(1, $probeCalls);
        self::assertSame(FailureStateDTO::STATE_HALF_OPEN, $this->store->load('api')?->status);
    }

    public function testEngineGuardPreflightSkipsProbeDeviceAndBackendAndUsesRemainingRetryAfter(): void
    {
        $store = new TrackingRateLimitStore($this->clock);
        $resolver = new TrackingDeviceIdentityResolver(new FingerprintHasher('test_secret'));
        $engine = $this->createEngine($store, $resolver);
        $now = $this->clock->now()->getTimestamp();
        $this->store->save('api_heavy_protection', new CircuitBreakerStateDTO(
            FailureStateDTO::STATE_CLOSED,
            [],
            0,
            0,
            0,
            [],
            $now + 600,
        ));

        $request = RateLimitCommand::checkOnly('api_heavy_protection');
        $context = new RateLimitContextDTO('198.51.100.51', 'Mozilla/5.0', 'guarded-account');
        $first = $engine->limit($context, $request);

        self::assertSame('FAIL_CLOSED', $first->failureMode);
        self::assertSame(600, $first->retryAfter);
        self::assertSame(0, $store->healthCalls);
        self::assertSame(0, $resolver->resolveCalls);

        $this->clock->setNow(new \DateTimeImmutable('@' . ($now + 540)));
        $second = $engine->limit($context, $request);
        self::assertSame(60, $second->retryAfter);
        self::assertSame(0, $store->healthCalls);
        self::assertSame(0, $resolver->resolveCalls);
    }

    /**
     * @return list<string>
     */
    private function signalTypes(): array
    {
        return array_values(array_map(
            static fn(FailureSignalDTO $signal): string => $signal->type,
            $this->emitter->getEmitted(),
        ));
    }

    private function tripAndOpen(): void
    {
        $this->circuitBreaker->reportFailure('api');
        $this->circuitBreaker->reportFailure('api');
        $this->circuitBreaker->reportFailure('api');
    }

    /**
     * @return array{probeStartedAt:int, transitionAt:int}
     */
    private function completeHealthyIntervalAndFailProbe(int $failureProbeDelay = 0): array
    {
        $now = $this->clock->now()->getTimestamp();
        $this->clock->setNow(new \DateTimeImmutable('@' . ($now + 300)));
        self::assertFalse($this->circuitBreaker->attemptRecoveryProbe('api', static fn(): bool => true));

        $now = $this->clock->now()->getTimestamp();
        $this->clock->setNow(new \DateTimeImmutable('@' . ($now + 120)));
        $probeStartedAt = $this->clock->now()->getTimestamp();
        self::assertFalse($this->circuitBreaker->attemptRecoveryProbe('api', function () use ($failureProbeDelay, $probeStartedAt): bool {
            if ($failureProbeDelay > 0) {
                $this->clock->setNow(new \DateTimeImmutable('@' . ($probeStartedAt + $failureProbeDelay)));
            }

            return false;
        }));

        return [
            'probeStartedAt' => $probeStartedAt,
            'transitionAt' => $this->clock->now()->getTimestamp(),
        ];
    }

    private function createEngine(
        TrackingRateLimitStore $store,
        TrackingDeviceIdentityResolver $resolver,
    ): RateLimiterEngine {
        $correlationStore = new NullCorrelationStore();
        $pipeline = new EvaluationPipeline(
            $store,
            $correlationStore,
            new DecayCalculator($this->clock),
            'test_secret',
            'prod',
            $this->clock,
            $this->clock,
            null,
            null,
        );

        return new RateLimiterEngine(
            $resolver,
            $pipeline,
            $this->circuitBreaker,
            new FailureModeResolver(),
            $this->emitter,
            $this->clock,
            [new ApiHeavyProtectionPolicy()],
        );
    }

    #[Group('php32')]
    public function testMemoryOnlyProbeLeaseRefusesUnrepresentableExpiryWithoutCallingProbe(): void
    {
        $now = PHP_INT_MAX - 60;
        $initial = new CircuitBreakerStateDTO(
            FailureStateDTO::STATE_HALF_OPEN,
            [1, 2, 3],
            $now - 300,
            $now - 300,
            $now - 120,
            [],
            0,
        );
        $this->store->save('api', $initial);
        $saveCount = $this->store->saveCount();
        $this->clock->setNow(new \DateTimeImmutable('@' . $now));
        $probeCalls = 0;

        try {
            $this->circuitBreaker->attemptRecoveryProbeInMemory('api', function () use (&$probeCalls): bool {
                $probeCalls++;

                return true;
            });
            self::fail('Expected RateLimiterException for unrepresentable local probe lease expiry.');
        } catch (\Throwable $exception) {
            self::assertSame(RateLimiterException::class, $exception::class);
        }

        self::assertSame(0, $probeCalls);
        self::assertSame(0, $this->store->probeAcquisitionCount());
        self::assertSame($saveCount, $this->store->saveCount());
        self::assertSame([], $this->signalTypes());
        self::assertSame($initial, $this->store->load('api'));
    }

    #[Group('php32')]
    public function testEmergencyStateProbeLeaseRefusesUnrepresentableExpiryWithoutRecordingLeaseOrCallingProbe(): void
    {
        $tripAt = PHP_INT_MAX - 480;
        $this->clock->setNow(new \DateTimeImmutable('@' . $tripAt));
        $this->store->available = false;
        $this->circuitBreaker->reportFailure('api');
        $this->circuitBreaker->reportFailure('api');
        $this->circuitBreaker->reportFailure('api');
        self::assertSame(FailureStateDTO::STATE_OPEN, $this->circuitBreaker->getState('api')->state);
        self::assertSame([FailureSignalDTO::TYPE_CB_OPENED], $this->signalTypes());

        $unrepresentableNow = PHP_INT_MAX - 60;
        $this->clock->setNow(new \DateTimeImmutable('@' . $unrepresentableNow));
        $probeCalls = 0;

        try {
            $this->circuitBreaker->attemptRecoveryProbe('api', function () use (&$probeCalls): bool {
                $probeCalls++;

                return true;
            });
            self::fail('Expected RateLimiterException for unrepresentable emergency probe lease expiry.');
        } catch (\Throwable $exception) {
            self::assertSame(RateLimiterException::class, $exception::class);
        }

        self::assertSame(0, $probeCalls);
        self::assertSame(FailureStateDTO::STATE_OPEN, $this->circuitBreaker->getState('api')->state);
        self::assertSame([FailureSignalDTO::TYPE_CB_OPENED], $this->signalTypes());

        // Store remains unavailable so loadState() returns emergency state without persistent-load lease cleanup:
        // a representable eligible probe at PHP_INT_MAX - 120 succeeds, proving no invalid lease was recorded.
        $this->clock->setNow(new \DateTimeImmutable('@' . (PHP_INT_MAX - 120)));
        self::assertFalse($this->circuitBreaker->attemptRecoveryProbe('api', function () use (&$probeCalls): bool {
            $probeCalls++;

            return true;
        }));
        self::assertSame(1, $probeCalls);
        self::assertSame(FailureStateDTO::STATE_HALF_OPEN, $this->circuitBreaker->getState('api')->state);
    }

    #[Group('php32')]
    public function testTypedLeaseFailureFallbackRefusesUnrepresentableLocalExpiryWithoutCallingProbe(): void
    {
        $now = PHP_INT_MAX - 60;
        $initial = new CircuitBreakerStateDTO(
            FailureStateDTO::STATE_HALF_OPEN,
            [1, 2, 3],
            $now - 300,
            $now - 300,
            $now - 120,
            [],
            0,
        );
        $leaseFailingStore = new LeaseFailingCircuitBreakerStore($initial);
        $breaker = new CircuitBreaker($leaseFailingStore, $this->emitter, $this->clock);
        $this->clock->setNow(new \DateTimeImmutable('@' . $now));
        $probeCalls = 0;

        try {
            $breaker->attemptRecoveryProbe('api', function () use (&$probeCalls): bool {
                $probeCalls++;

                return true;
            });
            self::fail('Expected RateLimiterException for unrepresentable fallback local probe lease expiry.');
        } catch (\Throwable $exception) {
            self::assertSame(RateLimiterException::class, $exception::class);
        }

        self::assertSame(1, $leaseFailingStore->leaseAttempts);
        self::assertSame(0, $probeCalls);
        self::assertSame(0, $leaseFailingStore->saves);
        self::assertSame([], $this->signalTypes());
        self::assertSame($initial, $leaseFailingStore->load('api'));
    }

    #[Group('php32')]
    public function testLocalLeaseExactBoundarySucceedsAndActiveLeaseSuppressesEligibleOverflowingProbe(): void
    {
        // Trip emergency OPEN at PHP_INT_MAX - 420 so OPEN remains eligible (>= 300s) at all timestamps >= PHP_INT_MAX - 120,
        // and store stays unavailable so loadState() never clears emergencyProbeLeases via a persistent read.
        $tripAt = PHP_INT_MAX - 420;
        $this->clock->setNow(new \DateTimeImmutable('@' . $tripAt));
        $this->store->available = false;
        $this->circuitBreaker->reportFailure('api');
        $this->circuitBreaker->reportFailure('api');
        $this->circuitBreaker->reportFailure('api');

        $exactBoundaryNow = PHP_INT_MAX - 120;
        $this->clock->setNow(new \DateTimeImmutable('@' . $exactBoundaryNow));
        $probeCalls = 0;

        // Exact representable boundary: now + 120 === PHP_INT_MAX.
        // Probe throws a non-backend RuntimeException so the lease (expiresAt === PHP_INT_MAX) stays active
        // while OPEN state keeps openSince === PHP_INT_MAX - 420 (eligible at PHP_INT_MAX - 1 and PHP_INT_MAX).
        try {
            $this->circuitBreaker->attemptRecoveryProbe('api', function () use (&$probeCalls): bool {
                $probeCalls++;

                throw new \RuntimeException('Simulated non-backend probe abort.');
            });
            self::fail('Expected RuntimeException from probe callback.');
        } catch (\RuntimeException) {
            // Expected: lease was acquired at exact boundary before callback aborted.
        }
        self::assertSame(1, $probeCalls);
        self::assertSame(FailureStateDTO::STATE_OPEN, $this->circuitBreaker->getState('api')->state);

        // At PHP_INT_MAX - 1, OPEN is eligible (elapsed = 419 >= 300), and active local lease (PHP_INT_MAX > now)
        // suppresses acquisition before overflow arithmetic is ever needed.
        $this->clock->setNow(new \DateTimeImmutable('@' . (PHP_INT_MAX - 1)));
        self::assertFalse($this->circuitBreaker->attemptRecoveryProbe('api', function () use (&$probeCalls): bool {
            $probeCalls++;

            return true;
        }));
        self::assertSame(1, $probeCalls);

        // At exact expiry (now === PHP_INT_MAX), OPEN is eligible (elapsed = 420 >= 300), lease is expired
        // (PHP_INT_MAX > PHP_INT_MAX is false), and recalculation is refused explicitly before calling probe.
        $this->clock->setNow(new \DateTimeImmutable('@' . PHP_INT_MAX));
        try {
            $this->circuitBreaker->attemptRecoveryProbe('api', function () use (&$probeCalls): bool {
                $probeCalls++;

                return true;
            });
            self::fail('Expected RateLimiterException once exact-boundary lease expires at PHP_INT_MAX.');
        } catch (\Throwable $exception) {
            self::assertSame(RateLimiterException::class, $exception::class);
        }
        self::assertSame(1, $probeCalls);
    }

    #[Group('php32')]
    public function testGuardActivationRefusesUnrepresentableExpiryBeforeEmittingSignalsOrSavingState(): void
    {
        $now = PHP_INT_MAX - 300;
        $initial = new CircuitBreakerStateDTO(
            FailureStateDTO::STATE_HALF_OPEN,
            [1, 2, 3],
            $now - 400,
            $now - 400,
            $now - 120,
            [$now - 200, $now - 100],
            0,
        );
        $this->store->save('api', $initial);
        $saveCount = $this->store->saveCount();
        $this->clock->setNow(new \DateTimeImmutable('@' . $now));

        $this->circuitBreaker->holdSignals();
        try {
            $this->circuitBreaker->attemptRecoveryProbe('api', static fn(): bool => false);
            self::fail('Expected RateLimiterException for unrepresentable fail-closed guard expiry.');
        } catch (\Throwable $exception) {
            self::assertSame(RateLimiterException::class, $exception::class);
        } finally {
            $this->circuitBreaker->releaseSignals(true);
        }

        // Probe lease at PHP_INT_MAX - 300 was representable and acquired, but no invalid state or guard signal was saved/emitted.
        self::assertSame(1, $this->store->probeAcquisitionCount());
        self::assertSame($saveCount, $this->store->saveCount());
        self::assertSame([], $this->signalTypes());
        self::assertSame($initial, $this->store->load('api'));
        self::assertFalse($this->circuitBreaker->isReEntryGuardViolated('api'));
    }

    #[Group('php32')]
    public function testGuardExactRepresentableBoundaryAndNonActivatingPathsNearIntMax(): void
    {
        // Exact representable guard boundary: now = PHP_INT_MAX - 600 => failClosedUntil = PHP_INT_MAX.
        $exactNow = PHP_INT_MAX - 600;
        $this->store->save('exact_guard', new CircuitBreakerStateDTO(
            FailureStateDTO::STATE_HALF_OPEN,
            [1, 2, 3],
            $exactNow - 400,
            $exactNow - 400,
            $exactNow - 120,
            [$exactNow - 200, $exactNow - 100],
            0,
        ));
        $this->clock->setNow(new \DateTimeImmutable('@' . $exactNow));

        self::assertFalse($this->circuitBreaker->attemptRecoveryProbe('exact_guard', static fn(): bool => false));

        $saved = $this->store->load('exact_guard');
        self::assertNotNull($saved);
        self::assertSame(FailureStateDTO::STATE_OPEN, $saved->status);
        self::assertSame(PHP_INT_MAX, $saved->failClosedUntil);
        self::assertTrue($this->circuitBreaker->isReEntryGuardViolated('exact_guard'));
        self::assertSame(600, $this->circuitBreaker->getReEntryGuardRemaining('exact_guard'));
        self::assertSame(
            [FailureSignalDTO::TYPE_CB_OPENED, FailureSignalDTO::TYPE_CB_RE_ENTRY_VIOLATION],
            $this->signalTypes(),
        );

        // Non-activating 2nd re-entry at PHP_INT_MAX - 300 does not require guard arithmetic and succeeds.
        $nonActivatingNow = PHP_INT_MAX - 300;
        $this->store->save('second_reentry', new CircuitBreakerStateDTO(
            FailureStateDTO::STATE_HALF_OPEN,
            [1, 2, 3],
            $nonActivatingNow - 400,
            $nonActivatingNow - 400,
            $nonActivatingNow - 120,
            [$nonActivatingNow - 100],
            0,
        ));
        $this->clock->setNow(new \DateTimeImmutable('@' . $nonActivatingNow));

        self::assertFalse($this->circuitBreaker->attemptRecoveryProbe('second_reentry', static fn(): bool => false));
        $secondState = $this->store->load('second_reentry');
        self::assertNotNull($secondState);
        self::assertSame(FailureStateDTO::STATE_OPEN, $secondState->status);
        self::assertSame(0, $secondState->failClosedUntil);

        // CLOSED fast path and guard precedence over CLOSED work near PHP_INT_MAX without probing.
        $nearMaxNow = PHP_INT_MAX - 10;
        $this->clock->setNow(new \DateTimeImmutable('@' . $nearMaxNow));
        $probeCalls = 0;

        self::assertTrue($this->circuitBreaker->attemptRecoveryProbe('closed_unguarded', function () use (&$probeCalls): bool {
            $probeCalls++;

            return true;
        }));
        self::assertSame(0, $probeCalls);

        $this->store->save('closed_guarded', new CircuitBreakerStateDTO(
            FailureStateDTO::STATE_CLOSED,
            [],
            0,
            0,
            0,
            [],
            PHP_INT_MAX,
        ));
        self::assertFalse($this->circuitBreaker->attemptRecoveryProbe('closed_guarded', function () use (&$probeCalls): bool {
            $probeCalls++;

            return true;
        }));
        self::assertSame(0, $probeCalls);
    }

    #[Group('php32')]
    public function testInMemoryCircuitBreakerStoreRefusesUnrepresentableProbeLeaseExpiry(): void
    {
        try {
            $this->store->acquireProbeLease('overflow', PHP_INT_MAX - 60, 120);
            self::fail('Expected RateLimiterException for unrepresentable InMemoryCircuitBreakerStore lease expiry.');
        } catch (\Throwable $exception) {
            self::assertSame(RateLimiterException::class, $exception::class);
        }

        self::assertNull($this->store->probeLeaseExpiresAt('overflow'));
        self::assertSame(0, $this->store->probeAcquisitionCount());

        self::assertTrue($this->store->acquireProbeLease('exact', PHP_INT_MAX - 120, 120));
        self::assertSame(PHP_INT_MAX, $this->store->probeLeaseExpiresAt('exact'));
        self::assertFalse($this->store->acquireProbeLease('exact', PHP_INT_MAX - 1, 120));
        self::assertSame(1, $this->store->probeAcquisitionCount());
    }
}

final class LeaseFailingCircuitBreakerStore implements \Maatify\RateLimiter\Repository\CircuitBreakerProbeStoreInterface
{
    public int $leaseAttempts = 0;

    public int $saves = 0;

    public function __construct(private CircuitBreakerStateDTO $state) {}

    public function load(string $policyName): CircuitBreakerStateDTO
    {
        return $this->state;
    }

    public function save(string $policyName, CircuitBreakerStateDTO $state): void
    {
        $this->saves++;
        $this->state = $state;
    }

    public function acquireProbeLease(string $policyName, int $now, int $leaseSeconds): bool
    {
        $this->leaseAttempts++;

        throw new BackendFailureException('Simulated probe lease persistence failure.');
    }
}

final class TrackingRateLimitStore extends InMemoryRateLimitStore
{
    public int $healthCalls = 0;

    public bool $healthy = true;

    public function isHealthy(): bool
    {
        $this->healthCalls++;

        return $this->healthy;
    }
}

final class TrackingDeviceIdentityResolver extends DeviceIdentityResolver
{
    public int $resolveCalls = 0;

    public function resolve(RateLimitContextDTO $context): \Maatify\RateLimiter\DTO\DeviceIdentityDTO
    {
        $this->resolveCalls++;

        return parent::resolve($context);
    }
}

final class BaseOnlyCircuitBreakerStore implements CircuitBreakerStoreInterface
{
    /** @var array<string, CircuitBreakerStateDTO> */
    private array $states = [];

    public function load(string $policyName): ?CircuitBreakerStateDTO
    {
        return $this->states[$policyName] ?? null;
    }

    public function save(string $policyName, CircuitBreakerStateDTO $state): void
    {
        $this->states[$policyName] = $state;
    }
}
