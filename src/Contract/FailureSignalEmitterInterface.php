<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Contract;

use Maatify\RateLimiter\DTO\FailureSignalDTO;

/**
 * Receives observable circuit-breaker and failure-mode transitions.
 *
 * The emitter is an observability sink, not a policy selector. Because `CircuitBreaker`
 * invokes `emit()` without swallowing throwables (and may do so after persisting a state
 * transition), a throwing Host callback can abort the caller's request and prevent a
 * decision from being returned; callers must not infer that any persisted state transition
 * was rolled back. Host implementations are responsible for handling their own logging or
 * telemetry failures without misclassifying them as backend outages and must never re-enter
 * the same rate-limiter runtime from inside `emit()` (DEC-041).
 */
interface FailureSignalEmitterInterface
{
    /**
     * Emit an observability signal; must not re-enter the owning rate-limiter runtime.
     */
    public function emit(FailureSignalDTO $signal): void;
}
