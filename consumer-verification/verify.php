<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use ConsumerVerification\ConcurrencyCoordinator;
use ConsumerVerification\ConcurrencyFixture;
use ConsumerVerification\ConcurrencyVerificationException;
use ConsumerVerification\FixedClock;
use ConsumerVerification\RecordingFailureSignalEmitter;
use ConsumerVerification\RespRedisCommandExecutor;
use Maatify\RateLimiter\Builder\RateLimiterBuilder;
use Maatify\RateLimiter\Command\RateLimitCommand;
use Maatify\RateLimiter\Config\RateLimiterConfig;
use Maatify\RateLimiter\Config\FixedWindowThrottlePolicy;
use Maatify\RateLimiter\Config\BlockPolicyInterface;
use Maatify\RateLimiter\Config\FailureFallbackConfigurationProviderInterface;
use Maatify\RateLimiter\Enum\FailureFallbackDimensionEnum;
use Maatify\RateLimiter\Enum\PolicyCapabilityEnum;
use Maatify\RateLimiter\Config\PolicyCapabilityProviderInterface;
use Maatify\RateLimiter\DTO\RateLimitContextDTO;
use Maatify\RateLimiter\DTO\RateLimitResultDTO;
use Maatify\RateLimiter\DTO\SimpleRateLimitResultDTO;
use Maatify\RateLimiter\DTO\DeviceIdentityDTO;
use Maatify\RateLimiter\DTO\BudgetConfigDTO;
use Maatify\RateLimiter\DTO\FailureFallbackConfigurationDTO;
use Maatify\RateLimiter\DTO\FailureFallbackRuleDTO;
use Maatify\RateLimiter\DTO\PolicyThresholdsDTO;
use Maatify\RateLimiter\DTO\ScoreDeltasDTO;
use Maatify\RateLimiter\DTO\ScoreThresholdsDTO;
use Maatify\RateLimiter\Repository\Redis\CallableRedisCommandExecutor;
use Maatify\RateLimiter\Repository\Redis\RedisFullCapabilityStore;
use Maatify\RateLimiter\Service\DeviceIdentityResolver;
use Maatify\RateLimiter\Service\DeviceIdentityResolverInterface;
use Maatify\RateLimiter\Service\RateLimiterRuntimeInterface;
use Maatify\RateLimiter\Service\CompositeRateLimiterRuntimeInterface;
use Maatify\RateLimiter\Service\SimpleRateLimiterInterface;
use Maatify\RateLimiter\Config\PostPunishmentReentryPolicyInterface;
use Maatify\RateLimiter\Config\LoginProtectionAdmissionPolicy;
use Maatify\RateLimiter\Config\LoginProtectionPolicy;
use Maatify\RateLimiter\DTO\AdmissionCredentialDTO;
use Maatify\RateLimiter\Service\AdmissionBindingControlInterface;
use Maatify\RateLimiter\Service\AdmissionBindingEpochInterface;
use Maatify\RateLimiter\Service\AdmissionCredentialCodec;
use Maatify\RateLimiter\Service\AdmissionFenceControlInterface;
use Maatify\RateLimiter\Exception\RateLimiterException;
use Maatify\RateLimiter\Exception\BackendFailureException;

require __DIR__ . '/vendor/autoload.php';

