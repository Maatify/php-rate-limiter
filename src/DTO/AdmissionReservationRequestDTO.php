<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\DTO;

use Maatify\RateLimiter\Exception\RateLimiterException;

/**
 * One all-or-nothing reservation over every scope of one verifier class.
 *
 * Unlike `AdmissionOutcomeDTO`, a reservation requires a non-empty `$scopes` list.
 * `$permit` is optional for direct store calls without atomic permit recording, and
 * `$sharedConfig` is optional when no fleet-shared `pcfg` verification is attached.
 */
final readonly class AdmissionReservationRequestDTO
{
    /**
     * @param string $verifierClass Non-blank verifier class identifier.
     * @param list<AdmissionScopeDTO> $scopes Non-empty list of admission scopes to reserve atomically.
     * @param ?AdmissionPermitDTO $permit Optional permit record persisted atomically with the reservation.
     * @param ?AdmissionSharedConfigDTO $sharedConfig Optional shared configuration (`pcfg`) checked/persisted on reservation.
     *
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
}
