<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Tests\Unit\Service;

use DateTimeImmutable;
use DateTimeZone;
use Maatify\RateLimiter\Builder\RateLimiterBuilder;
use Maatify\RateLimiter\Config\LoginProtectionPolicy;
use Maatify\RateLimiter\Config\RateLimiterConfig;
use Maatify\RateLimiter\Contract\FailureSignalEmitterInterface;
use Maatify\RateLimiter\DTO\FailureSignalDTO;
use Maatify\RateLimiter\DTO\RateLimitContextDTO;
use Maatify\RateLimiter\Exception\OverlappingRequestException;
use Maatify\RateLimiter\Repository\Redis\CallableRedisCommandExecutor;
use Maatify\RateLimiter\Repository\Redis\RedisFullCapabilityStore;
use Maatify\RateLimiter\Service\DecayCalculator;
use Maatify\RateLimiter\Service\DeviceIdentityResolver;
use Maatify\RateLimiter\Service\FingerprintHasher;
use Maatify\RateLimiter\Service\RateLimitOperationalReader;
use Maatify\SharedCommon\Contracts\ClockInterface;
use PHPUnit\Framework\TestCase;

final class ReaderDecayClockOwnershipTest extends TestCase
{
    public function testBuilderOperationalReaderRefusesSameContextStoreReentryFromDecayClock(): void
    {
        $state = $this->stateBox();
        $executor = new CallableRedisCommandExecutor(function (array $command) use ($state): mixed {
            if ($command[0] === 'PING') {
                if ($state['inDecayClock']) {
                    $state['nestedPingReachedExecutor'] = true;
                }

                return 'PONG';
            }
            if ($command[0] === 'EVAL') {
                $script = (string) ($command[1] ?? '');
                if (str_contains($script, "pcall('GET'")) {
                    return ['absent'];
                }
                if (str_contains($script, 'mergedStart') || str_contains($script, 'ZRANGEBYSCORE')) {
                    return [0, 0];
                }
                if (str_contains($script, 'updatedAt')) {
                    return [5, 1_700_000_000];
                }

                return [];
            }

            return null;
        });

        $store = new RedisFullCapabilityStore($executor, 'd78-builder');
        $clock = new class ($store, $state) implements ClockInterface {
            public bool $armed = true;

            public function __construct(
                private readonly RedisFullCapabilityStore $store,
                /** @var \ArrayObject<string, bool> */
                private readonly \ArrayObject $state,
            ) {}

            public function now(): DateTimeImmutable
            {
                if ($this->armed) {
                    $bt = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 6);
                    foreach ($bt as $frame) {
                        if (($frame['class'] ?? null) === DecayCalculator::class) {
                            $this->state->offsetSet('inDecayClock', true);
                            try {
                                $this->store->isHealthy();
                            } finally {
                                $this->state->offsetSet('inDecayClock', false);
                            }
                        }
                    }
                }

                return new DateTimeImmutable('@1700000600');
            }

            public function getTimezone(): DateTimeZone
            {
                return new DateTimeZone('UTC');
            }
        };

        $reader = RateLimiterBuilder::fromFullCapabilityStore(
            new RateLimiterConfig('secret-a', 'fp-a', 'test'),
            $store,
            new class implements FailureSignalEmitterInterface {
                public function emit(FailureSignalDTO $signal): void {}
            },
        )
            ->withClock($clock)
            ->buildOperationalReader();

        $context = new RateLimitContextDTO(
            ip: '203.0.113.10',
            ua: 'TestAgent/1.0',
            accountId: 'user@example.com',
            clientFingerprint: ['screen' => '1920x1080'],
        );

        try {
            $reader->readScorePolicy($context, 'login_protection');
            self::fail('Expected OverlappingRequestException when DecayCalculator clock re-enters the owned store.');
        } catch (OverlappingRequestException) {
            self::assertFalse($state['nestedPingReachedExecutor'], 'Nested PING must be refused before reaching the executor.');
        }

        // Subsequent healthy read must succeed cleanly after release.
        $clock->armed = false;
        $snapshot = $reader->readScorePolicy($context, 'login_protection');
        self::assertSame('login_protection', $snapshot->policyName);
    }

    public function testDirectOperationalReaderRefusesSameContextStoreReentryFromDecayClock(): void
    {
        $state = $this->stateBox();
        $executor = new CallableRedisCommandExecutor(function (array $command) use ($state): mixed {
            if ($command[0] === 'PING') {
                if ($state['inDecayClock']) {
                    $state['nestedPingReachedExecutor'] = true;
                }

                return 'PONG';
            }
            if ($command[0] === 'EVAL') {
                $script = (string) ($command[1] ?? '');
                if (str_contains($script, "pcall('GET'")) {
                    return ['absent'];
                }
                if (str_contains($script, 'mergedStart') || str_contains($script, 'ZRANGEBYSCORE')) {
                    return [0, 0];
                }
                if (str_contains($script, 'updatedAt')) {
                    return [5, 1_700_000_000];
                }

                return [];
            }

            return null;
        });

        $store = new RedisFullCapabilityStore($executor, 'd78-direct');
        $clock = new class ($store, $state) implements ClockInterface {
            public function __construct(
                private readonly RedisFullCapabilityStore $store,
                /** @var \ArrayObject<string, bool> */
                private readonly \ArrayObject $state,
            ) {}

            public function now(): DateTimeImmutable
            {
                $bt = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 6);
                foreach ($bt as $frame) {
                    if (($frame['class'] ?? null) === DecayCalculator::class) {
                        $this->state->offsetSet('inDecayClock', true);
                        try {
                            $this->store->isHealthy();
                        } finally {
                            $this->state->offsetSet('inDecayClock', false);
                        }
                    }
                }

                return new DateTimeImmutable('@1700000600');
            }

            public function getTimezone(): DateTimeZone
            {
                return new DateTimeZone('UTC');
            }
        };

        $reader = new RateLimitOperationalReader(
            new DeviceIdentityResolver(new FingerprintHasher('fp-a')),
            $store,
            $store,
            new DecayCalculator($clock),
            $clock,
            'secret-a',
            'test',
        );

        $context = new RateLimitContextDTO(
            ip: '203.0.113.10',
            ua: 'TestAgent/1.0',
            accountId: 'user@example.com',
            clientFingerprint: ['screen' => '1920x1080'],
        );

        try {
            $reader->read($context, new LoginProtectionPolicy());
            self::fail('Expected OverlappingRequestException on direct RateLimitOperationalReader decay clock re-entry.');
        } catch (OverlappingRequestException) {
            self::assertFalse($state['nestedPingReachedExecutor']);
        }
    }

    /** @return \ArrayObject<string, bool> */
    private function stateBox(): \ArrayObject
    {
        return new \ArrayObject([
            'inDecayClock' => false,
            'nestedPingReachedExecutor' => false,
        ]);
    }
}
