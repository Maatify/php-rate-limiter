<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Service;

use Maatify\RateLimiter\Repository\RateLimitStoreInterface;
use Maatify\RateLimiter\DTO\BudgetStatusDTO;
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
     * Return a normalized status, using zero values when the store is empty.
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
     */
    public function isExceeded(string $key, int $limit): bool
    {
        $status = $this->getStatus($key);

        if ($status->count >= $limit) {
            $now = $this->clock->now()->getTimestamp();
            if ($now < $status->epochStart || ($now - $status->epochStart) < self::EPOCH_DURATION) {
                return true;
            }
        }
        return false;
    }

    /** @return list<object> */
    public function ownedResources(): array
    {
        return OwnershipRegistry::collect([$this->store], [], [$this->clock]);
    }
}
