<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Tests\Unit\Admission;

use Maatify\RateLimiter\DTO\AdmissionPermitDTO;
use Maatify\RateLimiter\DTO\AdmissionReservationRequestDTO;
use Maatify\RateLimiter\DTO\AdmissionScopeDTO;
use Maatify\RateLimiter\DTO\AdmissionSharedConfigDTO;
use Maatify\RateLimiter\Enum\AdmissionScopeKindEnum;
use Maatify\RateLimiter\Exception\AdmissionConfigurationException;
use Maatify\RateLimiter\Exception\BackendFailureException;
use Maatify\RateLimiter\Exception\RateLimiterException;
use Maatify\RateLimiter\Repository\Redis\CallableRedisCommandExecutor;
use Maatify\RateLimiter\Repository\Redis\RedisFullCapabilityStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

final class Group3AdmissionAndIdentityTest extends TestCase
{
    /** @return iterable<string, array{mixed, bool, bool}> */
    public static function malformedReservationReplies(): iterable
    {
        yield 'verdict 2 with non-zero fields' => [[2, 99, -1], true, true];
        yield 'verdict 2 without carried config' => [[2, 0, 0], true, false];
        yield 'verdict 2 with non-zero scope index' => [[2, 1, 0], true, true];
        yield 'verdict 2 with non-zero retry' => [[2, 0, 1], true, true];
        yield 'admitted with non-zero scope index' => [[1, 1, 0], true, false];
        yield 'admitted with non-zero retry' => [[1, 0, 1], true, false];
        yield 'permit_exists with positive retry' => [[0, 0, 10], true, false];
        yield 'permit_exists without permit' => [[0, 0, 0], false, false];
        yield 'gate refusal with zero retry' => [[0, 1, 0], true, false];
        yield 'gate refusal with negative retry' => [[0, 1, -1], true, false];
        yield 'gate refusal scope index out of bounds' => [[0, 2, 5], true, false];
        yield 'gate refusal negative scope index' => [[0, -1, 5], true, false];
        yield 'unknown verdict' => [[3, 0, 0], true, false];
        yield 'associative tuple' => [['v' => 1, 'i' => 0, 'r' => 0], true, false];
        yield 'non-zero-indexed list' => [[1 => 1, 2 => 0, 3 => 0], true, false];
        yield 'wrong arity' => [[1, 0], true, false];
        yield 'float element in tuple' => [[1.0, 0, 0], true, false];
    }

    #[DataProvider('malformedReservationReplies')]
    #[Group('php32')]
    public function testD46ReserveAdmissionRejectsMalformedReplyDiscriminants(mixed $reply, bool $withPermit, bool $withConfig): void
    {
        $store = new RedisFullCapabilityStore(
            new CallableRedisCommandExecutor(static fn(array $command): mixed => $reply),
            'd46-test',
        );
        $scope = new AdmissionScopeDTO('s1', AdmissionScopeKindEnum::COUNTER, 'key-1', 5, 60, member: 'm1');
        $permit = $withPermit ? new AdmissionPermitDTO('p1', 'U', 'sub', 'op', 1_700_000_030, 600) : null;
        $config = $withConfig ? new AdmissionSharedConfigDTO('ppend', '2') : null;

        try {
            $store->reserveAdmission(new AdmissionReservationRequestDTO('login', [$scope], $permit, $config), 1_700_000_000);
            self::fail('Expected RateLimiterException for malformed admission reservation reply.');
        } catch (\Throwable $e) {
            self::assertSame(RateLimiterException::class, $e::class);
            self::assertNotInstanceOf(AdmissionConfigurationException::class, $e);
            self::assertNotInstanceOf(BackendFailureException::class, $e);
            self::assertStringContainsString('Malformed admission reservation', $e->getMessage());
        }
    }

