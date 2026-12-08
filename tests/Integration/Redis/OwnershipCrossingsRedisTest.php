<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Tests\Integration\Redis;

use Fiber;
use Maatify\RateLimiter\Builder\RateLimiterBuilder;
use Maatify\RateLimiter\Command\RateLimitCommand;
use Maatify\RateLimiter\Config\FixedWindowThrottlePolicy;
use Maatify\RateLimiter\Config\LoginProtectionPolicy;
use Maatify\RateLimiter\Config\RateLimiterConfig;
use Maatify\RateLimiter\DTO\DeviceIdentityDTO;
use Maatify\RateLimiter\DTO\RateLimitContextDTO;
use Maatify\RateLimiter\DTO\RateLimitOperationalSnapshotDTO;
use Maatify\RateLimiter\DTO\PolicyThresholdsDTO;
use Maatify\RateLimiter\DTO\ScoreDeltasDTO;
use Maatify\RateLimiter\Exception\RateLimiterException;
use Maatify\RateLimiter\Repository\Redis\CallableRedisCommandExecutor;
use Maatify\RateLimiter\Repository\Redis\RedisFullCapabilityStore;
use Maatify\RateLimiter\Service\AntiEquilibriumGate;
use Maatify\RateLimiter\Service\BudgetTracker;
use Maatify\RateLimiter\Service\CircuitBreaker;
use Maatify\RateLimiter\Service\DecayCalculator;
use Maatify\RateLimiter\Service\DeviceIdentityResolver;
use Maatify\RateLimiter\Service\EphemeralBucket;
use Maatify\RateLimiter\Service\EvaluationPipeline;
use Maatify\RateLimiter\Service\FailureModeResolver;
use Maatify\RateLimiter\Service\FixedWindowSimpleRateLimiter;
use Maatify\RateLimiter\Service\RateLimitOperationalReader;
use Maatify\RateLimiter\Service\RateLimiterEngine;
use Maatify\RateLimiter\Service\DeviceIdentityResolverInterface;
use Maatify\RateLimiter\Service\FingerprintHasher;
use Maatify\RateLimiter\Service\OwnershipRegistry;
use Maatify\RateLimiter\Tests\Support\Clock\FixedClock;
use Maatify\RateLimiter\Tests\Support\FailureSignal\RecordingFailureSignalEmitter;
use Maatify\RateLimiter\Tests\Support\Ownership\BindingProbe;
use Maatify\RateLimiter\Tests\Support\Ownership\BuiltDuringBuild;
use Maatify\RateLimiter\Tests\Support\Ownership\CrossingProbe;
use Maatify\RateLimiter\Tests\Support\Ownership\ProbeClock;
use Maatify\RateLimiter\Tests\Support\Ownership\ReentrantSimplePolicy;
use Maatify\RateLimiter\Tests\Support\Ownership\StubContextProvider;
use Maatify\RateLimiter\Tests\Support\Redis\RespRedisCommandExecutor;
use Maatify\SharedCommon\Contracts\ClockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * #260 (DEC-041), the corrections of the review of `c9eb4dd5` (F266-10..14): Host crossings that were not marked (policy getters, the
 * store's own clock before its guard, the readers' clock and device resolver), the failed reader build that left a provider binding, and
 * the inventory that trusted a method name. Every refusal is identified by the class name as a string so that the same file runs against
 * the reviewed source, where each of these re-entries was accepted and reached the executor (a PING), and fails for that reason.
 */
#[Group('integration')]
#[Group('fiber-ownership-260')]
#[Group('php32')]
final class OwnershipCrossingsRedisTest extends TestCase
{
    private const REFUSAL = 'Maatify\\RateLimiter\\Exception\\OverlappingRequestException';

    private string $host;

    private int $port;

    /** @var list<array<mixed>> every command that reached an executor of this test */
    private array $commands = [];

    protected function setUp(): void
    {
        $host = getenv('REDIS_INTEGRATION_HOST');
        $port = getenv('REDIS_INTEGRATION_PORT');
        if ($host === false || $port === false) {
            self::markTestSkipped('Real Redis integration orchestration is required for this suite.');
        }
        $this->host = $host;
        $this->port = (int) $port;
        (new RespRedisCommandExecutor($host, $this->port))->execute(['FLUSHDB']);
        $this->commands = [];
    }

    private function store(?ClockInterface $clock = null, ?\Closure $before = null): RedisFullCapabilityStore
    {
        $connection = new RespRedisCommandExecutor($this->host, $this->port);

        return new RedisFullCapabilityStore(new CallableRedisCommandExecutor(function (array $command) use ($connection, $before): mixed {
            $this->commands[] = $command;
            if ($before !== null) {
                $before($command);
            }

            return $connection->execute($command);
        }), 'crossing-260', $clock);
    }

    private function pings(): int
    {
        return count(array_filter($this->commands, static fn(array $command): bool => ($command[0] ?? null) === 'PING'));
    }

    private function config(): RateLimiterConfig
    {
        return new RateLimiterConfig('test_secret', 'test_fp', 'prod');
    }

    private function builder(RedisFullCapabilityStore $store, ?ClockInterface $clock = null): RateLimiterBuilder
    {
        return RateLimiterBuilder::fromFullCapabilityStore($this->config(), $store, new RecordingFailureSignalEmitter())->withClock($clock ?? new FixedClock('@1000000'));
    }

    private function refusalOf(callable $call): ?string
    {
        try {
            $call();
        } catch (\Throwable $caught) {
            return $caught::class;
        }

        return null;
    }

    // ---- F266-10: policy callbacks are Host code ---------------------------------------------------------------------------------------

    public function testASimpleThrottlePolicyThatReentersTheStoreIsRefusedBeforeTheExecutorAndTheOrdinaryPolicyRuns(): void
    {
        $store = $this->store();
        $policy = new ReentrantSimplePolicy();
        $runtime = $this->builder($store)->withSimpleThrottlePolicy($policy)->build();

        self::assertTrue($runtime->consume('api', 'control')->allowed, 'an ordinary policy is consumed');
        $this->commands = [];

        $policy->reenter = static fn() => $store->isHealthy();
        self::assertSame(self::REFUSAL, $this->refusalOf(fn() => $runtime->consume('api', 'subject')));
        self::assertSame(0, $this->pings(), 'the re-entrant health check never reached the executor');
        self::assertFalse(OwnershipRegistry::isOccupied($store), 'the refused call released everything');

        $policy->reenter = null;
        self::assertTrue($runtime->consume('api', 'again')->allowed, 'the runtime serves the next call');
    }

    public function testAScorePolicyThatReentersTheStoreFromAGetterIsRefusedBeforeTheExecutor(): void
    {
        $probe = new CrossingProbe();
        $policy = new class ($probe) extends LoginProtectionPolicy {
            public function __construct(private readonly CrossingProbe $probe) {}

            public function getScoreDeltas(): ScoreDeltasDTO
            {
                $this->probe->fire();

                return parent::getScoreDeltas();
            }
        };
        $store = $this->store();
        $probe->store = $store;
        $runtime = $this->builder($store)->withPolicy($policy)->build();
        $context = new RateLimitContextDTO(ip: '198.51.100.7', ua: 'crossing-260', accountId: 'acct-a');

        $runtime->limit($context, RateLimitCommand::checkOnly('login_protection'));
        $this->commands = [];

        $probe->armed = true;
        self::assertSame(self::REFUSAL, $this->refusalOf(fn() => $runtime->limit($context, RateLimitCommand::recordFailure('login_protection'))));
        self::assertSame(0, $this->pings(), 'the policy getter never reached the executor through the library');
        self::assertFalse(OwnershipRegistry::isOccupied($store));

        $probe->armed = false;
        $runtime->limit($context, RateLimitCommand::checkOnly('login_protection'));
        self::assertGreaterThan(0, count($this->commands), 'the runtime serves the next call');
    }

