<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Tests\Integration\Store;

use Maatify\RateLimiter\Enum\AdmissionOutcomeKindEnum;
use Maatify\RateLimiter\Enum\AdmissionPermitClaimEnum;
use Maatify\RateLimiter\Exception\RateLimiterException;
use Maatify\RateLimiter\Repository\AdmissionCapableFullStoreInterface;
use Maatify\RateLimiter\Repository\AdmissionPermitStoreInterface;
use Maatify\RateLimiter\Tests\Support\Admission\AdmissionScenarioBuilder as S;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Contract of the admission store operations (contract §2.4), run unchanged against every implementation: the Redis store
 * (real Redis) and the in-memory reference store. Results are observed only through the public operations.
 */
#[Group('admission-store')]
abstract class AdmissionStoreContractTestCase extends TestCase
{
    protected const NOW = S::NOW;

    /** @return AdmissionCapableFullStoreInterface&AdmissionPermitStoreInterface */
    abstract protected function newStore(): AdmissionCapableFullStoreInterface&AdmissionPermitStoreInterface;

    private function admitted(AdmissionCapableFullStoreInterface $store, \Maatify\RateLimiter\DTO\AdmissionReservationRequestDTO $request, int $now = self::NOW): bool
    {
        return $store->reserveAdmission($request, $now)->admitted;
    }

    public function testCounterGateAdmitsExactlyCapacityAndNamesTheRefusingScope(): void
    {
        $store = $this->newStore();
        for ($i = 0; $i < 3; $i++) {
            self::assertTrue($this->admitted($store, S::request(S::counter('src', 'c:src', 3, 1200, null, 'm-' . $i))));
        }
        $refused = $store->reserveAdmission(S::request(S::counter('src', 'c:src', 3, 1200, null, 'm-refused')), self::NOW);
        self::assertFalse($refused->admitted);
        self::assertSame('src', $refused->refusedScope);
    }

    public function testRefusalNamesFirstScopeAndWaitsForAllRefusingScopes(): void
    {
        $store = $this->newStore();
        $short = S::counter('short', 'c:short', 1, 10, null, 'first');
        $long = S::bucket('long', 'b:long', 1, 30);
        self::assertTrue($this->admitted($store, S::request($short, $long)));

        $next = S::counter('short', 'c:short', 1, 10, null, 'next');
        $spare = S::counter('spare', 'c:spare', 1, 60, null, 'spare');
        $request = S::request($next, $long, $spare);
        $refused = $store->reserveAdmission($request, self::NOW + 1);
        self::assertFalse($refused->admitted);
        self::assertSame('short', $refused->refusedScope);
        self::assertSame(29, $refused->retryAfterSeconds);

        $reordered = $store->reserveAdmission(S::request($long, $next, $spare), self::NOW + 1);
        self::assertFalse($reordered->admitted);
        self::assertSame('long', $reordered->refusedScope);
        self::assertSame(29, $reordered->retryAfterSeconds);

        // Both refusals leave the unused quota available at the combined retry boundary.
        self::assertTrue($this->admitted($store, $request, self::NOW + 1 + $refused->retryAfterSeconds));
    }

    public function testCounterRotationSumsPreviousAndNeverWritesIt(): void
    {
        $store = $this->newStore();
        self::assertTrue($this->admitted($store, S::request(S::counter('src', 'c:old', 10, 1200, null, 'm-old-1'))));
        self::assertTrue($this->admitted($store, S::request(S::counter('src', 'c:old', 10, 1200, null, 'm-old-2'))));
        self::assertTrue($this->admitted($store, S::request(S::counter('src', 'c:new', 3, 1200, 'c:old', 'm-new-1'))));
        self::assertFalse($this->admitted($store, S::request(S::counter('src', 'c:new', 3, 1200, 'c:old', 'm-new-2'))));
        // The previous key still holds exactly 2: one more admission up to 3, then a refusal.
        self::assertTrue($this->admitted($store, S::request(S::counter('src', 'c:old', 3, 1200, null, 'm-old-3'))));
        self::assertFalse($this->admitted($store, S::request(S::counter('src', 'c:old', 3, 1200, null, 'm-old-4'))));
    }

