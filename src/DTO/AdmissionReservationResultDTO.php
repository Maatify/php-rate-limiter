<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\DTO;

use Maatify\RateLimiter\Exception\RateLimiterException;

/**
 * Result of a reservation: admitted, or refused with nothing written.
 *
 * `$refusedScope` is `null` exactly when `$admitted`. On refusal, gate refusal takes precedence over a valid
 * existing-permit collision (duplicate-ID detection does not override a gate refusal): when one or more gates refuse,
 * `$refusedScope` names the first refusing scope in request order and `$retryAfterSeconds` is the positive maximum wait
 * across all refusing gates (not only the first refusing scope), without guaranteeing that future traffic will be
 * admitted after that wait. Only when no gate refuses (after applicable carried-configuration comparison and
 * malformed-state validation) and the permit id already exists is the result refused with `$refusedScope === 'permit_exists'`
 * and `$retryAfterSeconds === 0`. An ordinary admitted result returned by the official store adapter also carries
 * `$retryAfterSeconds === 0`. The constructor enforces its existing invariant: it throws `RateLimiterException` for an
 * admitted result that names a scope, a refusal that names none, or a negative wait.
 */
final readonly class AdmissionReservationResultDTO implements \JsonSerializable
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

    /** Return the reservation result fields in constructor order. */
    public function jsonSerialize(): mixed
    {
        return [
            'admitted' => $this->admitted,
            'refusedScope' => $this->refusedScope,
            'retryAfterSeconds' => $this->retryAfterSeconds,
        ];
    }
}
