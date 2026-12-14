<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Tests\Unit\Repository\Redis;

use Maatify\RateLimiter\Exception\RateLimiterException;
use Maatify\RateLimiter\Repository\Redis\CallableRedisCommandExecutor;
use Maatify\RateLimiter\Repository\Redis\RedisFullCapabilityStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Unit 20 (D70): direct official Redis adapter validation of bounded snapshot
 * replies and raw observation plans before publishing DTOs, counts, or commits.
 */
final class RedisBoundedSnapshotConformanceTest extends TestCase
{
    private const NOW = 1_000;
    private const NOW_MS = '1000000';

    private function storeReturning(mixed $reply): RedisFullCapabilityStore
    {
        return new RedisFullCapabilityStore(
            new CallableRedisCommandExecutor(static fn(array $command): mixed => $reply),
            'u5-unit20-d70',
        );
    }

    /** @return array<string, array{mixed}> */
    public static function malformedDirectNonRotatingReplies(): array
    {
        return [
            'contradictory rejected+added with observed member below cap' => [[1, 0, 1, '1100', 'member']],
            'contradictory rejected+added at cap' => [[2, 0, 1, '1100', 'a', 'b']],
            'rejected below cap' => [[1, 0, 0, '1100', 'other']],
            'rejected containing observed member at cap' => [[2, 0, 0, '1100', 'member', 'other']],
            'duplicate member bytes' => [[2, 1, 1, '1100', 'member', 'member']],
            'associative reply array' => [['count' => 1, 'accepted' => 1, 'added' => 1, 'expiresAt' => '1100', 'm' => 'member']],
            'non-list gapped keys' => [[0 => 1, 1 => 1, 2 => 1, 3 => '1100', 5 => 'member']],
            'non-string int member' => [[1, 1, 1, '1100', 123]],
            'non-string float member' => [[1, 1, 1, '1100', 1.5]],
            'empty member string' => [[1, 1, 1, '1100', '']],
            'zero count empty members' => [[0, 1, 0, '1100']],
            'count mismatch' => [[2, 1, 1, '1100', 'member']],
            'count above cap' => [[3, 1, 1, '1100', 'a', 'b', 'member']],
            'non-future expiresAt equal to now' => [[1, 1, 1, '1000', 'member']],
            'past expiresAt' => [[1, 1, 1, '999', 'member']],
            'zero expiresAt' => [[1, 1, 1, '0', 'member']],
            'added omitting observed member' => [[1, 1, 1, '1100', 'other']],
            'known omitting observed member' => [[1, 1, 0, '1100', 'other']],
            'invalid accepted discriminant 2' => [[1, 2, 0, '1100', 'member']],
            'invalid accepted boolean true' => [[1, true, 0, '1100', 'member']],
            'invalid added leading zero string' => [[1, 1, '01', '1100', 'member']],
        ];
    }

    #[DataProvider('malformedDirectNonRotatingReplies')]
    public function testDirectNonRotatingSnapshotAndCountWrappersRejectMalformedReplies(mixed $reply): void
    {
        $store = $this->storeReturning($reply);

        try {
            $store->addDistinctBoundedWithSnapshotAt('scope', 'member', 600, 2, self::NOW);
            self::fail('Expected RateLimiterException from addDistinctBoundedWithSnapshotAt.');
        } catch (\Throwable $exception) {
            self::assertSame(RateLimiterException::class, $exception::class);
        }

        try {
            $store->addDistinctBoundedAt('scope', 'member', 600, 2, self::NOW);
            self::fail('Expected RateLimiterException from addDistinctBoundedAt.');
        } catch (\Throwable $exception) {
            self::assertSame(RateLimiterException::class, $exception::class);
        }
    }

    /** @return array<string, array{mixed}> */
    public static function malformedDirectRotatedReplies(): array
    {
        return [
            'missing rotated flag (4-element header)' => [[1, 1, 1, '1100', 'current']],
            'invalid rotated flag 2' => [[1, 1, 1, '1100', 2, 'current']],
            'invalid rotated flag boolean true' => [[1, 1, 1, '1100', true, 'current']],
            'invalid rotated flag leading zero string' => [[1, 1, 1, '1100', '01', 'current']],
            'ordinary-state known with previous-only member' => [[1, 1, 0, '1100', 0, 'previous']],
            'ordinary-state rejected containing current member' => [[2, 0, 0, '1100', 0, 'current', 'other']],
            'ordinary-state added omitting current member' => [[1, 1, 1, '1100', 0, 'previous']],
            'rotated contradictory rejected+added' => [[1, 0, 1, '1100', 1, 'current']],
            'rotated rejected below cap' => [[1, 0, 0, '1100', 1, 'other']],
            'rotated rejected representing current member' => [[2, 0, 0, '1100', 1, 'current', 'other']],
            'rotated rejected representing previous alias' => [[2, 0, 0, '1100', 1, 'previous', 'other']],
            'rotated added omitting current member (previous only)' => [[1, 1, 1, '1100', 1, 'previous']],
            'rotated added double-representing distinct aliases' => [[2, 1, 1, '1100', 1, 'current', 'previous']],
            'rotated known double-representing distinct aliases' => [[2, 1, 0, '1100', 1, 'current', 'previous']],
            'rotated known omitting both aliases' => [[1, 1, 0, '1100', 1, 'other']],
            'rotated duplicate member bytes' => [[2, 1, 0, '1100', 1, 'previous', 'previous']],
            'rotated associative reply array' => [['a' => 1, 'b' => 1, 'c' => 0, 'd' => '1100', 'e' => 1, 'f' => 'previous']],
            'rotated non-future expiresAt' => [[1, 1, 0, '1000', 1, 'previous']],
        ];
    }

