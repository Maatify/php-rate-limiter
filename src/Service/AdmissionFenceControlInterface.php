<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Service;

/**
 * Operator control of the fleet fence of the admission runtime (contract M2; OD-7 of stage 5-c).
 *
 * New pre-check reservations and permit-less admission enforcement for a budget group run only while its
 * fence is open (opened once a homogeneous compatible fleet runs a version that reserves). However, explicit
 * permit-bearing outcomes for a healthy opted-in policy still route through permit verification and atomic
 * claim even when the fence has closed (DEC-050 D7), so valid outstanding permits settle before their
 * deadline without scoring in S0.
 *
 * Both `RateLimiterEngine` and `CompositeRateLimiterRuntime` always implement this interface; an
 * `instanceof` check proves only the type shape, not that an admission runtime was wired or enabled.
 * There is no package operation that closes a fence: closing is an operator action on the store
 * (`docs/guides/USAGE_GUIDE.md`).
 */
interface AdmissionFenceControlInterface
{
    /**
     * Open the fence of `$budgetGroup` (raise its value by one) and return the new value.
     *
     * @throws \Maatify\RateLimiter\Exception\RateLimiterException when no admission runtime is configured or `$budgetGroup` is invalid
     * @throws \Maatify\RateLimiter\Exception\BackendFailureException when the backing store fails
     */
    public function openAdmissionFence(string $budgetGroup): int;
}
