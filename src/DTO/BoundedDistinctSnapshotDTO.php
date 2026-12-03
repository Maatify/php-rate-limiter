<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\DTO;

/**
 * Reports one atomic bounded-distinct observation and its fixed logical window.
 *
 * Adapter invariants (validated by `BoundedCorrelationResultValidator`):
 * - `$members` is a list of unique retained member strings with `count($members) === $count <= maxDistinct`.
 * - Added (`$accepted === true, $added === true`): member was newly admitted and appears in `$members`.
 * - Duplicate (`$accepted === true, $added === false`): member was already present and appears in `$members`.
 * - Refused (`$accepted === false, $added === false`): set was at capacity (`$count === maxDistinct`) and the
 *   observed member is absent from `$members`.
 * - `$expiresAt` is the fixed logical window expiration Unix timestamp in seconds (`> 0`).
 */
final readonly class BoundedDistinctSnapshotDTO implements \JsonSerializable
{
    /**
     * @param int $count Exact retained distinct member count (`count($members)`).
     * @param bool $accepted True when the member is retained (duplicate or newly added); false when refused at capacity.
     * @param bool $added True only when this observation newly inserted the member (implies `$accepted === true`).
     * @param list<string> $members Complete unique logical members retained by the bounded set.
     * @param int $expiresAt Fixed logical window expiry as a positive Unix timestamp in seconds.
     */
    public function __construct(
        public int $count,
        public bool $accepted,
        public bool $added,
        public array $members,
        public int $expiresAt,
    ) {}

    public function jsonSerialize(): mixed
    {
        return [
            'count' => $this->count,
            'accepted' => $this->accepted,
            'added' => $this->added,
            'members' => $this->members,
            'expiresAt' => $this->expiresAt,
        ];
    }
}
