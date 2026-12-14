<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Service;

use Maatify\RateLimiter\DTO\BoundedDistinctResultDTO;
use Maatify\RateLimiter\DTO\BoundedDistinctSnapshotDTO;
use Maatify\RateLimiter\Exception\RateLimiterException;

/**
 * Validates host-store results before bounded correlation decisions consume them.
 */
final class BoundedCorrelationResultValidator
{
    /**
     * Validate a bounded count result before a correlation decision consumes it.
     *
     * Enforces `$maxDistinct >= 1`, `1 <= $result->count <= $maxDistinct`, and
     * `$result->count === $maxDistinct` whenever `$result->accepted` is `false`.
     *
     * @return int The validated effective logical distinct count.
     * @throws RateLimiterException When `$maxDistinct` is non-positive or the store result violates bounded-distinct invariants.
     */
    public static function count(BoundedDistinctResultDTO $result, int $maxDistinct): int
    {
        if ($maxDistinct < 1
            || $result->count < 1
            || $result->count > $maxDistinct
            || (! $result->accepted && $result->count !== $maxDistinct)) {
            throw new RateLimiterException('Bounded correlation store returned an invalid distinct result.');
        }

        return $result->count;
    }

    /**
     * Validate a bounded snapshot before a decision consumes its capability.
     *
     * Enforces `$maxDistinct >= 1` and `$ttlSeconds >= 1` (not `$now > 0`; `$now = 0`
     * is permitted when `$expiresAt` satisfies the window bounds), list-indexed unique
     * non-empty string `$members` matching `$count` (`1 <= $count <= $maxDistinct`),
     * fixed expiry bounds (`$now < $expiresAt <= $now + $ttlSeconds`), consistent
     * `$accepted`/`$added` pairing (`$added` requires `$accepted`; rejection requires
     * `$count === $maxDistinct` and `!$added`), and logical member representation
     * checks when `$currentMember`/`$previousMember` are supplied:
     * - rejected snapshots represent neither `$currentMember` nor `$previousMember`;
     * - added snapshots represent `$currentMember` and not a distinct `$previousMember`;
     * - accepted non-added snapshots (when `$currentMember !== null`) represent
     *   `$currentMember` or `$previousMember`, and never both distinct representations.
     *
     * Invalid store responses raise `RateLimiterException` rather than being
     * silently accepted as valid capacity or membership observations.
     *
     * @throws RateLimiterException When `$maxDistinct < 1`, `$ttlSeconds < 1`, or the snapshot violates any bounded-distinct or logical-membership invariant.
     */
    public static function snapshot(
        BoundedDistinctSnapshotDTO $result,
        int $maxDistinct,
        int $now,
        int $ttlSeconds,
        ?string $currentMember = null,
        ?string $previousMember = null,
    ): BoundedDistinctSnapshotDTO {
        if ($maxDistinct < 1 || $ttlSeconds < 1) {
            throw new RateLimiterException('Bounded correlation snapshot arguments must be positive.');
        }

        /** @var array<array-key, mixed> $members */
        $members = (array) $result->members;
        $isList = array_keys($members) === range(0, count($members) - 1);

        if (! $isList
            || $result->count < 1
            || $result->count > $maxDistinct
            || $result->count !== count($members)
            || $result->expiresAt <= $now
            || $result->expiresAt > $now + $ttlSeconds
            || (! $result->accepted && ($result->added || $result->count !== $maxDistinct))
            || ($result->added && ! $result->accepted)) {
            throw new RateLimiterException('Bounded correlation store returned an invalid snapshot.');
        }

        foreach ($members as $member) {
            if (! is_string($member) || $member === '') {
                throw new RateLimiterException('Bounded correlation snapshot members must be non-empty strings.');
            }
        }

        if (count(array_unique($members, SORT_STRING)) !== count($members)) {
            throw new RateLimiterException('Bounded correlation snapshot members must be unique.');
        }

        $currentRepresented = $currentMember !== null && in_array($currentMember, $result->members, true);
        $previousRepresented = $previousMember !== null && in_array($previousMember, $result->members, true);
        $sameLogicalMember = $currentMember !== null
            && $previousMember !== null
            && $currentMember === $previousMember;

        if (! $result->accepted && ($currentRepresented || $previousRepresented)) {
            throw new RateLimiterException('Rejected bounded correlation snapshot represented its observed member.');
        }

        if ($result->added) {
            if (! $currentRepresented) {
                throw new RateLimiterException('Bounded correlation snapshot omitted its admitted member.');
            }
            if ($previousRepresented && ! $sameLogicalMember) {
                throw new RateLimiterException('Added bounded correlation snapshot double-represented its member.');
            }
        }

        if ($result->accepted && ! $result->added && $currentMember !== null) {
            $representedOnce = $currentRepresented || $previousRepresented;
            $representedTwice = $currentRepresented && $previousRepresented && ! $sameLogicalMember;
            if (! $representedOnce || $representedTwice) {
                throw new RateLimiterException('Known bounded correlation snapshot has invalid logical membership.');
            }
        }

        return $result;
    }
}
