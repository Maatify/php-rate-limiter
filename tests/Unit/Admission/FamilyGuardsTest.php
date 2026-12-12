<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Tests\Unit\Admission;

use Maatify\RateLimiter\Config\BlockPolicyInterface;
use Maatify\RateLimiter\Config\LoginProtectionPolicy;
use Maatify\RateLimiter\DTO\RateLimitContextDTO;
use Maatify\RateLimiter\Enum\AdmissionLaneEnum;
use Maatify\RateLimiter\Exception\RateLimiterException;
use Maatify\RateLimiter\Service\EvaluationPipeline;
use Maatify\RateLimiter\Tests\Support\Admission\FamilyLab;
use Maatify\RateLimiter\Tests\Support\Admission\OptedLoginPolicy;
use Maatify\RateLimiter\Tests\Support\Admission\OptedLoginWithCollectiveThresholdsPolicy;
use Maatify\RateLimiter\Tests\Support\Admission\PipelineMutant;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Gate GUARDS (5b3a/PLAN.md section 5): the study guards of the opted policy as explicit rules, one test each, each
 * with the mutation that must break it. Decisions: D2, D4 to D8.
 */
#[Group('guards')]
final class FamilyGuardsTest extends TestCase
{
    private const SECRET = FamilyLab::SECRET;

    private static function ua(int $major): string
    {
        return "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/{$major}.0.0.0 Safari/537.36";
    }

    private static function context(string $ip, string $account, string $device, int $major = 126, bool $known = false): RateLimitContextDTO
    {
        return new RateLimitContextDTO(
            $ip,
            self::ua($major),
            $account,
            null,
            $device,
            false,
            [],
            $known,
            null,
            clientInstanceId: $device,
        );
    }

    /** @param class-string<EvaluationPipeline> $class */
    private function lab(?AdmissionLaneEnum $lane, string $class = EvaluationPipeline::class, ?BlockPolicyInterface $policy = null): FamilyLab
    {
        return new FamilyLab($policy ?? new OptedLoginPolicy(), $lane, $class);
    }

    /** One source, many accounts, one device each: the shape of a collective (K1/K2/K3) attack. */
    private function sourceSweep(FamilyLab $lab, int $requests): string
    {
        $decisions = '';
        for ($i = 0; $i < $requests; $i++) {
            $lab->at($i);
            $decisions .= $lab->run(self::context('203.0.113.50', "acct-{$i}", "dev-{$i}"), 'check')['d'];
        }

        return $decisions;
    }

    /**
     * @param class-string<EvaluationPipeline> $class
     * @return list<string> decisions on null, U and P
     */
    private function sweepOnEveryLane(string $class = EvaluationPipeline::class): array
    {
        return [
            $this->sourceSweep($this->lab(null, $class), 8),
            $this->sourceSweep($this->lab(AdmissionLaneEnum::U, $class), 8),
            $this->sourceSweep($this->lab(AdmissionLaneEnum::P, $class), 8),
        ];
    }

    public function testG1CollectiveBlocksAreNotIssuedOnEitherLane(): void
    {
        [$none, $u, $p] = $this->sweepOnEveryLane();

        self::assertStringContainsString('H', $none, 'Without a lane the collective rules still block the source.');
        self::assertSame('AAAAAAAA', $u);
        self::assertSame('AAAAAAAA', $p);
    }

    public function testG2ChurnDilutionAndSprayObservationsAreNotWrittenWithALane(): void
    {
        $counts = [];
        foreach ([null, AdmissionLaneEnum::U, AdmissionLaneEnum::P] as $lane) {
            $lab = $this->lab($lane);
            for ($i = 0; $i < 4; $i++) {
                $lab->at($i);
                $lab->run(self::context('203.0.113.50', "acct-{$i}", "dev-{$i}"), 'check');
            }
            $counts[$lane->value ?? 'none'] = count($lab->corr->distinctKeys);
        }

        // U keeps only the two device-cap observations per request; P keeps none; no lane keeps the rest.
        self::assertSame(8, $counts['U']);
        self::assertSame(0, $counts['P']);
        self::assertGreaterThan(8, $counts['none']);
    }

