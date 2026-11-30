<?php

declare(strict_types=1);

namespace ConsumerVerification;

use DateTimeImmutable;
use InvalidArgumentException;
use Maatify\RateLimiter\Builder\RateLimiterBuilder;
use Maatify\RateLimiter\Command\RateLimitCommand;
use Maatify\RateLimiter\Config\LoginProtectionAdmissionPolicy;
use Maatify\RateLimiter\Config\LoginProtectionPolicy;
use Maatify\RateLimiter\Config\RateLimiterConfig;
use Maatify\RateLimiter\Contract\FailureSignalEmitterInterface;
use Maatify\RateLimiter\DTO\RateLimitContextDTO;
use Maatify\RateLimiter\Repository\Redis\RedisCommandExecutorInterface;
use Maatify\RateLimiter\Repository\Redis\RedisFullCapabilityStore;

/**
 * One source for the G5-F05 concurrency fixture (#322).
 *
 * The parent seed, the sequential controls, the operational reader and every worker
 * build their configuration, clock, context and policy from the same specification
 * through these methods, so their effective public context is identical by
 * construction. Every field is required; nothing falls back to a default.
 */
final class ConcurrencyFixture
{
    public const string SCENARIO_ADMISSION_SETTLE = 'admission_settle';
    public const string SCENARIO_SCORE_EVALUATE = 'score_evaluate';
    public const string POLICY = 'login_protection';

    private const array STRING_FIELDS = ['scenario', 'host', 'namespace', 'keySecret', 'fingerprintSecret', 'environment', 'ip', 'userAgent', 'accountId', 'deviceFingerprint', 'fault'];
    private const array ADMISSION_FIELDS = ['bindingSecret', 'trustDomain', 'stateSecret'];

    /**
     * @param array<string, mixed> $spec
     * @return array<string, mixed>
     */
    public static function validate(array $spec): array
    {
        foreach (self::STRING_FIELDS as $field) {
            if (! is_string($spec[$field] ?? null) || $spec[$field] === '') {
                throw new InvalidArgumentException("Concurrency fixture field {$field} is missing or empty.");
            }
        }
        if (! is_int($spec['port'] ?? null) || ! is_int($spec['clock'] ?? null)) {
            throw new InvalidArgumentException('Concurrency fixture port and clock must be integers.');
        }
        if ($spec['scenario'] === self::SCENARIO_ADMISSION_SETTLE) {
            foreach (self::ADMISSION_FIELDS as $field) {
                if (! is_string($spec[$field] ?? null) || $spec[$field] === '') {
                    throw new InvalidArgumentException("Concurrency fixture field {$field} is missing or empty.");
                }
            }
        } elseif ($spec['scenario'] !== self::SCENARIO_SCORE_EVALUATE) {
            throw new InvalidArgumentException("Unknown concurrency scenario {$spec['scenario']}.");
        }

        return $spec;
    }

    /**
     * @param array<string, mixed> $spec
     */
    public static function builder(array $spec, RedisCommandExecutorInterface $executor, FailureSignalEmitterInterface $emitter): RateLimiterBuilder
    {
        $spec = self::validate($spec);
        $admission = $spec['scenario'] === self::SCENARIO_ADMISSION_SETTLE;
        $config = $admission
            ? new RateLimiterConfig($spec['keySecret'], $spec['fingerprintSecret'], $spec['environment'], null, null, $spec['bindingSecret'], null, $spec['trustDomain'], $spec['stateSecret'])
            : new RateLimiterConfig($spec['keySecret'], $spec['fingerprintSecret'], $spec['environment']);

        return RateLimiterBuilder::fromFullCapabilityStore($config, new RedisFullCapabilityStore($executor, $spec['namespace']), $emitter)
            ->withPolicy($admission ? new LoginProtectionAdmissionPolicy() : new LoginProtectionPolicy())
            ->withClock(new FixedClock((new DateTimeImmutable())->setTimestamp($spec['clock'])));
    }

    /**
     * @param array<string, mixed> $spec
     */
    public static function context(array $spec): RateLimitContextDTO
    {
        $spec = self::validate($spec);

        return new RateLimitContextDTO($spec['ip'], $spec['userAgent'], $spec['accountId'], ['device' => $spec['deviceFingerprint']]);
    }

    /**
     * The contended public command: a failure outcome (settling the issued permit in the admission scenario).
     *
     * @param array<string, mixed> $spec
     */
    public static function command(array $spec): RateLimitCommand
    {
        $spec = self::validate($spec);
        if ($spec['scenario'] === self::SCENARIO_ADMISSION_SETTLE && (! is_string($spec['permit'] ?? null) || $spec['permit'] === '')) {
            throw new InvalidArgumentException('Concurrency fixture field permit is missing or empty.');
        }

        return $spec['scenario'] === self::SCENARIO_ADMISSION_SETTLE
            ? new RateLimitCommand(self::POLICY, 1, false, true, false, $spec['permit'])
            : RateLimitCommand::recordFailure(self::POLICY);
    }
}