    public function testDeviceMemberGateAdmitsExistingMembersAtCapacityAndRefusesNewOnes(): void
    {
        $store = $this->newStore();
        self::assertTrue($this->admitted($store, S::request(S::device('np', 'd:cur', 2, 'a'))));
        self::assertTrue($this->admitted($store, S::request(S::device('np', 'd:cur', 2, 'b'))));
        $refused = $store->reserveAdmission(S::request(S::device('np', 'd:cur', 2, 'c')), self::NOW);
        self::assertFalse($refused->admitted);
        self::assertSame('np', $refused->refusedScope);
        self::assertTrue($this->admitted($store, S::request(S::device('np', 'd:cur', 2, 'a'))));
    }

    public function testDeviceMemberOfThePreviousSetIsExistingAndNothingIsWrittenForIt(): void
    {
        $store = $this->newStore();
        self::assertTrue($this->admitted($store, S::request(S::device('np', 'd:prev', 5, 'x'))));
        self::assertTrue($this->admitted($store, S::request(S::device('np', 'd:prev', 5, 'y'))));
        // Two live members in the previous set count against the capacity of the union.
        self::assertFalse($this->admitted($store, S::request(S::device('np', 'd:cur', 2, 'z', 86400, 'd:prev', 'zz'))));
        // A member of the previous set is existing: admitted at capacity, and nothing is written to the current set.
        self::assertTrue($this->admitted($store, S::request(S::device('np', 'd:cur', 2, 'q', 86400, 'd:prev', 'x'))));
        self::assertTrue($this->admitted($store, S::request(S::device('np', 'd:cur', 1, 'fresh'))));
        self::assertFalse($this->admitted($store, S::request(S::device('np', 'd:cur', 1, 'fresher'))));
    }

    public function testDeviceMembersExpireAfterTheirRelativeLifetime(): void
    {
        $store = $this->newStore();
        self::assertTrue($this->admitted($store, S::request(S::device('np', 'd:exp', 2, 'a', 100))));
        self::assertTrue($this->admitted($store, S::request(S::device('np', 'd:exp', 2, 'b', 100))));
        self::assertFalse($this->admitted($store, S::request(S::device('np', 'd:exp', 2, 'c', 100)), self::NOW + 99));
        self::assertTrue($this->admitted($store, S::request(S::device('np', 'd:exp', 2, 'c', 100)), self::NOW + 101));
    }

    public function testSetSizeGateRefusesAFurtherAccountOnlyAndOutcomesMaintainTheSet(): void
    {
        $store = $this->newStore();
        $set = static fn(string $account) => S::setSize('fail_src', 's:u', 2, $account);
        // A reservation never writes the set.
        self::assertTrue($this->admitted($store, S::request($set('probe-1'))));
        self::assertTrue($this->admitted($store, S::request($set('probe-2'))));
        self::assertTrue($this->admitted($store, S::request($set('probe-3'))));

        $store->applyAdmissionOutcome(S::outcome(AdmissionOutcomeKindEnum::FAILURE, $set('acct-1')), self::NOW);
        $store->applyAdmissionOutcome(S::outcome(AdmissionOutcomeKindEnum::FAILURE, $set('acct-2')), self::NOW);
        $refused = $store->reserveAdmission(S::request($set('acct-3')), self::NOW);
        self::assertFalse($refused->admitted);
        self::assertSame('fail_src', $refused->refusedScope);
        self::assertTrue($this->admitted($store, S::request($set('acct-1'))));

        // A later success of the same account removes it from the net set (U only).
        $store->applyAdmissionOutcome(S::outcome(AdmissionOutcomeKindEnum::SUCCESS, $set('acct-1')), self::NOW);
        self::assertTrue($this->admitted($store, S::request($set('acct-3'))));
        // A repeated failure of a member does not grow the set.
        $store->applyAdmissionOutcome(S::outcome(AdmissionOutcomeKindEnum::FAILURE, $set('acct-2')), self::NOW);
        $store->applyAdmissionOutcome(S::outcome(AdmissionOutcomeKindEnum::FAILURE, $set('acct-2')), self::NOW);
        self::assertTrue($this->admitted($store, S::request($set('acct-2'))));
        self::assertTrue($this->admitted($store, S::request($set('acct-3'))));
    }

