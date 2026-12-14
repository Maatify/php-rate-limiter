<?php

declare(strict_types=1);

/**
 * Runnable standalone example for simple fixed-window throttling and its
 * Builder-composed Operational Read (DEC-010, DEC-012, DEC-013, DEC-032).
 *
 * Uses ONLY the official supported composition (`RateLimiterConfig`,
 * `RateLimiterBuilder::fromFullCapabilityStore`, `RedisFullCapabilityStore`)
 * with production PSR-4 autoloading against a disposable Redis instance:
 *
 *   bash scripts/ci/run-with-redis-service.sh php examples/simple-fixed-window.php
 *
 * Prerequisites (live mode only; fail-closed if absent):
 *   - PHP `ext-redis`
 *   - `REDIS_INTEGRATION_HOST` and numeric `REDIS_INTEGRATION_PORT` pointing to
 *     a disposable isolated Redis instance (never a production/shared Redis).
 *
 * Host executor note: per `RedisCommandExecutorInterface` (DEC-015/DEC-018),
 * a production Host executor MUST throw `BackendFailureException` only for
 * explicitly identified operational transport/backend outages; server error
 * replies, malformed protocol data, programming errors, and unknown throwables
 * MUST propagate unchanged. The inline `CallableRedisCommandExecutor` below is
 * this example's limited happy-path bridge.
 *
 * Scope note: this example demonstrates ordinary and weighted quota denial
 * (`failureMode === 'NORMAL'`); backend outage handling is demonstrated
 * separately in `examples/infrastructure-failure.php`.
 */

use Maatify\RateLimiter\Builder\RateLimiterBuilder;
use Maatify\RateLimiter\Config\FixedWindowThrottlePolicy;
use Maatify\RateLimiter\Config\RateLimiterConfig;
use Maatify\RateLimiter\Contract\FailureSignalEmitterInterface;
use Maatify\RateLimiter\DTO\FailureSignalDTO;
use Maatify\RateLimiter\Repository\Redis\CallableRedisCommandExecutor;
use Maatify\RateLimiter\Repository\Redis\RedisFullCapabilityStore;
use Maatify\SharedCommon\Contracts\ClockInterface;

require dirname(__DIR__) . '/vendor/autoload.php';

final class SimpleExampleDeterministicClock implements ClockInterface
{
    private DateTimeImmutable $current;

    public function __construct()
    {
        $this->current = new DateTimeImmutable('2026-01-01T00:00:00+00:00');
    }

    public function now(): DateTimeImmutable
    {
        return $this->current;
    }

    public function getTimezone(): DateTimeZone
    {
        return $this->current->getTimezone();
    }
}

$redisHost = getenv('REDIS_INTEGRATION_HOST');
$redisPort = getenv('REDIS_INTEGRATION_PORT');
if (
    ! is_string($redisHost)
    || $redisHost === ''
    || ! is_string($redisPort)
    || preg_match('/^[1-9][0-9]*$/', $redisPort) !== 1
    || (int) $redisPort > 65535
) {
    throw new RuntimeException(
        'This example requires disposable Redis via REDIS_INTEGRATION_HOST and REDIS_INTEGRATION_PORT '
        . '(run with: bash scripts/ci/run-with-redis-service.sh php examples/simple-fixed-window.php).',
    );
}
if (! extension_loaded('redis')) {
    throw new RuntimeException('This example requires the PHP redis extension.');
}

$redis = new Redis();
if (! $redis->connect($redisHost, (int) $redisPort, 2.0)) {
    throw new RuntimeException('Failed to connect to disposable Redis.');
}

$executor = new CallableRedisCommandExecutor(static function (array $command) use ($redis): mixed {
    /** @var string $cmd */
    $cmd = (string) $command[0];

    return $redis->rawCommand($cmd, ...array_slice($command, 1));
});

$clock = new SimpleExampleDeterministicClock();
$store = new RedisFullCapabilityStore($executor, 'example-simple-' . bin2hex(random_bytes(8)));
$signals = new class implements FailureSignalEmitterInterface {
    public function emit(FailureSignalDTO $signal): void {}
};

$builder = RateLimiterBuilder::fromFullCapabilityStore(
    new RateLimiterConfig(
        keySecret: 'example-key-secret',
        fingerprintSecret: 'example-fingerprint-secret',
        environmentScope: 'example',
    ),
    $store,
    $signals,
)
    ->withClock($clock)
    ->withSimpleThrottlePolicy(new FixedWindowThrottlePolicy(
        name: 'checkout_attempts',
        limit: 3,
        intervalSeconds: 60,
    ));

