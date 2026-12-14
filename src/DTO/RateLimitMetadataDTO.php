<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\DTO;

use Maatify\RateLimiter\DTO\RateLimitContextMetadataDTO;

/**
 * Carries optional machine-readable outcome and failure diagnostics.
 */
final readonly class RateLimitMetadataDTO implements \JsonSerializable
{
    /**
     * @param ?string $signal Emitted signal or diagnostic identifier.
     * @param ?string $cause Machine-readable cause of the outcome.
     * @param ?RateLimitContextMetadataDTO $context Optional reason and scope context.
     * @param ?PostPunishmentReentryMetadataDTO $postPunishmentReentry Opaque,
     * one-shot application handoff metadata; it is present only when a public
     * post-punishment check exposes claimable evidence.
     * @param ?string $permit Opaque admission permit, present only on an admission that opted into the permit contract.
     */
    public function __construct(
        public ?string $signal = null,
        public ?string $cause = null,
        public ?RateLimitContextMetadataDTO $context = null,
        public ?PostPunishmentReentryMetadataDTO $postPunishmentReentry = null,
        public ?string $permit = null,
    ) {}

    /**
     * Return diagnostics in the public serialized shape for Host-side
     * handling and diagnostics.
     *
     * Both conditional opaque fields—`postPunishmentReentry` (one-shot claim
     * handoff metadata) and `permit` (signed admission permit)—are included
     * only when non-null and omitted entirely when null. Treat both as
     * Host-only sensitive/opaque values; do not forward raw serialized
     * metadata to end users or external logs.
     */
    public function jsonSerialize(): mixed
    {
        $serialized = [
            'signal' => $this->signal,
            'cause' => $this->cause,
            'context' => $this->context,
        ];
        if ($this->postPunishmentReentry !== null) {
            $serialized['postPunishmentReentry'] = $this->postPunishmentReentry;
        }
        if ($this->permit !== null) {
            $serialized['permit'] = $this->permit;
        }
        return $serialized;
    }
}
