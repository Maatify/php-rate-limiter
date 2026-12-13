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
 * replies before publishing DTOs, counts, or acceptance decisions.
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
            'contradictory rejected+added' => [[1, 0, 1, '1100', 'current']],
            'rejected below cap' => [[1, 0, 0, '1100', 'other']],
            'rejected representing current member' => [[2, 0, 0, '1100', 'current', 'other']],
            'rejected representing previous alias' => [[2, 0, 0, '1100', 'previous', 'other']],
            'added omitting current member (previous only)' => [[1, 1, 1, '1100', 'previous']],
            'added double-representing distinct aliases' => [[2, 1, 1, '1100', 'current', 'previous']],
            'known double-representing distinct aliases' => [[2, 1, 0, '1100', 'current', 'previous']],
            'known omitting both aliases' => [[1, 1, 0, '1100', 'other']],
            'duplicate member bytes' => [[2, 1, 0, '1100', 'previous', 'previous']],
            'associative reply array' => [['a' => 1, 'b' => 1, 'c' => 0, 'd' => '1100', 'e' => 'previous']],
            'non-future expiresAt' => [[1, 1, 0, '1000', 'previous']],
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
        $store = $this->storeReturning([1, 0, 1, '1100', 'current']);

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

    public function testDeviceCapPairObservationRejectsMalformedAssociativeAndNonStringMembers(): void
    {
        $associative = $this->storeReturning([
            ['', '-2', '', '-2', '', '-2', '', '-2'],
            ['expires' => '1600', 'member' => 'm1'],
            ['1600', 'm2'],
        ]);

        try {
            $associative->addDeviceCapPairAt('acc', 'm1', 2, 'src', 'm2', 2, 600, self::NOW);
            self::fail('Expected RateLimiterException for associative device-cap observation reply.');
        } catch (\Throwable $exception) {
            self::assertSame(RateLimiterException::class, $exception::class);
        }

        $nonStringMember = $this->storeReturning([
            ['', '-2', '', '-2', '', '-2', '', '-2'],
            ['1600', 123],
            ['1600', 'm2'],
        ]);

        try {
            $nonStringMember->addDeviceCapPairAt('acc', '123', 2, 'src', 'm2', 2, 600, self::NOW);
            self::fail('Expected RateLimiterException for non-string device-cap member.');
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

    public function testValidDirectRotatedRepliesAcceptPreviousOnlyAndIdenticalAliases(): void
    {
        // Previous-only known representation.
        $previousOnly = $this->storeReturning([1, 1, 0, '1600', 'previous'])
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

        // Identical current/previous alias known.
        $identicalKnown = $this->storeReturning([1, 1, 0, '1600', 'same'])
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

        // Identical current/previous alias added.
        $identicalAdded = $this->storeReturning([1, 1, 1, '1600', 'same'])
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
    }
}
