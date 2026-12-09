<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Tests\Integration\Example;

use Maatify\RateLimiter\DTO\GenerationBoundScoreStateDTO;
use Maatify\RateLimiter\Tests\Support\Clock\FixedClock;
use PHPUnit\Framework\TestCase;

final class BasicRateLimitExampleContractTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        ob_start();
        require_once dirname(__DIR__, 3) . '/examples/basic-rate-limit.php';
        require_once dirname(__DIR__, 3) . '/examples/operational-read.php';
        ob_end_clean();
    }

    public function testExampleHonorsEmptyConflictCasIdentityAndCurrentGenerationExpiry(): void
    {
        $clock = new FixedClock();
        $store = new \ExampleRateLimitStore($clock);

        $created = $store->mutateGenerationBoundScore('current', null, null, 600, 8);
        self::assertTrue($created->applied);
        self::assertNotNull($created->state);
        self::assertSame(1, $created->state->generation);
        self::assertSame($clock->now()->getTimestamp() + 600, $created->state->expiresAt);
        self::assertFalse($store->mutateGenerationBoundScore('current', null, null, 600, 9)->applied);

        $state = $store->readGenerationBoundScoreState('current', null);
        self::assertNotNull($state);
        self::assertFalse($store->mutateGenerationBoundScore(
            'current',
            null,
            new GenerationBoundScoreStateDTO($state->source, $state->value, $state->updatedAt + 1, $state->expiresAt, $state->generation),
            600,
            9,
        )->applied);

        $next = $store->mutateGenerationBoundScore('current', null, $state, 600, 9);
        self::assertTrue($next->applied);
        self::assertNotNull($next->state);
        self::assertSame(2, $next->state->generation);
        self::assertSame($state->expiresAt, $next->state->expiresAt);
    }

    public function testExamplePreservesLegacyAndPreviousExpiryDuringHandoff(): void
    {
        $clock = new FixedClock();
        $store = new \ExampleRateLimitStore($clock);

        $store->set('legacy-current', 4, 500);
        $legacyState = $store->readGenerationBoundScoreState('legacy-current', null);
        self::assertNotNull($legacyState);
        $legacyMutation = $store->mutateGenerationBoundScore('legacy-current', null, $legacyState, 600, 5);
        self::assertTrue($legacyMutation->applied);
        self::assertNotNull($legacyMutation->state);
        self::assertSame(1, $legacyMutation->state->generation);
        self::assertSame($legacyState->expiresAt, $legacyMutation->state->expiresAt);

        $previous = $store->mutateGenerationBoundScore('previous', null, null, 700, 10)->state;
        self::assertNotNull($previous);
        $previousSnapshot = $store->readGenerationBoundScoreState('new-current', 'previous');
        self::assertNotNull($previousSnapshot);
        $handoff = $store->mutateGenerationBoundScore('new-current', 'previous', $previousSnapshot, 900, 11);
        self::assertTrue($handoff->applied);
        self::assertNotNull($handoff->state);
        self::assertSame(2, $handoff->state->generation);
        self::assertSame($previous->expiresAt, $handoff->state->expiresAt);
        $previousAfter = $store->readGenerationBoundScoreState('previous', null);
        self::assertNotNull($previousAfter);
        self::assertSame($previous->value, $previousAfter->value);
        self::assertSame($previous->updatedAt, $previousAfter->updatedAt);
        self::assertSame($previous->expiresAt, $previousAfter->expiresAt);
        self::assertSame($previous->generation, $previousAfter->generation);
    }

    public function testExampleRejectsMutationWhenOnlyExpiresAtIsStale(): void
    {
        $clock = new FixedClock();
        $store = new \ExampleRateLimitStore($clock);
        $created = $store->mutateGenerationBoundScore('stale-expiry-cas', null, null, 600, 8);
        self::assertTrue($created->applied);
        $state = $created->state;
        self::assertNotNull($state);

        $staleExpiry = new GenerationBoundScoreStateDTO($state->source, $state->value, $state->updatedAt, $state->expiresAt + 1, $state->generation);
        $conflict = $store->mutateGenerationBoundScore('stale-expiry-cas', null, $staleExpiry, 600, 9);

        self::assertFalse($conflict->applied);
        self::assertNull($conflict->state);
        $after = $store->readGenerationBoundScoreState('stale-expiry-cas', null);
        self::assertNotNull($after);
        self::assertSame($state->value, $after->value);
        self::assertSame($state->updatedAt, $after->updatedAt);
        self::assertSame($state->expiresAt, $after->expiresAt);
        self::assertSame($state->generation, $after->generation);
    }

    public function testExampleHandlesLegacyPreviousHandoffThroughTheNonGenerationApi(): void
    {
        $clock = new FixedClock();
        $store = new \ExampleRateLimitStore($clock);
        $store->set('legacy-previous-handoff-previous', 6, 500);
        $legacyPreviousBefore = $store->get('legacy-previous-handoff-previous');
        self::assertNotNull($legacyPreviousBefore);

        $snapshot = $store->readGenerationBoundScoreState('legacy-previous-handoff-current', 'legacy-previous-handoff-previous');
        self::assertNotNull($snapshot);
        self::assertSame(GenerationBoundScoreStateDTO::SOURCE_PREVIOUS, $snapshot->source);
        self::assertNull($snapshot->generation);

        $handoff = $store->mutateGenerationBoundScore('legacy-previous-handoff-current', 'legacy-previous-handoff-previous', $snapshot, 600, 7);

        self::assertTrue($handoff->applied);
        self::assertNotNull($handoff->state);
        self::assertSame(1, $handoff->state->generation);
        self::assertSame($snapshot->expiresAt, $handoff->state->expiresAt);
        $legacyPreviousAfter = $store->get('legacy-previous-handoff-previous');
        self::assertNotNull($legacyPreviousAfter);
        self::assertSame($legacyPreviousBefore->value, $legacyPreviousAfter->value);
        self::assertSame($legacyPreviousBefore->updatedAt, $legacyPreviousAfter->updatedAt);
    }

    public function testExamplePublishesEvidenceAndAllowsExactlyOneClaimThenInvalidatesEvidenceOnMutation(): void
    {
        $clock = new FixedClock();
        $store = new \ExampleRateLimitStore($clock);
        $state = $store->mutateGenerationBoundScore('claim-current', null, null, 600, 8)->state;
        self::assertNotNull($state);

        $transition = $store->blockWithPunishmentLifecycleTracking('claim-current', null, 1, str_repeat('a', 32), 2, 30, 600, 3, 600, 86400);
        self::assertTrue($transition->applied);
        $clock->setNow($clock->now()->modify('+31 seconds'));
        self::assertTrue($store->claimPostPunishmentReentry('claim-current', null, str_repeat('a', 32)));
        self::assertFalse($store->claimPostPunishmentReentry('claim-current', null, str_repeat('a', 32)));

        $current = $store->readGenerationBoundScoreState('claim-current', null);
        self::assertNotNull($current);
        self::assertTrue($store->mutateGenerationBoundScore('claim-current', null, $current, 600, 9)->applied);
        self::assertNull($store->readGenerationBoundScoreState('claim-current', null)?->postPunishmentReentry);
    }

    public function testExampleRejectsInvalidPublicationParameters(): void
    {
        $clock = new FixedClock();
        $store = new \ExampleRateLimitStore($clock);
        $store->mutateGenerationBoundScore('previous-only', null, null, 600, 8);

        $baseline = [1, 2, 60, 600, 2, 600, 86400];
        $invalidValues = [0, 1, 0, 0, 0, 0, 0];
        $failures = 0;
        foreach (array_keys($baseline) as $index) {
            $params = $baseline;
            $params[$index] = $invalidValues[$index];
            [$generation, $level, $duration, $window, $threshold, $pause, $retention] = $params;
            try {
                $store->blockWithPunishmentLifecycleTracking('previous-only', null, $generation, str_repeat('a', 32), $level, $duration, $window, $threshold, $pause, $retention);
            } catch (\InvalidArgumentException) {
                $failures++;
            }
        }
        self::assertSame(count($baseline), $failures);
    }

    /**
     * With Current absent, a structurally valid Previous (generated or
     * legacy) is historical/read-only, not a publishable source: publication
     * is an ordinary unapplied conflict, never an exception, and Previous is
     * never mutated. A wholly absent source is the same ordinary conflict.
     */
    public function testExamplePublicationWithAbsentCurrentIsOrdinaryConflictNotException(): void
    {
        $clock = new FixedClock();
        $store = new \ExampleRateLimitStore($clock);

        $generatedPrevious = $store->mutateGenerationBoundScore('generated-previous-only', null, null, 600, 8)->state;
        self::assertNotNull($generatedPrevious);
        $generatedTransition = $store->blockWithPunishmentLifecycleTracking('new-current-1', 'generated-previous-only', $generatedPrevious->generation ?? 1, str_repeat('b', 32), 2, 60, 600, 2, 600, 86400);
        self::assertFalse($generatedTransition->applied);
        self::assertNull($generatedTransition->cycle);
        self::assertNull($generatedTransition->block);
        self::assertNull($generatedTransition->postPunishmentReentry);
        $generatedPreviousAfter = $store->readGenerationBoundScoreState('generated-previous-only', null);
        self::assertNotNull($generatedPreviousAfter);
        self::assertSame($generatedPrevious->value, $generatedPreviousAfter->value);
        self::assertSame($generatedPrevious->updatedAt, $generatedPreviousAfter->updatedAt);
        self::assertSame($generatedPrevious->expiresAt, $generatedPreviousAfter->expiresAt);
        self::assertSame($generatedPrevious->generation, $generatedPreviousAfter->generation);

        $store->set('legacy-previous-only', 4, 500);
        $legacyPreviousBefore = $store->get('legacy-previous-only');
        self::assertNotNull($legacyPreviousBefore);
        $legacyTransition = $store->blockWithPunishmentLifecycleTracking('new-current-2', 'legacy-previous-only', 1, str_repeat('c', 32), 2, 60, 600, 2, 600, 86400);
        self::assertFalse($legacyTransition->applied);
        self::assertNull($legacyTransition->cycle);
        self::assertNull($legacyTransition->block);
        self::assertNull($legacyTransition->postPunishmentReentry);
        $legacyPreviousAfter = $store->get('legacy-previous-only');
        self::assertNotNull($legacyPreviousAfter);
        self::assertSame($legacyPreviousBefore->value, $legacyPreviousAfter->value);
        self::assertSame($legacyPreviousBefore->updatedAt, $legacyPreviousAfter->updatedAt);

        $noSourceTransition = $store->blockWithPunishmentLifecycleTracking('no-source-current', null, 1, str_repeat('d', 32), 2, 60, 600, 2, 600, 86400);
        self::assertFalse($noSourceTransition->applied);
        self::assertNull($noSourceTransition->cycle);
        self::assertNull($noSourceTransition->block);
        self::assertNull($noSourceTransition->postPunishmentReentry);
    }

    /**
     * Republishing the same exact K4 generation preserves the existing
     * lifecycle identity instead of adopting a newly proposed one.
     */
    public function testExampleRepublicationOfTheSameGenerationPreservesTheExistingLifecycleIdentity(): void
    {
        $clock = new FixedClock();
        $store = new \ExampleRateLimitStore($clock);
        $created = $store->mutateGenerationBoundScore('example-stable-identity', null, null, 600, 8);
        self::assertTrue($created->applied);

        $idA = str_repeat('a', 32);
        $first = $store->blockWithPunishmentLifecycleTracking('example-stable-identity', null, 1, $idA, 2, 30, 600, 3, 600, 86400);
        self::assertTrue($first->applied);
        self::assertSame($idA, $first->postPunishmentReentry?->id);

        $idB = str_repeat('b', 32);
        $refresh = $store->blockWithPunishmentLifecycleTracking('example-stable-identity', null, 1, $idB, 2, 30, 600, 3, 600, 86400);
        self::assertTrue($refresh->applied);
        self::assertSame($idA, $refresh->postPunishmentReentry?->id);
        self::assertNotSame($idB, $refresh->postPunishmentReentry->id);

        $clock->setNow($clock->now()->modify('+31 seconds'));
        $state = $store->readGenerationBoundScoreState('example-stable-identity', null);
        self::assertSame($idA, $state?->postPunishmentReentry?->id);

        $next = $store->mutateGenerationBoundScore('example-stable-identity', null, $state, 600, 9);
        self::assertTrue($next->applied);
        self::assertSame(2, $next->state?->generation);
        $idC = str_repeat('c', 32);
        $second = $store->blockWithPunishmentLifecycleTracking('example-stable-identity', null, 2, $idC, 2, 30, 600, 3, 600, 86400);
        self::assertTrue($second->applied);
        self::assertSame($idC, $second->postPunishmentReentry?->id);
        self::assertNotSame($idA, $second->postPunishmentReentry->id);
    }

    /**
     * R10-b (D26 local): operational demo store tracks every actual mutation (including cycle-history pruning while
     * retaining a stronger live block without downgrade, plus lifecycle score/evidence/claim writes) and proves
     * read-only operations leave both `writeCount()` and `stateSnapshot()` identical.
     */
    public function testOperationalExampleWriteCountAndSnapshotObserveHistoryChangesAndReadOnlyOperations(): void
    {
        $clock = new FixedClock('@100');
        $store = new \OperationalExampleRateLimitStore($clock);

        $store->blockWithCycleTracking('retained-history', null, 3, 1000, 100, 50, 2, 60, 120);
        $writesAfterFirst = $store->writeCount();
        $snapshotAfterFirst = $store->stateSnapshot();

        // Stronger L3 block (expires 1100) is retained against L2 candidate (expires 260),
        // while cycle at 100 is pruned (cutoff 150): history changed so writeCount and snapshot must reflect it.
        $clock->setNow($clock->now()->modify('+100 seconds'));
        $second = $store->blockWithCycleTracking('retained-history', null, 2, 60, 200, 50, 2, 60, 120);
        self::assertFalse($second->newCycle);
        self::assertSame(0, $second->cycleCount);
        self::assertSame(3, $store->checkBlock('retained-history')?->level);
        self::assertSame(1100, $store->checkBlock('retained-history')->expiresAt);
        self::assertGreaterThan($writesAfterFirst, $store->writeCount());
        self::assertNotSame($snapshotAfterFirst, $store->stateSnapshot());

        // Lifecycle score mutation, evidence publication, and claim marker creation all increment writeCount.
        $writesBeforeMutate = $store->writeCount();
        $created = $store->mutateGenerationBoundScore('op-lifecycle', null, null, 600, 8);
        self::assertTrue($created->applied);
        self::assertGreaterThan($writesBeforeMutate, $store->writeCount());

        $writesBeforePublish = $store->writeCount();
        $id = str_repeat('e', 32);
        $published = $store->blockWithPunishmentLifecycleTracking('op-lifecycle', null, 1, $id, 2, 30, 600, 3, 600, 86400);
        self::assertTrue($published->applied);
        self::assertGreaterThan($writesBeforePublish, $store->writeCount());

        // Positive read-only demonstration: read methods leave both writeCount and stateSnapshot identical.
        $writesBeforeRead = $store->writeCount();
        $snapshotBeforeRead = $store->stateSnapshot();
        $store->readGenerationBoundScoreState('op-lifecycle', null);
        $store->peekBlock('op-lifecycle');
        $store->peekBudget('op-lifecycle');
        $store->readDecayPauseState('op-lifecycle', null, 100, 200);
        self::assertSame($writesBeforeRead, $store->writeCount());
        self::assertSame($snapshotBeforeRead, $store->stateSnapshot());

        // After block expiry, claim records marker and increments writeCount.
        $clock->setNow($clock->now()->modify('+31 seconds'));
        $writesBeforeClaim = $store->writeCount();
        self::assertTrue($store->claimPostPunishmentReentry('op-lifecycle', null, $id));
        self::assertGreaterThan($writesBeforeClaim, $store->writeCount());
    }

    /**
     * R10-b (D26 local): both demo stores match the official read L2+ evidence-suppression rule while keeping
     * claim suppression across all live L1–L6 blocks.
     */
    public function testBothExampleStoresAlignReadL2PlusAndClaimL1ToL6SuppressionRules(): void
    {
        foreach ([\ExampleRateLimitStore::class, \OperationalExampleRateLimitStore::class] as $storeClass) {
            $clock = new FixedClock('@1000');
            $store = new $storeClass($clock);
            $id = str_repeat('f', 32);

            $created = $store->mutateGenerationBoundScore('cur', null, null, 600, 10);
            self::assertTrue($created->applied, $storeClass);
            $published = $store->blockWithPunishmentLifecycleTracking('cur', null, 1, $id, 2, 10, 600, 3, 600, 86400);
            self::assertTrue($published->applied, $storeClass);

            // Live L2 block on Current: read suppresses evidence, claim returns false.
            self::assertNull($store->readGenerationBoundScoreState('cur', 'prev')?->postPunishmentReentry, $storeClass);
            self::assertFalse($store->claimPostPunishmentReentry('cur', 'prev', $id), $storeClass);

            // After L2 expires, install live L1 block on Current: read returns evidence (L2+ rule), claim suppresses (L1–L6 rule).
            $clock->setNow($clock->now()->modify('+15 seconds'));
            $store->block('cur', 1, 60);
            self::assertSame($id, $store->readGenerationBoundScoreState('cur', 'prev')?->postPunishmentReentry?->id, $storeClass);
            self::assertFalse($store->claimPostPunishmentReentry('cur', 'prev', $id), $storeClass);

            // Live L1 on Current + live L2 on Previous: read must still detect Previous L2+ and suppress evidence.
            $store->block('prev', 2, 60);
            self::assertNull($store->readGenerationBoundScoreState('cur', 'prev')?->postPunishmentReentry, $storeClass);
            self::assertFalse($store->claimPostPunishmentReentry('cur', 'prev', $id), $storeClass);

            // After all blocks expire: read returns evidence and claim succeeds once, then replays as false.
            $clock->setNow($clock->now()->modify('+61 seconds'));
            $afterExpiryState = $store->readGenerationBoundScoreState('cur', 'prev');
            self::assertNotNull($afterExpiryState, $storeClass);
            self::assertNotNull($afterExpiryState->postPunishmentReentry, $storeClass);
            self::assertSame($id, $afterExpiryState->postPunishmentReentry->id, $storeClass);
            self::assertTrue($store->claimPostPunishmentReentry('cur', 'prev', $id), $storeClass);
            self::assertFalse($store->claimPostPunishmentReentry('cur', 'prev', $id), $storeClass);
        }
    }

    /**
     * R13 (D26 local): falsey string keys ('0', '') must be preserved by active-block selection in
     * `blockWithCycleTracking()` and `blockWithPunishmentLifecycleTracking()` across Current, Previous, and equal-key
     * calls in both demo stores, so retaining an active live L2+ block does not falsely report a new cycle or activate
     * decay pause, while an L1 block still starts a new L2+ cycle.
     */
    public function testBothExampleStoresHandleFalseyStringKeysInCycleTrackingAndRetainedBlocks(): void
    {
        foreach ([\ExampleRateLimitStore::class, \OperationalExampleRateLimitStore::class] as $storeClass) {
            foreach (['0', ''] as $falseyKey) {
                $label = $storeClass . ' key=' . var_export($falseyKey, true);
                $clock = new FixedClock('@100');
                $store = new $storeClass($clock);

                // Seed score and publish initial L3 block on falsey Current key.
                $created = $store->mutateGenerationBoundScore($falseyKey, null, null, 2000, 10);
                self::assertTrue($created->applied, $label);
                $id = str_repeat('a', 32);
                $first = $store->blockWithPunishmentLifecycleTracking($falseyKey, null, 1, $id, 3, 1000, 600, 2, 60, 120);
                self::assertTrue($first->applied, $label);
                self::assertTrue($first->cycle?->newCycle, $label);
                self::assertSame(1, $first->cycle->cycleCount, $label);
                self::assertFalse($first->cycle->pauseActivated, $label);
                self::assertSame(3, $first->block?->level, $label);
                self::assertSame(1100, $first->block->expiresAt, $label);

                $writesBeforeRetained = $store instanceof \OperationalExampleRateLimitStore ? $store->writeCount() : null;
                $snapshotBeforeRetained = $store instanceof \OperationalExampleRateLimitStore ? $store->stateSnapshot() : null;

                // Advance within block and cycle window; weaker L2 candidate must retain L3 without starting a new cycle or activating pause.
                $clock->setNow($clock->now()->modify('+50 seconds'));
                $second = $store->blockWithPunishmentLifecycleTracking($falseyKey, $falseyKey, 1, str_repeat('b', 32), 2, 60, 600, 2, 60, 120);
                self::assertTrue($second->applied, $label);
                self::assertFalse($second->cycle?->newCycle, $label . ': retained live L3 on falsey key must not start a new cycle.');
                self::assertSame(1, $second->cycle->cycleCount, $label);
                self::assertFalse($second->cycle->pauseActivated, $label);
                self::assertSame(0, $second->cycle->pauseUntil, $label);
                self::assertSame(3, $second->block?->level, $label);
                self::assertSame(1100, $second->block->expiresAt, $label);
                self::assertSame($id, $second->postPunishmentReentry?->id, $label);
                if ($store instanceof \OperationalExampleRateLimitStore) {
                    self::assertSame($writesBeforeRetained, $store->writeCount(), $label . ': unchanged retained block and cycle state must not increment writeCount.');
                    self::assertEquals($snapshotBeforeRetained, $store->stateSnapshot(), $label);
                }

                // Active L2+ block on falsey Previous key suppresses newCycle on a fresh Current key.
                $fromPrevious = $store->blockWithCycleTracking('fresh-current', $falseyKey, 2, 60, 150, 600, 2, 60, 120);
                self::assertFalse($fromPrevious->newCycle, $label . ': active L2+ block on falsey Previous key must suppress newCycle.');
                self::assertSame(1, $fromPrevious->cycleCount, $label);
                self::assertFalse($fromPrevious->pauseActivated, $label);

                // Control: an active L1 block on a falsey key is NOT an L2+ hard block, so L2 starts a new cycle.
                $clockL1 = new FixedClock('@100');
                $storeL1 = new $storeClass($clockL1);
                $storeL1->block($falseyKey, 1, 600);
                $l2AfterL1 = $storeL1->blockWithCycleTracking($falseyKey, null, 2, 60, 100, 600, 2, 60, 120);
                self::assertTrue($l2AfterL1->newCycle, $label . ': L1 block must not suppress a new L2+ hard-block cycle.');
                self::assertSame(1, $l2AfterL1->cycleCount, $label);
            }
        }
    }
}
