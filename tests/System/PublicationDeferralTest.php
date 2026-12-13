<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Tests\System;

use Maatify\RateLimiter\Command\RateLimitCommand;
use Maatify\RateLimiter\Config\LoginProtectionPolicy;
use Maatify\RateLimiter\Config\OtpProtectionPolicy;
use Maatify\RateLimiter\DTO\RateLimitContextDTO;
use Maatify\RateLimiter\DTO\RateLimitResultDTO;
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

/**
 * DEC-029 (#160 step S): no RateLimitConcurrencyException after the request's
 * K4 mutation and K5 increment are committed. The K4 punishment publication
 * makes at most four calls (three plus one final attempt on the re-read
 * generation); a publication that is still not applied is deferred to the next
 * successful publisher and the decision of the written state is returned with
 * the cause `k4_publication_deferred`.
 *
 * Every scenario is the third `login_protection` failure of one account, run
 * on a scripted store and on an unscripted control store; the state written by
 * the request is compared with the control.
 */
final class PublicationDeferralTest extends TestCase
{
    private const ACCOUNT = 'deferral-account';
    private const DEVICE = 'deferral-device';
    private const MIXED_ACCOUNT = 'deferral-mixed-account';
    /** Between two failures of the mixed scenario every block it wrote (at most L3, 300 s) has expired. */
    private const MIXED_STEP_SECONDS = 301;

    public function testExhaustedPublicationIsDeferredWithoutExceptionAndKeepsTheBlockDecision(): void
    {
        $control = $this->controlRun();
        [$pipeline, $store, $clock] = $this->pipelineScenario();
        $store->arm(PHP_INT_MAX);

        $result = $this->failure($pipeline);

        self::assertSame(RateLimitResultDTO::DECISION_HARD_BLOCK, $result->decision);
        self::assertSame($control['result']->blockLevel, $result->blockLevel);
        self::assertSame($control['result']->retryAfter, $result->retryAfter);
        self::assertSame(2, $result->blockLevel);
        self::assertSame(60, $result->retryAfter);
        self::assertSame('k4_publication_deferred', $result->metadata?->cause);
        self::assertSame('k4_publication_deferred', $result->metadata->context?->reason);
        self::assertSame('k4', $result->metadata->context->scope);
        self::assertSame(4, $store->publicationCalls);
        self::assertSame(3, $store->snapshotReadsAfterLoss);
        self::assertSame($control['scores'], $this->scores($store));
        self::assertSame([], array_diff_key($this->blocks($store), $control['blocks']), 'no block beyond the control');
        self::assertNotSame($control['blocks'], $this->blocks($store), 'the K4 block itself is deferred');
        unset($clock);
    }

    public function testDeferredRequestThroughTheEngineDoesNotReachTheConcurrencyCatch(): void
    {
        $clock = new FixedClock();
        $store = new ScriptedPublicationRateLimitStore($clock);
        $circuit = new InMemoryCircuitBreakerStore();
        $engine = $this->engine($clock, $store, $circuit);
        $context = $this->context();
        $engine->limit($context, RateLimitCommand::recordFailure('login_protection'));
        $engine->limit($context, RateLimitCommand::recordFailure('login_protection'));
        $store->arm(PHP_INT_MAX);

        $result = $engine->limit($context, RateLimitCommand::recordFailure('login_protection'));

        self::assertSame(RateLimitResultDTO::DECISION_HARD_BLOCK, $result->decision);
        self::assertSame(2, $result->blockLevel);
        self::assertSame(60, $result->retryAfter);
        self::assertSame('NORMAL', $result->failureMode);
        self::assertSame('k4_publication_deferred', $result->metadata?->cause);
        self::assertNotSame('k4_concurrency_conflict', $result->metadata->cause);
        self::assertSame(0, $circuit->saveCount());
    }

