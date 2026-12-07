<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Service;

use Maatify\RateLimiter\DTO\DeviceIdentityDTO;
use Maatify\RateLimiter\DTO\RateLimitContextDTO;
use Maatify\RateLimiter\Exception\RateLimiterException;

/**
 * Normalizes request identity inputs and derives current/previous fingerprints.
 *
 * The client fingerprint is Host-bucketed, low-entropy input: a recursive array
 * (map or list) whose leaves are scalars or null. It is serialized to a canonical JSON
 * component, which is embedded in the full (non-JSON) v2 preimage string. The current
 * and previous hashers receive identical preimage bytes and each applies its own
 * configured secret, so the two digests are not guaranteed to be equal or different.
 * No raw payload material is emitted in outputs or exception messages.
 */
class DeviceIdentityResolver implements DeviceIdentityResolverInterface
{
    /**
     * @param FingerprintHasher $currentHasher Hasher for the active key generation.
     * @param ?FingerprintHasher $previousHasher Optional hasher for key rotation.
     */
    public function __construct(
        private readonly FingerprintHasher $currentHasher,
        private readonly ?FingerprintHasher $previousHasher = null,
    ) {}

    /**
     * Resolve normalized identity, confidence, and generation provenance.
     *
     * A null or empty client fingerprint is omitted from the preimage (LOW confidence
     * unless a trusted session applies). Any other payload is canonicalized into the
     * JSON component of the v2 preimage; the same full preimage bytes are passed to the
     * current and previous hashers.
     *
     * @throws RateLimiterException When a client fingerprint within the supported
     *     recursive payload domain cannot be serialized (invalid UTF-8, cycle, depth,
     *     non-finite number, or a leaf that is neither scalar nor null). Exceptions
     *     raised by arbitrary Host callbacks outside that domain are not covered.
     */
    public function resolve(RateLimitContextDTO $context): DeviceIdentityDTO
    {
        $ua = $this->normalizeUserAgent($context->ua);
        $clientFp = $context->clientFingerprint !== null && $context->clientFingerprint !== []
            ? $this->normalizeClientFp($context->clientFingerprint)
            : '';
        $sessionFp = $context->sessionDeviceId ?? '';
        $isTrustedSession = $sessionFp !== '' && $context->isSessionTrusted;

        $confidence = $isTrustedSession ? 'HIGH' : ($clientFp !== '' ? 'MEDIUM' : 'LOW');

        $rawString = "v2|{$ua}|{$clientFp}|{$sessionFp}";
        $hash = $this->currentHasher->hash($rawString);
        $previousHash = $this->previousHasher?->hash($rawString);

        // Instance-id component: hashed here with the same two generations, never rebuilt by a consumer.
        // Produced whenever a request carries an id, and consumed only for K5 material on lane-bearing admission calls.
        $instanceId = $context->clientInstanceId ?? '';
        $idRawString = $instanceId !== '' ? "id1|{$instanceId}" : null;

        return new DeviceIdentityDTO(
            $hash,
            $confidence,
            $isTrustedSession,
            false,
            $ua,
            $context->isDevicePreviouslyVerifiedForAccount,
            $previousHash,
            $idRawString === null ? null : $this->currentHasher->hash($idRawString),
            $idRawString === null ? null : $this->previousHasher?->hash($idRawString),
        );
    }

    /**
     * Reduce a raw user-agent to a stable browser-major or bounded fallback value.
     */
    public static function normalizeUserAgent(string $ua): string
    {
        $patterns = [
            'opera' => '#OPR/(\d+)#i',
            'edge' => '#(?:EdgA|EdgiOS|Edg|Edge)/(\d+)#i',
            'firefox' => '#(?:Firefox|FxiOS)/(\d+)#i',
            'chrome' => '#(?:Chrome|CriOS)/(\d+)#i',
            'safari' => '#Version/(\d+)(?=.*Safari/)#i',
        ];

        foreach ($patterns as $browser => $pattern) {
            if (preg_match($pattern, $ua, $matches) === 1) {
                return "{$browser}/{$matches[1]}";
            }
        }

        return 'other/0';
    }

    /**
     * Canonicalize recursive map/list arrays with scalar/null leaves into JSON.
     * Map keys are sorted per depth, lists keep order, and keys are never dropped,
     * trimmed or substituted (including keys that start with NUL).
     *
     * @param array<array-key, mixed> $fp
     * @throws RateLimiterException On any serialization failure.
     */
    private function normalizeClientFp(array $fp): string
    {
        try {
            // Validate cycles, depth, and serialization before recursive canonicalization.
            json_encode(
                $fp,
                JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR,
                512,
            );

            return $this->encodeCanonicalJson($fp);
        } catch (\JsonException $exception) {
            throw new RateLimiterException(
                'Client fingerprint payload could not be serialized.',
                0,
                $exception,
            );
        }
    }

    /**
     * Deterministically serialize a pre-validated JSON-serializable value:
     * associative arrays become JSON objects with lexicographically sorted keys
     * (preserving keys starting with NUL and numeric map keys), lists stay JSON
     * arrays, and scalars/nulls preserve JSON_PRESERVE_ZERO_FRACTION semantics.
     */
    private function encodeCanonicalJson(mixed $value): string
    {
        if (! is_array($value)) {
            if ($value !== null && ! is_scalar($value)) {
                throw new RateLimiterException('Client fingerprint payload could not be serialized.');
            }

            return json_encode(
                $value,
                JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR,
                512,
            );
        }

        if (array_is_list($value)) {
            $items = [];
            foreach ($value as $item) {
                $items[] = $this->encodeCanonicalJson($item);
            }

            return '[' . implode(',', $items) . ']';
        }

        $keys = array_keys($value);
        usort(
            $keys,
            static fn(int|string $left, int|string $right): int => strcmp((string) $left, (string) $right),
        );

        $pairs = [];
        foreach ($keys as $key) {
            $encodedKey = json_encode((string) $key, JSON_THROW_ON_ERROR);
            $pairs[] = $encodedKey . ':' . $this->encodeCanonicalJson($value[$key]);
        }

        return '{' . implode(',', $pairs) . '}';
    }
}
