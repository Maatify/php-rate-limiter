<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\DTO;

/**
 * Snapshot of account budget, known-device micro-cap, and cooldown state.
 */
final readonly class RateLimitOperationalBudgetDTO implements \JsonSerializable
{
    /**
     * @param ?BudgetStateDTO $accountBudget Current or previous-generation account budget.
     * @param bool $accountBudgetFromPreviousGeneration Whether the selected account budget came from the Previous key-rotation generation (not an encoding version).
     * @param bool $accountBudgetActive Point-in-time observation of whether a present account budget both reaches `count >= configured threshold` and lies inside its 24-hour epoch (exact integer membership without forming `epochStart + 86400`; future non-negative epochs stay within the epoch and exact elapsed equality at 86400s is outside). `false` means the budget is absent, below threshold, or expired; this is an observation only, not cooldown issuance, command eligibility, or a final enforcement decision.
     * @param ?BudgetStateDTO $knownDeviceMicroCap Known-device micro-cap state, when configured.
     * @param bool $knownDeviceMicroCapFromPreviousGeneration Whether the selected micro-cap came from the Previous key-rotation generation (not an encoding version).
     * @param bool $knownDeviceMicroCapExceeded Whether the micro-cap has been exceeded.
     * @param ?RateLimitStateDTO $cooldown Budget cooldown marker, when present.
     * @param bool $cooldownFromPreviousGeneration Whether the selected cooldown marker came from the Previous key-rotation generation (not an encoding version).
     * @param int $cooldownRemainingSeconds Exact non-negative semantic remaining cooldown duration (`max(0, updatedAt + cooldown_seconds - now)`) as a native integer at observation time, computed without overflowing `updatedAt + cooldown_seconds`. Not a backend physical TTL and distinct from an issued budget block's `retryAfter`: `0` occurs both when `$cooldown` is null and when a present marker has reached or passed semantic expiry, so `0` does not prove physical marker absence or permission to re-issue; representable future-marker clock skew is preserved (clamped at zero).
     */
    public function __construct(
        public ?BudgetStateDTO $accountBudget,
        public bool $accountBudgetFromPreviousGeneration,
        public bool $accountBudgetActive,
        public ?BudgetStateDTO $knownDeviceMicroCap,
        public bool $knownDeviceMicroCapFromPreviousGeneration,
        public bool $knownDeviceMicroCapExceeded,
        public ?RateLimitStateDTO $cooldown,
        public bool $cooldownFromPreviousGeneration,
        public int $cooldownRemainingSeconds,
    ) {}

    /**
     * Return the operational budget snapshot in serialized form.
     */
    public function jsonSerialize(): mixed
    {
        return [
            'accountBudget' => $this->accountBudget,
            'accountBudgetFromPreviousGeneration' => $this->accountBudgetFromPreviousGeneration,
            'accountBudgetActive' => $this->accountBudgetActive,
            'knownDeviceMicroCap' => $this->knownDeviceMicroCap,
            'knownDeviceMicroCapFromPreviousGeneration' => $this->knownDeviceMicroCapFromPreviousGeneration,
            'knownDeviceMicroCapExceeded' => $this->knownDeviceMicroCapExceeded,
            'cooldown' => $this->cooldown,
            'cooldownFromPreviousGeneration' => $this->cooldownFromPreviousGeneration,
            'cooldownRemainingSeconds' => $this->cooldownRemainingSeconds,
        ];
    }
}