    public function testBucketAdmitsCapacityTakesThenRefusesWithTheRefillWaitAndRefills(): void
    {
        $store = $this->newStore();
        $bucket = static fn() => S::bucket('acct_tb', 'b:acct', 4, 1800);
        for ($i = 0; $i < 4; $i++) {
            self::assertTrue($this->admitted($store, S::request($bucket())));
        }
        $refused = $store->reserveAdmission(S::request($bucket()), self::NOW);
        self::assertFalse($refused->admitted);
        self::assertSame('acct_tb', $refused->refusedScope);
        self::assertSame(1800, $refused->retryAfterSeconds);
        $later = $store->reserveAdmission(S::request($bucket()), self::NOW + 1799);
        self::assertFalse($later->admitted);
        self::assertSame(1, $later->retryAfterSeconds);
        self::assertTrue($this->admitted($store, S::request($bucket()), self::NOW + 1800));
        self::assertFalse($this->admitted($store, S::request($bucket()), self::NOW + 1800));
    }

    public function testBucketRefundOnSuccessOnlyAndNeverAboveCapacity(): void
    {
        $store = $this->newStore();
        $bucket = static fn() => S::bucket('acct_tb', 'b:refund', 4, 1800);
        for ($i = 0; $i < 4; $i++) {
            self::assertTrue($this->admitted($store, S::request($bucket())));
        }
        $store->applyAdmissionOutcome(S::outcome(AdmissionOutcomeKindEnum::FAILURE, $bucket()), self::NOW);
        self::assertFalse($this->admitted($store, S::request($bucket())));
        $store->applyAdmissionOutcome(S::outcome(AdmissionOutcomeKindEnum::SUCCESS, $bucket()), self::NOW);
        self::assertTrue($this->admitted($store, S::request($bucket())));
        self::assertFalse($this->admitted($store, S::request($bucket())));

        // Refunds on a full (or absent) bucket do not create credit above the capacity.
        $fresh = static fn() => S::bucket('acct_tb', 'b:full', 4, 1800);
        for ($i = 0; $i < 3; $i++) {
            $store->applyAdmissionOutcome(S::outcome(AdmissionOutcomeKindEnum::SUCCESS, $fresh()), self::NOW);
        }
        for ($i = 0; $i < 4; $i++) {
            self::assertTrue($this->admitted($store, S::request($fresh())));
        }
        self::assertFalse($this->admitted($store, S::request($fresh())));
    }

    public function testCounterRefundOnSuccessOnlyAndRepeatedOutcomesApplyTwice(): void
    {
        $store = $this->newStore();
        $counter = static fn(string $id) => S::counter('p_acct', 'c:refund', 3, 1200, null, $id);
        for ($i = 0; $i < 3; $i++) {
            self::assertTrue($this->admitted($store, S::request($counter('p-' . $i))));
        }
        $store->applyAdmissionOutcome(S::outcome(AdmissionOutcomeKindEnum::FAILURE, $counter('p-0')), self::NOW);
        self::assertFalse($this->admitted($store, S::request($counter('p-extra'))));
        // Under DEC-033: each distinct permit/member refund frees its slot.
        $store->applyAdmissionOutcome(S::outcome(AdmissionOutcomeKindEnum::SUCCESS, $counter('p-0')), self::NOW);
        $store->applyAdmissionOutcome(S::outcome(AdmissionOutcomeKindEnum::SUCCESS, $counter('p-1')), self::NOW);
        self::assertTrue($this->admitted($store, S::request($counter('p-new-1'))));
        self::assertTrue($this->admitted($store, S::request($counter('p-new-2'))));
        self::assertFalse($this->admitted($store, S::request($counter('p-new-3'))));
    }

