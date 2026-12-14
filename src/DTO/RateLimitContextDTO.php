<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\DTO;

/**
 * Contains request identity and trust inputs used to derive limiter keys.
 */
final readonly class RateLimitContextDTO implements \JsonSerializable
{
    /**
     * @param string $ip Client IP address used for IP scopes.
     * @param string $ua Raw user-agent string used for normalization.
     * @param ?string $accountId Optional account identifier for account scopes. An account is present when this is a
     *     non-empty string, `"0"` included; `null` and `""` are both absence, and no account scope is derived for them.
     * @param ?array<string, mixed> $clientFingerprint Optional client fingerprint fields.
     * @param ?string $sessionDeviceId Optional trusted-session device identifier.
     * @param bool $isSessionTrusted Whether the session device identifier is trusted.
     * @param array<string, string|string[]> $headers Request headers retained as context.
     * @param bool $isDevicePreviouslyVerifiedForAccount Whether the device is known to the account.
     * @param ?string $correlationId Stable opaque subject identity used for bounded correlation. Present when a non-empty
     *     string; when absent (`null` or `""`) the correlation subject is the account identifier, if present.
     * @param ?string $clientInstanceId Optional untrusted client instance identifier. It is a continuity hint only and is ignored by every policy that has not opted into the admission capability.
     * @param ?string $admissionCredential Optional opaque admission credential, verified only for policies that have opted into the admission capability.
     */
    public function __construct(
        public string $ip,
        public string $ua,
        public ?string $accountId = null,
        public ?array $clientFingerprint = null,
        public ?string $sessionDeviceId = null,
        public bool $isSessionTrusted = false,
        public array $headers = [],
        public bool $isDevicePreviouslyVerifiedForAccount = false,
        public ?string $correlationId = null,
        public ?string $clientInstanceId = null,
        public ?string $admissionCredential = null,
    ) {}

    /**
     * Return the raw Host-supplied request context in the public serialized shape.
     *
     * This includes unredacted inputs (IP, user-agent, account identifier, fingerprint fields,
     * headers, and optional admission inputs when supplied) and is not a safe logging or
     * redaction contract; Hosts own explicit field selection and redaction before logging.
     */
    public function jsonSerialize(): mixed
    {
        return [
            'ip' => $this->ip,
            'ua' => $this->ua,
            'accountId' => $this->accountId,
            'clientFingerprint' => $this->clientFingerprint,
            'sessionDeviceId' => $this->sessionDeviceId,
            'isSessionTrusted' => $this->isSessionTrusted,
            'headers' => $this->headers,
            'isDevicePreviouslyVerifiedForAccount' => $this->isDevicePreviouslyVerifiedForAccount,
            'correlationId' => $this->correlationId,
            ...$this->optionalAdmissionInputs(),
        ];
    }

    /**
     * The admission inputs, present in the serialized shape only when supplied.
     *
     * @return array<string, string>
     */
    private function optionalAdmissionInputs(): array
    {
        $inputs = [];
        if ($this->clientInstanceId !== null) {
            $inputs['clientInstanceId'] = $this->clientInstanceId;
        }
        if ($this->admissionCredential !== null) {
            $inputs['admissionCredential'] = $this->admissionCredential;
        }

        return $inputs;
    }
}
