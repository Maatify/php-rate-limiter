<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\DTO;

/**
 * Routing classification returned by a mutating bounded device-cap observation.
 *
 * This DTO reports whether a new logical member was rejected at a device cap
 * so the pipeline can route the request into ephemeral mode; it is not an
 * independent enforcement decision and does not create a persistent identity.
 */
final readonly class EphemeralStateDTO implements \JsonSerializable
{
    /**
     * @param bool $isEphemeral Whether the request is routed through ephemeral mode.
     * @param int $accountDeviceCount Bounded logical distinct device count for the account scope, or `0` when the optional account observation was omitted.
     * @param int $ipDeviceCount Bounded logical distinct device count for the IP scope.
     */
    public function __construct(
        public bool $isEphemeral,
        public int $accountDeviceCount,
        public int $ipDeviceCount,
    ) {}

    /**
     * Return the device-cap state as a stable field map.
     */
    public function jsonSerialize(): mixed
    {
        return [
            'isEphemeral' => $this->isEphemeral,
            'accountDeviceCount' => $this->accountDeviceCount,
            'ipDeviceCount' => $this->ipDeviceCount,
        ];
    }
}