    public function testG3ProvenLaneStopsTheDeviceCapObservationFloodAndK1ToK3(): void
    {
        $key = FamilyLab::deriver()->derive('aux.flood_stage', 'login_protection', 'acct-f', self::SECRET);
        $incrementsOf = function (?AdmissionLaneEnum $lane) use ($key): int {
            $lab = $this->lab($lane);
            for ($i = 0; $i < 7; $i++) {
                $lab->at($i);
                $lab->run(self::context('198.51.100.5', 'acct-f', "dev-f{$i}", 120 + $i), 'check');
            }

            return count(array_keys($lab->corr->watchIncrements, $key, true));
        };

        self::assertGreaterThan(0, $incrementsOf(AdmissionLaneEnum::U), 'Flood bookkeeping stays on U.');
        self::assertSame(0, $incrementsOf(AdmissionLaneEnum::P), 'No flood on P.');
    }

    public function testG3bProvenLaneIgnoresK1ToK3ThresholdsButUnprovenKeepsThemUnderTheUnprovenRule(): void
    {
        $policy = new OptedLoginWithCollectiveThresholdsPolicy();
        $decision = function (?AdmissionLaneEnum $lane) use ($policy): string {
            $lab = $this->lab($lane, policy: $policy);
            $lab->at(0);

            return $lab->run(self::context('198.51.100.9', 'acct-c', 'dev-c'), 'fail')['d'];
        };

        self::assertSame('S', $decision(null), 'The K1 score alone refuses without a lane.');
        self::assertSame('A', $decision(AdmissionLaneEnum::P), 'A proven request is not refused by a K1 threshold.');
        self::assertSame('A', $decision(AdmissionLaneEnum::U), 'The unproven rule removes the account-scoped K1 candidate.');
    }

    public function testG3cOldCollectiveBlocksAreHonouredOnUAndNotReadOnP(): void
    {
        // Contract M3 vs the study (PLAN.md LT-10b): a block written without a lane, read read-only on U, skipped on P.
        $none = $this->lab(null);
        self::assertStringContainsString('H', $this->sourceSweep($none, 6));

        $u = new FamilyLab(new OptedLoginPolicy(), AdmissionLaneEnum::U, shareStateWith: $none);
        $p = new FamilyLab(new OptedLoginPolicy(), AdmissionLaneEnum::P, shareStateWith: $none);
        $none->at(7);
        $probe = self::context('203.0.113.50', 'acct-new', 'dev-new');

        self::assertSame('H', $u->run($probe, 'check')['d']);
        self::assertSame('A', $p->run($probe, 'check')['d']);
    }

    public function testG4UnprovenLaneNeverPersistsAnAccountPenaltyAndNeverAddsABudgetCandidate(): void
    {
        $decisions = static function (?AdmissionLaneEnum $lane, FamilyLab $lab): string {
            $out = '';
            for ($i = 0; $i < 25; $i++) {
                $lab->at($i * 10);
                $out .= $lab->run(self::context('198.51.100.7', 'acct-d', 'dev-d'), 'fail')['d'];
            }

            return $out;
        };

        $none = $this->lab(null);
        $u = $this->lab(AdmissionLaneEnum::U);

        self::assertStringContainsString('H', $decisions(null, $none), 'Without a lane an account hard block is issued.');
        self::assertSame(str_repeat('A', 25), $decisions(AdmissionLaneEnum::U, $u), 'U refuses nothing at account scope, budget included.');

        $k4 = FamilyLab::deriver()->derive('k4', 'login_protection', 'acct-d', self::SECRET);
        self::assertNull(\Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($u->store, $k4)->checkBlock($k4));
        $score = \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($u->store, $k4)->get($k4);
        self::assertNotNull($score, 'The account score is still written and readable.');
        self::assertGreaterThan(0, $score->value);
    }

