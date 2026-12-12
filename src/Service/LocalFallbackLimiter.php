<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Service;

use Maatify\RateLimiter\Config\BlockPolicyInterface;
use Maatify\RateLimiter\Config\FailureFallbackConfigurationProviderInterface;
use Maatify\RateLimiter\Enum\FailureFallbackDimensionEnum;
use Maatify\RateLimiter\DTO\FailureFallbackConfigurationDTO;
use Maatify\SharedCommon\Contracts\ClockInterface;

/**
 * Applies bounded in-process limits while the distributed backend is degraded.
 *
 * Counters are process-local and therefore provide a safety fallback, not a
 * replacement for the configured persistent store. This runtime applies
 * exactly the effective {@see FailureFallbackConfigurationDTO} a policy
 * declares through {@see FailureFallbackConfigurationProviderInterface};
 * package-owned official presets and host-owned direct custom
 * configurations share this same evaluation with no separate code path. A
 * policy without a valid bounded configuration receives no unbounded
 * degraded/fail-open allowance.
 */
class LocalFallbackLimiter
{
    private const MAX_TRACKED_SUBJECTS = 4096;

    /**
     * Retry hint for a denial that has no fixed window to derive a reset from
     * (a degraded policy without a valid bounded configuration). It is the
     * historical value, kept unchanged so that denial is never relaxed.
     */
    private const UNWINDOWED_DENIAL_RETRY_AFTER = 60;

    /**
     * A counter's lifetime is kept as the instant it was created plus the seconds that were left in its window at that
     * moment, never as a window start or end instant: either bound can lie outside the platform `int` range (a 32-bit
     * build near 2147483647 or -2147483648), while the lifetime and the elapsed time are always bounded by the window.
     * The lifetime belongs to the counter itself, so every later read (Retry-After, cleanup) uses that same window even
     * when another configuration of the same policy name shares the counter.
     *
     * @var array<string, array{count: int, createdAt: int, lifetime: int}>
     */
    private static array $counters = [];

    /** @var array<string, array<string, true>> */
    private static array $trackedSubjects = [];

    /** @var array<string, array{createdAt: int, lifetime: int}> */
    private static array $trackedSubjectExpiries = [];

    /**
     * Evaluate and consume the process-local fallback window for the request.
     *
     * When `$mode` is `'DEGRADED_MODE'` or `'FAIL_OPEN'`, this method delegates
     * to {@see self::evaluate()}, runs expired-entry GC, and mutates
     * process-local fallback counters (consuming each applicable rule once). It
     * is NOT a read-only pre-check, must not be used in a check-then-consume
     * pattern, and is NOT a standalone final policy decision:
     * {@see RateLimiterEngine} owns the final decision and handles
     * `'FAIL_CLOSED'` without calling this service.
     *
     * When `$mode` is neither `'DEGRADED_MODE'` nor `'FAIL_OPEN'` (including
     * `'FAIL_CLOSED'`), {@see self::evaluate()} performs expired-entry GC and
     * returns `null` without applying any fallback quota, so this method
     * returns `true`; that return value is not a `'FAIL_CLOSED'` allow
     * decision. When `$mode` is `'DEGRADED_MODE'` or `'FAIL_OPEN'` and the
     * policy has no valid bounded fallback configuration or no applicable rule
     * for the request context, it denies conservatively (`false`) without
     * consuming a counter.
     *
     * Each applicable rule in the policy's effective configuration is evaluated
     * independently and namespaced by policy identity, so different reusable
     * policies never share process-local counters even when their numeric
     * values are identical.
     */
    public static function check(ClockInterface $clock, BlockPolicyInterface $policy, string $mode, string $ip, ?string $accountId = null, string $ua = ''): bool
    {
        return self::evaluate($clock, $policy, $mode, $ip, $accountId, $ua) === null;
    }

