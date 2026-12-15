<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Service;

use Maatify\RateLimiter\DTO\RateLimitContextDTO;
use Maatify\RateLimiter\DTO\RateLimitOperationalSnapshotDTO;
use Maatify\RateLimiter\DTO\SimpleRateLimitOperationalSnapshotDTO;
use Maatify\RateLimiter\Exception\RateLimiterException;

/**
 * Single read-only operational contract returned by
 * RateLimiterBuilder::buildOperationalReader() (DEC-012).
 *
 * It coordinates score and simple-throttle operational reads over the
 * Builder's currently registered policies, clock, device identity resolver,
 * key configuration, and environment scope, so a Host never has to
 * reconstruct policy semantics on the Production Default Read Path. It does
 * not add operational-read methods to CompositeRateLimiterRuntimeInterface
 * or RateLimiterRuntimeInterface: enforcement and Operational Read remain
 * separate public responsibilities.
 */
interface CompositeRateLimitOperationalReaderInterface
{
    /**
     * Read one registered score policy's point-in-time operational snapshot by name.
     *
     * Delegates to the underlying score operational reader. Under DEC-032,
     * `RateLimiterBuilder::buildOperationalReader()` enforces
     * `OperationalReadOnlyStoreInterface` so reads do not mutate limiter state;
     * a directly constructed composite reader inherits the contract of the
     * underlying reader collaborator it delegates to (which may fall back to
     * `checkBlock`/`getBudget`, or `checkBlockAt`/`getBudgetAt` where applicable,
     * on legacy stores). Snapshots combine independent
     * per-family reads and clock samples rather than an atomic cross-key read,
     * report `backendHealthy` independently of read success, expose persisted
     * circuit-breaker state (not process-local emergency state), and never
     * expand into public admission lanes. Operational budget fields are semantic
     * observations (not physical TTLs or enforcement decisions).
     *
     * @throws RateLimiterException When the policy name is not registered
     *     with the Builder that produced this reader, when a timestamp consumed
     *     by budget-epoch or cooldown-remaining arithmetic is negative (DEC-017),
     *     when a present future cooldown marker's exact remaining duration
     *     exceeds the native integer range, or on ownership/provider refusal (DEC-040).
     *     Delegated store/backend exceptions propagate as thrown by the backing store.
     */
    public function readScorePolicy(
        RateLimitContextDTO $context,
        string $policyName,
    ): RateLimitOperationalSnapshotDTO;

    /**
     * Read one registered simple throttle policy's persisted fixed-window
     * state for the given subject.
     *
     * Delegates to the underlying simple operational reader (non-mutating
     * `peekBudget`/`peekBudgetAt` under DEC-032 on the Builder path; inherits
     * the underlying reader's store contract on direct construction). Takes
     * independent clock and store reads rather than an atomic snapshot, and
     * reports `backendHealthy` independently of read success.
     *
     * @throws RateLimiterException When the policy name is not registered
     *     with the Builder that produced this reader, when `$subject` is blank,
     *     when the persisted reset boundary is not representable as a PHP
     *     integer, when the delegated caller-time store or clock path rejects a
     *     negative timestamp (DEC-017), or on ownership/provider refusal (DEC-040).
     *     Delegated backend exceptions propagate as thrown by the backing store.
     */
    public function readSimpleThrottle(
        string $policyName,
        string $subject,
    ): SimpleRateLimitOperationalSnapshotDTO;
}
