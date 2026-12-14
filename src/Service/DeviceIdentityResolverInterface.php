<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Service;

use Maatify\RateLimiter\DTO\DeviceIdentityDTO;
use Maatify\RateLimiter\DTO\RateLimitContextDTO;

/**
 * Resolves request identity inputs into the device signals used by policies.
 *
 * Implementations own deriving the current and optional previous fingerprint
 * hashes (and optional client-instance-id hashes when present) plus confidence,
 * normalized user-agent, and trust flags from `$context` without leaking raw
 * payload material. The default implementation ({@see DeviceIdentityResolver})
 * is stateless: it canonicalizes recursive map/list `clientFingerprint` arrays
 * with scalar/null leaves into a JSON component embedded in the v2 preimage,
 * passes identical preimage bytes to its current and optional previous
 * `FingerprintHasher` instances, and throws `RateLimiterException` on
 * unserializable payloads within that recursive domain; custom Host resolvers
 * may define their own stateful or domain-specific resolution behavior within
 * this contract.
 */
interface DeviceIdentityResolverInterface
{
    /**
     * Resolve normalized device identity, confidence, and generation provenance
     * from `$context`.
     *
     * @param RateLimitContextDTO $context Request context supplying UA, optional client fingerprint, session device, instance id, and Host-proven verification flags.
     * @return DeviceIdentityDTO
     * @throws \Maatify\RateLimiter\Exception\RateLimiterException When an implementation rejects invalid identity inputs (for example, unserializable `clientFingerprint` payloads in {@see DeviceIdentityResolver}).
     */
    public function resolve(RateLimitContextDTO $context): DeviceIdentityDTO;
}
