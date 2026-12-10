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
     * positive cost is persisted. However, if adding `$cost` to the active
     * Current counter (or to a selected active Previous seed) would exceed the
     * native PHP integer bound (`PHP_INT_MAX`), the store refuses the operation
     * before mutating state rather than overflowing or silently returning a
     * normal quota denial; that refusal propagates as an exception (neither a
     * quota denial nor a typed `FAIL_CLOSED` result; on Redis executors, server
     * error replies propagate according to the configured executor's exception
     * type per DEC-018).
     *
     * @throws RateLimiterException When the policy name is unregistered, the
     *     subject is blank, cost is not positive, a required rotation-
     *     migration storage capability is missing, the effective reset boundary
     *     or resulting counter cannot be represented as a PHP integer, or
     *     persisted state is malformed. Contract failures are exceptions, not
     *     quota decisions or FAIL_CLOSED results.
     */
    public function consume(string $policyName, string $subject, int $cost = 1): SimpleRateLimitResultDTO;
}