function requireCondition(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

function resultShape(RateLimitResultDTO $result): array
{
    return ['decision' => $result->decision, 'blockLevel' => $result->blockLevel, 'retryAfter' => $result->retryAfter, 'failureMode' => $result->failureMode];
}

function simpleResultShape(SimpleRateLimitResultDTO $result): array
{
    return ['allowed' => $result->allowed, 'limit' => $result->limit, 'remaining' => $result->remaining, 'retryAfter' => $result->retryAfter, 'resetAt' => $result->resetAt, 'failureMode' => $result->failureMode];
}

/**
 * Material public outcome used for admission parity: decision, applied block
 * level, retry semantics and failure mode. Incidental metadata is intentionally
 * excluded.
 *
 * @return array{decision:string, blockLevel:?int, retryAfter:?int, failureMode:string}
 */
function admissionMaterialOutcome(RateLimitResultDTO $result): array
{
    return [
        'decision' => $result->decision,
        'blockLevel' => $result->blockLevel,
        'retryAfter' => $result->retryAfter,
        'failureMode' => $result->failureMode,
    ];
}

/** @param array{decision:string, blockLevel:?int, retryAfter:?int, failureMode:string} $outcome */
function requireNormalAdmissionOutcome(array $outcome, string $label): void
{
    requireCondition(
        in_array($outcome['decision'], [RateLimitResultDTO::DECISION_ALLOW, RateLimitResultDTO::DECISION_SOFT_BLOCK, RateLimitResultDTO::DECISION_HARD_BLOCK], true),
        $label . ' did not produce a qualifying admission decision: ' . $outcome['decision'] . '.',
    );
    requireCondition($outcome['failureMode'] === 'NORMAL', $label . ' did not observe a NORMAL result: ' . $outcome['failureMode'] . '.');
    if ($outcome['decision'] === RateLimitResultDTO::DECISION_ALLOW) {
        requireCondition($outcome['blockLevel'] === 0, $label . ' returned block level ' . var_export($outcome['blockLevel'], true) . ' on ALLOW.');
    } else {
        requireCondition(
            is_int($outcome['blockLevel']) && $outcome['blockLevel'] >= 1,
            $label . ' returned no positive block level on a block: ' . var_export($outcome['blockLevel'], true) . '.',
        );
        requireCondition(
            is_int($outcome['retryAfter']) && $outcome['retryAfter'] > 0,
            $label . ' returned no positive retryAfter on a block: ' . var_export($outcome['retryAfter'], true) . '.',
        );
    }
}

/**
 * @param array{decision:string, blockLevel:?int, retryAfter:?int, failureMode:string} $variant
 * @param array{decision:string, blockLevel:?int, retryAfter:?int, failureMode:string} $preset
 */
function requireAdmissionMaterialParity(array $variant, array $preset, string $label): void
{
    requireNormalAdmissionOutcome($variant, $label . ' variant');
    requireNormalAdmissionOutcome($preset, $label . ' preset');
    requireCondition(
        $variant['decision'] === $preset['decision'],
        $label . ' decision parity failed: variant ' . $variant['decision'] . ', preset ' . $preset['decision'] . '.',
    );
    requireCondition(
        $variant['blockLevel'] === $preset['blockLevel'],
        $label . ' block-level parity failed: variant ' . var_export($variant['blockLevel'], true)
        . ', preset ' . var_export($preset['blockLevel'], true) . '.',
    );
    if ($variant['decision'] !== RateLimitResultDTO::DECISION_ALLOW) {
        requireCondition(
            $variant['retryAfter'] === $preset['retryAfter'],
            $label . ' retry-after parity failed: variant ' . var_export($variant['retryAfter'], true)
            . ', preset ' . var_export($preset['retryAfter'], true) . '.',
        );
    }
}

/**
 * @param callable(RateLimitContextDTO, RateLimitCommand): RateLimitResultDTO $limitFn
 * @param callable(string, string): RateLimitContextDTO $contextFactory
 * @return list<array{decision:string, blockLevel:?int, retryAfter:?int, failureMode:string}>
 */
function playCvh1AdmissionSequence(callable $limitFn, callable $contextFactory, string $label): array
{
    $outcomes = [];
    for ($step = 0; $step < 40; $step++) {
        $command = match ($step % 5) {
            0, 3 => RateLimitCommand::checkOnly('login_protection'),
            1, 2 => RateLimitCommand::recordFailure('login_protection'),
            default => RateLimitCommand::recordSuccess('login_protection'),
        };
        $result = $limitFn($contextFactory('cvh1-' . ($step % 4), '198.51.100.' . (20 + $step % 4)), $command);
        $outcome = admissionMaterialOutcome($result);
        requireNormalAdmissionOutcome($outcome, "CVH-1 ({$label}) step {$step}");
        $outcomes[] = $outcome;
    }

    return $outcomes;
}

/** @param array{decision:string, blockLevel:?int, retryAfter:?int, failureMode:string} $outcome */
function requireOpenAdmissionControl(array $outcome, bool $hasPermit, string $label): void
{
    requireCondition(
        $outcome['decision'] === RateLimitResultDTO::DECISION_ALLOW
        && $outcome['blockLevel'] === 0
        && $outcome['failureMode'] === 'NORMAL'
        && $hasPermit,
        $label . ' did not observe a NORMAL ALLOW with a permit (decision ' . $outcome['decision']
        . ', blockLevel ' . var_export($outcome['blockLevel'], true) . ', failureMode ' . $outcome['failureMode'] . ').',
    );
}

/** @param callable(RateLimitContextDTO, RateLimitCommand): RateLimitResultDTO $limitFn */
function verifyOpenAdmissionProbe(callable $limitFn, RateLimitContextDTO $context, string $label): void
{
    $check = $limitFn($context, RateLimitCommand::checkOnly('login_protection'));
    requireOpenAdmissionControl(
        admissionMaterialOutcome($check),
        is_string($check->metadata?->permit) && $check->metadata->permit !== '',
        $label,
    );
}

/**
 * Circuit state is read through one package-owned EVAL (DEC-018). Harness outage injection fails the
 * score/budget workload while keeping that circuit-state persistence reachable, as it did when the
 * circuit state was a plain GET/SET. Identification is by the script's read-only GET.
 *
 * @param array<int, mixed> $command
 */
function isCircuitStateRead(array $command): bool
{
    return strtoupper((string) ($command[0] ?? '')) === 'EVAL'
        && isset($command[1], $command[2], $command[3])
        && (int) $command[2] === 1
        && str_contains((string) $command[1], "redis.pcall('GET'");
}

function redisHashMap(mixed $flat): array
{
    if (! is_array($flat) || count($flat) % 2 !== 0) {
        return [];
    }
    $map = [];
    for ($index = 0; $index < count($flat); $index += 2) {
        $map[(string) $flat[$index]] = (string) $flat[$index + 1];
    }
    return $map;
}

/** @return list<string> */
function redisKeys(mixed $redis): array
{
    $keys = $redis->execute(['KEYS', '*']);
    requireCondition(is_array($keys) && array_is_list($keys), 'Redis KEYS * did not return a list reply.');
    foreach ($keys as $index => $key) {
        requireCondition(is_string($key), 'Redis KEYS * returned a non-string member at index ' . $index . '.');
    }
    sort($keys);

    /** @var list<string> $keys */
    return $keys;
}

/** @param list<array<int, int|string|float>> $commands @return list<array{command:string, numkeys:int, keys:list<string>}> */
function recordedEvalAccesses(array $commands): array
{
    $accesses = [];
    foreach ($commands as $command) {
        if (strtoupper((string) ($command[0] ?? '')) !== 'EVAL' || ! isset($command[2])) {
            continue;
        }
        $numKeys = (int) $command[2];
        if ($numKeys < 0) {
            continue;
        }
        $keys = array_map('strval', array_slice($command, 3, $numKeys));
        $accesses[] = ['command' => 'EVAL', 'numkeys' => $numKeys, 'keys' => $keys];
    }

    return $accesses;
}

/** @param list<array{command:string, numkeys:int, keys:list<string>}> $accesses @return list<string> */
function recordedRedisKeys(array $accesses): array
{
    $keys = [];
    foreach ($accesses as $access) {
        foreach ($access['keys'] as $key) {
            $keys[$key] = true;
        }
    }

    return array_keys($keys);
}

function diagnosticResponseShape(mixed $response): array
{
    if (is_array($response)) {
        return ['type' => 'array', 'count' => count($response)];
    }

    return ['type' => get_debug_type($response)];
}

/** @param list<array<string,mixed>> $trace @return array{storeMethod:?string, pipelineCaller:?string} */
function diagnosticCallers(array $trace): array
{
    $storeIndex = null;
    $storeMethod = null;
    $helperMethods = ['eval', 'execute', 'tuple', 'integerValue', 'key', 'hashKey'];
    foreach ($trace as $index => $frame) {
        $class = (string) ($frame['class'] ?? '');
        $function = (string) ($frame['function'] ?? '');
        if (str_contains($class, 'RedisFullCapabilityStore') && ! in_array($function, $helperMethods, true)) {
            $storeIndex = $index;
            $storeMethod = $class . '::' . $function;
            break;
        }
    }
    $pipelineCaller = null;
    if ($storeIndex !== null) {
        foreach (array_slice($trace, $storeIndex + 1) as $frame) {
            $class = (string) ($frame['class'] ?? '');
            if (str_contains($class, 'EvaluationPipeline')) {
                $pipelineCaller = $class . '::' . (string) ($frame['function'] ?? '');
                break;
            }
        }
    }

    return ['storeMethod' => $storeMethod, 'pipelineCaller' => $pipelineCaller];
}

/** @param list<string> $before @param list<string> $after @return list<string> */
function newlyCreatedRedisKeys(array $before, array $after): array
{
    return array_values(array_diff($after, $before));
}

function monotonicMillis(): int
{
    return intdiv(hrtime(true), 1_000_000);
}

/** @param list<string> $keys @return array<string, array{type:string, pttl:int, observedBeforeMs:int, observedAfterMs:int, value:mixed}> */
function redisStateSnapshot(mixed $redis, array $keys): array
{
    $snapshot = [];
    foreach ($keys as $key) {
        $type = (string) $redis->execute(['TYPE', $key]);
        $value = match ($type) {
            'string' => $redis->execute(['GET', $key]),
            'hash' => $redis->execute(['HGETALL', $key]),
            'set' => $redis->execute(['SMEMBERS', $key]),
            'zset' => $redis->execute(['ZRANGE', $key, '0', '-1', 'WITHSCORES']),
            'list' => $redis->execute(['LRANGE', $key, '0', '-1']),
            default => null,
        };
        $observedBeforeMs = monotonicMillis();
        $rawPttl = $redis->execute(['PTTL', $key]);
        $observedAfterMs = monotonicMillis();
        if (! is_int($rawPttl)) {
            throw new RuntimeException(sprintf('Snapshot PTTL for key %s returned non-integer reply (%s).', $key, get_debug_type($rawPttl)));
        }
        $snapshot[$key] = [
            'type' => $type,
            'pttl' => $rawPttl,
            'observedBeforeMs' => $observedBeforeMs,
            'observedAfterMs' => $observedAfterMs,
            'value' => $value,
        ];
    }

    return $snapshot;
}

/** @param list<string> $keys @return array{key:string, state:array<string,string>}|null */
function findBudgetState(mixed $redis, array $keys, ?int $expectedCount = null): ?array
{
    foreach ($keys as $key) {
        if ((string) $redis->execute(['TYPE', $key]) !== 'hash') {
            continue;
        }
        $state = redisHashMap($redis->execute(['HGETALL', $key]));
        if (isset($state['count'], $state['epochStart'], $state['epochDuration'])
            && ($expectedCount === null || (int) $state['count'] === $expectedCount)) {
            return ['key' => $key, 'state' => $state];
        }
    }

    return null;
}

/** @param array<string, array{type:string, pttl:int, observedBeforeMs:int, observedAfterMs:int, value:mixed}> $snapshot @return list<array{key:string, state:array<string,string>}> */
function findScoreStates(array $snapshot): array
{
    $states = [];
    foreach ($snapshot as $key => $entry) {
        if (($entry['type'] ?? null) !== 'hash') {
            continue;
        }
        $state = redisHashMap($entry['value'] ?? null);
        if (isset($state['value'], $state['updatedAt']) && ctype_digit($state['value']) && ctype_digit($state['updatedAt'])) {
            $states[] = ['key' => $key, 'state' => $state];
        }
    }

    return $states;
}

/** @param array<string, array{type:string, pttl:int, observedBeforeMs:int, observedAfterMs:int, value:mixed}> $snapshot @return list<array{key:string, state:array<string,string>}> */
function findBlockStates(array $snapshot): array
{
    $states = [];
    foreach ($snapshot as $key => $entry) {
        if (($entry['type'] ?? null) !== 'hash') {
            continue;
        }
        $state = redisHashMap($entry['value'] ?? null);
        if (isset($state['level'], $state['expiresAt']) && ctype_digit($state['level']) && ctype_digit($state['expiresAt'])) {
            $states[] = ['key' => $key, 'state' => $state];
        }
    }

    return $states;
}

/** @param array<string, array{type:string, pttl:int, observedBeforeMs:int, observedAfterMs:int, value:mixed}> $snapshot @return array{key:string, start:int, finish:int, remaining:int}|null */
function findPauseState(array $snapshot, int $now): ?array
{
    foreach ($snapshot as $key => $entry) {
        if (($entry['type'] ?? null) !== 'zset' || ! is_array($entry['value'] ?? null)) {
            continue;
        }
        $members = $entry['value'];
        for ($index = 0; $index + 1 < count($members); $index += 2) {
            $member = (string) $members[$index];
            if (! preg_match('/^(\d+):(\d+)$/', $member, $matches)) {
                continue;
            }
            $start = (int) $matches[1];
            $finish = (int) $matches[2];
            if ($finish >= $start) {
                return ['key' => $key, 'start' => $start, 'finish' => $finish, 'remaining' => max(0, $finish - $now)];
            }
        }
    }

    return null;
}

/**
 * Requires a Redis key set to be read-only across two measured observations.
 *
 * Each PTTL reading bounds the key's absolute expiry deadline: if PTTL is `p`
 * and the PTTL read itself happened between monotonic instants `b` and `a`, the
 * deadline lies in `[b + p, a + p + 1]` (accounting for PTTL sub-millisecond
 * truncation). A read-only observation proves the baseline and after deadline
 * intervals overlap within the measured PTTL observation resolution and rejects
 * disjoint deadline ranges; it does not claim an exact guarantee at finer
 * resolution than the PTTL observation window itself. Persistent keys (`-1`)
 * must stay persistent, and a missing or unreadable baseline/after TTL is not a
 * qualifying read-only observation.
 *
 * @param array<string, array{type:string, pttl:int, observedBeforeMs:int, observedAfterMs:int, value:mixed}> $before
 * @param array<string, array{type:string, pttl:int, observedBeforeMs:int, observedAfterMs:int, value:mixed}> $after
 */
function requireReadOnlySnapshot(array $before, array $after, string $label): void
{
    foreach ($before as $key => $state) {
        requireCondition(array_key_exists($key, $after), $label . ' key disappeared from snapshot.');
        $beforeType = $state['type'];
        $afterType = $after[$key]['type'];
        requireCondition($state['observedAfterMs'] >= $state['observedBeforeMs'], $label . ' baseline observation time moved backwards.');
        requireCondition($after[$key]['observedAfterMs'] >= $after[$key]['observedBeforeMs'], $label . ' after observation time moved backwards.');

        requireCondition($beforeType !== 'none', $label . ' baseline key was missing.');
        requireCondition($afterType === $beforeType, $label . ' changed persisted key type or deleted key.');
        requireCondition($after[$key]['value'] === $state['value'], $label . ' changed persisted content.');

        $beforePttl = $state['pttl'];
        $afterPttl = $after[$key]['pttl'];
        if ($beforePttl === -1) {
            requireCondition($afterPttl === -1, $label . ' attached a TTL to a persistent key.');
            continue;
        }
        requireCondition($beforePttl >= 0, $label . ' baseline PTTL ' . $beforePttl . ' does not establish a live expiry deadline.');
        requireCondition($afterPttl !== -2, $label . ' deleted a persisted key.');
        requireCondition($afterPttl !== -1, $label . ' removed TTL (PERSIST) from an expiring key.');
        requireCondition($afterPttl >= 0, $label . ' after PTTL ' . $afterPttl . ' does not establish a live expiry state.');

        $beforeDeadlineMin = $state['observedBeforeMs'] + $beforePttl;
        $beforeDeadlineMax = $state['observedAfterMs'] + $beforePttl + 1;
        $afterDeadlineMin = $after[$key]['observedBeforeMs'] + $afterPttl;
        $afterDeadlineMax = $after[$key]['observedAfterMs'] + $afterPttl + 1;
        if (max($beforeDeadlineMin, $afterDeadlineMin) > min($beforeDeadlineMax, $afterDeadlineMax)) {
            $direction = $afterDeadlineMin > $beforeDeadlineMax ? 'extended' : 'shortened';
            throw new RuntimeException(
                $label . ' ' . $direction . ' the expiry deadline (before PTTL ' . $beforePttl
                . 'ms over [' . $state['observedBeforeMs'] . ', ' . $state['observedAfterMs']
                . '], after PTTL ' . $afterPttl . 'ms over [' . $after[$key]['observedBeforeMs']
                . ', ' . $after[$key]['observedAfterMs'] . ']).',
            );
        }
    }
}

function expectRequirementFailure(callable $probe, string $fragment, string $label): void
{
    try {
        $probe();
    } catch (RuntimeException $exception) {
        requireCondition(
            str_contains($exception->getMessage(), $fragment),
            $label . ' rejected with an unexpected reason: ' . $exception->getMessage(),
        );

        return;
    }

    throw new RuntimeException($label . ' was accepted but must be rejected.');
}

/**
 * Permanent negative controls for the read-only snapshot detector itself. These
 * use synthetic observations, not Redis, so they cannot prove real Redis
 * malformed replies; they prove this harness rejects the regression predicates
 * it is responsible for.
 */
function verifyReadOnlySnapshotDetectorControls(): void
{
    $state = static fn(string $type, int $pttl, mixed $value, int $observedBeforeMs, int $observedAfterMs): array => [
        'type' => $type,
        'pttl' => $pttl,
        'observedBeforeMs' => $observedBeforeMs,
        'observedAfterMs' => $observedAfterMs,
        'value' => $value,
    ];
    requireReadOnlySnapshot(
        ['persistent' => $state('hash', -1, ['value' => '1'], 1_000, 1_001)],
        ['persistent' => $state('hash', -1, ['value' => '1'], 2_000, 2_001)],
        'snapshot detector persistent control',
    );
    requireReadOnlySnapshot(
        ['decaying' => $state('hash', 10_000, ['value' => '1'], 1_000, 1_002)],
        ['decaying' => $state('hash', 8_000, ['value' => '1'], 3_000, 3_002)],
        'snapshot detector natural-decay control',
    );
    expectRequirementFailure(
        static fn() => requireReadOnlySnapshot(
            ['short' => $state('hash', 10_000, ['value' => '1'], 1_000, 1_001)],
            ['short' => $state('hash', 100, ['value' => '1'], 1_000, 1_001)],
            'snapshot detector short-TTL regression',
        ),
        'shortened the expiry deadline',
        'snapshot detector small absolute shortening',
    );
    expectRequirementFailure(
        static fn() => requireReadOnlySnapshot(
            ['short' => $state('hash', 600_000, ['value' => '1'], 1_000, 1_001)],
            ['short' => $state('hash', 575_000, ['value' => '1'], 1_000, 1_001)],
            'snapshot detector large-TTL regression',
        ),
        'shortened the expiry deadline',
        'snapshot detector large absolute shortening',
    );
    expectRequirementFailure(
        static fn() => requireReadOnlySnapshot(
            ['extended' => $state('hash', 10_000, ['value' => '1'], 1_000, 1_001)],
            ['extended' => $state('hash', 11_000, ['value' => '1'], 1_000, 1_001)],
            'snapshot detector extension regression',
        ),
        'extended the expiry deadline',
        'snapshot detector TTL extension',
    );
    expectRequirementFailure(
        static fn() => requireReadOnlySnapshot(
            ['within' => $state('hash', 10_000, ['value' => '1'], 1_000, 1_001)],
            ['within' => $state('hash', 9_750, ['value' => '1'], 1_000, 1_001)],
            'snapshot detector sub-tolerance shortening regression',
        ),
        'shortened the expiry deadline',
        'snapshot detector shortening within the removed fixed allowance',
    );
    expectRequirementFailure(
        static fn() => requireReadOnlySnapshot(
            ['within' => $state('hash', 10_000, ['value' => '1'], 1_000, 1_001)],
            ['within' => $state('hash', 10_250, ['value' => '1'], 1_000, 1_001)],
            'snapshot detector sub-tolerance extension regression',
        ),
        'extended the expiry deadline',
        'snapshot detector extension within the removed fixed allowance',
    );
    expectRequirementFailure(
        static fn() => requireReadOnlySnapshot(
            ['missing-baseline' => $state('hash', -2, ['value' => '1'], 1_000, 1_001)],
            ['missing-baseline' => $state('hash', 10_000, ['value' => '1'], 2_000, 2_001)],
            'snapshot detector missing-baseline regression',
        ),
        'baseline PTTL -2',
        'snapshot detector missing baseline TTL',
    );
    expectRequirementFailure(
        static fn() => requireReadOnlySnapshot(
            ['missing-baseline' => $state('hash', -3, ['value' => '1'], 1_000, 1_001)],
            ['missing-baseline' => $state('hash', -3, ['value' => '1'], 2_000, 2_001)],
            'snapshot detector unreadable-baseline regression',
        ),
        'baseline PTTL -3',
        'snapshot detector unreadable baseline TTL',
    );
    expectRequirementFailure(
        static fn() => requireReadOnlySnapshot(
            ['missing-after' => $state('hash', 10_000, ['value' => '1'], 1_000, 1_001)],
            ['missing-after' => $state('hash', -2, ['value' => '1'], 2_000, 2_001)],
            'snapshot detector after-deletion regression',
        ),
        'deleted a persisted key',
        'snapshot detector after TTL -2',
    );
    expectRequirementFailure(
        static fn() => requireReadOnlySnapshot(
            ['missing-after' => $state('hash', 10_000, ['value' => '1'], 1_000, 1_001)],
            ['missing-after' => $state('hash', -3, ['value' => '1'], 2_000, 2_001)],
            'snapshot detector after-unreadable regression',
        ),
        'does not establish a live expiry state',
        'snapshot detector after TTL -3',
    );
    expectRequirementFailure(
        static fn() => requireReadOnlySnapshot(
            ['persist' => $state('hash', 10_000, ['value' => '1'], 1_000, 1_001)],
            ['persist' => $state('hash', -1, ['value' => '1'], 1_000, 1_001)],
            'snapshot detector PERSIST regression',
        ),
        'removed TTL',
        'snapshot detector PERSIST',
    );
    expectRequirementFailure(
        static fn() => requireReadOnlySnapshot(
            ['deleted' => $state('hash', 10_000, ['value' => '1'], 1_000, 1_001)],
            [],
            'snapshot detector deletion regression',
        ),
        'disappeared',
        'snapshot detector deletion',
    );
    expectRequirementFailure(
        static fn() => requireReadOnlySnapshot(
            ['type' => $state('hash', 10_000, ['value' => '1'], 1_000, 1_001)],
            ['type' => $state('string', 10_000, ['value' => '1'], 2_000, 2_001)],
            'snapshot detector type regression',
        ),
        'changed persisted key type',
        'snapshot detector type change',
    );
    expectRequirementFailure(
        static fn() => requireReadOnlySnapshot(
            ['content' => $state('hash', 10_000, ['value' => '1'], 1_000, 1_001)],
            ['content' => $state('hash', 10_000, ['value' => '2'], 2_000, 2_001)],
            'snapshot detector content regression',
        ),
        'changed persisted content',
        'snapshot detector content change',
    );
    expectRequirementFailure(
        static fn() => requireReadOnlySnapshot(
            ['clock' => $state('hash', 10_000, ['value' => '1'], 1_001, 1_000)],
            ['clock' => $state('hash', 10_000, ['value' => '1'], 2_000, 2_001)],
            'snapshot detector baseline-clock regression',
        ),
        'observation time moved backwards',
        'snapshot detector baseline clock regression',
    );
    expectRequirementFailure(
        static fn() => requireReadOnlySnapshot(
            ['clock' => $state('hash', 10_000, ['value' => '1'], 1_000, 1_001)],
            ['clock' => $state('hash', 10_000, ['value' => '1'], 2_001, 2_000)],
            'snapshot detector after-clock regression',
        ),
        'observation time moved backwards',
        'snapshot detector after clock regression',
    );

    $snapshotRedis = static fn(mixed $pttlReply, int $typeDelayMs = 0, int $pttlDelayMs = 0): object => new class ($pttlReply, $typeDelayMs, $pttlDelayMs) {
        public int $typeStartedMs = 0;
        public int $typeFinishedMs = 0;
        public int $pttlStartedMs = 0;
        public int $pttlFinishedMs = 0;

        public function __construct(
            private readonly mixed $pttlReply,
            private readonly int $typeDelayMs,
            private readonly int $pttlDelayMs,
        ) {}

        /** @param array<int|string, mixed> $command */
        public function execute(array $command): mixed
        {
            $op = strtoupper((string) ($command[0] ?? ''));
            if ($op === 'TYPE') {
                $this->typeStartedMs = monotonicMillis();
                if ($this->typeDelayMs > 0) {
                    usleep($this->typeDelayMs * 1_000);
                }
                $this->typeFinishedMs = monotonicMillis();
                return 'string';
            }
            if ($op === 'GET') {
                return 'v';
            }
            if ($op === 'PTTL') {
                $this->pttlStartedMs = monotonicMillis();
                if ($this->pttlDelayMs > 0) {
                    usleep($this->pttlDelayMs * 1_000);
                }
                $this->pttlFinishedMs = monotonicMillis();
                return $this->pttlReply;
            }
            return null;
        }
    };
    foreach (['null' => null, 'non-numeric' => 'oops', 'string-int' => '-1'] as $kind => $reply) {
        expectRequirementFailure(
            static fn() => redisStateSnapshot($snapshotRedis($reply), ['k']),
            'non-integer reply',
            'snapshot PTTL non-integer reply (' . $kind . ')',
        );
    }
    $persistentSnap = redisStateSnapshot($snapshotRedis(-1), ['k']);
    requireCondition($persistentSnap['k']['pttl'] === -1, 'snapshot PTTL native -1 was not preserved.');
    $delayedClient = $snapshotRedis(10_000, 5, 20);
    $delayedSnap = redisStateSnapshot($delayedClient, ['k']);
    requireCondition(
        $delayedClient->typeStartedMs < $delayedClient->typeFinishedMs
        && $delayedSnap['k']['observedBeforeMs'] >= $delayedClient->typeFinishedMs
        && $delayedSnap['k']['observedBeforeMs'] <= $delayedClient->pttlStartedMs
        && $delayedSnap['k']['observedAfterMs'] >= $delayedClient->pttlFinishedMs,
        'snapshot PTTL bracket did not isolate the PTTL read from preceding TYPE work.',
    );
}

/** Permanent negative controls for the strict Redis key inventory reader. */
function verifyRedisKeysDetectorControls(): void
{
    $inventory = static fn(mixed $reply): object => new class ($reply) {
        public function __construct(private readonly mixed $reply) {}

        /** @param array<int|string, mixed> $command */
        public function execute(array $command): mixed
        {
            return $this->reply;
        }
    };
    expectRequirementFailure(
        static fn() => redisKeys($inventory('not-an-array')),
        'list reply',
        'Redis key inventory non-array reply',
    );
    expectRequirementFailure(
        static fn() => redisKeys($inventory(['named' => 'key'])),
        'list reply',
        'Redis key inventory associative reply',
    );
    expectRequirementFailure(
        static fn() => redisKeys($inventory([null])),
        'non-string member',
        'Redis key inventory null member',
    );
    expectRequirementFailure(
        static fn() => redisKeys($inventory([1])),
        'non-string member',
        'Redis key inventory integer member',
    );
    requireCondition(redisKeys($inventory(['b', 'a'])) === ['a', 'b'], 'Redis key inventory valid control did not sort strings.');
}

verifyReadOnlySnapshotDetectorControls();
verifyRedisKeysDetectorControls();

/** Permanent negative and positive controls for CVH-1 material admission parity (D95). */
function verifyAdmissionParityDetectorControls(): void
{
    $outcome = static fn(string $decision, ?int $blockLevel, ?int $retryAfter, string $failureMode): array => [
        'decision' => $decision,
        'blockLevel' => $blockLevel,
        'retryAfter' => $retryAfter,
        'failureMode' => $failureMode,
    ];

    requireAdmissionMaterialParity(
        $outcome(RateLimitResultDTO::DECISION_ALLOW, 0, null, 'NORMAL'),
        $outcome(RateLimitResultDTO::DECISION_ALLOW, 0, null, 'NORMAL'),
        'admission parity allow control',
    );
    requireAdmissionMaterialParity(
        $outcome(RateLimitResultDTO::DECISION_SOFT_BLOCK, 1, 30, 'NORMAL'),
        $outcome(RateLimitResultDTO::DECISION_SOFT_BLOCK, 1, 30, 'NORMAL'),
        'admission parity soft-block control',
    );
    requireOpenAdmissionControl(
        $outcome(RateLimitResultDTO::DECISION_ALLOW, 0, null, 'NORMAL'),
        true,
        'admission open control',
    );

    expectRequirementFailure(
        static fn() => requireAdmissionMaterialParity(
            $outcome(RateLimitResultDTO::DECISION_SOFT_BLOCK, 1, 30, 'NORMAL'),
            $outcome(RateLimitResultDTO::DECISION_SOFT_BLOCK, 3, 120, 'NORMAL'),
            'admission parity block-level regression',
        ),
        'block-level parity failed',
        'admission parity class-equal different blockLevel/retryAfter',
    );
    expectRequirementFailure(
        static fn() => requireAdmissionMaterialParity(
            $outcome(RateLimitResultDTO::DECISION_SOFT_BLOCK, 1, 30, 'NORMAL'),
            $outcome(RateLimitResultDTO::DECISION_SOFT_BLOCK, 1, 120, 'NORMAL'),
            'admission parity retry-after regression',
        ),
        'retry-after parity failed',
        'admission parity class-equal different retryAfter',
    );
    expectRequirementFailure(
        static fn() => requireAdmissionMaterialParity(
            $outcome(RateLimitResultDTO::DECISION_ALLOW, 0, null, 'DEGRADED_MODE'),
            $outcome(RateLimitResultDTO::DECISION_ALLOW, 0, null, 'DEGRADED_MODE'),
            'admission parity both-error regression',
        ),
        'did not observe a NORMAL result',
        'admission parity both_error non-NORMAL',
    );
    expectRequirementFailure(
        static fn() => requireAdmissionMaterialParity(
            $outcome(RateLimitResultDTO::DECISION_ALLOW, 0, null, 'DEGRADED_MODE'),
            $outcome(RateLimitResultDTO::DECISION_ALLOW, 0, null, 'NORMAL'),
            'admission parity degraded-variant regression',
        ),
        'did not observe a NORMAL result',
        'admission parity degraded_variant',
    );
    expectRequirementFailure(
        static fn() => requireOpenAdmissionControl(
            $outcome(RateLimitResultDTO::DECISION_ALLOW, 0, null, 'DEGRADED_MODE'),
            true,
            'admission open-error degraded regression',
        ),
        'did not observe a NORMAL ALLOW with a permit',
        'admission open_error non-NORMAL',
    );
    expectRequirementFailure(
        static fn() => requireOpenAdmissionControl(
            $outcome(RateLimitResultDTO::DECISION_ALLOW, 0, null, 'NORMAL'),
            false,
            'admission open-error missing-permit regression',
        ),
        'did not observe a NORMAL ALLOW with a permit',
        'admission open_error missing permit',
    );

    $dummyContext = static fn(string $account, string $ip): RateLimitContextDTO => new RateLimitContextDTO($ip, 'Mozilla/5.0', $account);
    $throwingLimit = static function (RateLimitContextDTO $ctx, RateLimitCommand $cmd): RateLimitResultDTO {
        throw new RateLimiterException('injected invocation failure');
    };
    $bothThrowPropagated = false;
    try {
        playCvh1AdmissionSequence($throwingLimit, $dummyContext, 'both-throw-variant');
    } catch (RateLimiterException) {
        $bothThrowPropagated = true;
    }
    requireCondition($bothThrowPropagated, 'CVH-1 both_error exception was swallowed instead of propagating.');

    $openThrowPropagated = false;
    try {
        verifyOpenAdmissionProbe($throwingLimit, $dummyContext('open-probe', '198.51.100.99'), 'CVH-1 open control');
    } catch (RateLimiterException) {
        $openThrowPropagated = true;
    }
    requireCondition($openThrowPropagated, 'CVH-1 open_error exception was swallowed instead of propagating.');
}

verifyAdmissionParityDetectorControls();

function deleteRedisKeys(mixed $redis, array $keys): void
{
    foreach ($keys as $key) {
        $redis->execute(['DEL', $key]);
    }
}

$installPath = InstalledVersions::getInstallPath('maatify/php-rate-limiter');
requireCondition(is_string($installPath), 'Composer did not install maatify/php-rate-limiter.');
requireCondition(! is_link($installPath), 'The package was installed as a symlink.');
requireCondition(class_exists(RateLimiterBuilder::class), 'Production PSR-4 autoload is unavailable.');
requireCondition(! class_exists('Maatify\\RateLimiter\\Tests\\Support\\Clock\\FixedClock'), 'Package test namespace leaked into consumer.');

$host = getenv('REDIS_INTEGRATION_HOST');
$port = getenv('REDIS_INTEGRATION_PORT');
requireCondition(is_string($host) && is_string($port) && ctype_digit($port), 'Redis lifecycle variables are missing.');
$raw = new RespRedisCommandExecutor($host, (int) $port);
$raw->execute(['FLUSHDB']);
foreach ([':not-an-integer' . "\r\n", '$not-a-length' . "\r\n", '*not-an-array-length' . "\r\n"] as $malformedReply) {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
    requireCondition(is_array($pair), 'Unable to create RESP regression socket pair.');
    $reflection = new ReflectionClass(RespRedisCommandExecutor::class);
    /** @var RespRedisCommandExecutor $malformedExecutor */
    $malformedExecutor = $reflection->newInstanceWithoutConstructor();
    $socketProperty = $reflection->getProperty('socket');
    $socketProperty->setValue($malformedExecutor, $pair[0]);
    fwrite($pair[1], $malformedReply);
    $malformed = false;
    try {
        $malformedExecutor->execute(['PING']);
    } catch (RuntimeException) {
        $malformed = true;
    }
    fclose($pair[0]);
    fclose($pair[1]);
    requireCondition($malformed, 'Malformed RESP numeric field was accepted.');
}
$pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
requireCondition(is_array($pair), 'Unable to create RESP framing regression socket pair.');
$reflection = new ReflectionClass(RespRedisCommandExecutor::class);
/** @var RespRedisCommandExecutor $framingExecutor */
$framingExecutor = $reflection->newInstanceWithoutConstructor();
$socketProperty = $reflection->getProperty('socket');
$socketProperty->setValue($framingExecutor, $pair[0]);
fwrite($pair[1], "+PONG\n");
$framingMalformed = false;
try {
    $framingExecutor->execute(['PING']);
} catch (RuntimeException $exception) {
    $framingMalformed = true;
}
fclose($pair[0]);
fclose($pair[1]);
requireCondition($framingMalformed, 'Malformed RESP framing was accepted.');

$pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
requireCondition(is_array($pair), 'Unable to create RESP server-error regression socket pair.');
/** @var RespRedisCommandExecutor $serverErrorExecutor */
$serverErrorExecutor = $reflection->newInstanceWithoutConstructor();
$socketProperty->setValue($serverErrorExecutor, $pair[0]);
fwrite($pair[1], "-ERR server failure\r\n");
$serverError = false;
try {
    $serverErrorExecutor->execute(['PING']);
} catch (RateLimiterException $exception) {
    $serverError = true;
}
fclose($pair[0]);
fclose($pair[1]);
requireCondition($serverError, 'Redis server error reply was classified as transport failure.');

$pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
requireCondition(is_array($pair), 'Unable to create RESP EOF regression socket pair.');
/** @var RespRedisCommandExecutor $eofExecutor */
$eofExecutor = $reflection->newInstanceWithoutConstructor();
$socketProperty->setValue($eofExecutor, $pair[0]);
fwrite($pair[1], '$5' . "\r\nabc");
stream_socket_shutdown($pair[1], STREAM_SHUT_WR);
$transportEnded = false;
try {
    $eofExecutor->execute(['PING']);
} catch (BackendFailureException $exception) {
    $transportEnded = true;
}
fclose($pair[0]);
requireCondition($transportEnded, 'Determinable RESP EOF was not classified as backend transport failure.');
$recordRedisCommands = false;
$recordedRedisCommands = [];
$recordedSuccessfulRedisCommands = [];
$recordedEvalDiagnostics = [];
$executor = new CallableRedisCommandExecutor(static function (array $command) use ($raw, &$recordRedisCommands, &$recordedRedisCommands, &$recordedSuccessfulRedisCommands, &$recordedEvalDiagnostics): mixed {
    $isEval = strtoupper((string) ($command[0] ?? '')) === 'EVAL';
    $diagnosticIndex = null;
    if ($recordRedisCommands && $isEval) {
        $diagnosticIndex = count($recordedEvalDiagnostics);
        $recordedEvalDiagnostics[] = ['ordinal' => $diagnosticIndex + 1, 'callers' => diagnosticCallers(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS)), 'responseShape' => null];
    }
    if ($recordRedisCommands) {
        $recordedRedisCommands[] = $command;
    }

    try {
        $result = $raw->execute($command);
    } catch (Throwable $exception) {
        throw $exception;
    }
    if ($recordRedisCommands) {
        $recordedSuccessfulRedisCommands[] = $command;
    }
    if ($diagnosticIndex !== null) {
        $recordedEvalDiagnostics[$diagnosticIndex]['responseShape'] = diagnosticResponseShape($result);
    }

    return $result;
});
$store = new RedisFullCapabilityStore($executor, 'consumer-verification');
$signals = new RecordingFailureSignalEmitter();
$limiter = RateLimiterBuilder::fromFullCapabilityStore(new RateLimiterConfig('consumer-key', 'consumer-fingerprint', 'prod'), $store, $signals)
    ->withSimpleThrottlePolicy(new FixedWindowThrottlePolicy('consumer_simple_fixed_window', limit: 2, intervalSeconds: 60))
    ->build();
