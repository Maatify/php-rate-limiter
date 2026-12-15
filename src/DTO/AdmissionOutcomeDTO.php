<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\DTO;

use Maatify\RateLimiter\Enum\AdmissionOutcomeKindEnum;
use Maatify\RateLimiter\Exception\RateLimiterException;

/**
 * A recorded admission settlement outcome applied to the scopes its admission touched (failure sets, refunds).
 *
 * Distinct from permit claim itself: settlement applies the outcome once a valid permit is atomically claimed
 * (DEC-036) or on direct settlement store calls. Constructor validation requires non-blank `$verifierClass` and,
 * when supplied, non-blank `$permitId`; `$scopes` may be empty when no scope mutation applies.
 */
final readonly class AdmissionOutcomeDTO implements \JsonSerializable
{
    /**
     * @param string $verifierClass Non-blank verifier class identifier.
     * @param AdmissionOutcomeKindEnum $outcome Outcome kind (`SUCCESS` or `FAILURE`) to settle.
     * @param list<AdmissionScopeDTO> $scopes Admission scopes affected by this settlement outcome.
     * @param ?string $permitId Optional non-blank permit identifier associated with sliding-window refund/accounting (DEC-033).
     * @throws RateLimiterException When `$verifierClass` is blank or `$permitId` is supplied as a blank string.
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

    /** Return the settlement outcome fields in constructor order. */
    public function jsonSerialize(): mixed
    {
        return [
            'verifierClass' => $this->verifierClass,
            'outcome' => $this->outcome,
            'scopes' => $this->scopes,
            'permitId' => $this->permitId,
        ];
    }
}
