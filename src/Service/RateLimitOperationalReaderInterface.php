<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Service;

use Maatify\RateLimiter\Config\BlockPolicyInterface;
use Maatify\RateLimiter\DTO\RateLimitContextDTO;
use Maatify\RateLimiter\DTO\RateLimitOperationalSnapshotDTO;
use Maatify\RateLimiter\Exception\RateLimiterException;

/**
 * Read-only contract for inspecting current and previous-generation state.
 */
interface RateLimitOperationalReaderInterface
{
    /**
     * Read one policy's point-in-time operational snapshot.
     *
     * Under DEC-032, Builder-composed readers and compliant stores implementing
     * `OperationalReadOnlyStoreInterface` read without mutating limiter state;
     * a directly constructed Advanced Path reader over a store without that
     * capability retains the legacy `checkBlock()`/`getBudget()` fallback, which
     * may perform expiry housekeeping (such as deleting expired state).
     * Operational budget fields are observations (not physical TTLs or enforcement
     * decisions). Non-backend contract/arithmetic refusals propagate explicitly
     * without fallback or saturation.
     *
     * @throws RateLimiterException When a timestamp consumed by budget-epoch or
     *     cooldown-remaining arithmetic is negative (DEC-017), when a present
     *     future cooldown marker's exact remaining duration exceeds the native
     *     integer range, or on ownership/provider contract refusal.
     */
    public function read(
        RateLimitContextDTO $context,
        BlockPolicyInterface $policy,
    ): RateLimitOperationalSnapshotDTO;
}
