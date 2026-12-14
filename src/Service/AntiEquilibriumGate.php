<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Service;

use Maatify\RateLimiter\Repository\CorrelationStoreInterface;
use Maatify\SharedCommon\Contracts\ClockInterface;

/**
 * Tracks repeated `SOFT_BLOCK` events over a fixed 6-hour (`21600` s) window
 * against a fixed threshold of `3` for an opaque caller-derived watcher key.
 *
 * Scope derivation (account watcher vs. K5-only device watcher), policy/budget
 * eligibility, admission-lane rules, and enforcement decisions are owned by
 * {@see EvaluationPipeline}; this service only increments and reads the opaque
 * watcher keys supplied to it.
 */
class AntiEquilibriumGate implements OwnedResources
{
    private const WINDOW = 21600; // 6h
    private const THRESHOLD = 3;

    /**
     * @param CorrelationStoreInterface $store Store for the six-hour watch flag.
     * @param ?ClockInterface $clock The runtime's clock; with it, a store with the
     *        caller-time capability stores the request's time (#153 phase 2).
     */
    public function __construct(
        private readonly CorrelationStoreInterface $store,
        private ?ClockInterface $clock = null,
    ) {
        $this->clock = $this->clock === null ? null : HostClock::of($this->clock);
    }

    /**
     * Record one soft block for the current package-derived state key.
     *
     * The caller owns policy, environment, version, and subject derivation.
     * This service only records the opaque key supplied by the pipeline.
     */
    public function recordSoftBlock(string $currentStateKey): void
    {
        if ($this->clock === null) {
            $this->store->incrementWatchFlag($currentStateKey, self::WINDOW);

            return;
        }
        CallerTimeStore::incrementWatchFlag($this->store, $currentStateKey, self::WINDOW, $this->clock->now());
    }

    /**
     * Return whether current and active previous state reach the threshold.
     *
     * The previous state is read-only and is not read twice when it is absent
     * or resolves to the same opaque key as the current generation.
     */
    public function shouldEscalate(string $currentStateKey, ?string $previousStateKey = null): bool
    {
        $count = $this->store->getWatchFlag($currentStateKey);
        if ($previousStateKey !== null && $previousStateKey !== $currentStateKey) {
            $count += $this->store->getWatchFlag($previousStateKey);
        }

        return $count >= self::THRESHOLD;
    }

    /** @return list<object> */
    public function ownedResources(): array
    {
        return OwnershipRegistry::collect([$this->store], [], [$this->clock]);
    }
}
