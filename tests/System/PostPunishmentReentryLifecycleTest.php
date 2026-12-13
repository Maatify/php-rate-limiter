<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Tests\System;

use Maatify\RateLimiter\Command\RateLimitCommand;
use Maatify\RateLimiter\Config\LoginProtectionPolicy;
use Maatify\RateLimiter\Config\OtpProtectionPolicy;
use Maatify\RateLimiter\Config\PostPunishmentReentryPolicyInterface;
use Maatify\RateLimiter\DTO\RateLimitContextDTO;
use Maatify\RateLimiter\DTO\RateLimitResultDTO;
use Maatify\RateLimiter\DTO\GenerationBoundScoreMutationDTO;
use Maatify\RateLimiter\DTO\GenerationBoundScoreStateDTO;
use Maatify\RateLimiter\DTO\PunishmentLifecycleTransitionDTO;
use Maatify\RateLimiter\DTO\ScoreDeltasDTO;
use Maatify\RateLimiter\Service\CircuitBreaker;
use Maatify\RateLimiter\Service\DecayCalculator;
use Maatify\RateLimiter\Service\DeviceIdentityResolver;
use Maatify\RateLimiter\Service\EvaluationPipeline;
use Maatify\RateLimiter\Service\FailureModeResolver;
use Maatify\RateLimiter\Service\FingerprintHasher;
use Maatify\RateLimiter\Service\RateLimiterEngine;
use Maatify\RateLimiter\Tests\Support\CircuitBreaker\InMemoryCircuitBreakerStore;
use Maatify\RateLimiter\Tests\Support\Clock\FixedClock;
use Maatify\RateLimiter\Tests\Support\Correlation\StatefulInMemoryCorrelationStore;
use Maatify\RateLimiter\Tests\Support\FailureSignal\RecordingFailureSignalEmitter;
use Maatify\RateLimiter\Tests\Support\RateLimiter\InMemoryRateLimitStore;
use Maatify\RateLimiter\Tests\Support\RateLimiter\ScriptedPublicationRateLimitStore;
use PHPUnit\Framework\TestCase;

final class PostPunishmentReentryLifecycleTest extends TestCase
{
    public function testLoginLifecycleAllowsResidualGenerationAndClaimsOnce(): void
    {
        $clock = new FixedClock();
        $engine = $this->engine($clock);
        $context = $this->context('login-account', 'login-device');

        $engine->limit($context, RateLimitCommand::recordFailure('login_protection'));
        $engine->limit($context, RateLimitCommand::recordFailure('login_protection'));
        $hard = $engine->limit($context, RateLimitCommand::recordFailure('login_protection'));
        self::assertSame(RateLimitResultDTO::DECISION_HARD_BLOCK, $hard->decision);
        self::assertSame(2, $hard->blockLevel);
        self::assertSame(60, $hard->retryAfter);
        self::assertNull($hard->metadata?->postPunishmentReentry);

        $clock->setNow($clock->now()->modify('+601 seconds'));
        $served = $engine->limit($context, RateLimitCommand::checkOnly('login_protection'));
        self::assertSame(RateLimitResultDTO::DECISION_ALLOW, $served->decision);
        self::assertNotNull($served->metadata?->postPunishmentReentry);

        $id = $served->metadata->postPunishmentReentry->id;
        $beforeSuccess = $this->lifecycleState($engine, 'login_protection', 'login-account');
        self::assertSame($id, $beforeSuccess?->postPunishmentReentry?->id);
        self::assertTrue($engine->claimPostPunishmentReentry($context, 'login_protection', $id));
        self::assertFalse($engine->claimPostPunishmentReentry($context, 'login_protection', $id));
        $success = $engine->limit($context, RateLimitCommand::recordSuccess('login_protection'));
        self::assertSame(RateLimitResultDTO::DECISION_ALLOW, $success->decision);
        self::assertNull($success->metadata?->postPunishmentReentry);
        $afterSuccess = $this->lifecycleState($engine, 'login_protection', 'login-account');
        self::assertNotNull($afterSuccess);
        self::assertNotNull($beforeSuccess->postPunishmentReentry);
        self::assertNotNull($afterSuccess->postPunishmentReentry);
        self::assertSame($beforeSuccess->generation, $afterSuccess->generation);
        self::assertSame($beforeSuccess->postPunishmentReentry->id, $afterSuccess->postPunishmentReentry->id);
        $servedAgain = $engine->limit($context, RateLimitCommand::checkOnly('login_protection'));
        self::assertSame(RateLimitResultDTO::DECISION_ALLOW, $servedAgain->decision);
        $servedAgainMetadata = $servedAgain->metadata?->postPunishmentReentry;
        self::assertNotNull($servedAgainMetadata);

        $soft = $engine->limit(
            new RateLimitContextDTO('203.0.113.99', 'Mozilla/5.0 metadata-soft', 'metadata-soft', ['device' => 'metadata-soft-device']),
            RateLimitCommand::recordFailure('otp_protection'),
        );
        self::assertSame(RateLimitResultDTO::DECISION_SOFT_BLOCK, $soft->decision);
        self::assertNull($soft->metadata?->postPunishmentReentry);
    }

