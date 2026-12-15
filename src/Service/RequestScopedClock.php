<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Service;

use DateTimeImmutable;
use DateTimeZone;
use Maatify\SharedCommon\Contracts\ClockInterface;

/**
 * One reading of the Host clock per runtime call (#153 phase 2, LT-P2-05).
 *
 * While `holding()` runs, every `now()` returns the single value read when it
 * started, so every caller-time operation inside that call uses the same
 * logical instant (stores without caller-time capability keep their own
 * backend clock, and physical Redis key lifetimes remain on the Redis clock).
 * Outside `holding()`, `now()` delegates directly to the Host clock on each
 * call, and `getTimezone()` always delegates to the Host clock. (Builder
 * operational readers receive separate ordinary clocks rather than this wrapper.)
 *
 * @internal Built by RateLimiterBuilder; not a public extension point.
 */
final class RequestScopedClock implements ClockInterface, OwnedResources
{
    private ?DateTimeImmutable $held = null;

    public function __construct(private readonly ClockInterface $hostClock) {}

    /**
     * Run one runtime call on a single reading of the Host clock. A nested
     * call keeps the outer reading.
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public function holding(callable $operation): mixed
    {
        if ($this->held !== null) {
            return $operation();
        }

        // DEC-040: the Host clock is a crossing of the call that owns this clock.
        $this->held = OwnershipRegistry::crossing($this, fn(): DateTimeImmutable => $this->hostClock->now());
        try {
            return $operation();
        } finally {
            $this->held = null;
        }
    }

    public function now(): DateTimeImmutable
    {
        return $this->held ?? OwnershipRegistry::crossing($this, fn(): DateTimeImmutable => $this->hostClock->now());
    }

    /** @return list<object> */
    public function ownedResources(): array
    {
        return [$this];
    }

    public function getTimezone(): DateTimeZone
    {
        return $this->hostClock->getTimezone();
    }
}
