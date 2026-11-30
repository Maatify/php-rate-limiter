<?php

declare(strict_types=1);

use ConsumerVerification\ConcurrencyCoordinator;
use ConsumerVerification\ConcurrencyFixture;
use ConsumerVerification\RecordingFailureSignalEmitter;
use ConsumerVerification\RespRedisCommandExecutor;
use Maatify\RateLimiter\Repository\Redis\CallableRedisCommandExecutor;

require __DIR__ . '/vendor/autoload.php';

// G5-F05 (#322) consumer-owned concurrency worker. Protocol (stdout): READY, then IN_FLIGHT from inside
// the first public RedisCommandExecutorInterface call of the contended request, then one JSON result line.
// Faults are consumer-owned detector controls only; 'none' is the real scenario.
const FAULTS = ['none', 'no_overlap', 'exit_nonzero', 'malformed_output', 'incomplete_output', 'bad_protocol', 'hang_before_ready'];

if ($argc !== 3 || ! ctype_digit($argv[1])) {
    fwrite(STDERR, "Usage: concurrency-worker.php <index> <base64-spec>\n");
    exit(2);
}

$workerIndex = (int) $argv[1];
$decodedJson = base64_decode($argv[2], true);
$spec = $decodedJson === false ? null : json_decode($decodedJson, true, 16);
if (! is_array($spec)) {
    fwrite(STDERR, "Malformed worker spec.\n");
    exit(2);
}
try {
    $spec = ConcurrencyFixture::validate($spec);
} catch (InvalidArgumentException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(2);
}
$fault = $spec['fault'];
if (! in_array($fault, FAULTS, true)) {
    fwrite(STDERR, "Unknown worker fault {$fault}.\n");
    exit(2);
}

$raw = new RespRedisCommandExecutor($spec['host'], $spec['port']);
$armed = false;
$inFlightSignaled = false;

$gatedExecutor = new CallableRedisCommandExecutor(static function (array $command) use ($raw, &$armed, &$inFlightSignaled, $fault): mixed {
    if ($armed && ! $inFlightSignaled && $fault !== 'no_overlap') {
        $inFlightSignaled = true;
        fwrite(STDOUT, "IN_FLIGHT\n");
        fflush(STDOUT);
        $release = fgets(STDIN);
        if ($release !== "RELEASE\n") {
            throw new RuntimeException('Worker did not receive RELEASE signal.');
        }
    }

    return $raw->execute($command);
});

$emitter = new RecordingFailureSignalEmitter();
try {
    $runtime = ConcurrencyFixture::builder($spec, $gatedExecutor, $emitter)->build();
    $context = ConcurrencyFixture::context($spec);
    $command = ConcurrencyFixture::command($spec);
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
    exit(2);
}

if ($fault === 'hang_before_ready') {
    // Never announces READY; the coordinator's bounded deadline must terminate and reap it.
    fgets(STDIN);
    exit(0);
}

fwrite(STDOUT, $fault === 'bad_protocol' ? "READY?\n" : "READY\n");
fflush(STDOUT);

if (fgets(STDIN) !== "GO\n") {
    fwrite(STDERR, "Worker did not receive GO signal.\n");
    exit(2);
}

if ($fault === 'exit_nonzero') {
    fwrite(STDERR, "Injected worker failure.\n");
    exit(7);
}

$armed = true;
try {
    $result = $runtime->limit($context, $command);
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
    exit(3);
}

$payload = [
    'protocol' => ConcurrencyCoordinator::PROTOCOL,
    'workerIndex' => $workerIndex,
    'pid' => getmypid(),
    'inFlightSignaled' => $inFlightSignaled,
    'decision' => $result->decision,
    'blockLevel' => $result->blockLevel,
    'failureMode' => $result->failureMode,
    'cause' => $result->metadata?->cause,
    'scope' => $result->metadata?->context?->scope,
    'failureSignals' => count($emitter->signals()),
];
if ($fault === 'incomplete_output') {
    unset($payload['decision']);
}

echo $fault === 'malformed_output' ? "{not-json\n" : json_encode($payload, JSON_THROW_ON_ERROR) . "\n";