    public function testAScorePolicyThresholdGetterReadByThePipelineCannotReenterTheStore(): void
    {
        $probe = new CrossingProbe();
        $policy = new class ($probe) extends LoginProtectionPolicy {
            public function __construct(private readonly CrossingProbe $probe) {}

            public function getScoreThresholds(): PolicyThresholdsDTO
            {
                $this->probe->fire();

                return parent::getScoreThresholds();
            }
        };
        $store = $this->store();
        $probe->store = $store;
        $runtime = $this->builder($store)->withPolicy($policy)->build();
        $context = new RateLimitContextDTO(ip: '198.51.100.7', ua: 'crossing-260', accountId: 'acct-a');

        $runtime->limit($context, RateLimitCommand::checkOnly('login_protection'));
        $this->commands = [];

        $probe->armed = true;
        self::assertSame(self::REFUSAL, $this->refusalOf(fn() => $runtime->limit($context, RateLimitCommand::recordFailure('login_protection'))));
        self::assertSame(0, $this->pings(), 'the pipeline getter never reached the executor through the library');
        self::assertFalse(OwnershipRegistry::isOccupied($store));
    }

    // ---- F266-11: the store's own clock is read under its guard -------------------------------------------------------------------------

    public function testAnIncrementOverAnOwnedStoreIsRefusedBeforeItsClockIsRead(): void
    {
        $probe = new CrossingProbe();
        $store = $this->store(new ProbeClock($probe), static function () use ($probe): void {
            $probe->suspendHere();
        });
        $fiber = new Fiber(fn() => \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, 'held')->get('held'));
        $probe->suspendIn = $fiber;
        $fiber->start();
        self::assertFalse($fiber->isTerminated());

