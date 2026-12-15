<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\DTO;

use Maatify\RateLimiter\Enum\AdmissionCredentialVerdictEnum;

/**
 * Verdict of a credential verification check.
 *
 * Produced by {@see \Maatify\RateLimiter\Service\AdmissionCredentialCodec::verify()},
 * which populates `$claims` only when `$verdict === AdmissionCredentialVerdictEnum::VALID`
 * and leaves `$claims` null for every non-valid verdict. Direct construction does not
 * enforce that pairing.
 */
final readonly class AdmissionCredentialVerificationDTO implements \JsonSerializable
{
    public function __construct(
        public AdmissionCredentialVerdictEnum $verdict,
        public ?AdmissionCredentialDTO $claims = null,
    ) {}

    /**
     * Return whether `$verdict` is `AdmissionCredentialVerdictEnum::VALID`.
     */
    public function isValid(): bool
    {
        return $this->verdict === AdmissionCredentialVerdictEnum::VALID;
    }

    /** Return the verification verdict and optional claims in constructor order. */
    public function jsonSerialize(): mixed
    {
        return [
            'verdict' => $this->verdict,
            'claims' => $this->claims,
        ];
    }
}
