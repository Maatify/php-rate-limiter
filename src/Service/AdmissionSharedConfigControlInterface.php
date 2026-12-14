<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Service;

/**
 * Operator control of the shared admission configuration of a budget group (DEC-049, successor of DEC-038). Every worker on one Redis must hold the
 * same effective configuration, including "no pending-permit limit"; a worker whose value differs raises an
 * `AdmissionConfigurationException` before it reserves, and never changes the shared value itself. This call is the explicit way
 * to change it, after the fleet has been drained or replaced as `docs/guides/USAGE_GUIDE.md` describes.
 *
 * A separate interface so that existing implementers of the runtime interfaces stay valid. `RateLimiterEngine` and
 * `CompositeRateLimiterRuntime` always implement this interface; an `instanceof` check proves only interface shape,
 * not that an admission runtime is configured or that the underlying store implements `SharedAdmissionConfigStoreInterface`.
 */
interface AdmissionSharedConfigControlInterface
{
    /**
     * Register this worker's effective configuration for `$budgetGroup` as the shared one, replacing the registered value.
     *
     * Backend outages (`BackendFailureException`) and native or explicit non-backend store/executor failures propagate
     * according to the store/executor contract.
     *
     * @throws \Maatify\RateLimiter\Exception\RateLimiterException when no admission runtime is configured (or on ownership overlap / key-framing overflow), or `AdmissionConfigurationException` (a `RateLimiterException` subclass) when the store does not implement `SharedAdmissionConfigStoreInterface`
     */
    public function rebindAdmissionSharedConfig(string $budgetGroup): void;
}
