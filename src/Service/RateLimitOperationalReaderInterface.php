<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Service;

use Maatify\RateLimiter\Config\BlockPolicyInterface;
use Maatify\RateLimiter\DTO\RateLimitContextDTO;
use Maatify\RateLimiter\DTO\RateLimitOperationalSnapshotDTO;

/**
 * Non-enforcement contract for inspecting current and previous-generation state.
 *
 * Strict no-mutation (including leaving expired keys untouched) is guaranteed when
 * constructed through `RateLimiterBuilder::buildOperationalReader()` or against a
 * store implementing `OperationalReadOnlyStoreInterface` (DEC-032). Direct advanced
 * construction against a legacy store without `OperationalReadOnlyStoreInterface`
 * falls back to `checkBlock()`/`getBudget()`, which may delete expired entries on read.
 */
interface RateLimitOperationalReaderInterface
{
    /**
     * Read one policy's operational snapshot without running enforcement.
     *
     * Guaranteed read-only when backed by `OperationalReadOnlyStoreInterface`.
     */
    public function read(
        RateLimitContextDTO $context,
        BlockPolicyInterface $policy,
    ): RateLimitOperationalSnapshotDTO;
}