    /**
     * D102: on unproven lane U, projecting a mixed account+device score_update
     * candidate to device scope must preserve the surviving K5 decay-derived
     * retryAfter (for both L1 SOFT and L2 HARD) matching the K5-only oracle,
     * while keeping K5 persistence duration at the PenaltyLadder value and
     * persisting no K4 account block.
     */
    public function testD102UnprovenLaneMixedCandidatePreservesK5DecayRetryAfterForSoftAndHard(): void
    {
        $k5OnlyPolicy = new class extends OptedLoginPolicy {
            public function getKnownDeviceAccountAllowance(): ?int
            {
                return null;
            }
        };

        $ctx = self::context('198.51.100.77', 'acct-d102', 'dev-d102', known: true);
        $k4Key = FamilyLab::deriver()->derive('k4', 'login_protection', 'acct-d102', self::SECRET);

        $u = $this->lab(AdmissionLaneEnum::U);
        $oracle = $this->lab(AdmissionLaneEnum::U, policy: $k5OnlyPolicy);
        $nonU = $this->lab(null);
        $resolvedDevice = $u->resolver->resolve($ctx);
        $k5Material = $resolvedDevice->deviceIdHash ?? $resolvedDevice->fingerprintHash;
        self::assertNotNull($k5Material);
        $k5Key = FamilyLab::deriver()->derive('k5', 'login_protection', 'acct-d102', self::SECRET, $k5Material);

        // Failures 1-8 exhaust the known-device allowance (8) while keeping K5 = 2 via 600 s decay steps.
        $t = 0;
        for ($i = 1; $i <= 8; $i++) {
            $u->at($t);
            $oracle->at($t);
            $nonU->at($t);
            $u->result($ctx, 'fail');
            $oracle->result($ctx, 'fail');
            $nonU->result($ctx, 'fail');
            if ($i < 8) {
                $t += 600;
            }
        }
        // Failure 9: K5 = 4 (ALLOW), K4 = 3 (ALLOW).
        // Failure 10: K5 = 6 (ALLOW), K4 = 6 (L1 on non-U; ALLOW on U).
        for ($i = 9; $i <= 10; $i++) {
            $u->result($ctx, 'fail');
            $oracle->result($ctx, 'fail');
            $nonU->result($ctx, 'fail');
        }
        $t += 16; // Advance past non-U L1 block (15s) with zero K5 decay (<300s).

        // Failure 11: K5 = 8 (L1 SOFT, decay retryAfter = 300s > ladder 15s), K4 = 9 (L2 HARD).
        $u->at($t);
        $oracle->at($t);
        $nonU->at($t);
        $uSoft = $u->result($ctx, 'fail');
        $oracleSoft = $oracle->result($ctx, 'fail');
        $nonUHard = $nonU->result($ctx, 'fail');

        self::assertSame(\Maatify\RateLimiter\DTO\RateLimitResultDTO::DECISION_SOFT_BLOCK, $oracleSoft->decision);
        self::assertSame(1, $oracleSoft->blockLevel);
        self::assertSame(\Maatify\RateLimiter\DTO\RateLimitResultDTO::DECISION_SOFT_BLOCK, $uSoft->decision);
        self::assertSame(1, $uSoft->blockLevel);
        self::assertGreaterThan(15, $oracleSoft->retryAfter, 'K5 L1 decay horizon must exceed ladder duration (15s)');
        self::assertSame($oracleSoft->retryAfter, $uSoft->retryAfter, 'U projection must preserve K5 L1 decay retryAfter, not ladder 15s');
        self::assertNull(\Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($u->store, $k4Key)->checkBlock($k4Key), 'U must not persist a K4 block');
        $uK5SoftBlock = \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($u->store, $k5Key)->checkBlock($k5Key);
        self::assertNotNull($uK5SoftBlock);
        self::assertSame(1, $uK5SoftBlock->level);
        self::assertSame($u->clock->now()->getTimestamp() + 15, $uK5SoftBlock->expiresAt, 'K5 L1 persistence duration must remain ladder 15s');

        // Non-U control: same failure enforces account K4 HARD L2.
        self::assertSame(\Maatify\RateLimiter\DTO\RateLimitResultDTO::DECISION_HARD_BLOCK, $nonUHard->decision);
        self::assertSame(2, $nonUHard->blockLevel);
        self::assertSame(2, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($nonU->store, $k4Key)->checkBlock($k4Key)?->level);

        // Failure 12 (+16s): K5 = 10 (L1 SOFT), K4 = 12 (L3 HARD).
        // Failure 13 (+16s): K5 = 12 (L2 HARD, decay retryAfter = 300s > ladder 60s), K4 = 15 (L3 HARD).
        $t += 16;
        $u->at($t);
        $oracle->at($t);
        $u->result($ctx, 'fail');
        $oracle->result($ctx, 'fail');

        $t += 16;
        $u->at($t);
        $oracle->at($t);
        $uHard = $u->result($ctx, 'fail');
        $oracleHard = $oracle->result($ctx, 'fail');

        self::assertSame(\Maatify\RateLimiter\DTO\RateLimitResultDTO::DECISION_HARD_BLOCK, $oracleHard->decision);
        self::assertSame(2, $oracleHard->blockLevel);
        self::assertSame(\Maatify\RateLimiter\DTO\RateLimitResultDTO::DECISION_HARD_BLOCK, $uHard->decision);
        self::assertSame(2, $uHard->blockLevel);
        self::assertGreaterThan(60, $oracleHard->retryAfter, 'K5 L2 decay horizon must exceed ladder duration (60s)');
        self::assertSame($oracleHard->retryAfter, $uHard->retryAfter, 'U projection must preserve K5 L2 decay retryAfter, not ladder 60s');
        self::assertNull(\Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($u->store, $k4Key)->checkBlock($k4Key), 'U must still not persist a K4 block');
        $uK5HardBlock = \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($u->store, $k5Key)->checkBlock($k5Key);
        self::assertNotNull($uK5HardBlock);
        self::assertSame(2, $uK5HardBlock->level);
        self::assertSame($u->clock->now()->getTimestamp() + 60, $uK5HardBlock->expiresAt, 'K5 L2 persistence duration must remain ladder 60s');

        // Active HARD block remaining-TTL control (Decision Matrix §7.2): 10s into
        // the 60s K5 L2 HARD block, an early check returns exact remaining TTL (50s).
        $u->at($t + 10);
        $uCheckDuringHard = $u->result($ctx, 'check');
        self::assertSame(\Maatify\RateLimiter\DTO\RateLimitResultDTO::DECISION_HARD_BLOCK, $uCheckDuringHard->decision);
        self::assertSame(2, $uCheckDuringHard->blockLevel);
        self::assertSame(50, $uCheckDuringHard->retryAfter);
    }

