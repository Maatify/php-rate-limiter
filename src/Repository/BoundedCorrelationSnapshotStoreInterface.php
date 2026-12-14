<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Repository;

use Maatify\RateLimiter\DTO\BoundedDistinctSnapshotDTO;

/**
 * Additive capability for atomic bounded correlation snapshots.
 */
interface BoundedCorrelationSnapshotStoreInterface extends BoundedCorrelationStoreInterface
{
    /**
     * Observe one member and return the complete bounded logical snapshot.
     *
     * Membership, capacity, insertion, initial fixed-window TTL, and snapshot creation
     * are one atomic backend operation. A duplicate is accepted without mutation
     * (`accepted = true, added = false`); a new member below capacity is admitted
     * (`accepted = true, added = true`); a new member at capacity is rejected without
     * set growth (`accepted = false, added = false, count = $maxDistinct`). The returned
     * snapshot must contain the complete unique member list and fixed window `$expiresAt`
     * (`$now < $expiresAt <= $now + $ttlSeconds`); runtime consumers validate responses
     * via {@see \Maatify\RateLimiter\Service\BoundedCorrelationResultValidator::snapshot()}
     * and reject malformed responses with `RateLimiterException`.
     */
    public function addDistinctBoundedWithSnapshot(
        string $key,
        string $item,
        int $ttlSeconds,
        int $maxDistinct,
    ): BoundedDistinctSnapshotDTO;
}
