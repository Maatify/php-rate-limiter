<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Service;

/**
 * Operator control of the fleet fence of the admission runtime (contract M2; OD-7 of stage 5-c).
 *
 * While the fence of a budget group is closed, `checkOnly` and permit-less outcomes of an opted policy run the
 * non-opted path (no admission reservation, no lane, no permit issued); however, an explicit permit-bearing outcome
 * of a healthy opted policy still routes to permit verification and atomic settlement even after the fence closes
 * (DEC-050 D7). The fence is opened once every worker in a homogeneous compatible fleet runs a version that reserves.
 *
 * A separate interface so that existing implementers of the runtime interfaces stay valid. `RateLimiterEngine` and
 * `CompositeRateLimiterRuntime` always implement this interface; an `instanceof` check proves only interface shape,
 * not that an admission runtime is configured or that a budget group is opted in. There is no package operation that
 * closes a fence: closing is an operator action on the store (`docs/guides/USAGE_GUIDE.md`).
 */
interface AdmissionFenceControlInterface
{
    /**
     * Open the fence of `$budgetGroup` (raise its value by one) and return the new value.
     *
     * Backend outages (`BackendFailureException`) and native or explicit non-backend store/executor failures propagate
     * according to the store/executor contract.
     *
     * @throws \Maatify\RateLimiter\Exception\RateLimiterException when no admission runtime is configured (or on ownership overlap / key-framing overflow)
     */
    public function openAdmissionFence(string $budgetGroup): int;
}
