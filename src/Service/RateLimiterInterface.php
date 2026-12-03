<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Service;

use Maatify\RateLimiter\Command\RateLimitCommand;
use Maatify\RateLimiter\DTO\RateLimitContextDTO;
use Maatify\RateLimiter\DTO\RateLimitResultDTO;

/**
 * Public entry point for evaluating a request against a registered policy.
 */
interface RateLimiterInterface
{
    /**
     * Evaluate a request against the named registered policy.
     *
     * Policy lookup uses `$request->policyName`; an unregistered policy or invalid
     * execution intent raises `RateLimiterException`. Normal evaluation may mutate
     * distributed scoring, correlation, block, budget, or (when opted-in with an
     * open fence) admission state; typed backend failures follow the policy's
     * circuit-breaker and failure-mode contract (`FAIL_CLOSED` or bounded
     * `FAIL_OPEN`/`DEGRADED_MODE` fallback). Concurrent overlap on the same owned
     * execution context is refused explicitly (DEC-041). When a write or commit
     * outcome cannot be observed (e.g. transport error), callers must treat the
     * distributed mutation outcome as unknown rather than assuming rollback.
     *
     * @throws \Maatify\RateLimiter\Exception\RateLimiterException
     */
    public function limit(RateLimitContextDTO $context, RateLimitCommand $request): RateLimitResultDTO;
}
