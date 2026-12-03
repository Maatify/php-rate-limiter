<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Service;

use Maatify\RateLimiter\DTO\DeviceIdentityDTO;
use Maatify\RateLimiter\DTO\RateLimitContextDTO;

/**
 * Resolves request identity inputs into normalized device signals used by rate-limiting policies.
 *
 * Resolved fingerprints and confidence levels are rate-limiting correlation signals only;
 * they never confer authentication or authorization.
 */
interface DeviceIdentityResolverInterface
{
    /**
     * Resolve normalized device identity, confidence, trusted-session flag, and optional
     * current/previous generation hashes from the request context.
     *
     * Implementations may reject malformed identity payloads with `RateLimiterException`.
     *
     * @throws \Maatify\RateLimiter\Exception\RateLimiterException
     */
    public function resolve(RateLimitContextDTO $context): DeviceIdentityDTO;
}