        $before = $probe->reads;
        $other = new Fiber(fn() => \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, 'k')->increment('k', 60));
        $outcome = null;
        try {
            $other->start();
        } catch (\Throwable $caught) {
            $outcome = $caught::class;
        }

        self::assertSame(self::REFUSAL, $outcome);
        self::assertSame($before, $probe->reads, 'the refused call read the Host clock zero times');
        $probe->suspendIn = null;
        $fiber->resume();
        self::assertTrue($fiber->isTerminated());
    }

    public function testACallIsRefusedWhileAnotherIsSuspendedInsideTheStoresOwnClock(): void
    {
        $probe = new CrossingProbe();
        $store = $this->store(new ProbeClock($probe));
        $a = new Fiber(fn() => \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, 'k')->increment('k', 60));
        $probe->suspendIn = $a;
        $a->start();
        self::assertFalse($a->isTerminated(), 'call A is suspended inside the store clock');

        $outcome = null;
        $b = new Fiber(fn() => $store->isHealthy());
        try {
            $b->start();
        } catch (\Throwable $caught) {
            $outcome = $caught::class;
        }

        self::assertSame(self::REFUSAL, $outcome, 'the store was owned from before its clock was read');
        self::assertSame(0, $this->pings());
        $probe->suspendIn = null;
        $a->resume();
        self::assertTrue($a->isTerminated());
        self::assertFalse(OwnershipRegistry::isOccupied($store));
    }

    public function testTheStoreClockOfTheSecondsAndOfTheMillisecondsPathsCannotReenterTheStore(): void
    {
        $probe = new CrossingProbe();
        $store = $this->store(new ProbeClock($probe));
        $probe->store = $store;
        \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, 'control')->increment('control', 60);

        $probe->armed = true;
        $this->commands = [];
        self::assertSame(self::REFUSAL, $this->refusalOf(fn() => \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, 'k')->increment('k', 60)), 'seconds path');
        self::assertSame(self::REFUSAL, $this->refusalOf(fn() => $store->addDistinctAcrossRotation('a', 'b', 'c', 'm1', 'm0', 60)), 'milliseconds path');
        self::assertSame(0, $this->pings());
        self::assertSame([], $this->commands, 'no command was sent by either refused call');

        $probe->armed = false;
        self::assertSame(2, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, 'control')->increment('control', 60), 'the store serves the next call with its own clock authority');
        self::assertFalse(OwnershipRegistry::isOccupied($store));
    }

    // ---- F266-12: the readers' clock and device resolver --------------------------------------------------------------------------------

    public function testTheSimpleReaderClockCannotReenterTheStoreAndAnOrdinaryReadStaysReadOnly(): void
    {
        $probe = new CrossingProbe();
        $store = $this->store();
        $probe->store = $store;
        $reader = $this->builder($store, new ProbeClock($probe))->withSimpleThrottlePolicy(new FixedWindowThrottlePolicy('api', 5, 60))->buildOperationalReader();

        $snapshot = $reader->readSimpleThrottle('api', 'subject');
        self::assertSame(0, $snapshot->count);
        $writes = array_filter($this->commands, static fn(array $command): bool => ! in_array($command[0] ?? null, ['PING', 'EVAL', 'EVALSHA'], true));
        self::assertSame([], array_values($writes), 'an ordinary read sends no write command');

        $probe->armed = true;
        $this->commands = [];
        self::assertSame(self::REFUSAL, $this->refusalOf(fn() => $reader->readSimpleThrottle('api', 'subject')));
        self::assertSame(0, $this->pings(), 'the clock never reached the executor through the library');
        self::assertFalse(OwnershipRegistry::isOccupied($store));
    }

    public function testTheScoreReaderDeviceResolverCannotReenterTheStore(): void
    {
        $probe = new CrossingProbe();
        $resolver = new class (new DeviceIdentityResolver(new FingerprintHasher('test_fp')), $probe) implements DeviceIdentityResolverInterface {
            public function __construct(private readonly DeviceIdentityResolver $inner, private readonly CrossingProbe $probe) {}

            public function resolve(RateLimitContextDTO $context): DeviceIdentityDTO
            {
                $this->probe->fire();

                return $this->inner->resolve($context);
            }
        };
        $store = $this->store();
        $probe->store = $store;
        $reader = $this->builder($store)->withDeviceIdentityResolver($resolver)->buildOperationalReader();
        $context = new RateLimitContextDTO(ip: '198.51.100.7', ua: 'crossing-260', accountId: 'acct-a');

        $reader->readScorePolicy($context, 'login_protection');

        $probe->armed = true;
        $this->commands = [];
        self::assertSame(self::REFUSAL, $this->refusalOf(fn() => $reader->readScorePolicy($context, 'login_protection')));
        self::assertSame(0, $this->pings());
        self::assertFalse(OwnershipRegistry::isOccupied($store));
    }

    // ---- F266-13: a failed reader build leaves no binding of its own ---------------------------------------------------------------------

    public function testAFailedReaderBuildBindsNothingAndAnExistingBindingIsKept(): void
    {
        $p = new StubContextProvider(static fn() => 1);
        $q = new StubContextProvider(static fn() => 2);
        $failing = new ReentrantSimplePolicy('broken', 0);

        $store = $this->store();
        self::assertSame('unbound', OwnershipRegistry::domainKind($store));
        try {
            $this->builder($store)->withExecutionContextProvider($p)->withSimpleThrottlePolicy($failing)->buildOperationalReader();
            self::fail('the reader build must fail on the policy of limit 0');
        } catch (RateLimiterException) {
        }
        self::assertSame('unbound', OwnershipRegistry::domainKind($store), 'the failed build left nothing bound');

        $reader = $this->builder($store)->withExecutionContextProvider($q)->withSimpleThrottlePolicy(new FixedWindowThrottlePolicy('api', 5, 60))->buildOperationalReader();
        self::assertSame(0, $reader->readSimpleThrottle('api', 's')->count, 'a later valid build in another domain succeeds');
        self::assertSame('provider', OwnershipRegistry::domainKind($store));

        // A binding that existed before the failing build stays exactly as it was.
        $bound = $this->store();
        OwnershipRegistry::bindAll([$bound], $p);
        try {
            $this->builder($bound)->withExecutionContextProvider($p)->withSimpleThrottlePolicy($failing)->buildOperationalReader();
            self::fail('the reader build must fail');
        } catch (RateLimiterException) {
        }
        self::assertSame('provider', OwnershipRegistry::domainKind($bound), 'the previous binding is unchanged');
    }

    // ---- F266-15: a build that fails never takes the binding of a runtime built meanwhile from Host code -----------------------------------

    /** @return array<string, array{bool}> */
    public static function buildPaths(): array
    {
        return ['build()' => [false], 'buildOperationalReader()' => [true]];
    }

    #[DataProvider('buildPaths')]
    public function testAFailedBuildLeavesTheBindingOfARuntimeBuiltMeanwhileFromHostCode(bool $reader): void
    {
        $p = new StubContextProvider(static fn() => 1);
        $store = $this->store();
        $held = new BuiltDuringBuild();
        $failing = new ReentrantSimplePolicy('broken', 0);
        $failing->reenter = function () use ($held, $store, $p, $reader, $failing): void {
            $failing->reenter = null;
            $other = $this->builder($store)->withExecutionContextProvider($p)->withSimpleThrottlePolicy(new FixedWindowThrottlePolicy('b', 5, 60));
            if ($reader) {
                $held->reader = $other->buildOperationalReader();
                $held->reader->readSimpleThrottle('b', 'first');
            } else {
                $held->runtime = $other->build();
                $held->runtime->consume('b', 'first');
            }
        };

        try {
            $first = $this->builder($store)->withExecutionContextProvider($p)->withSimpleThrottlePolicy($failing);
            $reader ? $first->buildOperationalReader() : $first->build();
            self::fail('the first build must fail on the policy of limit 0');
        } catch (RateLimiterException) {
        }

        self::assertSame('provider', OwnershipRegistry::domainKind($store), 'the binding the built runtime stands on is kept');
        $this->commands = [];
        if ($reader) {
            self::assertNotNull($held->reader, 'the Host code built a reader during the first build');
            self::assertSame(0, $held->reader->readSimpleThrottle('b', 'after')->count, 'the reader built meanwhile is valid after the failure');
        } else {
            self::assertNotNull($held->runtime, 'the Host code built a runtime during the first build');
            self::assertTrue($held->runtime->consume('b', 'after')->allowed, 'the runtime built meanwhile is valid after the failure');
        }
        self::assertGreaterThan(0, count($this->commands), 'it reached the executor');
    }

    // ---- F266-17: the lifetime of a binding and the rollback of a failed build --------------------------------------------------------

    #[DataProvider('buildPaths')]
    public function testAFailedBuildLeavesTheBindingOfAnEntryBuiltDirectlyFromHostCode(bool $reader): void
    {
        $p = new StubContextProvider(static fn() => 1);
        $store = $this->store();
        $held = new BuiltDuringBuild();
        $failing = new ReentrantSimplePolicy('broken', 0);
        $failing->reenter = function () use ($held, $store, $failing): void {
            $failing->reenter = null;
            // Not the Builder: an entry class built by hand over the same store, from inside the getter.
            $held->direct = new FixedWindowSimpleRateLimiter([new FixedWindowThrottlePolicy('b', 5, 60)], $store, new FixedClock('@1000000'), 'secret', 'prod');
            self::assertTrue($held->direct->consume('b', 'first')->allowed, 'the entry built directly inherits the provider and reaches the executor');
        };

        try {
            $first = $this->builder($store)->withExecutionContextProvider($p)->withSimpleThrottlePolicy($failing);
            $reader ? $first->buildOperationalReader() : $first->build();
            self::fail('the first build must fail on the policy of limit 0');
        } catch (RateLimiterException) {
        }

        self::assertNotNull($held->direct);
        self::assertSame('provider', OwnershipRegistry::domainKind($store), 'the entry built directly stands on the binding');
        $this->commands = [];
        self::assertTrue($held->direct->consume('b', 'after')->allowed, 'it is still valid after the first build failed');
        self::assertGreaterThan(0, count($this->commands), 'it reached the executor');
    }

    #[DataProvider('buildPaths')]
    public function testAFailedReplacementOfAVacatedBindingRestoresTheVacatedStateAndALaterBuildSucceeds(bool $reader): void
    {
        $store = $this->store();
        (function () use ($store): void {
            $first = new StubContextProvider(static fn() => 1);
            $this->builder($store)->withExecutionContextProvider($first)->build();
            self::assertSame('provider', OwnershipRegistry::domainKind($store));
        })();
        gc_collect_cycles();
        self::assertSame('vacated', OwnershipRegistry::domainKind($store), 'the first graph and its provider are gone');

        $q = new StubContextProvider(static fn() => 2); // stays alive at the Host
        try {
            $second = $this->builder($store)->withExecutionContextProvider($q)->withSimpleThrottlePolicy(new ReentrantSimplePolicy('broken', 0));
            $reader ? $second->buildOperationalReader() : $second->build();
            self::fail('the build over the vacated binding must fail on the policy of limit 0');
        } catch (RateLimiterException) {
        }

        self::assertSame('vacated', OwnershipRegistry::domainKind($store), 'the failed replacement is undone, the provider that is alive at the Host does not keep the store');
        $this->commands = [];
        try {
            $store->isHealthy();
            self::fail('a direct call on the vacated binding is rejected');
        } catch (RateLimiterException $failure) {
            self::assertStringContainsString('gone', $failure->getMessage());
        }
        self::assertSame([], $this->commands, 'the rejected direct call sent nothing');

        $third = new StubContextProvider(static fn() => 3);
        $runtime = $this->builder($store)->withExecutionContextProvider($third)->withSimpleThrottlePolicy(new FixedWindowThrottlePolicy('c', 5, 60))->build();
        self::assertTrue($runtime->consume('c', 'ok')->allowed, 'a sound build with another provider succeeds on the vacated store');
        self::assertSame('provider', OwnershipRegistry::domainKind($store));
    }

    #[DataProvider('buildPaths')]
    public function testAnActiveDirectCallKeepsItsDomainUntilItsReleaseThenTheOverdueRollbackHappens(bool $reader): void
    {
        $p = new StubContextProvider(static fn() => 1);
        $store = $this->store();
        $held = new BuiltDuringBuild();
        $failing = new ReentrantSimplePolicy('broken', 0);
        $failing->reenter = function () use ($held, $store, $failing): void {
            $failing->reenter = null;
            $held->fiber = new Fiber(fn() => $store->transactRequest(static function (): int {
                Fiber::suspend('inside the direct transaction');

                return 1;
            }));
            $held->fiber->start();
        };

        try {
            $first = $this->builder($store)->withExecutionContextProvider($p)->withSimpleThrottlePolicy($failing);
            $reader ? $first->buildOperationalReader() : $first->build();
            self::fail('the first build must fail on the policy of limit 0');
        } catch (RateLimiterException) {
        }

        self::assertNotNull($held->fiber);
        self::assertFalse($held->fiber->isTerminated(), 'the direct call is still active when the build fails');
        self::assertSame('provider', OwnershipRegistry::domainKind($store), 'the active call keeps its domain until its release');
        self::assertTrue(OwnershipRegistry::isOccupied($store));

        $held->fiber->resume();
        self::assertTrue($held->fiber->isTerminated());
        self::assertFalse(OwnershipRegistry::isOccupied($store));
        self::assertSame('unbound', OwnershipRegistry::domainKind($store), 'the overdue rollback happens at the last release');

        $q = new StubContextProvider(static fn() => 2);
        $runtime = $this->builder($store)->withExecutionContextProvider($q)->withSimpleThrottlePolicy(new FixedWindowThrottlePolicy('c', 5, 60))->build();
        self::assertTrue($runtime->consume('c', 'ok')->allowed, 'a later build with another provider succeeds');
    }

    // ---- F266-18: the build state follows the build, not the process ---------------------------------------------------------------

    #[DataProvider('buildPaths')]
    public function testABuildSuspendedInAFiberNeverChangesTheRollbackOfAnIndependentBuild(bool $reader): void
    {
        $pa = new StubContextProvider(static fn() => 1);
        $q = new StubContextProvider(static fn() => 2);
        $storeA = $this->store();
        $storeB = $this->store();
        $suspendingPolicy = new ReentrantSimplePolicy('a', 5);
        $suspendingPolicy->reenter = static function () use ($suspendingPolicy): void {
            $suspendingPolicy->reenter = null;
            Fiber::suspend('inside a policy getter of a build');
        };
        $fiberA = new Fiber(function () use ($storeA, $pa, $suspendingPolicy, $reader): mixed {
            $a = $this->builder($storeA)->withExecutionContextProvider($pa)->withSimpleThrottlePolicy($suspendingPolicy);

            return $reader ? $a->buildOperationalReader() : $a->build();
        });
        $fiberA->start();
        self::assertFalse($fiberA->isTerminated(), 'build A is suspended inside its Host getter');

        // Build B, on the main stack, over a store and a provider of its own, fails at the policy of limit 0.
        try {
            $b = $this->builder($storeB)->withExecutionContextProvider($q)->withSimpleThrottlePolicy(new ReentrantSimplePolicy('broken', 0));
            $reader ? $b->buildOperationalReader() : $b->build();
            self::fail('build B must fail on the policy of limit 0');
        } catch (RateLimiterException) {
        }
        self::assertSame('unbound', OwnershipRegistry::domainKind($storeB), 'the failed independent build left nothing bound, whatever build A is doing');

        $other = new StubContextProvider(static fn() => 3);
        $ok = $this->builder($storeB)->withExecutionContextProvider($other)->withSimpleThrottlePolicy(new FixedWindowThrottlePolicy('c', 5, 60));
        $reader ? $ok->buildOperationalReader() : $ok->build();
        self::assertSame('provider', OwnershipRegistry::domainKind($storeB), 'a sound build with another provider succeeds');

        $fiberA->resume();
        self::assertTrue($fiberA->isTerminated(), 'build A resumes and completes');
        self::assertSame('provider', OwnershipRegistry::domainKind($storeA));
    }

    #[DataProvider('buildPaths')]
    public function testABuildStartedFromAGetterOfAnotherBuildOnTheSameStackKnowsItsOwnComponents(bool $reader): void
    {
        $pa = new StubContextProvider(static fn() => 1);
        $q = new StubContextProvider(static fn() => 2);
        $storeA = $this->store();
        $storeB = $this->store();
        $outcome = new BuiltDuringBuild();
        $nesting = new ReentrantSimplePolicy('a', 5);
        $nesting->reenter = function () use ($nesting, $storeB, $q, $reader, $outcome): void {
            $nesting->reenter = null;
            // The getter of build A builds, with the Builder, a graph of its own that fails.
            try {
                $b = $this->builder($storeB)->withExecutionContextProvider($q)->withSimpleThrottlePolicy(new ReentrantSimplePolicy('broken', 0));
                $reader ? $b->buildOperationalReader() : $b->build();
                self::fail('the nested build must fail');
            } catch (RateLimiterException) {
            }
            // The same stack builds a second graph that succeeds and works at once.
            $ok = $this->builder($storeB)->withExecutionContextProvider($q)->withSimpleThrottlePolicy(new FixedWindowThrottlePolicy('c', 5, 60));
            if ($reader) {
                $outcome->reader = $ok->buildOperationalReader();
                $outcome->reader->readSimpleThrottle('c', 'first');
            } else {
                $outcome->runtime = $ok->build();
                $outcome->runtime->consume('c', 'first');
            }
        };

        $a = $this->builder($storeA)->withExecutionContextProvider($pa)->withSimpleThrottlePolicy($nesting);
        $reader ? $a->buildOperationalReader() : $a->build();

        self::assertSame('provider', OwnershipRegistry::domainKind($storeA));
        self::assertSame('provider', OwnershipRegistry::domainKind($storeB), 'the nested graph that succeeded keeps its binding');
        $this->commands = [];
        if ($reader) {
            self::assertNotNull($outcome->reader);
            self::assertSame(0, $outcome->reader->readSimpleThrottle('c', 'after')->count);
        } else {
            self::assertNotNull($outcome->runtime);
            self::assertTrue($outcome->runtime->consume('c', 'after')->allowed);
        }
        self::assertGreaterThan(0, count($this->commands));
    }

    #[DataProvider('buildPaths')]
    public function testANestedFailedBuildOnTheSameStackLeavesItsStoreUnbound(bool $reader): void
    {
        $pa = new StubContextProvider(static fn() => 1);
        $q = new StubContextProvider(static fn() => 2);
        $storeA = $this->store();
        $storeB = $this->store();
        $kind = null;
        $nesting = new ReentrantSimplePolicy('a', 5);
        $nesting->reenter = function () use ($nesting, $storeB, $q, $reader, &$kind): void {
            $nesting->reenter = null;
            try {
                $b = $this->builder($storeB)->withExecutionContextProvider($q)->withSimpleThrottlePolicy(new ReentrantSimplePolicy('broken', 0));
                $reader ? $b->buildOperationalReader() : $b->build();
            } catch (RateLimiterException) {
            }
            $kind = OwnershipRegistry::domainKind($storeB);
        };

        $a = $this->builder($storeA)->withExecutionContextProvider($pa)->withSimpleThrottlePolicy($nesting);
        $reader ? $a->buildOperationalReader() : $a->build();

        self::assertSame('unbound', $kind, 'the nested failed build undid the binding of its own components while build A was still running');
        self::assertSame('unbound', OwnershipRegistry::domainKind($storeB));
    }

    // ---- F266-19: the registry keeps a bounded history -----------------------------------------------------------------------------

    public function testManySuccessiveGraphsOnOneStoreKeepABoundedNumberOfBindingRecords(): void
    {
        $store = $this->store();
        $weak = [];
        for ($i = 0; $i < 128; $i++) {
            (function () use ($store, &$weak): void {
                $provider = new StubContextProvider(static fn() => 1);
                $weak[] = \WeakReference::create($provider);
                $this->builder($store)->withExecutionContextProvider($provider)->withSimpleThrottlePolicy(new FixedWindowThrottlePolicy('c', 5, 60))->build();
            })();
            gc_collect_cycles();
        }

        self::assertSame(128, count(array_filter($weak, static fn(\WeakReference $reference): bool => $reference->get() === null)), 'every provider was collected');
        self::assertSame('vacated', OwnershipRegistry::domainKind($store));
        self::assertLessThanOrEqual(1, BindingProbe::records($store), 'one record, the current binding, is reachable from the store');
    }

    // ---- F266-20 follow-up: the lifetime of an adoption ----------------------------------------------------------------------------

    #[DataProvider('buildPaths')]
    public function testAGraphWhoseStoreCallbackPointsBackToItIsCollectedWithItsStoreProviderAndAdoptionRecords(bool $reader): void
    {
        $weak = [];
        gc_collect_cycles(); // garbage of earlier tests must not be collected inside the measurement
        $recordsBefore = BindingProbe::adoptionRecords();
        (function () use (&$weak, $reader, $recordsBefore): void {
            $holder = new BuiltDuringBuild();
            $provider = new StubContextProvider(static fn() => 1);
            // The callback that belongs to the store points back to the graph through the holder.
            $store = $this->store(null, static function () use ($holder): void {
                $holder->noop();
            });
            $builder = $this->builder($store)->withExecutionContextProvider($provider)->withSimpleThrottlePolicy(new FixedWindowThrottlePolicy('c', 5, 60));
            if ($reader) {
                $holder->reader = $builder->buildOperationalReader();
                $holder->reader->readSimpleThrottle('c', 'first');
                $weak['graph'] = \WeakReference::create($holder->reader);
            } else {
                $holder->runtime = $builder->build();
                $holder->runtime->consume('c', 'first');
                $weak['graph'] = \WeakReference::create($holder->runtime);
            }
            $weak['store'] = \WeakReference::create($store);
            $weak['provider'] = \WeakReference::create($provider);
            self::assertGreaterThan($recordsBefore, BindingProbe::adoptionRecords(), 'the graph recorded the adoptions of its entry classes');
        })();
        gc_collect_cycles();

        foreach ($weak as $name => $reference) {
            self::assertNull($reference->get(), "the $name was collected once the Host dropped its references");
        }
        self::assertSame($recordsBefore, BindingProbe::adoptionRecords(), 'the adoption records disappeared with their entry classes');
    }

    #[DataProvider('buildPaths')]
    public function testAnEntryBuiltFromAGetterThatDiedBeforeTheFailureHoldsNothingAnyMore(bool $reader): void
    {
        $p = new StubContextProvider(static fn() => 1);
        $q = new StubContextProvider(static fn() => 2); // alive at the Host
        $store = $this->store();
        $failing = new ReentrantSimplePolicy('broken', 0);
        $failing->reenter = function () use ($store, $failing): void {
            $failing->reenter = null;
            // An entry class built by hand from the getter, used for nothing and dropped before the build fails.
            (static function () use ($store): void {
                new FixedWindowSimpleRateLimiter([new FixedWindowThrottlePolicy('b', 5, 60)], $store, new FixedClock('@1000000'), 'secret', 'prod');
            })();
        };

        try {
            $first = $this->builder($store)->withExecutionContextProvider($p)->withSimpleThrottlePolicy($failing);
            $reader ? $first->buildOperationalReader() : $first->build();
            self::fail('the first build must fail on the policy of limit 0');
        } catch (RateLimiterException) {
        }

        self::assertSame('unbound', OwnershipRegistry::domainKind($store), 'nothing stands on the binding any more: the entry that did is gone');
        $ok = $this->builder($store)->withExecutionContextProvider($q)->withSimpleThrottlePolicy(new FixedWindowThrottlePolicy('c', 5, 60));
        $reader ? $ok->buildOperationalReader() : $ok->build();
        self::assertSame('provider', OwnershipRegistry::domainKind($store), 'a sound build with another provider succeeds');
    }

    // ---- F266-16: a hand-assembled engine over a raw Host clock -------------------------------------------------------------------------

    public function testAnEngineAssembledByHandCannotReenterTheStoreFromItsRawClock(): void
    {
        $probe = new CrossingProbe();
        $store = $this->store();
        $probe->store = $store;
        $clock = new ProbeClock($probe);
        $engine = $this->handAssembledEngine($store, $clock);
        $context = new RateLimitContextDTO(ip: '198.51.100.7', ua: 'crossing-260', accountId: 'acct-a');

        $control = $engine->limit($context, RateLimitCommand::checkOnly('login_protection'));
        self::assertNotSame('', $control->decision, 'a sound direct call is served');
        self::assertGreaterThan(0, $probe->reads, 'the raw clock was read');

        $probe->armed = true;
        $this->commands = [];
        self::assertSame(self::REFUSAL, $this->refusalOf(fn() => $engine->limit($context, RateLimitCommand::checkOnly('login_protection'))));
        self::assertSame(0, $this->pings(), 'the raw clock never reached the executor through the library');
        self::assertFalse(OwnershipRegistry::isOccupied($store));

        $probe->armed = false;
        $engine->limit($context, RateLimitCommand::checkOnly('login_protection'));
    }

    // ---- D66: failure-atomic composition rollback on destruction of a suspended Fiber ---------------------------------------------------

    #[DataProvider('buildPaths')]
    public function testAnAbandonedSuspendedFiberBuildRestoresUnboundStateAndAllowsAnotherProvider(bool $reader): void
    {
        $p = new StubContextProvider(static fn() => 1);
        $q = new StubContextProvider(static fn() => 2);
        $store = $this->store();
        self::assertSame('unbound', OwnershipRegistry::domainKind($store));

        $suspending = new ReentrantSimplePolicy('api', 5);
        $suspending->reenter = static function () use ($suspending): void {
            $suspending->reenter = null;
            Fiber::suspend('d66-unbound');
        };

        $fiber = new Fiber(function () use ($store, $p, $suspending, $reader): mixed {
            $builder = $this->builder($store)->withExecutionContextProvider($p)->withSimpleThrottlePolicy($suspending);

            return $reader ? $builder->buildOperationalReader() : $builder->build();
        });
        $suspended = $fiber->start();
        self::assertSame('d66-unbound', $suspended);
        self::assertTrue($fiber->isSuspended(), 'build suspended inside getLimit after bindGraph');
        self::assertSame('provider', OwnershipRegistry::domainKind($store), 'binding P is present while Fiber is suspended');

        // Abandon the suspended Fiber by dropping the last reference while P stays alive at the Host.
        $fiber = null;
        gc_collect_cycles();

        self::assertSame('unbound', OwnershipRegistry::domainKind($store), 'abandoned build restored exact unbound state while P remained alive');
        self::assertFalse(OwnershipRegistry::isOccupied($store));

        $this->commands = [];
        $next = $this->builder($store)->withExecutionContextProvider($q)->withSimpleThrottlePolicy(new FixedWindowThrottlePolicy('api', 5, 60));
        if ($reader) {
            $builtReader = $next->buildOperationalReader();
            self::assertSame(0, $builtReader->readSimpleThrottle('api', 'after')->count);
        } else {
            $builtRuntime = $next->build();
            self::assertTrue($builtRuntime->consume('api', 'after')->allowed);
        }
        self::assertGreaterThan(0, count($this->commands), 'Q built and exercised a real public operation');
        self::assertSame('provider', OwnershipRegistry::domainKind($store));
    }

    #[DataProvider('buildPaths')]
    public function testAnAbandonedSuspendedFiberBuildOverAVacatedBindingRestoresVacatedState(bool $reader): void
    {
        $store = $this->store();
        $firstWeak = null;
        (function () use ($store, &$firstWeak): void {
            $first = new StubContextProvider(static fn() => 1);
            $firstWeak = \WeakReference::create($first);
            $this->builder($store)->withExecutionContextProvider($first)->build();
            self::assertSame('provider', OwnershipRegistry::domainKind($store));
        })();
        gc_collect_cycles();

        self::assertInstanceOf(\WeakReference::class, $firstWeak);
        self::assertNull($firstWeak->get(), 'prior provider is gone');
        self::assertSame('vacated', OwnershipRegistry::domainKind($store));
        self::assertFalse(OwnershipRegistry::isOccupied($store), 'no active owner on vacated store');

        $p = new StubContextProvider(static fn() => 2); // stays alive at the Host
        $suspending = new ReentrantSimplePolicy('api', 5);
        $suspending->reenter = static function () use ($suspending): void {
            $suspending->reenter = null;
            Fiber::suspend('d66-vacated');
        };

        $fiber = new Fiber(function () use ($store, $p, $suspending, $reader): mixed {
            $builder = $this->builder($store)->withExecutionContextProvider($p)->withSimpleThrottlePolicy($suspending);

            return $reader ? $builder->buildOperationalReader() : $builder->build();
        });
        self::assertSame('d66-vacated', $fiber->start());
        self::assertTrue($fiber->isSuspended());
        self::assertSame('provider', OwnershipRegistry::domainKind($store));

        $fiber = null;
        gc_collect_cycles();

        self::assertSame('vacated', OwnershipRegistry::domainKind($store), 'abandoned replacement restored exact vacated state while P remained alive');
        self::assertFalse(OwnershipRegistry::isOccupied($store));

        $this->commands = [];
        try {
            $store->isHealthy();
            self::fail('direct call on restored vacated binding must be rejected');
        } catch (RateLimiterException $failure) {
            self::assertStringContainsString('gone', $failure->getMessage());
        }
        self::assertSame([], $this->commands, 'rejected direct call sent nothing');

        $q = new StubContextProvider(static fn() => 3);
        $next = $this->builder($store)->withExecutionContextProvider($q)->withSimpleThrottlePolicy(new FixedWindowThrottlePolicy('c', 5, 60));
        if ($reader) {
            $builtReader = $next->buildOperationalReader();
            self::assertSame(0, $builtReader->readSimpleThrottle('c', 'ok')->count);
        } else {
            $builtRuntime = $next->build();
            self::assertTrue($builtRuntime->consume('c', 'ok')->allowed);
        }
        self::assertGreaterThan(0, count($this->commands), 'Q built and exercised a real public operation on restored vacated store');
        self::assertSame('provider', OwnershipRegistry::domainKind($store));
    }

    #[DataProvider('buildPaths')]
    public function testASuccessfulResumedFiberBuildRetainsItsBindingAndServesOperations(bool $reader): void
    {
        $p = new StubContextProvider(static fn() => 1);
        $store = $this->store();
        $suspending = new ReentrantSimplePolicy('api', 5);
        $suspending->reenter = static function () use ($suspending): void {
            $suspending->reenter = null;
            Fiber::suspend('d66-resume');
        };

        $fiber = new Fiber(function () use ($store, $p, $suspending, $reader): mixed {
            $builder = $this->builder($store)->withExecutionContextProvider($p)->withSimpleThrottlePolicy($suspending);

            return $reader ? $builder->buildOperationalReader() : $builder->build();
        });
        self::assertSame('d66-resume', $fiber->start());
        self::assertTrue($fiber->isSuspended());
        self::assertSame('provider', OwnershipRegistry::domainKind($store));

        $fiber->resume();
        self::assertTrue($fiber->isTerminated());
        $result = $fiber->getReturn();
        self::assertSame('provider', OwnershipRegistry::domainKind($store), 'successful build retains its own binding');

        $this->commands = [];
        if ($reader) {
            self::assertInstanceOf(\Maatify\RateLimiter\Service\CompositeRateLimitOperationalReaderInterface::class, $result);
            self::assertSame(0, $result->readSimpleThrottle('api', 'ok')->count);
        } else {
            self::assertInstanceOf(\Maatify\RateLimiter\Service\CompositeRateLimiterRuntimeInterface::class, $result);
            self::assertTrue($result->consume('api', 'ok')->allowed);
        }
        self::assertGreaterThan(0, count($this->commands), 'resumed build serves real operations');
    }

    #[DataProvider('buildPaths')]
    public function testAnAbandonedSuspendedFiberBuildKeepsExistingBindingAndAliveEntriesBuiltDuringSuspension(bool $reader): void
    {
        $p = new StubContextProvider(static fn() => 1);
        $q = new StubContextProvider(static fn() => 2);

        // 1. Pre-existing binding is never removed by an abandoned build.
        $existingStore = $this->store();
        OwnershipRegistry::bindAll([$existingStore], $p);
        $suspendingExisting = new ReentrantSimplePolicy('api', 5);
        $suspendingExisting->reenter = static function () use ($suspendingExisting): void {
            $suspendingExisting->reenter = null;
            Fiber::suspend('d66-existing');
        };
        $fiberExisting = new Fiber(function () use ($existingStore, $p, $suspendingExisting, $reader): mixed {
            $builder = $this->builder($existingStore)->withExecutionContextProvider($p)->withSimpleThrottlePolicy($suspendingExisting);

            return $reader ? $builder->buildOperationalReader() : $builder->build();
        });
        self::assertSame('d66-existing', $fiberExisting->start());
        $fiberExisting = null;
        gc_collect_cycles();

        self::assertSame('provider', OwnershipRegistry::domainKind($existingStore), 'existing binding is preserved');
        try {
            $conflict = $this->builder($existingStore)->withExecutionContextProvider($q)->withSimpleThrottlePolicy(new FixedWindowThrottlePolicy('api', 5, 60));
            $reader ? $conflict->buildOperationalReader() : $conflict->build();
            self::fail('another provider must still be rejected on the preserved binding');
        } catch (RateLimiterException) {
        }

        // 2. Another graph built via Builder during suspension stays usable after abandonment.
        $graphStore = $this->store();
        $heldGraph = new BuiltDuringBuild();
        $suspendingGraph = new ReentrantSimplePolicy('api', 5);
        $suspendingGraph->reenter = function () use ($heldGraph, $graphStore, $p, $reader, $suspendingGraph): void {
            $suspendingGraph->reenter = null;
            $other = $this->builder($graphStore)->withExecutionContextProvider($p)->withSimpleThrottlePolicy(new FixedWindowThrottlePolicy('b', 5, 60));
            if ($reader) {
                $heldGraph->reader = $other->buildOperationalReader();
                $heldGraph->reader->readSimpleThrottle('b', 'first');
            } else {
                $heldGraph->runtime = $other->build();
                $heldGraph->runtime->consume('b', 'first');
            }
            Fiber::suspend('d66-other-graph');
        };
        $fiberGraph = new Fiber(function () use ($graphStore, $p, $suspendingGraph, $reader): mixed {
            $builder = $this->builder($graphStore)->withExecutionContextProvider($p)->withSimpleThrottlePolicy($suspendingGraph);

            return $reader ? $builder->buildOperationalReader() : $builder->build();
        });
        self::assertSame('d66-other-graph', $fiberGraph->start());
        $fiberGraph = null;
        gc_collect_cycles();

        self::assertSame('provider', OwnershipRegistry::domainKind($graphStore));
        $this->commands = [];
        if ($reader) {
            self::assertNotNull($heldGraph->reader);
            self::assertSame(0, $heldGraph->reader->readSimpleThrottle('b', 'after')->count);
        } else {
            self::assertNotNull($heldGraph->runtime);
            self::assertTrue($heldGraph->runtime->consume('b', 'after')->allowed);
        }
        self::assertGreaterThan(0, count($this->commands));

        // 3. A directly constructed entry sharing the same binding stays usable after abandonment.
        $directStore = $this->store();
        $heldDirect = new BuiltDuringBuild();
        $suspendingDirect = new ReentrantSimplePolicy('api', 5);
        $suspendingDirect->reenter = static function () use ($heldDirect, $directStore, $suspendingDirect): void {
            $suspendingDirect->reenter = null;
            $heldDirect->direct = new FixedWindowSimpleRateLimiter([new FixedWindowThrottlePolicy('b', 5, 60)], $directStore, new FixedClock('@1000000'), 'secret', 'prod');
            self::assertTrue($heldDirect->direct->consume('b', 'first')->allowed);
            Fiber::suspend('d66-direct-entry');
        };
        $fiberDirect = new Fiber(function () use ($directStore, $p, $suspendingDirect, $reader): mixed {
            $builder = $this->builder($directStore)->withExecutionContextProvider($p)->withSimpleThrottlePolicy($suspendingDirect);

            return $reader ? $builder->buildOperationalReader() : $builder->build();
        });
        self::assertSame('d66-direct-entry', $fiberDirect->start());
        $fiberDirect = null;
        gc_collect_cycles();

        self::assertNotNull($heldDirect->direct);
        self::assertSame('provider', OwnershipRegistry::domainKind($directStore));
        $this->commands = [];
        self::assertTrue($heldDirect->direct->consume('b', 'after')->allowed);
        self::assertGreaterThan(0, count($this->commands));
    }

    #[DataProvider('buildPaths')]
    public function testAnAbandonedSuspendedFiberBuildWithActiveDirectCallDefersRollbackUntilLastRelease(bool $reader): void
    {
        $p = new StubContextProvider(static fn() => 1);
        $q = new StubContextProvider(static fn() => 2);
        $store = $this->store();
        $held = new BuiltDuringBuild();
        $suspending = new ReentrantSimplePolicy('api', 5);
        $suspending->reenter = static function () use ($held, $store, $suspending): void {
            $suspending->reenter = null;
            $held->fiber = new Fiber(fn() => $store->transactRequest(static function (): int {
                Fiber::suspend('inside-direct-call');

                return 1;
            }));
            $held->fiber->start();
            Fiber::suspend('d66-active-direct');
        };

        $fiber = new Fiber(function () use ($store, $p, $suspending, $reader): mixed {
            $builder = $this->builder($store)->withExecutionContextProvider($p)->withSimpleThrottlePolicy($suspending);

            return $reader ? $builder->buildOperationalReader() : $builder->build();
        });
        self::assertSame('d66-active-direct', $fiber->start());
        $fiber = null;
        gc_collect_cycles();

        self::assertNotNull($held->fiber);
        self::assertFalse($held->fiber->isTerminated(), 'active direct call is still suspended');
        self::assertTrue(OwnershipRegistry::isOccupied($store));
        self::assertSame('provider', OwnershipRegistry::domainKind($store), 'active direct call keeps binding until its last release');

        $held->fiber->resume();
        self::assertTrue($held->fiber->isTerminated());
        self::assertFalse(OwnershipRegistry::isOccupied($store));
        self::assertSame('unbound', OwnershipRegistry::domainKind($store), 'overdue rollback restores unbound state at last release');

        $this->commands = [];
        $next = $this->builder($store)->withExecutionContextProvider($q)->withSimpleThrottlePolicy(new FixedWindowThrottlePolicy('c', 5, 60));
        if ($reader) {
            self::assertSame(0, $next->buildOperationalReader()->readSimpleThrottle('c', 'ok')->count);
        } else {
            self::assertTrue($next->build()->consume('c', 'ok')->allowed);
        }
        self::assertGreaterThan(0, count($this->commands));
    }

    // ---- D78: DecayCalculator HostClock crossing is owned by Operational Read -----------------------------------------------------------

    /** @return array<string, array{string}> */
    public static function operationalReaderAssemblyModes(): array
    {
        return [
            'builder default domain' => ['builder-default'],
            'builder custom provider domain' => ['builder-custom-provider'],
            'advanced hand-assembled default domain' => ['advanced-default'],
            'advanced hand-assembled inherited provider domain' => ['advanced-inherited-provider'],
        ];
    }

    #[DataProvider('operationalReaderAssemblyModes')]
    public function testOperationalReaderDecayCalculatorClockCannotReenterStoreWithPingOrMutation(string $mode): void
    {
        $useProvider = in_array($mode, ['builder-custom-provider', 'advanced-inherited-provider'], true);
        $provider = $useProvider ? new StubContextProvider(static fn() => 'ctx-d78') : null;
        $store = $this->store();
        $context = new RateLimitContextDTO(ip: '198.51.100.78', ua: 'crossing-d78', accountId: 'acct-d78');

        // Seed a positive persisted score at T0 through the supported runtime path.
        $seedBuilder = $this->builder($store, new FixedClock('@1000000'));
        if ($provider !== null) {
            $seedBuilder = $seedBuilder->withExecutionContextProvider($provider);
        }
        $seedRuntime = $seedBuilder->build();
        $seedRuntime->limit($context, RateLimitCommand::recordFailure('login_protection'));

        // Clock armed strictly inside DecayCalculator::consumeNow() (never on ordinary reader hostNow()).
        $commandsRef = &$this->commands;
        $clock = new class ($commandsRef) implements ClockInterface {
            public int $totalReads = 0;

            public int $calculatorReads = 0;

            public int $reachedAttempts = 0;

            public int $commandsBeforeAttempt = 0;

            public ?\Closure $armedAction = null;

            /**
             * @param list<array<mixed>> $commands
             */
            public function __construct(
                private array &$commands,
            ) {}

            public function now(): \DateTimeImmutable
            {
                $this->totalReads++;
                $insideDecayCalculator = false;
                foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 8) as $frame) {
                    if (($frame['class'] ?? null) === DecayCalculator::class && $frame['function'] === 'consumeNow') {
                        $insideDecayCalculator = true;
                        break;
                    }
                }
                if ($insideDecayCalculator) {
                    $this->calculatorReads++;
                    if ($this->armedAction !== null) {
                        $this->reachedAttempts++;
                        $this->commandsBeforeAttempt = count($this->commands);
                        ($this->armedAction)();
                    }
                }

                // 360 seconds after seeding = 2 whole IP decay intervals (180s each).
                return new \DateTimeImmutable('@1000360');
            }

            public function getTimezone(): \DateTimeZone
            {
                return new \DateTimeZone('UTC');
            }
        };

        $policy = new LoginProtectionPolicy();
        $read = match ($mode) {
            'builder-default' => (function () use ($store, $clock, $context): \Closure {
                $reader = $this->builder($store, $clock)->buildOperationalReader();

                return static fn(): RateLimitOperationalSnapshotDTO => $reader->readScorePolicy($context, 'login_protection');
            })(),
            'builder-custom-provider' => (function () use ($store, $clock, $provider, $context): \Closure {
                $reader = $this->builder($store, $clock)->withExecutionContextProvider($provider)->buildOperationalReader();

                return static fn(): RateLimitOperationalSnapshotDTO => $reader->readScorePolicy($context, 'login_protection');
            })(),
            'advanced-default', 'advanced-inherited-provider' => (function () use ($store, $clock, $context, $policy): \Closure {
                $calculator = new DecayCalculator($clock);
                $reader = new RateLimitOperationalReader(
                    new DeviceIdentityResolver(new FingerprintHasher('test_fp')),
                    $store,
                    $store,
                    $calculator,
                    $clock,
                    'test_secret',
                    'prod',
                );

                return static fn(): RateLimitOperationalSnapshotDTO => $reader->read($context, $policy);
            })(),
            default => throw new \InvalidArgumentException('Unsupported mode: ' . $mode),
        };

        self::assertSame($useProvider ? 'provider' : 'default', OwnershipRegistry::domainKind($store));

        // Disarmed baseline read: proves live raw persisted score and real decay via DecayCalculator::consumeNow().
        $this->commands = [];
        $baseline = $read();
        self::assertNotNull($baseline->scopes->k1->score, 'seeded IP score must exist in Redis');
        self::assertGreaterThan(0, $baseline->scopes->k1->score->value, 'seeded score must be positive');
        self::assertSame(
            max(0, $baseline->scopes->k1->score->value - 2),
            $baseline->scopes->k1->effectiveScore,
            'disarmed read observed actual elapsed decay from DecayCalculator',
        );
        self::assertGreaterThan(0, $clock->calculatorReads, 'DecayCalculator::consumeNow() was actually reached');
        $baselineTotalReads = $clock->totalReads;
        $baselineCalculatorReads = $clock->calculatorReads;

        // Snapshot raw Redis keys, values, and relative PTTLs before armed attempts.
        $raw = new RespRedisCommandExecutor($this->host, $this->port);
        $baselineRawState = $this->snapshotRawRedisState($raw);
        self::assertNotEmpty($baselineRawState, 'seeded Redis keys must be present');
        $isolatedKey = 'd78-isolated-score';
        $rawIsolatedKey = 'crossing-260:score:' . $isolatedKey;
        self::assertSame(0, $raw->execute(['EXISTS', $rawIsolatedKey]), 'disposable target key does not exist before attempts');

        // Armed Attempt 1: direct PING from DecayCalculator::consumeNow().
        $clock->reachedAttempts = 0;
        $clock->commandsBeforeAttempt = 0;
        $this->commands = [];
        $clock->armedAction = static fn() => $store->isHealthy();
        self::assertSame(self::REFUSAL, $this->refusalOf($read), 'direct PING from DecayCalculator clock must be refused');
        self::assertSame(1, $clock->reachedAttempts, 'armed detector reached DecayCalculator::consumeNow() once');
        self::assertSame([], array_slice($this->commands, $clock->commandsBeforeAttempt), 'zero nested executor commands before PING refusal');
        self::assertFalse(OwnershipRegistry::isOccupied($store), 'resources released after PING refusal');

        // Armed Attempt 2: direct score mutation ($store->set) from DecayCalculator::consumeNow().
        $clock->reachedAttempts = 0;
        $clock->commandsBeforeAttempt = 0;
        $this->commands = [];
        $clock->armedAction = static fn() => $store->set($isolatedKey, 99, 600);
        self::assertSame(self::REFUSAL, $this->refusalOf($read), 'direct score mutation from DecayCalculator clock must be refused');
        self::assertSame(1, $clock->reachedAttempts, 'armed detector reached DecayCalculator::consumeNow() once');
        self::assertSame([], array_slice($this->commands, $clock->commandsBeforeAttempt), 'zero nested executor commands before mutation refusal');
        self::assertFalse(OwnershipRegistry::isOccupied($store), 'resources released after mutation refusal');

        // Verify raw Redis state: zero write to disposable key, zero mutation or TTL refresh to seeded state.
        self::assertSame(0, $raw->execute(['EXISTS', $rawIsolatedKey]), 'refused mutation wrote nothing to disposable key');
        $afterRawState = $this->snapshotRawRedisState($raw);
        self::assertSame(array_keys($baselineRawState), array_keys($afterRawState), 'no keys added or removed');
        foreach ($baselineRawState as $redisKey => $beforeEntry) {
            $afterEntry = $afterRawState[$redisKey];
            self::assertSame($beforeEntry['type'], $afterEntry['type'], "key type unchanged for $redisKey");
            self::assertSame($beforeEntry['value'], $afterEntry['value'], "raw Redis value unchanged for $redisKey");
            if ($beforeEntry['pttl'] > 0) {
                self::assertGreaterThan(0, $afterEntry['pttl'], "TTL still active for $redisKey");
                self::assertLessThanOrEqual($beforeEntry['pttl'], $afterEntry['pttl'], "relative TTL was not refreshed for $redisKey");
            }
        }

        // Clean subsequent disarmed read retains exact pre-fix clock read count and observed score state.
        $clock->armedAction = null;
        $clock->totalReads = 0;
        $clock->calculatorReads = 0;
        $after = $read();
        self::assertSame($baseline->scopes->k1->score->value, $after->scopes->k1->score?->value);
        self::assertSame($baseline->scopes->k1->effectiveScore, $after->scopes->k1->effectiveScore);
        self::assertSame($baselineTotalReads, $clock->totalReads, 'ordinary read retains exact clock read count with no duplicate wrapper');
        self::assertSame($baselineCalculatorReads, $clock->calculatorReads);
        self::assertFalse(OwnershipRegistry::isOccupied($store));
    }

    /**
     * @return array<string, array{type: string, value: mixed, pttl: int}>
     */
    private function snapshotRawRedisState(RespRedisCommandExecutor $raw): array
    {
        $keys = $raw->execute(['KEYS', '*']);
        self::assertIsArray($keys);
        /** @var list<string> $sorted */
        $sorted = array_map(static fn(mixed $k): string => is_string($k) ? $k : '', $keys);
        sort($sorted);

        $state = [];
        foreach ($sorted as $key) {
            $type = $raw->execute(['TYPE', $key]);
            self::assertIsString($type);
            $value = match ($type) {
                'string' => $raw->execute(['GET', $key]),
                'hash' => $raw->execute(['HGETALL', $key]),
                'zset' => $raw->execute(['ZRANGE', $key, '0', '-1', 'WITHSCORES']),
                'set' => $raw->execute(['SMEMBERS', $key]),
                'list' => $raw->execute(['LRANGE', $key, '0', '-1']),
                default => null,
            };
            $pttl = $raw->execute(['PTTL', $key]);
            self::assertIsInt($pttl);
            $state[$key] = ['type' => $type, 'value' => $value, 'pttl' => $pttl];
        }

        return $state;
    }

    private function handAssembledEngine(RedisFullCapabilityStore $store, ClockInterface $clock): RateLimiterEngine
    {
        $budgetTracker = new BudgetTracker($store, $clock);
        $gate = new AntiEquilibriumGate($store, $clock);
        $decay = new DecayCalculator($clock);
        $bucket = new EphemeralBucket($store, $clock);
        $pipeline = new EvaluationPipeline($store, $store, $decay, 'test_secret', 'prod', $clock, $clock, $clock, $clock, null);

        return new RateLimiterEngine(
            new DeviceIdentityResolver(new FingerprintHasher('test_fp')),
            $pipeline,
            new CircuitBreaker($store, new RecordingFailureSignalEmitter(), $clock),
            new FailureModeResolver(),
            new RecordingFailureSignalEmitter(),
            $clock,
            [new LoginProtectionPolicy()],
        );
    }
}