requireCondition($limiter instanceof RateLimiterRuntimeInterface, 'Full-capability Builder did not expose RateLimiterRuntimeInterface.');
requireCondition($limiter instanceof CompositeRateLimiterRuntimeInterface, 'Full-capability Builder did not expose CompositeRateLimiterRuntimeInterface.');
requireCondition($limiter instanceof SimpleRateLimiterInterface, 'Full-capability Builder did not expose SimpleRateLimiterInterface.');
$context = static function (string $subject, string $ip = '203.0.113.10', bool $trusted = false, ?string $correlation = null): RateLimitContextDTO {
    $account = str_starts_with($subject, 'spray-') ? 'consumer-spray-account' : 'consumer-account-' . $subject;
    return new RateLimitContextDTO($ip, 'Mozilla/5.0 consumer-verification-' . $subject, $account, ['device' => $subject], $trusted ? 'trusted-device' : null, $trusted, [], $trusted, $correlation);
};
$publicPunishmentDuration = static function (RateLimitResultDTO $hard): int {
    return match (min(6, max(1, $hard->blockLevel ?? 1))) {
        1 => 15,
        2 => 60,
        3 => 300,
        4 => 1800,
        5 => 21600,
        default => 86400,
    };
};
$checkPublicReentry = static function (RateLimiterRuntimeInterface $runtime, RateLimitContextDTO $context, string $policy): array {
    // Repeated checkOnly calls are observable public requests. Keep the
    // bounded post-wait verification deliberately small and identity-stable.
    for ($attempt = 0; $attempt < 2; $attempt++) {
        $check = $runtime->limit($context, RateLimitCommand::checkOnly($policy));
        $metadata = $check->metadata?->postPunishmentReentry;
        if ($check->decision === RateLimitResultDTO::DECISION_ALLOW && $metadata !== null) {
            return [$check, $metadata];
        }
        if ($attempt < 1) {
            sleep(2);
        }
    }
    throw new RuntimeException('Public re-entry did not become available after the shared bounded expiry wait: ' . json_encode(['lastCheck' => isset($check) ? resultShape($check) : null], JSON_THROW_ON_ERROR));
};
$sprayContext = static fn(string $correlation, bool $trusted = false): RateLimitContextDTO => new RateLimitContextDTO(
    '198.51.100.50',
    'Mozilla/5.0 consumer-verification-spray',
    'consumer-spray-account',
    ['device' => 'consumer-spray-device'],
    $trusted ? 'consumer-spray-device' : null,
    $trusted,
    [],
    $trusted,
    $correlation,
);
$rotationContext = static fn(string $scope): RateLimitContextDTO => new RateLimitContextDTO(
    '192.0.2.50',
    'Mozilla/5.0 consumer-verification-rotation',
    'consumer-rotation-' . $scope,
    ['device' => 'rotation-device', 'stable' => 'rotation-stable-fingerprint'],
    null,
    false,
    [],
    true,
);

$loginContext = $context('login');
$loginCheck = $limiter->limit($loginContext, RateLimitCommand::checkOnly('login_protection'));
$loginFailure = $limiter->limit($loginContext, RateLimitCommand::recordFailure('login_protection'));
requireCondition($loginCheck->decision === RateLimitResultDTO::DECISION_ALLOW, 'Fresh login check was not allowed: ' . json_encode(resultShape($loginCheck), JSON_THROW_ON_ERROR));
requireCondition($loginFailure->decision === RateLimitResultDTO::DECISION_ALLOW, 'First login failure was not allowed.');
$loginProgressContext = new RateLimitContextDTO('203.0.113.13', 'Mozilla/5.0 consumer-login-progression', 'consumer-login-progression', ['device' => 'consumer-login-progression']);
$loginProgression = [];
for ($attempt = 1; $attempt <= 6; $attempt++) {
    $loginProgression[] = $limiter->limit($loginProgressContext, RateLimitCommand::recordFailure('login_protection'));
    if ($loginProgression[array_key_last($loginProgression)]->decision === RateLimitResultDTO::DECISION_HARD_BLOCK) {
        break;
    }
}
$loginSuccessContext = new RateLimitContextDTO('203.0.113.14', 'Mozilla/5.0 consumer-login-success', 'consumer-login-success', ['device' => 'consumer-login-success']);
$loginSuccess = $limiter->limit($loginSuccessContext, RateLimitCommand::recordSuccess('login_protection'));
requireCondition($loginProgression[array_key_last($loginProgression)]->decision === RateLimitResultDTO::DECISION_HARD_BLOCK && $loginProgression[array_key_last($loginProgression)]->blockLevel >= 2, 'Default login failure progression did not reach L2 hard block.');
requireCondition($loginSuccess->decision === RateLimitResultDTO::DECISION_ALLOW, 'Clean login success command was not executable.');

$reentryLoginContext = $context('public-reentry-login', '203.0.113.15');
$reentryLoginHard = null;
for ($attempt = 1; $attempt <= 6; $attempt++) {
    $candidate = $limiter->limit($reentryLoginContext, RateLimitCommand::recordFailure('login_protection'));
    if ($candidate->decision === RateLimitResultDTO::DECISION_HARD_BLOCK) {
        $reentryLoginHard = $candidate;
        break;
    }
}
requireCondition($reentryLoginHard instanceof RateLimitResultDTO, 'Public Login re-entry fixture did not issue a hard block.');
requireCondition($reentryLoginHard->blockLevel === 2 && $reentryLoginHard->retryAfter === 60, 'Public Login newly-issued K4 L2 retryAfter must be 60 seconds: ' . json_encode(resultShape($reentryLoginHard), JSON_THROW_ON_ERROR));

$reentryOtpAccount = 'consumer-account-public-reentry-otp';
$reentryOtpContext = new RateLimitContextDTO('203.0.113.16', 'Mozilla/5.0 consumer-verification-public-reentry-otp', $reentryOtpAccount, ['device' => 'public-reentry-otp']);
for ($attempt = 1; $attempt <= 3; $attempt++) {
    // Keep the exact same unverified device identity for every OTP failure so
    // this proof exercises K4 only and cannot create an independent K2 churn
    // hard block through device rotation.
    $reentryOtpHard = $limiter->limit($reentryOtpContext, RateLimitCommand::recordFailure('otp_protection'));
    if ($reentryOtpHard->decision === RateLimitResultDTO::DECISION_HARD_BLOCK) {
        break;
    }
}
requireCondition(isset($reentryOtpHard) && $reentryOtpHard->decision === RateLimitResultDTO::DECISION_HARD_BLOCK, 'Public OTP re-entry fixture did not issue a hard block.');
requireCondition($reentryOtpHard->blockLevel === 3, 'Default OTP re-entry fixture did not reach the expected L3 punishment.');
requireCondition($reentryOtpHard->retryAfter === 300, 'Public OTP newly-issued K4 L3 retryAfter must be 300 seconds: ' . json_encode(resultShape($reentryOtpHard), JSON_THROW_ON_ERROR));

$customPolicy = new class extends \Maatify\RateLimiter\Config\LoginProtectionPolicy implements PostPunishmentReentryPolicyInterface {
    public function getName(): string
    {
        return 'consumer_custom_auth_k4';
    }
};
$customLimiter = RateLimiterBuilder::fromFullCapabilityStore(new RateLimiterConfig('consumer-custom-key', 'consumer-custom-fingerprint', 'prod'), $store, $signals)->withPolicy($customPolicy)->build();
requireCondition($customLimiter instanceof RateLimiterRuntimeInterface, 'Custom opt-in policy did not preserve the public runtime surface.');
$customContext = $context('public-reentry-custom', '203.0.113.17');
$customHard = null;
for ($attempt = 1; $attempt <= 6; $attempt++) {
    $customResult = $customLimiter->limit($customContext, RateLimitCommand::recordFailure('consumer_custom_auth_k4'));
    if ($customResult->decision === RateLimitResultDTO::DECISION_HARD_BLOCK) {
        $customHard = $customResult;
        break;
    }
}
requireCondition($customHard instanceof RateLimitResultDTO, 'Custom opt-in policy did not issue a hard block.');
requireCondition($customHard->retryAfter === 60, 'Custom newly-issued K4 L2 retryAfter must be 60 seconds: ' . json_encode(resultShape($customHard), JSON_THROW_ON_ERROR));
$customSemanticAuthPolicy = new class implements BlockPolicyInterface, PolicyCapabilityProviderInterface, FailureFallbackConfigurationProviderInterface {
    public function getName(): string
    {
        return 'consumer_custom_auth_semantics';
    }

    /** @return list<PolicyCapabilityEnum> */
    public function getCapabilities(): array
    {
        return [
            PolicyCapabilityEnum::CREDENTIAL_SPRAY,
            PolicyCapabilityEnum::DISTRIBUTED_ACCOUNT,
            PolicyCapabilityEnum::TRUSTED_AUTHENTICATION,
        ];
    }

    // Deliberately different from the official AUTHENTICATION_PRIMARY preset
    // (3/600, 20/600): this is a direct custom policy, not a preset consumer.
    public function getFailureFallbackConfiguration(): FailureFallbackConfigurationDTO
    {
        return new FailureFallbackConfigurationDTO([
            new FailureFallbackRuleDTO(FailureFallbackDimensionEnum::ACCOUNT, 5, 300),
            new FailureFallbackRuleDTO(FailureFallbackDimensionEnum::IP_PREFIX, 30, 300),
        ]);
    }

    public function getScoreThresholds(): PolicyThresholdsDTO
    {
        return new PolicyThresholdsDTO(
            k4: new ScoreThresholdsDTO(5, 8, 12),
        );
    }

    public function getScoreDeltas(): ScoreDeltasDTO
    {
        return new ScoreDeltasDTO(
            k1_spray: 5,
            k2_missing_fp: 4,
            k4_failure: 3,
            k4_repeated_missing_fp: 6,
            k5_failure: 2,
        );
    }

    public function getFailureMode(): string
    {
        return 'FAIL_CLOSED';
    }

    public function getBudgetConfig(): ?BudgetConfigDTO
    {
        return new BudgetConfigDTO(
            threshold: 20,
            block_level: 3,
            cooldown_seconds: 3600,
            trusted_session_floor_level: 2,
            precheck_enforcement: true,
            known_device_micro_cap: 8,
            recovery_collision_guard_enabled: false,
        );
    }
};
$customSemanticAuthLimiter = RateLimiterBuilder::fromFullCapabilityStore(new RateLimiterConfig('consumer-semantic-auth-key', 'consumer-semantic-auth-fingerprint', 'prod'), $store, $signals)->withPolicy($customSemanticAuthPolicy)->build();
$customSprayResults = [];
for ($index = 1; $index <= 5; $index++) {
    $customSprayResults[] = $customSemanticAuthLimiter->limit(
        new RateLimitContextDTO('203.0.113.19', 'Mozilla/5.0 consumer-custom-auth', 'consumer-custom-spray-' . $index, ['device' => 'stable']),
        RateLimitCommand::checkOnly('consumer_custom_auth_semantics'),
    );
}
requireCondition($customSprayResults[4]->decision === RateLimitResultDTO::DECISION_HARD_BLOCK, 'Custom auth capability policy did not execute the credential-spray branch.');

$customApiPolicy = new class implements BlockPolicyInterface, PolicyCapabilityProviderInterface, FailureFallbackConfigurationProviderInterface {
    public function getName(): string
    {
        return 'consumer_custom_api_overuse';
    }

    /** @return list<PolicyCapabilityEnum> */
    public function getCapabilities(): array
    {
        return [PolicyCapabilityEnum::API_OVERUSE];
    }

    // Deliberately different from the official API_OVERUSE preset (120/60,
    // 60/60): this is a direct custom policy, not a preset consumer.
    public function getFailureFallbackConfiguration(): FailureFallbackConfigurationDTO
    {
        return new FailureFallbackConfigurationDTO([
            new FailureFallbackRuleDTO(FailureFallbackDimensionEnum::IP_PREFIX, 200, 30),
            new FailureFallbackRuleDTO(FailureFallbackDimensionEnum::IP_PREFIX_NORMALIZED_USER_AGENT, 80, 30),
        ]);
    }

    public function getScoreThresholds(): PolicyThresholdsDTO
    {
        return new PolicyThresholdsDTO(
            k1: new ScoreThresholdsDTO(1000, 1000, 1000),
            k2: new ScoreThresholdsDTO(1000, 1000, 1000),
            k3: new ScoreThresholdsDTO(1, 1, 1),
        );
    }

    public function getScoreDeltas(): ScoreDeltasDTO
    {
        return new ScoreDeltasDTO(access: 1);
    }

    public function getFailureMode(): string
    {
        return 'FAIL_OPEN';
    }

    public function getBudgetConfig(): ?BudgetConfigDTO
    {
        return null;
    }
};
$customApiLimiter = RateLimiterBuilder::fromFullCapabilityStore(new RateLimiterConfig('consumer-custom-api-key', 'consumer-custom-api-fingerprint', 'prod'), $store, $signals)->withPolicy($customApiPolicy)->build();
$customApiContext = new RateLimitContextDTO('203.0.113.18', 'Mozilla/5.0 consumer-custom-api', null, []);
$customApiResult = $customApiLimiter->limit($customApiContext, new RateLimitCommand('consumer_custom_api_overuse', 121));
requireCondition($customApiResult->decision === RateLimitResultDTO::DECISION_HARD_BLOCK && $customApiResult->blockLevel === 2, 'Custom API-overuse capability policy did not execute the low-confidence K3-to-K2 remap branch.');
// All three public punishments are issued before one shared wait. This keeps
// the default OTP L3 proof intact while avoiding serial 60s + 300s + 60s waits.
$sharedWaitSeconds = max(
    $publicPunishmentDuration($reentryLoginHard),
    $publicPunishmentDuration($reentryOtpHard),
    $publicPunishmentDuration($customHard),
) + 1;
sleep($sharedWaitSeconds);

[$reentryLoginCheck, $reentryLoginMetadata] = $checkPublicReentry($limiter, $reentryLoginContext, 'login_protection');
$reentryLoginClaim = $limiter->claimPostPunishmentReentry($reentryLoginContext, 'login_protection', $reentryLoginMetadata->id);
$reentryLoginSecondClaim = $limiter->claimPostPunishmentReentry($reentryLoginContext, 'login_protection', $reentryLoginMetadata->id);
requireCondition($reentryLoginClaim && ! $reentryLoginSecondClaim, 'Public Login claim was not one-shot.');

[$reentryOtpCheck, $reentryOtpMetadata] = $checkPublicReentry($limiter, $reentryOtpContext, 'otp_protection');
$reentryOtpClaim = $limiter->claimPostPunishmentReentry($reentryOtpContext, 'otp_protection', $reentryOtpMetadata->id);
$reentryOtpSecondClaim = $limiter->claimPostPunishmentReentry($reentryOtpContext, 'otp_protection', $reentryOtpMetadata->id);
requireCondition($reentryOtpClaim && ! $reentryOtpSecondClaim, 'Public OTP claim was not one-shot.');

[$customCheck, $customMetadata] = $checkPublicReentry($customLimiter, $customContext, 'consumer_custom_auth_k4');
$customClaim = $customLimiter->claimPostPunishmentReentry($customContext, 'consumer_custom_auth_k4', $customMetadata->id);
$customSecondClaim = $customLimiter->claimPostPunishmentReentry($customContext, 'consumer_custom_auth_k4', $customMetadata->id);
requireCondition($customClaim && ! $customSecondClaim, 'Custom opt-in claim was not one-shot.');
$loginPersistenceContext = new RateLimitContextDTO('203.0.113.11', 'Mozilla/5.0 consumer-login-persistence', 'consumer-login-persistence', ['device' => 'consumer-login-persistence']);
$loginKeysBefore = redisKeys($raw);
$loginPersistenceResult = $limiter->limit($loginPersistenceContext, RateLimitCommand::recordFailure('login_protection'));
$loginKeysAfter = redisKeys($raw);
requireCondition($loginPersistenceResult->decision === RateLimitResultDTO::DECISION_ALLOW, 'Login persistence fixture did not remain allowed.');
requireCondition(count(newlyCreatedRedisKeys($loginKeysBefore, $loginKeysAfter)) > 0, 'Login failure did not persist scenario-local Redis state.');

$otp = $limiter->limit($context('otp'), RateLimitCommand::recordFailure('otp_protection'));
requireCondition($otp->decision === RateLimitResultDTO::DECISION_SOFT_BLOCK && $otp->blockLevel === 1, 'OTP default contract failed.');
$api = $limiter->limit($context('api'), RateLimitCommand::recordFailure('api_heavy_protection'));
requireCondition($api->decision === RateLimitResultDTO::DECISION_ALLOW, 'API Heavy default contract failed.');
$apiPersistenceContext = new RateLimitContextDTO('203.0.113.12', 'Mozilla/5.0 consumer-api-persistence', 'consumer-api-persistence', ['device' => 'consumer-api-persistence']);
$apiKeysBefore = redisKeys($raw);
$apiPersistenceResult = $limiter->limit($apiPersistenceContext, RateLimitCommand::recordFailure('api_heavy_protection'));
$apiKeysAfter = redisKeys($raw);
requireCondition($apiPersistenceResult->decision === RateLimitResultDTO::DECISION_ALLOW, 'API Heavy persistence fixture did not remain allowed.');
requireCondition(count(newlyCreatedRedisKeys($apiKeysBefore, $apiKeysAfter)) > 0, 'API Heavy request did not persist scenario-local Redis state.');

$spray = [];
$spray[] = $limiter->limit($sprayContext('spray-subject-1'), RateLimitCommand::checkOnly('login_protection'));
$spray[] = $limiter->limit($sprayContext('spray-subject-2'), RateLimitCommand::checkOnly('login_protection'));
$spray[] = $limiter->limit($sprayContext('spray-subject-3'), RateLimitCommand::checkOnly('login_protection'));
$spraySubjectFour = $limiter->limit($sprayContext('spray-subject-4'), RateLimitCommand::checkOnly('login_protection'));
$spraySuccess = $limiter->limit($sprayContext('spray-subject-4'), RateLimitCommand::recordSuccess('login_protection'));
$spray[] = $spraySubjectFour;
for ($index = 5; $index <= 5; $index++) {
    $spray[] = $limiter->limit($sprayContext('spray-subject-' . $index), RateLimitCommand::checkOnly('login_protection'));
}
requireCondition($spray[0]->decision === 'ALLOW' && $spray[1]->decision === 'ALLOW' && $spray[2]->decision === 'ALLOW' && $spraySubjectFour->decision === 'ALLOW', 'Credential spray early subjects changed: ' . json_encode(array_map('resultShape', $spray), JSON_THROW_ON_ERROR));
requireCondition($spraySuccess->decision === RateLimitResultDTO::DECISION_ALLOW, 'Spray lifecycle command triggered an early L2 result.');
requireCondition($spray[4]->decision === RateLimitResultDTO::DECISION_HARD_BLOCK && $spray[4]->blockLevel === 2, 'Credential spray threshold was not observed: ' . json_encode(resultShape($spray[4]), JSON_THROW_ON_ERROR));
$trusted = $limiter->limit($sprayContext('spray-subject-5', true), RateLimitCommand::checkOnly('login_protection'));
$untrustedFollowUp = $limiter->limit($sprayContext('spray-subject-follow-up'), RateLimitCommand::checkOnly('login_protection'));
requireCondition($trusted->decision === RateLimitResultDTO::DECISION_ALLOW, 'Trusted fifth spray subject was rejected solely by K1.');
requireCondition($untrustedFollowUp->decision === RateLimitResultDTO::DECISION_HARD_BLOCK && $untrustedFollowUp->blockLevel === 2, 'Untrusted follow-up did not observe the persisted K1 block.');
$trustedNonK1Context = new RateLimitContextDTO('198.51.100.51', 'Mozilla/5.0 consumer-verification-trusted-authoritative', 'consumer-trusted-authoritative-account', ['device' => 'consumer-trusted-authoritative-device']);
$authoritativeResults = [];
for ($attempt = 1; $attempt <= 6; $attempt++) {
    $authoritativeResults[] = $limiter->limit($trustedNonK1Context, RateLimitCommand::recordFailure('login_protection'));
    if ($authoritativeResults[array_key_last($authoritativeResults)]->decision === RateLimitResultDTO::DECISION_HARD_BLOCK) {
        break;
    }
}
$trustedNonK1TrustedContext = new RateLimitContextDTO('198.51.100.51', 'Mozilla/5.0 consumer-verification-trusted-authoritative', 'consumer-trusted-authoritative-account', ['device' => 'consumer-trusted-authoritative-device'], 'consumer-trusted-authoritative-device', true, [], true);
$trustedNonK1 = $limiter->limit($trustedNonK1TrustedContext, RateLimitCommand::checkOnly('login_protection'));
requireCondition($authoritativeResults[array_key_last($authoritativeResults)]->decision === RateLimitResultDTO::DECISION_HARD_BLOCK, 'Authoritative K4 fixture did not reach L2.');
requireCondition($trustedNonK1->decision === RateLimitResultDTO::DECISION_HARD_BLOCK && $trustedNonK1->blockLevel >= 2, 'Trusted traffic bypassed authoritative non-K1 enforcement: ' . json_encode(resultShape($trustedNonK1), JSON_THROW_ON_ERROR));

