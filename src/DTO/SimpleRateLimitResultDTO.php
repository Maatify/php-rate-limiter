<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\DTO;

/**
 * Typed result of one simple fixed-window throttle consume().
 *
 * This is a dedicated contract, separate from RateLimitResultDTO: simple
 * throttling has no block level or score metadata (DEC-013).
 */
final readonly class SimpleRateLimitResultDTO implements \JsonSerializable
{
    public const NORMAL = 'NORMAL';
    public const FAIL_CLOSED = 'FAIL_CLOSED';

    /**
     * @param bool $allowed Whether this consume was admitted.
     * @param int $limit The policy-defined limit this result was evaluated against.
     * @param int $remaining Remaining quota/consumption units in the current
     *     window, clamped at zero (0 on FAIL_CLOSED without asserting persisted
     *     state). A later consume may cost more than one unit.
     * @param ?int $retryAfter Positive retry hint in seconds
     *     (`max(1, resetAt - now)` from the caller's sampled time, clamped to
     *     >= 1) on normal quota denial; 0 when allowed; null on FAIL_CLOSED.
     * @param ?int $resetAt Fixed end instant (unix timestamp) of the current
     *     window on a normal completed consume; null on FAIL_CLOSED.
     * @param string $failureMode One of self::NORMAL or self::FAIL_CLOSED.
     */
    public function __construct(
        public bool $allowed,
        public int $limit,
        public int $remaining,
        public ?int $retryAfter,
        public ?int $resetAt,
        public string $failureMode,
    ) {}

    public function jsonSerialize(): mixed
    {
        return [
            'allowed' => $this->allowed,
            'limit' => $this->limit,
            'remaining' => $this->remaining,
            'retryAfter' => $this->retryAfter,
            'resetAt' => $this->resetAt,
            'failureMode' => $this->failureMode,
        ];
    }
}
