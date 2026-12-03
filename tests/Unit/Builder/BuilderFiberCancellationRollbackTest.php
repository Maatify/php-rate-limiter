<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Tests\Unit\Builder;

use Maatify\RateLimiter\Builder\RateLimiterBuilder;
use Maatify\RateLimiter\Config\RateLimiterConfig;
use Maatify\RateLimiter\Contract\ExecutionContextProviderInterface;
use Maatify\RateLimiter\DTO\FailureSignalDTO;
use Maatify\RateLimiter\Contract\FailureSignalEmitterInterface;
use Maatify\RateLimiter\Repository\Redis\CallableRedisCommandExecutor;
use Maatify\RateLimiter\Repository\Redis\RedisFullCapabilityStore;
use Maatify\RateLimiter\Tests\Support\Ownership\ReentrantSimplePolicy;
use PHPUnit\Framework\TestCase;

final class BuilderFiberCancellationRollbackTest extends TestCase
{
    public function testAbandonedFiberDuringBuildRollsBackBindingForFreshStore(): void
    {
        $store = new RedisFullCapabilityStore(new CallableRedisCommandExecutor(static fn(array $command): mixed => 'PONG'), 'd66-build');
        $providerP = $this->provider('ctx-p');
        $providerQ = $this->provider('ctx-q');
        $config = new RateLimiterConfig('secret-a', 'fp-a', 'test');
        $emitter = $this->emitter();

        $policy = new ReentrantSimplePolicy('api-d66');
        $policy->reenter = static function (): void {
            \Fiber::suspend('paused-after-bind');
        };

        $fiber = new \Fiber(static function () use ($config, $store, $emitter, $providerP, $policy): void {
            RateLimiterBuilder::fromFullCapabilityStore($config, $store, $emitter)
                ->withExecutionContextProvider($providerP)
                ->withSimpleThrottlePolicy($policy)
                ->build();
        });
        self::assertSame('paused-after-bind', $fiber->start());

        // Abandon the suspended Fiber without resuming while keeping providerP alive.
        unset($fiber);
        gc_collect_cycles();

        // Binding from the abandoned build must have been rolled back, so providerQ can bind the same store.
        RateLimiterBuilder::fromFullCapabilityStore($config, $store, $emitter)
            ->withExecutionContextProvider($providerQ)
            ->build();

        self::assertSame('ctx-p', $providerP->currentContext());
    }

    public function testAbandonedFiberDuringBuildOperationalReaderRollsBackBindingForFreshStore(): void
    {
        $store = new RedisFullCapabilityStore(new CallableRedisCommandExecutor(static fn(array $command): mixed => 'PONG'), 'd66-reader');
        $providerP = $this->provider('ctx-p');
        $providerQ = $this->provider('ctx-q');
        $config = new RateLimiterConfig('secret-a', 'fp-a', 'test');
        $emitter = $this->emitter();

        $policy = new ReentrantSimplePolicy('api-d66-reader');
        $policy->reenter = static function (): void {
            \Fiber::suspend('paused-after-bind-reader');
        };

        $fiber = new \Fiber(static function () use ($config, $store, $emitter, $providerP, $policy): void {
            RateLimiterBuilder::fromFullCapabilityStore($config, $store, $emitter)
                ->withExecutionContextProvider($providerP)
                ->withSimpleThrottlePolicy($policy)
                ->buildOperationalReader();
        });
        self::assertSame('paused-after-bind-reader', $fiber->start());

        unset($fiber);
        gc_collect_cycles();

        RateLimiterBuilder::fromFullCapabilityStore($config, $store, $emitter)
            ->withExecutionContextProvider($providerQ)
            ->buildOperationalReader();

        self::assertSame('ctx-p', $providerP->currentContext());
    }

    public function testAbandonedSecondBuildPreservesBindingOfExistingActiveRuntime(): void
    {
        $store = new RedisFullCapabilityStore(new CallableRedisCommandExecutor(static fn(array $command): mixed => 'PONG'), 'd66-shared');
        $providerP = $this->provider('ctx-p');
        $providerQ = $this->provider('ctx-q');
        $config = new RateLimiterConfig('secret-a', 'fp-a', 'test');
        $emitter = $this->emitter();

        $activeRuntime = RateLimiterBuilder::fromFullCapabilityStore($config, $store, $emitter)
            ->withExecutionContextProvider($providerP)
            ->build();

        $policy = new ReentrantSimplePolicy('api-d66-second');
        $policy->reenter = static function (): void {
            \Fiber::suspend('paused-second');
        };

        $fiber = new \Fiber(static function () use ($config, $store, $emitter, $providerP, $policy): void {
            RateLimiterBuilder::fromFullCapabilityStore($config, $store, $emitter)
                ->withExecutionContextProvider($providerP)
                ->withSimpleThrottlePolicy($policy)
                ->build();
        });
        self::assertSame('paused-second', $fiber->start());

        unset($fiber);
        gc_collect_cycles();

        // Existing activeRuntime still stands on providerP, so providerQ must still be refused.
        try {
            RateLimiterBuilder::fromFullCapabilityStore($config, $store, $emitter)
                ->withExecutionContextProvider($providerQ)
                ->build();
            self::fail('Expected binding conflict while activeRuntime still holds providerP.');
        } catch (\Throwable $e) {
            self::assertStringContainsString('context', strtolower($e->getMessage()));
        }

        // Building again with providerP succeeds cleanly.
        $sameProvider = RateLimiterBuilder::fromFullCapabilityStore($config, $store, $emitter)
            ->withExecutionContextProvider($providerP)
            ->build();
        self::assertNotSame($activeRuntime, $sameProvider);
    }

    private function emitter(): FailureSignalEmitterInterface
    {
        return new class () implements FailureSignalEmitterInterface {
            public function emit(FailureSignalDTO $signal): void {}
        };
    }

    private function provider(string $id): ExecutionContextProviderInterface
    {
        return new class ($id) implements ExecutionContextProviderInterface {
            public function __construct(private readonly string $id) {}

            public function currentContext(): string
            {
                return $this->id;
            }
        };
    }
}