    #[DataProvider('malformedDirectRotatedReplies')]
    public function testDirectRotatedSnapshotAndCountWrappersRejectMalformedReplies(mixed $reply): void
    {
        $store = $this->storeReturning($reply);

        try {
            $store->addDistinctBoundedWithSnapshotAcrossRotationAtMilliseconds(
                'cur',
                'bridge',
                'prev',
                'current',
                'previous',
                600,
                2,
                self::NOW_MS,
            );
            self::fail('Expected RateLimiterException from addDistinctBoundedWithSnapshotAcrossRotationAtMilliseconds.');
        } catch (\Throwable $exception) {
            self::assertSame(RateLimiterException::class, $exception::class);
        }

        try {
            $store->addDistinctBoundedAcrossRotationAtMilliseconds(
                'cur',
                'bridge',
                'prev',
                'current',
                'previous',
                600,
                2,
                self::NOW_MS,
            );
            self::fail('Expected RateLimiterException from addDistinctBoundedAcrossRotationAtMilliseconds.');
        } catch (\Throwable $exception) {
            self::assertSame(RateLimiterException::class, $exception::class);
        }
    }

    public function testRotatingCountWrapperRejectsMalformedReply(): void
    {
        $store = $this->storeReturning([1, 0, 1, '1100', 1, 'current']);

        try {
            $store->addDistinctAcrossRotationAtMilliseconds(
                'cur',
                'bridge',
                'prev',
                'current',
                'previous',
                600,
                self::NOW_MS,
            );
            self::fail('Expected RateLimiterException from addDistinctAcrossRotationAtMilliseconds.');
        } catch (\Throwable $exception) {
            self::assertSame(RateLimiterException::class, $exception::class);
        }
    }

    public function testValidDirectNonRotatingRepliesAcrossDec018RepresentationsAreAccepted(): void
    {
        // Added with native int flags (phpredis shape).
        $added = $this->storeReturning([1, 1, 1, '1600', 'member'])
            ->addDistinctBoundedWithSnapshotAt('scope', 'member', 600, 2, self::NOW);
        self::assertSame(1, $added->count);
        self::assertTrue($added->accepted);
        self::assertTrue($added->added);
        self::assertSame(['member'], $added->members);
        self::assertSame(1600, $added->expiresAt);

        // Known with RESP string scalars and retained first TTL longer than requested TTL=60.
        $known = $this->storeReturning(['2', '1', '0', '1900', 'member', 'other'])
            ->addDistinctBoundedWithSnapshotAt('scope', 'member', 60, 2, self::NOW);
        self::assertSame(2, $known->count);
        self::assertTrue($known->accepted);
        self::assertFalse($known->added);
        self::assertSame(['member', 'other'], $known->members);
        self::assertSame(1900, $known->expiresAt);

        // Full / rejected at cap.
        $full = $this->storeReturning([2, 0, 0, '1600', 'a', 'b'])
            ->addDistinctBoundedWithSnapshotAt('scope', 'member', 600, 2, self::NOW);
        self::assertSame(2, $full->count);
        self::assertFalse($full->accepted);
        self::assertFalse($full->added);
        self::assertSame(['a', 'b'], $full->members);

        // Distinct numeric-string and opaque binary member bytes.
        $opaque = "\xFF\x00\xFE";
        $binary = $this->storeReturning([3, 1, 1, '1600', '01', '1', $opaque])
            ->addDistinctBoundedWithSnapshotAt('scope', $opaque, 600, 3, self::NOW);
        self::assertSame(['01', '1', $opaque], $binary->members);
    }

