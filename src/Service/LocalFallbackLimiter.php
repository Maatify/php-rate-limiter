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
 * policy with no declared fallback configuration, an empty rule list, or no
 * rule applicable to the request context receives no unbounded
 * degraded/fail-open allowance (semantic configuration validation itself is
 * owned by {@see RateLimiterEngine} at policy registration, DEC-011).
 */
class LocalFallbackLimiter
{
    /**
     * Maximum number of distinct tracked subjects per fallback population
     * (policy name, dimension, and window bucket) per DEC-015; active entries
     * are never evicted, and unseen subjects at or above this cap share the
     * population's conservative overflow bucket.
     */
    private const MAX_TRACKED_SUBJECTS = 4096;

    /**
     * Retry hint for a denial that has no fixed window to derive a reset from
     * (a degraded policy with no declared fallback configuration, an empty rule
     * list, or no rule applicable to the request context). It is the historical
     * value, kept unchanged so that denial is never relaxed.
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

    /**
     * Per-population index of currently active tracked subjects
     * (`populationKey => [subject => true]`), bounded by
     * {@see self::MAX_TRACKED_SUBJECTS} and kept aligned with surviving
     * per-subject counters in {@see self::$counters}.
     *
     * @var array<string, array<string, true>>
     */
    private static array $trackedSubjects = [];

    /**
     * Retained solely for backward compatibility with existing reflection-based
     * test-state resets; NOT consulted as an expiry authority. Counter expiry is
     * governed exclusively by each counter's own `(createdAt, lifetime)` in
     * {@see self::$counters}, and population membership in
     * {@see self::$trackedSubjects} is reconciled directly against surviving
     * counters in {@see self::gc()}.
     *
     * @var array<string, array{createdAt: int, lifetime: int}>
     */
    private static array $trackedSubjectExpiries = [];

    /**
     * Evaluate and consume the process-local fallback window for the request.
     *
     * Precondition: callers pass a supported policy whose effective
     * {@see FailureFallbackConfigurationDTO} (when provided via
     * {@see FailureFallbackConfigurationProviderInterface}) meets the package's
     * bounded fallback rules (positive limit and window per rule, no duplicate
     * dimension, and capability-appropriate dimensions per DEC-011). Semantic
     * validation of those rules is performed by {@see RateLimiterEngine} at
     * policy registration (raising `RateLimiterException` on invalid
     * configuration), not by the typed DTO constructors and not by this helper;
     * calling this helper directly does not require prior engine registration
     * and does not validate invalid configurations.
     *
     * When `$mode` is `'DEGRADED_MODE'` or `'FAIL_OPEN'`, this method delegates
     * to {@see self::evaluate()}, runs expired-entry GC, and mutates
     * process-local fallback counters by incrementing every applicable rule
     * once per call — consumption is unconditional for applicable rules and is
     * NOT limited to allowed requests (denied calls still increment each
     * applicable rule). It returns `true` only when at least one rule applies
     * to the request context and every applicable rule remains within its limit
     * after incrementing (`evaluate()` returns `null`); it returns `false` when
     * any applicable rule exceeds its limit (`evaluate()` returns a positive
     * `retryAfter`), or conservatively when the policy has no fallback
     * configuration (`null`), an empty rule list, or no rule applicable to the
     * request context (in which case nothing is counted). It is NOT a read-only
     * pre-check, must not be used in a check-then-consume pattern, and is NOT a
     * standalone final policy decision: {@see RateLimiterEngine} owns the final
     * decision and handles `'FAIL_CLOSED'` without calling this service.
     *
     * Context inputs follow canonical public package identity semantics:
     * `$ip` (client IP) is mapped to the canonical source-prefix scope for
     * `IP_PREFIX` and `IP_PREFIX_NORMALIZED_USER_AGENT` rules; `$ua` (raw
     * User-Agent, default `''`) is mapped to the canonical browser-major token
     * (or canonical empty/unrecognized fallback token when empty or
     * unrecognized), so `IP_PREFIX_NORMALIZED_USER_AGENT` rules still apply
     * when `$ua` is `''`; and `$accountId` (`?string`, default `null`) follows
     * the `RateLimitContextDTO` presence contract — `null` and `''` denote
     * absence (skipping `ACCOUNT` rules, and denying conservatively without
     * counting if no other rule applies), whereas every non-empty string
     * (including `'0'`, with no whitespace trimming) is present and applies
     * `ACCOUNT` rules.
     *
     * When `$mode` is neither `'DEGRADED_MODE'` nor `'FAIL_OPEN'` (including
     * `'FAIL_CLOSED'`), {@see self::evaluate()} performs expired-entry GC and
     * returns `null` without applying any fallback quota, so this method
     * returns `true`; that return value is not a `'FAIL_CLOSED'` allow
     * decision.
     *
     * Each applicable rule in the policy's effective configuration is evaluated
     * independently and namespaced by policy name
     * (`BlockPolicyInterface::getName()`, DEC-011 / #262), so policies with
     * different policy names never share process-local counters even when their
     * numeric values are identical, whereas policies sharing the same policy
     * name in one PHP process share one fallback namespace.
     */
    public static function check(ClockInterface $clock, BlockPolicyInterface $policy, string $mode, string $ip, ?string $accountId = null, string $ua = ''): bool
    {
        return self::evaluate($clock, $policy, $mode, $ip, $accountId, $ua) === null;
    }

