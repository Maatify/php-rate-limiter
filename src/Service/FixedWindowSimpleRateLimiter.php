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
 * BackendFailureException (DEC-015 provenance); store-level refusals
 * (including malformed persisted state and native counter overflow) and any
 * other throwable propagate unchanged according to the store/executor contract
 * (DEC-018; #185, F-185-21; see SimpleRateLimiterInterface::consume()).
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
     * An operational backend failure (`BackendFailureException`) raised by a
     * store call during preflight read or counter increment/seed is converted
     * to a typed `FAIL_CLOSED` result (`allowed = false`, `remaining = 0`,
     * `retryAfter = null`, `resetAt = null`, without asserting persisted
     * state). Store-level refusals propagate unchanged according to the
     * store/executor contract (`RateLimiterException` or, on Redis executors,
     * the configured executor's own exception for server error replies per
     * DEC-018), never becoming a quota decision or a typed `FAIL_CLOSED`
     * result: malformed persisted state (#185, F-185-21) may be refused during
     * a preflight read or during mutation, while an unrepresentable resulting
     * counter (`count + cost` exceeding `PHP_INT_MAX` on active Current or a
     * selected active Previous seed) or invalid selected seed state is refused
     * by the selected increment/seed operation before mutating its target
     * counter state.
     *
     * @throws RateLimiterException When package-owned configuration or contract
     *     validation fails: the policy is unregistered, the subject is blank,
     *     cost is not positive, a required previous-generation migration
     *     capability is missing, or the effective fixed reset boundary is not
     *     representable as a PHP integer.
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
     * Resolve and atomically increment the fixed window across key rotation
     * (never a max()/sum() merge, and never writing to valid Previous):
     * - When preflight observes a valid Current, the normal increment path runs.
     * - When Current is absent and preflight observes a valid Previous, the
     *   seeded rotation path runs (requiring `BudgetSeedStoreInterface` and
     *   passing the DEC-014 reset-boundary check).
     * - When both Current and Previous are absent or expired at preflight, the
     *   normal increment path runs (subject to the DEC-014 reset-boundary
     *   check): any valid Current created concurrently before that atomic
     *   mutation is preserved and incremented, and a fresh Current epoch starts
     *   only when Current is still absent or expired at mutation time.
     *
     * `consume()` samples a single caller time (`$now`) for the request.
     * Preflight reads dispatch through `CallerTimeStore::enforcementBudget()`
     * in strict capability/time-authority order (DEC-014, DEC-016, DEC-032):
     * `CallerTimeOperationalReadOnlyStoreInterface::peekBudgetAt()` first
     * (read-only at caller time, used by `RedisFullCapabilityStore`), then
     * `CallerTimeRateLimitStoreInterface::getBudgetAt()` (caller-time authority
     * takes precedence over non-caller-time `OperationalReadOnlyStoreInterface`
     * and may delete expired entries on read), then
     * `OperationalReadOnlyStoreInterface::peekBudget()` (store-clock
     * read-only), and finally `RateLimitStoreInterface::getBudget()`
     * (store-clock fallback, which may delete expired entries on read).
     *
     * Rotation resolution may read both Current and Previous before the single
     * counter-mutating primitive executes (distinct from any expired-entry
     * cleanup permitted on a preflight `getBudget()`/`getBudgetAt()` read). On
     * the official `RedisFullCapabilityStore`, both the normal and seeded
     * rotation paths invoke its `@internal` `incrementSimpleBudgetAt()` (not a
     * public consumer API), which executes the same atomic `BUDGET_INCREMENT` /
     * `BUDGET_SEED` primitives at `$now` with DEC-014 selected-epoch
     * reset-boundary verification enabled before writing; custom stores
     * dispatch through the public interfaces (`incrementBudget()` /
     * `incrementBudgetAt()`, or `incrementBudgetWithSeed()` /
     * `incrementBudgetWithSeedAt()`). That mutation is the one atomic
     * counter-write primitive and determines the final epoch in priority order,
     * judged at the time authority used by that atomic mutation:
     * 1. If a valid Current epoch exists when the atomic mutation executes,
     *    Current wins and the seed is ignored;
     * 2. Otherwise, if the seed is active at the atomic seed mutation's time
     *    authority, Current is seeded preserving its fixed `epochStart`;
     * 3. Otherwise (if the seed is expired at the atomic seed mutation's time
     *    authority — e.g. on a store-clock or mixed-capability backend whose
     *    seeded mutation uses the store's own clock rather than
     *    `CallerTimeBudgetSeedStoreInterface`, or on a direct store call),
     *    a fresh Current epoch starts.
     *
     * Caller-time capability is dispatched per primitive: preflight read and
     * normal increment use the sampled `$now` when the store implements
     * `CallerTimeOperationalReadOnlyStoreInterface` /
     * `CallerTimeRateLimitStoreInterface`, whereas seeded increment uses `$now`
     * only when the store independently implements
     * `CallerTimeBudgetSeedStoreInterface` (as the official
     * `RedisFullCapabilityStore` does; a mixed-capability store may therefore
     * read at caller time while evaluating `incrementBudgetWithSeed()` at its
     * own store clock). Redis checks the reset boundary and native counter
     * representability of the epoch it actually selects before writing. The
     * quota decision in `consume()` is derived strictly from the mutation's
     * returned state. Every individual store call is wrapped here, at its own
     * call site: an operational backend failure it raises
     * (`BackendFailureException`) is reported to the caller as null, the typed
     * `FAIL_CLOSED` result. Store-level refusals (`RateLimiterException`,
     * executor-specific Redis server error replies per DEC-018, or any other
     * throwable) propagate unchanged (#185, F-185-21, DEC-015, DEC-017). The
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
