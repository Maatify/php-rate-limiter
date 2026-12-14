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
     * Evaluate a request against the registered policy named by `$request`.
     *
     * Depending on the command (`checkOnly`, `recordFailure`, `recordSuccess`) and
     * the selected policy's capabilities, evaluation may remain read-only or mutate
     * rate-limit, budget, lifecycle, or opt-in admission state. In
     * {@see RateLimiterEngine}, normal-evaluation `RateLimitConcurrencyException`
     * exhaustion is caught and returned as a `NORMAL` L2 `HARD_BLOCK` conflict
     * result (`k4_concurrency_conflict`), and explicitly classified
     * `BackendFailureException` failures (including when a request-save reply is
     * lost with unknown commit outcome, DEC-051) enter the policy's configured
     * circuit-breaker and fallback handling (DEC-015) rather than propagating.
     *
     * Invalid/unregistered inputs, configuration or missing-permit contract
     * errors, overlapping independent calls on the same runtime graph or shared
     * owned resources (`OverlappingRequestException`, DEC-041), store-level
     * incomplete-overlay/verification/malformed-state errors (DEC-051), and
     * unclassified/non-backend throwables propagate without a blanket rollback or
     * safe-retry guarantee.
     *
     * @param RateLimitContextDTO $context
     * @param RateLimitCommand $request
     * @return RateLimitResultDTO
     */
    public function limit(RateLimitContextDTO $context, RateLimitCommand $request): RateLimitResultDTO;
}
