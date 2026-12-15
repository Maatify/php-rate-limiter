<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\DTO;

use Maatify\RateLimiter\Exception\RateLimiterException;

/**
 * Claims of an admission credential (DEC-047 D5): the proof that a requester holds an account-bound credential for
 * one explicit account (`$account`, the revocation identity), one correlation subject (`$subject`), a set of budget
 * groups and one client instance.
 *
 * The Host decides when to issue a credential (after independent authentication/authorization) and chooses its
 * lifetime (`$expiresAt`, `$boundAt`) and `$epoch`; the package only encodes and verifies the claims.
 * Constructor validation enforces non-blank string fields, at least one non-blank budget group, and non-negative
 * Unix timestamps/epoch (DEC-017); it does not enforce ordering between `$boundAt` and `$expiresAt` or UTF-8
 * encoding (valid UTF-8 is a caller precondition for {@see \Maatify\RateLimiter\Service\AdmissionCredentialCodec::encode()}).
 */
final readonly class AdmissionCredentialDTO implements \JsonSerializable
{
    /**
     * @param string $account Non-blank explicit revocation account identity.
     * @param string $subject Non-blank correlation subject identity.
     * @param list<string> $budgetGroups Non-empty list of non-blank budget group identifiers.
     * @param string $instance Non-blank client instance identifier.
     * @param string $jti Non-blank unique credential identifier.
     * @param int $expiresAt Non-negative Unix timestamp (seconds) at which the credential expires (`now >= expiresAt` is expired).
     * @param int $boundAt Non-negative Unix timestamp (seconds) at which the credential was bound/issued.
     * @param int $epoch Non-negative account binding epoch at issuance; verified for exact equality against the current durable epoch.
     * @param ?string $keyId Optional key identifier populated on decode/verification; ignored by `encode()`, which always stamps the codec's active key id.
     * @throws RateLimiterException When any required string/group is blank, `$budgetGroups` is empty, or `$expiresAt`/`$boundAt`/`$epoch` is negative.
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

    /** Return all credential claim fields in constructor order; not a safe-for-logging representation. */
    public function jsonSerialize(): mixed
    {
        return [
            'account' => $this->account,
            'subject' => $this->subject,
            'budgetGroups' => $this->budgetGroups,
            'instance' => $this->instance,
            'jti' => $this->jti,
            'expiresAt' => $this->expiresAt,
            'boundAt' => $this->boundAt,
            'epoch' => $this->epoch,
            'keyId' => $this->keyId,
        ];
    }
}
