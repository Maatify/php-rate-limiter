<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\DTO;

/**
 * Reports whether a bounded device-cap observation rejected a new logical member.
 */
final readonly class EphemeralStateDTO implements \JsonSerializable
{
    /**
     * @param bool $isEphemeral Whether a bounded device-cap observation rejected a new member (routes to ephemeral mode).
     * @param int $accountDeviceCount Bounded retained logical member count for the account scope (`0` when account observation was omitted).
     * @param int $ipDeviceCount Bounded retained logical member count for the IP scope.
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
