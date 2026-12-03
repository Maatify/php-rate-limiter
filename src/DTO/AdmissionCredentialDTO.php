<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\DTO;

use Maatify\RateLimiter\Exception\RateLimiterException;

/**
 * Claims of an admission credential (DEC-048 D5): the proof that a requester holds an account-bound credential for
 * one explicit account (`$account`, the revocation identity), one correlation subject (`$subject`), a non-empty list
 * of budget groups, and one client instance.
 *
 * Construction validates only basic field shape (non-blank identifiers, non-empty budget groups, and non-negative
 * Unix-second timestamps/epoch); it does NOT verify cryptographic authenticity, binding epoch freshness, or runtime
 * expiry. `AdmissionCredentialCodec::encode()` signs using its configured `currentKeyId` (ignoring any `$keyId`
 * supplied here), and `verify()` authenticates the MAC and populates `$keyId` from the verified token.
 */
final readonly class AdmissionCredentialDTO
{
    /**
     * @param string $account Non-blank explicit revocation account identity.
     * @param string $subject Non-blank correlation subject identity.
     * @param list<string> $budgetGroups Non-empty list of non-blank budget group names.
     * @param string $instance Non-blank client instance identifier.
     * @param string $jti Non-blank unique credential token identifier.
     * @param int $expiresAt Non-negative Unix timestamp in seconds after which the credential expires.
     * @param int $boundAt Non-negative Unix timestamp in seconds when the credential was bound/issued.
     * @param int $epoch Non-negative account binding epoch at issuance.
     * @param ?string $keyId Optional key identifier populated on verification; ignored by `encode()`.
     *
     * @throws RateLimiterException When any identifier/group is blank, `$budgetGroups` is empty, or timestamps/epoch are negative.
     */
    public function __construct(
        public string $account,
        public string $subject,
        public array $budgetGroups,
        public string $instance,
        public string $jti,
        public int $expiresAt,
        public int $boundAt,
        public int $epoch,
        public ?string $keyId = null,
    ) {
        if (trim($account, " \t\n\r\v\f") === ''
            || trim($subject, " \t\n\r\v\f") === ''
            || trim($instance, " \t\n\r\v\f") === ''
            || trim($jti, " \t\n\r\v\f") === '') {
            throw new RateLimiterException('Admission credential account, subject, instance and id must not be empty.');
        }
        if ($budgetGroups === []) {
            throw new RateLimiterException('Admission credential requires at least one budget group.');
        }
        foreach ($budgetGroups as $group) {
            if (trim($group, " \t\n\r\v\f") === '') {
                throw new RateLimiterException('Admission credential budget groups must be non-empty strings.');
            }
        }
        if ($expiresAt < 0 || $boundAt < 0 || $epoch < 0) {
            throw new RateLimiterException('Admission credential times and epoch must not be negative.');
        }
    }
}