    #[Group('php32')]
    public function testD46ReserveAdmissionAcceptsNormalFourReplyShapesAcrossIntAndStringReplies(): void
    {
        $scope = new AdmissionScopeDTO('s1', AdmissionScopeKindEnum::COUNTER, 'key-1', 5, 60, member: 'm1');
        $permit = new AdmissionPermitDTO('p1', 'U', 'sub', 'op', 1_700_000_030, 600);
        $config = new AdmissionSharedConfigDTO('ppend', '2');

        // 1. Admitted: [1, 0, 0] and ['1', '0', '0']
        foreach ([[1, 0, 0], ['1', '0', '0']] as $reply) {
            $store = new RedisFullCapabilityStore(new CallableRedisCommandExecutor(static fn(array $command): mixed => $reply), 'd46-ok');
            $result = $store->reserveAdmission(new AdmissionReservationRequestDTO('login', [$scope], $permit, $config), 1_700_000_000);
            self::assertTrue($result->admitted);
            self::assertNull($result->refusedScope);
            self::assertSame(0, $result->retryAfterSeconds);
        }

        // 2. Permit exists: [0, 0, 0] and ['0', '0', '0'] with permit
        foreach ([[0, 0, 0], ['0', '0', '0']] as $reply) {
            $store = new RedisFullCapabilityStore(new CallableRedisCommandExecutor(static fn(array $command): mixed => $reply), 'd46-pe');
            $result = $store->reserveAdmission(new AdmissionReservationRequestDTO('login', [$scope], $permit), 1_700_000_000);
            self::assertFalse($result->admitted);
            self::assertSame('permit_exists', $result->refusedScope);
            self::assertSame(0, $result->retryAfterSeconds);
        }

        // 3. Scope refusal: [0, 1, 5] and ['0', '1', '5']
        foreach ([[0, 1, 5], ['0', '1', '5']] as $reply) {
            $store = new RedisFullCapabilityStore(new CallableRedisCommandExecutor(static fn(array $command): mixed => $reply), 'd46-ref');
            $result = $store->reserveAdmission(new AdmissionReservationRequestDTO('login', [$scope], $permit), 1_700_000_000);
            self::assertFalse($result->admitted);
            self::assertSame('s1', $result->refusedScope);
            self::assertSame(5, $result->retryAfterSeconds);
        }

        // 4. Legitimate carried config mismatch: [2, 0, 0] and ['2', '0', '0'] with carried config -> AdmissionConfigurationException
        foreach ([[2, 0, 0], ['2', '0', '0']] as $reply) {
            $store = new RedisFullCapabilityStore(new CallableRedisCommandExecutor(static fn(array $command): mixed => $reply), 'd46-cfg');
            try {
                $store->reserveAdmission(new AdmissionReservationRequestDTO('login', [$scope], $permit, $config), 1_700_000_000);
                self::fail('Expected AdmissionConfigurationException for valid carried config mismatch.');
            } catch (AdmissionConfigurationException $e) {
                self::assertStringContainsString('differs from the one registered', $e->getMessage());
            }
        }

        // 5. BackendFailureException propagates unchanged (not wrapped as malformed reply).
        $failingStore = new RedisFullCapabilityStore(
            new CallableRedisCommandExecutor(static function (array $command): never {
                throw new BackendFailureException('redis unreachable');
            }),
            'd46-bf',
        );
        $this->expectException(BackendFailureException::class);
        $failingStore->reserveAdmission(new AdmissionReservationRequestDTO('login', [$scope], $permit), 1_700_000_000);
    }

    #[Group('php32')]
    public function testD46ReserveAdmissionEnforcesGateRefusalRetryUpperBoundAcross32And64BitBoundaries(): void
    {
        $now = 1_700_000_000;
        $scope = new AdmissionScopeDTO('s1', AdmissionScopeKindEnum::COUNTER, 'key-1', 5, 60, member: 'm1');
        $request = new AdmissionReservationRequestDTO('login', [$scope]);
        $maxValid = PHP_INT_SIZE < 8 ? PHP_INT_MAX : (9_007_199_254_740_991 - $now);

        // Valid positive waits: small, just inside, and at exact legal upper bound (both int and canonical decimal string).
        foreach ([1, '1', 5, '5', $maxValid - 1, (string) ($maxValid - 1), $maxValid, (string) $maxValid] as $retry) {
            $store = new RedisFullCapabilityStore(
                new CallableRedisCommandExecutor(static fn(array $command): mixed => [0, 1, $retry]),
                'd46-retry-ok',
            );
            $result = $store->reserveAdmission($request, $now);
            self::assertFalse($result->admitted);
            self::assertSame('s1', $result->refusedScope);
            self::assertSame((int) $retry, $result->retryAfterSeconds);
        }

        // Invalid waits above EXACT - now (or above native 32-bit int ceiling) must be rejected as malformed.
        $invalidRetries = ['9007197554740992', '9007199254740992'];
        if (PHP_INT_SIZE < 8) {
            $invalidRetries[] = '2147483648';
        } else {
            $invalidRetries[] = 9_007_197_554_740_992;
            $invalidRetries[] = 9_007_199_254_740_992;
        }
        foreach ($invalidRetries as $badRetry) {
            $store = new RedisFullCapabilityStore(
                new CallableRedisCommandExecutor(static fn(array $command): mixed => [0, 1, $badRetry]),
                'd46-retry-bad',
            );
            try {
                $store->reserveAdmission($request, $now);
                self::fail('Expected RateLimiterException for gate-refusal retry exceeding representable bound.');
            } catch (\Throwable $e) {
                self::assertSame(RateLimiterException::class, $e::class);
                self::assertNotInstanceOf(AdmissionConfigurationException::class, $e);
                self::assertNotInstanceOf(BackendFailureException::class, $e);
                self::assertStringContainsString('Malformed admission reservation', $e->getMessage());
            }
        }
    }