    public function testG5K4PHasItsOwnAccountKeyAndRuleAHasNoScope(): void
    {
        $lab = $this->lab(AdmissionLaneEnum::P);
        $lab->at(0);
        $lab->run(self::context('198.51.100.7', 'acct-e', 'dev-e'), 'fail');

        $k4p = FamilyLab::deriver()->derive('k4p', 'login_protection', 'acct-e', self::SECRET);
        $k4 = FamilyLab::deriver()->derive('k4', 'login_protection', 'acct-e', self::SECRET);

        self::assertNotNull(\Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($lab->store, $k4p)->get($k4p));
        self::assertNull(\Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($lab->store, $k4)->get($k4));
    }

    public function testAnUnoptedPolicyCannotBeGivenALane(): void
    {
        $lab = new FamilyLab(new LoginProtectionPolicy(), AdmissionLaneEnum::U);
        $lab->at(0);

        $this->expectException(RateLimiterException::class);
        $lab->run(self::context('198.51.100.7', 'acct-g', 'dev-g'), 'check');
    }

    public function testAnOptedPolicyWithoutALaneIsToday(): void
    {
        $lab = new FamilyLab(new OptedLoginPolicy(), null);
        $lab->at(0);

        self::assertSame('A', $lab->run(self::context('198.51.100.7', 'acct-g', 'dev-g'), 'check')['d']);
    }