$rotationCases = [];
foreach (['outer-only' => ['old-outer', 'stable-fingerprint', 'new-outer', 'stable-fingerprint'], 'fingerprint-only' => ['stable-outer', 'old-fingerprint', 'stable-outer', 'new-fingerprint'], 'both' => ['old-both-outer', 'old-both-fingerprint', 'new-both-outer', 'new-both-fingerprint']] as $name => [$oldOuter, $oldFingerprint, $newOuter, $newFingerprint]) {
    $probeContext = $rotationContext($name);
    $probeBefore = redisKeys($raw);
    $probeOld = RateLimiterBuilder::fromFullCapabilityStore(new RateLimiterConfig($oldOuter, $oldFingerprint, 'prod'), $store, $signals)->build();
    $probeOld->limit($probeContext, RateLimitCommand::recordFailure('login_protection'));
    $probeOldKeys = newlyCreatedRedisKeys($probeBefore, redisKeys($raw));
    deleteRedisKeys($raw, $probeOldKeys);
    $probeNewBefore = redisKeys($raw);
    $probeNew = RateLimiterBuilder::fromFullCapabilityStore(new RateLimiterConfig($newOuter, $newFingerprint, 'prod'), $store, $signals)->build();
    $probeNew->limit($probeContext, RateLimitCommand::recordFailure('login_protection'));
    $probeNewKeys = newlyCreatedRedisKeys($probeNewBefore, redisKeys($raw));
    $previousOnlyKeys = array_values(array_diff($probeOldKeys, $probeNewKeys));
    $currentOnlyKeys = array_values(array_diff($probeNewKeys, $probeOldKeys));
    requireCondition(count($previousOnlyKeys) > 0 && count($currentOnlyKeys) > 0, $name . ' differential rotation probe did not isolate generation state.');
    deleteRedisKeys($raw, $probeNewKeys);
    $scenarioBefore = redisKeys($raw);
    $old = RateLimiterBuilder::fromFullCapabilityStore(new RateLimiterConfig($oldOuter, $oldFingerprint, 'prod'), $store, $signals)->build();
    $old->limit($probeContext, RateLimitCommand::recordFailure('login_protection'));
    $scenarioOldKeys = newlyCreatedRedisKeys($scenarioBefore, redisKeys($raw));
    $previousRotationKeys = array_values(array_intersect($scenarioOldKeys, $previousOnlyKeys));
    $previousRotationState = redisStateSnapshot($raw, $previousRotationKeys);
    $previousScoreStates = findScoreStates($previousRotationState);
    $previousK5Score = null;
    foreach ($previousScoreStates as $scoreState) {
        if ((int) $scoreState['state']['value'] === 2) {
            $previousK5Score = $scoreState;
            break;
        }
    }
    requireCondition($previousK5Score !== null, $name . ' old public failure did not persist the expected K5 contribution of 2.');
    $rotated = RateLimiterBuilder::fromFullCapabilityStore(new RateLimiterConfig($newOuter, $newFingerprint, 'prod', $oldOuter, $oldFingerprint), $store, $signals)->build();
    $rotationCases[$name] = resultShape($rotated->limit($probeContext, RateLimitCommand::recordFailure('login_protection')));
    requireCondition(count(array_intersect($currentOnlyKeys, redisKeys($raw))) > 0, $name . ' rotation did not create Current generation state.');
    $currentRotationState = redisStateSnapshot($raw, $currentOnlyKeys);
    $currentScoreValues = array_map(static fn(array $scoreState): int => (int) $scoreState['state']['value'], findScoreStates($currentRotationState));
    requireCondition(in_array(4, $currentScoreValues, true), $name . ' Current K5 score was not a continuation from 2 to 4 after the rotated failure.');
    $previousK5After = redisStateSnapshot($raw, [$previousK5Score['key']]);
    requireReadOnlySnapshot([$previousK5Score['key'] => $previousRotationState[$previousK5Score['key']]], $previousK5After, $name . ' exact Previous K5 score state');
    requireReadOnlySnapshot($previousRotationState, redisStateSnapshot($raw, $previousRotationKeys), $name . ' generation-distinct Previous state');
}

$budgetContext = new RateLimitContextDTO('192.0.2.80', 'Mozilla/5.0 consumer-budget', 'consumer-budget-account', ['device' => 'consumer-budget-device']);
$budgetKeysBefore = redisKeys($raw);
$budgetOld = RateLimiterBuilder::fromFullCapabilityStore(new RateLimiterConfig('budget-old-key', 'budget-old-fingerprint', 'prod'), $store, $signals)->build();
$budgetOld->limit($budgetContext, RateLimitCommand::recordFailure('login_protection'));
$budgetKeysAfterOld = redisKeys($raw);
$previousBudgetKeys = newlyCreatedRedisKeys($budgetKeysBefore, $budgetKeysAfterOld);
$previousBudget = findBudgetState($raw, $previousBudgetKeys, 1);
requireCondition($previousBudget !== null, 'Previous budget state was not persisted.');
$previousBudgetSnapshotBefore = redisStateSnapshot($raw, [$previousBudget['key']]);
$budgetNew = RateLimiterBuilder::fromFullCapabilityStore(new RateLimiterConfig('budget-new-key', 'budget-new-fingerprint', 'prod', 'budget-old-key', 'budget-old-fingerprint'), $store, $signals)->build();
$budgetNew->limit($budgetContext, RateLimitCommand::recordFailure('login_protection'));
$budgetKeysAfterNew = redisKeys($raw);
$currentBudgetKeys = newlyCreatedRedisKeys($budgetKeysAfterOld, $budgetKeysAfterNew);
$currentBudget = findBudgetState($raw, $currentBudgetKeys, 2);
requireCondition($currentBudget !== null, 'Current budget state was not created during migration.');
$budgetNew->limit($budgetContext, RateLimitCommand::recordFailure('login_protection'));
$currentBudget = findBudgetState($raw, [$currentBudget['key']], 3);
requireCondition($currentBudget !== null, 'Current budget state did not advance on the current generation.');
$previousBudgetMap = $previousBudget['state'];
$currentBudgetMap = $currentBudget['state'];
requireCondition((int) ($previousBudgetMap['count'] ?? -1) === 1, 'Previous budget count was not 1.');
requireCondition((int) ($currentBudgetMap['count'] ?? -1) === 3, 'Current budget count was not 3.');
requireCondition(($currentBudgetMap['epochStart'] ?? null) === ($previousBudgetMap['epochStart'] ?? null), 'Budget migration did not preserve epochStart.');
requireCondition(redisHashMap($raw->execute(['HGETALL', $previousBudget['key']])) === $previousBudgetMap, 'Previous budget state was modified during migration.');
requireReadOnlySnapshot($previousBudgetSnapshotBefore, redisStateSnapshot($raw, [$previousBudget['key']]), 'Previous budget state');

$simpleThrottleSubject = 'consumer-simple-fixed-window-subject';
$simpleKeysBefore = redisKeys($raw);
$simpleFirst = $limiter->consume('consumer_simple_fixed_window', $simpleThrottleSubject);
$simpleSecond = $limiter->consume('consumer_simple_fixed_window', $simpleThrottleSubject);
$simpleThird = $limiter->consume('consumer_simple_fixed_window', $simpleThrottleSubject);
requireCondition($simpleFirst->allowed && $simpleFirst->remaining === 1 && $simpleFirst->limit === 2, 'Simple throttle consume #1 was not allowed with remaining=1.');
requireCondition($simpleSecond->allowed && $simpleSecond->remaining === 0, 'Simple throttle consume #2 was not allowed with remaining=0.');
requireCondition(! $simpleThird->allowed && $simpleThird->remaining === 0, 'Simple throttle consume #3 was not denied.');
requireCondition(($simpleThird->retryAfter ?? 0) > 0, 'Simple throttle denial did not return a positive retryAfter.');
requireCondition($simpleFirst->resetAt === $simpleSecond->resetAt && $simpleSecond->resetAt === $simpleThird->resetAt, 'Simple throttle resetAt was not stable across consumes.');
requireCondition(
    $simpleFirst->failureMode === SimpleRateLimitResultDTO::NORMAL && $simpleThird->failureMode === SimpleRateLimitResultDTO::NORMAL,
    'Simple throttle failureMode was not NORMAL.',
);
$simpleKeysAfter = redisKeys($raw);
$simpleNewKeys = newlyCreatedRedisKeys($simpleKeysBefore, $simpleKeysAfter);
requireCondition(count($simpleNewKeys) === 1, 'Simple throttle consume did not persist exactly one new Redis key.');
foreach ($simpleNewKeys as $simpleKey) {
    requireCondition(! str_contains($simpleKey, $simpleThrottleSubject), 'Raw simple-throttle subject leaked into a Redis key.');
}

$weightedThrottleSubject = 'consumer-simple-fixed-window-weighted-subject';
$weightedBuilder = RateLimiterBuilder::fromFullCapabilityStore(new RateLimiterConfig('consumer-weighted-key', 'consumer-weighted-fingerprint', 'prod'), $store, $signals)
    ->withSimpleThrottlePolicy(new FixedWindowThrottlePolicy('consumer_simple_weighted', limit: 10, intervalSeconds: 60))
;
$weightedLimiter = $weightedBuilder->build();
$weightedFirst = $weightedLimiter->consume('consumer_simple_weighted', $weightedThrottleSubject, 2);
$weightedSecond = $weightedLimiter->consume('consumer_simple_weighted', $weightedThrottleSubject, 3);
$weightedDenied = $weightedLimiter->consume('consumer_simple_weighted', $weightedThrottleSubject, 6);
requireCondition($weightedFirst->allowed && $weightedFirst->remaining === 8, 'Weighted simple throttle cost=2 did not return remaining=8.');
requireCondition($weightedSecond->allowed && $weightedSecond->remaining === 5, 'Weighted simple throttle cost=3 did not accumulate to remaining=5.');
requireCondition(! $weightedDenied->allowed && $weightedDenied->remaining === 0, 'Weighted simple throttle crossing consume was not denied with remaining=0.');
requireCondition($weightedFirst->resetAt === $weightedSecond->resetAt && $weightedSecond->resetAt === $weightedDenied->resetAt, 'Weighted simple throttle resetAt was not stable.');
$weightedSnapshot = $weightedBuilder->buildOperationalReader()->readSimpleThrottle('consumer_simple_weighted', $weightedThrottleSubject);
requireCondition($weightedSnapshot->count === 11, 'Weighted simple throttle persisted count was not 11.');
requireCondition($weightedSnapshot->remaining === 0, 'Weighted simple throttle operational remaining was not zero.');

$unknownSimplePolicyRejected = false;
try {
    $limiter->consume('consumer_never_registered_simple_policy', $simpleThrottleSubject);
} catch (RateLimiterException) {
    $unknownSimplePolicyRejected = true;
}
requireCondition($unknownSimplePolicyRejected, 'An unregistered simple throttle policy name did not raise RateLimiterException.');

$simpleRotationSubject = 'consumer-simple-fixed-window-rotation-subject';
$simpleRotationKeysBefore = redisKeys($raw);
$simpleOldLimiter = RateLimiterBuilder::fromFullCapabilityStore(new RateLimiterConfig('simple-old-key', 'simple-old-fingerprint', 'prod'), $store, $signals)
    ->withSimpleThrottlePolicy(new FixedWindowThrottlePolicy('consumer_simple_rotation', limit: 2, intervalSeconds: 60))
    ->build();
$simpleOldResult = $simpleOldLimiter->consume('consumer_simple_rotation', $simpleRotationSubject);
requireCondition($simpleOldResult->allowed, 'Old-generation simple throttle consume was not allowed.');
$simpleRotationKeysAfterOld = redisKeys($raw);
$simplePreviousKeys = newlyCreatedRedisKeys($simpleRotationKeysBefore, $simpleRotationKeysAfterOld);
requireCondition(count($simplePreviousKeys) === 1, 'Old-generation simple throttle did not persist exactly one key.');
$simplePreviousKey = $simplePreviousKeys[0];
$simplePreviousStateBefore = redisHashMap($raw->execute(['HGETALL', $simplePreviousKey]));
$simplePreviousSnapshotBefore = redisStateSnapshot($raw, [$simplePreviousKey]);

$simpleRotatedLimiter = RateLimiterBuilder::fromFullCapabilityStore(
    new RateLimiterConfig('simple-new-key', 'simple-new-fingerprint', 'prod', 'simple-old-key', 'simple-old-fingerprint'),
    $store,
    $signals,
)
    ->withSimpleThrottlePolicy(new FixedWindowThrottlePolicy('consumer_simple_rotation', limit: 2, intervalSeconds: 60))
    ->build();
$simpleMigrated = $simpleRotatedLimiter->consume('consumer_simple_rotation', $simpleRotationSubject);
requireCondition(
    $simpleMigrated->allowed && $simpleMigrated->remaining === 0,
    'Rotated simple throttle consume did not seed Previous(1) + 1 = 2 into Current.',
);
$simpleRotationKeysAfterNew = redisKeys($raw);
$simpleCurrentKeys = newlyCreatedRedisKeys($simpleRotationKeysAfterOld, $simpleRotationKeysAfterNew);
requireCondition(count($simpleCurrentKeys) === 1, 'Rotation migration did not create exactly one new Current key.');
$simplePreviousStateAfter = redisHashMap($raw->execute(['HGETALL', $simplePreviousKey]));
requireCondition($simplePreviousStateAfter === $simplePreviousStateBefore, 'Previous simple-throttle state was modified during migration.');
requireReadOnlySnapshot($simplePreviousSnapshotBefore, redisStateSnapshot($raw, [$simplePreviousKey]), 'Previous simple-throttle state');

$failureRaw = new RespRedisCommandExecutor($host, (int) $port);
$failureExecutor = new CallableRedisCommandExecutor(static function (array $command) use ($failureRaw): mixed {
    if (strtoupper((string) ($command[0] ?? '')) === 'EVAL' && ! isCircuitStateRead($command)) {
        throw new BackendFailureException('controlled consumer backend failure');
    }
    return $failureRaw->execute($command);
});
$failureStore = new RedisFullCapabilityStore($failureExecutor, 'consumer-failure-semantics');
$failureSignals = new RecordingFailureSignalEmitter();
$failureLimiter = RateLimiterBuilder::fromFullCapabilityStore(new RateLimiterConfig('failure-key', 'failure-fingerprint', 'prod'), $failureStore, $failureSignals)
    ->withSimpleThrottlePolicy(new FixedWindowThrottlePolicy('consumer_simple_failure', limit: 2, intervalSeconds: 60))
    ->build();
$failureContext = new RateLimitContextDTO('192.0.2.91', 'Mozilla/5.0 consumer-failure', 'consumer-failure-account', ['device' => 'consumer-failure-device']);
$loginFailureMode = $failureLimiter->limit($failureContext, RateLimitCommand::checkOnly('login_protection'));
$otpFailureMode = $failureLimiter->limit($failureContext, RateLimitCommand::checkOnly('otp_protection'));
$apiFailureMode = $failureLimiter->limit($failureContext, RateLimitCommand::checkOnly('api_heavy_protection'));
requireCondition($loginFailureMode->decision === RateLimitResultDTO::DECISION_HARD_BLOCK && $loginFailureMode->failureMode === 'FAIL_CLOSED', 'Login backend failure did not fail closed.');
requireCondition($otpFailureMode->decision === RateLimitResultDTO::DECISION_HARD_BLOCK && $otpFailureMode->failureMode === 'FAIL_CLOSED', 'OTP backend failure did not fail closed.');
requireCondition($apiFailureMode->decision === RateLimitResultDTO::DECISION_ALLOW && $apiFailureMode->failureMode === 'FAIL_OPEN', 'API Heavy backend failure did not fail open.');
$simpleFailureResult = $failureLimiter->consume('consumer_simple_failure', 'consumer-simple-failure-subject');
requireCondition(
    ! $simpleFailureResult->allowed
    && $simpleFailureResult->failureMode === SimpleRateLimitResultDTO::FAIL_CLOSED
    && $simpleFailureResult->retryAfter === null
    && $simpleFailureResult->resetAt === null,
    'Simple throttle backend failure (RuntimeException) did not fail closed.',
);

// Server-side command replies remain explicit package exceptions and do not
// become operational backend failures merely because they came from Redis.
$rateLimiterExceptionFailureRaw = new RespRedisCommandExecutor($host, (int) $port);
$rateLimiterExceptionFailureExecutor = new CallableRedisCommandExecutor(static function (array $command) use ($rateLimiterExceptionFailureRaw): mixed {
    if (strtoupper((string) ($command[0] ?? '')) === 'EVAL') {
        throw new RateLimiterException('simulated store-internal contract violation');
    }
    return $rateLimiterExceptionFailureRaw->execute($command);
});
$rateLimiterExceptionFailureStore = new RedisFullCapabilityStore($rateLimiterExceptionFailureExecutor, 'consumer-failure-semantics-rle');
$rateLimiterExceptionFailureLimiter = RateLimiterBuilder::fromFullCapabilityStore(new RateLimiterConfig('failure-rle-key', 'failure-rle-fingerprint', 'prod'), $rateLimiterExceptionFailureStore, $failureSignals)
    ->withSimpleThrottlePolicy(new FixedWindowThrottlePolicy('consumer_simple_failure_rle', limit: 2, intervalSeconds: 60))
    ->build();
// #185 F-185-21 (LT-185-21): a store's RateLimiterException is not a backend failure; simple throttling propagates it.
$simpleRateLimiterExceptionPropagated = false;
try {
    $rateLimiterExceptionFailureLimiter->consume('consumer_simple_failure_rle', 'consumer-simple-failure-rle-subject');
} catch (RateLimiterException $exception) {
    $simpleRateLimiterExceptionPropagated = $exception->getMessage() === 'simulated store-internal contract violation';
}
requireCondition($simpleRateLimiterExceptionPropagated, 'Simple throttle converted a store RateLimiterException into FAIL_CLOSED.');

$untypedSignals = new RecordingFailureSignalEmitter();
$untypedExecutor = new CallableRedisCommandExecutor(static function (array $command): mixed {
    throw new RuntimeException('untyped consumer executor failure');
});
$untypedLimiter = RateLimiterBuilder::fromFullCapabilityStore(
    new RateLimiterConfig('failure-untyped-key', 'failure-untyped-fingerprint', 'prod'),
    new RedisFullCapabilityStore($untypedExecutor, 'consumer-untyped-executor'),
    $untypedSignals,
)->build();
$untypedPropagated = false;
try {
    $untypedLimiter->limit($failureContext, RateLimitCommand::checkOnly('api_heavy_protection'));
} catch (RuntimeException $exception) {
    $untypedPropagated = $exception->getMessage() === 'untyped consumer executor failure';
}
requireCondition($untypedPropagated && $untypedSignals->signals() === [], 'Untyped executor failure was converted into score fallback.');

$typeErrorSignals = new RecordingFailureSignalEmitter();
$typeErrorExecutor = new CallableRedisCommandExecutor(static function (array $command): mixed {
    throw new TypeError('consumer programming failure');
});
$typeErrorLimiter = RateLimiterBuilder::fromFullCapabilityStore(
    new RateLimiterConfig('failure-type-error-key', 'failure-type-error-fingerprint', 'prod'),
    new RedisFullCapabilityStore($typeErrorExecutor, 'consumer-type-error-executor'),
    $typeErrorSignals,
)->build();
$typeErrorPropagated = false;
try {
    $typeErrorLimiter->limit($failureContext, RateLimitCommand::checkOnly('api_heavy_protection'));
} catch (TypeError $exception) {
    $typeErrorPropagated = $exception->getMessage() === 'consumer programming failure';
}
requireCondition($typeErrorPropagated && $typeErrorSignals->signals() === [], 'TypeError was converted into score fallback.');

