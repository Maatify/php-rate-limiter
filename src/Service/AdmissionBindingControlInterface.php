<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Service;

/**
 * Host-proven revocation of every admission credential issued before now for one account
 * (password change, recovery, log-out-everywhere).
 *
 * Both `RateLimiterEngine` and `CompositeRateLimiterRuntime` always implement this interface;
 * an `instanceof` check proves only the type shape, not that an admission runtime was configured.
 */
interface AdmissionBindingControlInterface
{
    /**
     * Bump the account's binding epoch; every credential carrying an older epoch stops verifying.
     *
     * @throws \Maatify\RateLimiter\Exception\RateLimiterException when no admission runtime is configured or `$accountId` is blank
     * @throws \Maatify\RateLimiter\Exception\BackendFailureException when the backing store fails
     */
    public function revokeAccountBinding(string $accountId): void;
}
