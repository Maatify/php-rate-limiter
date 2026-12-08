<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Tests\Integration\Redis;

use Maatify\RateLimiter\DTO\GenerationBoundScoreStateDTO;
use Maatify\RateLimiter\Exception\BackendFailureException;
use Maatify\RateLimiter\Exception\RateLimiterException;
use Maatify\RateLimiter\Repository\Redis\RedisFullCapabilityStore;
use Maatify\RateLimiter\Tests\Support\Redis\RespRedisCommandExecutor;
use Maatify\RateLimiter\Tests\Support\Redis\StateSnapshot;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * F-185-10 (#185): `blockWithPunishmentLifecycleTracking` validates the Current score's lifecycle evidence before any
 * optimistic comparison (`PunishmentLifecycleStoreInterface`, "structural validation of the persisted state always runs
 * before any optimistic comparison"). Malformed evidence (partial, bad id, bad `reentryValidUntil`, bad
 * `reentryGeneration`) is a malformed-state failure whether `$expectedGeneration` matches the stored generation, does not
 * match it, or the score is logically expired, and leaves every key byte-identical (`DUMP`). On `4e90064` a generation
 * mismatch or a logical expiry returned an ordinary unapplied conflict before the evidence was read.
 */
#[Group('f-185-10')]
final class LifecycleEvidenceValidationRedisTest extends TestCase
{
    private const NOW = 1_800_000_000;

    private const KEY = 'f185-10-score';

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
        $this->store = new RedisFullCapabilityStore($this->executor, 'f185-10');
    }

    /** @return array<string, list<string>> Evidence fields written on top of the core score fields. */
    private static function evidence(): array
    {
        $validUntil = (string) (self::NOW + 600);

        return [
            'partial' => ['reentryId', str_repeat('a', 32)],
            'bad-id' => ['reentryId', 'not-a-lifecycle-id', 'reentryValidUntil', $validUntil, 'reentryGeneration', '1'],
            'bad-until' => ['reentryId', str_repeat('a', 32), 'reentryValidUntil', '00' . $validUntil, 'reentryGeneration', '1'],
            'bad-generation' => ['reentryId', str_repeat('a', 32), 'reentryValidUntil', $validUntil, 'reentryGeneration', '0'],
            'valid' => ['reentryId', str_repeat('a', 32), 'reentryValidUntil', $validUntil, 'reentryGeneration', '1'],
        ];
    }

    /**
     * The three optimistic branches: the expected generation matches the stored one, differs from it, or matches it on
     * a score whose logical `expiresAt` has passed while its physical TTL is alive.
     *
     * @return array<string, array{int, bool}> expected generation, logically expired
     */
    private static function branches(): array
    {
        return ['expected = generation' => [1, false], 'expected != generation' => [2, false], 'logically expired' => [1, true]];
    }

    /** @return iterable<string, array{string, int, bool}> */
    public static function malformed(): iterable
    {
        foreach (self::evidence() as $evidence => $_) {
            if ($evidence === 'valid') {
                continue;
            }
            foreach (self::branches() as $branch => [$expected, $expired]) {
                yield $evidence . ' / ' . $branch => [$evidence, $expected, $expired];
            }
        }
    }

    private function seed(string $evidence, bool $expired): void
    {
        $updatedAt = $expired ? self::NOW - 100 : self::NOW;
        $expiresAt = $expired ? self::NOW - 10 : self::NOW + 600;
        $score = 'maatify:rate-limiter:v1:' . hash('sha256', 'f185-10') . ':score:' . hash('sha256', self::KEY);
        $this->executor->execute(['HSET', $score, 'value', '5', 'updatedAt', (string) $updatedAt, 'generation', '1', 'expiresAt', (string) $expiresAt, ...self::evidence()[$evidence]]);
        $this->executor->execute(['EXPIRE', $score, '600']);
    }

    private function publish(int $expectedGeneration): bool
    {
        return $this->store->blockWithPunishmentLifecycleTrackingAt(self::KEY, null, $expectedGeneration, str_repeat('b', 32), 2, 60, 600, 2, 60, 120, self::NOW)->applied;
    }

    /** @return array<string, string> `DUMP` of every key, so "unchanged" is byte-exact. */
    private function dump(): array
    {
        $keys = $this->executor->execute(['KEYS', '*']);
        self::assertIsArray($keys);
        $out = [];
        foreach ($keys as $key) {
            self::assertIsString($key);
            $bytes = $this->executor->execute(['DUMP', $key]);
            self::assertIsString($bytes);
            $out[$key] = $bytes;
        }
        ksort($out);

        return $out;
    }

    #[DataProvider('malformed')]
    public function testMalformedEvidenceFailsBeforeEveryOptimisticComparison(string $evidence, int $expectedGeneration, bool $expired): void
    {
        $this->seed($evidence, $expired);
        $before = $this->dump();

        try {
            $applied = $this->publish($expectedGeneration);
            self::fail('Malformed lifecycle evidence was accepted as ' . ($applied ? 'applied' : 'an unapplied conflict') . '.');
        } catch (BackendFailureException $exception) {
            self::fail('Malformed lifecycle evidence raised BackendFailureException: ' . $exception->getMessage());
        } catch (RateLimiterException $exception) {
            self::assertStringContainsString('malformed lifecycle', $exception->getMessage());
        }

        self::assertSame($before, $this->dump(), 'Malformed state must be left byte-identical.');
    }

    /** Control: valid evidence keeps the three optimistic outcomes. */
    public function testValidEvidenceKeepsTheOptimisticOutcomes(): void
    {
        foreach (self::branches() as $branch => [$expectedGeneration, $expired]) {
            $this->executor->execute(['FLUSHDB']);
            $this->seed('valid', $expired);
            $before = $this->dump();

            $applied = $this->publish($expectedGeneration);

            if ($expectedGeneration === 1 && ! $expired) {
                self::assertTrue($applied, $branch);
                self::assertNotSame($before, $this->dump(), $branch . ': an applied publication writes the block.');
            } else {
                self::assertFalse($applied, $branch);
                self::assertSame($before, $this->dump(), $branch . ': an ordinary conflict writes nothing.');
            }
        }
    }

    /** @return iterable<string, array{bool, bool, bool}> previousSource, withExpiresAt, overlay */
    public static function presentEmptyGenerationCases(): iterable
    {
        foreach (['current' => false, 'previous' => true] as $srcLabel => $previousSource) {
            foreach (['without-expiry' => false, 'with-expiry' => true] as $expLabel => $withExpiresAt) {
                foreach (['direct' => false, 'overlay' => true] as $pathLabel => $overlay) {
                    yield "{$srcLabel} / {$expLabel} / {$pathLabel}" => [$previousSource, $withExpiresAt, $overlay];
                }
            }
        }
    }

    /** D39: present-empty generation field on read must fail explicitly instead of falling back to legacy null. */
    #[DataProvider('presentEmptyGenerationCases')]
    public function testReadRejectsPresentEmptyGenerationAsMalformedState(bool $previousSource, bool $withExpiresAt, bool $overlay): void
    {
        $logicalKey = $previousSource ? 'f185-10-prev' : self::KEY;
        $scoreKey = 'maatify:rate-limiter:v1:' . hash('sha256', 'f185-10') . ':score:' . hash('sha256', $logicalKey);
        $fields = ['value', '5', 'updatedAt', (string) self::NOW, 'generation', ''];
        if ($withExpiresAt) {
            array_push($fields, 'expiresAt', (string) (self::NOW + 600));
        }
        $this->executor->execute(['HSET', $scoreKey, ...$fields]);
        $this->executor->execute(['EXPIRE', $scoreKey, '600']);
        $before = StateSnapshot::all($this->executor);

        $read = fn(): ?GenerationBoundScoreStateDTO => $this->store->readGenerationBoundScoreStateAtMilliseconds(
            self::KEY,
            $previousSource ? $logicalKey : null,
            self::NOW . '000',
        );

        try {
            $overlay ? $this->store->transactRequest($read) : $read();
            self::fail('Present-empty generation was accepted instead of failing as malformed state.');
        } catch (BackendFailureException $exception) {
            self::fail('Present-empty generation raised BackendFailureException: ' . $exception->getMessage());
        } catch (RateLimiterException $exception) {
            self::assertStringContainsString('malformed generation', $exception->getMessage());
        }

        self::assertSame($before, StateSnapshot::all($this->executor), 'Present-empty generation read must leave keyspace bytes and physical deadlines unchanged.');
    }

    /** D39 controls: absent-generation legacy score and valid generated score stay readable in direct and overlay paths. */
    public function testReadPreservesAbsentGenerationLegacyAndValidGeneratedControls(): void
    {
        foreach (['current' => false, 'previous' => true] as $srcLabel => $previousSource) {
            $logicalKey = $previousSource ? 'f185-10-prev' : self::KEY;
            $expectedSource = $previousSource ? GenerationBoundScoreStateDTO::SOURCE_PREVIOUS : GenerationBoundScoreStateDTO::SOURCE_CURRENT;
            $scoreKey = 'maatify:rate-limiter:v1:' . hash('sha256', 'f185-10') . ':score:' . hash('sha256', $logicalKey);

            // Absent generation (legacy)
            $this->executor->execute(['FLUSHDB']);
            $this->executor->execute(['HSET', $scoreKey, 'value', '4', 'updatedAt', (string) self::NOW]);
            $this->executor->execute(['EXPIRE', $scoreKey, '600']);
            $beforeLegacy = StateSnapshot::all($this->executor);
            foreach (['direct' => false, 'overlay' => true] as $pathLabel => $overlay) {
                $read = fn(): ?GenerationBoundScoreStateDTO => $this->store->readGenerationBoundScoreStateAtMilliseconds(
                    self::KEY,
                    $previousSource ? $logicalKey : null,
                    self::NOW . '000',
                );
                $state = $overlay ? $this->store->transactRequest($read) : $read();
                self::assertNotNull($state, "{$srcLabel}/legacy/{$pathLabel}");
                self::assertSame($expectedSource, $state->source, "{$srcLabel}/legacy/{$pathLabel}");
                self::assertNull($state->generation, "{$srcLabel}/legacy/{$pathLabel}");
                self::assertSame(4, $state->value, "{$srcLabel}/legacy/{$pathLabel}");
                self::assertSame($beforeLegacy, StateSnapshot::all($this->executor), "{$srcLabel}/legacy/{$pathLabel}: read must not alter bytes or physical expiry.");
            }

            // Valid generated score
            $this->executor->execute(['FLUSHDB']);
            $this->executor->execute(['HSET', $scoreKey, 'value', '7', 'updatedAt', (string) self::NOW, 'generation', '3', 'expiresAt', (string) (self::NOW + 600)]);
            $this->executor->execute(['EXPIRE', $scoreKey, '600']);
            $beforeGenerated = StateSnapshot::all($this->executor);
            foreach (['direct' => false, 'overlay' => true] as $pathLabel => $overlay) {
                $read = fn(): ?GenerationBoundScoreStateDTO => $this->store->readGenerationBoundScoreStateAtMilliseconds(
                    self::KEY,
                    $previousSource ? $logicalKey : null,
                    self::NOW . '000',
                );
                $state = $overlay ? $this->store->transactRequest($read) : $read();
                self::assertNotNull($state, "{$srcLabel}/generated/{$pathLabel}");
                self::assertSame($expectedSource, $state->source, "{$srcLabel}/generated/{$pathLabel}");
                self::assertSame(3, $state->generation, "{$srcLabel}/generated/{$pathLabel}");
                self::assertSame(self::NOW + 600, $state->expiresAt, "{$srcLabel}/generated/{$pathLabel}");
                self::assertSame($beforeGenerated, StateSnapshot::all($this->executor), "{$srcLabel}/generated/{$pathLabel}: read must not alter bytes or physical expiry.");
            }
        }
    }

    /** @return iterable<string, array{string, string, bool, bool}> badGen, branch, previousSource, overlay */
    public static function malformedMutationEvidenceGenerationCases(): iterable
    {
        foreach (['-1', '01', '00'] as $badGen) {
            foreach (['matching', 'stale', 'expired'] as $branch) {
                foreach (['current' => false, 'previous' => true] as $srcLabel => $previousSource) {
                    foreach (['direct' => false, 'overlay' => true] as $pathLabel => $overlay) {
                        yield "reentryGen={$badGen} / {$branch} / {$srcLabel} / {$pathLabel}" => [$badGen, $branch, $previousSource, $overlay];
                    }
                }
            }
        }
    }

    /** D39 extension: mutation must reject signed/leading-zero reentryGeneration before optimistic comparison or expiry overwrite. */
    #[DataProvider('malformedMutationEvidenceGenerationCases')]
    public function testMutationRejectsMalformedEvidenceGenerationBeforeWrite(string $badGen, string $branch, bool $previousSource, bool $overlay): void
    {
        $expired = $branch === 'expired';
        $updatedAt = $expired ? self::NOW - 100 : self::NOW;
        $expiresAt = $expired ? self::NOW - 10 : self::NOW + 600;
        $logicalKey = $previousSource ? 'f185-10-prev' : self::KEY;
        $scoreKey = 'maatify:rate-limiter:v1:' . hash('sha256', 'f185-10') . ':score:' . hash('sha256', $logicalKey);
        $this->executor->execute([
            'HSET',
            $scoreKey,
            'value', '5',
            'updatedAt', (string) $updatedAt,
            'generation', '1',
            'expiresAt', (string) $expiresAt,
            'reentryId', str_repeat('a', 32),
            'reentryValidUntil', (string) $expiresAt,
            'reentryGeneration', $badGen,
        ]);
        $this->executor->execute(['EXPIRE', $scoreKey, '600']);
        $before = StateSnapshot::all($this->executor);

        $expectedSource = $previousSource ? GenerationBoundScoreStateDTO::SOURCE_PREVIOUS : GenerationBoundScoreStateDTO::SOURCE_CURRENT;
        $expectedState = match ($branch) {
            'matching' => new GenerationBoundScoreStateDTO($expectedSource, 5, $updatedAt, $expiresAt, 1),
            'stale' => new GenerationBoundScoreStateDTO($expectedSource, 99, $updatedAt, $expiresAt, 2),
            'expired' => null,
            default => throw new \LogicException($branch),
        };

        $mutate = fn(): mixed => $this->store->mutateGenerationBoundScoreAtMilliseconds(
            self::KEY,
            $previousSource ? $logicalKey : null,
            $expectedState,
            600,
            6,
            self::NOW . '000',
        );

        try {
            $overlay ? $this->store->transactRequest($mutate) : $mutate();
            self::fail('Malformed reentryGeneration was accepted by mutation.');
        } catch (BackendFailureException $exception) {
            self::fail('Malformed reentryGeneration raised BackendFailureException: ' . $exception->getMessage());
        } catch (RateLimiterException $exception) {
            self::assertStringContainsString('malformed lifecycle evidence', $exception->getMessage());
        }

        self::assertSame($before, StateSnapshot::all($this->executor), 'Malformed evidence mutation must leave score, evidence, physical deadlines, and Previous byte-identical.');
    }

    /**
     * R7-a (D41 / R6-b): in the default key layout, an empty logical currentKey ('') with previousKey=null
     * must not collide with the missing-Previous fence sentinel. A Previous snapshot must return an ordinary
     * unapplied conflict (leaving Redis bytes and PEXPIRETIME unchanged), structural corruption on Current
     * must still fail before conflict, and legitimate matching Current/Previous mutations must still apply.
     */
    public function testEmptyCurrentKeyWithMissingPreviousDoesNotCollideWithPreviousFence(): void
    {
        $emptyScoreKey = 'maatify:rate-limiter:v1:' . hash('sha256', 'f185-10') . ':score:' . hash('sha256', '');
        $nowMs = self::NOW . '000';
        $updatedAt = self::NOW - 10;
        $expiresAt = self::NOW + 600;

        foreach (['direct' => false, 'overlay' => true] as $pathLabel => $overlay) {
            $this->executor->execute(['FLUSHDB']);
            $this->executor->execute([
                'HSET',
                $emptyScoreKey,
                'value', '4',
                'updatedAt', (string) $updatedAt,
                'generation', '1',
                'expiresAt', (string) $expiresAt,
            ]);
            $this->executor->execute(['EXPIRE', $emptyScoreKey, '600']);

            $previousSnapshot = $this->store->readGenerationBoundScoreStateAtMilliseconds('not-present', '', $nowMs);
            self::assertNotNull($previousSnapshot, $pathLabel);
            self::assertSame(GenerationBoundScoreStateDTO::SOURCE_PREVIOUS, $previousSnapshot->source, $pathLabel);

            $before = StateSnapshot::all($this->executor);
            $mutateMissingPrevious = fn(): mixed => $this->store->mutateGenerationBoundScoreAtMilliseconds('', null, $previousSnapshot, 600, 5, $nowMs);
            $result = $overlay ? $this->store->transactRequest($mutateMissingPrevious) : $mutateMissingPrevious();

            self::assertFalse($result->applied, $pathLabel . ': missing Previous with empty currentKey must be an ordinary unapplied conflict.');
            self::assertNull($result->state, $pathLabel);
            self::assertSame($before, StateSnapshot::all($this->executor), $pathLabel . ': no bytes or PEXPIRETIME may change on missing-Previous conflict.');

            // Control 1: legitimate matching Current snapshot on '' still applies.
            $currentSnapshot = $this->store->readGenerationBoundScoreStateAtMilliseconds('', null, $nowMs);
            self::assertNotNull($currentSnapshot, $pathLabel);
            self::assertSame(GenerationBoundScoreStateDTO::SOURCE_CURRENT, $currentSnapshot->source, $pathLabel);
            $mutateCurrent = fn(): mixed => $this->store->mutateGenerationBoundScoreAtMilliseconds('', null, $currentSnapshot, 600, 5, $nowMs);
            $appliedCurrent = $overlay ? $this->store->transactRequest($mutateCurrent) : $mutateCurrent();
            self::assertTrue($appliedCurrent->applied, $pathLabel . ': matching Current on empty key must apply.');
            self::assertSame(2, $appliedCurrent->state?->generation, $pathLabel);
            self::assertSame(5, $appliedCurrent->state->value, $pathLabel);

            // Control 2: legitimate Previous mutation when previousKey='' is actually supplied still applies.
            $prevLive = $this->store->readGenerationBoundScoreStateAtMilliseconds('new-current', '', $nowMs);
            self::assertNotNull($prevLive, $pathLabel);
            self::assertSame(GenerationBoundScoreStateDTO::SOURCE_PREVIOUS, $prevLive->source, $pathLabel);
            $mutateSuppliedPrev = fn(): mixed => $this->store->mutateGenerationBoundScoreAtMilliseconds('new-current', '', $prevLive, 600, 6, $nowMs);
            $appliedPrev = $overlay ? $this->store->transactRequest($mutateSuppliedPrev) : $mutateSuppliedPrev();
            self::assertTrue($appliedPrev->applied, $pathLabel . ': supplied Previous key must apply.');
            self::assertSame(3, $appliedPrev->state?->generation, $pathLabel);
            self::assertSame(6, $appliedPrev->state->value, $pathLabel);

            // Control 3: structural corruption on Current '' still fails before missing-Previous conflict.
            $this->executor->execute(['HSET', $emptyScoreKey, 'generation', '0']);
            $corruptBefore = StateSnapshot::all($this->executor);
            try {
                $overlay ? $this->store->transactRequest($mutateMissingPrevious) : $mutateMissingPrevious();
                self::fail($pathLabel . ': malformed Current must fail before missing-Previous conflict.');
            } catch (BackendFailureException $exception) {
                self::fail($pathLabel . ': malformed Current raised BackendFailureException: ' . $exception->getMessage());
            } catch (RateLimiterException $exception) {
                self::assertStringContainsString('malformed', $exception->getMessage(), $pathLabel);
            }
            self::assertSame($corruptBefore, StateSnapshot::all($this->executor), $pathLabel);
        }
    }
}