    public function testOtpUsesSameUnverifiedDeviceForK4Lifecycle(): void
    {
        $clock = new FixedClock();
        $engine = $this->engine($clock);
        $context = $this->context('otp-account', 'exact-unverified-device');

        $first = $engine->limit($context, RateLimitCommand::recordFailure('otp_protection'));
        $hard = $engine->limit($context, RateLimitCommand::recordFailure('otp_protection'));
        self::assertSame(RateLimitResultDTO::DECISION_SOFT_BLOCK, $first->decision);
        self::assertSame(RateLimitResultDTO::DECISION_HARD_BLOCK, $hard->decision);
        self::assertSame(300, $hard->retryAfter);

        $clock->setNow($clock->now()->modify('+601 seconds'));
        $served = $engine->limit($context, RateLimitCommand::checkOnly('otp_protection'));
        self::assertSame(RateLimitResultDTO::DECISION_ALLOW, $served->decision);
        self::assertNotNull($served->metadata?->postPunishmentReentry);
        self::assertTrue($engine->claimPostPunishmentReentry($context, 'otp_protection', $served->metadata->postPunishmentReentry->id));
    }

    public function testLifecycleClaimIdentityBoundariesRejectCrossAccountPolicyTamperedAndAnonymousClaims(): void
    {
        $clock = new FixedClock();
        $engine = $this->engine($clock);
        $context = $this->context('claim-account-a', 'claim-device');
        $engine->limit($context, RateLimitCommand::recordFailure('login_protection'));
        $engine->limit($context, RateLimitCommand::recordFailure('login_protection'));
        $engine->limit($context, RateLimitCommand::recordFailure('login_protection'));
        $clock->setNow($clock->now()->modify('+601 seconds'));
        $served = $engine->limit($context, RateLimitCommand::checkOnly('login_protection'));
        $id = $served->metadata?->postPunishmentReentry?->id;
        self::assertNotNull($id);

        self::assertFalse($engine->claimPostPunishmentReentry($this->context('claim-account-b', 'claim-device'), 'login_protection', $id));
        self::assertFalse($engine->claimPostPunishmentReentry($context, 'otp_protection', $id));
        self::assertFalse($engine->claimPostPunishmentReentry($context, 'login_protection', str_repeat('f', 32)));
        self::assertFalse($engine->claimPostPunishmentReentry(new RateLimitContextDTO('203.0.113.10', 'Mozilla/5.0 claim-device', null, ['device' => 'claim-device']), 'login_protection', $id));
        self::assertTrue($engine->claimPostPunishmentReentry($context, 'login_protection', $id));
    }

    public function testActiveK4BlockUsesRemainingPunishmentTtl(): void
    {
        $clock = new FixedClock();
        $engine = $this->engine($clock);
        $context = $this->context('active-ttl-account', 'active-ttl-device');
        $engine->limit($context, RateLimitCommand::recordFailure('login_protection'));
        $engine->limit($context, RateLimitCommand::recordFailure('login_protection'));
        $issued = $engine->limit($context, RateLimitCommand::recordFailure('login_protection'));
        self::assertSame(60, $issued->retryAfter);

        $clock->setNow($clock->now()->modify('+10 seconds'));
        $active = $engine->limit($context, RateLimitCommand::checkOnly('login_protection'));
        self::assertSame(RateLimitResultDTO::DECISION_HARD_BLOCK, $active->decision);
        self::assertSame(50, $active->retryAfter);
    }

    public function testFirstGenerationHardFromEmptyStatePublishesLifecycle(): void
    {
        $clock = new FixedClock();
        $policy = new class extends LoginProtectionPolicy implements PostPunishmentReentryPolicyInterface {
            public function getName(): string
            {
                return 'first_generation_hard';
            }

            public function getScoreDeltas(): ScoreDeltasDTO
            {
                return new ScoreDeltasDTO(k2_missing_fp: 1, k4_failure: 8);
            }
        };
        $engine = $this->engine($clock, [$policy]);
        $context = $this->context('first-generation-account', 'first-generation-device');
        $hard = $engine->limit($context, RateLimitCommand::recordFailure('first_generation_hard'));

        self::assertSame(RateLimitResultDTO::DECISION_HARD_BLOCK, $hard->decision);
        self::assertSame(2, $hard->blockLevel);
        self::assertSame(60, $hard->retryAfter);
        $clock->setNow($clock->now()->modify('+61 seconds'));
        self::assertNotNull($this->lifecycleState($engine, 'first_generation_hard', 'first-generation-account')?->postPunishmentReentry);
    }