    /**
     * Evaluate and consume every applicable fallback rule once and return the Retry-After hint.
     *
     * Precondition: expects a supported policy whose effective fallback
     * configuration (when present) satisfies the DEC-011 bounded rules;
     * semantic validation is owned by {@see RateLimiterEngine} at policy
     * registration (not by the typed DTO constructors or this collaborator),
     * and direct invocation does not require prior registration.
     *
     * Runs expired-entry GC on every call. Fallback quotas apply only when
     * `$mode` is `'DEGRADED_MODE'` or `'FAIL_OPEN'`: for any other `$mode`
     * (including `'FAIL_CLOSED'`), this method returns `null` without applying
     * fallback rules or granting a `'FAIL_CLOSED'` allowance
     * ({@see RateLimiterEngine} handles `'FAIL_CLOSED'` without calling this
     * service).
     *
     * Within `'DEGRADED_MODE'` or `'FAIL_OPEN'`, `$ip` is mapped to the
     * canonical source-prefix scope, `$ua` is mapped to the canonical
     * browser-major token (or empty/unrecognized fallback token, including when
     * `''`), and `ACCOUNT` rules apply only when `$accountId` is present per
     * the `RateLimitContextDTO` presence contract (`null` and `''` are absent;
     * every non-empty string, including `'0'` with no whitespace trimming, is
     * present). Every applicable rule's counter is incremented
     * once per evaluation regardless of whether the request is allowed or
     * denied, so callers must use this method instead of {@see self::check()}
     * followed by a second query. Returns `null` only when at least one rule
     * applied and all applied rules remained within their limits. When any
     * applied rule exceeds its limit, returns the largest remaining
     * fixed-window time, in seconds, among the dimensions that denied this same
     * evaluation, assuming no further requests arrive (a wait hint, not a
     * guarantee that the next request is accepted). When the policy has no
     * fallback configuration (`null`), an empty rule list, or no rule
     * applicable to the request context, the conservative windowless denial
     * (`60`) is returned and nothing is counted (#283).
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
     * Admit or route a subject within its population bucket, increment its counter, and return any Retry-After hint.
     *
     * Sole creator of tracked-subject membership and counter state: when an
     * unseen subject is admitted under {@see self::MAX_TRACKED_SUBJECTS} (no
     * active-entry eviction), this method records the subject in
     * {@see self::$trackedSubjects} and initializes its corresponding counter
     * in {@see self::$counters} in the same call, establishing the pairing
     * invariant relied on by {@see self::gc()}. Once the population reaches
     * {@see self::MAX_TRACKED_SUBJECTS}, unseen subjects route to the shared
     * conservative `overflow` counter without expanding tracked membership.
     * Each counter retains the `(createdAt, lifetime)` recorded at creation
     * for its entire window, even when another configuration of the same policy
     * name accesses the same counter.
     *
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

    /**
     * Collect expired counters and reconcile population membership against surviving counters.
     *
     * Invariant: every subject added to {@see self::$trackedSubjects} has its
     * corresponding per-subject counter created in {@see self::$counters} during
     * the same {@see self::incrementAndCheck()} call, and this method is the
     * sole remover of entries from {@see self::$counters}.
     *
     * Expiry authority: each counter's own `(createdAt, lifetime)` in
     * {@see self::$counters} is the sole expiry authority (DEC-015, D51).
     *
     * Fast path: when no counter expires in the first pass (`$expiredAny === false`),
     * every tracked subject in {@see self::$trackedSubjects} still has a live
     * counter in {@see self::$counters}, so membership reconciliation is skipped
     * without scanning active populations. When one or more counters expire,
     * membership is pruned per subject against surviving counters so expired
     * subjects are reclaimed without forgetting still-active counters in
     * mixed-window populations; an empty population (and its retained
     * {@see self::$trackedSubjectExpiries} entry) is removed only once no
     * tracked subjects remain in it.
     */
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