    #[Group('php32')]
    public function testD46MonotonicCounterRejectsReplyAboveLuaExactCeiling(): void
    {
        if (PHP_INT_SIZE < 8) {
            self::markTestSkipped('64-bit integer ceiling test.');
        }
        $store = new RedisFullCapabilityStore(
            new CallableRedisCommandExecutor(static fn(array $command): mixed => 9_007_199_254_740_992),
            'd46-epoch',
        );

        $this->expectException(RateLimiterException::class);
        $store->readBindingEpoch('acct-1');
    }

    #[Group('php32')]
    public function testD46MonotonicCounterReadAndBumpRangeControlsAcross32And64BitBoundaries(): void
    {
        $nativeMax = PHP_INT_SIZE < 8 ? PHP_INT_MAX : 9_007_199_254_740_991;

        // Valid read replies: 0, '0', 1, '1', nativeMax, (string) nativeMax
        foreach ([0, '0', 1, '1', $nativeMax, (string) $nativeMax] as $reply) {
            $store = new RedisFullCapabilityStore(new CallableRedisCommandExecutor(static fn(array $command): mixed => $reply), 'd46-mc-ok');
            self::assertSame((int) $reply, $store->readBindingEpoch('acct-1'));
            self::assertSame((int) $reply, $store->readAdmissionFence('fence-1', null));
        }

        // Valid bump replies: 1, '1', nativeMax, (string) nativeMax
        foreach ([1, '1', $nativeMax, (string) $nativeMax] as $reply) {
            $store = new RedisFullCapabilityStore(new CallableRedisCommandExecutor(static fn(array $command): mixed => $reply), 'd46-mc-bump-ok');
            self::assertSame((int) $reply, $store->bumpBindingEpoch('acct-1'));
            self::assertSame((int) $reply, $store->bumpAdmissionFence('fence-1', null));
        }

        // Invalid read replies (32/64-bit safe string overflow + negative + float + non-canonical)
        $invalidReadReplies = [-1, '-1', '9007199254740992', '01', 1.0];
        if (PHP_INT_SIZE < 8) {
            $invalidReadReplies[] = '2147483648';
        } else {
            $invalidReadReplies[] = 9_007_199_254_740_992;
        }
        foreach ($invalidReadReplies as $reply) {
            $store = new RedisFullCapabilityStore(new CallableRedisCommandExecutor(static fn(array $command): mixed => $reply), 'd46-mc-bad-read');
            try {
                $store->readBindingEpoch('acct-1');
                self::fail('Expected RateLimiterException for malformed readBindingEpoch reply.');
            } catch (RateLimiterException $e) {
                self::assertSame(RateLimiterException::class, $e::class);
                self::assertStringContainsString('Malformed admission epoch response', $e->getMessage());
            }
            try {
                $store->readAdmissionFence('fence-1', null);
                self::fail('Expected RateLimiterException for malformed readAdmissionFence reply.');
            } catch (RateLimiterException $e) {
                self::assertSame(RateLimiterException::class, $e::class);
                self::assertStringContainsString('Malformed admission fence response', $e->getMessage());
            }
        }

        // Invalid bump replies include 0 / '0' in addition to all invalid read replies.
        foreach (array_merge([0, '0'], $invalidReadReplies) as $reply) {
            $store = new RedisFullCapabilityStore(new CallableRedisCommandExecutor(static fn(array $command): mixed => $reply), 'd46-mc-bad-bump');
            try {
                $store->bumpBindingEpoch('acct-1');
                self::fail('Expected RateLimiterException for malformed bumpBindingEpoch reply.');
            } catch (RateLimiterException $e) {
                self::assertSame(RateLimiterException::class, $e::class);
                self::assertStringContainsString('Malformed admission epoch response', $e->getMessage());
            }
            try {
                $store->bumpAdmissionFence('fence-1', null);
                self::fail('Expected RateLimiterException for malformed bumpAdmissionFence reply.');
            } catch (RateLimiterException $e) {
                self::assertSame(RateLimiterException::class, $e::class);
                self::assertStringContainsString('Malformed admission fence response', $e->getMessage());
            }
        }
    }

