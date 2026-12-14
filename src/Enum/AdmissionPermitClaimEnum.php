<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Enum;

/**
 * Result of claiming a permit with an outcome.
 *
 * The first eligible outcome for a matching, unclaimed (`ISSUED`) permit before
 * its deadline (`now < deadline`) is `ACCEPTED`; every non-`ACCEPTED` verdict
 * writes no admission state and is never scored (`AdmissionPermitStoreInterface::claimAdmissionPermit()`
 * and `AtomicAdmissionPermitStoreInterface::claimAdmissionPermitWithOutcome()`).
 *
 * Store verdict precedence is: `UNKNOWN` (absent or `now >= deadline + grace`)
 * → `REJECTED` (lane, subject/context, or operation mismatch) → `DUPLICATE` /
 * `CONFLICT` (already `CLAIMED`, even if `now >= deadline` while still within
 * `deadline + grace`) → `LATE` (`ISSUED` with `deadline <= now < deadline + grace`)
 * → `ACCEPTED` (`ISSUED` with `now < deadline`). An `ACCEPTED` claim commits
 * admission settlement independently of subsequent score-pipeline persistence
 * (DEC-036, DEC-051).
 */
enum AdmissionPermitClaimEnum: string
{
    /** The permit was unclaimed (`ISSUED`), matched, and within its deadline (`now < deadline`); it is now claimed with this outcome. */
    case ACCEPTED = 'accepted';

    /** The permit was already claimed with the same outcome (checked before `LATE` while `now < deadline + grace`). */
    case DUPLICATE = 'duplicate';

    /** The permit was already claimed with the other outcome (checked before `LATE` while `now < deadline + grace`). */
    case CONFLICT = 'conflict';

    /** The permit exists within retention (`now < deadline + grace`) but was created for another lane, subject/context, or operation. */
    case REJECTED = 'rejected';

    /** The permit is unclaimed (`ISSUED`) and matching, with `deadline <= now < deadline + grace`. */
    case LATE = 'late';

    /** No such permit exists, its token/payload failed verification, or `now >= deadline + grace`. */
    case UNKNOWN = 'unknown';
}
