<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Service;

use Maatify\RateLimiter\DTO\SimpleRateLimitResultDTO;
use Maatify\RateLimiter\Exception\RateLimiterException;

/**
 * Consumer entrypoint for generic/simple fixed-window throttling (DEC-013).
 *
 * The current contract exposes exactly one atomic operation: there is no
 * separate non-mutating check() prior to consume(), no peek(), and no
 * consumeMany().
 */
interface SimpleRateLimiterInterface
{
    /**
     * Atomically consume the requested positive cost from the named policy's
     * fixed window for the given subject and return the resulting typed
     * decision. The default cost preserves existing callers; limit and
     * remaining are quota/consumption units, not merely call counts.
     *
     * On a normal completed consume (whether allowed or quota-denied), the full
     * positive cost is persisted. An operational backend failure
     * (`BackendFailureException`) raised by a store call during the consume's
     * preflight read or counter increment/seed is returned as a typed
     * `FAIL_CLOSED` `SimpleRateLimitResultDTO` (`allowed = false`,
     * `remaining = 0`, `retryAfter = null`, `resetAt = null`,
     * `failureMode = SimpleRateLimitResultDTO::FAIL_CLOSED`).
     *
     * Store-level refusals propagate unchanged according to the store/executor
     * contract (neither a normal quota denial nor a typed `FAIL_CLOSED` result;
     * on Redis executors, server error replies propagate as the configured
     * executor's own exception type per DEC-018, not a single unified class):
     * malformed persisted state may be refused during a preflight read (before
     * any mutation is selected or invoked) or during mutation, while an
     * overflowing counter increment (`count + cost` exceeding `PHP_INT_MAX` on
     * active Current or a selected active Previous seed) or invalid selected
     * seed state is refused by the selected increment/seed operation before
     * mutating its target counter state (distinct from any expired-entry
     * cleanup permitted on a preflight `getBudget()`/`getBudgetAt()` read).
     *
     * @throws RateLimiterException When package-owned configuration or contract
     *     validation fails: the policy name is unregistered, the subject is
     *     blank, cost is not positive, a required rotation-migration storage
     *     capability is missing, or the effective fixed reset boundary cannot
     *     be represented as a PHP integer. Contract failures are exceptions,
     *     not quota decisions or FAIL_CLOSED results.
     */
    public function consume(string $policyName, string $subject, int $cost = 1): SimpleRateLimitResultDTO;
}
