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
     * rate-limit, budget, lifecycle, or opt-in admission state, and may route
     * backend failures through the policy's configured circuit-breaker and
     * fallback boundaries (DEC-015) rather than throwing.
     *
     * Invalid/unregistered inputs, overlapping independent calls on the same
     * runtime graph or shared owned resources (DEC-041), bounded concurrency
     * exhaustion, or fail-closed incomplete/unknown request-save boundaries
     * (DEC-051) raise the package's typed exceptions as documented on
     * {@see RateLimiterEngine}.
     *
     * @param RateLimitContextDTO $context
     * @param RateLimitCommand $request
     * @return RateLimitResultDTO
     */
    public function limit(RateLimitContextDTO $context, RateLimitCommand $request): RateLimitResultDTO;
}
