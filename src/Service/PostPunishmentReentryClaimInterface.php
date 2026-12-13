<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Service;

use Maatify\RateLimiter\DTO\RateLimitContextDTO;

/**
 * Public runtime boundary for at-most-once post-punishment re-entry marker
 * acceptance under DEC-007.
 */
interface PostPunishmentReentryClaimInterface
{
    /**
     * Atomically attempts at-most-once acceptance of the supplied public
     * lifecycle identity for a policy.
     *
     * The context and policy select the logical current/previous K4 namespace.
     *
     * Outcome boundary:
     * - `true` (accepted claim): the package atomically recorded the one-shot
     *   claim marker for this retained valid lifecycle identity (including
     *   continuity across the supported single Previous outer-secret
     *   generation, while writing only Current). The Host owns executing and
     *   completing its own downstream application handoff effect; this return
     *   value does not make any external Host effect atomic with the package
     *   or guarantee exactly-once external completion.
     * - `false` (ordinary miss / non-acceptance): the identity is account-less,
     *   stale, expired, generation-mismatched, absent, active-block-suppressed,
     *   or already claimed. `false` is not confirmation that any Host-side
     *   application effect completed.
     * - Explicit failure (exception): an ineligible policy, active re-entry
     *   guard, non-closed circuit, unavailable required capability, malformed
     *   persisted state, or operational backend failure raises an exception.
     * - Unknown outcome: an exception after the store marker may have committed
     *   (such as a lost backend reply or a failure during post-claim circuit
     *   success reporting) does not prove that the marker remains unconsumed.
     */
    public function claimPostPunishmentReentry(RateLimitContextDTO $context, string $policyName, string $reentryId): bool;
}
