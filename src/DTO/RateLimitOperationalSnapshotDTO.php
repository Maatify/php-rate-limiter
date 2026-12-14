<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\DTO;

/**
 * Read-only operational view of one policy evaluation context.
 *
 * Aggregates independent point-in-time observations (clock samples, backend
 * health probe, per-scope score/block reads, optional budget reads, and
 * optional persisted circuit-breaker state) rather than an atomic cross-key
 * snapshot. Does not expand into public admission lanes or process-local
 * emergency circuit-breaker state.
 */
final readonly class RateLimitOperationalSnapshotDTO implements \JsonSerializable
{
    /**
     * @param string $policyName Policy represented by the snapshot.
     * @param int $observedAt Unix timestamp sampled when the snapshot was read (independent of per-family store reads).
     * @param bool $backendHealthy Point-in-time result of the backing store's `isHealthy()` probe; independent of whether individual read calls succeeded.
     * @param RateLimitOperationalScopesDTO $scopes Per-scope score and block state observations.
     * @param ?RateLimitOperationalBudgetDTO $budget Account budget state, when applicable.
     * @param ?CircuitBreakerStateDTO $circuitBreaker Persisted circuit-breaker state from the circuit store, when present (excludes process-local emergency state).
     */
    public function __construct(
        public string $policyName,
        public int $observedAt,
        public bool $backendHealthy,
        public RateLimitOperationalScopesDTO $scopes,
        public ?RateLimitOperationalBudgetDTO $budget,
        public ?CircuitBreakerStateDTO $circuitBreaker,
    ) {}

    /**
     * Return the complete operational snapshot in serialized form.
     */
    public function jsonSerialize(): mixed
    {
        return [
            'policyName' => $this->policyName,
            'observedAt' => $this->observedAt,
            'backendHealthy' => $this->backendHealthy,
            'scopes' => $this->scopes,
            'budget' => $this->budget,
            'circuitBreaker' => $this->circuitBreaker,
        ];
    }
}
