<?php

declare(strict_types=1);

/**
 * Runnable standalone example for score-based protection, preset and custom
 * policy selection, and one-shot post-punishment re-entry claim (DEC-007,
 * DEC-008, DEC-010).
 *
 * Uses ONLY the official supported composition (`RateLimiterConfig`,
 * `RateLimiterBuilder::fromFullCapabilityStore`, `RedisFullCapabilityStore`)
 * with production PSR-4 autoloading against a disposable Redis instance:
 *
 *   bash scripts/ci/run-with-redis-service.sh php examples/basic-rate-limit.php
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
 * Diagnostic output note (SECURITY.md): only explicit safe summary fields are
 * printed; raw `metadata`, opaque `postPunishmentReentry` IDs, permits,
 * account identifiers, and raw headers are never dumped.
 */

use Maatify\RateLimiter\Builder\RateLimiterBuilder;
use Maatify\RateLimiter\Command\RateLimitCommand;
use Maatify\RateLimiter\Config\ApiHeavyProtectionPolicy;
use Maatify\RateLimiter\Config\RateLimiterConfig;
use Maatify\RateLimiter\Contract\FailureSignalEmitterInterface;
use Maatify\RateLimiter\DTO\FailureSignalDTO;
use Maatify\RateLimiter\DTO\RateLimitContextDTO;
use Maatify\RateLimiter\DTO\RateLimitResultDTO;
use Maatify\RateLimiter\Repository\Redis\CallableRedisCommandExecutor;
use Maatify\RateLimiter\Repository\Redis\RedisFullCapabilityStore;
use Maatify\SharedCommon\Contracts\ClockInterface;

require dirname(__DIR__) . '/vendor/autoload.php';

/**
 * Deterministic clock for repeatable lifecycle timing in this example.
 */
final class BasicExampleDeterministicClock implements ClockInterface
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

    public function advance(int $seconds): void
    {
        $this->current = $this->current->modify("+{$seconds} seconds");
    }
}

/**
 * Example custom API policy registered alongside the built-in presets.
 */
final class CustomSearchApiPolicy extends ApiHeavyProtectionPolicy
{
    public function __construct()
    {
        parent::__construct([
            'k2' => 2,
            'k3' => 4,
            'k1' => 8,
        ]);
    }