$customPrimaryPolicy = new class extends \Maatify\RateLimiter\Config\LoginProtectionPolicy {
    public function getName(): string
    {
        return 'consumer_custom_primary_fallback';
    }
};
// Fallback windows are fixed buckets (floor(now / window)). A controlled clock
// keeps each cap-boundary loop below inside one bucket instead of depending on
// where the wall clock falls; the bucket rollover is checked explicitly.
$fallbackClock = new FixedClock(new DateTimeImmutable('now', new DateTimeZone('UTC')));
$customPrimaryLimiter = RateLimiterBuilder::fromFullCapabilityStore(new RateLimiterConfig('failure-primary-key', 'failure-primary-fingerprint', 'prod'), $failureStore, $failureSignals)->withPolicy($customPrimaryPolicy)->withClock($fallbackClock)->build();
$customPrimaryFallback = [];
for ($attempt = 1; $attempt <= 7; $attempt++) {
    $customPrimaryFallback[] = $customPrimaryLimiter->limit($failureContext, RateLimitCommand::checkOnly('consumer_custom_primary_fallback'));
}
requireCondition($customPrimaryFallback[3]->decision === RateLimitResultDTO::DECISION_ALLOW && $customPrimaryFallback[3]->failureMode === 'DEGRADED_MODE', 'Custom primary-auth policy did not enter its typed fallback profile.');
requireCondition($customPrimaryFallback[6]->decision === RateLimitResultDTO::DECISION_HARD_BLOCK, 'Custom primary-auth fallback did not enforce its account cap.');

$customStepUpPolicy = new class extends \Maatify\RateLimiter\Config\OtpProtectionPolicy {
    public function getName(): string
    {
        return 'consumer_custom_step_up_fallback';
    }
};
$customStepUpLimiter = RateLimiterBuilder::fromFullCapabilityStore(new RateLimiterConfig('failure-step-up-key', 'failure-step-up-fingerprint', 'prod'), $failureStore, $failureSignals)->withPolicy($customStepUpPolicy)->withClock($fallbackClock)->build();
$customStepUpFallback = [];
for ($attempt = 1; $attempt <= 6; $attempt++) {
    $customStepUpFallback[] = $customStepUpLimiter->limit($failureContext, RateLimitCommand::checkOnly('consumer_custom_step_up_fallback'));
}
requireCondition($customStepUpFallback[3]->decision === RateLimitResultDTO::DECISION_ALLOW && $customStepUpFallback[3]->failureMode === 'DEGRADED_MODE', 'Custom step-up policy did not enter its typed fallback profile.');
requireCondition($customStepUpFallback[5]->decision === RateLimitResultDTO::DECISION_HARD_BLOCK, 'Custom step-up fallback did not enforce its account cap.');

// Direct custom policies with generic typed fallback configuration values that
// differ from every official preset (5/300 + 30/300 for auth; 200/30 + 80/30
// for API), proven through the same public production path and the same
// bounded-fallback runtime as the official presets above.
$customSemanticAuthFailureLimiter = RateLimiterBuilder::fromFullCapabilityStore(new RateLimiterConfig('failure-custom-auth-key', 'failure-custom-auth-fingerprint', 'prod'), $failureStore, $failureSignals)->withPolicy($customSemanticAuthPolicy)->withClock($fallbackClock)->build();
$customSemanticAuthFallback = [];
for ($attempt = 1; $attempt <= 9; $attempt++) {
    $customSemanticAuthFallback[] = $customSemanticAuthFailureLimiter->limit($failureContext, RateLimitCommand::checkOnly('consumer_custom_auth_semantics'));
}
requireCondition($customSemanticAuthFallback[2]->decision === RateLimitResultDTO::DECISION_ALLOW && $customSemanticAuthFallback[2]->failureMode === 'DEGRADED_MODE', 'Custom auth policy did not enter its own typed fallback configuration.');
requireCondition($customSemanticAuthFallback[6]->decision === RateLimitResultDTO::DECISION_ALLOW, 'Custom auth fallback did not honor its own 5-request account cap.');
requireCondition($customSemanticAuthFallback[7]->decision === RateLimitResultDTO::DECISION_HARD_BLOCK, 'Custom auth fallback did not enforce its own account cap boundary.');

$customApiFailureLimiter = RateLimiterBuilder::fromFullCapabilityStore(new RateLimiterConfig('failure-custom-api-key', 'failure-custom-api-fingerprint', 'prod'), $failureStore, $failureSignals)->withPolicy($customApiPolicy)->withClock($fallbackClock)->build();
$customApiFallbackContext = new RateLimitContextDTO('192.0.2.93', 'Mozilla/5.0 consumer-custom-api-fallback', null, []);
$customApiFallback = [];
for ($attempt = 1; $attempt <= 81; $attempt++) {
    $customApiFallback[] = $customApiFailureLimiter->limit($customApiFallbackContext, RateLimitCommand::checkOnly('consumer_custom_api_overuse'));
}
requireCondition($customApiFallback[79]->decision === RateLimitResultDTO::DECISION_ALLOW, 'Custom API fallback did not honor its own 80-request IP+UA cap.');
requireCondition($customApiFallback[80]->decision === RateLimitResultDTO::DECISION_HARD_BLOCK, 'Custom API fallback did not enforce its own IP+UA cap boundary.');
$fallbackClock->setNow($fallbackClock->now()->modify('+30 seconds'));
$customApiFallbackNextWindow = $customApiFailureLimiter->limit($customApiFallbackContext, RateLimitCommand::checkOnly('consumer_custom_api_overuse'));
requireCondition(
    $customApiFallbackNextWindow->decision === RateLimitResultDTO::DECISION_ALLOW && $customApiFallbackNextWindow->failureMode === 'DEGRADED_MODE',
    'Custom API fallback did not admit again in its next 30-second IP+UA window.',
);

$circuitDown = true;
$circuitEvalCalls = 0;
$circuitExecutor = new CallableRedisCommandExecutor(static function (array $command) use (&$circuitDown, &$circuitEvalCalls, $raw): mixed {
    $name = strtoupper((string) ($command[0] ?? ''));
    if ($name === 'EVAL' && ! isCircuitStateRead($command)) {
        $circuitEvalCalls++;
        if ($circuitDown) {
            throw new BackendFailureException('controlled circuit backend failure');
        }
    }
    if ($name === 'PING' && $circuitDown) {
        throw new BackendFailureException('controlled circuit health failure');
    }
    return $raw->execute($command);
});
$circuitStore = new RedisFullCapabilityStore($circuitExecutor, 'consumer-circuit');
$circuitSignals = new RecordingFailureSignalEmitter();
$circuitClock = new FixedClock(new DateTimeImmutable('now', new DateTimeZone('UTC')));
$circuitLimiter = RateLimiterBuilder::fromFullCapabilityStore(new RateLimiterConfig('circuit-key', 'circuit-fingerprint', 'prod'), $circuitStore, $circuitSignals)->withClock($circuitClock)->build();
$circuitContext = new RateLimitContextDTO('192.0.2.92', 'Mozilla/5.0 consumer-circuit', 'consumer-circuit-account', ['device' => 'consumer-circuit-device']);
for ($attempt = 1; $attempt <= 3; $attempt++) {
    $circuitLimiter->limit($circuitContext, RateLimitCommand::checkOnly('api_heavy_protection'));
}
$evalCallsAtOpen = $circuitEvalCalls;
$openGuardResult = $circuitLimiter->limit($circuitContext, RateLimitCommand::checkOnly('api_heavy_protection'));
requireCondition($openGuardResult->failureMode === 'DEGRADED_MODE' && $circuitEvalCalls === $evalCallsAtOpen, 'OPEN circuit executed normal Redis workload.');
$circuitDown = false;
$circuitClock->setNow($circuitClock->now()->modify('+301 seconds'));
$halfOpenResult = $circuitLimiter->limit($circuitContext, RateLimitCommand::checkOnly('api_heavy_protection'));
requireCondition($halfOpenResult->failureMode === 'DEGRADED_MODE', 'Healthy recovery probe did not enter HALF_OPEN.');
$circuitClock->setNow($circuitClock->now()->modify('+121 seconds'));
$closedResult = $circuitLimiter->limit($circuitContext, RateLimitCommand::checkOnly('api_heavy_protection'));
requireCondition($closedResult->failureMode === 'NORMAL' && $circuitEvalCalls > $evalCallsAtOpen, 'Circuit did not close after the healthy interval.');
$circuitSignalTypes = array_values(array_map(static fn($signal): string => $signal->type, $circuitSignals->signals()));
requireCondition(count($circuitSignalTypes) === 2 && $circuitSignalTypes === ['CB_OPENED', 'CB_RECOVERED'], 'Circuit transition signals were not emitted exactly once.');

// Issue #91 / DEC-018: real ext-redis rawCommand() PING representation must be healthy.
requireCondition(extension_loaded('redis') && class_exists(\Redis::class), 'ext-redis is required for the Issue #91 compatibility proof and is not loaded.');
$phpRedis = new \Redis();
requireCondition($phpRedis->connect($host, (int) $port, 5.0), 'ext-redis could not connect to the orchestrated Redis service.');
$phpRedisPing = $phpRedis->rawCommand('PING');
requireCondition($phpRedisPing === true || $phpRedisPing === 'PONG', 'Unexpected ext-redis PING representation: ' . get_debug_type($phpRedisPing));
$phpRedisDown = false;
$phpRedisCircuitKeys = [];
$phpRedisExecutor = new CallableRedisCommandExecutor(static function (array $command) use ($phpRedis, &$phpRedisDown, &$phpRedisCircuitKeys): mixed {
    $name = strtoupper((string) $command[0]);
    if (isCircuitStateRead($command)) {
        $phpRedisCircuitKeys[] = (string) $command[3];
    }
    if ($phpRedisDown && (($name === 'EVAL' && ! isCircuitStateRead($command)) || $name === 'PING')) {
        throw new BackendFailureException('controlled ext-redis backend failure');
    }
    return $phpRedis->rawCommand((string) $command[0], ...array_slice($command, 1));
});
$phpRedisStore = new RedisFullCapabilityStore($phpRedisExecutor, 'consumer-ext-redis');
$phpRedisClock = new FixedClock(new DateTimeImmutable('now', new DateTimeZone('UTC')));
$phpRedisSignals = new RecordingFailureSignalEmitter();
$phpRedisLimiter = RateLimiterBuilder::fromFullCapabilityStore(new RateLimiterConfig('ext-redis-key', 'ext-redis-fingerprint', 'prod'), $phpRedisStore, $phpRedisSignals)->withClock($phpRedisClock)->build();
$phpRedisContext = new RateLimitContextDTO('192.0.2.91', 'Mozilla/5.0 consumer-ext-redis', 'consumer-ext-redis-account', ['device' => 'consumer-ext-redis-device']);
// Empty Redis: the first request must work with direct phpredis replies (missing circuit GET is false).
$phpRedis->rawCommand('FLUSHDB');
requireCondition($phpRedis->rawCommand('GET', 'consumer-ext-redis-missing') === false, 'ext-redis missing-key GET representation changed.');
$phpRedisFirst = $phpRedisLimiter->limit($phpRedisContext, RateLimitCommand::checkOnly('api_heavy_protection'));
requireCondition($phpRedisFirst->failureMode === 'NORMAL', 'First request on empty Redis through direct ext-redis was not NORMAL.');
$phpRedisDown = true;
requireCondition(! $phpRedisStore->isHealthy(), 'BackendFailureException was not reported as unhealthy.');
for ($attempt = 1; $attempt <= 3; $attempt++) {
    $phpRedisLimiter->limit($phpRedisContext, RateLimitCommand::checkOnly('api_heavy_protection'));
}
$phpRedisDown = false;
requireCondition($phpRedisStore->isHealthy(), 'Healthy Redis was reported unhealthy through ext-redis rawCommand().');
$phpRedisClock->setNow($phpRedisClock->now()->modify('+301 seconds'));
$phpRedisHalfOpen = $phpRedisLimiter->limit($phpRedisContext, RateLimitCommand::checkOnly('api_heavy_protection'));
requireCondition($phpRedisHalfOpen->failureMode === 'DEGRADED_MODE', 'ext-redis healthy probe did not enter HALF_OPEN.');
$phpRedisClock->setNow($phpRedisClock->now()->modify('+121 seconds'));
$phpRedisClosed = $phpRedisLimiter->limit($phpRedisContext, RateLimitCommand::checkOnly('api_heavy_protection'));
requireCondition($phpRedisClosed->failureMode === 'NORMAL', 'ext-redis healthy probe did not close the circuit.');
$phpRedisSignalTypes = array_values(array_map(static fn($signal): string => $signal->type, $phpRedisSignals->signals()));
requireCondition(in_array('CB_RECOVERED', $phpRedisSignalTypes, true), 'ext-redis circuit recovery did not emit CB_RECOVERED.');
// WRONGTYPE circuit state: explicit package failure, not absent, not fallback, not a backend outage.
requireCondition($phpRedisCircuitKeys !== [], 'No circuit-state read key was observed.');
$phpRedis->rawCommand('DEL', $phpRedisCircuitKeys[array_key_last($phpRedisCircuitKeys)]);
$phpRedis->rawCommand('LPUSH', $phpRedisCircuitKeys[array_key_last($phpRedisCircuitKeys)], 'wrong-type');
$phpRedisSignalCountBeforeWrongType = count($phpRedisSignals->signals());
$wrongTypeFailure = null;
try {
    $phpRedisLimiter->limit($phpRedisContext, RateLimitCommand::checkOnly('api_heavy_protection'));
} catch (BackendFailureException $exception) {
    $wrongTypeFailure = 'backend-failure';
} catch (RateLimiterException $exception) {
    $wrongTypeFailure = str_contains($exception->getMessage(), 'WRONGTYPE') ? 'explicit-package-failure' : 'unexpected-message';
}
requireCondition($wrongTypeFailure === 'explicit-package-failure', 'WRONGTYPE circuit state did not fail explicitly as a package failure: ' . var_export($wrongTypeFailure, true));
requireCondition(count($phpRedisSignals->signals()) === $phpRedisSignalCountBeforeWrongType, 'WRONGTYPE circuit state emitted failure signals.');
$phpRedis->close();

// ---- Admission layer (stage 5-c, 5c/PLAN.md §7.6.5): the Login opt-in variant through the public builder on real Redis ----
$admissionStore = new RedisFullCapabilityStore($executor, 'consumer-admission');
// The admission compositions run on one controlled clock (#173) so CVH-1 … CVH-7 execute at one deterministic
// caller instant without membership or expiry drift as wall-clock time advances under continuous sliding windows
// (DEC-033: members are scored by `now + ttl` on the caller clock, while Redis physical TTL remains relative).
// No check here needs caller time to advance, so the clock stays fixed (any future step is an explicit setNow
// with its reason). Bounded correlation snapshots also take their expiry from the caller clock (#153 phase 2).
$admissionClock = new FixedClock(new DateTimeImmutable('now', new DateTimeZone('UTC')));
$admissionTrustDomain = 'consumer-verification-auth-realm';
$admissionStateSecret = 'consumer-verification-state-secret-32-bytes!';
$admissionConfigFor = static fn(string $env): RateLimiterConfig => new RateLimiterConfig(
    'admission-key',
    'admission-fingerprint',
    $env,
    bindingKeySecret: 'admission-binding',
    admissionTrustDomain: $admissionTrustDomain,
    admissionStateSecret: $admissionStateSecret,
);
$admissionBuild = static function (string $env, BlockPolicyInterface $policy) use ($admissionStore, $admissionClock, $admissionConfigFor): CompositeRateLimiterRuntimeInterface {
    return RateLimiterBuilder::fromFullCapabilityStore($admissionConfigFor($env), $admissionStore, new RecordingFailureSignalEmitter())
        ->withPolicy($policy)
        ->withClock($admissionClock)
        ->build();
};
$admissionCommand = static fn(bool $success, ?string $permit): RateLimitCommand => new RateLimitCommand('login_protection', 1, false, ! $success, $success, $permit);
$admissionContext = static function (string $account, string $ip, ?string $instance = null, ?string $credential = null): RateLimitContextDTO {
    return new RateLimitContextDTO($ip, 'Mozilla/5.0 consumer-admission', $account, ['device' => 'device-' . $account], null, false, [], false, null, clientInstanceId: $instance, admissionCredential: $credential);
};
// CVH-1: the variant with its fence never opened decides as login_protection; no admission key is written. Control: fence open.
$cvh1VariantRuntime = $admissionBuild('cvh1-variant', new LoginProtectionAdmissionPolicy());
$cvh1PresetRuntime = $admissionBuild('cvh1-preset', new LoginProtectionPolicy());
$cvh1Variant = playCvh1AdmissionSequence(
    static fn(RateLimitContextDTO $ctx, RateLimitCommand $cmd): RateLimitResultDTO => $cvh1VariantRuntime->limit($ctx, $cmd),
    $admissionContext,
    'closed-variant',
);
$cvh1Preset = playCvh1AdmissionSequence(
    static fn(RateLimitContextDTO $ctx, RateLimitCommand $cmd): RateLimitResultDTO => $cvh1PresetRuntime->limit($ctx, $cmd),
    $admissionContext,
    'preset',
);
requireCondition(count($cvh1Variant) === count($cvh1Preset), 'CVH-1: variant and preset produced different step counts.');
foreach ($cvh1Variant as $step => $variantOutcome) {
    requireAdmissionMaterialParity($variantOutcome, $cvh1Preset[$step], "CVH-1 step {$step}");
}
requireCondition(array_values(array_filter(redisKeys($raw), static fn(string $k): bool => str_contains($k, ':adm:'))) === [], 'CVH-1: a closed fence wrote admission state.');
$cvh1Open = $admissionBuild('cvh1-open', new LoginProtectionAdmissionPolicy());
requireCondition($cvh1Open instanceof AdmissionFenceControlInterface, 'CVH-1: the composite runtime has no fence control.');
$cvh1Open->openAdmissionFence('login');
verifyOpenAdmissionProbe(
    static fn(RateLimitContextDTO $ctx, RateLimitCommand $cmd): RateLimitResultDTO => $cvh1Open->limit($ctx, $cmd),
    $admissionContext('cvh1-open-probe', '198.51.100.99'),
    'CVH-1 control',
);
$cvh1OpenRejectedWithoutPermit = false;
try {
    $cvh1Open->limit($admissionContext('cvh1-open-probe', '198.51.100.99'), RateLimitCommand::recordFailure('login_protection'));
} catch (RateLimiterException) {
    $cvh1OpenRejectedWithoutPermit = true;
}
requireCondition($cvh1OpenRejectedWithoutPermit, 'CVH-1 control: an open fence did not require a permit on recordFailure.');

// CVH-2: open the fence; 24 admissions from one source, the 25th is a source_capacity refusal. Control: another source.
$admission = $admissionBuild('cvh', new LoginProtectionAdmissionPolicy());
requireCondition($admission instanceof AdmissionFenceControlInterface && $admission instanceof AdmissionBindingControlInterface && $admission instanceof AdmissionBindingEpochInterface, 'The composite runtime lacks the admission control interfaces.');
requireCondition($admission->openAdmissionFence('login') === 1, 'CVH-2: the first fence opening did not return 1.');
$exhausted = '203.0.113.120';
for ($i = 0; $i < 24; $i++) {
    $c = $admissionContext('cvh2-' . $i, $exhausted);
    $r = $admission->limit($c, RateLimitCommand::checkOnly('login_protection'));
    requireCondition($r->decision === RateLimitResultDTO::DECISION_ALLOW && is_string($r->metadata?->permit), "CVH-2: admission {$i} was not allowed with a permit.");
    $admission->limit($c, $admissionCommand(true, $r->metadata?->permit));
}
$cvh2Refused = $admission->limit($admissionContext('cvh2-24', $exhausted), RateLimitCommand::checkOnly('login_protection'));
requireCondition($cvh2Refused->decision === RateLimitResultDTO::DECISION_SOFT_BLOCK && $cvh2Refused->blockLevel === 1, 'CVH-2: the 25th admission was not a level-1 SOFT_BLOCK.');
requireCondition($cvh2Refused->metadata?->cause === 'source_capacity' && $cvh2Refused->metadata?->context?->scope === 'source', 'CVH-2: the refusal is not source_capacity / source.');
requireCondition($cvh2Refused->retryAfter > 0 && $cvh2Refused->retryAfter <= 600, 'CVH-2: retryAfter is outside the window.');
requireCondition($admission->limit($admissionContext('cvh2-24', '203.0.113.121'), RateLimitCommand::checkOnly('login_protection'))->decision === RateLimitResultDTO::DECISION_ALLOW, 'CVH-2 control: another source was refused.');

