<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\DTO;

/**
 * Reports the result of one atomic bounded-distinct observation.
 *
 * Direct construction does not validate field invariants; runtime consumers
 * validate store responses via {@see \Maatify\RateLimiter\Service\BoundedCorrelationResultValidator::count()}
 * (requiring `1 <= $count <= $maxDistinct`, and `$count === $maxDistinct` whenever `$accepted` is false).
 */
final readonly class BoundedDistinctResultDTO implements \JsonSerializable
{
    /**
     * @param int $count Effective logical distinct count observed in the bounded set (`1..$maxDistinct` when valid).
     * @param bool $accepted Whether the observed member was logically accepted (already present or newly admitted); `false` means rejected at capacity (`$count === $maxDistinct`).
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
