<?php

declare(strict_types=1);

/**
 * Runnable standalone example for Operational Read on BOTH the Production
 * Default Read Path (`RateLimiterBuilder::buildOperationalReader()`, DEC-012)
 * and the Advanced Path (`RateLimitOperationalReader`, DEC-032).
 *
 * Uses ONLY the official supported composition (`RateLimiterConfig`,
 * `RateLimiterBuilder::fromFullCapabilityStore`, `RedisFullCapabilityStore`)
 * with production PSR-4 autoloading against a disposable Redis instance:
 *
 *   bash scripts/ci/run-with-redis-service.sh php examples/operational-read.php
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
 * Scope note: this example compares selected effective-score fields between the
 * Builder and Advanced readers and checks repeated observation stability; the
 * authoritative non-mutating-read storage proofs live in the DEC-032 Redis
 * integration tests (`OperationalReadOnlyReadsRedisTest`).
 */

use Maatify\RateLimiter\Builder\RateLimiterBuilder;
use Maatify\RateLimiter\Command\RateLimitCommand;
use Maatify\RateLimiter\Config\FixedWindowThrottlePolicy;
use Maatify\RateLimiter\Config\OtpProtectionPolicy;
use Maatify\RateLimiter\Config\RateLimiterConfig;
use Maatify\RateLimiter\Contract\FailureSignalEmitterInterface;
use Maatify\RateLimiter\DTO\FailureSignalDTO;
use Maatify\RateLimiter\DTO\RateLimitContextDTO;
use Maatify\RateLimiter\DTO\RateLimitResultDTO;
use Maatify\RateLimiter\Repository\Redis\CallableRedisCommandExecutor;
use Maatify\RateLimiter\Repository\Redis\RedisFullCapabilityStore;
use Maatify\RateLimiter\Service\DecayCalculator;
use Maatify\RateLimiter\Service\DeviceIdentityResolver;
use Maatify\RateLimiter\Service\FingerprintHasher;
use Maatify\RateLimiter\Service\RateLimitOperationalReader;
use Maatify\SharedCommon\Contracts\ClockInterface;

require dirname(__DIR__) . '/vendor/autoload.php';

final class OperationalReadDeterministicClock implements ClockInterface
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
        . '(run with: bash scripts/ci/run-with-redis-service.sh php examples/operational-read.php).',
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

$clock = new OperationalReadDeterministicClock();
$store = new RedisFullCapabilityStore($executor, 'example-opread-' . bin2hex(random_bytes(8)));
$signals = new class implements FailureSignalEmitterInterface {
    public function emit(FailureSignalDTO $signal): void {}
};
$config = new RateLimiterConfig(
    keySecret: 'example-outer-secret',
    fingerprintSecret: 'example-fingerprint-secret',
    environmentScope: 'example',
);

// 1. Seed state through the normal supported Builder runtime (with a full client fingerprint).
$builder = RateLimiterBuilder::fromFullCapabilityStore($config, $store, $signals)
    ->withClock($clock)
    ->withSimpleThrottlePolicy(new FixedWindowThrottlePolicy('checkout_attempts', 3, 60));

$runtime = $builder->build();

$context = new RateLimitContextDTO(
    ip: '203.0.113.20',
    ua: 'Mozilla/5.0 Chrome/126',
    accountId: 'account-123',
    clientFingerprint: ['platform' => 'web'],
);
$seedScore = $runtime->limit($context, RateLimitCommand::recordFailure('otp_protection'));
$seedSimple = $runtime->consume('checkout_attempts', 'customer-99');
if ($seedScore->decision !== RateLimitResultDTO::DECISION_SOFT_BLOCK || ! $seedSimple->allowed) {
    throw new RuntimeException('Expected initial otp_protection failure to soft-block and simple consume to allow.');
}

// 2. Production Default Read Path (DEC-012 / DEC-032): non-mutating via OperationalReadOnlyStoreInterface.
$compositeReader = $builder->buildOperationalReader();
$defaultScoreSnapshot = $compositeReader->readScorePolicy($context, 'otp_protection');
$defaultScoreSnapshotRepeat = $compositeReader->readScorePolicy($context, 'otp_protection');
$defaultSimpleSnapshot = $compositeReader->readSimpleThrottle('checkout_attempts', 'customer-99');

// 3. Advanced Path Read: direct RateLimitOperationalReader over the same official Redis store.
$advancedReader = new RateLimitOperationalReader(
    new DeviceIdentityResolver(new FingerprintHasher($config->fingerprintSecret())),
    $store,
    $store,
    new DecayCalculator($clock),
    $clock,
    $config->keySecret(),
    $config->environmentScope(),
);
$advancedScoreSnapshot = $advancedReader->read($context, new OtpProtectionPolicy());

$defaultK3 = $defaultScoreSnapshot->scopes->k3;
$defaultK4 = $defaultScoreSnapshot->scopes->k4;
$repeatK4 = $defaultScoreSnapshotRepeat->scopes->k4;
$advancedK3 = $advancedScoreSnapshot->scopes->k3;
$advancedK4 = $advancedScoreSnapshot->scopes->k4;

if (
    $defaultK3 === null
    || $defaultK4 === null
    || $repeatK4 === null
    || $advancedK3 === null
    || $advancedK4 === null
    || ! $defaultScoreSnapshot->backendHealthy
    || $defaultScoreSnapshot->backendHealthy !== $advancedScoreSnapshot->backendHealthy
    || $defaultScoreSnapshot->policyName !== 'otp_protection'
    || $defaultScoreSnapshot->policyName !== $advancedScoreSnapshot->policyName
    || $defaultK4->effectiveScore <= 0
    || $defaultK4->effectiveScore !== $repeatK4->effectiveScore
    || $defaultK4->effectiveScore !== $advancedK4->effectiveScore
    || $defaultK3->effectiveScore !== $advancedK3->effectiveScore
    || ! $defaultSimpleSnapshot->backendHealthy
    || $defaultSimpleSnapshot->count !== 1
    || $defaultSimpleSnapshot->remaining !== 2
) {
    throw new RuntimeException('Operational read parity or expected state assertions failed.');
}

$output = [
    'mode' => 'live-redis-official-composition',
    'defaultCompositeReader' => [
        'scorePolicy' => $defaultScoreSnapshot->policyName,
        'backendHealthy' => $defaultScoreSnapshot->backendHealthy,
        'k3EffectiveScore' => $defaultK3->effectiveScore,
        'k4EffectiveScore' => $defaultK4->effectiveScore,
        'k4FromPreviousGeneration' => $defaultK4->scoreFromPreviousGeneration,
        'simplePolicy' => $defaultSimpleSnapshot->policyName,
        'simpleCount' => $defaultSimpleSnapshot->count,
        'simpleRemaining' => $defaultSimpleSnapshot->remaining,
    ],
    'advancedScoreReader' => [
        'scorePolicy' => $advancedScoreSnapshot->policyName,
        'backendHealthy' => $advancedScoreSnapshot->backendHealthy,
        'k3EffectiveScore' => $advancedK3->effectiveScore,
        'k4EffectiveScore' => $advancedK4->effectiveScore,
    ],
    'selectedScoreFieldsParity' => true,
];

echo json_encode($output, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL;
