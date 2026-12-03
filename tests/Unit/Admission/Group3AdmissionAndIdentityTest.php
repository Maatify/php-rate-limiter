<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Tests\Unit\Admission;

use Maatify\RateLimiter\DTO\AdmissionCredentialDTO;
use Maatify\RateLimiter\DTO\AdmissionPermitDTO;
use Maatify\RateLimiter\DTO\AdmissionReservationRequestDTO;
use Maatify\RateLimiter\DTO\AdmissionScopeDTO;
use Maatify\RateLimiter\DTO\AdmissionSharedConfigDTO;
use Maatify\RateLimiter\DTO\RateLimitContextDTO;
use Maatify\RateLimiter\Enum\AdmissionCredentialVerdictEnum;
use Maatify\RateLimiter\Enum\AdmissionScopeKindEnum;
use Maatify\RateLimiter\Exception\AdmissionConfigurationException;
use Maatify\RateLimiter\Exception\RateLimiterException;
use Maatify\RateLimiter\Repository\Redis\CallableRedisCommandExecutor;
use Maatify\RateLimiter\Repository\Redis\RedisFullCapabilityStore;
use Maatify\RateLimiter\Service\AdmissionCredentialCodec;
use Maatify\RateLimiter\Service\AdmissionKeyDeriver;
use Maatify\RateLimiter\Service\AdmissionRuntime;
use Maatify\RateLimiter\Service\DeviceIdentityResolver;
use Maatify\RateLimiter\Service\FingerprintHasher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class Group3AdmissionAndIdentityTest extends TestCase
{
    /** @return iterable<string, array{mixed, bool, bool}> */
    public static function malformedReservationReplies(): iterable
    {
        yield 'verdict 2 with non-zero fields' => [[2, 99, -1], true, true];
        yield 'verdict 2 without carried config' => [[2, 0, 0], true, false];
        yield 'permit_exists with positive retry' => [[0, 0, 10], true, false];
        yield 'permit_exists without permit' => [[0, 0, 0], false, false];
        yield 'gate refusal with zero retry' => [[0, 1, 0], true, false];
        yield 'associative tuple' => [['v' => 1, 'i' => 0, 'r' => 0], true, false];
    }

    #[DataProvider('malformedReservationReplies')]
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
        }
    }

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

    public function testD50DecodeTokenEnforcesLocked32HexIdAndLaneProofRefGrammar(): void
    {
        $codec = new AdmissionCredentialCodec(str_repeat('b', 32), 'test', 'trust-d50', str_repeat('s', 32));
        $runtime = (new \ReflectionClass(AdmissionRuntime::class))->newInstanceWithoutConstructor();
        $prop = new \ReflectionProperty(AdmissionRuntime::class, 'codec');
        $prop->setValue($runtime, $codec);
        $decode = new \ReflectionMethod(AdmissionRuntime::class, 'decodeToken');

        $ctx = str_repeat('a', 64);
        $validId = str_repeat('b', 32);
        $validJ = str_repeat('c', 32);

        $sign = static fn(array $payload): string => $codec->signPermitToken(json_encode($payload, JSON_THROW_ON_ERROR));

        // Valid U lane (j=null) and P lane (j=32-hex)
        self::assertNotNull($decode->invoke($runtime, $sign(['v' => 2, 'id' => $validId, 'lane' => 'U', 't0' => 100, 'j' => null, 'ctx' => $ctx])));
        self::assertNotNull($decode->invoke($runtime, $sign(['v' => 2, 'id' => $validId, 'lane' => 'P', 't0' => 100, 'j' => $validJ, 'ctx' => $ctx])));

        // Malformed id (not 32 lowercase hex)
        self::assertNull($decode->invoke($runtime, $sign(['v' => 2, 'id' => 'not-32-hex', 'lane' => 'U', 't0' => 100, 'j' => null, 'ctx' => $ctx])));
        self::assertNull($decode->invoke($runtime, $sign(['v' => 2, 'id' => strtoupper($validId), 'lane' => 'U', 't0' => 100, 'j' => null, 'ctx' => $ctx])));

        // Malformed j (not 32 lowercase hex, or wrong lane presence)
        self::assertNull($decode->invoke($runtime, $sign(['v' => 2, 'id' => $validId, 'lane' => 'P', 't0' => 100, 'j' => 'bad-proof-ref', 'ctx' => $ctx])));
        self::assertNull($decode->invoke($runtime, $sign(['v' => 2, 'id' => $validId, 'lane' => 'P', 't0' => 100, 'j' => null, 'ctx' => $ctx])));
        self::assertNull($decode->invoke($runtime, $sign(['v' => 2, 'id' => $validId, 'lane' => 'U', 't0' => 100, 'j' => $validJ, 'ctx' => $ctx])));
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

        $scope1 = new AdmissionScopeDTO('a', AdmissionScopeKindEnum::COUNTER, 'A', 1, 600, previousKey: 'B', member: 'm1');
        $scope2 = new AdmissionScopeDTO('b', AdmissionScopeKindEnum::COUNTER, 'B', 1, 600, member: 'm2');

        try {
            $store->reserveAdmission(new AdmissionReservationRequestDTO('g', [$scope1, $scope2]), 1000);
            self::fail('Expected RateLimiterException for overlapping Current/Previous scope roles.');
        } catch (RateLimiterException) {
            self::assertCount(0, $dispatched);
        }

        // Reverse order must also be rejected.
        try {
            $store->reserveAdmission(new AdmissionReservationRequestDTO('g', [$scope2, $scope1]), 1000);
            self::fail('Expected RateLimiterException for overlapping Current/Previous scope roles in reverse order.');
        } catch (RateLimiterException) {
            self::assertCount(0, $dispatched);
        }
    }

    public function testD75LeadingNulMapKeysAreCanonicallySerializedWithoutNativeError(): void
    {
        $resolver = new DeviceIdentityResolver(new FingerprintHasher('fp-secret-d75'));
        $topLevel = $resolver->resolve(new RateLimitContextDTO(
            ip: '203.0.113.10',
            ua: 'Agent/1.0',
            clientFingerprint: ["\0hint" => 'x', 'a' => 1],
        ));
        $reordered = $resolver->resolve(new RateLimitContextDTO(
            ip: '203.0.113.10',
            ua: 'Agent/1.0',
            clientFingerprint: ['a' => 1, "\0hint" => 'x'],
        ));
        self::assertNotNull($topLevel->fingerprintHash);
        self::assertSame($topLevel->fingerprintHash, $reordered->fingerprintHash);

        $nested = $resolver->resolve(new RateLimitContextDTO(
            ip: '203.0.113.10',
            ua: 'Agent/1.0',
            clientFingerprint: ['signals' => ["\0hint" => 'x']],
        ));
        self::assertNotNull($nested->fingerprintHash);
    }

    public function testD76CredentialVerifierRejectsNegativeCallerTimeAndAcceptsZero(): void
    {
        $codec = new AdmissionCredentialCodec(str_repeat('b', 32), 'test', 'trust-d76', str_repeat('s', 32));
        $token = $codec->encode(new AdmissionCredentialDTO('a', 's', ['login'], 'i', 'j', 1, 0, 0, 'k1'));

        self::assertSame(AdmissionCredentialVerdictEnum::VALID, $codec->verify($token, 'a', 's', 'login', 'i', 0, 0)->verdict);
        self::assertSame(AdmissionCredentialVerdictEnum::EXPIRED, $codec->verify($token, 'a', 's', 'login', 'i', 1, 0)->verdict);

        $this->expectException(RateLimiterException::class);
        $codec->verify($token, 'a', 's', 'login', 'i', -1, 0);
    }
}