    /**
     * Evaluate and consume every applicable fallback rule once and return the Retry-After hint.
     *
     * Runs expired-entry GC on every call. Fallback quotas apply only when
     * `$mode` is `'DEGRADED_MODE'` or `'FAIL_OPEN'`: for any other `$mode`
     * (including `'FAIL_CLOSED'`), this method returns `null` without applying
     * fallback rules or granting a `'FAIL_CLOSED'` allowance
     * ({@see RateLimiterEngine} handles `'FAIL_CLOSED'` without calling this
     * service).
     *
     * Within `'DEGRADED_MODE'` or `'FAIL_OPEN'`, returns `null` when the
     * request is permitted (only after at least one rule has been applied and
     * consumed). When denied, returns the largest remaining fixed-window time,
     * in seconds, among the dimensions that denied this same evaluation,
     * assuming no further requests arrive. It is a wait hint, not a guarantee
     * that the next request is accepted. Each applicable rule's counter is
     * mutated/consumed exactly once per evaluation, so callers must use this
     * method instead of {@see self::check()} followed by a second query. When
     * no valid bounded configuration or applicable rule exists for the request
     * context, the conservative windowless denial (`60`) is returned and
     * nothing is counted (#283).
     *
     * @internal Runtime collaborator of {@see RateLimiterEngine}.
     *
     * @return int<1, max>|null
     */
    public static function evaluate(ClockInterface $clock, BlockPolicyInterface $policy, string $mode, string $ip, ?string $accountId = null, string $ua = ''): ?int
    {
        self::gc($clock);

        if ($mode !== 'DEGRADED_MODE' && $mode !== 'FAIL_OPEN') {
            return null;
        }

        $configuration = OwnershipRegistry::crossing($clock, fn() => self::configuration($policy));
        if ($configuration === null || $configuration->rules === []) {
            return self::UNWINDOWED_DENIAL_RETRY_AFTER;
        }

        $normalizedIp = self::getIpPrefix($ip);
        // Use the package canonical browser-major normalization for K2 parity.
        $normalizedUa = DeviceIdentityResolver::normalizeUserAgent($ua);
        $namespace = OwnershipRegistry::crossing($clock, fn() => self::namespace($policy));

        $retryAfter = null;
        $applied = false;
        foreach ($configuration->rules as $rule) {
            $key = match ($rule->dimension) {
                FailureFallbackDimensionEnum::ACCOUNT => IdentityPresence::isPresent($accountId)
                    ? "{$namespace}:account:{$accountId}"
                    : null,
                FailureFallbackDimensionEnum::IP_PREFIX => "{$namespace}:ip_prefix:{$normalizedIp}",
                FailureFallbackDimensionEnum::IP_PREFIX_NORMALIZED_USER_AGENT => "{$namespace}:ip_prefix_ua:" . md5("{$normalizedIp}:{$normalizedUa}"),
            };

            if ($key === null) {
                continue;
            }

            $applied = true;
            $population = "{$namespace}:{$rule->dimension->value}";
            $subject = $key;
            $ruleRetryAfter = self::incrementAndCheck($clock, $population, $subject, $rule->limit, $rule->windowSeconds);
            if ($ruleRetryAfter !== null && ($retryAfter === null || $ruleRetryAfter > $retryAfter)) {
                $retryAfter = $ruleRetryAfter;
            }
        }

        // #283: an allowance is only ever granted by a rule that was applied to this request. A configuration none of whose rules
        // applies to the context (an ACCOUNT-only configuration and a request without an account) is not a bound, so the answer is
        // the same conservative, windowless refusal as a missing configuration, and no counter was consumed.
        if (!$applied) {
            return self::UNWINDOWED_DENIAL_RETRY_AFTER;
        }

        return $retryAfter;
    }

    private static function configuration(BlockPolicyInterface $policy): ?FailureFallbackConfigurationDTO
    {
        return $policy instanceof FailureFallbackConfigurationProviderInterface
            ? $policy->getFailureFallbackConfiguration()
            : null;
    }

    private static function namespace(BlockPolicyInterface $policy): string
    {
        return 'fallback:' . hash('sha256', $policy->getName());
    }

    private static function getIpPrefix(string $ip): string
    {
        return SourcePrefix::of($ip);
    }

    /**
     * @return int<1, max>|null Remaining seconds of the denying window, or null when permitted.
     */
    private static function incrementAndCheck(ClockInterface $clock, string $population, string $subject, int $limit, int $window): ?int
    {
        $now = $clock->now()->getTimestamp();
        $bucket = self::bucketOf($now, $window);
        $lifetime = self::remainingInWindow($now, $window);
        $populationKey = "{$population}:{$bucket}";
        $tracked = self::$trackedSubjects[$populationKey] ?? [];
        if (isset($tracked[$subject])) {
            $bucketKey = "{$populationKey}:subject:" . hash('sha256', $subject);
        } elseif (count($tracked) < self::MAX_TRACKED_SUBJECTS) {
            $tracked[$subject] = true;
            self::$trackedSubjects[$populationKey] = $tracked;
            self::$trackedSubjectExpiries[$populationKey] = ['createdAt' => $now, 'lifetime' => $lifetime];
            $bucketKey = "{$populationKey}:subject:" . hash('sha256', $subject);
        } else {
            $bucketKey = "{$populationKey}:overflow";
        }

        if (!isset(self::$counters[$bucketKey])) {
            self::$counters[$bucketKey] = [
                'count' => 0,
                'createdAt' => $now,
                'lifetime' => $lifetime,
            ];
        }
        self::$counters[$bucketKey]['count']++;
        if (self::$counters[$bucketKey]['count'] <= $limit) {
            return null;
        }

        return max(1, self::$counters[$bucketKey]['lifetime'] - ($now - self::$counters[$bucketKey]['createdAt']));
    }

    /**
     * Index of the fixed window containing `$now` (floor division), exact for negative instants and never leaving the `int` range.
     */
    private static function bucketOf(int $now, int $window): int
    {
        $bucket = intdiv($now, $window);

        return $now % $window < 0 ? $bucket - 1 : $bucket;
    }

    /**
     * Seconds from `$now` to the end of its fixed window, in 1..`$window`, without forming the window start or end.
     */
    private static function remainingInWindow(int $now, int $window): int
    {
        $position = $now % $window;
        if ($position < 0) {
            $position += $window;
        }

        return $window - $position;
    }

    private static function hasExpired(int $now, int $createdAt, int $lifetime): bool
    {
        return $now - $createdAt >= $lifetime;
    }

    private static function gc(ClockInterface $clock): void
    {
        $now = $clock->now()->getTimestamp();
        $expiredAny = false;
        foreach (self::$counters as $bucketKey => $counter) {
            if (self::hasExpired($now, $counter['createdAt'], $counter['lifetime'])) {
                unset(self::$counters[$bucketKey]);
                $expiredAny = true;
            }
        }
        if (!$expiredAny) {
            return;
        }
        foreach (self::$trackedSubjects as $populationKey => $subjects) {
            foreach ($subjects as $subject => $_) {
                $bucketKey = "{$populationKey}:subject:" . hash('sha256', $subject);
                if (!isset(self::$counters[$bucketKey])) {
                    unset(self::$trackedSubjects[$populationKey][$subject]);
                }
            }
            if (self::$trackedSubjects[$populationKey] === []) {
                unset(self::$trackedSubjects[$populationKey]);
                unset(self::$trackedSubjectExpiries[$populationKey]);
            }
        }
    }
}