    public function testLegacyCurrentFirstHardMutationPublishesFreshLifecycle(): void
    {
        $clock = new FixedClock();
        $store = new InMemoryRateLimitStore($clock);
        $key = (new \Maatify\RateLimiter\Service\E1AccountScopeKeyDeriver('prod'))->derive('k4', 'login_protection', 'legacy-current-hard', 'test_secret');
        \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $key)->set($key, 5, 86400);
        $engine = $this->engine($clock, [], $store);
        $hard = $engine->limit($this->context('legacy-current-hard', 'legacy-current-device'), RateLimitCommand::recordFailure('login_protection'));

        self::assertSame(RateLimitResultDTO::DECISION_HARD_BLOCK, $hard->decision);
        self::assertSame(60, $hard->retryAfter);
        $clock->setNow($clock->now()->modify('+61 seconds'));
        $state = $this->lifecycleState($engine, 'login_protection', 'legacy-current-hard');
        self::assertNotNull($state);
        self::assertSame(1, $state->generation);
        self::assertNotNull($state->postPunishmentReentry);
    }

    public function testLegacyPreviousFirstHardMutationHandsOffAndPublishesLifecycle(): void
    {
        $clock = new FixedClock();
        $store = new InMemoryRateLimitStore($clock);
        $account = 'legacy-previous-hard';
        $currentKey = (new \Maatify\RateLimiter\Service\E1AccountScopeKeyDeriver('prod'))->derive('k4', 'login_protection', ($account), 'test_secret');
        $previousKey = (new \Maatify\RateLimiter\Service\E1AccountScopeKeyDeriver('prod'))->derive('k4', 'login_protection', ($account), 'previous_secret');
        \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $previousKey)->set($previousKey, 5, 86400);
        $previousBefore = \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $previousKey)->get($previousKey);
        $engine = $this->engine($clock, [], $store, null, 'previous_secret');
        $hard = $engine->limit($this->context($account, 'legacy-previous-device'), RateLimitCommand::recordFailure('login_protection'));

        self::assertSame(RateLimitResultDTO::DECISION_HARD_BLOCK, $hard->decision);
        self::assertSame(60, $hard->retryAfter);
        $clock->setNow($clock->now()->modify('+61 seconds'));
        $state = \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $currentKey)->readGenerationBoundScoreState($currentKey, $previousKey);
        self::assertNotNull($state);
        self::assertSame(GenerationBoundScoreStateDTO::SOURCE_CURRENT, $state->source);
        self::assertSame(1, $state->generation);
        self::assertNotNull($state->postPunishmentReentry);
        self::assertSame($previousBefore?->value, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $previousKey)->get($previousKey)?->value);
        self::assertSame($previousBefore?->updatedAt, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $previousKey)->get($previousKey)?->updatedAt);
    }

    public function testGeneratedPreviousMutationAdvancesGenerationAndPreservesExpiry(): void
    {
        $clock = new FixedClock();
        $store = new InMemoryRateLimitStore($clock);
        $currentKey = 'generated-current';
        $previousKey = 'generated-previous';

        $seed = \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $previousKey)->mutateGenerationBoundScore($previousKey, null, null, 600, 5);
        self::assertTrue($seed->applied);
        self::assertNotNull($seed->state);
        for ($generation = 2; $generation <= 3; $generation++) {
            $seed = \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $previousKey)->mutateGenerationBoundScore($previousKey, null, $seed->state, 86400, 5 + $generation);
            self::assertTrue($seed->applied);
            self::assertSame($generation, $seed->state?->generation);
        }
        $previousBefore = \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $previousKey)->get($previousKey);
        $expiryBefore = \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $previousKey)->expiresAt($previousKey);
        $expected = \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $currentKey)->readGenerationBoundScoreState($currentKey, $previousKey);
        self::assertNotNull($expected);
        self::assertSame(3, $expected->generation);

        $mutation = \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $currentKey)->mutateGenerationBoundScore($currentKey, $previousKey, $expected, 86400, 8);

        self::assertTrue($mutation->applied);
        self::assertNotNull($mutation->state);
        self::assertSame(4, $mutation->state->generation);
        self::assertSame($expiryBefore, $mutation->state->expiresAt);
        self::assertSame($previousBefore?->value, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $previousKey)->get($previousKey)?->value);
        self::assertSame($previousBefore?->updatedAt, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $previousKey)->get($previousKey)?->updatedAt);
        self::assertSame($expiryBefore, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $previousKey)->expiresAt($previousKey));
    }

    public function testInMemoryMutationFencesAuthoritativeExpiry(): void
    {
        $clock = new FixedClock();
        $store = new InMemoryRateLimitStore($clock);
        $first = \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, 'expiry-cas')->mutateGenerationBoundScore('expiry-cas', null, null, 600, 4);
        self::assertTrue($first->applied);
        self::assertNotNull($first->state);

        $stale = new GenerationBoundScoreStateDTO(
            GenerationBoundScoreStateDTO::SOURCE_CURRENT,
            $first->state->value,
            $first->state->updatedAt,
            $first->state->expiresAt + 1,
            $first->state->generation,
        );
        $conflict = \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, 'expiry-cas')->mutateGenerationBoundScore('expiry-cas', null, $stale, 86400, 9);

        self::assertFalse($conflict->applied);
        self::assertSame($first->state->value, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, 'expiry-cas')->get('expiry-cas')?->value);
        self::assertSame($first->state->expiresAt, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, 'expiry-cas')->expiresAt('expiry-cas'));
    }

    public function testKnownDeviceK5OnlyFailureDoesNotAdvanceServedK4Generation(): void
    {
        $clock = new FixedClock();
        $engine = $this->engine($clock);
        $unverified = $this->context('k5-only-account', 'unverified-device');

        $engine->limit($unverified, RateLimitCommand::recordFailure('login_protection'));
        $engine->limit($unverified, RateLimitCommand::recordFailure('login_protection'));
        $engine->limit($unverified, RateLimitCommand::recordFailure('login_protection'));
        $clock->setNow($clock->now()->modify('+601 seconds'));
        $served = $engine->limit($unverified, RateLimitCommand::checkOnly('login_protection'));
        self::assertNotNull($served->metadata?->postPunishmentReentry);
        $before = $this->lifecycleState($engine, 'login_protection', 'k5-only-account');

        $known = new RateLimitContextDTO(
            '198.51.100.10',
            'Mozilla/5.0 lifecycle',
            'k5-only-account',
            ['device' => 'known-device'],
            null,
            false,
            [],
            true,
        );
        $k5Failure = $engine->limit($known, RateLimitCommand::recordFailure('login_protection'));
        self::assertSame(RateLimitResultDTO::DECISION_ALLOW, $k5Failure->decision);
        self::assertNull($k5Failure->metadata?->postPunishmentReentry);
        $after = $this->lifecycleState($engine, 'login_protection', 'k5-only-account');
        self::assertNotNull($before);
        self::assertNotNull($after);
        self::assertNotNull($before->postPunishmentReentry);
        self::assertNotNull($after->postPunishmentReentry);
        self::assertSame($before->generation, $after->generation);
        self::assertSame($before->postPunishmentReentry->id, $after->postPunishmentReentry->id);

        $next = $engine->limit($unverified, RateLimitCommand::recordFailure('login_protection'));
        $nextState = $this->lifecycleState($engine, 'login_protection', 'k5-only-account');
        self::assertNotNull($nextState);
        self::assertSame($before->generation + 1, $nextState->generation);
        self::assertNull($next->metadata?->postPunishmentReentry);
    }

    public function testNewK4GenerationInvalidatesOldLifecycleAndPublishesFreshIdentity(): void
    {
        $clock = new FixedClock();
        $engine = $this->engine($clock);
        $context = $this->context('generation-account', 'generation-device');
        $engine->limit($context, RateLimitCommand::recordFailure('login_protection'));
        $engine->limit($context, RateLimitCommand::recordFailure('login_protection'));
        $engine->limit($context, RateLimitCommand::recordFailure('login_protection'));
        $clock->setNow($clock->now()->modify('+601 seconds'));
        $served = $engine->limit($context, RateLimitCommand::checkOnly('login_protection'));
        $oldId = $served->metadata?->postPunishmentReentry?->id;
        self::assertNotNull($oldId);
        $oldState = $this->lifecycleState($engine, 'login_protection', 'generation-account');

        $freshFailure = $engine->limit($context, RateLimitCommand::recordFailure('login_protection'));
        self::assertNull($freshFailure->metadata?->postPunishmentReentry);
        for ($attempt = 0; $attempt < 3 && $freshFailure->decision !== RateLimitResultDTO::DECISION_HARD_BLOCK; $attempt++) {
            $freshFailure = $engine->limit($context, RateLimitCommand::recordFailure('login_protection'));
        }
        $newState = $this->lifecycleState($engine, 'login_protection', 'generation-account');
        self::assertNotNull($oldState);
        self::assertNotNull($newState);
        self::assertSame($oldState->generation + 1, $newState->generation);
        if ($newState->postPunishmentReentry !== null) {
            self::assertNotSame($oldId, $newState->postPunishmentReentry->id);
        }
        self::assertFalse($engine->claimPostPunishmentReentry($context, 'login_protection', $oldId));
    }

    public function testCustomOptInHasFullLifecycleAndNonOptInDoesNotNeedLifecycle(): void
    {
        $clock = new FixedClock();
        $policy = new class extends LoginProtectionPolicy implements PostPunishmentReentryPolicyInterface {
            public function getName(): string
            {
                return 'custom_reentry';
            }
        };
        $engine = $this->engine($clock, [$policy]);
        $context = $this->context('custom-account', 'custom-device');

        $engine->limit($context, RateLimitCommand::recordFailure('custom_reentry'));
        $engine->limit($context, RateLimitCommand::recordFailure('custom_reentry'));
        $hard = $engine->limit($context, RateLimitCommand::recordFailure('custom_reentry'));
        self::assertSame(RateLimitResultDTO::DECISION_HARD_BLOCK, $hard->decision);
        $clock->setNow($clock->now()->modify('+61 seconds'));
        $served = $engine->limit($context, RateLimitCommand::checkOnly('custom_reentry'));
        self::assertNotNull($served->metadata?->postPunishmentReentry);
        self::assertTrue($engine->claimPostPunishmentReentry($context, 'custom_reentry', $served->metadata->postPunishmentReentry->id));
    }

    public function testMutationAndPublicationConflictsRefreshAndRetryWithFreshState(): void
    {
        $clock = new FixedClock();
        $store = new class ($clock) extends InMemoryRateLimitStore {
            public int $mutationCalls = 0;
            public int $publicationCalls = 0;
            public bool $injectConflict = false;
            /** @var list<int|null> */
            public array $expectedValues = [];
            /** @var list<int> */
            public array $newValues = [];
            /** @var list<int> */
            public array $publicationGenerations = [];

            public function mutateGenerationBoundScore(string $currentKey, ?string $previousKey, ?GenerationBoundScoreStateDTO $expectedState, int $ttlSeconds, int $newValue): GenerationBoundScoreMutationDTO
            {
                if ($this->injectConflict && $this->mutationCalls++ === 0) {
                    $latest = $this->readGenerationBoundScoreState($currentKey, $previousKey);
                    parent::mutateGenerationBoundScore($currentKey, $previousKey, $latest, $ttlSeconds, 8);
                    return new GenerationBoundScoreMutationDTO(false, null);
                }
                $this->expectedValues[] = $expectedState?->value;
                $this->newValues[] = $newValue;

                return parent::mutateGenerationBoundScore($currentKey, $previousKey, $expectedState, $ttlSeconds, $newValue);
            }

            public function blockWithPunishmentLifecycleTracking(string $currentKey, ?string $previousKey, int $expectedGeneration, string $proposedLifecycleId, int $level, int $durationSeconds, int $cycleWindowSeconds, int $cycleThreshold, int $pauseSeconds, int $pauseHistoryRetentionSeconds): PunishmentLifecycleTransitionDTO
            {
                if ($this->injectConflict && $this->publicationCalls++ === 0) {
                    $latest = $this->readGenerationBoundScoreState($currentKey, $previousKey);
                    parent::mutateGenerationBoundScore($currentKey, $previousKey, $latest, 86400, 10);
                    return new PunishmentLifecycleTransitionDTO(false, null, null, null);
                }
                $this->publicationGenerations[] = $expectedGeneration;

                return parent::blockWithPunishmentLifecycleTracking($currentKey, $previousKey, $expectedGeneration, $proposedLifecycleId, $level, $durationSeconds, $cycleWindowSeconds, $cycleThreshold, $pauseSeconds, $pauseHistoryRetentionSeconds);
            }
        };
        $engine = $this->engine($clock, [], $store);
        $context = $this->context('conflict-account', 'conflict-device');

        $engine->limit($context, RateLimitCommand::recordFailure('login_protection'));
        $engine->limit($context, RateLimitCommand::recordFailure('login_protection'));
        $store->injectConflict = true;
        $store->mutationCalls = 0;
        $store->publicationCalls = 0;
        $store->expectedValues = [];
        $store->newValues = [];
        $store->publicationGenerations = [];
        $result = $engine->limit($context, RateLimitCommand::recordFailure('login_protection'));

        self::assertSame(RateLimitResultDTO::DECISION_HARD_BLOCK, $result->decision);
        self::assertSame(2, $store->mutationCalls);
        self::assertSame(2, $store->publicationCalls);
        self::assertSame([8], $store->expectedValues, json_encode(['expected' => $store->expectedValues, 'new' => $store->newValues], JSON_THROW_ON_ERROR));
        self::assertSame([11], $store->newValues);
        self::assertSame([$this->lifecycleState($engine, 'login_protection', 'conflict-account')?->generation], $store->publicationGenerations);
    }

    public function testThreeMutationConflictsReturnTransientHardWithoutCircuitFailure(): void
    {
        $clock = new FixedClock();
        $store = new class ($clock) extends InMemoryRateLimitStore {
            public int $mutationCalls = 0;

            public function mutateGenerationBoundScore(string $currentKey, ?string $previousKey, ?GenerationBoundScoreStateDTO $expectedState, int $ttlSeconds, int $newValue): GenerationBoundScoreMutationDTO
            {
                $this->mutationCalls++;
                return new GenerationBoundScoreMutationDTO(false, null);
            }
        };
        $circuitStore = new InMemoryCircuitBreakerStore();
        $engine = $this->engine($clock, [], $store, $circuitStore);
        $context = $this->context('exhaustion-account', 'exhaustion-device');

        $engine->limit($context, RateLimitCommand::recordFailure('login_protection'));
        $engine->limit($context, RateLimitCommand::recordFailure('login_protection'));
        $store->mutationCalls = 0;
        $result = $engine->limit($context, RateLimitCommand::recordFailure('login_protection'));

        self::assertSame(RateLimitResultDTO::DECISION_HARD_BLOCK, $result->decision);
        self::assertSame(2, $result->blockLevel);
        self::assertSame(1, $result->retryAfter);
        self::assertSame('NORMAL', $result->failureMode);
        self::assertSame('k4_concurrency_conflict', $result->metadata?->cause);
        self::assertSame(3, $store->mutationCalls);
        self::assertSame(0, $circuitStore->saveCount());
    }

    /**
     * Contract change under DEC-029 (#160 step S): the K4 publication budget no
     * longer ends in RateLimitConcurrencyException (transient HARD, retryAfter 1,
     * cause k4_concurrency_conflict) after the request's K4 and K5 writes are
     * committed. Three lost publications are followed by one final attempt (four
     * calls at most); if that is also lost, the decision of the written state is
     * returned with cause k4_publication_deferred and the block is left to the
     * next successful publisher.
     */
    public function testExhaustedPublicationIsDeferredWithoutCircuitFailure(): void
    {
        $clock = new FixedClock();
        $store = new ScriptedPublicationRateLimitStore($clock);
        $circuitStore = new InMemoryCircuitBreakerStore();
        $engine = $this->engine($clock, [], $store, $circuitStore);
        $context = $this->context('publication-exhaustion-account', 'publication-exhaustion-device');

        $engine->limit($context, RateLimitCommand::recordFailure('login_protection'));
        $engine->limit($context, RateLimitCommand::recordFailure('login_protection'));
        $store->arm(PHP_INT_MAX);
        $result = $engine->limit($context, RateLimitCommand::recordFailure('login_protection'));

        self::assertSame(RateLimitResultDTO::DECISION_HARD_BLOCK, $result->decision);
        self::assertSame(2, $result->blockLevel);
        self::assertSame(60, $result->retryAfter);
        self::assertSame('NORMAL', $result->failureMode);
        self::assertSame('k4_publication_deferred', $result->metadata?->cause);
        self::assertSame(4, $store->publicationCalls);
        self::assertSame(0, $circuitStore->saveCount());
    }

    /**
     * D100: when a K4 generation-bound mutation retries after a concurrent
     * expiry/clear makes the authoritative lifecycle snapshot null, the retry
     * must calculate from an empty base (0 + delta), not resurrect the earlier
     * raw score snapshot.
     */
    public function testD100RetryAfterConcurrentExpiryUsesEmptyBaseInsteadOfStaleRawSnapshot(): void
    {
        $clock = new FixedClock();
        $store = new class ($clock) extends InMemoryRateLimitStore {
            public bool $armConflictExpiry = false;
            public int $mutationAttempts = 0;

            public function __construct(private readonly FixedClock $mutableClock)
            {
                parent::__construct($mutableClock);
            }

            public function mutateGenerationBoundScore(
                string $currentKey,
                ?string $previousKey,
                ?GenerationBoundScoreStateDTO $expectedState,
                int $ttlSeconds,
                int $newValue,
            ): \Maatify\RateLimiter\DTO\GenerationBoundScoreMutationDTO {
                $this->mutationAttempts++;
                if ($this->armConflictExpiry && $this->mutationAttempts === 1) {
                    // Simulate concurrent expiry: advance clock past the 60s
                    // logical expiry (elapsed = 61s < 600s account decay interval,
                    // so decay = 0) before the retry re-reads null.
                    $this->mutableClock->setNow($this->mutableClock->now()->modify('+61 seconds'));

                    return new \Maatify\RateLimiter\DTO\GenerationBoundScoreMutationDTO(false, null);
                }

                return parent::mutateGenerationBoundScore($currentKey, $previousKey, $expectedState, $ttlSeconds, $newValue);
            }
        };

        $engine = $this->engine($clock, [], $store);
        $context = $this->context('d100-retry-account', 'd100-retry-device');

        // Seed a live generation-bound K4 = 3 with 60s logical TTL.
        $k4Key = (new \Maatify\RateLimiter\Service\E1AccountScopeKeyDeriver('prod'))->derive('k4', 'login_protection', 'd100-retry-account', 'test_secret');
        $seeded = \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $k4Key)
            ->mutateGenerationBoundScore($k4Key, null, null, 60, 3);
        self::assertTrue($seeded->applied);

        // Arm concurrent expiry on the next failure's first mutation attempt.
        $store->mutationAttempts = 0;
        $store->armConflictExpiry = true;

        // Initial read observes raw K4 = 3; attempt 1 loses and clock advances +61s
        // (logically expired, decay = 0); attempt 2 reads expected = null -> must
        // write 0 + 3 = 3 (ALLOW), not resurrect 3 + 3 = 6 (SOFT_BLOCK).
        $result = $engine->limit($context, RateLimitCommand::recordFailure('login_protection'));
        self::assertSame(2, $store->mutationAttempts);
        self::assertSame(RateLimitResultDTO::DECISION_ALLOW, $result->decision);

        $state = $this->lifecycleState($engine, 'login_protection', 'd100-retry-account');
        self::assertNotNull($state);
        self::assertSame(3, $state->value);
        self::assertSame(1, $state->generation);
    }

    public function testConsumedLifecycleIdentityCannotBeClaimedAgainAcrossOuterSecretRotation(): void
    {
        $clock = new FixedClock();
        $store = new InMemoryRateLimitStore($clock);
        $correlation = new StatefulInMemoryCorrelationStore($clock);
        $circuit = new InMemoryCircuitBreakerStore();
        $signals = new RecordingFailureSignalEmitter();

        $oldRuntime = (new \Maatify\RateLimiter\Builder\RateLimiterBuilder(
            new \Maatify\RateLimiter\Config\RateLimiterConfig('previous_secret', 'previous_fp', 'prod'),
            $store,
            $correlation,
            $circuit,
            $signals,
        ))->withClock($clock)->build();

        $rotatedRuntime = (new \Maatify\RateLimiter\Builder\RateLimiterBuilder(
            new \Maatify\RateLimiter\Config\RateLimiterConfig('current_secret', 'current_fp', 'prod', 'previous_secret', 'previous_fp'),
            $store,
            $correlation,
            $circuit,
            $signals,
        ))->withClock($clock)->build();

        // 1. Claim before outer-secret rotation, then replay after rotation -> must return false.
        $claimedCtx = $this->context('d61-rotated-claimed', 'device-1');
        for ($i = 0; $i < 3; $i++) {
            $oldRuntime->limit($claimedCtx, RateLimitCommand::recordFailure('login_protection'));
        }
        $blocked = $oldRuntime->limit($claimedCtx, RateLimitCommand::checkOnly('login_protection'));
        self::assertSame(RateLimitResultDTO::DECISION_HARD_BLOCK, $blocked->decision);
        $clock->setNow($clock->now()->modify('+' . ((int) $blocked->retryAfter + 1) . ' seconds'));

        $afterBlock = $oldRuntime->limit($claimedCtx, RateLimitCommand::checkOnly('login_protection'));
        $reentry = $afterBlock->metadata?->postPunishmentReentry;
        self::assertNotNull($reentry);
        self::assertTrue($oldRuntime->claimPostPunishmentReentry($claimedCtx, 'login_protection', $reentry->id));
        self::assertFalse($rotatedRuntime->claimPostPunishmentReentry($claimedCtx, 'login_protection', $reentry->id));

        // 2. Positive control: unclaimed Previous evidence after rotation claims once, then false.
        $unclaimedCtx = new RateLimitContextDTO('198.51.100.11', 'Mozilla/5.0 lifecycle', 'd61-rotated-unclaimed', ['device' => 'device-2']);
        for ($i = 0; $i < 3; $i++) {
            $oldRuntime->limit($unclaimedCtx, RateLimitCommand::recordFailure('login_protection'));
        }
        $blocked2 = $rotatedRuntime->limit($unclaimedCtx, RateLimitCommand::checkOnly('login_protection'));
        self::assertSame(RateLimitResultDTO::DECISION_HARD_BLOCK, $blocked2->decision);
        $clock->setNow($clock->now()->modify('+' . ((int) $blocked2->retryAfter + 1) . ' seconds'));

        $afterBlock2 = $rotatedRuntime->limit($unclaimedCtx, RateLimitCommand::checkOnly('login_protection'));
        $reentry2 = $afterBlock2->metadata?->postPunishmentReentry;
        self::assertNotNull($reentry2);
        self::assertTrue($rotatedRuntime->claimPostPunishmentReentry($unclaimedCtx, 'login_protection', $reentry2->id));
        self::assertFalse($rotatedRuntime->claimPostPunishmentReentry($unclaimedCtx, 'login_protection', $reentry2->id));

        // 3. Distinct lifecycle after real mutation on Current succeeds despite claimed Previous marker.
        for ($i = 0; $i < 3; $i++) {
            $rotatedRuntime->limit($claimedCtx, RateLimitCommand::recordFailure('login_protection'));
        }
        $blocked3 = $rotatedRuntime->limit($claimedCtx, RateLimitCommand::checkOnly('login_protection'));
        self::assertSame(RateLimitResultDTO::DECISION_HARD_BLOCK, $blocked3->decision);
        $clock->setNow($clock->now()->modify('+' . ((int) $blocked3->retryAfter + 1) . ' seconds'));

        $afterBlock3 = $rotatedRuntime->limit($claimedCtx, RateLimitCommand::checkOnly('login_protection'));
        $reentry3 = $afterBlock3->metadata?->postPunishmentReentry;
        self::assertNotNull($reentry3);
        self::assertNotSame($reentry->id, $reentry3->id);
        self::assertTrue($rotatedRuntime->claimPostPunishmentReentry($claimedCtx, 'login_protection', $reentry3->id));
        self::assertFalse($rotatedRuntime->claimPostPunishmentReentry($claimedCtx, 'login_protection', $reentry3->id));
    }

    /** @param list<\Maatify\RateLimiter\Config\BlockPolicyInterface> $extraPolicies */
    private function engine(FixedClock $clock, array $extraPolicies = [], ?InMemoryRateLimitStore $store = null, ?InMemoryCircuitBreakerStore $circuitStore = null, ?string $previousSecret = null): RateLimiterEngine
    {
        $store ??= new InMemoryRateLimitStore($clock);
        $correlation = new StatefulInMemoryCorrelationStore($clock);
        $signals = new RecordingFailureSignalEmitter();
        $pipeline = new EvaluationPipeline(
            $store,
            $correlation,
            new DecayCalculator($clock),
            'test_secret',
            'prod',
            $clock,
            $clock,
            null,
            null,
            $previousSecret,
        );

        return new RateLimiterEngine(
            new DeviceIdentityResolver(new FingerprintHasher('test_secret')),
            $pipeline,
            new CircuitBreaker($circuitStore ?? new InMemoryCircuitBreakerStore(), $signals, $clock),
            new FailureModeResolver(),
            $signals,
            $clock,
            array_merge([new LoginProtectionPolicy(), new OtpProtectionPolicy()], $extraPolicies),
        );
    }

    private function context(string $account, string $device): RateLimitContextDTO
    {
        return new RateLimitContextDTO('198.51.100.10', 'Mozilla/5.0 lifecycle', $account, ['device' => $device]);
    }

    private function lifecycleState(RateLimiterEngine $engine, string $policy, string $account): ?GenerationBoundScoreStateDTO
    {
        $pipelineReflection = new \ReflectionProperty($engine, 'pipeline');
        /** @var EvaluationPipeline $pipeline */
        $pipeline = $pipelineReflection->getValue($engine);
        $storeReflection = new \ReflectionProperty($pipeline, 'store');
        /** @var InMemoryRateLimitStore $store */
        $store = $storeReflection->getValue($pipeline);
        $key = (new \Maatify\RateLimiter\Service\E1AccountScopeKeyDeriver('prod'))->derive('k4', ($policy), ($account), 'test_secret');

        return \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $key)->readGenerationBoundScoreState($key, null);
    }
}
