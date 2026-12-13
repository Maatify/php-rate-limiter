<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Tests\Integration\Store;

use Maatify\RateLimiter\DTO\BoundedDistinctSnapshotDTO;
use Maatify\RateLimiter\Exception\RateLimiterException;
use Maatify\RateLimiter\Service\BoundedCorrelationResultValidator;
use Maatify\RateLimiter\Tests\Support\Clock\FixedClock;
use Maatify\RateLimiter\Tests\Support\Correlation\StatefulInMemoryCorrelationStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BoundedCorrelationSnapshotStoreContractTest extends TestCase
{
    private FixedClock $clock;
    private StatefulInMemoryCorrelationStore $store;

    protected function setUp(): void
    {
        $this->clock = new FixedClock('2025-01-01 12:00:00');
        $this->store = new StatefulInMemoryCorrelationStore($this->clock);
    }

    public function testSnapshotReportsAdmissionDuplicatesAndBoundedMembers(): void
    {
        $first = $this->store->addDistinctBoundedWithSnapshot('set', 'one', 600, 4);
        self::assertSame(1, $first->count);
        self::assertTrue($first->accepted);
        self::assertTrue($first->added);
        self::assertSame(['one'], $first->members);

        $duplicate = $this->store->addDistinctBoundedWithSnapshot('set', 'one', 600, 4);
        self::assertTrue($duplicate->accepted);
        self::assertFalse($duplicate->added);
        self::assertSame($first->expiresAt, $duplicate->expiresAt);
        self::assertSame($first->members, $duplicate->members);

        foreach (['two', 'three', 'four'] as $member) {
            $snapshot = $this->store->addDistinctBoundedWithSnapshot('set', $member, 600, 4);
            self::assertTrue($snapshot->accepted);
            self::assertTrue($snapshot->added);
        }

        $rejected = $this->store->addDistinctBoundedWithSnapshot('set', 'five', 600, 4);
        self::assertFalse($rejected->accepted);
        self::assertFalse($rejected->added);
        self::assertSame(4, $rejected->count);
        self::assertCount(4, $rejected->members);
        self::assertSame(['one', 'two', 'three', 'four'], $this->store->distinctItems('set'));
    }

    public function testSnapshotExpiryIsFixedAndDuplicateDoesNotRefreshIt(): void
    {
        $first = $this->store->addDistinctBoundedWithSnapshot('set', 'one', 600, 4);
        $this->clock->setNow(new \DateTimeImmutable('2025-01-01 12:01:00'));
        $duplicate = $this->store->addDistinctBoundedWithSnapshot('set', 'one', 600, 4);

        self::assertSame($first->expiresAt, $duplicate->expiresAt);
        self::assertSame($first->expiresAt, $this->store->distinctExpiresAt('set'));
    }

    public function testInvalidTtlAndCapacityFailExplicitly(): void
    {
        $this->expectException(RateLimiterException::class);
        $this->store->addDistinctBoundedWithSnapshot('set', 'one', 0, 4);
    }

    public function testInvalidCapacityFailsExplicitly(): void
    {
        $this->expectException(RateLimiterException::class);
        $this->store->addDistinctBoundedWithSnapshot('set', 'one', 600, 0);
    }

    public function testRotationSnapshotUsesPreviousPlusBridgeAndLeavesPreviousReadOnly(): void
    {
        $this->store->addDistinct('previous', 'old', 600);
        $previousItems = $this->store->distinctItems('previous');
        $previousExpiry = $this->store->distinctExpiresAt('previous');

        $snapshot = $this->store->addDistinctBoundedWithSnapshotAcrossRotation(
            'current',
            'bridge',
            'previous',
            'new',
            'new-old-alias',
            600,
            4,
        );

        self::assertSame(2, $snapshot->count);
        self::assertTrue($snapshot->accepted);
        self::assertTrue($snapshot->added);
        self::assertSame(['old', 'new'], $snapshot->members);
        self::assertSame($previousItems, $this->store->distinctItems('previous'));
        self::assertSame($previousExpiry, $this->store->distinctExpiresAt('previous'));
        self::assertSame($previousExpiry, $snapshot->expiresAt);
        self::assertSame($previousExpiry, $this->store->distinctExpiresAt('bridge'));

        $duplicate = $this->store->addDistinctBoundedWithSnapshotAcrossRotation(
            'current',
            'bridge',
            'previous',
            'new',
            'new-old-alias',
            600,
            4,
        );
        self::assertTrue($duplicate->accepted);
        self::assertFalse($duplicate->added);
        self::assertSame($snapshot->members, $duplicate->members);
    }

    public function testEqualKeyAliasDoesNotDoubleCountAndRotatedCapRejectsWithoutMutation(): void
    {
        $this->store->addDistinct('same', 'old', 600);
        $known = $this->store->addDistinctBoundedWithSnapshotAcrossRotation(
            'same',
            'bridge',
            'same',
            'new',
            'old',
            600,
            1,
        );
        self::assertSame(1, $known->count);
        self::assertTrue($known->accepted);
        self::assertFalse($known->added);
        self::assertSame(['old'], $known->members);

        $rejected = $this->store->addDistinctBoundedWithSnapshotAcrossRotation(
            'same',
            'bridge',
            'same',
            'third',
            'third-old',
            600,
            1,
        );
        self::assertFalse($rejected->accepted);
        self::assertFalse($rejected->added);
        self::assertSame(['old'], $rejected->members);
        self::assertSame([], $this->store->distinctItems('bridge'));
    }

    #[DataProvider('malformedSnapshots')]
    public function testMalformedSnapshotsFailClosed(BoundedDistinctSnapshotDTO $snapshot): void
    {
        $this->expectException(RateLimiterException::class);
        BoundedCorrelationResultValidator::snapshot($snapshot, 4, 1000, 600, 'current');
    }

    public function testRejectedRotatedSnapshotCannotRepresentPreviousMember(): void
    {
        $this->expectException(RateLimiterException::class);
        BoundedCorrelationResultValidator::snapshot(
            new BoundedDistinctSnapshotDTO(4, false, false, ['previous', 'one', 'two', 'three'], 1100),
            4,
            1000,
            600,
            'current',
            'previous',
        );
    }

    public function testRejectedRotatedSnapshotCannotRepresentCurrentAndPreviousAliasesTogether(): void
    {
        $this->expectException(RateLimiterException::class);
        BoundedCorrelationResultValidator::snapshot(
            new BoundedDistinctSnapshotDTO(4, false, false, ['current', 'previous', 'one', 'two'], 1100),
            4,
            1000,
            600,
            'current',
            'previous',
        );
    }

    public function testRotatedSnapshotCannotDoubleRepresentDifferentAliases(): void
    {
        $this->expectException(RateLimiterException::class);
        BoundedCorrelationResultValidator::snapshot(
            new BoundedDistinctSnapshotDTO(2, true, false, ['current', 'previous'], 1100),
            4,
            1000,
            600,
            'current',
            'previous',
        );
    }

    public function testPreviousOnlyKnownMemberIsValid(): void
    {
        $snapshot = new BoundedDistinctSnapshotDTO(1, true, false, ['previous'], 1100);

        self::assertSame(
            $snapshot,
            BoundedCorrelationResultValidator::snapshot($snapshot, 4, 1000, 600, 'current', 'previous'),
        );
    }

    public function testIdenticalCurrentAndPreviousAliasIsRepresentedOnce(): void
    {
        $snapshot = new BoundedDistinctSnapshotDTO(1, true, false, ['same'], 1100);

        self::assertSame(
            $snapshot,
            BoundedCorrelationResultValidator::snapshot($snapshot, 4, 1000, 600, 'same', 'same'),
        );
    }

    public function testRotationSnapshotDoesNotGrowFullDistinctCurrentPastCapacity(): void
    {
        $this->store->addDistinctBoundedWithSnapshot('cur2', 'c1', 600, 2);
        $this->store->addDistinctBoundedWithSnapshot('cur2', 'c2', 600, 2);
        $this->store->addDistinctBoundedWithSnapshot('prev2', 'p1', 600, 2);

        $admitted = $this->store->addDistinctBoundedWithSnapshotAcrossRotation(
            'cur2',
            'bridge2',
            'prev2',
            'm3',
            'p3',
            600,
            2,
        );
        self::assertSame(2, $admitted->count);
        self::assertTrue($admitted->accepted);
        self::assertTrue($admitted->added);
        self::assertSame(['p1', 'm3'], $admitted->members);
        self::assertSame(['c1', 'c2'], $this->store->distinctItems('cur2'));
        self::assertSame(['m3'], $this->store->distinctItems('bridge2'));

        $ordinary = $this->store->addDistinctBoundedWithSnapshot('cur2', 'c3', 600, 2);
        self::assertSame(2, $ordinary->count);
        self::assertFalse($ordinary->accepted);
        self::assertFalse($ordinary->added);
    }

    /** @return array<string, array{BoundedDistinctSnapshotDTO}> */
    public static function malformedSnapshots(): array
    {
        return [
            'zero count' => [new BoundedDistinctSnapshotDTO(0, true, false, [], 1100)],
            'count mismatch' => [new BoundedDistinctSnapshotDTO(2, true, true, ['one'], 1100)],
            'duplicate members' => [new BoundedDistinctSnapshotDTO(2, true, true, ['one', 'one'], 1100)],
            'empty member' => [new BoundedDistinctSnapshotDTO(1, true, true, [''], 1100)],
            'invalid expiry' => [new BoundedDistinctSnapshotDTO(1, true, true, ['one'], 1000)],
            'expiry beyond ttl' => [new BoundedDistinctSnapshotDTO(1, true, true, ['one'], 1601)],
            'rejected added' => [new BoundedDistinctSnapshotDTO(4, false, true, ['one', 'two', 'three', 'four'], 1100)],
            'rejected below cap' => [new BoundedDistinctSnapshotDTO(3, false, false, ['one', 'two', 'three'], 1100)],
            'rejected current member' => [new BoundedDistinctSnapshotDTO(4, false, false, ['current', 'one', 'two', 'three'], 1100)],
            'added not accepted' => [new BoundedDistinctSnapshotDTO(1, false, true, ['one'], 1100)],
            'known member omitted' => [new BoundedDistinctSnapshotDTO(1, true, false, ['other'], 1100)],
        ];
    }
}
