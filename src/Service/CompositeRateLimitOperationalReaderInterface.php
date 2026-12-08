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
     * underlying reader collaborator it delegates to. Operational budget fields
     * are semantic observations (not physical TTLs or enforcement decisions).
     *
     * @throws RateLimiterException When the policy name is not registered
     *     with the Builder that produced this reader, when a timestamp consumed
     *     by budget-epoch or cooldown-remaining arithmetic is negative (DEC-017),
     *     when a present future cooldown marker's exact remaining duration
     *     exceeds the native integer range, or on ownership/provider refusal.
     */
    public function readScorePolicy(
        RateLimitContextDTO $context,
        string $policyName,
    ): RateLimitOperationalSnapshotDTO;

    /**
     * Read one registered simple throttle policy's persisted fixed-window
     * state for the given subject.
     *
     * @throws RateLimiterException When the policy name is not registered
     *     with the Builder that produced this reader.
     */
    public function readSimpleThrottle(
        string $policyName,
        string $subject,
    ): SimpleRateLimitOperationalSnapshotDTO;
}
