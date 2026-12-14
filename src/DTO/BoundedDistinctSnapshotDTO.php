<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\DTO;

/**
 * Reports one atomic bounded-distinct observation and its fixed logical window.
 *
 * Direct construction does not validate field invariants; runtime consumers validate
 * store responses via {@see \Maatify\RateLimiter\Service\BoundedCorrelationResultValidator::snapshot()}.
 * Valid snapshots carry a unique non-empty list of `$members` with `count($members) === $count`
 * (`1 <= $count <= $maxDistinct`), a fixed logical expiry `$expiresAt` strictly after `$now` and
 * at most `$now + $ttlSeconds`, and consistent `$accepted`/`$added` semantics:
 * - `$added === true` implies `$accepted === true` (new member admitted).
 * - `$accepted === true && $added === false` means logical duplicate accepted without growth.
 * - `$accepted === false` implies `$added === false` and `$count === $maxDistinct` (rejected at capacity).
 */
final readonly class BoundedDistinctSnapshotDTO implements \JsonSerializable
{
    /**
     * @param int $count Effective logical distinct count matching `count($members)`.
     * @param bool $accepted Whether the observed member is logically accepted (newly added or already present).
     * @param bool $added Whether the observed member was newly inserted by this observation (`false` on duplicate or rejection).
     * @param list<string> $members Complete list of unique non-empty logical members retained by the bounded set.
     * @param int $expiresAt Fixed Unix timestamp (seconds) at which the logical window expires (`$now < $expiresAt <= $now + $ttlSeconds`).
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