$limiter = $builder->build();

// 1. Ordinary unit-cost consumption: attempts 1..3 allow, attempt 4 denies normally (`NORMAL`, not backend failure).
$ordinarySubject = 'customer-42';
$ordinaryAttempts = [];
for ($attempt = 1; $attempt <= 4; $attempt++) {
    $result = $limiter->consume('checkout_attempts', $ordinarySubject);
    $expectedAllowed = $attempt <= 3;
    $expectedRemaining = max(0, 3 - $attempt);
    if (
        $result->allowed !== $expectedAllowed
        || $result->remaining !== $expectedRemaining
        || $result->failureMode !== 'NORMAL'
        || (! $expectedAllowed && ($result->retryAfter === null || $result->retryAfter <= 0))
    ) {
        throw new RuntimeException(sprintf('Unexpected ordinary consume outcome at attempt #%d.', $attempt));
    }
    $ordinaryAttempts[] = [
        'attempt' => $attempt,
        'allowed' => $result->allowed,
        'remaining' => $result->remaining,
        'retryAfter' => $result->retryAfter,
        'failureMode' => $result->failureMode,
    ];
}

// 2. Weighted consumption (DEC-013): cost=2 fits once, second cost=2 exceeds limit=3 as a normal denial.
$weightedSubject = 'customer-weighted-7';
$weightedFirst = $limiter->consume('checkout_attempts', $weightedSubject, 2);
$weightedSecond = $limiter->consume('checkout_attempts', $weightedSubject, 2);
if (
    $weightedFirst->allowed !== true
    || $weightedFirst->remaining !== 1
    || $weightedFirst->failureMode !== 'NORMAL'
    || $weightedSecond->allowed !== false
    || $weightedSecond->remaining !== 0
    || $weightedSecond->failureMode !== 'NORMAL'
) {
    throw new RuntimeException('Unexpected weighted consume outcome.');
}

// 3. Builder-composed Operational Read (DEC-012 / DEC-032): uses `CallerTimeOperationalReadOnlyStoreInterface::peekBudgetAt()`
//    (the caller-time mirror of `OperationalReadOnlyStoreInterface::peekBudget()`) on `RedisFullCapabilityStore`
//    so inspection never mutates persisted state (repeated reads also confirm stability).
$reader = $builder->buildOperationalReader();
$ordinarySnapshot = $reader->readSimpleThrottle('checkout_attempts', $ordinarySubject);
$ordinarySnapshotRepeat = $reader->readSimpleThrottle('checkout_attempts', $ordinarySubject);
$weightedSnapshot = $reader->readSimpleThrottle('checkout_attempts', $weightedSubject);

if (
    $ordinarySnapshot->count !== 4
    || $ordinarySnapshot->remaining !== 0
    || $ordinarySnapshot->resetAt === null
    || $ordinarySnapshot->fromPreviousGeneration !== false
    || $ordinarySnapshot->count !== $ordinarySnapshotRepeat->count
    || $ordinarySnapshot->resetAt !== $ordinarySnapshotRepeat->resetAt
    || $weightedSnapshot->count !== 4
    || $weightedSnapshot->remaining !== 0
) {
    throw new RuntimeException('Unexpected simple operational read snapshot.');
}

$output = [
    'mode' => 'live-redis-official-composition',
    'ordinaryAttempts' => $ordinaryAttempts,
    'weighted' => [
        'firstCost2' => [
            'allowed' => $weightedFirst->allowed,
            'remaining' => $weightedFirst->remaining,
            'failureMode' => $weightedFirst->failureMode,
        ],
        'secondCost2' => [
            'allowed' => $weightedSecond->allowed,
            'remaining' => $weightedSecond->remaining,
            'retryAfter' => $weightedSecond->retryAfter,
            'failureMode' => $weightedSecond->failureMode,
        ],
    ],
    'operationalRead' => [
        'ordinaryCount' => $ordinarySnapshot->count,
        'ordinaryRemaining' => $ordinarySnapshot->remaining,
        'weightedCount' => $weightedSnapshot->count,
        'weightedRemaining' => $weightedSnapshot->remaining,
        'fromPreviousGeneration' => $ordinarySnapshot->fromPreviousGeneration,
        'backendHealthy' => $ordinarySnapshot->backendHealthy,
    ],
];

echo json_encode($output, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL;
