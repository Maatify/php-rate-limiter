<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Enum;

/**
 * Result of claiming a permit at the store boundary.
 *
 * The first eligible outcome for a matching, unclaimed (`ISSUED`) permit before
 * its deadline (`now < deadline`) is `ACCEPTED`; every non-`ACCEPTED` verdict
 * writes no store state and is never scored.
 *
 * Store verdict precedence is: `UNKNOWN` (absent or `now >= deadline + grace`)
 * → `REJECTED` (lane, subject/context, or operation mismatch) → `DUPLICATE` /
 * `CONFLICT` (already `CLAIMED`, even if `now >= deadline` while still within
 * `deadline + grace`) → `LATE` (`ISSUED` with `deadline <= now < deadline + grace`)
 * → `ACCEPTED` (`ISSUED` with `now < deadline`).
 *
 * Operation boundaries:
 * - Runtime pre-store validation (`AdmissionRuntime::applyOutcome()`) decodes
 *   the token (`UNKNOWN` on invalid token/payload) and checks context
 *   commitment (`REJECTED` on mismatch) before invoking the store.
 * - `AdmissionPermitStoreInterface::claimAdmissionPermit()` performs the
 *   compare-and-set permit claim only.
 * - `AtomicAdmissionPermitStoreInterface::claimAdmissionPermitWithOutcome()`
 *   atomically claims the permit and applies its admission outcome scopes on
 *   `ACCEPTED` (DEC-036).
 * - Subsequent score-pipeline execution in `RateLimiterEngine` is separate from
 *   the atomic permit claim (DEC-036, DEC-050).
 */
enum AdmissionPermitClaimEnum: string
{
    /** The permit was unclaimed (`ISSUED`), matched, and within its deadline (`now < deadline`); it is now claimed with this outcome. */
    case ACCEPTED = 'accepted';

    /** The permit was already claimed with the same outcome (checked before `LATE` while `now < deadline + grace`). */
    case DUPLICATE = 'duplicate';

    /** The permit was already claimed with the other outcome (checked before `LATE` while `now < deadline + grace`). */
    case CONFLICT = 'conflict';

    /** The permit exists within retention (`now < deadline + grace`) but was created for another lane, subject/context, or operation (or failed runtime context-commitment verification before reaching the store). */
    case REJECTED = 'rejected';

    /** The permit is unclaimed (`ISSUED`) and matching, with `deadline <= now < deadline + grace`. */
    case LATE = 'late';

    /** No such permit exists in the store, or `now >= deadline + grace` (also returned by `AdmissionRuntime` before reaching the store when token/payload decoding fails). */
    case UNKNOWN = 'unknown';
}
