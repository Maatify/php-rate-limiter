<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Service;

use Maatify\RateLimiter\DTO\BoundedCorrelationObservationDTO;
use Maatify\RateLimiter\DTO\BoundedDistinctResultDTO;
use Maatify\RateLimiter\DTO\EphemeralStateDTO;
use Maatify\RateLimiter\Exception\RateLimiterException;
use Maatify\RateLimiter\Repository\BoundedCorrelationRotationStoreInterface;
use Maatify\RateLimiter\Repository\BoundedCorrelationStoreInterface;
use Maatify\RateLimiter\Repository\CorrelationStoreInterface;
use Maatify\RateLimiter\Repository\Redis\RedisFullCapabilityStore;
use Maatify\SharedCommon\Contracts\ClockInterface;

/**
 * Observes bounded distinct-device caps for opaque caller-supplied IP and
 * optional account/IP scopes, returning a routing classification without
 * owning raw identity material.
 *
 * This service is mutating: each call records logical distinct members up to
 * the fixed caps (10 for the optional account-side observation—derived in
 * {@see EvaluationPipeline} from both K4 and K1 anchors as an account+IP
 * scope—and 50 for the IP-scope observation) within a fixed 900-second window.
 * Known members are admitted without logical growth; new members at the cap
 * are rejected without growing the set. The returned {@see EphemeralStateDTO}
 * is a routing classification only—not an independent enforcement decision and
 * never a synthetic persistent identity.
 */
class EphemeralBucket implements OwnedResources
{
    private const MAX_DEVICES_PER_ACCOUNT = 10;
    private const MAX_DEVICES_PER_IP = 50;
    private const CAP_WINDOW = 900;

    /**
     * @param CorrelationStoreInterface $store Distinct-device correlation store.
     * @param ?ClockInterface $clock The runtime's clock; with it, a store with the
     *        caller-time capability judges windows at the request's time (#153 phase 2).
     */
    public function __construct(
        private readonly CorrelationStoreInterface $store,
        private ?ClockInterface $clock = null,
    ) {
        $this->clock = $this->clock === null ? null : HostClock::of($this->clock);
    }

    /**
     * Perform a mutating bounded device-cap observation for the opaque
     * caller-supplied IP-scope observation and, when supplied, the optional
     * account-side observation (which {@see EvaluationPipeline} derives from
     * both K4 and K1 anchors as an account+IP scope).
     *
     * Requires {@see BoundedCorrelationStoreInterface} (or
     * {@see BoundedCorrelationRotationStoreInterface} when either observation
     * carries a `previousKey`); missing capabilities or invalid bounded results
     * throw {@see RateLimiterException}.
     *
     * When the store is {@see RedisFullCapabilityStore}, a caller clock is
     * configured, `$accountObservation` is non-null, and neither observation
     * carries a `previousKey`, both scopes are observed through
     * {@see RedisFullCapabilityStore::addDeviceCapPairAt()} (preserving its
     * `[$account, $source]` tuple order, shared caller time, pre-mutation
     * validation, and bounded group-conflict retries—not a promise of a single
     * physical read). In all other cases (other stores, rotation, null clock,
     * or omitted account observation), the account-side scope (if present) and
     * IP scope are observed as separate bounded operations with no cross-scope
     * pair atomicity.
     *
     * When `$accountObservation` is `null`, that scope is skipped and
     * `EphemeralStateDTO::$accountDeviceCount` is reported as `0`.
     */
    public function check(
        BoundedCorrelationObservationDTO $ipObservation,
        ?BoundedCorrelationObservationDTO $accountObservation = null,
    ): EphemeralStateDTO {
        $this->assertCapabilities($ipObservation, $accountObservation);

        if ($this->store instanceof RedisFullCapabilityStore && $this->clock !== null
            && $accountObservation !== null && $accountObservation->previousKey === null && $ipObservation->previousKey === null) {
            [$account, $source] = $this->store->addDeviceCapPairAt(
                $accountObservation->currentKey,
                $accountObservation->currentMember,
                self::MAX_DEVICES_PER_ACCOUNT,
                $ipObservation->currentKey,
                $ipObservation->currentMember,
                self::MAX_DEVICES_PER_IP,
                self::CAP_WINDOW,
                $this->clock->now()->getTimestamp(),
            );

            return new EphemeralStateDTO(! $account->accepted || ! $source->accepted, $account->count, $source->count);
        }

        $accountResult = $accountObservation === null
            ? null
            : $this->addBounded($accountObservation, self::MAX_DEVICES_PER_ACCOUNT);
        $ipResult = $this->addBounded($ipObservation, self::MAX_DEVICES_PER_IP);

        return new EphemeralStateDTO(
            ($accountResult !== null && ! $accountResult->accepted) || ! $ipResult->accepted,
            $accountResult === null ? 0 : $accountResult->count,
            $ipResult->count,
        );
    }

