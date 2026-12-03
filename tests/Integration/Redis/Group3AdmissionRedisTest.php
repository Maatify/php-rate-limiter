<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Tests\Integration\Redis;

use Maatify\RateLimiter\DTO\AdmissionPermitDTO;
use Maatify\RateLimiter\DTO\AdmissionReservationRequestDTO;
use Maatify\RateLimiter\DTO\AdmissionScopeDTO;
use Maatify\RateLimiter\DTO\AdmissionSharedConfigDTO;
use Maatify\RateLimiter\Enum\AdmissionOutcomeKindEnum;
use Maatify\RateLimiter\Enum\AdmissionScopeKindEnum;
use Maatify\RateLimiter\Exception\AdmissionConfigurationException;
use Maatify\RateLimiter\Exception\RateLimiterException;
use Maatify\RateLimiter\Repository\Redis\RedisAdmissionOperations;
use Maatify\RateLimiter\Repository\Redis\RedisFullCapabilityStore;
use Maatify\RateLimiter\Tests\Support\Redis\RespRedisCommandExecutor;
use PHPUnit\Framework\TestCase;

final class Group3AdmissionRedisTest extends TestCase
{
    private const NOW = 1_800_000_000;
    private const NAMESPACE = 'u5-g3';

    private RespRedisCommandExecutor $executor;
    private RedisFullCapabilityStore $store;
    private RedisAdmissionOperations $ops;

    protected function setUp(): void
    {
        $host = getenv('REDIS_INTEGRATION_HOST');
        $port = getenv('REDIS_INTEGRATION_PORT');
        if ($host === false || $port === false) {
            self::markTestSkipped('Real Redis integration orchestration is required for this suite.');
        }
        $this->executor = new RespRedisCommandExecutor($host, (int) $port);
        $this->executor->execute(['FLUSHDB']);
        $this->store = new RedisFullCapabilityStore($this->executor, self::NAMESPACE);
        $this->ops = new RedisAdmissionOperations($this->executor, self::NAMESPACE);
    }

    public function testD45ReadPermitRejectsBlankBindingFieldAndUnrepresentableDeadlinePlusGrace(): void
    {
        $permitKey = $this->ops->permitKey('d45-blank');
        $this->executor->execute([
            'HSET',
            $permitKey,
            'state',
            'ISSUED',
            'lane',
            '   ',
            'subject',
            'acctT',
            'operation',
            'login',
            'deadline',
            (string) (self::NOW + 30),
            'grace',
            '600',
        ]);
        $this->executor->execute(['EXPIRE', $permitKey, '630']);

        try {
            $this->store->claimAdmissionPermit('d45-blank', 'U', 'acctT', 'login', AdmissionOutcomeKindEnum::FAILURE, self::NOW);
            self::fail('Expected RateLimiterException for blank persisted lane.');
        } catch (RateLimiterException $e) {
            self::assertStringContainsString('malformed', strtolower($e->getMessage()));
        }

        // Combined deadline + grace > 2^53 - 1
        $overflowKey = $this->ops->permitKey('d45-sum');
        $this->executor->execute([
            'HSET',
            $overflowKey,
            'state',
            'ISSUED',
            'lane',
            'U',
            'subject',
            'acctT',
            'operation',
            'login',
            'deadline',
            '9007199254740991',
            'grace',
            '1',
        ]);
        $this->executor->execute(['EXPIRE', $overflowKey, '630']);

        $this->expectException(RateLimiterException::class);
        $this->store->claimAdmissionPermit('d45-sum', 'U', 'acctT', 'login', AdmissionOutcomeKindEnum::FAILURE, self::NOW);
    }

    public function testD73RejectsExpiringDurableSharedConfigZeroValueAndExpiringBindingEpoch(): void
    {
        $cfgKey = $this->ops->configKey('login', 'ppend');
        $scope = new AdmissionScopeDTO('s1', AdmissionScopeKindEnum::COUNTER, 'k1', 5, 60, member: 'm1');
        $permit = new AdmissionPermitDTO('p1', 'U', 'sub', 'op', self::NOW + 30, 600);
        $req = new AdmissionReservationRequestDTO('login', [$scope], $permit, new AdmissionSharedConfigDTO('ppend', '2'));

        // Witness 1a: expiring pcfg key with matching value '2' must be rejected as malformed state.
        $this->executor->execute(['SET', $cfgKey, '2', 'EX', '300']);
        try {
            $this->store->reserveAdmission($req, self::NOW);
            self::fail('Expected RateLimiterException for expiring durable pcfg.');
        } catch (\Throwable $e) {
            self::assertSame(RateLimiterException::class, $e::class);
        }

        // Witness 1b: durable pcfg key with invalid value '0' must be rejected as malformed state, not AdmissionConfigurationException.
        $this->executor->execute(['SET', $cfgKey, '0']);
        try {
            $this->store->reserveAdmission($req, self::NOW);
            self::fail('Expected RateLimiterException for pcfg=0.');
        } catch (\Throwable $e) {
            self::assertSame(RateLimiterException::class, $e::class);
            self::assertNotInstanceOf(AdmissionConfigurationException::class, $e);
        }

        // Witness 2: expiring durable binding epoch key must be rejected on read.
        $this->executor->execute(['FLUSHDB']);
        self::assertSame(1, $this->store->bumpBindingEpoch('acct-d73'));
        $keys = $this->executor->execute(['KEYS', '*']);
        self::assertIsArray($keys);
        self::assertCount(1, $keys);
        self::assertIsString($keys[0]);
        $this->executor->execute(['EXPIRE', $keys[0], '300']);
        $this->expectException(RateLimiterException::class);
        $this->store->readBindingEpoch('acct-d73');
    }
}
