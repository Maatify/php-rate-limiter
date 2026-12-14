<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Enum;

/**
 * Outcome of verifying an admission credential via {@see \Maatify\RateLimiter\Service\AdmissionCredentialCodec::verify()}.
 *
 * Verdicts are evaluated in deterministic precedence order (`MALFORMED`, `INVALID_SIGNATURE`,
 * `WRONG_ACCOUNT`, `WRONG_SUBJECT`, `WRONG_BUDGET_GROUP`, `WRONG_INSTANCE`, `EXPIRED`,
 * `STALE_EPOCH`, then `VALID`). Anything other than `VALID` means the request is not proven;
 * a non-valid verdict is never an exception and never a refusal by itself, and runtime
 * policy eligibility and fleet-fence state govern lane selection (not this enum alone).
 * Invalid caller verification input (e.g. negative `$now`) throws `RateLimiterException`
 * before any verdict is produced.
 */
enum AdmissionCredentialVerdictEnum: string
{
    case VALID = 'valid';
    case MALFORMED = 'malformed';
    case INVALID_SIGNATURE = 'invalid_signature';
    case WRONG_ACCOUNT = 'wrong_account';
    case WRONG_SUBJECT = 'wrong_subject';
    case WRONG_BUDGET_GROUP = 'wrong_budget_group';
    case WRONG_INSTANCE = 'wrong_instance';
    case EXPIRED = 'expired';
    case STALE_EPOCH = 'stale_epoch';
}