    public function testValidDirectRotatedRepliesAcceptBothRotatedAndOrdinaryStatePaths(): void
    {
        // Genuine rotated (rotated=1): previous-only known representation.
        $previousOnly = $this->storeReturning([1, 1, 0, '1600', 1, 'previous'])
            ->addDistinctBoundedWithSnapshotAcrossRotationAtMilliseconds(
                'cur',
                'bridge',
                'prev',
                'current',
                'previous',
                600,
                2,
                self::NOW_MS,
            );
        self::assertSame(1, $previousOnly->count);
        self::assertTrue($previousOnly->accepted);
        self::assertFalse($previousOnly->added);
        self::assertSame(['previous'], $previousOnly->members);

        // Genuine rotated (RESP string flags): identical current/previous alias known.
        $identicalKnown = $this->storeReturning(['1', '1', '0', '1600', '1', 'same'])
            ->addDistinctBoundedWithSnapshotAcrossRotationAtMilliseconds(
                'cur',
                'bridge',
                'prev',
                'same',
                'same',
                600,
                2,
                self::NOW_MS,
            );
        self::assertTrue($identicalKnown->accepted);
        self::assertFalse($identicalKnown->added);
        self::assertSame(['same'], $identicalKnown->members);

        // Genuine rotated: identical current/previous alias added.
        $identicalAdded = $this->storeReturning([1, 1, 1, '1600', 1, 'same'])
            ->addDistinctBoundedWithSnapshotAcrossRotationAtMilliseconds(
                'cur',
                'bridge',
                'prev',
                'same',
                'same',
                600,
                2,
                self::NOW_MS,
            );
        self::assertTrue($identicalAdded->accepted);
        self::assertTrue($identicalAdded->added);
        self::assertSame(['same'], $identicalAdded->members);

        // Ordinary-state path (rotated=0, Previous absent/expired): Current already contains unrelated bytes equal to previousMember.
        $ordinaryAdded = $this->storeReturning([2, 1, 1, '1600', 0, 'current', 'previous'])
            ->addDistinctBoundedWithSnapshotAcrossRotationAtMilliseconds(
                'cur',
                'bridge',
                'prev',
                'current',
                'previous',
                600,
                2,
                self::NOW_MS,
            );
        self::assertSame(2, $ordinaryAdded->count);
        self::assertTrue($ordinaryAdded->accepted);
        self::assertTrue($ordinaryAdded->added);
        self::assertSame(['current', 'previous'], $ordinaryAdded->members);

        // Ordinary-state path (RESP string '0'): known current alongside unrelated previousMember bytes.
        $ordinaryKnown = $this->storeReturning(['2', '1', '0', '1600', '0', 'current', 'previous'])
            ->addDistinctBoundedWithSnapshotAcrossRotationAtMilliseconds(
                'cur',
                'bridge',
                'prev',
                'current',
                'previous',
                600,
                2,
                self::NOW_MS,
            );
        self::assertTrue($ordinaryKnown->accepted);
        self::assertFalse($ordinaryKnown->added);
        self::assertSame(['current', 'previous'], $ordinaryKnown->members);

        // Ordinary-state path (rotated=0): rejected at cap=1 when Current holds unrelated previousMember bytes.
        $ordinaryRejected = $this->storeReturning([1, 0, 0, '1600', 0, 'previous'])
            ->addDistinctBoundedWithSnapshotAcrossRotationAtMilliseconds(
                'cur',
                'bridge',
                'prev',
                'current',
                'previous',
                600,
                1,
                self::NOW_MS,
            );
        self::assertSame(1, $ordinaryRejected->count);
        self::assertFalse($ordinaryRejected->accepted);
        self::assertFalse($ordinaryRejected->added);
        self::assertSame(['previous'], $ordinaryRejected->members);
    }

    /** @return array<string, array{mixed}> */
    public static function malformedRawObservationReplies(): array
    {
        return [
            'empty observation list' => [[]],
            'associative observation array' => [['expires' => '1600', 'member' => 'm1']],
            'absent with stray member' => [['', 'stray']],
            'expired equal to now with stray member' => [['1000', 'stray']],
            'past expired with stray member' => [['999', 'stray']],
            'zero expired with stray member' => [['0', 'stray']],
            'negative expiry' => [['-1']],
            'active with empty member list' => [['1600']],
            'active with duplicate raw members' => [['1600', 'm1', 'm1']],
            'active over capacity' => [['1600', 'm1', 'm2', 'm3']],
            'active with non-string int member' => [['1600', 123]],
            'active with empty string member' => [['1600', '']],
        ];
    }

