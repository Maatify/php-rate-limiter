<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Service;

use Maatify\RateLimiter\DTO\SimpleRateLimitOperationalSnapshotDTO;
use Maatify\RateLimiter\Exception\RateLimiterException;

/**
 * Non-enforcement contract for inspecting persisted simple fixed-window state
 * (DEC-012). This is strictly a point-in-time inspection, not a second enforcement
 * operation. Strict no-mutation (leaving expired keys untouched) is guaranteed when
 * constructed through `RateLimiterBuilder::buildOperationalReader()` or backed by
 * `OperationalReadOnlyStoreInterface` (DEC-032); direct advanced construction against
 * a legacy store without that capability falls back to `getBudget()`, which may delete
 * expired entries on read.
 */
interface SimpleRateLimitOperationalReaderInterface
{
    /**
     * Read one simple throttle policy's persisted fixed-window state for the
     * given subject without running enforcement.
     *
     * Guaranteed read-only when backed by `OperationalReadOnlyStoreInterface`.
     *
     * @throws RateLimiterException When the policy name is unregistered, the
     *     subject is blank, or the persisted effective reset boundary is not
     *     representable as a PHP integer. This is a read-only contract
     *     failure; it is not an enforcement result.
     */
    public function read(
        string $policyName,
        string $subject,
    ): SimpleRateLimitOperationalSnapshotDTO;
}