    // ---- detectors: each mutation must break the rule it guards -------------------------------------------------

    public function testDetectorCollectiveRulesOnEveryLaneBreakG1AndG2(): void
    {
        $mutant = PipelineMutant::pipeline(methodBodies: ['appliesCollectiveCorrelation' => 'return true;']);

        [, , $p] = $this->sweepOnEveryLane($mutant);
        self::assertStringContainsString('H', $p, 'G1 must fail on P.');

        $lab = $this->lab(AdmissionLaneEnum::U, $mutant);
        for ($i = 0; $i < 4; $i++) {
            $lab->at($i);
            $lab->run(self::context('203.0.113.50', "acct-{$i}", "dev-{$i}"), 'check');
        }
        self::assertGreaterThan(8, count($lab->corr->distinctKeys), 'G2 must fail on U.');
    }

    public function testDetectorProvenLaneFlagBreaksG3(): void
    {
        $mutant = PipelineMutant::pipeline(methodBodies: ['isProvenLane' => 'return false;']);
        $key = FamilyLab::deriver()->derive('aux.flood_stage', 'login_protection', 'acct-f', self::SECRET);

        $lab = $this->lab(AdmissionLaneEnum::P, $mutant);
        for ($i = 0; $i < 7; $i++) {
            $lab->at($i);
            $lab->run(self::context('198.51.100.5', 'acct-f', "dev-f{$i}", 120 + $i), 'check');
        }

        self::assertGreaterThan(0, count(array_keys($lab->corr->watchIncrements, $key, true)));
        self::assertNotSame([], $lab->corr->distinctKeys);
    }

    public function testDetectorCollectiveKeyTypesOnTheProvenLaneBreakG3bAndG3c(): void
    {
        $mutant = PipelineMutant::pipeline(methodBodies: ['ignoresCollectiveKeyType' => 'return false;']);

        $lab = $this->lab(AdmissionLaneEnum::P, $mutant, new OptedLoginWithCollectiveThresholdsPolicy());
        $lab->at(0);
        self::assertSame('S', $lab->run(self::context('198.51.100.9', 'acct-c', 'dev-c'), 'fail')['d']);

        $none = $this->lab(null);
        $this->sourceSweep($none, 6);
        $p = new FamilyLab(new OptedLoginPolicy(), AdmissionLaneEnum::P, $mutant, shareStateWith: $none);
        $none->at(7);
        self::assertSame('H', $p->run(self::context('203.0.113.50', 'acct-new', 'dev-new'), 'check')['d']);
    }

    public function testDetectorDeviceScopeRuleBreaksG4(): void
    {
        $mutant = PipelineMutant::pipeline(methodBodies: ['keepsDeviceScopeOnly' => 'return false;']);
        $lab = $this->lab(AdmissionLaneEnum::U, $mutant);
        $decisions = '';
        for ($i = 0; $i < 25; $i++) {
            $lab->at($i * 10);
            $decisions .= $lab->run(self::context('198.51.100.7', 'acct-d', 'dev-d'), 'fail')['d'];
        }

        self::assertStringContainsString('H', $decisions);
    }

    public function testDetectorBudgetRuleBreaksG4InIsolation(): void
    {
        $mutant = PipelineMutant::pipeline(methodBodies: ['suppressesBudget' => 'return false;']);
        $lab = $this->lab(AdmissionLaneEnum::U, $mutant);
        $decisions = '';
        for ($i = 0; $i < 25; $i++) {
            $lab->at($i * 10);
            $decisions .= $lab->run(self::context('198.51.100.7', 'acct-d', 'dev-d'), 'fail')['d'];
        }

        self::assertStringContainsString('S', $decisions, 'The 24 h budget adds a candidate once it is no longer suppressed.');
        self::assertStringNotContainsString('H', $decisions, 'Only the budget rule was removed, not the account rule.');
    }
}