    public function testDeferredK4StillPublishesTheRemainingBlocks(): void
    {
        // The third login failure carries a single block, so the ordering of
        // K4 before another key is built directly: one winning candidate whose
        // persistence names the lifecycle-eligible K4 key first, then K5.
        [$pipeline, $store] = $this->pipelineScenario();
        $store->arm(PHP_INT_MAX);
        $this->failure($pipeline);
        $k4Key = $this->controlRun()['k4Key'];
        $k5Key = (new \Maatify\RateLimiter\Service\E1AccountScopeKeyDeriver('prod'))->derive('k5', 'login_protection', (self::ACCOUNT), 'test_secret', (self::DEVICE));
        $generation = \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $k4Key)->readGenerationBoundScoreState($k4Key, null)?->generation;
        self::assertNotNull($generation);
        (new \ReflectionProperty($pipeline, 'lifecycleEligibleKeys'))->setValue($pipeline, [$k4Key => $generation]);
        (new \ReflectionProperty($pipeline, 'accountScopedKeys'))->setValue($pipeline, [$k4Key => true]);
        $store->arm(PHP_INT_MAX);
        $candidate = [
            'decision' => RateLimitResultDTO::DECISION_HARD_BLOCK,
            'level' => 2,
            'retryAfter' => 60,
            'source' => 'test',
            'persistence' => [
                ['key' => $k4Key, 'previousKey' => null, 'level' => 2, 'duration' => 60],
                ['key' => $k5Key, 'previousKey' => null, 'level' => 2, 'duration' => 60],
            ],
            'scopes' => ['account'],
        ];

        (new \ReflectionMethod($pipeline, 'persistWinningCandidates'))->invoke(
            $pipeline,
            new LoginProtectionPolicy(),
            [$candidate],
            RateLimitResultDTO::DECISION_HARD_BLOCK,
        );