// CVH-3: a Host-minted credential (from the same RateLimiterConfig via AdmissionCredentialCodec::fromConfig) is admitted from the exhausted source; the same with a changed MAC is not, and oversized credentials are explicitly rejected at encode().
$codec = AdmissionCredentialCodec::fromConfig($admissionConfigFor('cvh'));
// The credential's issue and expiry times come from the admission clock, so they agree with the runtime's `now`.
$mint = static fn(int $epoch): string => $codec->encode(new AdmissionCredentialDTO('cvh-owner', 'cvh-owner', ['login'], 'inst-owner', 'jti-owner-' . $epoch, $admissionClock->now()->getTimestamp() + 86400, $admissionClock->now()->getTimestamp(), $epoch));
$credential = $mint($admission->bindingEpoch('cvh-owner'));
$oversizeClaims = new AdmissionCredentialDTO(str_repeat('a', 4096), 'cvh-owner', ['login'], 'inst-owner', 'jti-oversize', $admissionClock->now()->getTimestamp() + 86400, $admissionClock->now()->getTimestamp(), 0);
$oversizeRejected = false;
try {
    $codec->encode($oversizeClaims);
} catch (\Maatify\RateLimiter\Exception\RateLimiterException $e) {
    $oversizeRejected = $e->getMessage() === 'Encoded admission credential exceeds the maximum length of 4096 characters.';
}
requireCondition($oversizeRejected, 'CVH-3: public issuer encode() must explicitly reject credentials exceeding MAX_LENGTH (4096).');
$tampered = substr($credential, 0, -2) . (str_ends_with($credential, 'AA') ? 'BB' : 'AA');
$cvh3 = $admission->limit($admissionContext('cvh-owner', $exhausted, 'inst-owner', $credential), RateLimitCommand::checkOnly('login_protection'));
requireCondition($cvh3->decision === RateLimitResultDTO::DECISION_ALLOW, 'CVH-3: a verified credential was refused from the exhausted source.');
$admission->limit($admissionContext('cvh-owner', $exhausted, 'inst-owner', $credential), $admissionCommand(true, $cvh3->metadata?->permit));
$cvh3Tampered = $admission->limit($admissionContext('cvh-owner', $exhausted, 'inst-owner', $tampered), RateLimitCommand::checkOnly('login_protection'));
requireCondition($cvh3Tampered->metadata?->cause === 'source_capacity', 'CVH-3 control: a tampered credential was not on the unproven lane.');

// CVH-4: the password-change revocation voids the epoch-0 credential; a re-issued one is admitted.
$admission->revokeAccountBinding('cvh-owner');
requireCondition($admission->bindingEpoch('cvh-owner') === 1, 'CVH-4: the binding epoch is not 1 after the revocation.');
requireCondition($admission->limit($admissionContext('cvh-owner', $exhausted, 'inst-owner', $credential), RateLimitCommand::checkOnly('login_protection'))->metadata?->cause === 'source_capacity', 'CVH-4: the voided credential still selects the proven lane.');
$reissued = $mint(1);
$cvh4 = $admission->limit($admissionContext('cvh-owner', $exhausted, 'inst-owner', $reissued), RateLimitCommand::checkOnly('login_protection'));
requireCondition($cvh4->decision === RateLimitResultDTO::DECISION_ALLOW, 'CVH-4: the re-issued credential was refused.');
$admission->limit($admissionContext('cvh-owner', $exhausted, 'inst-owner', $reissued), $admissionCommand(true, $cvh4->metadata?->permit));

// CVH-5: an outcome needs its permit; a permit is claimed once.
$cvh5Missing = false;
try {
    $admission->limit($admissionContext('cvh5', '203.0.113.125'), RateLimitCommand::recordFailure('login_protection'));
} catch (RateLimiterException) {
    $cvh5Missing = true;
}
requireCondition($cvh5Missing, 'CVH-5: an outcome without a permit was accepted.');
$cvh5Context = $admissionContext('cvh5', '203.0.113.125');
$cvh5Permit = $admission->limit($cvh5Context, RateLimitCommand::checkOnly('login_protection'))->metadata?->permit;
$cvh5First = $admission->limit($cvh5Context, $admissionCommand(true, $cvh5Permit));
requireCondition(! str_starts_with((string) $cvh5First->metadata?->cause, 'permit_'), 'CVH-5: the first claim was not accepted.');
$cvh5Second = $admission->limit($cvh5Context, $admissionCommand(true, $cvh5Permit));
requireCondition($cvh5Second->decision === RateLimitResultDTO::DECISION_ALLOW && $cvh5Second->blockLevel === 0, 'CVH-5: a duplicate claim was not an ALLOW at level 0.');
requireCondition($cvh5Second->metadata?->cause === 'permit_duplicate' && $cvh5Second->metadata?->context?->scope === 'permit', 'CVH-5: a duplicate claim is not permit_duplicate / permit.');

// CVH-6: the A-2 residual shown. A reporting Host meets the net failure cap at the 5th failed account; a Host that drops
// every outcome is held only by the source capacity (the pre bound).
for ($i = 0; $i < 4; $i++) {
    $c = $admissionContext('cvh6r-' . $i, '203.0.113.130');
    $admission->limit($c, $admissionCommand(false, $admission->limit($c, RateLimitCommand::checkOnly('login_protection'))->metadata?->permit));
}
$cvh6Reporting = $admission->limit($admissionContext('cvh6r-4', '203.0.113.130'), RateLimitCommand::checkOnly('login_protection'));
requireCondition($cvh6Reporting->metadata?->cause === 'source_failure_cap', 'CVH-6: a reporting Host did not meet the net failure cap.');
$cvh6Dropped = 0;
for ($i = 0; $i < 25; $i++) {
    $r = $admission->limit($admissionContext('cvh6d-' . $i, '203.0.113.131'), RateLimitCommand::checkOnly('login_protection'));
    if ($r->decision !== RateLimitResultDTO::DECISION_ALLOW) {
        requireCondition($r->metadata?->cause === 'source_capacity', 'CVH-6: a dropping Host was refused by another scope.');
        break;
    }
    $cvh6Dropped++;
}
requireCondition($cvh6Dropped === 24, 'CVH-6: a dropping Host was not held at the source capacity 24.');

// CVH-7 (G3 DEC-048/DEC-049/DEC-050): fail-fast config validation before any Redis command, revocation survival across >=2 outer rotations, and closed-fence permit settlement.
$cvh7Commands = 0;
$cvh7CountingStore = new RedisFullCapabilityStore(new CallableRedisCommandExecutor(static function (array $command) use ($raw, &$cvh7Commands): mixed {
    $cvh7Commands++;
    return $raw->execute($command);
}), 'consumer-admission-cvh7-config');
foreach ([
    static fn(): mixed => new RateLimiterConfig('k', 'f', 'prod', admissionTrustDomain: 'domain-only'),
    static fn(): mixed => new RateLimiterConfig('k', 'f', 'prod', admissionStateSecret: str_repeat('a', 32)),
    static fn(): mixed => new RateLimiterConfig('k', 'f', 'prod', admissionTrustDomain: 'domain', admissionStateSecret: str_repeat('a', 31)),
    static fn(): mixed => RateLimiterBuilder::fromFullCapabilityStore(new RateLimiterConfig('k', 'f', 'prod', bindingKeySecret: 'b'), $cvh7CountingStore, new RecordingFailureSignalEmitter())->withPolicy(new LoginProtectionAdmissionPolicy())->build(),
    static fn(): mixed => RateLimiterBuilder::fromFullCapabilityStore(new RateLimiterConfig('k', 'f', 'prod', admissionTrustDomain: 'domain', admissionStateSecret: str_repeat('a', 32)), $cvh7CountingStore, new RecordingFailureSignalEmitter())->withPolicy(new LoginProtectionAdmissionPolicy())->build(),
] as $index => $invalidBuilder) {
    $rejected = false;
    try {
        $invalidBuilder();
    } catch (RateLimiterException) {
        $rejected = true;
    }
    requireCondition($rejected, "CVH-7: invalid Admission config case {$index} was not rejected.");
}
requireCondition($cvh7Commands === 0, 'CVH-7: invalid Admission config executed Redis commands before failing.');

// Revocation survival across >=2 outer key-secret rotations with zero intermediate activity for the revoked account.
$cvh7Rot1 = RateLimiterBuilder::fromFullCapabilityStore(
    new RateLimiterConfig('admission-key-2', 'admission-fingerprint', 'cvh', 'admission-key', null, 'admission-binding', null, $admissionTrustDomain, $admissionStateSecret),
    $admissionStore,
    new RecordingFailureSignalEmitter(),
)->withPolicy(new LoginProtectionAdmissionPolicy())->withClock($admissionClock)->build();
requireCondition($cvh7Rot1 instanceof AdmissionFenceControlInterface, 'CVH-7: rotated runtime 1 lacks fence control.');
$cvh7Rot1->openAdmissionFence('login');

$cvh7Rot2 = RateLimiterBuilder::fromFullCapabilityStore(
    new RateLimiterConfig('admission-key-3', 'admission-fingerprint', 'cvh', 'admission-key-2', null, 'admission-binding', null, $admissionTrustDomain, $admissionStateSecret),
    $admissionStore,
    new RecordingFailureSignalEmitter(),
)->withPolicy(new LoginProtectionAdmissionPolicy())->withClock($admissionClock)->build();
requireCondition($cvh7Rot2 instanceof AdmissionFenceControlInterface && $cvh7Rot2 instanceof AdmissionBindingEpochInterface, 'CVH-7: rotated runtime 2 lacks fence/epoch controls.');
$cvh7Rot2->openAdmissionFence('login');
requireCondition($cvh7Rot2->bindingEpoch('cvh-owner') === 1, 'CVH-7: revoked epoch-1 state was lost after 2 outer rotations.');
for ($i = 0; $i < 24; $i++) {
    $c = $admissionContext('cvh7-fill-' . $i, $exhausted);
    $r = $cvh7Rot2->limit($c, RateLimitCommand::checkOnly('login_protection'));
    $cvh7Rot2->limit($c, $admissionCommand(true, $r->metadata?->permit));
}
$cvh7OldRevoked = $cvh7Rot2->limit($admissionContext('cvh-owner', $exhausted, 'inst-owner', $credential), RateLimitCommand::checkOnly('login_protection'));
requireCondition($cvh7OldRevoked->metadata?->cause === 'source_capacity', 'CVH-7: revoked epoch-0 credential revived after 2 outer rotations.');
$cvh7ValidReissued = $cvh7Rot2->limit($admissionContext('cvh-owner', $exhausted, 'inst-owner', $reissued), RateLimitCommand::checkOnly('login_protection'));
requireCondition($cvh7ValidReissued->decision === RateLimitResultDTO::DECISION_ALLOW, 'CVH-7: valid epoch-1 holder was denied after 2 outer rotations.');
$cvh7Rot2->limit($admissionContext('cvh-owner', $exhausted, 'inst-owner', $reissued), $admissionCommand(true, $cvh7ValidReissued->metadata?->permit));

// D7 closed-fence settlement: issue a permit while open, close fence on the supported outer generation in isolated CVH Redis, settle once.
$cvh7D7Ctx = $admissionContext('cvh7-d7', '203.0.113.140');
$cvh7D7Check = $cvh7Rot2->limit($cvh7D7Ctx, RateLimitCommand::checkOnly('login_protection'));
requireCondition($cvh7D7Check->decision === RateLimitResultDTO::DECISION_ALLOW && is_string($cvh7D7Check->metadata?->permit), 'CVH-7 D7: permit not issued.');
$cvh7FenceKeys = static fn(): array => array_values(array_filter(
    redisKeys($raw),
    static fn(string $key): bool => str_contains($key, ':adm:a1:fence:'),
));
$cvh7ProbeIsClosed = static fn(RateLimitResultDTO $probe): bool => $probe->decision === RateLimitResultDTO::DECISION_ALLOW
    && $probe->failureMode === 'NORMAL'
    && $probe->metadata?->permit === null;
$cvh7RequireFenceDeletion = static function (int $deleted, string $label): void {
    requireCondition($deleted > 0, $label . ': no admission fence key was matched and deleted.');
};
$cvh7FenceKeysBefore = $cvh7FenceKeys();
requireCondition($cvh7FenceKeysBefore !== [], 'CVH-7 D7: the applicable admission fence inventory was empty while the fence was open.');
$cvh7StillOpenProbe = $cvh7Rot2->limit($admissionContext('cvh7-d7-still-open-probe', '203.0.113.142'), RateLimitCommand::checkOnly('login_protection'));
requireCondition(
    $cvh7StillOpenProbe->decision === RateLimitResultDTO::DECISION_ALLOW
    && $cvh7StillOpenProbe->failureMode === 'NORMAL'
    && is_string($cvh7StillOpenProbe->metadata?->permit)
    && $cvh7StillOpenProbe->metadata->permit !== '',
    'CVH-7 D7: the still-open negative control did not issue a normal open-fence permit.',
);
requireCondition(
    ! $cvh7ProbeIsClosed($cvh7StillOpenProbe),
    'CVH-7 D7: the closed-fence oracle accepted a fresh probe while the fence was still open.',
);
expectRequirementFailure(
    static fn() => $cvh7RequireFenceDeletion(0, 'CVH-7 D7 zero-deletion control'),
    'no admission fence key',
    'CVH-7 D7 zero-deletion control',
);
$cvh7DeletedFenceKeys = 0;
foreach ($cvh7FenceKeysBefore as $cvh7Key) {
    $cvh7DeletedFenceKeys += (int) $raw->execute(['DEL', $cvh7Key]);
}
$cvh7RequireFenceDeletion($cvh7DeletedFenceKeys, 'CVH-7 D7');
requireCondition($cvh7FenceKeys() === [], 'CVH-7 D7: the applicable admission fence inventory was not fully closed.');
$cvh7ClosedProbe = $cvh7Rot2->limit($admissionContext('cvh7-d7-probe', '203.0.113.141'), RateLimitCommand::checkOnly('login_protection'));
requireCondition($cvh7ProbeIsClosed($cvh7ClosedProbe), 'CVH-7 D7: fence was not observed closed (S0) before settlement assertions.');
$cvh7ClosedSettle = $cvh7Rot2->limit($cvh7D7Ctx, $admissionCommand(false, $cvh7D7Check->metadata?->permit));
requireCondition(! str_starts_with((string) $cvh7ClosedSettle->metadata?->cause, 'permit_'), 'CVH-7 D7: valid outstanding permit did not settle under closed fence.');
$cvh7ClosedDup = $cvh7Rot2->limit($cvh7D7Ctx, $admissionCommand(false, $cvh7D7Check->metadata?->permit));
requireCondition($cvh7ClosedDup->metadata?->cause === 'permit_duplicate', 'CVH-7 D7: replay under closed fence was not permit_duplicate.');
$cvh7ClosedInvalid = $cvh7Rot2->limit($cvh7D7Ctx, $admissionCommand(false, 'bogus.permit'));
requireCondition($cvh7ClosedInvalid->metadata?->cause === 'permit_unknown', 'CVH-7 D7: invalid permit under closed fence was not permit_unknown.');

$admissionSummary = ['cvh1' => ['variantFenceClosed' => $cvh1Variant, 'preset' => $cvh1Preset], 'cvh2' => resultShape($cvh2Refused), 'cvh3' => resultShape($cvh3), 'cvh4' => resultShape($cvh4), 'cvh5' => resultShape($cvh5Second), 'cvh6' => ['reporting' => resultShape($cvh6Reporting), 'droppingAdmitted' => $cvh6Dropped], 'cvh7' => ['configRejectionsBeforeRedis' => true, 'epochAfterTwoOuterRotations' => 1, 'revokedStayedU' => $cvh7OldRevoked->metadata?->cause, 'reissuedStayedP' => $cvh7ValidReissued->decision, 'closedFenceDuplicate' => $cvh7ClosedDup->metadata?->cause, 'closedFenceInvalid' => $cvh7ClosedInvalid->metadata?->cause]];

// Shared-state concurrency verification (G5-F05 / #322): independent consumer processes and Redis connections,
// verified in-flight overlap at the first public executor call, and public operational-reader state oracles.
// Every runtime, reader and worker is built from ConcurrencyFixture with one complete specification, so the
// effective config, clock, policy and context (IP, UA, account, device fingerprint) are identical by construction.
$concurrencyFixtureBase = [
    'host' => $host,
    'port' => (int) $port,
    'clock' => 1_793_793_600,
    'keySecret' => 'conc-key',
    'fingerprintSecret' => 'conc-fp',
    'environment' => 'cvh',
    'userAgent' => 'ConcurrencyVerification/1.0',
    'deviceFingerprint' => 'conc-device',
    'fault' => 'none',
];
$concurrencyNamespaces = [];
$workerScript = __DIR__ . '/concurrency-worker.php';
// array_replace, not `+`: the override must win (F323-03).
$concSpec = static fn(array $overrides): array => ConcurrencyFixture::validate(array_replace($concurrencyFixtureBase, $overrides));
$concOutcome = static fn(array $w): array => [$w['decision'], $w['blockLevel'], $w['failureMode'], $w['cause'], $w['scope']];
$concResultOutcome = static fn(RateLimitResultDTO $r): array => [$r->decision, $r->blockLevel, $r->failureMode, $r->metadata?->cause, $r->metadata?->context?->scope];
$concCheckOutcome = static fn(RateLimitResultDTO $r): array => [$r->decision, $r->blockLevel, $r->failureMode, $r->metadata?->cause];
// Public Operational Read (DEC-012/032/046): a new reader graph over a new Redis connection for every read.
$concSnapshot = static function (array $spec) use ($host, $port): array {
    $reader = ConcurrencyFixture::builder($spec, new RespRedisCommandExecutor($host, (int) $port), new RecordingFailureSignalEmitter())->buildOperationalReader();
    $snapshot = $reader->readScorePolicy(ConcurrencyFixture::context($spec), ConcurrencyFixture::POLICY);
    requireCondition($snapshot->backendHealthy, 'F05: operational reader reported an unhealthy backend.');

    return json_decode(json_encode($snapshot, JSON_THROW_ON_ERROR), true, 32, JSON_THROW_ON_ERROR);
};
// Named material state: K1 (IP) and K4/K5 (account, E1) scores, K4 hard block and the account budget.
$concMaterial = static fn(array $snapshot): array => [
    'k1' => $snapshot['scopes']['k1']['effectiveScore'],
    'k4' => $snapshot['scopes']['k4']['effectiveScore'] ?? null,
    'k5' => $snapshot['scopes']['k5']['effectiveScore'] ?? null,
    'k4HardBlockLevel' => $snapshot['scopes']['k4']['activeHardBlock']['level'] ?? null,
    'accountBudget' => $snapshot['budget']['accountBudget']['count'] ?? 0,
];
$concRequireMaterial = static function (array $snapshot, array $expected, string $label) use ($concMaterial): void {
    $actual = $concMaterial($snapshot);
    requireCondition($actual === $expected, "F05 {$label}: material state " . json_encode($actual) . ' != expected ' . json_encode($expected) . '.');
};
$concEmpty = ['k1' => 0, 'k4' => 0, 'k5' => 0, 'k4HardBlockLevel' => null, 'accountBudget' => 0];
$concFresh = static function (array $spec) use (&$concurrencyNamespaces, $concSnapshot, $concRequireMaterial, $concEmpty): array {
    requireCondition(! in_array($spec['namespace'], $concurrencyNamespaces, true), "F05: namespace {$spec['namespace']} reused.");
    $concurrencyNamespaces[] = $spec['namespace'];
    $snapshot = $concSnapshot($spec);
    $concRequireMaterial($snapshot, $concEmpty, "fresh namespace {$spec['namespace']}");

    return $snapshot;
};
$concRuntime = static function (array $spec, RecordingFailureSignalEmitter $emitter) use ($raw): RateLimiterRuntimeInterface {
    $runtime = ConcurrencyFixture::builder($spec, $raw, $emitter)->build();
    if ($spec['scenario'] === ConcurrencyFixture::SCENARIO_ADMISSION_SETTLE) {
        requireCondition($runtime instanceof AdmissionFenceControlInterface, 'F05-S1: admission fence interface missing.');
        $runtime->openAdmissionFence('login');
    }

    return $runtime;
};
$concFail = static function (string $check, string $message): never {
    throw new ConcurrencyVerificationException($check, $message);
};
$concValidWorker = static function (array $w, string $prefix) use ($concFail): void {
    foreach (['decision', 'blockLevel', 'failureMode', 'cause', 'scope', 'inFlightSignaled', 'failureSignals'] as $field) {
        if (! array_key_exists($field, $w)) {
            $concFail("{$prefix}_WORKER_INVALID", "{$prefix}: worker result lacks {$field}: " . json_encode($w));
        }
    }
    if (! in_array($w['decision'], [RateLimitResultDTO::DECISION_ALLOW, RateLimitResultDTO::DECISION_SOFT_BLOCK, RateLimitResultDTO::DECISION_HARD_BLOCK], true)
        || ! is_int($w['blockLevel']) || $w['inFlightSignaled'] !== true) {
        $concFail("{$prefix}_WORKER_INVALID", "{$prefix}: worker result is not a valid public outcome: " . json_encode($w));
    }
    if ($w['failureMode'] !== 'NORMAL' || $w['failureSignals'] !== 0) {
        $concFail("{$prefix}_WORKER_FALLBACK", "{$prefix}: worker left the normal path (failureMode/signals): " . json_encode($w));
    }
};
$concOverlap = static function (array $run, string $prefix) use ($concFail): void {
    if (($run['overlapVerified'] ?? false) !== true || count($run['workers'] ?? []) !== 2) {
        $concFail("{$prefix}_OVERLAP", "{$prefix}: two workers with verified in-flight overlap are required.");
    }
};

