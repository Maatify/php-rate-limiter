<?php

declare(strict_types=1);

use ConsumerVerification\FixedClock;
use ConsumerVerification\RecordingFailureSignalEmitter;
use ConsumerVerification\RespRedisCommandExecutor;
use Maatify\RateLimiter\Builder\RateLimiterBuilder;
use Maatify\RateLimiter\Command\RateLimitCommand;
use Maatify\RateLimiter\Config\LoginProtectionAdmissionPolicy;
use Maatify\RateLimiter\Config\LoginProtectionPolicy;
use Maatify\RateLimiter\Config\RateLimiterConfig;
use Maatify\RateLimiter\DTO\RateLimitContextDTO;
use Maatify\RateLimiter\Repository\Redis\CallableRedisCommandExecutor;
use Maatify\RateLimiter\Repository\Redis\RedisFullCapabilityStore;

require __DIR__ . '/vendor/autoload.php';

if ($argc !== 3) {
    fwrite(STDERR, "Usage: concurrency-worker.php <index> <base64-spec>\n");
    exit(2);
}

$workerIndex = (int) $argv[1];
$decodedJson = base64_decode($argv[2], true);
if ($decodedJson === false) {
    fwrite(STDERR, "Invalid base64 spec.\n");
    exit(2);
}

$spec = json_decode($decodedJson, true, 16, JSON_THROW_ON_ERROR);
if (! is_array($spec) || ! is_string($spec['scenario'] ?? null)) {
    fwrite(STDERR, "Malformed worker spec.\n");
    exit(2);
}

$host = (string) ($spec['host'] ?? '127.0.0.1');
$port = (int) ($spec['port'] ?? 6379);
$namespace = (string) ($spec['namespace'] ?? '');
$clockEpoch = (int) ($spec['clock'] ?? 1_793_793_600);
$scenario = $spec['scenario'];
$fault = (string) ($spec['fault'] ?? 'none');

$raw = new RespRedisCommandExecutor($host, $port);
$armed = false;
$inFlightSignaled = false;

$gatedExecutor = new CallableRedisCommandExecutor(static function (array $command) use ($raw, &$armed, &$inFlightSignaled, $fault): mixed {
    if ($armed && ! $inFlightSignaled) {
        $inFlightSignaled = true;
        if ($fault !== 'no_overlap') {
            fwrite(STDOUT, "IN_FLIGHT\n");
            fflush(STDOUT);
            $release = fgets(STDIN);
            if ($release === false || trim($release) !== 'RELEASE') {
                throw new RuntimeException('Worker did not receive RELEASE signal.');
            }
        }
    }

    return $raw->execute($command);
});

$clock = new FixedClock((new DateTimeImmutable())->setTimestamp($clockEpoch));
$emitter = new RecordingFailureSignalEmitter();

if ($scenario === 'admission_settle') {
    $config = new RateLimiterConfig(
        (string) $spec['keySecret'],
        (string) $spec['fingerprintSecret'],
        (string) $spec['environment'],
        null,
        null,
        (string) $spec['bindingSecret'],
        null,
        (string) $spec['trustDomain'],
        (string) $spec['stateSecret'],
    );
    $store = new RedisFullCapabilityStore($gatedExecutor, $namespace);
    $runtime = RateLimiterBuilder::fromFullCapabilityStore($config, $store, $emitter)
        ->withPolicy(new LoginProtectionAdmissionPolicy())
        ->withClock($clock)
        ->build();
    $context = new RateLimitContextDTO(
        (string) $spec['ip'],
        'ConcurrencyWorker/1.0',
        (string) $spec['accountId'],
        ['device' => 'conc-fp'],
    );
    $command = new RateLimitCommand('login_protection', 1, false, true, false, (string) $spec['permit']);
} elseif ($scenario === 'score_evaluate') {
    $config = new RateLimiterConfig(
        (string) $spec['keySecret'],
        (string) $spec['fingerprintSecret'],
        (string) $spec['environment'],
    );
    $store = new RedisFullCapabilityStore($gatedExecutor, $namespace);
    $runtime = RateLimiterBuilder::fromFullCapabilityStore($config, $store, $emitter)
        ->withPolicy(new LoginProtectionPolicy())
        ->withClock($clock)
        ->build();
    $context = new RateLimitContextDTO(
        (string) $spec['ip'],
        'ConcurrencyWorker/1.0',
        (string) $spec['accountId'],
        ['device' => 'conc-fp'],
    );
    $command = RateLimitCommand::recordFailure('login_protection');
} else {
    fwrite(STDERR, "Unknown concurrency scenario: {$scenario}\n");
    exit(2);
}

fwrite(STDOUT, "READY\n");
fflush(STDOUT);

$go = fgets(STDIN);
if ($go === false || trim($go) !== 'GO') {
    fwrite(STDERR, "Worker did not receive GO signal.\n");
    exit(2);
}

if ($fault === 'exit_nonzero') {
    fwrite(STDERR, "Injected worker failure.\n");
    exit(7);
}

$armed = true;
$result = $runtime->limit($context, $command);

echo json_encode([
    'workerIndex' => $workerIndex,
    'pid' => getmypid(),
    'inFlightSignaled' => $inFlightSignaled,
    'decision' => $result->decision,
    'blockLevel' => $result->blockLevel,
    'failureMode' => $result->failureMode,
    'cause' => $result->metadata?->cause,
    'scope' => $result->metadata?->context?->scope,
    'failureSignals' => count($emitter->signals()),
], JSON_THROW_ON_ERROR) . PHP_EOL;
