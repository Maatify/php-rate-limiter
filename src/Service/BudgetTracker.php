<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Service;

use Maatify\RateLimiter\Repository\RateLimitStoreInterface;
use Maatify\RateLimiter\DTO\BudgetStatusDTO;
use Maatify\RateLimiter\Exception\RateLimiterException;
use Maatify\SharedCommon\Contracts\ClockInterface;

/**
 * Reads and updates the fixed-duration account budget epoch.
 */
class BudgetTracker implements OwnedResources
{
    private const EPOCH_DURATION = 86400; // 24h

    /**
     * @param RateLimitStoreInterface $store Budget persistence boundary.
     * @param ClockInterface $clock Source of current time for epoch checks.
     */
    public function __construct(
        private readonly RateLimitStoreInterface $store,
        private ClockInterface $clock,
    ) {
        $this->clock = HostClock::of($this->clock);
    }

    /**
     * Increment the budget counter while retaining the current epoch boundary.
     */
    public function increment(string $key): void
    {
        CallerTimeStore::incrementBudget($this->store, $key, self::EPOCH_DURATION, 1, $this->clock->now());
    }

    /**
     * Return a normalized status, using zero values (`count = 0, epochStart = 0`)
     * when the store has no active budget entry for `$key`.
     *
     * Reads through `CallerTimeStore::getBudget()`, which uses the runtime
     * budget-read path (may perform store-side expired-entry housekeeping on
     * legacy/runtime stores, unlike DEC-032 `peekBudget` Operational Reads) and
     * preserves the persisted `count` and `epochStart` when present.
     */
    public function getStatus(string $key): BudgetStatusDTO
    {
        $dto = CallerTimeStore::getBudget($this->store, $key, $this->clock->now());
        if ($dto) {
            return new BudgetStatusDTO($dto->count, $dto->epochStart);
        }
        return new BudgetStatusDTO(0, 0);
    }

    /**
     * Return whether the limit is reached inside the active 24-hour epoch.
     *
     * `getStatus()` normalizes an absent store entry to `count = 0, epochStart = 0`,
     * and this method checks `$status->count >= $limit` with no positive-limit guard.
     * When that threshold check holds, epoch membership is evaluated without forming
     * `$epochStart + 86400`, so valid native-boundary timestamps stay exact without
     * integer-to-float overflow; future non-negative epochs (`$now < $epochStart`)
     * remain active, and expiration occurs at exact elapsed equality
     * (`$now - $epochStart >= 86400`). For a positive `$limit`, an absent or
     * below-threshold state returns `false` without reaching epoch arithmetic; stores
     * retain their own independent validation obligations.
     *
     * @throws RateLimiterException When the normalized count reaches `$limit` and
     *     the consumed `epochStart` or clock timestamp is negative (DEC-017).
     */
    public function isExceeded(string $key, int $limit): bool
    {
        $status = $this->getStatus($key);

        if ($status->count >= $limit) {
            if ($status->epochStart < 0) {
                throw new RateLimiterException('Budget epochStart timestamp must be a non-negative Unix timestamp.');
            }
            $now = $this->consumeNow();
            if ($now < $status->epochStart || ($now - $status->epochStart) < self::EPOCH_DURATION) {
                return true;
            }
        }
        return false;
    }

    /**
     * @throws RateLimiterException When the clock instant is before the Unix epoch (DEC-017).
     */
    private function consumeNow(): int
    {
        $instant = $this->clock->now();
        if ($instant < new \DateTimeImmutable('@0')) {
            throw new RateLimiterException('Budget clock timestamp must be a non-negative Unix timestamp.');
        }

        $now = $instant->getTimestamp();
        if ($now < 0) {
            throw new RateLimiterException('Budget clock timestamp must be a non-negative Unix timestamp.');
        }

        return $now;
    }

    /** @return list<object> */
    public function ownedResources(): array
    {
        return OwnershipRegistry::collect([$this->store], [], [$this->clock]);
    }
}
