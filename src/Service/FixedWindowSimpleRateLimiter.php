<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Service;

use DateTimeImmutable;
use Maatify\RateLimiter\Config\SimpleThrottlePolicyInterface;
use Maatify\RateLimiter\DTO\BudgetStateDTO;
use Maatify\RateLimiter\DTO\SimpleRateLimitResultDTO;
use Maatify\RateLimiter\Exception\BackendFailureException;
use Maatify\RateLimiter\Exception\RateLimiterException;
use Maatify\RateLimiter\Repository\BudgetSeedStoreInterface;
use Maatify\RateLimiter\Repository\RateLimitStoreInterface;
use Maatify\RateLimiter\Repository\Redis\RedisFullCapabilityStore;
use Maatify\SharedCommon\Contracts\ClockInterface;

/**
 * Production implementation of SimpleRateLimiterInterface (DEC-013).
 *
 * The current simple-throttling contract uses FIXED WINDOW, positive
 * caller-supplied cost per consume (defaulting to 1), one policy-defined
 * limit and interval, one caller-supplied subject, atomic consume, and a
 * deterministic fixed reset boundary. It reuses the existing atomic
 * budget-epoch persistence primitives; no new storage backend family is
 * introduced. It is FAIL_CLOSED only and does not create score state,
 * correlation observations, or authentication budgets: its key namespace is
 * package-owned and distinct from every score/budget namespace. FAIL_CLOSED
 * answers an operational backend failure only, a store call that raises
 * BackendFailureException (DEC-015 provenance); malformed persisted state
 * (RateLimiterException, DEC-017) and any other throwable propagate as they
 * are, as in the score runtime (#185, F-185-21).
 */
final class FixedWindowSimpleRateLimiter implements SimpleRateLimiterInterface
{
    /** @var list<object> DEC-041: the resources every independent call of this entry owns. */
    private readonly array $resources;

    /** DEC-041: the context domain they are bound to; holds its provider for the lifetime of this object. */
    private readonly ContextDomain $domain;

    /** @var array<string, SimpleThrottlePolicyInterface> */
    private readonly array $policies;

    private readonly SimpleFixedWindowKeyDeriver $keys;

    /**
     * @param SimpleThrottlePolicyInterface[] $policies
     * @param string $keySecret Active, non-blank key-generation secret. Not
     *     trimmed or otherwise normalized: accepted surrounding whitespace is
     *     retained byte-for-byte.
     * @param string $environmentScope Non-blank environment namespace included in derived keys.
     * @param ?string $previousKeySecret Optional previous-generation secret;
     *     null means no previous generation. When provided, it must not be
     *     empty or whitespace-only, and is likewise never trimmed or normalized.
     * @throws RateLimiterException When any supplied policy — including a
     *     directly implemented SimpleThrottlePolicyInterface, not only
     *     FixedWindowThrottlePolicy — has a blank name, a non-positive
     *     limit, or a non-positive interval; or when $keySecret or
     *     $environmentScope is empty or whitespace-only, or a non-null
     *     $previousKeySecret is empty or whitespace-only. Validation happens
     *     here, before any storage mutation can occur.
     */
    public function __construct(
        array $policies,
        private readonly RateLimitStoreInterface $store,
        private readonly ClockInterface $clock,
        #[\SensitiveParameter]
        private readonly string $keySecret,
        private readonly string $environmentScope,
        #[\SensitiveParameter]
        private readonly ?string $previousKeySecret = null,
    ) {
        if (trim($keySecret) === '') {
            throw new RateLimiterException('Active key secret must not be empty or whitespace-only.');
        }
        if (trim($environmentScope) === '') {
            throw new RateLimiterException('Environment scope must not be empty or whitespace-only.');
        }
        if ($previousKeySecret !== null && trim($previousKeySecret) === '') {
            throw new RateLimiterException('Previous key secret must not be empty or whitespace-only.');
        }

        $indexed = [];
        foreach ($policies as $policy) {
            self::assertValidPolicy($policy);
            $indexed[$policy->getName()] = $policy;
        }
        $this->policies = $indexed;
        $this->keys = new SimpleFixedWindowKeyDeriver($this->environmentScope);
        $this->resources = OwnershipRegistry::collect([$this->store], [], [$this->clock]);
        $this->domain = OwnershipRegistry::adopt($this->resources, $this);
    }

    private static function assertValidPolicy(SimpleThrottlePolicyInterface $policy): void
    {
        if (trim($policy->getName()) === '') {
            throw new RateLimiterException('Simple throttle policy name must not be empty or whitespace-only.');
        }

        if ($policy->getLimit() <= 0) {
            throw new RateLimiterException(sprintf('Simple throttle policy "%s" limit must be a positive integer.', $policy->getName()));
        }

        if ($policy->getIntervalSeconds() <= 0) {
            throw new RateLimiterException(sprintf('Simple throttle policy "%s" interval must be a positive integer of seconds.', $policy->getName()));
        }
    }

