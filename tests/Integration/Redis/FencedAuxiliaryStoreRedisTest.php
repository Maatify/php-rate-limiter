<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Tests\Integration\Redis;

use Maatify\RateLimiter\DTO\CircuitBreakerStateDTO;
use Maatify\RateLimiter\DTO\FailureStateDTO;
use Maatify\RateLimiter\Exception\BackendFailureException;
use Maatify\RateLimiter\Exception\RateLimiterException;
use Maatify\RateLimiter\Repository\Redis\RedisFullCapabilityStore;
use Maatify\RateLimiter\Tests\Support\Redis\RespRedisCommandExecutor;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * F-185-17 / F-185-18 (#185, DEC-031): the two fenced auxiliary writes of `RedisFullCapabilityStore`.
 * `replaceScoreAt()` writes a score with a fresh TTL and returns the one it replaced; `saveIfVersion()` saves the
 * circuit-breaker state only while the stored text is the version that was read. Malformed state is an error and is
 * left as it is.
 */
#[Group('f-185-17')]
#[Group('f-185-18')]
final class FencedAuxiliaryStoreRedisTest extends TestCase
{
    private const NOW = 1_793_793_600;

    private const NAMESPACE = 'f185-31';

    private RespRedisCommandExecutor $executor;

    private RedisFullCapabilityStore $store;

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
    }

    private function key(string $family, string $logical): string
    {
        return 'maatify:rate-limiter:v1:' . hash('sha256', self::NAMESPACE) . ':' . $family . ':' . hash('sha256', $logical);
    }

    /**
     * Sets an exact 32-bit-safe absolute Unix expiry (in seconds) on `$key` and returns the Redis-recorded `EXPIRETIME`.
     */
    private function setExactDeadline(string $key): int
    {
        $deadline = time() + 600;
        self::assertSame(1, $this->executor->execute(['EXPIREAT', $key, (string) $deadline]));
        $recorded = $this->executor->execute(['EXPIRETIME', $key]);
        self::assertSame($deadline, $recorded);

        return $recorded;
    }

    public function testReplaceReturnsThePreviousScoreAndRefreshesTheTtl(): void
    {
        self::assertNull($this->store->replaceScoreAt('m', self::NOW, 3600, self::NOW), 'Nothing was replaced.');
        $this->executor->execute(['PEXPIRE', $this->key('score', 'm'), '100000']);

        $previous = $this->store->replaceScoreAt('m', self::NOW + 3500, 3600, self::NOW + 3500);

        self::assertNotNull($previous);
        self::assertSame([self::NOW, self::NOW], [$previous->value, $previous->updatedAt]);
        self::assertSame([(string) (self::NOW + 3500), (string) (self::NOW + 3500)], $this->executor->execute(['HMGET', $this->key('score', 'm'), 'value', 'updatedAt']));
        $ttl = $this->executor->execute(['TTL', $this->key('score', 'm')]);
        self::assertIsInt($ttl);
        self::assertGreaterThan(3590, $ttl, 'Every write sets a fresh TTL, as set() does.');
    }

    public function testReplaceDoesNotOverwriteAMalformedScore(): void
    {
        $this->executor->execute(['HSET', $this->key('score', 'm'), 'value', '05', 'updatedAt', (string) self::NOW]);
        $this->executor->execute(['EXPIRE', $this->key('score', 'm'), '600']);
        $before = $this->executor->execute(['DUMP', $this->key('score', 'm')]);

        try {
            $this->store->replaceScoreAt('m', self::NOW, 3600, self::NOW);
            self::fail('A malformed score was overwritten.');
        } catch (BackendFailureException $exception) {
            self::fail('Malformed state raised BackendFailureException: ' . $exception->getMessage());
        } catch (RateLimiterException $exception) {
            self::assertStringContainsString('malformed score state', $exception->getMessage());
        }
        self::assertSame($before, $this->executor->execute(['DUMP', $this->key('score', 'm')]));
    }

    private static function state(int $failures): CircuitBreakerStateDTO
    {
        return new CircuitBreakerStateDTO(FailureStateDTO::STATE_CLOSED, array_fill(0, $failures, self::NOW), self::NOW, 0, 0, [], 0);
    }

    public function testTheCircuitSaveIsAppliedOnlyOnTheVersionThatWasRead(): void
    {
        [$absent, $empty] = $this->store->loadWithVersion('p');
        self::assertNull($absent);
        self::assertSame('', $empty);
        self::assertTrue($this->store->saveIfVersion('p', '', self::state(1)), 'An absent state is saved against the empty version.');
        self::assertFalse($this->store->saveIfVersion('p', '', self::state(9)), 'The empty version no longer matches.');

        [$one, $version] = $this->store->loadWithVersion('p');
        self::assertSame(1, count($one->failures ?? []));
        $this->store->save('p', self::state(2));
        self::assertFalse($this->store->saveIfVersion('p', $version, self::state(9)), 'A concurrent save changed the version.');
        self::assertSame(2, count($this->store->load('p')->failures ?? []), 'A miss writes nothing.');

        [, $current] = $this->store->loadWithVersion('p');
        self::assertTrue($this->store->saveIfVersion('p', $current, self::state(3)));
        self::assertSame(3, count($this->store->load('p')->failures ?? []));
    }

    #[Group('php32')]
    public function testD48BothCircuitWritesAcceptValidStatusesZeroAndNativeMaxWithOrderPreserved(): void
    {
        $max = PHP_INT_MAX;
        $cases = [
            'closed-zero' => new CircuitBreakerStateDTO(FailureStateDTO::STATE_CLOSED, [0], 0, 0, 0, [0], 0),
            'open-native-max' => new CircuitBreakerStateDTO(FailureStateDTO::STATE_OPEN, [0, 100, $max, 42], $max, $max, 0, [$max, 0, 7], $max),
            'half-open-mixed' => new CircuitBreakerStateDTO(FailureStateDTO::STATE_HALF_OPEN, [10, 5, 20], 20, 10, $max, [15, 0], 0),
        ];

        foreach ($cases as $policy => $state) {
            $directPolicy = 'd48-direct-' . $policy;
            $this->store->save($directPolicy, $state);
            $loadedDirect = $this->store->load($directPolicy);
            self::assertNotNull($loadedDirect);
            self::assertSame($state->jsonSerialize(), $loadedDirect->jsonSerialize());

            $casPolicy = 'd48-cas-' . $policy;
            self::assertTrue($this->store->saveIfVersion($casPolicy, '', $state));
            [$loadedCas, $version] = $this->store->loadWithVersion($casPolicy);
            self::assertNotNull($loadedCas);
            self::assertNotSame('', $version);
            self::assertSame($state->jsonSerialize(), $loadedCas->jsonSerialize());
        }
    }

    public function testD48BothCircuitWritesRejectInvalidStatusAndInvalidHistoryEntriesWithoutMutatingStorage(): void
    {
        $invalidStates = [
            'unknown-status' => new CircuitBreakerStateDTO('BROKEN', [], 0, 0, 0, [], 0),
            'empty-status' => new CircuitBreakerStateDTO('', [], 0, 0, 0, [], 0),
            'lowercase-status' => new CircuitBreakerStateDTO('closed', [], 0, 0, 0, [], 0),
            /** @phpstan-ignore argument.type */
            'float-failure' => new CircuitBreakerStateDTO(FailureStateDTO::STATE_CLOSED, [1.5], 0, 0, 0, [], 0),
            /** @phpstan-ignore argument.type */
            'whole-float-failure' => new CircuitBreakerStateDTO(FailureStateDTO::STATE_CLOSED, [1.0], 0, 0, 0, [], 0),
            /** @phpstan-ignore argument.type */
            'numeric-string-failure' => new CircuitBreakerStateDTO(FailureStateDTO::STATE_CLOSED, ['10'], 0, 0, 0, [], 0),
            /** @phpstan-ignore argument.type */
            'alpha-string-failure' => new CircuitBreakerStateDTO(FailureStateDTO::STATE_CLOSED, ['bad'], 0, 0, 0, [], 0),
            'negative-failure' => new CircuitBreakerStateDTO(FailureStateDTO::STATE_CLOSED, [-1], 0, 0, 0, [], 0),
            /** @phpstan-ignore argument.type */
            'float-reentry' => new CircuitBreakerStateDTO(FailureStateDTO::STATE_OPEN, [], 0, 0, 0, [1.5], 0),
            /** @phpstan-ignore argument.type */
            'whole-float-reentry' => new CircuitBreakerStateDTO(FailureStateDTO::STATE_OPEN, [], 0, 0, 0, [0.0], 0),
            /** @phpstan-ignore argument.type */
            'numeric-string-reentry' => new CircuitBreakerStateDTO(FailureStateDTO::STATE_OPEN, [], 0, 0, 0, ['0'], 0),
            /** @phpstan-ignore argument.type */
            'alpha-string-reentry' => new CircuitBreakerStateDTO(FailureStateDTO::STATE_OPEN, [], 0, 0, 0, ['bad'], 0),
            'negative-reentry' => new CircuitBreakerStateDTO(FailureStateDTO::STATE_OPEN, [], 0, 0, 0, [-1], 0),
            'negative-lastFailure' => new CircuitBreakerStateDTO(FailureStateDTO::STATE_CLOSED, [], -1, 0, 0, [], 0),
            'negative-openSince' => new CircuitBreakerStateDTO(FailureStateDTO::STATE_CLOSED, [], 0, -1, 0, [], 0),
            'negative-lastSuccess' => new CircuitBreakerStateDTO(FailureStateDTO::STATE_CLOSED, [], 0, 0, -1, [], 0),
            'negative-failClosedUntil' => new CircuitBreakerStateDTO(FailureStateDTO::STATE_CLOSED, [], 0, 0, 0, [], -1),
        ];

        $existingState = self::state(2);

        foreach ($invalidStates as $label => $invalid) {
            $absentPolicy = 'd48-absent-' . $label;
            foreach (['save', 'saveIfVersion'] as $path) {
                try {
                    if ($path === 'save') {
                        $this->store->save($absentPolicy, $invalid);
                    } else {
                        $this->store->saveIfVersion($absentPolicy, '', $invalid);
                    }
                    self::fail(sprintf('Expected RateLimiterException on absent %s for %s.', $path, $label));
                } catch (BackendFailureException $e) {
                    self::fail(sprintf('Unexpected BackendFailureException on %s (%s): %s', $path, $label, $e->getMessage()));
                } catch (RateLimiterException) {
                    self::assertSame(0, $this->executor->execute(['EXISTS', $this->key('circuit', $absentPolicy)]));
                }
            }

            $presentPolicy = 'd48-present-' . $label;
            $presentKey = $this->key('circuit', $presentPolicy);
            $this->store->save($presentPolicy, $existingState);
            $deadlineBefore = $this->setExactDeadline($presentKey);
            [, $version] = $this->store->loadWithVersion($presentPolicy);
            $rawBefore = $this->executor->execute(['GET', $presentKey]);

            foreach (['save', 'saveIfVersion'] as $path) {
                try {
                    if ($path === 'save') {
                        $this->store->save($presentPolicy, $invalid);
                    } else {
                        $this->store->saveIfVersion($presentPolicy, $version, $invalid);
                    }
                    self::fail(sprintf('Expected RateLimiterException on present %s for %s.', $path, $label));
                } catch (BackendFailureException $e) {
                    self::fail(sprintf('Unexpected BackendFailureException on present %s (%s): %s', $path, $label, $e->getMessage()));
                } catch (RateLimiterException) {
                    self::assertSame($rawBefore, $this->executor->execute(['GET', $presentKey]));
                    self::assertSame($deadlineBefore, $this->executor->execute(['EXPIRETIME', $presentKey]));
                }
            }
        }
    }

    public function testD48DeferredSaveInsideTransactRequestRejectsInvalidStateAndPersistsValidState(): void
    {
        $policy = 'd48-deferred';
        $policyKey = $this->key('circuit', $policy);
        $otherPolicy = 'd48-deferred-independent';
        $initial = self::state(1);
        $this->store->save($policy, $initial);
        $deadlineBefore = $this->setExactDeadline($policyKey);
        $before = $this->executor->execute(['GET', $policyKey]);

        // Catching the pre-dispatch invalid save inside transactRequest() must NOT stage any change for $policy
        // and must NOT poison DEC-051's overlay read-set, allowing an independent valid write in the same request to commit.
        /** @phpstan-ignore argument.type */
        $invalid = new CircuitBreakerStateDTO(FailureStateDTO::STATE_CLOSED, ['123'], 0, 0, 0, [], 0);
        $independent = self::state(2);
        $caughtClass = null;
        $this->store->transactRequest(function () use ($policy, $otherPolicy, $invalid, $independent, &$caughtClass): void {
            try {
                $this->store->save($policy, $invalid);
                self::fail('Expected RateLimiterException for invalid deferred circuit save.');
            } catch (\Throwable $e) {
                $caughtClass = $e::class;
            }
            $this->store->save($otherPolicy, $independent);
        });
        self::assertSame(RateLimiterException::class, $caughtClass);
        self::assertSame($before, $this->executor->execute(['GET', $policyKey]));
        self::assertSame($deadlineBefore, $this->executor->execute(['EXPIRETIME', $policyKey]));
        $loadedIndependent = $this->store->load($otherPolicy);
        self::assertNotNull($loadedIndependent);
        self::assertSame($independent->jsonSerialize(), $loadedIndependent->jsonSerialize());

        $updated = self::state(3);
        $this->store->transactRequest(function () use ($policy, $updated): void {
            $this->store->save($policy, $updated);
        });
        $loaded = $this->store->load($policy);
        self::assertNotNull($loaded);
        self::assertSame($updated->jsonSerialize(), $loaded->jsonSerialize());
    }

    public function testD71CircuitCasOutcomeMatrixIncludingRivalChangesBytesMismatchAndMalformedPayloads(): void
    {
        $validNext = self::state(4);

        // 1. Key disappears after reading an existing version => ordinary miss (false), key remains absent.
        $disappearPolicy = 'd71-disappear';
        $this->store->save($disappearPolicy, self::state(1));
        [, $oldVersion] = $this->store->loadWithVersion($disappearPolicy);
        $this->executor->execute(['DEL', $this->key('circuit', $disappearPolicy)]);
        self::assertFalse($this->store->saveIfVersion($disappearPolicy, $oldVersion, $validNext));
        self::assertSame(0, $this->executor->execute(['EXISTS', $this->key('circuit', $disappearPolicy)]));

        // 2. Logically identical JSON with different bytes => ordinary miss (false), raw bytes and exact expiry preserved.
        $bytesPolicy = 'd71-bytes-only';
        $bytesKey = $this->key('circuit', $bytesPolicy);
        $this->store->save($bytesPolicy, self::state(1));
        [, $compactVersion] = $this->store->loadWithVersion($bytesPolicy);
        $reformatted = str_replace(':', ' : ', $compactVersion);
        self::assertNotSame($compactVersion, $reformatted);
        $this->executor->execute(['SET', $bytesKey, $reformatted]);
        $bytesDeadline = $this->setExactDeadline($bytesKey);
        self::assertFalse($this->store->saveIfVersion($bytesPolicy, $compactVersion, $validNext));
        self::assertSame($reformatted, $this->executor->execute(['GET', $bytesKey]));
        self::assertSame($bytesDeadline, $this->executor->execute(['EXPIRETIME', $bytesKey]));

        // 3. Valid JSON representations accepted by reader (object histories, unicode-escaped status, -0, extra fields)
        // must also be accepted by CAS as valid states (matching => true, non-matching => false with exact expiry preserved).
        $altPolicy = 'd71-reader-accepted-forms';
        $altKey = $this->key('circuit', $altPolicy);
        $altJson = '{"status":"\u004fPEN","failures":{"0":10},"reEntries":{},"lastFailure":-0,"openSince":0,"lastSuccess":0,"failClosedUntil":0,"extra":1.5}';
        $this->executor->execute(['SET', $altKey, $altJson]);
        $altDeadline = $this->setExactDeadline($altKey);
        [$altLoaded, $altVersion] = $this->store->loadWithVersion($altPolicy);
        self::assertNotNull($altLoaded);
        self::assertSame(FailureStateDTO::STATE_OPEN, $altLoaded->status);
        self::assertSame([10], $altLoaded->failures);
        self::assertFalse($this->store->saveIfVersion($altPolicy, $compactVersion, $validNext));
        self::assertSame($altJson, $this->executor->execute(['GET', $altKey]));
        self::assertSame($altDeadline, $this->executor->execute(['EXPIRETIME', $altKey]));
        self::assertTrue($this->store->saveIfVersion($altPolicy, $altVersion, $validNext));

        // 4. Persisted empty string and malformed JSON / wrong field types must fail BOTH load() and saveIfVersion()
        // with non-backend RateLimiterException before version comparison, preserving exact bytes and TTL.
        $malformedPayloads = [
            'empty-string' => '',
            'not-json' => 'not-json',
            'json-scalar' => '1',
            'json-array' => '[]',
            'missing-fields' => '{"status":"CLOSED"}',
            'bad-status' => '{"status":"UNKNOWN","failures":[],"reEntries":[],"lastFailure":0,"openSince":0,"lastSuccess":0,"failClosedUntil":0}',
            'negative-lastFailure' => '{"status":"CLOSED","failures":[],"reEntries":[],"lastFailure":-1,"openSince":0,"lastSuccess":0,"failClosedUntil":0}',
            'float-dot-zero-lastFailure' => '{"status":"CLOSED","failures":[],"reEntries":[],"lastFailure":1.0,"openSince":0,"lastSuccess":0,"failClosedUntil":0}',
            'sci-zero-lastFailure' => '{"status":"CLOSED","failures":[],"reEntries":[],"lastFailure":1e0,"openSince":0,"lastSuccess":0,"failClosedUntil":0}',
            'sci-upper-openSince' => '{"status":"CLOSED","failures":[],"reEntries":[],"lastFailure":0,"openSince":0E0,"lastSuccess":0,"failClosedUntil":0}',
            'frac-lastSuccess' => '{"status":"CLOSED","failures":[],"reEntries":[],"lastFailure":0,"openSince":0,"lastSuccess":1.5,"failClosedUntil":0}',
            'string-failClosedUntil' => '{"status":"CLOSED","failures":[],"reEntries":[],"lastFailure":0,"openSince":0,"lastSuccess":0,"failClosedUntil":"0"}',
            'float-dot-zero-failure-entry' => '{"status":"CLOSED","failures":[1.0],"reEntries":[],"lastFailure":0,"openSince":0,"lastSuccess":0,"failClosedUntil":0}',
            'sci-failure-entry' => '{"status":"CLOSED","failures":[1e0],"reEntries":[],"lastFailure":0,"openSince":0,"lastSuccess":0,"failClosedUntil":0}',
            'string-failure-entry' => '{"status":"CLOSED","failures":["1"],"reEntries":[],"lastFailure":0,"openSince":0,"lastSuccess":0,"failClosedUntil":0}',
            'negative-failure-entry' => '{"status":"CLOSED","failures":[-1],"reEntries":[],"lastFailure":0,"openSince":0,"lastSuccess":0,"failClosedUntil":0}',
            'float-dot-zero-reentry' => '{"status":"CLOSED","failures":[],"reEntries":[2.0],"lastFailure":0,"openSince":0,"lastSuccess":0,"failClosedUntil":0}',
            'sci-reentry' => '{"status":"CLOSED","failures":[],"reEntries":[2e0],"lastFailure":0,"openSince":0,"lastSuccess":0,"failClosedUntil":0}',
            'string-reentry' => '{"status":"CLOSED","failures":[],"reEntries":["2"],"lastFailure":0,"openSince":0,"lastSuccess":0,"failClosedUntil":0}',
            'negative-reentry' => '{"status":"CLOSED","failures":[],"reEntries":[-1],"lastFailure":0,"openSince":0,"lastSuccess":0,"failClosedUntil":0}',
            'bool-lastFailure' => '{"status":"CLOSED","failures":[],"reEntries":[],"lastFailure":true,"openSince":0,"lastSuccess":0,"failClosedUntil":0}',
            'lone-surrogate' => '{"status":"CLOSED","failures":[],"reEntries":[],"lastFailure":0,"openSince":0,"lastSuccess":0,"failClosedUntil":0,"extra":"\uD800"}',
        ];

        foreach ($malformedPayloads as $label => $payload) {
            $policy = 'd71-malformed-' . $label;
            $key = $this->key('circuit', $policy);

            // Simulate rival corrupting key between loadWithVersion() and saveIfVersion().
            $this->store->save($policy, self::state(1));
            [, $staleValidVersion] = $this->store->loadWithVersion($policy);
            $this->executor->execute(['SET', $key, $payload]);
            $deadlineBefore = $this->setExactDeadline($key);

            // Reader must reject it.
            try {
                $this->store->loadWithVersion($policy);
                self::fail(sprintf('Expected reader RateLimiterException for %s.', $label));
            } catch (BackendFailureException $e) {
                self::fail(sprintf('Unexpected BackendFailureException on reader (%s): %s', $label, $e->getMessage()));
            } catch (RateLimiterException) {
            }

            // CAS must reject it for empty expectedVersion, stale valid version, and even exact matching corrupt bytes.
            foreach (['empty' => '', 'stale-valid' => $staleValidVersion, 'same-corrupt' => $payload] as $verLabel => $expectedVersion) {
                try {
                    $this->store->saveIfVersion($policy, $expectedVersion, $validNext);
                    self::fail(sprintf('Expected CAS RateLimiterException for %s (%s).', $label, $verLabel));
                } catch (BackendFailureException $e) {
                    self::fail(sprintf('Unexpected BackendFailureException on CAS (%s / %s): %s', $label, $verLabel, $e->getMessage()));
                } catch (RateLimiterException) {
                    self::assertSame($payload, $this->executor->execute(['GET', $key]));
                    self::assertSame($deadlineBefore, $this->executor->execute(['EXPIRETIME', $key]));
                }
            }
        }

        // 5. Redis WRONGTYPE error on circuit key must raise non-backend RateLimiterException without mutating key/expiry.
        $wrongTypePolicy = 'd71-wrongtype';
        $wrongTypeKey = $this->key('circuit', $wrongTypePolicy);
        $this->executor->execute(['HSET', $wrongTypeKey, 'k', 'v']);
        $wrongTypeDeadline = $this->setExactDeadline($wrongTypeKey);
        try {
            $this->store->saveIfVersion($wrongTypePolicy, '', $validNext);
            self::fail('Expected RateLimiterException on WRONGTYPE circuit key.');
        } catch (BackendFailureException $e) {
            self::fail('Unexpected BackendFailureException on WRONGTYPE: ' . $e->getMessage());
        } catch (RateLimiterException) {
            self::assertSame('v', $this->executor->execute(['HGET', $wrongTypeKey, 'k']));
            self::assertSame($wrongTypeDeadline, $this->executor->execute(['EXPIRETIME', $wrongTypeKey]));
        }
    }

    #[Group('php32')]
    public function testD71CircuitCasMatchesReaderNativeIntegerBoundsOn32And64Bit(): void
    {
        $maxStr = (string) PHP_INT_MAX;
        $overflowStr = PHP_INT_SIZE < 8 ? '2147483648' : '9223372036854775808';
        $validNext = self::state(1);

        // Valid at exact PHP_INT_MAX in scalar and history fields: both reader and CAS accept it.
        $validPolicy = 'd71-native-max-valid';
        $validKey = $this->key('circuit', $validPolicy);
        $validMaxJson = sprintf(
            '{"status":"OPEN","failures":[0,%s],"reEntries":[%s],"lastFailure":%s,"openSince":%s,"lastSuccess":%s,"failClosedUntil":%s}',
            $maxStr,
            $maxStr,
            $maxStr,
            $maxStr,
            $maxStr,
            $maxStr,
        );
        $this->executor->execute(['SET', $validKey, $validMaxJson]);
        $validDeadline = $this->setExactDeadline($validKey);
        [$loaded, $version] = $this->store->loadWithVersion($validPolicy);
        self::assertNotNull($loaded);
        self::assertSame(PHP_INT_MAX, $loaded->lastFailure);
        self::assertSame([0, PHP_INT_MAX], $loaded->failures);
        self::assertSame([PHP_INT_MAX], $loaded->reEntries);
        self::assertFalse($this->store->saveIfVersion($validPolicy, '', $validNext));
        self::assertSame($validMaxJson, $this->executor->execute(['GET', $validKey]));
        self::assertSame($validDeadline, $this->executor->execute(['EXPIRETIME', $validKey]));
        self::assertTrue($this->store->saveIfVersion($validPolicy, $version, $validNext));

        // Overflow at PHP_INT_MAX + 1 in scalar, failures, and reEntries: both reader and CAS reject it.
        $overflowPayloads = [
            'lastFailure-overflow' => sprintf('{"status":"CLOSED","failures":[],"reEntries":[],"lastFailure":%s,"openSince":0,"lastSuccess":0,"failClosedUntil":0}', $overflowStr),
            'failures-overflow' => sprintf('{"status":"CLOSED","failures":[%s],"reEntries":[],"lastFailure":0,"openSince":0,"lastSuccess":0,"failClosedUntil":0}', $overflowStr),
            'reEntries-overflow' => sprintf('{"status":"CLOSED","failures":[],"reEntries":[%s],"lastFailure":0,"openSince":0,"lastSuccess":0,"failClosedUntil":0}', $overflowStr),
        ];

        foreach ($overflowPayloads as $label => $payload) {
            $policy = 'd71-native-overflow-' . $label;
            $key = $this->key('circuit', $policy);
            $this->store->save($policy, self::state(1));
            [, $staleValidVersion] = $this->store->loadWithVersion($policy);
            $this->executor->execute(['SET', $key, $payload]);
            $overflowDeadline = $this->setExactDeadline($key);

            try {
                $this->store->loadWithVersion($policy);
                self::fail(sprintf('Expected reader RateLimiterException for %s.', $label));
            } catch (BackendFailureException $e) {
                self::fail(sprintf('Unexpected BackendFailureException on reader (%s): %s', $label, $e->getMessage()));
            } catch (RateLimiterException) {
            }

            foreach ([$staleValidVersion, $payload] as $expectedVersion) {
                try {
                    $this->store->saveIfVersion($policy, $expectedVersion, $validNext);
                    self::fail(sprintf('Expected CAS RateLimiterException for %s.', $label));
                } catch (BackendFailureException $e) {
                    self::fail(sprintf('Unexpected BackendFailureException on CAS (%s): %s', $label, $e->getMessage()));
                } catch (RateLimiterException) {
                    self::assertSame($payload, $this->executor->execute(['GET', $key]));
                    self::assertSame($overflowDeadline, $this->executor->execute(['EXPIRETIME', $key]));
                }
            }
        }
    }
}