        $blocks = $this->blocks($store);
        self::assertSame(1, $blocks[$k4Key] ?? null, 'the L2 K4 block is deferred; only the earlier L1 block remains');
        self::assertSame(2, $blocks[$k5Key] ?? null, 'the K5 block is published after the deferred K4');
    }

    public function testFinalAttemptAppliesAfterThreeLostPublications(): void
    {
        $control = $this->controlRun();
        [$pipeline, $store] = $this->pipelineScenario();
        $store->arm(3);

        $result = $this->failure($pipeline);

        self::assertSame(RateLimitResultDTO::DECISION_HARD_BLOCK, $result->decision);
        self::assertSame(2, $result->blockLevel);
        self::assertSame(60, $result->retryAfter);
        self::assertNull($result->metadata?->cause);
        self::assertSame(4, $store->publicationCalls);
        self::assertSame($control['blocks'], $this->blocks($store));
        self::assertSame($control['scores'], $this->scores($store));
    }

    public function testLevelFallingBelowTwoAfterTheReadReturnsTheDecisionOfThatStateWithoutException(): void
    {
        [$pipeline, $store] = $this->pipelineScenario();
        $store->arm(PHP_INT_MAX, ScriptedPublicationRateLimitStore::AFTER_LOSS_LEVEL_DROP);

        $result = $this->failure($pipeline);

        // The only candidate of this request was the K4 one (K5 is not a
        // candidate for an unverified device), so the state decides ALLOW.
        self::assertSame(RateLimitResultDTO::DECISION_ALLOW, $result->decision);
        self::assertSame(0, $result->blockLevel);
        self::assertSame(0, $result->retryAfter);
        self::assertNull($result->metadata?->cause, 'a dropped K4 is not a deferred publication');
        self::assertSame(1, $store->publicationCalls);
        self::assertLessThan(2, $this->blocksOfKey($store, $this->controlRun()['k4Key'])[$this->controlRun()['k4Key']] ?? 0, 'no L2 K4 block');
    }

    public function testNoReadableSnapshotIsDeferredLikeAnExhaustedBudget(): void
    {
        $control = $this->controlRun();
        [$pipeline, $store] = $this->pipelineScenario();
        $store->arm(PHP_INT_MAX, ScriptedPublicationRateLimitStore::AFTER_LOSS_NO_SNAPSHOT);

        $result = $this->failure($pipeline);

        self::assertSame(RateLimitResultDTO::DECISION_HARD_BLOCK, $result->decision);
        self::assertSame(2, $result->blockLevel);
        self::assertSame(60, $result->retryAfter);
        self::assertSame('k4_publication_deferred', $result->metadata?->cause);
        self::assertSame($control['scores'], $this->scores($store));
        self::assertSame(1, $store->publicationCalls);
    }

    public function testDeferralNeverAffectsMoreThanOneK4Key(): void
    {
        // LT-S-07: one logical K4 key per request. The pipeline keeps a single
        // lifecycle-eligible key, so one cause is enough.
        [$pipeline, $store] = $this->pipelineScenario();
        $store->arm(PHP_INT_MAX);
        $this->failure($pipeline);
        $pipelineReflection = new \ReflectionProperty($pipeline, 'lifecycleEligibleKeys');
        $eligible = $pipelineReflection->getValue($pipeline);
        self::assertIsArray($eligible);
        self::assertCount(1, $eligible);
    }

    /**
     * F-172-02 (DEC-029 P3): after a lost publication the re-read K4 level is 0
     * (b2), K4 is dropped, and the decision is the one the same request makes
     * without any K4 contribution — the twelve failures of k5OnlyControlRun().
     * The mixed candidate keeps K5's own retryAfter, not the kept block's
     * ladder duration.
     */
    public function testDroppedK4InAMixedCandidateDecidesAsTheSameRequestWithoutK4(): void
    {
        $control = $this->mixedControlRun();
        $k5Only = $this->k5OnlyControlRun();
        [$pipeline, $store] = $this->mixedScenario();
        $store->arm(PHP_INT_MAX, ScriptedPublicationRateLimitStore::AFTER_LOSS_LEVEL_DROP);

        $result = $this->mixedFailure($pipeline);

        self::assertSame(RateLimitResultDTO::DECISION_HARD_BLOCK, $result->decision);
        self::assertSame(2, $result->blockLevel, 'the K5 level');
        self::assertSame($k5Only->decision, $result->decision);
        self::assertSame($k5Only->blockLevel, $result->blockLevel);
        self::assertSame($k5Only->retryAfter, $result->retryAfter, 'the decision of the same request without K4');
        self::assertNull($result->metadata?->cause, 'a dropped K4 is not a deferred publication');
        self::assertSame(1, $store->publicationCalls);
        self::assertSame(2, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $control['k5Key'])->checkBlock($control['k5Key'])?->level, 'the K5 block is published');
        self::assertNull(\Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $control['k4Key'])->checkBlock($control['k4Key']), 'no K4 block is published');
        $scores = $this->scores($store);
        self::assertSame(0, $scores[$control['k4Key']] ?? null, 'K4 is what the scripted concurrent writer left');
        unset($scores[$control['k4Key']], $control['scores'][$control['k4Key']]);
        self::assertSame($control['scores'], $scores, 'nothing else written after the loss');
    }

    /**
     * F-172-02, the other direction: when the mixed candidate's retryAfter came
     * from K4 (longer than K5's), dropping K4 drops it too. The candidate ends
     * with K5's own retryAfter — neither K4's nor the ladder duration.
     */
    public function testDroppingK4FromAMixedCandidateKeepsK5sOwnRetryAfter(): void
    {
        [$pipeline] = $this->pipelineScenario();
        $candidate = [
            'decision' => RateLimitResultDTO::DECISION_HARD_BLOCK,
            'level' => 3,
            'retryAfter' => 1800,
            'source' => 'score_update',
            'persistence' => [
                ['key' => 'k4-key', 'previousKey' => null, 'level' => 3, 'duration' => 300, 'retryAfter' => 1800],
                ['key' => 'k5-key', 'previousKey' => null, 'level' => 2, 'duration' => 60, 'retryAfter' => 900],
            ],
            'scopes' => ['account', 'device'],
        ];

        $remaining = (new \ReflectionMethod($pipeline, 'withoutDroppedK4Contribution'))->invoke($pipeline, [$candidate], ['k4-key']);

        self::assertIsArray($remaining);
        self::assertCount(1, $remaining);
        self::assertIsArray($remaining[0]);
        self::assertSame(RateLimitResultDTO::DECISION_HARD_BLOCK, $remaining[0]['decision']);
        self::assertSame(2, $remaining[0]['level'], 'the level of the kept K5 entry');
        self::assertSame(900, $remaining[0]['retryAfter'], "K5's own retryAfter, not K4's 1800 nor the ladder's 60");
    }

    /**
     * The mixed shape: one candidate persisting both K4 and K5 (EvaluationPipeline
     * L1983–L2003). A known device on an untrusted session that has spent the
     * known-device allowance scores K5 and K4 in the same failure; the twelfth
     * failure of mixedScenario() carries K4 at lifecycle L3 and K5 at L2.
     */
    public function testMixedCandidateWithoutLossBlocksAtTheK4LevelAndPublishesBoth(): void
    {
        $control = $this->mixedControlRun();
        [$pipeline, $store] = $this->mixedScenario();

        $result = $this->mixedFailure($pipeline);

        self::assertSame(RateLimitResultDTO::DECISION_HARD_BLOCK, $result->decision);
        self::assertSame(3, $result->blockLevel, 'the K4 level, the higher of the two');
        self::assertSame($control['result']->retryAfter, $result->retryAfter);
        self::assertNull($result->metadata?->cause);
        self::assertSame(3, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $control['k4Key'])->checkBlock($control['k4Key'])?->level);
        self::assertSame(2, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $control['k5Key'])->checkBlock($control['k5Key'])?->level);
        self::assertSame($control['scores'], $this->scores($store));
    }

    public function testDeferredK4InAMixedCandidateKeepsTheDecisionAndPublishesK5(): void
    {
        $control = $this->mixedControlRun();
        [$pipeline, $store] = $this->mixedScenario();
        $store->arm(PHP_INT_MAX);

        $result = $this->mixedFailure($pipeline);

        self::assertSame(RateLimitResultDTO::DECISION_HARD_BLOCK, $result->decision);
        self::assertSame(3, $result->blockLevel);
        self::assertSame($control['result']->retryAfter, $result->retryAfter);
        self::assertSame('k4_publication_deferred', $result->metadata?->cause);
        self::assertSame('k4_publication_deferred', $result->metadata->context?->reason);
        self::assertSame('k4', $result->metadata->context->scope);
        self::assertSame(4, $store->publicationCalls);
        self::assertSame(3, $store->snapshotReadsAfterLoss);
        self::assertSame(2, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $control['k5Key'])->checkBlock($control['k5Key'])?->level, 'LT-S-06: the remaining blocks are published');
        self::assertNull(\Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $control['k4Key'])->checkBlock($control['k4Key']), 'the K4 block is deferred');
        self::assertSame($control['scores'], $this->scores($store));
    }

    /**
     * D101: when a mixed score_update candidate (K4 HARD L2 + K5 SOFT L1) has
     * its K4 contribution dropped under DEC-029 P2(b2)/P3, the surviving
     * K5-only SOFT_BLOCK must record exactly one event on the device watcher
     * and zero on the account watcher (DEC-026).
     */
    public function testD101DroppedK4InMixedHardAndSoftK5RecordsDeviceWatcherOnly(): void
    {
        $k5OnlyOracle = $this->k5OnlyHardK4SoftK5OracleRun();
        [$pipeline, $store, $correlation, $keys, $clock] = $this->mixedHardK4SoftK5Scenario();
        $store->arm(PHP_INT_MAX, ScriptedPublicationRateLimitStore::AFTER_LOSS_LEVEL_DROP);

        $result = $this->mixedFailure($pipeline);

        self::assertSame(RateLimitResultDTO::DECISION_SOFT_BLOCK, $k5OnlyOracle->decision);
        self::assertSame(1, $k5OnlyOracle->blockLevel);
        self::assertSame(300, $k5OnlyOracle->retryAfter);
        self::assertSame($k5OnlyOracle->decision, $result->decision);
        self::assertSame($k5OnlyOracle->blockLevel, $result->blockLevel);
        self::assertSame($k5OnlyOracle->retryAfter, $result->retryAfter, 'DEC-029 P3: surviving K5-only retryAfter must match independent K5-only oracle exactly');
        self::assertNull($result->metadata?->cause);
        $k5Block = \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $keys['k5Key'])->checkBlock($keys['k5Key']);
        self::assertNotNull($k5Block);
        self::assertSame(1, $k5Block->level);
        self::assertSame($clock->now()->getTimestamp() + 15, $k5Block->expiresAt);
        self::assertNull(\Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $keys['k4Key'])->checkBlock($keys['k4Key']));
        self::assertSame(0, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($correlation, $keys['accountWatcher'])->getWatchFlag($keys['accountWatcher']), 'K5-only SOFT after dropped K4 must not increment account watcher');
        self::assertSame(1, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($correlation, $keys['deviceWatcher'])->getWatchFlag($keys['deviceWatcher']), 'K5-only SOFT after dropped K4 must record once on device watcher');
    }

    /**
     * D101 negative control: when K4 is dropped from the mixed candidate but
     * an independent account-scoped SOFT candidate still participates in the
     * final decision, the watcher write must remain on the account watcher.
     */
    public function testD101DroppedK4WithIndependentAccountSoftStillRecordsAccountWatcher(): void
    {
        [$pipeline, $store, $correlation, $keys] = $this->mixedHardK4SoftK5Scenario();
        $policy = new class extends LoginProtectionPolicy {
            public function getScoreThresholds(): \Maatify\RateLimiter\DTO\PolicyThresholdsDTO
            {
                $base = parent::getScoreThresholds();

                return new \Maatify\RateLimiter\DTO\PolicyThresholdsDTO(
                    k1: new \Maatify\RateLimiter\DTO\ScoreThresholdsDTO(10, 20, 30),
                    k4: $base->k4,
                    k5: $base->k5,
                );
            }
        };
        // Seed an independent K1 SOFT score (default L1 = 10) so an independent
        // account-scoped SOFT candidate participates alongside K5 after K4 drop.
        $k1Key = (new \Maatify\RateLimiter\Service\NonAccountScopeKeyDeriver('prod'))->deriveK1(
            'login_protection',
            \Maatify\RateLimiter\Service\SourcePrefix::of('198.51.100.10'),
            'test_secret',
        );
        $store->set($k1Key, 10, 86400);
        $store->arm(PHP_INT_MAX, ScriptedPublicationRateLimitStore::AFTER_LOSS_LEVEL_DROP);

        $result = $this->mixedFailure($pipeline, $policy);

        self::assertSame(RateLimitResultDTO::DECISION_SOFT_BLOCK, $result->decision);
        self::assertSame(1, $result->blockLevel);
        self::assertNull($result->metadata?->cause);
        self::assertSame(1, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $keys['k5Key'])->checkBlock($keys['k5Key'])?->level);
        self::assertNull(\Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $keys['k4Key'])->checkBlock($keys['k4Key']));
        self::assertSame(1, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($correlation, $keys['accountWatcher'])->getWatchFlag($keys['accountWatcher']), 'independent account SOFT must keep watcher attribution on account');
        self::assertSame(0, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($correlation, $keys['deviceWatcher'])->getWatchFlag($keys['deviceWatcher']));
    }

    /**
     * D101 positive control: when K4 publication is deferred (not dropped),
     * the HARD_BLOCK decision and deferred metadata are preserved and neither
     * SOFT watcher is incremented.
     */
    public function testD101DeferredK4InMixedHardAndSoftK5KeepsHardDecisionAndTouchesNeitherWatcher(): void
    {
        [$pipeline, $store, $correlation, $keys] = $this->mixedHardK4SoftK5Scenario();
        $store->arm(PHP_INT_MAX);

        $result = $this->mixedFailure($pipeline);

        self::assertSame(RateLimitResultDTO::DECISION_HARD_BLOCK, $result->decision);
        self::assertSame(2, $result->blockLevel);
        self::assertSame('k4_publication_deferred', $result->metadata?->cause);
        self::assertSame(1, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $keys['k5Key'])->checkBlock($keys['k5Key'])?->level);
        self::assertNull(\Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $keys['k4Key'])->checkBlock($keys['k4Key']));
        self::assertSame(0, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($correlation, $keys['accountWatcher'])->getWatchFlag($keys['accountWatcher']));
        self::assertSame(0, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($correlation, $keys['deviceWatcher'])->getWatchFlag($keys['deviceWatcher']));
    }

    /**
     * Independent K5-only oracle for the eleventh failure of
     * mixedHardK4SoftK5Scenario(): same keys, deltas, thresholds and clock
     * steps with known-device allowance disabled so K4 never scores.
     */
    private function k5OnlyHardK4SoftK5OracleRun(): RateLimitResultDTO
    {
        $policy = new class extends LoginProtectionPolicy {
            public function getKnownDeviceAccountAllowance(): ?int
            {
                return null;
            }
        };
        $clock = new FixedClock();
        $store = new InMemoryRateLimitStore($clock);
        $pipeline = $this->pipeline($clock, $store);
        for ($failure = 1; $failure <= 8; $failure++) {
            $this->mixedFailure($pipeline, $policy);
            if ($failure < 8) {
                $clock->setNow($clock->now()->modify('+600 seconds'));
            }
        }
        $this->mixedFailure($pipeline, $policy);
        $this->mixedFailure($pipeline, $policy);
        $clock->setNow($clock->now()->modify('+16 seconds'));

        return $this->mixedFailure($pipeline, $policy);
    }

    /**
     * Run 10 setup failures on a known device (untrusted session) to reach
     * K4 = 6 and K5 = 6 in the store (failure #10 records a setup watcher
     * event on the setup correlation store), then attach a fresh correlation
     * store so failure #11's own watcher write delta starts from [0, 0] when
     * K4 reaches 9 (HARD L2, lifecycle) and K5 reaches 8 (SOFT L1, decay
     * retryAfter = 300 s > ladder 15 s) in one mixed candidate.
     *
     * @return array{0: EvaluationPipeline, 1: ScriptedPublicationRateLimitStore, 2: StatefulInMemoryCorrelationStore, 3: array{k4Key: string, k5Key: string, accountWatcher: string, deviceWatcher: string}, 4: FixedClock}
     */
    private function mixedHardK4SoftK5Scenario(): array
    {
        $clock = new FixedClock();
        $store = new ScriptedPublicationRateLimitStore($clock);
        $correlation = new StatefulInMemoryCorrelationStore($clock);
        $pipeline = $this->pipelineWithCorrelation($clock, $store, $correlation);

        // Failures 1-8 exhaust the known-device allowance (8) while keeping K5 = 2 via 600 s decay steps.
        for ($failure = 1; $failure <= 8; $failure++) {
            $step = $this->mixedFailure($pipeline);
            self::assertSame(RateLimitResultDTO::DECISION_ALLOW, $step->decision);
            if ($failure < 8) {
                $clock->setNow($clock->now()->modify('+600 seconds'));
            }
        }
        // Failure 9: K5 = 4 (ALLOW), K4 = 3 (ALLOW).
        $ninth = $this->mixedFailure($pipeline);
        self::assertSame(RateLimitResultDTO::DECISION_ALLOW, $ninth->decision);
        // Failure 10: K5 = 6 (ALLOW), K4 = 6 (L1 SOFT). Advance 16 s past L1 block (15 s).
        $tenth = $this->mixedFailure($pipeline);
        self::assertSame(RateLimitResultDTO::DECISION_SOFT_BLOCK, $tenth->decision);
        $clock->setNow($clock->now()->modify('+16 seconds'));

        $fingerprint = (new DeviceIdentityResolver(new FingerprintHasher('test_secret')))->resolve($this->mixedContext())->fingerprintHash;
        self::assertNotNull($fingerprint);
        $deriver = new \Maatify\RateLimiter\Service\E1AccountScopeKeyDeriver('prod');
        $accountWatcher = $deriver->derive('aux.anti_equilibrium', 'login_protection', self::MIXED_ACCOUNT, 'test_secret');
        $deviceWatcher = $deriver->derive('aux.anti_equilibrium_device', 'login_protection', self::MIXED_ACCOUNT, 'test_secret', $fingerprint);
        // Attach a fresh correlation store for failure #11 so its watcher delta starts at [0, 0]
        // while keeping the exact K4 = 6, K5 = 6 store state.
        $freshCorrelation = new StatefulInMemoryCorrelationStore($clock);
        $pipeline = $this->pipelineWithCorrelation($clock, $store, $freshCorrelation);

        $keys = [
            'k4Key' => $deriver->derive('k4', 'login_protection', self::MIXED_ACCOUNT, 'test_secret'),
            'k5Key' => $deriver->derive('k5', 'login_protection', self::MIXED_ACCOUNT, 'test_secret', $fingerprint),
            'accountWatcher' => $accountWatcher,
            'deviceWatcher' => $deviceWatcher,
        ];

        return [$pipeline, $store, $freshCorrelation, $keys, $clock];
    }

    private function pipelineWithCorrelation(
        FixedClock $clock,
        InMemoryRateLimitStore $store,
        StatefulInMemoryCorrelationStore $correlation,
    ): EvaluationPipeline {
        return new EvaluationPipeline(
            $store,
            $correlation,
            new DecayCalculator($clock),
            'test_secret',
            'prod',
            $clock,
            $clock,
            null,
            null,
            null,
        );
    }

    /** @return array{0: EvaluationPipeline, 1: ScriptedPublicationRateLimitStore, 2: FixedClock} */
    private function pipelineScenario(): array
    {
        $clock = new FixedClock();
        $store = new ScriptedPublicationRateLimitStore($clock);
        $pipeline = $this->pipeline($clock, $store);
        $this->failure($pipeline);
        $this->failure($pipeline);

        return [$pipeline, $store, $clock];
    }

    /** @return array{result: RateLimitResultDTO, scores: array<string, int>, blocks: array<string, int>, k4Key: string} */
    private function controlRun(): array
    {
        $clock = new FixedClock();
        $store = new InMemoryRateLimitStore($clock);
        $pipeline = $this->pipeline($clock, $store);
        $this->failure($pipeline);
        $this->failure($pipeline);
        $result = $this->failure($pipeline);

        return [
            'result' => $result,
            'scores' => $this->scores($store),
            'blocks' => $this->blocks($store),
            'k4Key' => (new \Maatify\RateLimiter\Service\E1AccountScopeKeyDeriver('prod'))->derive('k4', 'login_protection', (self::ACCOUNT), 'test_secret'),
        ];
    }

    /**
     * The first eleven failures of the mixed scenario (PLAN §1.3), the clock
     * advanced past every block after each.
     *
     * @return array{0: EvaluationPipeline, 1: ScriptedPublicationRateLimitStore, 2: FixedClock}
     */
    private function mixedScenario(): array
    {
        $clock = new FixedClock();
        $store = new ScriptedPublicationRateLimitStore($clock);
        $pipeline = $this->pipeline($clock, $store);
        for ($failure = 1; $failure <= 11; $failure++) {
            $this->mixedFailure($pipeline);
            $clock->setNow($clock->now()->modify('+' . self::MIXED_STEP_SECONDS . ' seconds'));
        }

        return [$pipeline, $store, $clock];
    }

    /**
     * The twelve failures of the mixed scenario on an unscripted store. The
     * scores pin the mixed shape of the twelfth: K4 12 (L3), K5 14 (L2).
     *
     * @return array{result: RateLimitResultDTO, scores: array<string, int>, k4Key: string, k5Key: string}
     */
    private function mixedControlRun(): array
    {
        $clock = new FixedClock();
        $store = new InMemoryRateLimitStore($clock);
        $pipeline = $this->pipeline($clock, $store);
        for ($failure = 1; $failure <= 11; $failure++) {
            $this->mixedFailure($pipeline);
            $clock->setNow($clock->now()->modify('+' . self::MIXED_STEP_SECONDS . ' seconds'));
        }
        $result = $this->mixedFailure($pipeline);
        $fingerprint = (new DeviceIdentityResolver(new FingerprintHasher('test_secret')))->resolve($this->mixedContext())->fingerprintHash;
        $k4Key = (new \Maatify\RateLimiter\Service\E1AccountScopeKeyDeriver('prod'))->derive('k4', 'login_protection', (self::MIXED_ACCOUNT), 'test_secret');
        $k5Key = (new \Maatify\RateLimiter\Service\E1AccountScopeKeyDeriver('prod'))->derive('k5', 'login_protection', (self::MIXED_ACCOUNT), 'test_secret', ($fingerprint));
        $scores = $this->scores($store);
        self::assertSame(12, $scores[$k4Key] ?? null, 'K4 at L3 in the twelfth failure');
        self::assertSame(14, $scores[$k5Key] ?? null, 'K5 at L2 in the twelfth failure');
        self::assertSame(3, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $k4Key)->checkBlock($k4Key)?->level);
        self::assertSame(2, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($store, $k5Key)->checkBlock($k5Key)?->level);

        return ['result' => $result, 'scores' => $scores, 'k4Key' => $k4Key, 'k5Key' => $k5Key];
    }

    /**
     * F-172-02: the twelfth failure of the same sequence when K4 never scores —
     * `login_protection` without the known-device allowance, so only K5 is
     * written, with the same keys, deltas and thresholds.
     */
    private function k5OnlyControlRun(): RateLimitResultDTO
    {
        $policy = new class extends LoginProtectionPolicy {
            public function getKnownDeviceAccountAllowance(): ?int
            {
                return null;
            }
        };
        $clock = new FixedClock();
        $store = new InMemoryRateLimitStore($clock);
        $pipeline = $this->pipeline($clock, $store);
        for ($failure = 1; $failure <= 11; $failure++) {
            $this->mixedFailure($pipeline, $policy);
            $clock->setNow($clock->now()->modify('+' . self::MIXED_STEP_SECONDS . ' seconds'));
        }
        $result = $this->mixedFailure($pipeline, $policy);
        $fingerprint = (new DeviceIdentityResolver(new FingerprintHasher('test_secret')))->resolve($this->mixedContext())->fingerprintHash;
        $k4Key = (new \Maatify\RateLimiter\Service\E1AccountScopeKeyDeriver('prod'))->derive('k4', 'login_protection', (self::MIXED_ACCOUNT), 'test_secret');
        $k5Key = (new \Maatify\RateLimiter\Service\E1AccountScopeKeyDeriver('prod'))->derive('k5', 'login_protection', (self::MIXED_ACCOUNT), 'test_secret', ($fingerprint));
        $scores = $this->scores($store);
        self::assertArrayNotHasKey($k4Key, $scores, 'K4 is never written in the K5-only control');
        self::assertSame(14, $scores[$k5Key] ?? null, 'K5 as in the mixed scenario');

        return $result;
    }

    private function mixedFailure(EvaluationPipeline $pipeline, ?LoginProtectionPolicy $policy = null): RateLimitResultDTO
    {
        $context = $this->mixedContext();
        $device = (new DeviceIdentityResolver(new FingerprintHasher('test_secret')))->resolve($context);

        return $pipeline->process($policy ?? new LoginProtectionPolicy(), $context, RateLimitCommand::recordFailure('login_protection'), $device);
    }

    /** A device verified for the account, on an untrusted session: the generic candidate branch. */
    private function mixedContext(): RateLimitContextDTO
    {
        return new RateLimitContextDTO(
            '198.51.100.10',
            'Mozilla/5.0 lifecycle',
            self::MIXED_ACCOUNT,
            ['device' => self::DEVICE],
            isDevicePreviouslyVerifiedForAccount: true,
        );
    }

    private function failure(EvaluationPipeline $pipeline): RateLimitResultDTO
    {
        $policy = new LoginProtectionPolicy();
        $context = $this->context();
        $device = (new DeviceIdentityResolver(new FingerprintHasher('test_secret')))->resolve($context);

        return $pipeline->process($policy, $context, RateLimitCommand::recordFailure('login_protection'), $device);
    }

    private function pipeline(FixedClock $clock, InMemoryRateLimitStore $store): EvaluationPipeline
    {
        $correlation = new StatefulInMemoryCorrelationStore($clock);

        return new EvaluationPipeline(
            $store,
            $correlation,
            new DecayCalculator($clock),
            'test_secret',
            'prod',
            $clock,
            $clock,
            null,
            null,
            null,
        );
    }

    private function engine(FixedClock $clock, InMemoryRateLimitStore $store, InMemoryCircuitBreakerStore $circuit): RateLimiterEngine
    {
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
            null,
        );

        return new RateLimiterEngine(
            new DeviceIdentityResolver(new FingerprintHasher('test_secret')),
            $pipeline,
            new CircuitBreaker($circuit, $signals, $clock),
            new FailureModeResolver(),
            $signals,
            $clock,
            [new LoginProtectionPolicy(), new OtpProtectionPolicy()],
        );
    }

    private function context(): RateLimitContextDTO
    {
        return new RateLimitContextDTO('198.51.100.10', 'Mozilla/5.0 lifecycle', self::ACCOUNT, ['device' => self::DEVICE]);
    }

    /** @return array<string, int> */
    private function scores(InMemoryRateLimitStore $store): array
    {
        /** @var array<string, array{value: int}> $data */
        $data = (new \ReflectionProperty(InMemoryRateLimitStore::class, 'data'))->getValue($store);
        /** @var array<string, array{value: int}> $accountData */
        $accountData = (new \ReflectionProperty(InMemoryRateLimitStore::class, 'data'))->getValue($store->e1Keyspace());
        $data += $accountData;
        $scores = array_map(static fn(array $row): int => $row['value'], $data);
        ksort($scores);

        return $scores;
    }

    /** @return array<string, int> */
    private function blocks(InMemoryRateLimitStore $store): array
    {
        /** @var array<string, array{level: int}> $blocks */
        $blocks = (new \ReflectionProperty(InMemoryRateLimitStore::class, 'blocks'))->getValue($store);
        /** @var array<string, array{level: int}> $accountBlocks */
        $accountBlocks = (new \ReflectionProperty(InMemoryRateLimitStore::class, 'blocks'))->getValue($store->e1Keyspace());
        $blocks += $accountBlocks;
        $levels = array_map(static fn(array $row): int => $row['level'], $blocks);
        ksort($levels);

        return $levels;
    }

    /** @return array<string, int> */
    private function blocksOfKey(InMemoryRateLimitStore $store, string $key): array
    {
        return array_intersect_key($this->blocks($store), [$key => true]);
    }
}