    private function assertCapabilities(
        BoundedCorrelationObservationDTO $ipObservation,
        ?BoundedCorrelationObservationDTO $accountObservation,
    ): void {
        $observations = array_filter(
            [$ipObservation, $accountObservation],
            static fn(?BoundedCorrelationObservationDTO $observation): bool => $observation !== null,
        );

        $requiresRotation = false;
        foreach ($observations as $observation) {
            if ($observation->previousKey !== null) {
                $requiresRotation = true;
                break;
            }
        }

        if ($requiresRotation && ! $this->store instanceof BoundedCorrelationRotationStoreInterface) {
            throw new RateLimiterException(
                'Bounded correlation rotation requires the BoundedCorrelationRotationStoreInterface capability.',
            );
        }

        if (! $requiresRotation && ! $this->store instanceof BoundedCorrelationStoreInterface) {
            throw new RateLimiterException(
                'Bounded correlation requires the BoundedCorrelationStoreInterface capability.',
            );
        }
    }

    private function addBounded(
        BoundedCorrelationObservationDTO $observation,
        int $maxDistinct,
    ): BoundedDistinctResultDTO {
        if ($observation->previousKey === null) {
            if (! $this->store instanceof BoundedCorrelationStoreInterface) {
                throw new RateLimiterException(
                    'Bounded correlation requires the BoundedCorrelationStoreInterface capability.',
                );
            }

            $result = $this->clock === null
                ? $this->store->addDistinctBounded($observation->currentKey, $observation->currentMember, self::CAP_WINDOW, $maxDistinct)
                : CallerTimeStore::addDistinctBounded($this->store, $observation->currentKey, $observation->currentMember, self::CAP_WINDOW, $maxDistinct, $this->clock->now());

            BoundedCorrelationResultValidator::count($result, $maxDistinct);

            return $result;
        }

        if (! $this->store instanceof BoundedCorrelationRotationStoreInterface) {
            throw new RateLimiterException(
                'Bounded correlation rotation requires the BoundedCorrelationRotationStoreInterface capability.',
            );
        }

        $bridgeKey = $observation->bridgeKey;
        $previousMember = $observation->previousMember;
        assert($bridgeKey !== null && $previousMember !== null);

        $result = $this->clock === null
            ? $this->store->addDistinctBoundedAcrossRotation($observation->currentKey, $bridgeKey, $observation->previousKey, $observation->currentMember, $previousMember, self::CAP_WINDOW, $maxDistinct)
            : CallerTimeStore::addDistinctBoundedAcrossRotation($this->store, $observation->currentKey, $bridgeKey, $observation->previousKey, $observation->currentMember, $previousMember, self::CAP_WINDOW, $maxDistinct, $this->clock->now());

        BoundedCorrelationResultValidator::count($result, $maxDistinct);

        return $result;
    }

    /** @return list<object> */
    public function ownedResources(): array
    {
        return OwnershipRegistry::collect([$this->store], [], [$this->clock]);
    }
}