    public function getName(): string
    {
        return 'custom_search_api';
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
        . '(run with: bash scripts/ci/run-with-redis-service.sh php examples/basic-rate-limit.php).',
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

$clock = new BasicExampleDeterministicClock();
$store = new RedisFullCapabilityStore($executor, 'example-basic-' . bin2hex(random_bytes(8)));
$signals = new class implements FailureSignalEmitterInterface {
    public function emit(FailureSignalDTO $signal): void
    {
        // A production host forwards typed signals to its observability sink.
    }
};

$config = new RateLimiterConfig(
    keySecret: 'example-key-secret',
    fingerprintSecret: 'example-fingerprint-secret',
    environmentScope: 'example',
);

$limiter = RateLimiterBuilder::fromFullCapabilityStore($config, $store, $signals)
    ->withClock($clock)
    ->withPolicy(new CustomSearchApiPolicy())
    ->build();

$authContext = new RateLimitContextDTO(
    ip: '203.0.113.10',
    ua: 'Mozilla/5.0 Chrome/126',
    accountId: 'account-123',
    clientFingerprint: ['platform' => 'web'],
    headers: ['Accept' => 'application/json'],
);

// 1. Built-in LoginProtectionPolicy lifecycle.
//    Each outcome call below represents a separately performed Host operation:
//    one `checkOnly` does not authorize multiple attempts, and an `ALLOW` result
//    on `recordSuccess` records the outcome rather than authorizing the operation.
$loginPreCheck = $limiter->limit($authContext, RateLimitCommand::checkOnly('login_protection'));
$loginFirstFailure = $limiter->limit($authContext, RateLimitCommand::recordFailure('login_protection'));
$loginSecondFailure = $limiter->limit($authContext, RateLimitCommand::recordFailure('login_protection'));
if (
    ! $loginPreCheck->isAllowed()
    || ! $loginFirstFailure->isAllowed()
    || $loginSecondFailure->decision !== RateLimitResultDTO::DECISION_SOFT_BLOCK
    || $loginSecondFailure->retryAfter === null
    || $loginSecondFailure->retryAfter <= 0
) {
    throw new RuntimeException('Expected login_protection to allow initial checks and soft-block on the second failure.');
}
$clock->advance($loginSecondFailure->retryAfter + 1);
$loginSuccess = $limiter->limit($authContext, RateLimitCommand::recordSuccess('login_protection'));
if (! $loginSuccess->isAllowed()) {
    throw new RuntimeException('Expected login_protection recordSuccess after soft-block expiry to allow.');
}

// 2. Built-in OtpProtectionPolicy punishment + one-shot post-punishment re-entry claim
//    (each `recordFailure` represents a separate failed OTP verification attempt).
$otpFirstFailure = $limiter->limit($authContext, RateLimitCommand::recordFailure('otp_protection'));
$otpPunishment = $limiter->limit($authContext, RateLimitCommand::recordFailure('otp_protection'));
if (
    $otpFirstFailure->decision !== RateLimitResultDTO::DECISION_SOFT_BLOCK
    || $otpPunishment->decision !== RateLimitResultDTO::DECISION_HARD_BLOCK
) {
    throw new RuntimeException('Expected otp_protection to soft-block on first failure and hard-block on second failure.');
}

$clock->advance(301);
$reentryCheck = $limiter->limit($authContext, RateLimitCommand::checkOnly('otp_protection'));
$reentryId = $reentryCheck->metadata?->postPunishmentReentry?->id;
if (! $reentryCheck->isAllowed() || $reentryId === null) {
    throw new RuntimeException('Expected post-punishment re-entry metadata after the served punishment.');
}

$firstClaim = $limiter->claimPostPunishmentReentry($authContext, 'otp_protection', $reentryId);
$replayClaim = $limiter->claimPostPunishmentReentry($authContext, 'otp_protection', $reentryId);
if ($firstClaim !== true || $replayClaim !== false) {
    throw new RuntimeException('Expected one-shot post-punishment re-entry claim to succeed once and reject replay.');
}

// 3. Built-in ApiHeavyProtectionPolicy preset and custom policy registration.
$apiContext = new RateLimitContextDTO(
    ip: '198.51.100.42',
    ua: 'Mozilla/5.0 Chrome/126',
    clientFingerprint: ['platform' => 'web'],
);
$apiHeavyCheck = $limiter->limit($apiContext, RateLimitCommand::checkOnly('api_heavy_protection'));
if (! $apiHeavyCheck->isAllowed()) {
    throw new RuntimeException('Expected initial api_heavy_protection check to allow.');
}

$customFirst = $limiter->limit($apiContext, RateLimitCommand::recordFailure('custom_search_api', 1));
$customBlocked = $limiter->limit($apiContext, RateLimitCommand::recordFailure('custom_search_api', 2));
if (! $customFirst->isAllowed() || ! $customBlocked->isBlocked()) {
    throw new RuntimeException('Expected custom_search_api to allow first call and block once threshold is reached.');
}

// Safe diagnostic summary only: never emit raw metadata, opaque re-entry IDs, or identifiers.
$summarize = static fn(RateLimitResultDTO $result): array => [
    'decision' => $result->decision,
    'blockLevel' => $result->blockLevel,
    'retryAfter' => $result->retryAfter,
    'failureMode' => $result->failureMode,
];

$output = [
    'mode' => 'live-redis-official-composition',
    'login' => [
        'preCheck' => $summarize($loginPreCheck),
        'firstFailure' => $summarize($loginFirstFailure),
        'secondFailure' => $summarize($loginSecondFailure),
        'success' => $summarize($loginSuccess),
    ],
    'otpPostPunishment' => [
        'punishment' => $summarize($otpPunishment),
        'reentryCheck' => $summarize($reentryCheck),
        'reentryMetadataPresent' => true,
        'firstClaim' => $firstClaim,
        'replayClaim' => $replayClaim,
    ],
    'policySelection' => [
        'apiHeavyPreset' => $summarize($apiHeavyCheck),
        'customPolicyFirst' => $summarize($customFirst),
        'customPolicyBlocked' => $summarize($customBlocked),
    ],
];

echo json_encode($output, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL;
