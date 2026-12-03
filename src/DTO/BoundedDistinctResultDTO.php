<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\DTO;

/**
 * Reports the result of one atomic bounded-distinct observation.
 *
 * Adapter invariants (validated by `BoundedCorrelationResultValidator`):
 * - `$count` is the exact logical cardinality (`>= 0`, `<= maxDistinct`).
 * - `$accepted === true` means the member was already present (duplicate) or was
 *   newly admitted within capacity (`$count >= 1`).
 * - `$accepted === false` means the set was already at capacity (`$count === maxDistinct`)
 *   and the new member was refused without eviction.
 */
final readonly class BoundedDistinctResultDTO implements \JsonSerializable
{
    /**
     * @param int $count Retained distinct member count after the observation (`0 <= $count <= maxDistinct`).
     * @param bool $accepted True when the member is retained (existing or newly added); false when refused at capacity.
     */
    public function __construct(
        public int $count,
        public bool $accepted,
    ) {}

    public function jsonSerialize(): mixed
    {
        return [
            'count' => $this->count,
            'accepted' => $this->accepted,
        ];
    }
}
