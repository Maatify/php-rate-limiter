<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Service;

use JsonException;
use Maatify\RateLimiter\Config\RateLimiterConfig;
use Maatify\RateLimiter\DTO\AdmissionCredentialDTO;
use Maatify\RateLimiter\DTO\AdmissionCredentialVerificationDTO;
use Maatify\RateLimiter\Enum\AdmissionCredentialVerdictEnum;
use Maatify\RateLimiter\Exception\RateLimiterException;

/**
 * Encodes and verifies v2 admission credentials and authenticates v2 permit-token envelopes bound to an explicit trust context
 * (`environmentScope`, `admissionTrustDomain`, and `admissionStateSecret`; DEC-047 D1/D5/D6).
 *
 * It is the format authority and nothing more: it never decides when a credential is issued, for how long,
 * or to whom (those are Host decisions).
 *
 * Both the Host issuer and the Builder runtime should obtain a codec from the same `RateLimiterConfig` via
 * {@see self::fromConfig()}, or supply the exact same trust context explicitly. Binding keys rotate
 * independently of outer key, fingerprint, and state secrets: the current binding key signs, and the current
 * and at most one previous binding key verify.
 *
 * Version and ownership boundaries differ by artifact. Credentials (Host-facing): Hosts decide when to issue,
 * for how long, and to whom, using `encode()` / `verify()`; `verify()` requires `v = 2` in the decoded payload, so
 * a v1 credential is never VALID. Permit tokens (package-runtime-owned): `signPermitToken()` and `verifyPermitToken()`
 * are low-level permit-envelope MAC helpers owned by the internal admission runtime, not a Host permit issuance or
 * acceptance contract (Hosts treat permits as opaque strings returned by `checkOnly()` and echoed back on outcome
 * commands). `verifyPermitToken()` only checks non-empty canonical base64url components, the bounded 512-character
 * envelope, and the framed v2 permit MAC (current or previous binding key; legacy-format envelopes do not authenticate
 * under the v2 framed permit MAC domain) and returns the opaque payload without parsing its `v` field; the internal
 * runtime owns the permit payload schema, version, and field grammar (a MAC-valid payload declaring another version
 * is returned here and rejected there).
 *
 * Verification never throws on a bad *credential*; it returns a verdict. Anything but VALID means "not proven". An invalid
 * trusted caller input is not a credential verdict: a negative `$now` passed to {@see self::verify()} is rejected with
 * `RateLimiterException` before any credential verdict is computed (DEC-017).
 */
final class AdmissionCredentialCodec
{
    public const VERSION = 2;
    public const MAX_LENGTH = 4096;
    public const PERMIT_MAX_LENGTH = 512;

    private const KEYS = ['v', 'acc', 'sub', 'grp', 'ins', 'jti', 'exp', 'bat', 'epo', 'kid'];

    private readonly AdmissionKeyDeriver $keys;

    private readonly string $currentKeyId;

    private readonly ?string $previousKeyId;

    /**
     * Public issuer/verifier constructor (DEC-047 D1).
     *
     * Requires a non-blank `$bindingKey`, an optional non-blank `$previousBindingKey`, and a valid trust context
     * (non-blank `$environmentScope` and `$admissionTrustDomain`, plus a durable `$admissionStateSecret` of at least 32 bytes
     * under DEC-047, via `AdmissionKeyDeriver`).
     *
     * @throws RateLimiterException when any binding key is blank/whitespace-only or the trust context/state secret is invalid.
     */
    public function __construct(
        #[\SensitiveParameter]
        private readonly string $bindingKey,
        string $environmentScope,
        string $admissionTrustDomain,
        #[\SensitiveParameter]
        string $admissionStateSecret,
        #[\SensitiveParameter]
        private readonly ?string $previousBindingKey = null,
    ) {
        if (! AdmissionKeyDeriver::isNonBlank($bindingKey)) {
            throw new RateLimiterException('Binding key must not be empty or whitespace-only.');
        }
        if ($previousBindingKey !== null && ! AdmissionKeyDeriver::isNonBlank($previousBindingKey)) {
            throw new RateLimiterException('Previous binding key must not be empty or whitespace-only.');
        }

        $this->keys = new AdmissionKeyDeriver($environmentScope, $admissionTrustDomain, $admissionStateSecret);
        $this->currentKeyId = $this->keys->bindingKeyId($bindingKey);
        $this->previousKeyId = $previousBindingKey === null ? null : $this->keys->bindingKeyId($previousBindingKey);
    }