    public function testD74OverlappingCurrentAndPreviousScopeRolesAreRejectedBeforeDispatch(): void
    {
        /** @var \ArrayObject<int, string> $dispatched */
        $dispatched = new \ArrayObject();
        $store = new RedisFullCapabilityStore(
            new CallableRedisCommandExecutor(function (array $command) use ($dispatched): mixed {
                $dispatched->append((string) $command[0]);

                return [1, 0, 0];
            }),
            'd74-test',
        );

        $counterA = new AdmissionScopeDTO('a', AdmissionScopeKindEnum::COUNTER, 'A', 1, 600, previousKey: 'B', member: 'm1');
        $counterB = new AdmissionScopeDTO('b', AdmissionScopeKindEnum::COUNTER, 'B', 1, 600, member: 'm2');

        foreach ([[$counterA, $counterB], [$counterB, $counterA]] as $pair) {
            try {
                $store->reserveAdmission(new AdmissionReservationRequestDTO('g', $pair), 1000);
                self::fail('Expected RateLimiterException for overlapping COUNTER Current/Previous scope roles.');
            } catch (RateLimiterException) {
                self::assertCount(0, $dispatched);
            }
        }

        // DEVICE_MEMBER also supports previousKey and must reject overlapping Current/Previous in both orders.
        $deviceA = new AdmissionScopeDTO('da', AdmissionScopeKindEnum::DEVICE_MEMBER, 'DA', 2, 600, previousKey: 'DB', member: 'dev-1', previousMember: 'dev-1');
        $deviceB = new AdmissionScopeDTO('db', AdmissionScopeKindEnum::DEVICE_MEMBER, 'DB', 2, 600, member: 'dev-2');

        foreach ([[$deviceA, $deviceB], [$deviceB, $deviceA]] as $pair) {
            try {
                $store->reserveAdmission(new AdmissionReservationRequestDTO('g', $pair), 1000);
                self::fail('Expected RateLimiterException for overlapping DEVICE_MEMBER Current/Previous scope roles.');
            } catch (RateLimiterException) {
                self::assertCount(0, $dispatched);
            }
        }

        // Valid positives: self-alias, shared read-only Previous, distinct families (COUNTER vs DEVICE_MEMBER)
        $selfAlias = new AdmissionScopeDTO('sa', AdmissionScopeKindEnum::COUNTER, 'S', 2, 600, previousKey: 'S', member: 'm1');
        self::assertTrue($store->reserveAdmission(new AdmissionReservationRequestDTO('g', [$selfAlias]), 1000)->admitted);

        $sharedPrev1 = new AdmissionScopeDTO('sp1', AdmissionScopeKindEnum::COUNTER, 'C1', 2, 600, previousKey: 'SHARED_P', member: 'm1');
        $sharedPrev2 = new AdmissionScopeDTO('sp2', AdmissionScopeKindEnum::COUNTER, 'C2', 2, 600, previousKey: 'SHARED_P', member: 'm2');
        self::assertTrue($store->reserveAdmission(new AdmissionReservationRequestDTO('g', [$sharedPrev1, $sharedPrev2]), 1000)->admitted);

        $distinctCounter = new AdmissionScopeDTO('dc', AdmissionScopeKindEnum::COUNTER, 'X', 2, 600, member: 'm1');
        $distinctDevice = new AdmissionScopeDTO('dd', AdmissionScopeKindEnum::DEVICE_MEMBER, 'Y', 2, 600, previousKey: 'X', member: 'dev-1', previousMember: 'dev-1');
        self::assertTrue($store->reserveAdmission(new AdmissionReservationRequestDTO('g', [$distinctCounter, $distinctDevice]), 1000)->admitted);
        self::assertCount(3, $dispatched);
    }
}
