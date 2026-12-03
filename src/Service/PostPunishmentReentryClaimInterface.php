<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Service;

use Maatify\RateLimiter\DTO\RateLimitContextDTO;

/** Public runtime boundary for consuming one post-punishment re-entry handoff. */
interface PostPunishmentReentryClaimInterface
{
    /**
     * Atomically consumes the supplied public lifecycle identity at most once for a policy (DEC-007).
     *
     * The context and policy select the logical current/previous K4 namespace.
     * - `true`: the one-shot marker was accepted and consumed by this call; the Host
     *   may now perform its own application-side handoff (which is NOT atomic with
     *   the package marker).
     * - `false`: the identity was stale, expired, mismatched, absent, or already
     *   consumed; `false` does NOT confirm that a prior Host-side effect completed.
     * - Exception: malformed persisted state, missing capability, or backend/transport
     *   failure follows the package exception path; an exception or lost reply does
     *   not guarantee that the marker remained unconsumed.
     */
    public function claimPostPunishmentReentry(RateLimitContextDTO $context, string $policyName, string $reentryId): bool;
}