// Scenario 1 (DEC-036 / DEC-048-050): two processes settle the same permit concurrently. Exactly one settlement
// is accepted and one is permit_duplicate; the public state equals one independent sequential settlement.
$assertPermitSettlement = static function (array $obs, array $exp) use ($concOverlap, $concValidWorker, $concOutcome, $concFail): void {
    $concOverlap($obs['run'], 'S1');
    $accepted = 0;
    $duplicates = 0;
    foreach ($obs['run']['workers'] as $w) {
        $concValidWorker($w, 'S1');
        $outcome = $concOutcome($w);
        if ($outcome === $exp['acceptedOutcome']) {
            $accepted++;
        } elseif ($outcome === $exp['duplicateOutcome']) {
            $duplicates++;
        } else {
            $concFail('S1_WORKER_OUTCOME', 'S1: worker outcome matches neither the control settlement nor the control duplicate: ' . json_encode($w));
        }
    }
    if ($accepted !== 1 || $duplicates !== 1) {
        $concFail('S1_ACCEPT_COUNT', "S1: expected exactly 1 accepted settlement and 1 permit_duplicate, got accepted={$accepted}, duplicates={$duplicates}.");
    }
    if ($obs['pre'] !== $exp['pre']) {
        $concFail('S1_PRE_STATE', 'S1: pre-settlement state differs from the control pre-state.');
    }
    if ($obs['post'] === $obs['pre']) {
        $concFail('S1_MISSING_EFFECT', 'S1: the accepted settlement left no state effect.');
    }
    if ($obs['post'] === $exp['repeated']) {
        $concFail('S1_REPEATED_EFFECT', 'S1: the state shows a repeated settlement effect.');
    }
    if ($obs['post'] !== $exp['single']) {
        $concFail('S1_STATE_MISMATCH', 'S1: post-settlement state differs from the single-settlement control.');
    }
    if ($obs['replayOutcome'] !== $exp['duplicateOutcome']) {
        $concFail('S1_REPLAY_NOT_DUPLICATE', 'S1: replaying the permit after the race was not permit_duplicate: ' . json_encode($obs['replayOutcome']));
    }
    if ($obs['afterReplay'] !== $obs['post']) {
        $concFail('S1_REPLAY_MUTATED', 'S1: the duplicate replay changed the state.');
    }
    // DEC-036: the accepted failure outcome also adds its subject to the source failure set (admission scope U).
    if ($obs['admissionProbe'] === $exp['admissionUnapplied']) {
        $concFail('S1_ADMISSION_MISSING', 'S1: the source failure set shows no settled failure for the raced subject.');
    }
    if ($obs['admissionProbe'] !== $exp['admissionApplied']) {
        $concFail('S1_ADMISSION_MISMATCH', 'S1: the admission probe differs from the single-settlement control: ' . json_encode($obs['admissionProbe']));
    }
    if ($obs['postCheck'] !== $exp['postCheck']) {
        $concFail('S1_POST_CHECK', 'S1: post-settlement checkOnly differs from the control: ' . json_encode($obs['postCheck']));
    }
};

$s1Spec = static fn(string $namespace) => $concSpec([
    'scenario' => ConcurrencyFixture::SCENARIO_ADMISSION_SETTLE,
    'namespace' => $namespace,
    'ip' => '2001:db8:f05:1::1',
    'accountId' => 'conc-s1-acct',
    'bindingSecret' => 'conc-bind',
    'trustDomain' => $admissionTrustDomain,
    'stateSecret' => $admissionStateSecret,
]);
$s1Emitter = new RecordingFailureSignalEmitter();
// Admission-scope fixture: the source failure cap is 4 distinct failing subjects per source (IPv6 /64). Every S1
// namespace first settles 3 failures of other subjects from distinct addresses in the same /64 (so no score of the
// probe context is raised), so the raced settlement is the 4th member: applied, a new subject from that source is
// refused with source_failure_cap; unapplied (or only pending), it is admitted.
$s1OtherSubject = static function (array $spec, string $suffix): array {
    $ip = "2001:db8:f05:1::{$suffix}";
    requireCondition(filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false, "F05-S1: {$ip} is not an IPv6 address in the source /64.");

    return array_replace($spec, ['ip' => $ip, 'accountId' => "conc-s1-{$suffix}"]);
};
$s1AdmissionProbe = static fn(RateLimiterRuntimeInterface $rt, array $spec, string $suffix): array => $concResultOutcome(
    $rt->limit(ConcurrencyFixture::context($s1OtherSubject($spec, $suffix)), RateLimitCommand::checkOnly(ConcurrencyFixture::POLICY)),
);
$s1Seed = static function (string $namespace) use ($s1Spec, $s1OtherSubject, $concFresh, $concRuntime, $concResultOutcome, $s1Emitter): array {
    $spec = $s1Spec($namespace);
    $concFresh($spec);
    $runtime = $concRuntime($spec, $s1Emitter);
    foreach (['a1', 'a2', 'a3'] as $suffix) {
        $other = $s1OtherSubject($spec, $suffix);
        $otherCheck = $runtime->limit(ConcurrencyFixture::context($other), RateLimitCommand::checkOnly(ConcurrencyFixture::POLICY));
        requireCondition(is_string($otherCheck->metadata?->permit), "F05-S1 {$namespace}: failure-set seed permit {$suffix} not issued.");
        $otherSettle = $runtime->limit(ConcurrencyFixture::context($other), ConcurrencyFixture::command(array_replace($other, ['permit' => $otherCheck->metadata->permit])));
        requireCondition($concResultOutcome($otherSettle) === [RateLimitResultDTO::DECISION_ALLOW, 0, 'NORMAL', null, null], "F05-S1 {$namespace}: failure-set seed {$suffix} was not settled.");
    }
    $check = $runtime->limit(ConcurrencyFixture::context($spec), RateLimitCommand::checkOnly(ConcurrencyFixture::POLICY));
    $permit = $check->metadata?->permit;
    requireCondition($check->decision === RateLimitResultDTO::DECISION_ALLOW && is_string($permit) && $permit !== '', "F05-S1 {$namespace}: permit not issued.");

    return [$runtime, array_replace($spec, ['permit' => $permit])];
};
$s1Settle = static fn(RateLimiterRuntimeInterface $rt, array $spec): RateLimitResultDTO => $rt->limit(ConcurrencyFixture::context($spec), ConcurrencyFixture::command($spec));

// Control A: one sequential settlement, its duplicate replay and the following checkOnly.
[$s1CtrlRt, $s1CtrlSpec] = $s1Seed('consumer-concurrency-s1-ctrl-single');
$s1CtrlPre = $concSnapshot($s1CtrlSpec);
$s1CtrlSettle = $s1Settle($s1CtrlRt, $s1CtrlSpec);
$s1CtrlSingle = $concSnapshot($s1CtrlSpec);
$s1CtrlReplay = $s1Settle($s1CtrlRt, $s1CtrlSpec);
requireCondition($concSnapshot($s1CtrlSpec) === $s1CtrlSingle, 'F05-S1 control: duplicate replay changed the state.');
$s1CtrlAdmission = $s1AdmissionProbe($s1CtrlRt, $s1CtrlSpec, 'f1');
$s1CtrlPostCheck = $s1CtrlRt->limit(ConcurrencyFixture::context($s1CtrlSpec), RateLimitCommand::checkOnly(ConcurrencyFixture::POLICY));
// Control B: two legitimate settlements (two permits): the state a repeated settlement effect would leave.
[$s1RepRt, $s1RepSpec] = $s1Seed('consumer-concurrency-s1-ctrl-repeated');
$s1Settle($s1RepRt, $s1RepSpec);
$s1RepSecond = $s1RepRt->limit(ConcurrencyFixture::context($s1RepSpec), RateLimitCommand::checkOnly(ConcurrencyFixture::POLICY))->metadata?->permit;
requireCondition(is_string($s1RepSecond) && $s1RepSecond !== '', 'F05-S1 repeated control: second permit not issued.');
$s1Settle($s1RepRt, array_replace($s1RepSpec, ['permit' => $s1RepSecond]));
$s1CtrlRepeated = $concSnapshot($s1RepSpec);
// Control C: the replay probe on a still-unsettled permit settles it, so a replay that answers permit_duplicate
// discriminates an applied settlement from an unapplied one.
// The same namespace also gives the missing-effect admission control: with the raced subject's permit issued but
// not settled, a new subject from the source is admitted; after the settlement, another new subject is refused.
[$s1UnsRt, $s1UnsSpec] = $s1Seed('consumer-concurrency-s1-ctrl-unsettled');
$s1UnsAdmission = $s1AdmissionProbe($s1UnsRt, $s1UnsSpec, 'f1');
$s1UnsProbe = $s1Settle($s1UnsRt, $s1UnsSpec);
$s1UnsAfter = $concSnapshot($s1UnsSpec);
$s1UnsAdmissionAfter = $s1AdmissionProbe($s1UnsRt, $s1UnsSpec, 'f2');

$s1Expected = [
    'pre' => $s1CtrlPre,
    'single' => $s1CtrlSingle,
    'repeated' => $s1CtrlRepeated,
    'acceptedOutcome' => $concResultOutcome($s1CtrlSettle),
    'duplicateOutcome' => $concResultOutcome($s1CtrlReplay),
    'postCheck' => $concCheckOutcome($s1CtrlPostCheck),
    'admissionApplied' => $s1CtrlAdmission,
    'admissionUnapplied' => $s1UnsAdmission,
];
// Explicit expected control behavior of the chosen fixture (LoginProtectionAdmissionPolicy, one failure outcome).
// K1 is keyed on the IPv6 /64, so the 3 failure-set seeds put it at 15 before the raced settlement; K4 and the
// account budget belong to the raced account alone.
$concRequireMaterial($s1CtrlPre, ['k1' => 15, 'k4' => 0, 'k5' => 0, 'k4HardBlockLevel' => null, 'accountBudget' => 0], 'S1 control pre-state');
$concRequireMaterial($s1CtrlSingle, ['k1' => 20, 'k4' => 3, 'k5' => 0, 'k4HardBlockLevel' => null, 'accountBudget' => 1], 'S1 single-settlement control');
$concRequireMaterial($s1CtrlRepeated, ['k1' => 25, 'k4' => 6, 'k5' => 0, 'k4HardBlockLevel' => null, 'accountBudget' => 2], 'S1 repeated-settlement control');
requireCondition($s1Expected['acceptedOutcome'] === [RateLimitResultDTO::DECISION_ALLOW, 0, 'NORMAL', null, null], 'F05-S1 control: unexpected single-settlement outcome ' . json_encode($s1Expected['acceptedOutcome']));
requireCondition($s1Expected['duplicateOutcome'] === [RateLimitResultDTO::DECISION_ALLOW, 0, 'NORMAL', 'permit_duplicate', 'permit'], 'F05-S1 control: unexpected duplicate outcome ' . json_encode($s1Expected['duplicateOutcome']));
requireCondition($concResultOutcome($s1UnsProbe) === $s1Expected['acceptedOutcome'] && $s1UnsAfter === $s1CtrlSingle, 'F05-S1 control: the replay probe does not discriminate an unsettled permit.');
$s1AdmissionRefused = [RateLimitResultDTO::DECISION_SOFT_BLOCK, 1, 'NORMAL', 'source_failure_cap', 'source'];
requireCondition($s1Expected['admissionApplied'] === $s1AdmissionRefused, 'F05-S1 control: single settlement did not fill the source failure set: ' . json_encode($s1Expected['admissionApplied']));
requireCondition($s1Expected['admissionUnapplied'] === [RateLimitResultDTO::DECISION_ALLOW, 0, 'NORMAL', null, null], 'F05-S1 control: unsettled permit already refused the source: ' . json_encode($s1Expected['admissionUnapplied']));
requireCondition($s1UnsAdmissionAfter === $s1AdmissionRefused, 'F05-S1 control: settling the pending permit did not fill the source failure set.');

// Concurrent run: seed one genuine permit, snapshot, then two workers settle it with verified overlap.
[$s1ConcRt, $s1ConcSpec] = $s1Seed('consumer-concurrency-s1');
$s1ConcPre = $concSnapshot($s1ConcSpec);
$s1Run = ConcurrencyCoordinator::run($workerScript, [$s1ConcSpec, $s1ConcSpec]);
$s1ConcPost = $concSnapshot($s1ConcSpec);
$s1ConcReplay = $s1Settle($s1ConcRt, $s1ConcSpec);
$s1ConcAfterReplay = $concSnapshot($s1ConcSpec);
$s1ConcAdmission = $s1AdmissionProbe($s1ConcRt, $s1ConcSpec, 'f1');
$s1ConcPostCheck = $s1ConcRt->limit(ConcurrencyFixture::context($s1ConcSpec), RateLimitCommand::checkOnly(ConcurrencyFixture::POLICY));
$s1Observed = [
    'run' => $s1Run,
    'pre' => $s1ConcPre,
    'post' => $s1ConcPost,
    'replayOutcome' => $concResultOutcome($s1ConcReplay),
    'afterReplay' => $s1ConcAfterReplay,
    'admissionProbe' => $s1ConcAdmission,
    'postCheck' => $concCheckOutcome($s1ConcPostCheck),
];
$assertPermitSettlement($s1Observed, $s1Expected);
requireCondition($s1Emitter->signals() === [], 'F05-S1: parent runtimes emitted failure signals.');

// Scenario 2 (DEC-051 / DEC-041): two processes record a failure for the same account concurrently through the
// request-atomic evaluation. The public state equals two sequential updates; no update is lost or duplicated.
// The overlap is verified at the first executor call; a save conflict and retry are possible but not asserted.
$assertScoreEvaluation = static function (array $obs, array $exp) use ($concOverlap, $concValidWorker, $concOutcome, $concFail): void {
    $concOverlap($obs['run'], 'S2');
    $outcomes = [];
    foreach ($obs['run']['workers'] as $w) {
        $concValidWorker($w, 'S2');
        if (! in_array($concOutcome($w), $exp['sequentialOutcomes'], true)) {
            $concFail('S2_WORKER_OUTCOME', 'S2: worker outcome is not one of the sequential first/second outcomes: ' . json_encode($w));
        }
        $outcomes[] = $concOutcome($w);
    }
    // DEC-051: no published decision from a discarded attempt; the unordered pair equals the sequential pair.
    $canonical = static function (array $pair): array {
        usort($pair, static fn(array $a, array $b): int => strcmp(json_encode($a, JSON_THROW_ON_ERROR), json_encode($b, JSON_THROW_ON_ERROR)));

        return $pair;
    };
    if ($canonical($outcomes) !== $canonical($exp['sequentialOutcomes'])) {
        $concFail('S2_OUTCOME_PAIR', 'S2: worker outcomes ' . json_encode($outcomes) . ' are not exactly the sequential pair.');
    }
    if ($obs['pre'] !== $exp['pre']) {
        $concFail('S2_PRE_STATE', 'S2: pre-state differs from the control pre-state.');
    }
    if ($obs['post'] === $exp['pre']) {
        $concFail('S2_MISSING_EFFECT', 'S2: neither update changed the state.');
    }
    if ($obs['post'] === $exp['one']) {
        $concFail('S2_LOST_UPDATE', 'S2: the state shows only one of the two updates.');
    }
    if ($obs['post'] === $exp['three']) {
        $concFail('S2_DUPLICATED_UPDATE', 'S2: the state shows a duplicated update.');
    }
    if ($obs['post'] !== $exp['two']) {
        $concFail('S2_STATE_MISMATCH', 'S2: post state differs from the two-update sequential control.');
    }
    if ($obs['postCheck'] !== $exp['postCheck']) {
        $concFail('S2_POST_CHECK', 'S2: post checkOnly differs from the control: ' . json_encode($obs['postCheck']));
    }
};

$s2Spec = static fn(string $namespace) => $concSpec([
    'scenario' => ConcurrencyFixture::SCENARIO_SCORE_EVALUATE,
    'namespace' => $namespace,
    'ip' => '203.0.113.202',
    'accountId' => 'conc-s2-acct',
]);
$s2Emitter = new RecordingFailureSignalEmitter();
$s2Sequential = static function (string $namespace, int $updates) use ($s2Spec, $concFresh, $concRuntime, $concSnapshot, $concResultOutcome, $concCheckOutcome, $s2Emitter): array {
    $spec = $s2Spec($namespace);
    $pre = $concFresh($spec);
    $runtime = $concRuntime($spec, $s2Emitter);
    $outcomes = [];
    for ($i = 0; $i < $updates; $i++) {
        $outcomes[] = $concResultOutcome($runtime->limit(ConcurrencyFixture::context($spec), ConcurrencyFixture::command($spec)));
    }
    $state = $concSnapshot($spec);
    $check = $concCheckOutcome($runtime->limit(ConcurrencyFixture::context($spec), RateLimitCommand::checkOnly(ConcurrencyFixture::POLICY)));

    return ['pre' => $pre, 'state' => $state, 'outcomes' => $outcomes, 'postCheck' => $check];
};
$s2Ctrl1 = $s2Sequential('consumer-concurrency-s2-ctrl-one', 1);
$s2Ctrl2 = $s2Sequential('consumer-concurrency-s2-ctrl-two', 2);
$s2Ctrl3 = $s2Sequential('consumer-concurrency-s2-ctrl-three', 3);
$s2Expected = [
    'pre' => $s2Ctrl2['pre'],
    'one' => $s2Ctrl1['state'],
    'two' => $s2Ctrl2['state'],
    'three' => $s2Ctrl3['state'],
    'sequentialOutcomes' => $s2Ctrl2['outcomes'],
    'postCheck' => $s2Ctrl2['postCheck'],
];
// Explicit expected control behavior of the chosen fixture (LoginProtectionPolicy, recordFailure).
$concRequireMaterial($s2Expected['one'], ['k1' => 5, 'k4' => 3, 'k5' => 0, 'k4HardBlockLevel' => null, 'accountBudget' => 1], 'S2 one-update control');
$concRequireMaterial($s2Expected['two'], ['k1' => 10, 'k4' => 6, 'k5' => 0, 'k4HardBlockLevel' => null, 'accountBudget' => 2], 'S2 two-update control');
$concRequireMaterial($s2Expected['three'], ['k1' => 15, 'k4' => 9, 'k5' => 0, 'k4HardBlockLevel' => 2, 'accountBudget' => 3], 'S2 three-update control');
requireCondition($s2Expected['sequentialOutcomes'] === [[RateLimitResultDTO::DECISION_ALLOW, 0, 'NORMAL', null, null], [RateLimitResultDTO::DECISION_SOFT_BLOCK, 1, 'NORMAL', null, null]], 'F05-S2 control: unexpected sequential outcomes ' . json_encode($s2Expected['sequentialOutcomes']));
requireCondition($s2Ctrl1['outcomes'][0] === $s2Expected['sequentialOutcomes'][0] && $s2Ctrl3['outcomes'][1] === $s2Expected['sequentialOutcomes'][1], 'F05-S2 control: sequential outcomes are not reproducible.');
requireCondition($s2Expected['postCheck'] === [RateLimitResultDTO::DECISION_SOFT_BLOCK, 1, 'NORMAL', null], 'F05-S2 control: unexpected post-update checkOnly ' . json_encode($s2Expected['postCheck']));

$s2ConcSpec = $s2Spec('consumer-concurrency-s2');
$s2ConcPre = $concFresh($s2ConcSpec);
$s2ConcRt = $concRuntime($s2ConcSpec, $s2Emitter);
$s2Run = ConcurrencyCoordinator::run($workerScript, [$s2ConcSpec, $s2ConcSpec]);
$s2ConcPost = $concSnapshot($s2ConcSpec);
$s2ConcPostCheck = $s2ConcRt->limit(ConcurrencyFixture::context($s2ConcSpec), RateLimitCommand::checkOnly(ConcurrencyFixture::POLICY));
$s2Observed = [
    'run' => $s2Run,
    'pre' => $s2ConcPre,
    'post' => $s2ConcPost,
    'postCheck' => $concCheckOutcome($s2ConcPostCheck),
];
$assertScoreEvaluation($s2Observed, $s2Expected);
requireCondition($s2Emitter->signals() === [], 'F05-S2: parent runtimes emitted failure signals.');

