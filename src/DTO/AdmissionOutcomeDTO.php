<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\DTO;

use Maatify\RateLimiter\Enum\AdmissionOutcomeKindEnum;
use Maatify\RateLimiter\Exception\RateLimiterException;

/**
 * A recorded outcome applied to the scopes its admission touched (failure sets, refunds, or pending-permit release).
 *
 * `$scopes` may be empty when an outcome carries no scope mutations (for example, settling a permit with no
 * scope-level counter or set adjustment). `$permitId` is optional for direct `applyOutcome()` calls without
 * atomic permit claiming; `AtomicAdmissionPermitStoreInterface::claimAndApplyOutcome()` requires a permit claim
 * bound to the issued permit identity.
 */
final readonly class AdmissionOutcomeDTO
{
    /**
     * @param string $verifierClass Non-blank verifier class identifier.
     * @param AdmissionOutcomeKindEnum $outcome Outcome kind (`FAILURE` or `SUCCESS`).
     * @param list<AdmissionScopeDTO> $scopes Scopes to update (may be empty).
     * @param ?string $permitId Optional non-blank permit identifier.
     *
     * @throws RateLimiterException When `$verifierClass` is blank or `$permitId` is non-null and blank.
     */
    public function __construct(
        public string $verifierClass,
        public AdmissionOutcomeKindEnum $outcome,
        public array $scopes,
        public ?string $permitId = null,
    ) {
        if (trim($verifierClass, " \t\n\r\v\f") === '') {
            throw new RateLimiterException('Admission verifier class must not be empty.');
        }
        if ($permitId !== null && trim($permitId, " \t\n\r\v\f") === '') {
            throw new RateLimiterException('Admission permit id must not be blank.');
        }
    }
}
