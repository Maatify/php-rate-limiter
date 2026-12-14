<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Contract;

use Maatify\RateLimiter\DTO\FailureSignalDTO;

/**
 * Host-owned sink for observable circuit-breaker and failure-mode transition signals.
 *
 * Implementations must be non-reentrant (must not re-enter the rate-limiter runtime or
 * its owned stores) and must not rely on signal delivery to alter the rate-limiter
 * decision, prove that a transition was persisted, guarantee cluster-wide exactly-once
 * delivery, or trigger storage rollback. A throwing sink can abort execution and prevent
 * returning a normal result even after a transition has occurred; the Host owns
 * observability-failure handling and must not misclassify an emitter failure as an
 * operational backend failure (`BackendFailureException`). Signal types (for example
 * `CB_RE_ENTRY_VIOLATION`) are distinct from `RateLimitResultDTO` metadata reasons (for
 * example `CRITICAL_RE_ENTRY_VIOLATION`). For path-specific timing and catch/propagation
 * boundaries, see `docs/FAILURE_SEMANTICS.md` §5.2–§5.3.
 */
interface FailureSignalEmitterInterface
{
    /**
     * Emit a transition signal without altering the rate-limiter decision itself.
     *
     * The Host owns handling observability/sink failures; an uncaught throwable from
     * `emit()` can prevent a successful result return even after a transition. See
     * `docs/FAILURE_SEMANTICS.md` §5.2–§5.3 for path-specific propagation boundaries.
     */
    public function emit(FailureSignalDTO $signal): void;
}
