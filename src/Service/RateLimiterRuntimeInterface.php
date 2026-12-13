<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Service;

use Maatify\RateLimiter\DTO\RateLimitContextDTO;

/**
 * Composite production runtime contract returned by the package builder.
 *
 * It preserves the normal rate-limit entrypoint and adds the public,
 * one-shot post-punishment re-entry claim without exposing storage keys or
 * backend lifecycle DTOs.
 */
interface RateLimiterRuntimeInterface extends RateLimiterInterface, PostPunishmentReentryClaimInterface
{
    /**
     * Attempts at-most-once marker acceptance for one public re-entry identity
     * after the punishment is served.
     *
     * Returns `true` at most once for a retained valid lifecycle identity;
     * downstream Host application effects remain Host-owned and are not
     * guaranteed exactly-once by this return value. Returns `false` for an
     * account-less, stale, expired, mismatched, absent, block-suppressed, or
     * already-claimed identity (`false` does not confirm a Host-side effect
     * completed). An exception reports an explicit failure, and when raised
     * after the store write may have committed (such as a lost reply or
     * post-claim circuit-reporting failure), it leaves marker consumption
     * unknown rather than proven unconsumed.
     *
     * @return bool True at most once when the package accepts the claim marker;
     * false on ordinary non-acceptance or replay.
     */
    public function claimPostPunishmentReentry(RateLimitContextDTO $context, string $policyName, string $reentryId): bool;
}