    /**
     * @throws RateLimiterException When a configuration/contract validation
     *     fails: the policy is unregistered, the subject is blank, cost is not
     *     positive, a required previous-generation migration capability is
     *     missing, the effective fixed reset boundary or resulting counter
     *     (`count + cost`, including seeded Current from Previous) is not
     *     representable as a PHP integer, or a store call reports malformed
     *     persisted state (#185, F-185-21). An operational backend failure
     *     (`BackendFailureException`) is returned as the typed `FAIL_CLOSED`
     *     result instead (with `retryAfter = null` and `resetAt = null`); any
     *     other throwable from the store (including executor-specific
     *     exceptions for Redis server error replies on overflow or malformed
     *     state per DEC-018) propagates unchanged.
     */
    public function consume(string $policyName, string $subject, int $cost = 1): SimpleRateLimitResultDTO
    {
        $scope = OwnershipRegistry::acquire($this->resources, 'consume', $this->domain);
        try {
            return $this->consumeOwned($policyName, $subject, $cost);
        } finally {
            $scope->release();
        }
    }

    private function consumeOwned(string $policyName, string $subject, int $cost = 1): SimpleRateLimitResultDTO
    {
        $policy = $this->policies[$policyName] ?? null;
        if ($policy === null) {
            throw new RateLimiterException(sprintf('Unknown simple throttle policy "%s".', $policyName));
        }

        if (trim($subject) === '') {
            throw new RateLimiterException('Simple throttle subject must not be empty or whitespace-only.');
        }

        if ($cost < 1) {
            throw new RateLimiterException('Simple throttle consume cost must be a positive integer.');
        }

        $limit = $this->hostPolicy(fn() => $policy->getLimit());
        $intervalSeconds = $this->hostPolicy(fn() => $policy->getIntervalSeconds());

        $currentKey = $this->deriveKey($policyName, $limit, $intervalSeconds, $subject, $this->keySecret);
        $previousKey = $this->previousKeySecret === null
            ? null
            : $this->deriveKey($policyName, $limit, $intervalSeconds, $subject, $this->previousKeySecret);

        $now = $this->hostNow();
        $state = $this->incrementAcrossRotation($currentKey, $previousKey, $intervalSeconds, $cost, $now);
        if ($state === null) {
            return new SimpleRateLimitResultDTO(
                allowed: false,
                limit: $limit,
                remaining: 0,
                retryAfter: null,
                resetAt: null,
                failureMode: SimpleRateLimitResultDTO::FAIL_CLOSED,
            );
        }

        $resetAt = self::resetAt($state->epochStart, $intervalSeconds);

        if ($state->count <= $limit) {
            return new SimpleRateLimitResultDTO(
                allowed: true,
                limit: $limit,
                remaining: max(0, $limit - $state->count),
                retryAfter: 0,
                resetAt: $resetAt,
                failureMode: SimpleRateLimitResultDTO::NORMAL,
            );
        }

        return new SimpleRateLimitResultDTO(
            allowed: false,
            limit: $limit,
            remaining: 0,
            retryAfter: max(1, $resetAt - $now->getTimestamp()),
            resetAt: $resetAt,
            failureMode: SimpleRateLimitResultDTO::NORMAL,
        );
    }

