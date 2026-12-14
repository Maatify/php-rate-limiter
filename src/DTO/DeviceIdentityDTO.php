<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\DTO;

/**
 * Carries the normalized device identity and trust signals for one request.
 */
final readonly class DeviceIdentityDTO implements \JsonSerializable
{
    /**
     * Direct construction performs no validation on field values or pairings.
     * Optional trailing fields follow the order `$churnDetected`, `$normalizedUa`,
     * `$isDevicePreviouslyVerifiedForAccount`, `$previousFingerprintHash`,
     * `$deviceIdHash`, `$previousDeviceIdHash`.
     *
     * @param ?string $fingerprintHash Current-generation fingerprint hash. A fingerprint is present when this is a
     *     non-empty string, `"0"` included; `null` and `""` are both a missing fingerprint, and no K3 / K5 key or
     *     fingerprint state is derived for them (#185, F-185-04). The default resolver always returns an HMAC hex string.
     * @param string $confidence Identity confidence: `LOW`, `MEDIUM`, or `HIGH`.
     * @param bool $isTrustedSession Whether the session supplies trusted identity (Host-proven server session bound to the account).
     * @param bool $churnDetected Whether identity churn was detected for the request (always `false` from the stateless default resolver).
     * @param string $normalizedUa Coarse normalized user-agent representation.
     * @param bool $isDevicePreviouslyVerifiedForAccount Whether the Host proved a prior verified association between this device and the account.
     * @param ?string $previousFingerprintHash Previous-generation fingerprint hash, when configured/available.
     * @param ?string $deviceIdHash Current-generation hash of the client instance identifier (`"id1|" + clientInstanceId` in the default resolver), when supplied. Untrusted continuity hint that never raises `$confidence` or trust flags; selected as the K5 key material on lane-bearing admission calls when K5 derivation is eligible (present account and present fingerprint).
     * @param ?string $previousDeviceIdHash Previous-generation hash of the client instance identifier, when configured/available.
     */
    public function __construct(
        public ?string $fingerprintHash,
        public string $confidence, // LOW, MEDIUM, HIGH
        public bool $isTrustedSession,
        public bool $churnDetected = false,
        public string $normalizedUa = '',
        public bool $isDevicePreviouslyVerifiedForAccount = false,
        public ?string $previousFingerprintHash = null,
        public ?string $deviceIdHash = null,
        public ?string $previousDeviceIdHash = null,
    ) {}

    /**
     * Return identity and trust signals in the public serialized shape.
     */
    public function jsonSerialize(): mixed
    {
        return [
            'fingerprintHash' => $this->fingerprintHash,
            'confidence' => $this->confidence,
            'isTrustedSession' => $this->isTrustedSession,
            'churnDetected' => $this->churnDetected,
            'normalizedUa' => $this->normalizedUa,
            'isDevicePreviouslyVerifiedForAccount' => $this->isDevicePreviouslyVerifiedForAccount,
            'previousFingerprintHash' => $this->previousFingerprintHash,
            ...$this->optionalDeviceIdComponents(),
        ];
    }

    /**
     * The instance-id components, present in the serialized shape only when supplied.
     *
     * @return array<string, string>
     */
    private function optionalDeviceIdComponents(): array
    {
        $components = [];
        if ($this->deviceIdHash !== null) {
            $components['deviceIdHash'] = $this->deviceIdHash;
        }
        if ($this->previousDeviceIdHash !== null) {
            $components['previousDeviceIdHash'] = $this->previousDeviceIdHash;
        }

        return $components;
    }
}