    #[DataProvider('malformedRawObservationReplies')]
    public function testRawObservationPlanRejectsInconsistentRepliesAcrossPairAndSharedBoundaries(mixed $badObservation): void
    {
        $pairStore = $this->storeReturning([
            ['', '-2', '', '-2', '', '-2', '', '-2'],
            $badObservation,
            ['1600', 'm2'],
        ]);

        try {
            $pairStore->readDeviceCapPairPlanAt('acc', 'm1', 2, 'src', 'm2', 2, 600, self::NOW);
            self::fail('Expected RateLimiterException from readDeviceCapPairPlanAt.');
        } catch (\Throwable $exception) {
            self::assertSame(RateLimiterException::class, $exception::class);
        }

        $sharedStore = $this->storeReturning([
            ['', '-2', '', '-2'],
            $badObservation,
        ]);

        try {
            $sharedStore->readBoundedObservationPlanAt('scope', 'm1', 2, 600, self::NOW);
            self::fail('Expected RateLimiterException from readBoundedObservationPlanAt.');
        } catch (\Throwable $exception) {
            self::assertSame(RateLimiterException::class, $exception::class);
        }
    }

    public function testRawObservationPlanRejectsAssociativeStateTuple(): void
    {
        $pairStore = $this->storeReturning([
            ['a' => '', 'b' => '-2', 'c' => '', 'd' => '-2', 'e' => '', 'f' => '-2', 'g' => '', 'h' => '-2'],
            [''],
            [''],
        ]);

        try {
            $pairStore->readDeviceCapPairPlanAt('acc', 'm1', 2, 'src', 'm2', 2, 600, self::NOW);
            self::fail('Expected RateLimiterException for associative pair state.');
        } catch (\Throwable $exception) {
            self::assertSame(RateLimiterException::class, $exception::class);
        }

        $sharedStore = $this->storeReturning([
            ['a' => '', 'b' => '-2', 'c' => '', 'd' => '-2'],
            [''],
        ]);

        try {
            $sharedStore->readBoundedObservationPlanAt('scope', 'm1', 2, 600, self::NOW);
            self::fail('Expected RateLimiterException for associative bounded observation state.');
        } catch (\Throwable $exception) {
            self::assertSame(RateLimiterException::class, $exception::class);
        }
    }

    public function testValidRawObservationPlansPreserveAbsentExpiredAndActiveSemantics(): void
    {
        // Absent observation -> initialize=1, fresh expiresAt = now + ttl.
        [$absentSnapshot, $absentPlan] = $this->storeReturning([
            ['', '-2', '', '-2'],
            [''],
        ])->readBoundedObservationPlanAt('scope', 'm1', 2, 600, self::NOW);
        self::assertSame(1, $absentSnapshot->count);
        self::assertTrue($absentSnapshot->accepted);
        self::assertTrue($absentSnapshot->added);
        self::assertSame(['m1'], $absentSnapshot->members);
        self::assertSame(self::NOW + 600, $absentSnapshot->expiresAt);
        self::assertSame(1, $absentPlan['writes'][2]);
        self::assertSame(1, $absentPlan['writes'][3]);

        // Logically expired observation (expiresAt <= now, empty members) -> initialize=1.
        [$expiredSnapshot, $expiredPlan] = $this->storeReturning([
            ['dump', '1000', 'meta', '1000'],
            ['1000'],
        ])->readBoundedObservationPlanAt('scope', 'm1', 2, 600, self::NOW);
        self::assertSame(1, $expiredSnapshot->count);
        self::assertTrue($expiredSnapshot->accepted);
        self::assertTrue($expiredSnapshot->added);
        self::assertSame(['m1'], $expiredSnapshot->members);
        self::assertSame(self::NOW + 600, $expiredSnapshot->expiresAt);
        self::assertSame(1, $expiredPlan['writes'][2]);

        // Active observation (future expiresAt, non-empty unique members) -> initialize=0, retains expiresAt.
        [$account, $source, $pairPlan] = $this->storeReturning([
            ['d1', '1900', 'm1', '1900', 'd2', '1900', 'm2', '1900'],
            ['1900', 'existing'],
            ['1900', 's1', 's2'],
        ])->readDeviceCapPairPlanAt('acc', 'new-acc', 2, 'src', 'new-src', 2, 60, self::NOW);
        self::assertSame(2, $account->count);
        self::assertTrue($account->accepted);
        self::assertTrue($account->added);
        self::assertSame(['existing', 'new-acc'], $account->members);
        self::assertSame(1900, $account->expiresAt);
        self::assertSame(2, $source->count);
        self::assertFalse($source->accepted);
        self::assertFalse($source->added);
        self::assertSame(['s1', 's2'], $source->members);
        self::assertSame(1900, $source->expiresAt);
        self::assertSame(0, $pairPlan['writes'][2]);
        self::assertSame(1, $pairPlan['writes'][3]);
        self::assertSame(0, $pairPlan['writes'][7]);
        self::assertSame(0, $pairPlan['writes'][8]);
    }
}
