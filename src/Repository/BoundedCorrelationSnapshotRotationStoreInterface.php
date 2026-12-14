<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Repository;

use Maatify\RateLimiter\DTO\BoundedDistinctSnapshotDTO;

/**
 * Additive snapshot capability preserving one coordinated previous generation.
 */
interface BoundedCorrelationSnapshotRotationStoreInterface extends
    BoundedCorrelationSnapshotStoreInterface,
    BoundedCorrelationRotationStoreInterface
{
    /**
     * Observe one member across current, bridge, and read-only previous state,
     * returning the complete bounded logical snapshot for the coordinated window.
     *
     * Previous state remains strictly read-only. A member already present in either
     * current or previous representation is logically accepted without growth
     * (`accepted = true, added = false`), a newly admitted member is recorded under
     * `$currentMember` (`accepted = true, added = true`) without double-representing
     * a distinct `$previousMember`, and a new member at `$maxDistinct` is rejected
     * without set growth (`accepted = false, added = false`). Under DEC-052, strictly
     * equal logical keys collapse to a single-generation observation. Runtime consumers
     * validate the returned snapshot via
     * {@see \Maatify\RateLimiter\Service\BoundedCorrelationResultValidator::snapshot()}.
     */
    public function addDistinctBoundedWithSnapshotAcrossRotation(
        string $currentKey,
        string $bridgeKey,
        string $previousKey,
        string $currentMember,
        string $previousMember,
        int $ttlSeconds,
        int $maxDistinct,
    ): BoundedDistinctSnapshotDTO;
}
