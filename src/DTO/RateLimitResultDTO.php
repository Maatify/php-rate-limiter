<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\DTO;

use Maatify\RateLimiter\DTO\RateLimitMetadataDTO;

/**
 * Immutable result returned after normal or degraded policy evaluation.
 */
final readonly class RateLimitResultDTO implements \JsonSerializable
{
    public const DECISION_ALLOW = 'ALLOW';
    public const DECISION_SOFT_BLOCK = 'SOFT_BLOCK';
    public const DECISION_HARD_BLOCK = 'HARD_BLOCK';

    /**
     * Direct construction performs no validation on `$decision` or `$failureMode`;
     * runtime-produced instances use the `DECISION_*` constants and the package's
     * operational failure-mode labels (such as `NORMAL`, `DEGRADED_MODE`,
     * `FAIL_OPEN`, and `FAIL_CLOSED`).
     *
     * @param string $decision One of the `DECISION_*` constants on runtime-produced results.
     * @param ?int $blockLevel Applied level, or null when no block was selected.
     * @param ?int $retryAfter Seconds until retry, when applicable.
     * @param string $failureMode Operational mode label on runtime-produced results (e.g. `NORMAL`, `DEGRADED_MODE`, `FAIL_OPEN`, `FAIL_CLOSED`).
     * @param ?RateLimitMetadataDTO $metadata Optional outcome diagnostics.
     */
    public function __construct(
        public string $decision,
        public ?int $blockLevel,
        public ?int $retryAfter,
        public string $failureMode,
        public ?RateLimitMetadataDTO $metadata = null,
    ) {}

    /**
     * Return whether `$decision` equals `DECISION_ALLOW`.
     */
    public function isAllowed(): bool
    {
        return $this->decision === self::DECISION_ALLOW;
    }

    /**
     * Return whether `$decision` is not `DECISION_ALLOW`.
     *
     * On runtime-produced results this corresponds to `DECISION_SOFT_BLOCK` or
     * `DECISION_HARD_BLOCK`; on directly constructed DTOs any value other than
     * `DECISION_ALLOW` evaluates to `true`.
     */
    public function isBlocked(): bool
    {
        return $this->decision !== self::DECISION_ALLOW;
    }

    /**
     * Return the decision and diagnostics in the public serialized shape.
     */
    public function jsonSerialize(): mixed
    {
        return [
            'decision' => $this->decision,
            'blockLevel' => $this->blockLevel,
            'retryAfter' => $this->retryAfter,
            'failureMode' => $this->failureMode,
            'metadata' => $this->metadata,
        ];
    }
}
