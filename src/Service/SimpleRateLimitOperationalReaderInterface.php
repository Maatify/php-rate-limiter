<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Service;

use Maatify\RateLimiter\DTO\SimpleRateLimitOperationalSnapshotDTO;
use Maatify\RateLimiter\Exception\RateLimiterException;

/**
 * Read-only contract for inspecting persisted simple fixed-window state
 * (DEC-012, DEC-032).
 *
 * This is strictly a point-in-time inspection, not a second enforcement
 * operation. Under DEC-032, `RateLimiterBuilder::buildOperationalReader()`
 * requires `OperationalReadOnlyStoreInterface` (so reads use `peekBudget()` /
 * `peekBudgetAt()` and never mutate persisted state); a directly constructed
 * Advanced Path reader backed by a legacy store lacking
 * `OperationalReadOnlyStoreInterface` falls back to `getBudget()` /
 * `getBudgetAt()`, which may perform store-side expired-key cleanup.
 */
interface SimpleRateLimitOperationalReaderInterface
{
    /**
     * Read one simple throttle policy's persisted fixed-window state for the
     * given subject.
     *
     * @throws RateLimiterException When the policy name is unregistered, the
     *     subject is blank, the persisted effective reset boundary is not
     *     representable as a PHP integer, the delegated caller-time store path
     *     rejects a negative timestamp (DEC-017), or ownership/provider refusal
     *     occurs (DEC-040). Delegated backend read failures propagate rather
     *     than converting to enforcement results.
     */
    public function read(
        string $policyName,
        string $subject,
    ): SimpleRateLimitOperationalSnapshotDTO;
}