    public function testRefundNeverGoesBelowZero(): void
    {
        $store = $this->newStore();
        $counter = static fn(string $id) => S::counter('p_acct', 'c:floor', 2, 1200, null, $id);
        $store->applyAdmissionOutcome(S::outcome(AdmissionOutcomeKindEnum::SUCCESS, $counter('p-0')), self::NOW);
        self::assertTrue($this->admitted($store, S::request($counter('p-1'))));
        self::assertTrue($this->admitted($store, S::request($counter('p-2'))));
        self::assertFalse($this->admitted($store, S::request($counter('p-3'))));
    }

    public function testReservationIsAllOrNothingAcrossItsScopes(): void
    {
        $store = $this->newStore();
        self::assertTrue($this->admitted($store, S::request(S::counter('a', 'c:a', 5, 1200, null, 'm-a-1'), S::counter('b', 'c:b', 1, 1200, null, 'm-b-1'))));
        $refused = $store->reserveAdmission(S::request(S::counter('a', 'c:a', 5, 1200, null, 'm-a-2'), S::counter('b', 'c:b', 1, 1200, null, 'm-b-2')), self::NOW);
        self::assertFalse($refused->admitted);
        self::assertSame('b', $refused->refusedScope);
        // 'a' holds 1, not 2: the refused request wrote nothing to it.
        self::assertTrue($this->admitted($store, S::request(S::counter('a', 'c:a', 2, 1200, null, 'm-a-3'))));
        self::assertFalse($this->admitted($store, S::request(S::counter('a', 'c:a', 2, 1200, null, 'm-a-4'))));
    }

    public function testBucketAndDeviceMemberAreNotWrittenWhenALaterScopeRefuses(): void
    {
        $store = $this->newStore();
        self::assertTrue($this->admitted($store, S::request(S::counter('full', 'c:full', 1, 1200, null, 'm-full-1'))));
        $request = static fn(string $id) => S::request(
            S::bucket('acct_tb', 'b:aon', 1, 1800),
            S::device('np', 'd:aon', 1, 'dev-1'),
            S::counter('full', 'c:full', 1, 1200, null, $id),
        );
        $refused = $store->reserveAdmission($request('m-full-2'), self::NOW);
        self::assertFalse($refused->admitted);
        self::assertSame('full', $refused->refusedScope);
        // The bucket kept its credit and the device set stayed empty.
        self::assertTrue($this->admitted($store, S::request(S::bucket('acct_tb', 'b:aon', 1, 1800))));
        self::assertTrue($this->admitted($store, S::request(S::device('np', 'd:aon', 1, 'dev-2'))));
    }

    public function testFirstRefusingScopeInRequestOrderIsNamed(): void
    {
        $store = $this->newStore();
        self::assertTrue($this->admitted($store, S::request(S::counter('x', 'c:x', 1, 1200, null, 'm-x-1'), S::counter('y', 'c:y', 1, 1200, null, 'm-y-1'))));
        $refused = $store->reserveAdmission(S::request(S::counter('y', 'c:y', 1, 1200, null, 'm-y-2'), S::counter('x', 'c:x', 1, 1200, null, 'm-x-2')), self::NOW);
        self::assertSame('y', $refused->refusedScope);
    }