    /**
     * Increment the fixed window across key rotation: Current is
     * authoritative when valid, a valid Previous is offered to
     * `incrementBudgetWithSeed()` without writing to Previous, and an
     * absent/expired Previous starts a normal Current epoch. Never a
     * max()/sum() merge.
     *
     * A single caller time is used to resolve, validate and update the window.
     * Preflight reads use `OperationalReadOnlyStoreInterface::peekBudget()` on
     * read-only-capable stores (including Redis, DEC-032), leaving expired
     * state untouched; direct Advanced construction against a legacy store
     * without `OperationalReadOnlyStoreInterface` falls back to `getBudget()`,
     * which may delete expired entries on read. Rotation resolution may read
     * both Current and Previous before the single state-changing mutation
     * executes; that mutation itself (`incrementBudget()` or
     * `incrementBudgetWithSeed()`) is the one atomic store primitive and
     * determines the final epoch: if a concurrent valid Current exists at
     * mutation time, Current wins and the seed is ignored; if the seed is
     * selected and still active, its fixed `epochStart` is preserved; if the
     * seed has expired by mutation time, a fresh Current epoch starts. Redis
     * checks the reset boundary and native counter representability of the
     * epoch it actually selects before writing. The quota decision in
     * `consume()` is derived strictly from the mutation's returned state. Every
     * individual store call is wrapped here, at its own call site: an
     * operational backend failure it raises (`BackendFailureException`) is
     * reported to the caller as null, the typed `FAIL_CLOSED` result. Malformed
     * persisted state (`RateLimiterException`) and any other throwable
     * (including executor-specific Redis server error replies per DEC-018)
     * propagate unchanged (#185, F-185-21, DEC-015, DEC-017). The
     * capability-missing check below is deliberately outside any try/catch: it
     * is this method's own explicit configuration/contract failure and always
     * propagates as `RateLimiterException`, never becoming a typed
     * `FAIL_CLOSED` result.
     *
     * @throws RateLimiterException When Previous holds a valid epoch but the
     *     store cannot atomically seed it into Current.
     */
    private function incrementAcrossRotation(string $currentKey, ?string $previousKey, int $intervalSeconds, int $cost, DateTimeImmutable $now): ?BudgetStateDTO
    {
        $currentReadFailed = false;
        try {
            $currentState = CallerTimeStore::enforcementBudget($this->store, $currentKey, $now);
        } catch (BackendFailureException) {
            $currentReadFailed = true;
            $currentState = null;
        }
        if ($currentReadFailed) {
            return null;
        }

        if ($currentState !== null) {
            self::assertResetBoundaryRepresentable($currentState->epochStart, $intervalSeconds);
            return $this->incrementBudget($currentKey, $intervalSeconds, $cost, $now);
        }

        if ($previousKey !== null) {
            $previousReadFailed = false;
            try {
                $previousState = CallerTimeStore::enforcementBudget($this->store, $previousKey, $now);
            } catch (BackendFailureException) {
                $previousReadFailed = true;
                $previousState = null;
            }
            if ($previousReadFailed) {
                return null;
            }

            if ($previousState !== null) {
                self::assertResetBoundaryRepresentable($previousState->epochStart, $intervalSeconds);
                if (! $this->store instanceof BudgetSeedStoreInterface) {
                    throw new RateLimiterException(
                        'Simple fixed-window rotation migration requires the BudgetSeedStoreInterface '
                        . 'capability; the configured store cannot carry the previous-secret window into '
                        . 'the current generation without a silent reset.',
                    );
                }

                try {
                    if ($this->store instanceof RedisFullCapabilityStore) {
                        return $this->store->incrementSimpleBudgetAt($currentKey, $intervalSeconds, $cost, $now->getTimestamp(), $previousState);
                    }

                    return CallerTimeStore::incrementBudgetWithSeed($this->store, $currentKey, $intervalSeconds, $previousState, $cost, $now);
                } catch (BackendFailureException) {
                    return null;
                }
            }
        }

        self::assertResetBoundaryRepresentable($now->getTimestamp(), $intervalSeconds);

        return $this->incrementBudget($currentKey, $intervalSeconds, $cost, $now);
    }

    /**
     * incrementBudget() never legitimately returns null, so a null result
     * here unambiguously means the store call raised BackendFailureException.
     */
    private function incrementBudget(string $key, int $intervalSeconds, int $cost, DateTimeImmutable $now): ?BudgetStateDTO
    {
        try {
            if ($this->store instanceof RedisFullCapabilityStore) {
                return $this->store->incrementSimpleBudgetAt($key, $intervalSeconds, $cost, $now->getTimestamp());
            }

            return CallerTimeStore::incrementBudget($this->store, $key, $intervalSeconds, $cost, $now);
        } catch (BackendFailureException) {
            return null;
        }
    }

    private static function resetAt(int $epochStart, int $intervalSeconds): int
    {
        self::assertResetBoundaryRepresentable($epochStart, $intervalSeconds);

        return $epochStart + $intervalSeconds;
    }

    private static function assertResetBoundaryRepresentable(int $epochStart, int $intervalSeconds): void
    {
        if ($epochStart > PHP_INT_MAX - $intervalSeconds) {
            throw new RateLimiterException(
                'Simple fixed-window reset boundary must be representable as a PHP integer.',
            );
        }
    }

    /**
     * Derive the physical storage key using the shared canonical, collision-safe,
     * checked length-prefixed component encoding, HMAC-SHA256'd with the supplied
     * secret. The raw subject never crosses the store boundary directly.
     */
    private function deriveKey(
        string $policyName,
        int $limit,
        int $intervalSeconds,
        string $subject,
        #[\SensitiveParameter]
        string $secret,
    ): string {
        return $this->keys->derive($policyName, $limit, $intervalSeconds, $subject, $secret);
    }

    /**
     * DEC-041: a policy getter is Host code: a call it makes into the library from this stack is a re-entry, not a nested operation.
     *
     * @template T
     * @param callable(): T $call
     * @return T
     */
    private function hostPolicy(callable $call): mixed
    {
        return OwnershipRegistry::crossing($this->store, $call);
    }

    /** DEC-041: the Host clock is a crossing of the call that owns this runtime's store. */
    private function hostNow(): DateTimeImmutable
    {
        return OwnershipRegistry::crossing($this->store, fn(): DateTimeImmutable => $this->clock->now());
    }
}
