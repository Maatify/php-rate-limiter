<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Tests\Integration\Redis;

use Maatify\RateLimiter\DTO\AdmissionOutcomeDTO;
use Maatify\RateLimiter\DTO\AdmissionPermitDTO;
use Maatify\RateLimiter\DTO\AdmissionReservationRequestDTO;
use Maatify\RateLimiter\DTO\AdmissionScopeDTO;
use Maatify\RateLimiter\DTO\AdmissionSharedConfigDTO;
use Maatify\RateLimiter\Enum\AdmissionOutcomeKindEnum;
use Maatify\RateLimiter\Enum\AdmissionPermitClaimEnum;
use Maatify\RateLimiter\Enum\AdmissionScopeKindEnum;
use Maatify\RateLimiter\Exception\AdmissionConfigurationException;
use Maatify\RateLimiter\Exception\BackendFailureException;
use Maatify\RateLimiter\Exception\RateLimiterException;
use Maatify\RateLimiter\Repository\Redis\CallableRedisCommandExecutor;
use Maatify\RateLimiter\Repository\Redis\RedisAdmissionOperations;
use Maatify\RateLimiter\Repository\Redis\RedisFullCapabilityStore;
use Maatify\RateLimiter\Tests\Support\Admission\AdmissionRedisDump;
use Maatify\RateLimiter\Tests\Support\Admission\ReplyValue;
use Maatify\RateLimiter\Tests\Support\Redis\RespRedisCommandExecutor;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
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

    /**
     * Exact absolute expiry deadline per key via Redis `PEXPIRETIME` (`'-1'` for durable/no-TTL,
     * positive canonical decimal millisecond epoch for expiring keys — represented as string so
     * 13-digit millisecond timestamps remain exact on both 32-bit and 64-bit PHP). Strict reply
     * validation rejects `-2` (missing), `'0'`, floats, or non-canonical replies. Natural elapsed
     * time does not alter `PEXPIRETIME`, whereas any shortening, extension, or expiry removal
     * (`PERSIST`) changes it immediately.
     *
     * @return array<string, string>
     */
    private function captureDeadlines(): array
    {
        $deadlines = [];
        foreach (ReplyValue::list($this->executor->execute(['KEYS', '*'])) as $reply) {
            $key = ReplyValue::text($reply);
            $raw = $this->executor->execute(['PEXPIRETIME', $key]);
            if (is_int($raw)) {
                self::assertTrue($raw === -1 || $raw > 0, "PEXPIRETIME for present key {$key} must be -1 or > 0, got {$raw}.");
                $deadlines[$key] = (string) $raw;
            } elseif (is_string($raw)) {
                self::assertMatchesRegularExpression('/\A(-1|[1-9]\d*)\z/D', $raw, "PEXPIRETIME string reply for {$key} must be -1 or a positive canonical decimal integer, got {$raw}.");
                $deadlines[$key] = $raw;
            } else {
                self::fail("PEXPIRETIME reply for {$key} must be an integer or canonical decimal string.");
            }
        }
        ksort($deadlines);

        return $deadlines;
    }

    /**
     * @param array<string, mixed> $beforeDump
     * @param array<string, string> $beforeDeadlines
     */
    private function assertNoStateMutation(array $beforeDump, array $beforeDeadlines): void
    {
        self::assertSame($beforeDump, AdmissionRedisDump::take($this->executor));
        self::assertSame($beforeDeadlines, $this->captureDeadlines(), 'Exact key set and absolute PEXPIRETIME deadlines must remain unchanged.');
    }

    /**
     * @param array<string, mixed> $beforeDump
     * @param array<string, string> $beforeDeadlines
     */
    private function assertOracleRejects(array $beforeDump, array $beforeDeadlines, string $reason): void
    {
        $rejected = false;
        try {
            $this->assertNoStateMutation($beforeDump, $beforeDeadlines);
        } catch (AssertionFailedError) {
            $rejected = true;
        }
        self::assertTrue($rejected, $reason);
    }

    public function testNoStateMutationOracleAcceptsNaturalElapsedAndDurableAndRejectsExpiryOrContentChanges(): void
    {
        // Positive 1: natural elapsed time on an expiring key and unchanged durable key pass without false failure.
        $this->executor->execute(['SET', 'oracle:exp', 'v1', 'PX', '60000']);
        $this->executor->execute(['SET', 'oracle:dur', 'd1']);
        $beforeDump = AdmissionRedisDump::take($this->executor);
        $beforeDeadlines = $this->captureDeadlines();
        usleep(20_000);
        $this->assertNoStateMutation($beforeDump, $beforeDeadlines);

        // Negative 1: expiry shortening MUST be rejected.
        $this->executor->execute(['PEXPIRE', 'oracle:exp', '10000']);
        $this->assertOracleRejects($beforeDump, $beforeDeadlines, 'Oracle must reject expiry shortening.');

        // Reset baseline and verify Negative 2: expiry extension MUST be rejected.
        $this->executor->execute(['SET', 'oracle:exp', 'v1', 'PX', '60000']);
        $beforeDump = AdmissionRedisDump::take($this->executor);
        $beforeDeadlines = $this->captureDeadlines();
        $this->executor->execute(['PEXPIRE', 'oracle:exp', '120000']);
        $this->assertOracleRejects($beforeDump, $beforeDeadlines, 'Oracle must reject expiry extension.');

        // Reset baseline and verify Negative 3: expiry removal (PERSIST) MUST be rejected.
        $this->executor->execute(['SET', 'oracle:exp', 'v1', 'PX', '60000']);
        $beforeDump = AdmissionRedisDump::take($this->executor);
        $beforeDeadlines = $this->captureDeadlines();
        $this->executor->execute(['PERSIST', 'oracle:exp']);
        $this->assertOracleRejects($beforeDump, $beforeDeadlines, 'Oracle must reject expiry removal.');

        // Reset baseline and verify Negative 4: content mutation with KEEPTTL MUST be rejected.
        $this->executor->execute(['SET', 'oracle:exp', 'v1', 'PX', '60000']);
        $beforeDump = AdmissionRedisDump::take($this->executor);
        $beforeDeadlines = $this->captureDeadlines();
        $this->executor->execute(['SET', 'oracle:exp', 'v2', 'KEEPTTL']);
        $this->assertOracleRejects($beforeDump, $beforeDeadlines, 'Oracle must reject content mutation.');

        // Reset baseline and verify Negative 5: type change preserving absolute deadline MUST be rejected.
        $this->executor->execute(['SET', 'oracle:exp', 'v1', 'PX', '60000']);
        $beforeDump = AdmissionRedisDump::take($this->executor);
        $beforeDeadlines = $this->captureDeadlines();
        $this->executor->execute(['DEL', 'oracle:exp']);
        $this->executor->execute(['HSET', 'oracle:exp', 'f', 'v1']);
        $this->executor->execute(['PEXPIREAT', 'oracle:exp', $beforeDeadlines['oracle:exp']]);
        $this->assertOracleRejects($beforeDump, $beforeDeadlines, 'Oracle must reject type change.');
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function blankOrMissingBindingFields(): iterable
    {
        foreach (['lane', 'subject', 'operation'] as $field) {
            yield "{$field} missing" => [$field, null];
            yield "{$field} empty" => [$field, ''];
            yield "{$field} spaces" => [$field, '   '];
            yield "{$field} tab" => [$field, "\t"];
            yield "{$field} lf" => [$field, "\n"];
            yield "{$field} cr" => [$field, "\r"];
            yield "{$field} vt" => [$field, "\v"];
            yield "{$field} ff" => [$field, "\f"];
            yield "{$field} mixed ascii whitespace" => [$field, " \t\r\n\v\f"];
        }
    }

    #[DataProvider('blankOrMissingBindingFields')]
    public function testD45RejectsBlankOrMissingBindingFieldAcrossDirectAtomicAndDuplicateReservationWithoutMutation(
        string $field,
        ?string $badValue,
    ): void {
        $permitId = 'd45-bad-' . $field;
        $permitKey = $this->ops->permitKey($permitId);
        $fields = [
            'state' => 'ISSUED',
            'lane' => 'U',
            'subject' => 'acctT',
            'operation' => 'login',
            'deadline' => (string) (self::NOW + 30),
            'grace' => '600',
        ];
        if ($badValue === null) {
            unset($fields[$field]);
        } else {
            $fields[$field] = $badValue;
        }
        $hset = ['HSET', $permitKey];
        foreach ($fields as $k => $v) {
            $hset[] = $k;
            $hset[] = $v;
        }
        $this->executor->execute($hset);
        $this->executor->execute(['EXPIRE', $permitKey, '630']);

        $beforeDump = AdmissionRedisDump::take($this->executor);
        $beforeDeadlines = $this->captureDeadlines();

        // 1. Direct claimAdmissionPermit must fail as malformed (not REJECTED).
        try {
            $this->store->claimAdmissionPermit($permitId, 'U', 'acctT', 'login', AdmissionOutcomeKindEnum::FAILURE, self::NOW);
            self::fail("Expected RateLimiterException on direct claim for {$field}.");
        } catch (RateLimiterException $e) {
            self::assertStringContainsString('malformed', strtolower($e->getMessage()));
        }
        $this->assertNoStateMutation($beforeDump, $beforeDeadlines);

        // 2. Atomic claimAdmissionPermitWithOutcome must fail as malformed before scope mutation.
        $outcomeScope = new AdmissionScopeDTO('s1', AdmissionScopeKindEnum::COUNTER, 'k-atomic', 5, 60, member: 'm1');
        try {
            $this->store->claimAdmissionPermitWithOutcome(
                'U',
                'acctT',
                'login',
                new AdmissionOutcomeDTO('login', AdmissionOutcomeKindEnum::FAILURE, [$outcomeScope], permitId: $permitId),
                self::NOW,
            );
            self::fail("Expected RateLimiterException on atomic claim for {$field}.");
        } catch (RateLimiterException $e) {
            self::assertStringContainsString('malformed', strtolower($e->getMessage()));
        }
        $this->assertNoStateMutation($beforeDump, $beforeDeadlines);

        // 3. Duplicate-id reserveAdmission must fail as malformed (not permit_exists).
        $dupPermit = new AdmissionPermitDTO($permitId, 'U', 'acctT', 'login', self::NOW + 30, 600);
        try {
            $this->store->reserveAdmission(new AdmissionReservationRequestDTO('login', [$outcomeScope], $dupPermit), self::NOW);
            self::fail("Expected RateLimiterException on duplicate-id reservation for {$field}.");
        } catch (RateLimiterException $e) {
            self::assertStringContainsString('malformed', strtolower($e->getMessage()));
        }
        $this->assertNoStateMutation($beforeDump, $beforeDeadlines);
    }

    public function testD45ExactRangeDeadlinePlusGraceInvalidAcrossAllThreePathsAndValidBoundaryControls(): void
    {
        // Reader boundary: invalid combined deadline + grace > 2^53 - 1 rejected across direct claim, atomic claim, and duplicate-id reservation without mutation.
        $scope = new AdmissionScopeDTO('s1', AdmissionScopeKindEnum::COUNTER, 'k-sum', 5, 60, member: 'm-sum');
        foreach ([['d45-sum-1', '9007199254740991', '1'], ['d45-sum-2', '9007199254740990', '2']] as [$id, $deadline, $grace]) {
            $key = $this->ops->permitKey($id);
            $this->executor->execute([
                'HSET', $key, 'state', 'ISSUED', 'lane', 'U', 'subject', 'acctT', 'operation', 'login',
                'deadline', $deadline, 'grace', $grace,
            ]);
            $this->executor->execute(['EXPIRE', $key, '630']);
            $beforeDump = AdmissionRedisDump::take($this->executor);
            $beforeDeadlines = $this->captureDeadlines();

            // 1. Direct claim
            try {
                $this->store->claimAdmissionPermit($id, 'U', 'acctT', 'login', AdmissionOutcomeKindEnum::FAILURE, self::NOW);
                self::fail("Expected RateLimiterException on direct claim for overflow deadline+grace on {$id}.");
            } catch (RateLimiterException $e) {
                self::assertStringContainsString('malformed', strtolower($e->getMessage()));
            }
            $this->assertNoStateMutation($beforeDump, $beforeDeadlines);

            // 2. Atomic claim with outcome
            try {
                $this->store->claimAdmissionPermitWithOutcome(
                    'U',
                    'acctT',
                    'login',
                    new AdmissionOutcomeDTO('login', AdmissionOutcomeKindEnum::FAILURE, [$scope], permitId: $id),
                    self::NOW,
                );
                self::fail("Expected RateLimiterException on atomic claim for overflow deadline+grace on {$id}.");
            } catch (RateLimiterException $e) {
                self::assertStringContainsString('malformed', strtolower($e->getMessage()));
            }
            $this->assertNoStateMutation($beforeDump, $beforeDeadlines);

            // 3. Duplicate-id reservation with ordinary valid caller args/permit (must fail as malformed, not permit_exists)
            $dupPermit = new AdmissionPermitDTO($id, 'U', 'acctT', 'login', self::NOW + 30, 600);
            try {
                $this->store->reserveAdmission(new AdmissionReservationRequestDTO('login', [$scope], $dupPermit), self::NOW);
                self::fail("Expected RateLimiterException on duplicate-id reservation for overflow deadline+grace on {$id}.");
            } catch (RateLimiterException $e) {
                self::assertStringContainsString('malformed', strtolower($e->getMessage()));
            }
            $this->assertNoStateMutation($beforeDump, $beforeDeadlines);
        }

        // Valid exact-boundary reader controls: deadline + grace == 2^53 - 1
        foreach ([['d45-exact-1', '9007199254740991', '0'], ['d45-exact-2', '9007199254740990', '1']] as [$id, $deadline, $grace]) {
            $key = $this->ops->permitKey($id);
            $this->executor->execute([
                'HSET', $key, 'state', 'ISSUED', 'lane', 'U', 'subject', 'acctT', 'operation', 'login',
                'deadline', $deadline, 'grace', $grace,
            ]);
            $this->executor->execute(['EXPIRE', $key, '630']);

            $claim = $this->store->claimAdmissionPermit($id, 'U', 'acctT', 'login', AdmissionOutcomeKindEnum::FAILURE, self::NOW);
            self::assertSame(AdmissionPermitClaimEnum::ACCEPTED, $claim);
        }
    }

    public function testD45PreservesNulOpaqueIdentifierValidClassificationsAndNativeExecutorExceptionProvenance(): void
    {
        // NUL-only is valid per AdmissionPermitDTO / AdmissionKeyDeriver::isNonBlank across reserve, duplicate, direct claim, atomic claim.
        $scope = new AdmissionScopeDTO('s1', AdmissionScopeKindEnum::COUNTER, 'k-nul', 5, 60, member: 'm-nul');
        $permit = new AdmissionPermitDTO('d45-nul', "\0", "\0", "\0", self::NOW + 30, 600);
        self::assertTrue($this->store->reserveAdmission(new AdmissionReservationRequestDTO('login', [$scope], $permit), self::NOW)->admitted);

        // Duplicate-id reservation on valid NUL permit returns permit_exists.
        $dup = $this->store->reserveAdmission(new AdmissionReservationRequestDTO('login', [$scope], $permit), self::NOW);
        self::assertFalse($dup->admitted);
        self::assertSame('permit_exists', $dup->refusedScope);
        self::assertSame(0, $dup->retryAfterSeconds);

        // Mismatching caller lane returns REJECTED.
        self::assertSame(
            AdmissionPermitClaimEnum::REJECTED,
            $this->store->claimAdmissionPermit('d45-nul', 'U', "\0", "\0", AdmissionOutcomeKindEnum::FAILURE, self::NOW),
        );
        // Matching caller NUL bindings return ACCEPTED, then DUPLICATE, then CONFLICT.
        self::assertSame(
            AdmissionPermitClaimEnum::ACCEPTED,
            $this->store->claimAdmissionPermit('d45-nul', "\0", "\0", "\0", AdmissionOutcomeKindEnum::FAILURE, self::NOW),
        );
        self::assertSame(
            AdmissionPermitClaimEnum::DUPLICATE,
            $this->store->claimAdmissionPermit('d45-nul', "\0", "\0", "\0", AdmissionOutcomeKindEnum::FAILURE, self::NOW),
        );
        self::assertSame(
            AdmissionPermitClaimEnum::CONFLICT,
            $this->store->claimAdmissionPermit('d45-nul', "\0", "\0", "\0", AdmissionOutcomeKindEnum::SUCCESS, self::NOW),
        );

        // Atomic claim with NUL opaque identifier also succeeds.
        $scope2 = new AdmissionScopeDTO('s1', AdmissionScopeKindEnum::COUNTER, 'k-nul-2', 5, 60, member: 'm-nul-2');
        $permit2 = new AdmissionPermitDTO('d45-nul-2', "\0", "\0", "\0", self::NOW + 30, 600);
        self::assertTrue($this->store->reserveAdmission(new AdmissionReservationRequestDTO('login', [$scope2], $permit2), self::NOW)->admitted);
        self::assertSame(
            AdmissionPermitClaimEnum::ACCEPTED,
            $this->store->claimAdmissionPermitWithOutcome(
                "\0",
                "\0",
                "\0",
                new AdmissionOutcomeDTO('login', AdmissionOutcomeKindEnum::SUCCESS, [$scope2], permitId: 'd45-nul-2'),
                self::NOW,
            ),
        );

        // Expired (LATE) and beyond-grace (UNKNOWN) classifications remain preserved.
        $scope3 = new AdmissionScopeDTO('s1', AdmissionScopeKindEnum::COUNTER, 'k-late', 5, 60, member: 'm-late');
        $permit3 = new AdmissionPermitDTO('d45-late', 'U', 'sub', 'op', self::NOW + 30, 600);
        self::assertTrue($this->store->reserveAdmission(new AdmissionReservationRequestDTO('login', [$scope3], $permit3), self::NOW)->admitted);
        self::assertSame(
            AdmissionPermitClaimEnum::LATE,
            $this->store->claimAdmissionPermit('d45-late', 'U', 'sub', 'op', AdmissionOutcomeKindEnum::FAILURE, self::NOW + 30),
        );
        self::assertSame(
            AdmissionPermitClaimEnum::UNKNOWN,
            $this->store->claimAdmissionPermit('d45-late', 'U', 'sub', 'op', AdmissionOutcomeKindEnum::FAILURE, self::NOW + 630),
        );

        // Native Host executor exception provenance: non-RateLimiterException propagates unchanged (not wrapped as BackendFailureException).
        $nativeError = new \RuntimeException('simulated phpredis RedisException: malformed admission state');
        $nativeStore = new RedisFullCapabilityStore(
            new CallableRedisCommandExecutor(static function (array $command) use ($nativeError): never {
                throw $nativeError;
            }),
            self::NAMESPACE,
        );
        try {
            $nativeStore->claimAdmissionPermit('d45-native', 'U', 'sub', 'op', AdmissionOutcomeKindEnum::FAILURE, self::NOW);
            self::fail('Expected native RuntimeException to propagate unchanged.');
        } catch (\Throwable $e) {
            self::assertSame($nativeError, $e);
            self::assertNotInstanceOf(BackendFailureException::class, $e);
        }
    }

    public function testD73RejectsExpiringAndMalformedDurableSharedConfigWithoutMutationAndPreservesValidLifecycle(): void
    {
        $cfgKey = $this->ops->configKey('login', 'ppend');
        $scope = new AdmissionScopeDTO('s1', AdmissionScopeKindEnum::COUNTER, 'k1', 5, 60, member: 'm1');
        $permit = new AdmissionPermitDTO('p1', 'U', 'sub', 'op', self::NOW + 30, 600);
        $reqCarry2 = new AdmissionReservationRequestDTO('login', [$scope], $permit, new AdmissionSharedConfigDTO('ppend', '2'));
        $reqCarry3 = new AdmissionReservationRequestDTO('login', [$scope], $permit, new AdmissionSharedConfigDTO('ppend', '3'));
        $reqCarryOff = new AdmissionReservationRequestDTO('login', [$scope], $permit, new AdmissionSharedConfigDTO('ppend', 'off'));

        // Witness 1a: expiring pcfg with matching value '2' rejected as malformed state, no mutation.
        $this->executor->execute(['SET', $cfgKey, '2', 'EX', '300']);
        $beforeDump = AdmissionRedisDump::take($this->executor);
        $beforeDeadlines = $this->captureDeadlines();
        try {
            $this->store->reserveAdmission($reqCarry2, self::NOW);
            self::fail('Expected RateLimiterException for matching expiring durable pcfg.');
        } catch (\Throwable $e) {
            self::assertSame(RateLimiterException::class, $e::class);
            self::assertNotInstanceOf(AdmissionConfigurationException::class, $e);
            self::assertStringContainsString('malformed', strtolower($e->getMessage()));
            self::assertStringContainsString('expiry', strtolower($e->getMessage()));
        }
        $this->assertNoStateMutation($beforeDump, $beforeDeadlines);

        // Witness 1b: expiring pcfg with MISMATCHING value ('2' vs '3') rejected as malformed BEFORE mismatch classification, no mutation.
        try {
            $this->store->reserveAdmission($reqCarry3, self::NOW);
            self::fail('Expected RateLimiterException for mismatching expiring durable pcfg.');
        } catch (\Throwable $e) {
            self::assertSame(RateLimiterException::class, $e::class);
            self::assertNotInstanceOf(AdmissionConfigurationException::class, $e);
            self::assertStringContainsString('malformed', strtolower($e->getMessage()));
            self::assertStringContainsString('expiry', strtolower($e->getMessage()));
        }
        $this->assertNoStateMutation($beforeDump, $beforeDeadlines);

        // Witness 1c: expiring pcfg 'off' rejected for both matching and mismatching requests.
        $this->executor->execute(['SET', $cfgKey, 'off', 'EX', '300']);
        $beforeDump = AdmissionRedisDump::take($this->executor);
        $beforeDeadlines = $this->captureDeadlines();
        foreach ([$reqCarryOff, $reqCarry2] as $req) {
            try {
                $this->store->reserveAdmission($req, self::NOW);
                self::fail('Expected RateLimiterException for expiring pcfg=off.');
            } catch (\Throwable $e) {
                self::assertSame(RateLimiterException::class, $e::class);
                self::assertNotInstanceOf(AdmissionConfigurationException::class, $e);
                self::assertStringContainsString('malformed', strtolower($e->getMessage()));
                self::assertStringContainsString('expiry', strtolower($e->getMessage()));
            }
            $this->assertNoStateMutation($beforeDump, $beforeDeadlines);
        }

        // Witness 1d: durable pcfg with invalid domain values ('0', '02', '-1', '9007199254740992') rejected as malformed, NOT AdmissionConfigurationException.
        foreach (['0', '02', '-1', '9007199254740992'] as $badValue) {
            $this->executor->execute(['SET', $cfgKey, $badValue]);
            $beforeDump = AdmissionRedisDump::take($this->executor);
            $beforeDeadlines = $this->captureDeadlines();
            try {
                $this->store->reserveAdmission($reqCarry2, self::NOW);
                self::fail("Expected RateLimiterException for invalid pcfg={$badValue}.");
            } catch (\Throwable $e) {
                self::assertSame(RateLimiterException::class, $e::class);
                self::assertNotInstanceOf(AdmissionConfigurationException::class, $e);
                self::assertStringContainsString('shared configuration value is malformed', strtolower($e->getMessage()));
            }
            $this->assertNoStateMutation($beforeDump, $beforeDeadlines);
        }

        // Explicit operator rebind replaces expiring or previously registered state cleanly with durable no-TTL state.
        $this->executor->execute(['SET', $cfgKey, '2', 'EX', '300']);
        $this->store->rebindAdmissionConfig('login', new AdmissionSharedConfigDTO('ppend', 'off'));
        self::assertSame(-1, ReplyValue::integer($this->executor->execute(['PEXPIRETIME', $cfgKey])));
        self::assertSame('off', $this->executor->execute(['GET', $cfgKey]));
        self::assertTrue($this->store->reserveAdmission($reqCarryOff, self::NOW)->admitted);

        // Legitimate worker mismatch on durable 'off' throws AdmissionConfigurationException.
        $permit2 = new AdmissionPermitDTO('p2', 'U', 'sub', 'op', self::NOW + 30, 600);
        try {
            $this->store->reserveAdmission(new AdmissionReservationRequestDTO('login', [$scope], $permit2, new AdmissionSharedConfigDTO('ppend', '2')), self::NOW);
            self::fail('Expected AdmissionConfigurationException for valid durable mismatch.');
        } catch (AdmissionConfigurationException $e) {
            self::assertStringContainsString('differs from the one registered', $e->getMessage());
        }

        // Valid full positive decimal domain: '1' and '9007199254740991' register and rebind durably (PEXPIRETIME == -1).
        foreach (['1', '9007199254740991'] as $validDecimal) {
            $this->executor->execute(['FLUSHDB']);
            $req = new AdmissionReservationRequestDTO(
                'login',
                [$scope],
                new AdmissionPermitDTO('p-' . $validDecimal, 'U', 'sub', 'op', self::NOW + 30, 600),
                new AdmissionSharedConfigDTO('ppend', $validDecimal),
            );
            self::assertTrue($this->store->reserveAdmission($req, self::NOW)->admitted);
            self::assertSame(-1, ReplyValue::integer($this->executor->execute(['PEXPIRETIME', $cfgKey])));
            self::assertSame($validDecimal, $this->executor->execute(['GET', $cfgKey]));
        }
    }

    #[Group('php32')]
    public function testD73RejectsExpiringBindingEpochOnReadAndBumpWithoutMutationAndPreservesValidDurableLifecycle(): void
    {
        // Absent epoch reads as 0; durable explicit '0' also reads as 0 and bumps to 1 durably.
        self::assertSame(0, $this->store->readBindingEpoch('acct-absent'));
        $epochKey = $this->ops->epochKey('acct-zero');
        $this->executor->execute(['SET', $epochKey, '0']);
        self::assertSame(0, $this->store->readBindingEpoch('acct-zero'));
        self::assertSame(1, $this->store->bumpBindingEpoch('acct-zero'));
        self::assertSame(-1, ReplyValue::integer($this->executor->execute(['PEXPIRETIME', $epochKey])));
        self::assertSame(2, $this->store->bumpBindingEpoch('acct-zero'));
        self::assertSame(-1, ReplyValue::integer($this->executor->execute(['PEXPIRETIME', $epochKey])));

        // Expiring epoch key must be rejected on BOTH readBindingEpoch and bumpBindingEpoch with no mutation.
        $this->executor->execute(['EXPIRE', $epochKey, '300']);
        $beforeDump = AdmissionRedisDump::take($this->executor);
        $beforeDeadlines = $this->captureDeadlines();

        try {
            $this->store->readBindingEpoch('acct-zero');
            self::fail('Expected RateLimiterException for expiring epoch on read.');
        } catch (RateLimiterException $e) {
            self::assertStringContainsString('malformed', strtolower($e->getMessage()));
            self::assertStringContainsString('expiry', strtolower($e->getMessage()));
        }
        $this->assertNoStateMutation($beforeDump, $beforeDeadlines);

        try {
            $this->store->bumpBindingEpoch('acct-zero');
            self::fail('Expected RateLimiterException for expiring epoch on bump.');
        } catch (RateLimiterException $e) {
            self::assertStringContainsString('malformed', strtolower($e->getMessage()));
            self::assertStringContainsString('expiry', strtolower($e->getMessage()));
        }
        $this->assertNoStateMutation($beforeDump, $beforeDeadlines);

        // Native boundary for epoch: nativeMax readable, bump at nativeMax refused before write on both 32-bit and 64-bit PHP.
        $nativeMax = PHP_INT_SIZE < 8 ? PHP_INT_MAX : 9_007_199_254_740_991;
        $boundKey = $this->ops->epochKey('acct-bound');
        $this->executor->execute(['SET', $boundKey, (string) $nativeMax]);
        self::assertSame($nativeMax, $this->store->readBindingEpoch('acct-bound'));
        $beforeDump = AdmissionRedisDump::take($this->executor);
        $beforeDeadlines = $this->captureDeadlines();
        try {
            $this->store->bumpBindingEpoch('acct-bound');
            self::fail('Expected RateLimiterException on epoch bump overflow at native ceiling.');
        } catch (RateLimiterException $e) {
            self::assertStringContainsString('overflow', strtolower($e->getMessage()));
        }
        $this->assertNoStateMutation($beforeDump, $beforeDeadlines);

        // Fence is NOT subject to epoch's no-TTL policy.
        $fenceKey = $this->ops->fenceKey('fence-ttl');
        $this->executor->execute(['SET', $fenceKey, '7', 'EX', '300']);
        self::assertSame(7, $this->store->readAdmissionFence('fence-ttl', null));
    }

    public function testD74RealRedisRejectsConflictingRolesWithZeroWritesAndPreservesValidPositivesAndOutcomeSettlement(): void
    {
        // Pre-seed a counter key to prove zero mutation on conflict refusal.
        $seedScope = new AdmissionScopeDTO('seed', AdmissionScopeKindEnum::COUNTER, 'B', 5, 600, member: 'seed-m');
        self::assertTrue($this->store->reserveAdmission(new AdmissionReservationRequestDTO('g', [$seedScope]), self::NOW)->admitted);
        $beforeDump = AdmissionRedisDump::take($this->executor);
        $beforeDeadlines = $this->captureDeadlines();

        $counterA = new AdmissionScopeDTO('a', AdmissionScopeKindEnum::COUNTER, 'A', 1, 600, previousKey: 'B', member: 'm1');
        $counterB = new AdmissionScopeDTO('b', AdmissionScopeKindEnum::COUNTER, 'B', 1, 600, member: 'm2');
        foreach ([[$counterA, $counterB], [$counterB, $counterA]] as $pair) {
            try {
                $this->store->reserveAdmission(new AdmissionReservationRequestDTO('g', $pair), self::NOW);
                self::fail('Expected RateLimiterException on conflicting COUNTER Current/Previous roles.');
            } catch (RateLimiterException $e) {
                self::assertStringContainsString('previous generation', strtolower($e->getMessage()));
            }
            $this->assertNoStateMutation($beforeDump, $beforeDeadlines);
        }

        $deviceA = new AdmissionScopeDTO('da', AdmissionScopeKindEnum::DEVICE_MEMBER, 'DA', 2, 600, previousKey: 'DB', member: 'dev-1', previousMember: 'dev-1');
        $deviceB = new AdmissionScopeDTO('db', AdmissionScopeKindEnum::DEVICE_MEMBER, 'DB', 2, 600, member: 'dev-2');
        foreach ([[$deviceA, $deviceB], [$deviceB, $deviceA]] as $pair) {
            try {
                $this->store->reserveAdmission(new AdmissionReservationRequestDTO('g', $pair), self::NOW);
                self::fail('Expected RateLimiterException on conflicting DEVICE_MEMBER Current/Previous roles.');
            } catch (RateLimiterException $e) {
                self::assertStringContainsString('previous generation', strtolower($e->getMessage()));
            }
            $this->assertNoStateMutation($beforeDump, $beforeDeadlines);
        }

        // Valid positives on real Redis: self-alias, shared read-only Previous, distinct scope families.
        $selfAlias = new AdmissionScopeDTO('sa', AdmissionScopeKindEnum::COUNTER, 'S', 2, 600, previousKey: 'S', member: 'm1');
        self::assertTrue($this->store->reserveAdmission(new AdmissionReservationRequestDTO('g', [$selfAlias]), self::NOW)->admitted);

        $sharedPrev1 = new AdmissionScopeDTO('sp1', AdmissionScopeKindEnum::COUNTER, 'C1', 2, 600, previousKey: 'B', member: 'm1');
        $sharedPrev2 = new AdmissionScopeDTO('sp2', AdmissionScopeKindEnum::COUNTER, 'C2', 2, 600, previousKey: 'B', member: 'm2');
        self::assertTrue($this->store->reserveAdmission(new AdmissionReservationRequestDTO('g', [$sharedPrev1, $sharedPrev2]), self::NOW)->admitted);

        $distinctCounter = new AdmissionScopeDTO('dc', AdmissionScopeKindEnum::COUNTER, 'X', 2, 600, member: 'm1');
        $distinctDevice = new AdmissionScopeDTO('dd', AdmissionScopeKindEnum::DEVICE_MEMBER, 'Y', 2, 600, previousKey: 'X', member: 'dev-1', previousMember: 'dev-1');
        self::assertTrue($this->store->reserveAdmission(new AdmissionReservationRequestDTO('g', [$distinctCounter, $distinctDevice]), self::NOW)->admitted);

        // DEC-049 outcome settlement protection: outcome scopes are NOT blocked by the reservation-only Current/Previous overlap rule.
        $prevPending = new AdmissionScopeDTO('ppend_prev', AdmissionScopeKindEnum::COUNTER, 'P_OLD', 1, 600, member: 'm-prev', releasesOnFailure: true);
        $curPending = new AdmissionScopeDTO('ppend_cur', AdmissionScopeKindEnum::COUNTER, 'P_CUR', 1, 600, previousKey: 'P_OLD', member: 'm-cur', releasesOnFailure: true);
        self::assertTrue($this->store->reserveAdmission(new AdmissionReservationRequestDTO('g', [$prevPending]), self::NOW)->admitted);
        $this->store->applyAdmissionOutcome(new AdmissionOutcomeDTO('g', AdmissionOutcomeKindEnum::SUCCESS, [$curPending, $prevPending]), self::NOW);
        // After release, P_OLD has capacity 1 available again.
        self::assertTrue($this->store->reserveAdmission(new AdmissionReservationRequestDTO('g', [
            new AdmissionScopeDTO('ppend_prev', AdmissionScopeKindEnum::COUNTER, 'P_OLD', 1, 600, member: 'm-after', releasesOnFailure: true),
        ]), self::NOW)->admitted);
    }
}
