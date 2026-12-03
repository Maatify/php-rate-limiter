<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Service;

/**
 * Read side of the account binding epoch: the number a Host embeds in a credential it issues (and re-reads after
 * `AdmissionBindingControlInterface::revokeAccountBinding()`).
 *
 * Both `RateLimiterEngine` and `CompositeRateLimiterRuntime` always implement this interface;
 * an `instanceof` check proves only the type shape, not that an admission runtime was configured.
 */
interface AdmissionBindingEpochInterface
{
    /**
     * Return the account's current binding epoch (`0` when never revoked).
     *
     * @throws \Maatify\RateLimiter\Exception\RateLimiterException when no admission runtime is configured or `$accountId` is blank
     * @throws \Maatify\RateLimiter\Exception\BackendFailureException when the backing store fails
     */
    public function bindingEpoch(string $accountId): int;
}