    public function testPermitLifecycleReportsEveryClaimReason(): void
    {
        $store = $this->newStore();
        $claim = static fn(AdmissionPermitStoreInterface $s, string $id, AdmissionOutcomeKindEnum $o, int $now, string $subject = 'acctT'): AdmissionPermitClaimEnum
            => $s->claimAdmissionPermit($id, 'U', $subject, 'login', $o, $now);
        $issue = fn(string $id) => self::assertTrue($this->admitted($store, S::withPermit(S::permit($id, self::NOW + 30), S::counter('src', 'c:permit', 100))));

        $issue('p-ok');
        self::assertSame(AdmissionPermitClaimEnum::ACCEPTED, $claim($store, 'p-ok', AdmissionOutcomeKindEnum::FAILURE, self::NOW + 5));
        self::assertSame(AdmissionPermitClaimEnum::DUPLICATE, $claim($store, 'p-ok', AdmissionOutcomeKindEnum::FAILURE, self::NOW + 6));
        self::assertSame(AdmissionPermitClaimEnum::CONFLICT, $claim($store, 'p-ok', AdmissionOutcomeKindEnum::SUCCESS, self::NOW + 7));

        $issue('p-wrong');
        self::assertSame(AdmissionPermitClaimEnum::REJECTED, $claim($store, 'p-wrong', AdmissionOutcomeKindEnum::FAILURE, self::NOW + 5, 'acctOther'));
        self::assertSame(AdmissionPermitClaimEnum::ACCEPTED, $claim($store, 'p-wrong', AdmissionOutcomeKindEnum::FAILURE, self::NOW + 6));

        $issue('p-late');
        self::assertSame(AdmissionPermitClaimEnum::LATE, $claim($store, 'p-late', AdmissionOutcomeKindEnum::FAILURE, self::NOW + 30));
        self::assertSame(AdmissionPermitClaimEnum::LATE, $claim($store, 'p-late', AdmissionOutcomeKindEnum::FAILURE, self::NOW + 629));
        self::assertSame(AdmissionPermitClaimEnum::UNKNOWN, $claim($store, 'p-late', AdmissionOutcomeKindEnum::FAILURE, self::NOW + 630));

        self::assertSame(AdmissionPermitClaimEnum::UNKNOWN, $claim($store, 'p-never', AdmissionOutcomeKindEnum::FAILURE, self::NOW));
    }

    public function testExistingPermitIdIsRefusedAndTheRecordIsUnchanged(): void
    {
        $store = $this->newStore();
        self::assertTrue($this->admitted($store, S::withPermit(S::permit('p-1', self::NOW + 30), S::counter('src', 'c:pe', 100))));
        $again = $store->reserveAdmission(S::withPermit(S::permit('p-1', self::NOW + 500), S::counter('src', 'c:pe', 100)), self::NOW + 1);
        self::assertFalse($again->admitted);
        self::assertSame('permit_exists', $again->refusedScope);
        // The original deadline stands: a claim after it is late, not accepted.
        self::assertSame(AdmissionPermitClaimEnum::LATE, $store->claimAdmissionPermit('p-1', 'U', 'acctT', 'login', AdmissionOutcomeKindEnum::FAILURE, self::NOW + 40));
        // The refused re-issue wrote nothing: the counter holds 1.
        self::assertTrue($this->admitted($store, S::request(S::counter('src', 'c:pe', 2, 1200, null, 'm-pe-1'))));
        self::assertFalse($this->admitted($store, S::request(S::counter('src', 'c:pe', 2, 1200, null, 'm-pe-2'))));
    }

    public function testRefusedReservationIssuesNoPermit(): void
    {
        $store = $this->newStore();
        self::assertTrue($this->admitted($store, S::request(S::counter('src', 'c:np', 1, 1200, null, 'm-np-1'))));
        $refused = $store->reserveAdmission(S::withPermit(S::permit('p-none', self::NOW + 30), S::counter('src', 'c:np', 1)), self::NOW);
        self::assertFalse($refused->admitted);
        self::assertSame(AdmissionPermitClaimEnum::UNKNOWN, $store->claimAdmissionPermit('p-none', 'U', 'acctT', 'login', AdmissionOutcomeKindEnum::FAILURE, self::NOW + 1));
    }

    public function testCounterAdmissionWithoutPermitOrMemberThrowsAndWritesNothing(): void
    {
        $store = $this->newStore();
        $this->expectException(RateLimiterException::class);
        $this->expectExceptionMessage('A counter admission scope requires a member.');
        $store->reserveAdmission(S::request(S::counter('src', 'c:no-member', 5)), self::NOW);
    }

