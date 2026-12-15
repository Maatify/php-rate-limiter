<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\DTO;

use Maatify\RateLimiter\Exception\RateLimiterException;

/**
 * Result of an atomic hard-block, cycle, and K4 evidence transition.
 *
 * An applied transition always carries the persisted block, cycle, and
 * post-punishment lifecycle evidence together. An unapplied transition is an
 * expected generation conflict and carries no partial state.
 */
final readonly class PunishmentLifecycleTransitionDTO implements \JsonSerializable
{
    /**
     * @param bool $applied Whether the expected generation was still current.
     * @param ?HardBlockCycleResultDTO $cycle Updated DEC-003 cycle/pause state.
     * @param ?BlockStateDTO $block Actual persisted hard-block state (including
     * a stronger or same-level-longer retained live Current block).
     * @param ?PostPunishmentReentryStateDTO $postPunishmentReentry Post-punishment
     * lifecycle evidence attached to the same atomic transition; claimable
     * through the public claim operation only after active hard blocks end.
     *
     * @throws RateLimiterException When `$applied` is true and any result
     * member is null, or when `$applied` is false and any result member is
     * non-null.
     */
    public function __construct(
        public bool $applied,
        public ?HardBlockCycleResultDTO $cycle,
        public ?BlockStateDTO $block,
        public ?PostPunishmentReentryStateDTO $postPunishmentReentry,
    ) {
        $allPresent = $cycle !== null && $block !== null && $postPunishmentReentry !== null;
        $allNull = $cycle === null && $block === null && $postPunishmentReentry === null;
        if (($applied && ! $allPresent) || (! $applied && ! $allNull)) {
            throw new RateLimiterException('Applied lifecycle transitions require all state results, and unapplied transitions require none.');
        }
    }

    /**
     * Return the stable atomic transition shape; an unapplied conflict keeps
     * all resulting state members null, while an applied transition includes
     * cycle, persisted block, and post-punishment lifecycle evidence together
     * (claimable only after active hard blocks end and subject to expiry,
     * generation, and one-shot claim checks).
     */
    public function jsonSerialize(): mixed
    {
        return ['applied' => $this->applied, 'cycle' => $this->cycle, 'block' => $this->block,
            'postPunishmentReentry' => $this->postPunishmentReentry];
    }
}
