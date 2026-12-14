<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Service;

/**
 * Host-proven revocation of every admission credential issued before now for one account
 * (password change, recovery, log-out-everywhere; DEC-048). A separate interface so that the existing runtime
 * interfaces keep their implementers valid. `RateLimiterEngine` and `CompositeRateLimiterRuntime` always implement
 * this interface; an `instanceof` check proves only interface shape, not that an admission runtime is configured.
 */
interface AdmissionBindingControlInterface
{
    /**
     * Bump the account's durable binding epoch; every credential carrying an older epoch stops verifying.
     *
     * @throws \Maatify\RateLimiter\Exception\RateLimiterException when no admission runtime is configured, `$accountId` is invalid, or the store rejects the operation
     */
    public function revokeAccountBinding(string $accountId): void;
}