    /**
     * Construct a codec sharing the exact environment scope, trust domain, state secret, and binding keys of
     * `$config` (DEC-047 D1). This is the unified setup path for both the Host issuer and `RateLimiterBuilder`.
     *
     * @throws RateLimiterException when `$config` lacks `bindingKeySecret`, `admissionTrustDomain`, or `admissionStateSecret`.
     */
    public static function fromConfig(RateLimiterConfig $config): self
    {
        $bindingKey = $config->bindingKeySecret();
        $trustDomain = $config->admissionTrustDomain();
        $stateSecret = $config->admissionStateSecret();
        if ($bindingKey === null || $trustDomain === null || $stateSecret === null) {
            throw new RateLimiterException(
                'AdmissionCredentialCodec::fromConfig() requires bindingKeySecret, admissionTrustDomain, and admissionStateSecret on RateLimiterConfig.',
            );
        }

        return new self(
            $bindingKey,
            $config->environmentScope(),
            $trustDomain,
            $stateSecret,
            $config->previousBindingKeySecret(),
        );
    }

    /** Opaque 64-character lowercase hex cohort derived from this codec's trust context. */
    public function cohort(): string
    {
        return $this->keys->cohort();
    }

    /**
     * Sign the v2 claims with the current binding key under this trust context's framed credential MAC domain
     * (DEC-047 D5), enforcing the 4096-character maximum encoded token length.
     *
     * Any `$claims->keyId` on the input DTO is ignored; the encoded token always stamps this codec's active key id.
     * Issuance authorization and claim lifetime/epoch selection remain Host responsibilities.
     * Precondition: all claim strings must be valid UTF-8 so JSON serialization succeeds.
     *
     * @throws \JsonException when JSON serialization of the claims fails (for example, malformed UTF-8).
     * @throws RateLimiterException when the encoded signed credential exceeds 4096 characters (fixed message without claims or secrets).
     */
    public function encode(AdmissionCredentialDTO $claims): string
    {
        $payload = self::base64UrlEncode(json_encode([
            'v' => self::VERSION,
            'acc' => $claims->account,
            'sub' => $claims->subject,
            'grp' => $claims->budgetGroups,
            'ins' => $claims->instance,
            'jti' => $claims->jti,
            'exp' => $claims->expiresAt,
            'bat' => $claims->boundAt,
            'epo' => $claims->epoch,
            'kid' => $this->currentKeyId,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        $token = $payload . '.' . self::base64UrlEncode($this->keys->credentialMac($payload, $this->bindingKey));
        if (strlen($token) > self::MAX_LENGTH) {
            throw new RateLimiterException('Encoded admission credential exceeds the maximum length of ' . self::MAX_LENGTH . ' characters.');
        }

        return $token;
    }

    /**
     * Verify v2 integrity and trust-context MAC, then verify explicit `$account` (revocation identity),
     * effective `$subject` (correlation identity), `$budgetGroup`, `$instance`, expiry at `$now`, and
     * `$currentEpoch`, in that order. A credential whose decoded payload is not `v = 2` is MALFORMED, never VALID. Never
     * throws on bad credentials: every credential defect is a verdict. The trusted caller time is not part of the
     * credential: `$now` is a non-negative Unix timestamp (DEC-017; zero is valid). `EXPIRED` (`$now >= exp`) is reached
     * only after the preceding checks pass; malformed, signature, account, subject, budget-group and instance failures
     * keep their own verdicts even when `$now >= exp`.
     *
     * @throws RateLimiterException when `$now` is negative (invalid trusted caller input, raised before any credential verdict).
     */
    public function verify(
        string $credential,
        string $account,
        string $subject,
        string $budgetGroup,
        string $instance,
        int $now,
        int $currentEpoch,
    ): AdmissionCredentialVerificationDTO {
        if ($now < 0) {
            throw new RateLimiterException('Admission credential verification timestamp must be a non-negative Unix timestamp.');
        }

        $verdict = static fn(AdmissionCredentialVerdictEnum $v): AdmissionCredentialVerificationDTO
            => new AdmissionCredentialVerificationDTO($v);

        if ($credential === '' || strlen($credential) > self::MAX_LENGTH) {
            return $verdict(AdmissionCredentialVerdictEnum::MALFORMED);
        }
        $parts = explode('.', $credential);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            return $verdict(AdmissionCredentialVerdictEnum::MALFORMED);
        }
        [$payloadPart, $macPart] = $parts;

        $claims = $this->decodePayload($payloadPart);
        if ($claims === null) {
            return $verdict(AdmissionCredentialVerdictEnum::MALFORMED);
        }

        $key = match ($claims->keyId) {
            $this->currentKeyId => $this->bindingKey,
            $this->previousKeyId => $this->previousBindingKey,
            default => null,
        };
        $mac = self::base64UrlDecode($macPart);
        if ($key === null || $mac === null || ! hash_equals($this->keys->credentialMac($payloadPart, $key), $mac)) {
            return $verdict(AdmissionCredentialVerdictEnum::INVALID_SIGNATURE);
        }

        if (! hash_equals($claims->account, $account)) {
            return $verdict(AdmissionCredentialVerdictEnum::WRONG_ACCOUNT);
        }
        if (! hash_equals($claims->subject, $subject)) {
            return $verdict(AdmissionCredentialVerdictEnum::WRONG_SUBJECT);
        }
        if (! in_array($budgetGroup, $claims->budgetGroups, true)) {
            return $verdict(AdmissionCredentialVerdictEnum::WRONG_BUDGET_GROUP);
        }
        if (! hash_equals($claims->instance, $instance)) {
            return $verdict(AdmissionCredentialVerdictEnum::WRONG_INSTANCE);
        }
        if ($now >= $claims->expiresAt) {
            return $verdict(AdmissionCredentialVerdictEnum::EXPIRED);
        }
        if ($claims->epoch !== $currentEpoch) {
            return $verdict(AdmissionCredentialVerdictEnum::STALE_EPOCH);
        }

        return new AdmissionCredentialVerificationDTO(AdmissionCredentialVerdictEnum::VALID, $claims);
    }

    /**
     * Package-runtime-owned permit-envelope helper: sign raw permit payload bytes with the current binding key under
     * the framed v2 permit MAC domain (DEC-047 D5/D6), enforcing the 512-character maximum token length.
     *
     * This helper frames and authenticates opaque raw bytes (including any non-empty or empty string within the length
     * ceiling) without validating JSON schema or payload version; the internal admission runtime owns permit v2
     * payload construction and schema checks. It is not a Host permit issuance contract.
     *
     * @throws RateLimiterException when the encoded signed permit token exceeds 512 characters.
     */
    public function signPermitToken(string $payload): string
    {
        $part = self::base64UrlEncode($payload);
        $token = $part . '.' . self::base64UrlEncode($this->keys->permitMac($part, $this->bindingKey));
        if (strlen($token) > self::PERMIT_MAX_LENGTH) {
            throw new RateLimiterException('Signed admission permit token exceeds the maximum length of ' . self::PERMIT_MAX_LENGTH . ' characters.');
        }

        return $token;
    }

    /**
     * Package-runtime-owned permit-envelope helper: return the opaque payload bytes of a bounded v2 permit token signed
     * by the current or previous binding key within this trust context, else null (never throws).
     *
     * Checks only non-empty canonical base64url components, the 512-character ceiling, and the framed v2 permit MAC
     * (legacy-format tokens do not authenticate). A non-null result proves the bounded envelope and framed MAC only:
     * this helper never parses the payload, and is not a Host permit-acceptance contract — the internal admission
     * runtime owns permit JSON schema, `v` field, field grammar, context-commitment, and claim verification.
     */
    public function verifyPermitToken(string $token): ?string
    {
        if ($token === '' || strlen($token) > self::PERMIT_MAX_LENGTH) {
            return null;
        }
        $parts = explode('.', $token);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            return null;
        }
        $mac = self::base64UrlDecode($parts[1]);
        $payload = self::base64UrlDecode($parts[0]);
        if ($mac === null || $payload === null) {
            return null;
        }
        foreach ([$this->bindingKey, $this->previousBindingKey] as $key) {
            if ($key !== null && hash_equals($this->keys->permitMac($parts[0], $key), $mac)) {
                return $payload;
            }
        }

        return null;
    }

    private function decodePayload(string $payloadPart): ?AdmissionCredentialDTO
    {
        $json = self::base64UrlDecode($payloadPart);
        if ($json === null) {
            return null;
        }

        try {
            $data = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (! is_array($data) || array_keys($data) !== self::KEYS || $data['v'] !== self::VERSION) {
            return null;
        }
        $groups = $data['grp'];
        if (! is_array($groups) || ! array_is_list($groups)
            || ! is_string($data['acc']) || ! is_string($data['sub']) || ! is_string($data['ins']) || ! is_string($data['jti'])
            || ! is_int($data['exp']) || ! is_int($data['bat']) || ! is_int($data['epo'])
            || ! is_string($data['kid'])) {
            return null;
        }
        $budgetGroups = [];
        foreach ($groups as $group) {
            if (! is_string($group)) {
                return null;
            }
            $budgetGroups[] = $group;
        }

        try {
            return new AdmissionCredentialDTO(
                $data['acc'],
                $data['sub'],
                $budgetGroups,
                $data['ins'],
                $data['jti'],
                $data['exp'],
                $data['bat'],
                $data['epo'],
                $data['kid'],
            );
        } catch (RateLimiterException) {
            return null;
        }
    }

    private static function base64UrlEncode(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    /** Canonical decoding only: a string that does not re-encode to itself is rejected. */
    private static function base64UrlDecode(string $encoded): ?string
    {
        if (preg_match('/\A[A-Za-z0-9_-]+\z/', $encoded) !== 1) {
            return null;
        }
        $raw = base64_decode(strtr($encoded, '-_', '+/'), true);
        if ($raw === false || self::base64UrlEncode($raw) !== $encoded) {
            return null;
        }

        return $raw;
    }
}
