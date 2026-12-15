<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\DTO;

use Maatify\RateLimiter\Exception\RateLimiterException;

/**
 * One all-or-nothing admission reservation request over the scopes of one verifier class.
 *
 * Constructed by the internal admission runtime for `AdmissionReservationStoreInterface`;
 * validates non-blank `$verifierClass` and non-empty `$scopes`, while individual scope
 * validity and optional `$permit`/`$sharedConfig` invariants are owned by their DTOs and
 * the reservation store.
 */
final readonly class AdmissionReservationRequestDTO implements \JsonSerializable
{
    /**
     * @param string $verifierClass Non-blank verifier class identifier.
     * @param list<AdmissionScopeDTO> $scopes Non-empty list of admission scopes to reserve atomically.
     * @param ?AdmissionPermitDTO $permit Optional permit record to persist atomically with the reservation.
     * @param ?AdmissionSharedConfigDTO $sharedConfig Optional shared admission configuration to bind/verify atomically (DEC-048).
     * @throws RateLimiterException When `$verifierClass` is blank or `$scopes` is empty.
     */
    public function __construct(
        public string $verifierClass,
        public array $scopes,
        public ?AdmissionPermitDTO $permit = null,
        public ?AdmissionSharedConfigDTO $sharedConfig = null,
    ) {
        if (trim($verifierClass, " \t\n\r\v\f") === '') {
            throw new RateLimiterException('Admission verifier class must not be empty.');
        }
        if ($scopes === []) {
            throw new RateLimiterException('An admission reservation requires at least one scope.');
        }
    }

    /** Return the reservation request fields in constructor order. */
    public function jsonSerialize(): mixed
    {
        return [
            'verifierClass' => $this->verifierClass,
            'scopes' => $this->scopes,
            'permit' => $this->permit,
            'sharedConfig' => $this->sharedConfig,
        ];
    }
}
