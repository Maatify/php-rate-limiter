<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Service;

/**
 * Read side of the account binding epoch: the durable number a Host embeds in a credential it issues (and re-reads
 * after `AdmissionBindingControlInterface::revokeAccountBinding()`; DEC-048). A separate interface so that existing
 * implementers of the runtime interfaces stay valid. `RateLimiterEngine` and `CompositeRateLimiterRuntime` always
 * implement this interface; an `instanceof` check proves only interface shape, not that an admission runtime is configured.
 */
interface AdmissionBindingEpochInterface
{
    /**
     * The account's current durable binding epoch (0 when it was never revoked).
     *
     * Backend outages (`BackendFailureException`) and native or explicit non-backend store/executor failures propagate
     * according to the store/executor contract.
     *
     * @throws \Maatify\RateLimiter\Exception\RateLimiterException when no admission runtime is configured (or on ownership overlap / key-framing overflow)
     */
    public function bindingEpoch(string $accountId): int;
}