// Permanent detector controls (F323-03/04). Each must be rejected with the exact intended reason (and worker /
// exit code where applicable); any other exception propagates and fails verification.
$concExpectRejection = static function (string $label, callable $probe, string $reason, ?int $workerIndex = null, ?int $exitCode = null): array {
    try {
        $probe();
    } catch (ConcurrencyVerificationException $e) {
        requireCondition($e->reason === $reason, "F05 detector {$label}: rejected as {$e->reason} instead of {$reason}: {$e->getMessage()}");
        requireCondition($workerIndex === null || $e->workerIndex === $workerIndex, "F05 detector {$label}: rejected for worker " . var_export($e->workerIndex, true) . " instead of {$workerIndex}.");
        requireCondition($exitCode === null || $e->exitCode === $exitCode, "F05 detector {$label}: exit " . var_export($e->exitCode, true) . " instead of {$exitCode}.");
        // Outer protection: a child the coordinator handed back unreaped is killed and reaped here (bounded), so no
        // detector leaves an orphan behind.
        $outerReaped = 0;
        foreach ($e->unreapedProcesses as $index => $process) {
            requireCondition(is_resource($process), "F05 detector {$label}: unreaped worker {$index} handle is not open.");
            proc_terminate($process, 9);
            $deadline = hrtime(true) + 5_000_000_000;
            do {
                $status = proc_get_status($process);
                if ($status['running']) {
                    usleep(10_000);
                }
            } while ($status['running'] && hrtime(true) < $deadline);
            requireCondition(! $status['running'], "F05 detector {$label}: worker {$index} survived the outer termination.");
            proc_close($process);
            $outerReaped++;
        }

        return ['reason' => $e->reason, 'workerIndex' => $e->workerIndex, 'exitCode' => $e->exitCode, 'cleanupDiagnostics' => $e->cleanupDiagnostics, 'cleanupEvidence' => $e->cleanupEvidence, 'outerReaped' => $outerReaped];
    }
    throw new RuntimeException("F05 detector {$label}: probe was accepted (expected {$reason}).");
};
// Coordinator controls: fault on worker 0, a normal worker 1, each in its own fresh namespace.
$concDetectorRun = static function (string $name, string $fault, array $options = []) use ($s2Spec, $concFresh, $workerScript): array {
    $spec = $s2Spec("consumer-concurrency-det-{$name}");
    $concFresh($spec);

    return ConcurrencyCoordinator::run(
        $workerScript,
        [array_replace($spec, ['fault' => $fault]), $spec],
        $options['ready'] ?? 30.0,
        30.0,
        30.0,
        $options['ops'] ?? [],
        $options['reap'] ?? 5.0,
    );
};
$concBrokenProcClose = ['proc_close' => static function ($process): int {
    proc_close($process);

    return -99;
}];
$detectors = [
    'noOverlap' => $concExpectRejection('no-overlap impostor', static fn() => $concDetectorRun('nooverlap', 'no_overlap'), ConcurrencyVerificationException::MISSING_OVERLAP, 0),
    'workerFailure' => $concExpectRejection('worker exit 7', static fn() => $concDetectorRun('exit', 'exit_nonzero'), ConcurrencyVerificationException::PROCESS_FAILURE, 0, 7),
    'invalidProtocol' => $concExpectRejection('invalid protocol', static fn() => $concDetectorRun('protocol', 'bad_protocol'), ConcurrencyVerificationException::PROTOCOL_VIOLATION, 0),
    'malformedResult' => $concExpectRejection('malformed result', static fn() => $concDetectorRun('malformed', 'malformed_output'), ConcurrencyVerificationException::MALFORMED_OUTPUT, 0),
    'incompleteResult' => $concExpectRejection('result without decision', static fn() => $concDetectorRun('incomplete', 'incomplete_output'), ConcurrencyVerificationException::MALFORMED_OUTPUT, 0),
    'readyTimeout' => $concExpectRejection('ready timeout', static fn() => $concDetectorRun('timeout', 'hang_before_ready', ['ready' => 2.0]), ConcurrencyVerificationException::TIMEOUT),
    'cleanupFailureAlone' => $concExpectRejection('cleanup failure after success', static fn() => $concDetectorRun('cleanup', 'none', ['ops' => $concBrokenProcClose]), ConcurrencyVerificationException::CLEANUP_FAILURE),
    'primaryWithCleanupFailure' => $concExpectRejection('worker failure plus cleanup failure', static fn() => $concDetectorRun('cleanup-primary', 'exit_nonzero', ['ops' => $concBrokenProcClose]), ConcurrencyVerificationException::PROCESS_FAILURE, 0, 7),
    // Live child the coordinator cannot terminate: proc_terminate does nothing, the bounded reap wait (1s) expires,
    // the blocking proc_close is skipped and the handles are returned; the timeout stays the primary failure.
    'terminationFailure' => $concExpectRejection('termination failure on a live child', static fn() => $concDetectorRun('terminate', 'hang_before_ready', ['ready' => 1.0, 'reap' => 1.0, 'ops' => ['proc_terminate' => static fn($process, int $signal): bool => false]]), ConcurrencyVerificationException::TIMEOUT),
    // A cleanup step that throws (worker 0 stdout close) must not skip the remaining steps of either worker.
    'cleanupStepThrows' => $concExpectRejection('throwing cleanup step', static function () use ($concDetectorRun): array {
        $thrown = false;

        return $concDetectorRun('cleanup-throw', 'none', ['ops' => ['fclose' => static function ($stream) use (&$thrown): bool {
            if (! $thrown && str_contains(stream_get_meta_data($stream)['mode'], 'r')) {
                $thrown = true;
                fclose($stream);

                throw new RuntimeException('injected cleanup failure');
            }

            return fclose($stream);
        }]]);
    }, ConcurrencyVerificationException::CLEANUP_FAILURE),
];
$concUnreapedDiagnostics = array_values(array_filter($detectors['terminationFailure']['cleanupDiagnostics'], static fn(string $d): bool => str_contains($d, 'not reaped (blocking proc_close skipped)')));
requireCondition(count($concUnreapedDiagnostics) === 2 && $detectors['terminationFailure']['outerReaped'] === 2, 'F05 detector termination failure: live children were not reported unreaped and handed back: ' . json_encode($detectors['terminationFailure']['cleanupDiagnostics']));
requireCondition(array_column($detectors['terminationFailure']['cleanupEvidence'], 'reaped') === [false, false], 'F05 detector termination failure: a live child was reported reaped.');
requireCondition(count($detectors['cleanupStepThrows']['cleanupDiagnostics']) === 1 && str_contains($detectors['cleanupStepThrows']['cleanupDiagnostics'][0], 'worker 0: closing stdout threw RuntimeException: injected cleanup failure'), 'F05 detector throwing cleanup step: unexpected diagnostics ' . json_encode($detectors['cleanupStepThrows']['cleanupDiagnostics']));
requireCondition(array_map(static fn(array $e): array => [$e['reaped'], $e['pipesClosed']], $detectors['cleanupStepThrows']['cleanupEvidence']) === [[true, 1], [true, 2]], 'F05 detector throwing cleanup step: remaining cleanup did not run: ' . json_encode($detectors['cleanupStepThrows']['cleanupEvidence']));
foreach ($detectors as $name => $detector) {
    requireCondition($name === 'terminationFailure' || $detector['outerReaped'] === 0, "F05 detector {$name}: left an unreaped worker.");
}
requireCondition($detectors['readyTimeout']['cleanupDiagnostics'] === [], 'F05 detector ready timeout: the hung worker was not terminated and reaped cleanly.');
requireCondition(count($detectors['cleanupFailureAlone']['cleanupDiagnostics']) === 2, 'F05 detector cleanup failure: expected one diagnostic per worker.');
requireCondition(count($detectors['primaryWithCleanupFailure']['cleanupDiagnostics']) === 2, 'F05 detector primary + cleanup failure: cleanup diagnostics were not attached to the primary failure.');
foreach (['noOverlap', 'workerFailure', 'invalidProtocol', 'malformedResult', 'incompleteResult'] as $detector) {
    requireCondition($detectors[$detector]['cleanupDiagnostics'] === [], "F05 detector {$detector}: cleanup did not complete.");
}

// Oracle controls: the real observations with exactly one invariant broken each, all else valid.
$concMutateWorker = static function (array $obs, int $index, callable $mutate): array {
    $obs['run']['workers'][$index] = $mutate($obs['run']['workers'][$index]);

    return $obs;
};
$s1AcceptedIndex = $concOutcome($s1Run['workers'][0]) === $s1Expected['acceptedOutcome'] ? 0 : 1;
$s1WrongEffect = $s1CtrlSingle;
$s1WrongEffect['scopes']['k4']['effectiveScore']++;
$s2WrongBudget = $s2Expected['two'];
$s2WrongBudget['budget']['accountBudget']['count']++;
$s2SoftIndex = $s2Run['workers'][0]['decision'] === RateLimitResultDTO::DECISION_SOFT_BLOCK ? 0 : 1;
$s2NoOverlap = $s2Observed;
$s2NoOverlap['run']['overlapVerified'] = false;
$oracleControls = [
    'S1_ACCEPT_COUNT' => fn() => $assertPermitSettlement($concMutateWorker($s1Observed, 1 - $s1AcceptedIndex, static fn(array $w): array => array_replace($w, ['cause' => null, 'scope' => null])), $s1Expected),
    'S1_WORKER_INVALID' => fn() => $assertPermitSettlement($concMutateWorker($s1Observed, $s1AcceptedIndex, static function (array $w): array {
        unset($w['decision']);

        return $w;
    }), $s1Expected),
    'S1_MISSING_EFFECT' => fn() => $assertPermitSettlement(array_replace($s1Observed, ['post' => $s1ConcPre, 'afterReplay' => $s1ConcPre]), $s1Expected),
    'S1_REPEATED_EFFECT' => fn() => $assertPermitSettlement(array_replace($s1Observed, ['post' => $s1CtrlRepeated, 'afterReplay' => $s1CtrlRepeated]), $s1Expected),
    'S1_STATE_MISMATCH' => fn() => $assertPermitSettlement(array_replace($s1Observed, ['post' => $s1WrongEffect, 'afterReplay' => $s1WrongEffect]), $s1Expected),
    'S1_REPLAY_NOT_DUPLICATE' => fn() => $assertPermitSettlement(array_replace($s1Observed, ['replayOutcome' => $s1Expected['acceptedOutcome']]), $s1Expected),
    'S1_REPLAY_MUTATED' => fn() => $assertPermitSettlement(array_replace($s1Observed, ['afterReplay' => $s1CtrlRepeated]), $s1Expected),
    // Claim, replay and score evidence all stay valid; only the admission-scope effect is missing or wrong.
    'S1_ADMISSION_MISSING' => fn() => $assertPermitSettlement(array_replace($s1Observed, ['admissionProbe' => $s1Expected['admissionUnapplied']]), $s1Expected),
    'S1_ADMISSION_MISMATCH' => fn() => $assertPermitSettlement(array_replace($s1Observed, ['admissionProbe' => [RateLimitResultDTO::DECISION_SOFT_BLOCK, 1, 'NORMAL', 'account_bucket', 'account']]), $s1Expected),
    'S2_OVERLAP' => fn() => $assertScoreEvaluation($s2NoOverlap, $s2Expected),
    'S2_WORKER_INVALID' => fn() => $assertScoreEvaluation($concMutateWorker($s2Observed, 0, static function (array $w): array {
        unset($w['decision']);

        return $w;
    }), $s2Expected),
    // Each result alone is a sequential outcome; only the pair is wrong (two ALLOW / two SOFT_BLOCK), final state valid.
    'S2_OUTCOME_PAIR#both-allow' => fn() => $assertScoreEvaluation($concMutateWorker($s2Observed, $s2SoftIndex, static fn(array $w): array => array_replace($w, ['decision' => RateLimitResultDTO::DECISION_ALLOW, 'blockLevel' => 0])), $s2Expected),
    'S2_OUTCOME_PAIR#both-soft-block' => fn() => $assertScoreEvaluation($concMutateWorker($s2Observed, 1 - $s2SoftIndex, static fn(array $w): array => array_replace($w, ['decision' => RateLimitResultDTO::DECISION_SOFT_BLOCK, 'blockLevel' => 1])), $s2Expected),
    'S2_WORKER_OUTCOME' => fn() => $assertScoreEvaluation($concMutateWorker($s2Observed, 0, static fn(array $w): array => array_replace($w, ['decision' => RateLimitResultDTO::DECISION_HARD_BLOCK, 'blockLevel' => 2])), $s2Expected),
    'S2_WORKER_FALLBACK' => fn() => $assertScoreEvaluation($concMutateWorker($s2Observed, 1, static fn(array $w): array => array_replace($w, ['failureSignals' => 1])), $s2Expected),
    'S2_MISSING_EFFECT' => fn() => $assertScoreEvaluation(array_replace($s2Observed, ['post' => $s2Expected['pre']]), $s2Expected),
    'S2_LOST_UPDATE' => fn() => $assertScoreEvaluation(array_replace($s2Observed, ['post' => $s2Expected['one']]), $s2Expected),
    'S2_DUPLICATED_UPDATE' => fn() => $assertScoreEvaluation(array_replace($s2Observed, ['post' => $s2Expected['three']]), $s2Expected),
    'S2_STATE_MISMATCH' => fn() => $assertScoreEvaluation(array_replace($s2Observed, ['post' => $s2WrongBudget]), $s2Expected),
    'S2_POST_CHECK' => fn() => $assertScoreEvaluation(array_replace($s2Observed, ['postCheck' => [RateLimitResultDTO::DECISION_ALLOW, 0, 'NORMAL', null]]), $s2Expected),
];
$oracleControlResults = [];
foreach ($oracleControls as $check => $probe) {
    $oracleControlResults[$check] = $concExpectRejection("oracle {$check}", $probe, explode('#', $check)[0])['reason'];
}

// Detector isolation: the controls ran in their own namespaces and left the scenario state untouched.
requireCondition(count($concurrencyNamespaces) === count(array_unique($concurrencyNamespaces)), 'F05: concurrency namespaces are not distinct.');
requireCondition($concSnapshot($s1ConcSpec) === $s1ConcAfterReplay, 'F05: detector controls changed the S1 scenario state.');
requireCondition($concSnapshot($s2ConcSpec) === $s2ConcPost, 'F05: detector controls changed the S2 scenario state.');

$concWorkerEvidence = static fn(array $run) => array_map(
    static fn(array $e, array $w): array => ['pid' => $e['pid'], 'events' => $e['events'], 'exit' => $e['exit'], 'cleanup' => $e['cleanup'], 'outcome' => [$w['decision'], $w['blockLevel'], $w['failureMode'], $w['cause'], $w['scope']], 'failureSignals' => $w['failureSignals']],
    $run['evidence'],
    $run['workers'],
);
$concurrencySummary = [
    'fixture' => ['source' => ConcurrencyFixture::class, 'userAgent' => $concurrencyFixtureBase['userAgent'], 'deviceFingerprint' => $concurrencyFixtureBase['deviceFingerprint'], 'clock' => $concurrencyFixtureBase['clock'], 'stateOracle' => 'RateLimiterBuilder::buildOperationalReader()->readScorePolicy()'],
    'permitSettlement' => [
        'namespace' => $s1ConcSpec['namespace'],
        'overlap' => 'verified at the first public executor call of both workers',
        'workers' => $concWorkerEvidence($s1Run),
        'acceptedSettlements' => 1,
        'permitDuplicates' => 1,
        'material' => ['pre' => $concMaterial($s1ConcPre), 'post' => $concMaterial($s1ConcPost), 'singleControl' => $concMaterial($s1CtrlSingle), 'repeatedControl' => $concMaterial($s1CtrlRepeated)],
        'stateEqualsSingleSettlementControl' => $s1ConcPost === $s1CtrlSingle,
        'replay' => $s1Observed['replayOutcome'],
        'replayLeftStateUnchanged' => $s1ConcAfterReplay === $s1ConcPost,
        'admission' => ['probe' => $s1ConcAdmission, 'singleControl' => $s1Expected['admissionApplied'], 'unsettledControl' => $s1Expected['admissionUnapplied'], 'unsettledControlAfterSettle' => $s1UnsAdmissionAfter],
        'postCheck' => $s1Observed['postCheck'],
    ],
    'scoreEvaluation' => [
        'namespace' => $s2ConcSpec['namespace'],
        'overlap' => 'verified at the first public executor call of both workers; a save conflict is not asserted',
        'workers' => $concWorkerEvidence($s2Run),
        'material' => ['pre' => $concMaterial($s2ConcPre), 'post' => $concMaterial($s2ConcPost), 'oneUpdateControl' => $concMaterial($s2Expected['one']), 'twoUpdateControl' => $concMaterial($s2Expected['two']), 'threeUpdateControl' => $concMaterial($s2Expected['three'])],
        'stateEqualsTwoUpdateControl' => $s2ConcPost === $s2Expected['two'],
        'outcomePairEqualsSequentialPair' => true,
        'postCheck' => $s2Observed['postCheck'],
    ],
    'detectorControls' => $detectors,
    'oracleControls' => $oracleControlResults,
    'isolation' => ['namespaces' => $concurrencyNamespaces, 'scenarioStateUnchangedByControls' => true],
];

$keys = redisKeys($raw);
requireCondition(count($keys) > 0, 'No Redis persistence was observable.');
echo json_encode(['status' => 'PASS', 'packageInstallPath' => $installPath, 'productionAutoload' => true, 'packageTestNamespaceAvailable' => false, 'reentryTiming' => ['loginLevel' => $reentryLoginHard->blockLevel, 'otpLevel' => $reentryOtpHard->blockLevel, 'customLevel' => $customHard->blockLevel, 'sharedWaitSeconds' => $sharedWaitSeconds], 'login' => ['checkOnly' => resultShape($loginCheck), 'recordFailure' => resultShape($loginFailure), 'recordSuccess' => resultShape($loginSuccess), 'progression' => array_map('resultShape', $loginProgression), 'persistenceProof' => true, 'postPunishmentReentry' => ['checkOnly' => resultShape($reentryLoginCheck), 'claim' => $reentryLoginClaim, 'secondClaim' => $reentryLoginSecondClaim]], 'otp' => resultShape($otp), 'otpPostPunishmentReentry' => ['checkOnly' => resultShape($reentryOtpCheck), 'claim' => $reentryOtpClaim, 'secondClaim' => $reentryOtpSecondClaim], 'customOptIn' => ['checkOnly' => resultShape($customCheck), 'claim' => $customClaim, 'secondClaim' => $customSecondClaim], 'apiHeavy' => resultShape($api), 'credentialSpray' => array_map('resultShape', $spray), 'sprayLifecycle' => ['recordSuccess' => resultShape($spraySuccess), 'subjectFourCheckOnly' => resultShape($spraySubjectFour)], 'trustedSession' => resultShape($trusted), 'untrustedFollowUp' => resultShape($untrustedFollowUp), 'trustedNonK1' => resultShape($trustedNonK1), 'rotations' => $rotationCases, 'budgetMigration' => ['previousCount' => (int) $previousBudgetMap['count'], 'currentCount' => (int) $currentBudgetMap['count'], 'epochStartPreserved' => true, 'previousReadOnly' => true], 'simpleThrottle' => ['consume1' => simpleResultShape($simpleFirst), 'consume2' => simpleResultShape($simpleSecond), 'consume3Denied' => simpleResultShape($simpleThird), 'newRedisKeys' => count($simpleNewKeys), 'rawSubjectHiddenFromKeys' => true, 'unknownPolicyRejected' => $unknownSimplePolicyRejected, 'weighted' => ['cost2' => simpleResultShape($weightedFirst), 'cost3' => simpleResultShape($weightedSecond), 'cost6Denied' => simpleResultShape($weightedDenied), 'persistedCount' => $weightedSnapshot->count, 'operationalRemaining' => $weightedSnapshot->remaining, 'stableResetAt' => $weightedFirst->resetAt === $weightedDenied->resetAt], 'rotation' => ['oldGeneration' => simpleResultShape($simpleOldResult), 'migratedIntoCurrent' => simpleResultShape($simpleMigrated), 'previousReadOnly' => $simplePreviousStateAfter === $simplePreviousStateBefore], 'backendFailure' => simpleResultShape($simpleFailureResult), 'storeRateLimiterExceptionPropagates' => $simpleRateLimiterExceptionPropagated], 'failureSemantics' => ['login' => resultShape($loginFailureMode), 'otp' => resultShape($otpFailureMode), 'apiHeavy' => resultShape($apiFailureMode)], 'customFallbackConfiguration' => ['auth' => ['enteredFallback' => resultShape($customSemanticAuthFallback[2]), 'accountCapAllowed' => resultShape($customSemanticAuthFallback[6]), 'accountCapExceeded' => resultShape($customSemanticAuthFallback[7])], 'api' => ['ipUaCapAllowed' => resultShape($customApiFallback[79]), 'ipUaCapExceeded' => resultShape($customApiFallback[80])]], 'circuit' => ['openGuard' => resultShape($openGuardResult), 'halfOpenProbe' => resultShape($halfOpenResult), 'closedRecovery' => resultShape($closedResult), 'normalWorkloadSuppressedWhileOpen' => true, 'signalCount' => count($circuitSignals->signals()), 'signalTypes' => array_values(array_unique(array_map(static fn($signal): string => $signal->type, $circuitSignals->signals())))], 'extRedisCompatibility' => ['pingRepresentation' => get_debug_type($phpRedisPing), 'healthy' => true, 'emptyRedisFirstRequest' => true, 'circuitRecovered' => true, 'wrongTypeCircuitState' => $wrongTypeFailure], 'admission' => $admissionSummary, 'concurrency' => $concurrencySummary, 'redisPersistence' => ['keyCount' => count($keys)], 'failureSignals' => count($signals->signals())], JSON_THROW_ON_ERROR) . PHP_EOL;