    public function testAdmissionFenceReadsCurrentElsePreviousElseZeroAndBumpWritesCurrentOnly(): void
    {
        $store = $this->newStore();
        self::assertSame(0, $store->readAdmissionFence('f:group', null));
        self::assertSame(1, $store->bumpAdmissionFence('f:group', null));
        self::assertSame(1, $store->readAdmissionFence('f:group', null));
        self::assertSame(2, $store->bumpAdmissionFence('f:group', null));

        // After an outer rotation the new current fence key is absent: the read falls back to the previous one.
        self::assertSame(2, $store->readAdmissionFence('f:new', 'f:group'));
        self::assertSame(3, $store->bumpAdmissionFence('f:new', 'f:group'));
        self::assertSame(3, $store->readAdmissionFence('f:new', 'f:group'));
        // The previous key is never written.
        self::assertSame(2, $store->readAdmissionFence('f:group', null));
    }

    public function testBindingEpochIsSingleDurableCounterSeparateFromFenceNamespace(): void
    {
        $store = $this->newStore();
        self::assertSame(0, $store->readBindingEpoch('same-key'));
        self::assertSame(1, $store->bumpBindingEpoch('same-key'));
        self::assertSame(1, $store->readBindingEpoch('same-key'));
        self::assertSame(2, $store->bumpBindingEpoch('same-key'));
        self::assertSame(2, $store->readBindingEpoch('same-key'));

        // A2 separation: bumping the epoch at 'same-key' does not affect the fence at 'same-key' and vice versa.
        self::assertSame(0, $store->readAdmissionFence('same-key', null));
        self::assertSame(1, $store->bumpAdmissionFence('same-key', null));
        self::assertSame(2, $store->readBindingEpoch('same-key'));
    }

    public function testConflictingCurrentAndPreviousRolesAreRejectedOnReservationWhileValidPositivesAndOutcomesRemainAllowed(): void
    {
        $store = $this->newStore();

        $counterA = S::counter('a', 'c:A', 1, 600, 'c:B', 'm1');
        $counterB = S::counter('b', 'c:B', 1, 600, null, 'm2');
        foreach ([[$counterA, $counterB], [$counterB, $counterA]] as $pair) {
            try {
                $store->reserveAdmission(S::request(...$pair), self::NOW);
                self::fail('Expected RateLimiterException for overlapping COUNTER Current/Previous roles.');
            } catch (RateLimiterException) {
            }
        }

        $deviceA = S::device('da', 'd:A', 2, 'dev-1', 600, 'd:B', 'dev-1');
        $deviceB = S::device('db', 'd:B', 2, 'dev-2', 600);
        foreach ([[$deviceA, $deviceB], [$deviceB, $deviceA]] as $pair) {
            try {
                $store->reserveAdmission(S::request(...$pair), self::NOW);
                self::fail('Expected RateLimiterException for overlapping DEVICE_MEMBER Current/Previous roles.');
            } catch (RateLimiterException) {
            }
        }

        // Valid positives: self-alias, shared read-only Previous, distinct scope families.
        self::assertTrue($this->admitted($store, S::request(S::counter('sa', 'c:self', 2, 600, 'c:self', 'm-sa'))));
        self::assertTrue($this->admitted($store, S::request(
            S::counter('sp1', 'c:sp1', 2, 600, 'c:shared', 'm-sp1'),
            S::counter('sp2', 'c:sp2', 2, 600, 'c:shared', 'm-sp2'),
        )));
        self::assertTrue($this->admitted($store, S::request(
            S::counter('dc', 'same:family', 2, 600, null, 'm-dc'),
            S::device('dd', 'd:other', 2, 'dev-x', 600, 'same:family', 'dev-x'),
        )));

        // Outcome settlement is not restricted by the reservation-only Current/Previous overlap check (DEC-049).
        $prevPending = S::counter('ppend_prev', 'c:prev-pend', 1, 600, null, 'm-prev');
        $curPending = S::counter('ppend_cur', 'c:cur-pend', 1, 600, 'c:prev-pend', 'm-cur');
        self::assertTrue($this->admitted($store, S::request($prevPending)));
        $store->applyAdmissionOutcome(S::outcome(AdmissionOutcomeKindEnum::SUCCESS, $curPending, $prevPending), self::NOW);
        self::assertTrue($this->admitted($store, S::request(S::counter('ppend_prev', 'c:prev-pend', 1, 600, null, 'm-after'))));
    }
}
