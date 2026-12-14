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
     * Previous state remains strictly read-only (never mutated and never
     * TTL-refreshed). A member already present in either current or previous
     * representation is logically accepted without logical growth
     * (`accepted = true, added = false`, while distinct Current may receive
     * permitted carry-forward without logical growth or Previous TTL refresh);
     * a newly admitted member is recorded under `$currentMember`
     * (`accepted = true, added = true`) without double-representing a distinct
     * `$previousMember`; and a new member at `$maxDistinct` is rejected without
     * set growth (`accepted = false, added = false`). Runtime consumers validate
     * the returned snapshot via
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
