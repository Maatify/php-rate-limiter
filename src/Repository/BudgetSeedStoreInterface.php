<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Repository;

use Maatify\RateLimiter\DTO\BudgetStateDTO;

/**
 * Additive capability over RateLimitStoreInterface for atomic budget-epoch
 * hand-off across key rotation (KEY_STRATEGY.md §4.3.2).
 *
 * RateLimitStoreInterface itself is intentionally unchanged, so every store
 * that implements the base contract remains source-compatible.
 */
interface BudgetSeedStoreInterface extends RateLimitStoreInterface
{
    /**
     * Atomically seed (or not) and increment a budget counter on the target key.
     *
     * The operation is atomic with respect to the target key: a concurrent
     * initialization MUST NOT duplicate the seed or lose increments.
     *
     * Locked semantics (KEY_STRATEGY.md §4.3.2; Current/Previous refer to secret
     * generations, historically named V2/V1 in rotation prose, not legacy V2 encoding):
     * - If a valid Current budget already exists, the seed is ignored and the
     *   existing Current count is incremented by $amount while the existing Current
     *   epochStart is preserved.
     * - If no valid Current budget exists and the seed is still inside its epoch
     *   (now < seed.epochStart + epochDurationSeconds), the selected seed must
     *   carry a canonical non-negative `seed.count` and a native-integer-
     *   representable `seed.count + $amount` before any target mutation; when
     *   valid, Current is initialized with count = seed.count + $amount and
     *   epochStart = seed.epochStart, and the epoch end stays fixed at
     *   seed.epochStart + epochDurationSeconds (never reset to now).
     * - If the seed is expired
     *   (now >= seed.epochStart + epochDurationSeconds), a normal new epoch
     *   starts: count = $amount, epochStart = now. An unused seed (active Current
     *   wins or expired seed) is not rejected solely for an invalid count.
     * - A conforming implementation rejects an invalid selected seed count,
     *   an unrepresentable resulting counter, or an unrepresentable or
     *   backend-impossible fixed expiry before changing the target state;
     *   Previous remains read-only and byte/state-identical on that failure.
     *
     * @param string $key
     * @param int $epochDurationSeconds
     * @param BudgetStateDTO $seed
     * @param int $amount
     * @return BudgetStateDTO
     */
    public function incrementBudgetWithSeed(
        string $key,
        int $epochDurationSeconds,
        BudgetStateDTO $seed,
        int $amount = 1,
    ): BudgetStateDTO;
}
