<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Repository;

use Maatify\RateLimiter\DTO\CircuitBreakerStateDTO;

/**
 * Additive circuit-breaker capability: the state write fenced by the version it was computed from (#185, F-185-18,
 * DEC-031). `CircuitBreaker::reportFailure()` reads the state, appends the failure and may trip the circuit; two
 * concurrent failures on the same read would each save their own one-failure state. With this capability the save is
 * applied only while the stored state is still the one that was read.
 *
 * `build()` requires it of the circuit-breaker store.
 */
interface CircuitBreakerStateCasStoreInterface extends CircuitBreakerStoreInterface
{
    /**
     * `load()` together with an opaque version of what is stored (`''` represents absence of stored state, distinct
     * from a persisted empty/malformed payload). The version changes whenever the stored state changes.
     *
     * @return array{0: ?CircuitBreakerStateDTO, 1: string}
     */
    public function loadWithVersion(string $policyName): array;

    /**
     * Atomically saves `$state` only while the stored version still equals `$expectedVersion` (`''` matches only
     * absent state).
     *
     * Incoming `$state` must satisfy the circuit-breaker value domain (`status` in `CLOSED`, `OPEN`, or `HALF_OPEN`;
     * scalar and history timestamps non-negative native `int`, DEC-017). Persisted state is validated before version
     * comparison or overwrite (DEC-031, DEC-017): malformed persisted state (including a persisted empty payload)
     * fails explicitly without mutating storage even when `$expectedVersion` is stale. A valid stored state whose
     * version differs from `$expectedVersion`, or an absent state when `$expectedVersion` is non-empty, is an ordinary
     * mismatch (`false`) and writes nothing.
     */
    public function saveIfVersion(string $policyName, string $expectedVersion, CircuitBreakerStateDTO $state): bool;
}
