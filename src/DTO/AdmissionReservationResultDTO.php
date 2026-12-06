<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\DTO;

use Maatify\RateLimiter\Exception\RateLimiterException;

/**
 * Result of a reservation: admitted, or refused by the first refusing scope with nothing written.
 *
 * `$refusedScope` is the name of the first refusing scope in request order (or `permit_exists` for a permit id that
 * already exists) and is `null` exactly when `$admitted`. On a gate refusal, `$retryAfterSeconds` is the positive
 * maximum wait across all refusing gates (not only the first refusing scope) and does not guarantee that future
 * traffic will be admitted after that wait. A `permit_exists` refusal and an ordinary admitted result returned by the
 * official store adapter carry `$retryAfterSeconds === 0`. The constructor enforces its existing invariant: it throws
 * `RateLimiterException` for an admitted result that names a scope, a refusal that names none, or a negative wait.
 */
final readonly class AdmissionReservationResultDTO
{
    public function __construct(
        public bool $admitted,
        public ?string $refusedScope = null,
        public int $retryAfterSeconds = 0,
    ) {
        if ($admitted && $refusedScope !== null) {
            throw new RateLimiterException('An admitted reservation cannot name a refusing scope.');
        }
        if (! $admitted && ($refusedScope === null || trim($refusedScope) === '')) {
            throw new RateLimiterException('A refused reservation must name the refusing scope.');
        }
        if ($retryAfterSeconds < 0) {
            throw new RateLimiterException('Retry-after must not be negative.');
        }
    }
}
