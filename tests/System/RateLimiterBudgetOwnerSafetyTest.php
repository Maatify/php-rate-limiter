<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Tests\System;

use Maatify\RateLimiter\Command\RateLimitCommand;
use Maatify\RateLimiter\Config\BlockPolicyInterface;
use Maatify\RateLimiter\DTO\BudgetConfigDTO;
use Maatify\RateLimiter\DTO\BudgetStateDTO;
use Maatify\RateLimiter\DTO\DeviceIdentityDTO;
use Maatify\RateLimiter\DTO\PolicyThresholdsDTO;
use Maatify\RateLimiter\DTO\RateLimitContextDTO;
use Maatify\RateLimiter\DTO\RateLimitResultDTO;
use Maatify\RateLimiter\DTO\RateLimitStateDTO;
use Maatify\RateLimiter\DTO\ScoreDeltasDTO;
use Maatify\RateLimiter\DTO\ScoreThresholdsDTO;
use Maatify\RateLimiter\Exception\BackendFailureException;
use Maatify\RateLimiter\Exception\RateLimiterException;
use Maatify\RateLimiter\Service\BudgetTracker;
use Maatify\RateLimiter\Service\EvaluationPipeline;
use Maatify\RateLimiter\Service\DecayCalculator;
use Maatify\RateLimiter\Config\LoginProtectionPolicy;
use Maatify\RateLimiter\Config\OtpProtectionPolicy;
use Maatify\RateLimiter\Tests\Support\Clock\FixedClock;
use Maatify\RateLimiter\Tests\Support\Correlation\StatefulInMemoryCorrelationStore;
use Maatify\RateLimiter\Tests\Support\RateLimiter\InMemoryRateLimitStore;
use PHPUnit\Framework\TestCase;

final class RateLimiterBudgetOwnerSafetyTest extends TestCase
{
    private FixedClock $clock;
    private InMemoryRateLimitStore $store;
    private StatefulInMemoryCorrelationStore $correlationStore;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new FixedClock('2025-01-01 12:00:00');
        $this->store = new InMemoryRateLimitStore($this->clock);
        $this->correlationStore = new StatefulInMemoryCorrelationStore($this->clock);
    }

    public function testLoginCheckOnlyBudgetEligibilityIsClassAware(): void
    {
        $policy = new LoginProtectionPolicy();
        $device = $this->device();

        $allowAccount = 'budget-check-allow';
        $allowKey = $this->key('login_protection', 'k4', $allowAccount);
        \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $allowKey)->incrementBudget($allowKey, 86400, 20);
        $allow = $this->pipeline()->process($policy, $this->context($allowAccount), RateLimitCommand::checkOnly('login_protection'), $device);
        $this->assertSame(RateLimitResultDTO::DECISION_SOFT_BLOCK, $allow->decision);
        $this->assertSame(3, $allow->blockLevel);
        $this->assertSame(3600, $allow->retryAfter);

        foreach ([
            ['budget-check-soft', 5, RateLimitResultDTO::DECISION_SOFT_BLOCK, 1],
            ['budget-check-hard', 8, RateLimitResultDTO::DECISION_HARD_BLOCK, 2],
        ] as [$account, $score, $decision, $level]) {
            $k4Key = $this->key('login_protection', 'k4', $account);
            \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $k4Key)->set($k4Key, $score, 86400);
            \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $k4Key)->incrementBudget($k4Key, 86400, 20);

            $result = $this->pipeline()->process(
                $policy,
                $this->context($account),
                RateLimitCommand::checkOnly('login_protection'),
                $device,
            );

            $this->assertSame($decision, $result->decision);
            $this->assertSame($level, $result->blockLevel);
            $this->assertNull(\Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $this->cooldownKey('login_protection', $account))->get($this->cooldownKey('login_protection', $account)));
        }

        $this->assertNull(\Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $allowKey)->checkBlock($allowKey));
    }

    public function testOtpCheckOnlyAndSuccessNeverEnforceBudget(): void
    {
        $policy = new OtpProtectionPolicy();
        $account = 'otp-command-eligibility';
        $k4Key = $this->key('otp_protection', 'k4', $account);
        \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $k4Key)->incrementBudget($k4Key, 86400, 10);

        $pipeline = $this->pipeline();
        $checkOnly = $pipeline->process($policy, $this->context($account), RateLimitCommand::checkOnly('otp_protection'), $this->device('otp-fp', 'HIGH', true));
        $success = $pipeline->process($policy, $this->context($account), RateLimitCommand::recordSuccess('otp_protection'), $this->device('otp-fp', 'HIGH', true));

        $this->assertSame(RateLimitResultDTO::DECISION_ALLOW, $checkOnly->decision);
        $this->assertSame(RateLimitResultDTO::DECISION_ALLOW, $success->decision);
        $this->assertSame(10, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $k4Key)->getBudget($k4Key)?->count);
        $this->assertNull(\Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $this->cooldownKey('otp_protection', $account))->get($this->cooldownKey('otp_protection', $account)));
    }

    public function testKnownTrustedAndPreviouslyVerifiedDevicesDoNotUseNewDeviceK4Scoring(): void
    {
        $policy = new LoginProtectionPolicy();
        $pipeline = $this->pipeline();

        $trustedAccount = 'known-trusted';
        $trusted = $pipeline->process(
            $policy,
            $this->context($trustedAccount),
            RateLimitCommand::recordFailure('login_protection'),
            $this->device('trusted-fp', 'HIGH', true),
        );
        $this->assertSame(RateLimitResultDTO::DECISION_ALLOW, $trusted->decision);
        $this->assertSame(2, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $this->key('login_protection', 'k5', "{$trustedAccount}:trusted-fp"))->get($this->key('login_protection', 'k5', "{$trustedAccount}:trusted-fp"))?->value);
        $this->assertNull(\Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $this->key('login_protection', 'k4', $trustedAccount))->get($this->key('login_protection', 'k4', $trustedAccount)));
        $this->assertNull(\Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $this->key('login_protection', 'k4', $trustedAccount))->getBudget($this->key('login_protection', 'k4', $trustedAccount)));

        $verifiedAccount = 'known-verified';
        $verified = $pipeline->process(
            $policy,
            $this->context($verifiedAccount, '198.51.100.41'),
            RateLimitCommand::recordFailure('login_protection'),
            $this->device('verified-fp', 'MEDIUM', false, true),
        );
        $this->assertSame(RateLimitResultDTO::DECISION_ALLOW, $verified->decision);
        $this->assertSame(2, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $this->key('login_protection', 'k5', "{$verifiedAccount}:verified-fp"))->get($this->key('login_protection', 'k5', "{$verifiedAccount}:verified-fp"))?->value);
        $this->assertNull(\Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $this->key('login_protection', 'k4', $verifiedAccount))->get($this->key('login_protection', 'k4', $verifiedAccount)));

        $newAccount = 'new-device';
        $new = $pipeline->process(
            $policy,
            $this->context($newAccount, '198.51.100.42'),
            RateLimitCommand::recordFailure('login_protection'),
            $this->device('new-fp'),
        );
        $this->assertSame(RateLimitResultDTO::DECISION_ALLOW, $new->decision);
        $this->assertSame(3, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $this->key('login_protection', 'k4', $newAccount))->get($this->key('login_protection', 'k4', $newAccount))?->value);
        $this->assertSame(1, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $this->key('login_protection', 'k4', $newAccount))->getBudget($this->key('login_protection', 'k4', $newAccount))?->count);
    }

    public function testLoginMissingFingerprintScoresNewDeviceAndMissingFingerprintIndependently(): void
    {
        $account = 'missing-fingerprint-login';
        $pipeline = $this->pipeline();
        $policy = new LoginProtectionPolicy();
        $device = $this->device('');

        $first = $pipeline->process($policy, $this->context($account), RateLimitCommand::recordFailure('login_protection'), $device);
        $this->assertSame(RateLimitResultDTO::DECISION_ALLOW, $first->decision);
        $this->assertSame(4, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $this->correlationK2Key('login_protection'))->get($this->correlationK2Key('login_protection'))?->value);
        $this->assertSame(3, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $this->key('login_protection', 'k4', $account))->get($this->key('login_protection', 'k4', $account))?->value);

        $repeated = $pipeline->process($policy, $this->context($account), RateLimitCommand::recordFailure('login_protection'), $device);
        $this->assertSame(RateLimitResultDTO::DECISION_HARD_BLOCK, $repeated->decision);
        $this->assertSame(8, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $this->correlationK2Key('login_protection'))->get($this->correlationK2Key('login_protection'))?->value);
        $this->assertSame(12, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $this->key('login_protection', 'k4', $account))->get($this->key('login_protection', 'k4', $account))?->value);
    }

    public function testOtpMissingFingerprintScoresNewDeviceAndMissingFingerprintIndependently(): void
    {
        $account = 'missing-fingerprint-otp';
        $pipeline = $this->pipeline();
        $policy = new OtpProtectionPolicy();
        $device = $this->device('');

        $first = $pipeline->process($policy, $this->context($account), RateLimitCommand::recordFailure('otp_protection'), $device);
        $this->assertSame(RateLimitResultDTO::DECISION_SOFT_BLOCK, $first->decision);
        $this->assertSame(6, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $this->correlationK2Key('otp_protection'))->get($this->correlationK2Key('otp_protection'))?->value);
        $this->assertSame(5, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $this->key('otp_protection', 'k4', $account))->get($this->key('otp_protection', 'k4', $account))?->value);

        $repeated = $pipeline->process($policy, $this->context($account), RateLimitCommand::recordFailure('otp_protection'), $device);
        $this->assertSame(RateLimitResultDTO::DECISION_HARD_BLOCK, $repeated->decision);
        $this->assertSame(12, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $this->correlationK2Key('otp_protection'))->get($this->correlationK2Key('otp_protection'))?->value);
        $this->assertSame(18, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $this->key('otp_protection', 'k4', $account))->get($this->key('otp_protection', 'k4', $account))?->value);
    }

    public function testBudgetOwnerSafetyUsesPolicyContractsForAnUnknownPolicyName(): void
    {
        $policy = $this->customBudgetPolicy(2);
        $account = 'custom-budget-micro-cap';
        $device = $this->device('custom-known-fp', 'MEDIUM', false, true);
        $pipeline = $this->pipeline();

        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $result = $pipeline->process(
                $policy,
                $this->context($account),
                RateLimitCommand::recordFailure($policy->getName()),
                $device,
            );

            $this->assertSame(RateLimitResultDTO::DECISION_ALLOW, $result->decision);
            $this->assertSame($attempt * 2, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $this->key($policy->getName(), 'k5', "{$account}:custom-known-fp"))->get($this->key($policy->getName(), 'k5', "{$account}:custom-known-fp"))?->value);
            $this->assertNull(\Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $this->key($policy->getName(), 'k4', $account))->getBudget($this->key($policy->getName(), 'k4', $account)));
        }

        $third = $pipeline->process(
            $policy,
            $this->context($account),
            RateLimitCommand::recordFailure($policy->getName()),
            $device,
        );

        $this->assertSame(RateLimitResultDTO::DECISION_ALLOW, $third->decision);
        $this->assertSame(6, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $this->key($policy->getName(), 'k5', "{$account}:custom-known-fp"))->get($this->key($policy->getName(), 'k5', "{$account}:custom-known-fp"))?->value);
        $this->assertSame(1, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $this->key($policy->getName(), 'k4', $account))->getBudget($this->key($policy->getName(), 'k4', $account))?->count);

        $directBudgetPolicy = $this->customBudgetPolicy(null);
        $directAccount = 'custom-budget-no-micro-cap';
        $directK4 = $this->key($directBudgetPolicy->getName(), 'k4', $directAccount);
        \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $directK4)->incrementBudget($directK4, 86400, 2);

        $direct = $pipeline->process(
            $directBudgetPolicy,
            $this->context($directAccount),
            RateLimitCommand::recordFailure($directBudgetPolicy->getName()),
            $this->device('custom-direct-budget-fp', 'MEDIUM', false, true),
        );

        $this->assertSame(RateLimitResultDTO::DECISION_SOFT_BLOCK, $direct->decision);
        $this->assertSame(4, $direct->blockLevel);
        $this->assertSame(3, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $directK4)->getBudget($directK4)?->count);
    }

    public function testKnownDeviceFirstEightFailuresBuildMicroCapAndNinthEntersAccountBudget(): void
    {
        // The micro-cap mechanism is exercised on a policy without K5
        // thresholds: official Login now bounds the same device on K5 at the
        // fourth and sixth failures (KnownDeviceVerifierBoundTest).
        $policy = $this->customBudgetPolicy(8);
        $account = 'known-micro-cap';
        $device = $this->device('known-fp', 'MEDIUM', false, true);
        $pipeline = $this->pipeline();

        for ($attempt = 1; $attempt <= 8; $attempt++) {
            $result = $pipeline->process($policy, $this->context($account), RateLimitCommand::recordFailure('custom_authentication_flow'), $device);
            $this->assertSame(RateLimitResultDTO::DECISION_ALLOW, $result->decision);
            $this->assertNull(\Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $this->key('custom_authentication_flow', 'k4', $account))->getBudget($this->key('custom_authentication_flow', 'k4', $account)));
        }

        $microKey = $this->microCapKey('custom_authentication_flow', $account, 'known-fp');
        $k4Key = $this->key('custom_authentication_flow', 'k4', $account);
        $this->assertSame(8, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $microKey)->getBudget($microKey)?->count);

        $ninth = $pipeline->process($policy, $this->context($account), RateLimitCommand::recordFailure('custom_authentication_flow'), $device);
        $this->assertSame(RateLimitResultDTO::DECISION_ALLOW, $ninth->decision);
        $this->assertSame(9, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $microKey)->getBudget($microKey)?->count);
        $this->assertSame(1, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $k4Key)->getBudget($k4Key)?->count);
    }

    public function testKnownDeviceMicroCapIsIsolatedByEnvironmentScope(): void
    {
        $policy = $this->customBudgetPolicy(8);
        $account = 'microcap-env-isolation-account';
        $device = $this->device('microcap-env-isolation-fp', 'MEDIUM', false, true);
        $prodPipeline = $this->pipeline(null, 'test_secret', 'prod');
        $stagingPipeline = $this->pipeline(null, 'test_secret', 'staging');

        $prodMicroKey = $this->microCapKey('custom_authentication_flow', $account, 'microcap-env-isolation-fp', 'test_secret', 'prod');
        $stagingMicroKey = $this->microCapKey('custom_authentication_flow', $account, 'microcap-env-isolation-fp', 'test_secret', 'staging');
        $this->assertNotSame($prodMicroKey, $stagingMicroKey);

        for ($attempt = 1; $attempt <= 8; $attempt++) {
            $result = $prodPipeline->process($policy, $this->context($account), RateLimitCommand::recordFailure('custom_authentication_flow'), $device);
            $this->assertSame(RateLimitResultDTO::DECISION_ALLOW, $result->decision);
        }
        $this->assertSame(8, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $prodMicroKey)->getBudget($prodMicroKey)?->count);
        $this->assertNull(\Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $stagingMicroKey)->getBudget($stagingMicroKey));

        $stagingFirst = $stagingPipeline->process($policy, $this->context($account), RateLimitCommand::recordFailure('custom_authentication_flow'), $device);
        $this->assertSame(RateLimitResultDTO::DECISION_ALLOW, $stagingFirst->decision);
        $this->assertSame(1, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $stagingMicroKey)->getBudget($stagingMicroKey)?->count);
        $this->assertSame(8, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $prodMicroKey)->getBudget($prodMicroKey)?->count);

        $prodK4Key = $this->key('custom_authentication_flow', 'k4', $account);
        $stagingK4Key = (new \Maatify\RateLimiter\Service\E1AccountScopeKeyDeriver('staging'))->derive('k4', 'custom_authentication_flow', ($account), 'test_secret');
        $this->assertNull(\Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $prodK4Key)->getBudget($prodK4Key));

        $prodNinth = $prodPipeline->process($policy, $this->context($account), RateLimitCommand::recordFailure('custom_authentication_flow'), $device);
        $this->assertSame(RateLimitResultDTO::DECISION_ALLOW, $prodNinth->decision);
        $this->assertSame(9, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $prodMicroKey)->getBudget($prodMicroKey)?->count);
        $this->assertSame(1, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $prodK4Key)->getBudget($prodK4Key)?->count);
        $this->assertSame(1, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $stagingMicroKey)->getBudget($stagingMicroKey)?->count);
        $this->assertNull(\Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $stagingK4Key)->getBudget($stagingK4Key));
    }

    public function testTrustedSessionFloorsBudgetLevelsForLoginAndOtp(): void
    {
        $loginAccount = 'trusted-login-floor';
        $loginKey = $this->key('login_protection', 'k4', $loginAccount);
        \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $loginKey)->incrementBudget($loginKey, 86400, 20);
        $login = $this->pipeline()->process(
            new LoginProtectionPolicy(),
            $this->context($loginAccount),
            RateLimitCommand::checkOnly('login_protection'),
            $this->device('login-trusted', 'HIGH', true),
        );

        $otpAccount = 'trusted-otp-floor';
        $otpKey = $this->key('otp_protection', 'k4', $otpAccount);
        \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $otpKey)->incrementBudget($otpKey, 86400, 10);
        $otp = $this->pipeline()->process(
            new OtpProtectionPolicy(),
            $this->context($otpAccount),
            RateLimitCommand::recordFailure('otp_protection'),
            $this->device('otp-trusted', 'HIGH', true),
        );

        $this->assertSame(RateLimitResultDTO::DECISION_SOFT_BLOCK, $login->decision);
        $this->assertSame(2, $login->blockLevel);
        $this->assertSame(RateLimitResultDTO::DECISION_SOFT_BLOCK, $otp->decision);
        $this->assertSame(3, $otp->blockLevel);
    }

    public function testNormalSoftAndBudgetSoftAggregateWithinSoftClassWithoutBudgetBlockState(): void
    {
        $account = 'soft-class-aggregation';
        $k4Key = $this->key('login_protection', 'k4', $account);
        \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $k4Key)->set($k4Key, 2, 86400);
        \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $k4Key)->incrementBudget($k4Key, 86400, 19);

        $result = $this->pipeline()->process(
            new LoginProtectionPolicy(),
            $this->context($account),
            RateLimitCommand::recordFailure('login_protection'),
            $this->device('new-fp'),
        );

        $this->assertSame(RateLimitResultDTO::DECISION_SOFT_BLOCK, $result->decision);
        $this->assertSame(3, $result->blockLevel);
        $this->assertSame(3600, $result->retryAfter);
        $this->assertSame(1, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $k4Key)->checkBlock($k4Key)?->level);
    }

    public function testLosingNormalSoftDoesNotPersistWhenCorrelationHardWins(): void
    {
        $account = 'hard-wins-over-soft';
        $k4Key = $this->key('login_protection', 'k4', $account);
        $k2Key = $this->correlationK2Key('login_protection');
        \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $k4Key)->set($k4Key, 5, 86400);
        $churnScope = \Maatify\RateLimiter\Tests\Support\NonAccountKeyOracle::derive(
            'correlation.churn.scope',
            'login_protection',
            'prod',
            'test_secret',
            $k2Key,
        );
        $this->correlationStore->addDistinctBounded(
            $churnScope,
            \Maatify\RateLimiter\Tests\Support\NonAccountKeyOracle::derive('correlation.churn.member', 'login_protection', 'prod', 'test_secret', 'first-fingerprint'),
            600,
            3,
        );
        $this->correlationStore->addDistinctBounded(
            $churnScope,
            \Maatify\RateLimiter\Tests\Support\NonAccountKeyOracle::derive('correlation.churn.member', 'login_protection', 'prod', 'test_secret', 'second-fingerprint'),
            600,
            3,
        );

        $result = $this->pipeline()->process(
            new LoginProtectionPolicy(),
            $this->context($account),
            RateLimitCommand::checkOnly('login_protection'),
            $this->device('winning-hard-fingerprint'),
        );

        $this->assertSame(RateLimitResultDTO::DECISION_HARD_BLOCK, $result->decision);
        $this->assertSame(2, $result->blockLevel);
        $this->assertNull(\Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $k4Key)->checkBlock($k4Key));
        $this->assertSame(2, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $k2Key)->checkBlock($k2Key)?->level);
    }

    public function testRecoveryGuardHandlesNineToTenThenBudgetHandlesEleven(): void
    {
        $account = 'recovery-guard';
        $k4Key = $this->key('otp_protection', 'k4', $account);
        \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $k4Key)->incrementBudget($k4Key, 86400, 9);
        $device = $this->device('recovery-fp', 'HIGH', true);
        $pipeline = $this->pipeline();

        $guard = $pipeline->process(new OtpProtectionPolicy(), $this->context($account), RateLimitCommand::recordFailure('otp_protection'), $device);
        $this->assertSame(RateLimitResultDTO::DECISION_SOFT_BLOCK, $guard->decision);
        $this->assertSame(2, $guard->blockLevel);
        $this->assertSame(60, $guard->retryAfter);
        $this->assertSame(10, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $k4Key)->getBudget($k4Key)?->count);
        $this->assertNull(\Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $this->cooldownKey('otp_protection', $account))->get($this->cooldownKey('otp_protection', $account)));

        $next = $pipeline->process(new OtpProtectionPolicy(), $this->context($account), RateLimitCommand::recordFailure('otp_protection'), $device);
        $this->assertSame(RateLimitResultDTO::DECISION_SOFT_BLOCK, $next->decision);
        $this->assertSame(3, $next->blockLevel);
        $this->assertSame(7200, $next->retryAfter);
        $this->assertSame(11, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $k4Key)->getBudget($k4Key)?->count);
        $this->assertSame(1, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $this->cooldownKey('otp_protection', $account))->get($this->cooldownKey('otp_protection', $account))?->value);
    }

    public function testAntiEquilibriumThirdSoftStaysSoftAndNextFailureBecomesHard(): void
    {
        $account = 'anti-equilibrium';
        $k4Key = $this->key('login_protection', 'k4', $account);
        \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $k4Key)->set($k4Key, 5, 86400);
        $policy = new LoginProtectionPolicy();
        $pipeline = $this->pipeline();

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $soft = $pipeline->process($policy, $this->context($account), RateLimitCommand::checkOnly('login_protection'), $this->device('anti-fp'));
            $this->assertSame(RateLimitResultDTO::DECISION_SOFT_BLOCK, $soft->decision);
            $this->assertSame(1, $soft->blockLevel);
        }
        $this->assertSame(3, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->correlationStore, $this->auxiliaryKey('login_protection', 'anti_equilibrium', $account))->getWatchFlag($this->auxiliaryKey('login_protection', 'anti_equilibrium', $account)));

        \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $k4Key)->set($k4Key, 0, 86400);
        $allow = $pipeline->process($policy, $this->context($account), RateLimitCommand::checkOnly('login_protection'), $this->device('anti-fp'));
        $this->assertSame(RateLimitResultDTO::DECISION_ALLOW, $allow->decision);
        $this->assertSame(3, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->correlationStore, $this->auxiliaryKey('login_protection', 'anti_equilibrium', $account))->getWatchFlag($this->auxiliaryKey('login_protection', 'anti_equilibrium', $account)));

        \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $k4Key)->incrementBudget($k4Key, 86400, 20);
        $failure = $pipeline->process($policy, $this->context($account), RateLimitCommand::recordFailure('login_protection'), $this->device('anti-fp'));
        $this->assertSame(RateLimitResultDTO::DECISION_HARD_BLOCK, $failure->decision);
        $this->assertSame(2, $failure->blockLevel);
        $this->assertNull(\Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $this->cooldownKey('login_protection', $account))->get($this->cooldownKey('login_protection', $account)));
        $this->assertSame(3, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->correlationStore, $this->auxiliaryKey('login_protection', 'anti_equilibrium', $account))->getWatchFlag($this->auxiliaryKey('login_protection', 'anti_equilibrium', $account)));
    }

    public function testCooldownRotationReadsPreviousWritesCurrentAndDoesNotExtend(): void
    {
        $account = 'cooldown-rotation';
        $oldBudgetKey = $this->key('login_protection', 'k4', $account, 'old_secret');
        \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $oldBudgetKey)->incrementBudget($oldBudgetKey, 86400, 20);
        $pipeline = $this->pipeline('old_secret', 'new_secret');

        $first = $pipeline->process(new LoginProtectionPolicy(), $this->context($account), RateLimitCommand::checkOnly('login_protection'), $this->device('rotation-fp'));
        $currentCooldown = $this->cooldownKey('login_protection', $account, 'new_secret');
        $previousCooldown = $this->cooldownKey('login_protection', $account, 'old_secret');
        $this->assertSame(RateLimitResultDTO::DECISION_SOFT_BLOCK, $first->decision);
        $this->assertSame(1, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $currentCooldown)->get($currentCooldown)?->value);
        $this->assertNull(\Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $previousCooldown)->get($previousCooldown));
        $createdAt = \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $currentCooldown)->get($currentCooldown)?->updatedAt;

        $this->clock->setNow(new \DateTimeImmutable('2025-01-01 12:00:30'));
        $second = $pipeline->process(new LoginProtectionPolicy(), $this->context($account), RateLimitCommand::checkOnly('login_protection'), $this->device('rotation-fp'));
        $this->assertSame(RateLimitResultDTO::DECISION_ALLOW, $second->decision);
        $this->assertSame($createdAt, \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $currentCooldown)->get($currentCooldown)?->updatedAt);

        $previousActiveAccount = 'cooldown-previous-active';
        \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $this->key('login_protection', 'k4', $previousActiveAccount, 'old_secret'))->incrementBudget($this->key('login_protection', 'k4', $previousActiveAccount, 'old_secret'), 86400, 20);
        \Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $this->cooldownKey('login_protection', $previousActiveAccount, 'old_secret'))->increment($this->cooldownKey('login_protection', $previousActiveAccount, 'old_secret'), 3600);
        $previousActive = $pipeline->process(new LoginProtectionPolicy(), $this->context($previousActiveAccount), RateLimitCommand::checkOnly('login_protection'), $this->device('rotation-fp'));
        $this->assertSame(RateLimitResultDTO::DECISION_ALLOW, $previousActive->decision);
        $this->assertNull(\Maatify\RateLimiter\Tests\Support\ExpectedStoreLayout::forKey($this->store, $this->cooldownKey('login_protection', $previousActiveAccount, 'new_secret'))->get($this->cooldownKey('login_protection', $previousActiveAccount, 'new_secret')));
    }

    public function testBudgetTrackerIsExceededStaysExactAtNativeBoundaryAndControls(): void
    {
        $key = $this->key('login_protection', 'k4', 'd105-tracker-account');
        // Live cases deliver valid active BudgetStateDTOs via the E1 view; expired/equality
        // cases deliberately return an unfiltered DTO from the test-local store as defensive
        // predicate controls (a conforming RateLimitStoreInterface returns null at expiry).
        $cases = [
            // Valid live state — native max: PHP64 overflow witness (elapsed = 86399 < 86400 -> exceeded)
            'native_max_one_second_before_expiry' => [PHP_INT_MAX, new BudgetStateDTO(20, PHP_INT_MAX - 86399), 20, true],
            // Defensive predicate control — exact expiration equality at native max (elapsed = 86400 -> not exceeded)
            'native_max_exact_expiry' => [PHP_INT_MAX, new BudgetStateDTO(20, PHP_INT_MAX - 86400), 20, false],
            // Valid live state — native max same second
            'native_max_same_second' => [PHP_INT_MAX, new BudgetStateDTO(20, PHP_INT_MAX), 20, true],
            // Native32 controls (valid live + defensive predicate equality)
            'native32_one_second_before_expiry' => [2147483647, new BudgetStateDTO(20, 2147483647 - 86399), 20, true],
            'native32_exact_expiry' => [2147483647, new BudgetStateDTO(20, 2147483647 - 86400), 20, false],
            // Ordinary active (valid live) and expired (defensive predicate control)
            'ordinary_active' => [100_000, new BudgetStateDTO(20, 50_000), 20, true],
            'ordinary_expired' => [100_000, new BudgetStateDTO(20, 13_600), 20, false],
            // Valid live state — future epoch
            'future_epoch' => [1_000, new BudgetStateDTO(20, 5_000), 20, true],
            'future_epoch_at_native_max' => [PHP_INT_MAX - 1, new BudgetStateDTO(20, PHP_INT_MAX), 20, true],
            // Epoch zero (DEC-017 valid live; exact expiry is defensive predicate control)
            'epoch_zero_same_second' => [0, new BudgetStateDTO(20, 0), 20, true],
            'epoch_zero_one_second_before_expiry' => [86399, new BudgetStateDTO(20, 0), 20, true],
            'epoch_zero_exact_expiry' => [86400, new BudgetStateDTO(20, 0), 20, false],
            // Valid live below-threshold and conforming absent/expired store state
            'below_threshold' => [PHP_INT_MAX, new BudgetStateDTO(19, PHP_INT_MAX - 86399), 20, false],
            'absent_budget' => [PHP_INT_MAX, null, 20, false],
        ];

        foreach ($cases as $label => [$now, $state, $limit, $expected]) {
            $clock = new FixedClock('@' . $now);
            $store = $this->customBudgetAndCooldownStore($clock, $state !== null ? [$key => $state] : [], []);
            $tracker = new BudgetTracker($store->e1Keyspace(), $clock);

            self::assertSame($expected, $tracker->isExceeded($key, $limit), $label);
            self::assertSame(0, $store->writeCount(), $label);
        }

        // DEC-017: negative epochStart or negative clock now fails explicitly with non-backend RateLimiterException and zero writes.
        $clock = new FixedClock('@' . PHP_INT_MAX);
        $negEpochStore = $this->customBudgetAndCooldownStore($clock, [$key => new BudgetStateDTO(20, -1)], []);
        $negEpochTracker = new BudgetTracker($negEpochStore->e1Keyspace(), $clock);
        try {
            $negEpochTracker->isExceeded($key, 20);
            self::fail('Expected RateLimiterException for negative budget epochStart.');
        } catch (\Throwable $e) {
            self::assertNotInstanceOf(BackendFailureException::class, $e);
            self::assertInstanceOf(RateLimiterException::class, $e);
            self::assertSame('Budget epochStart timestamp must be a non-negative Unix timestamp.', $e->getMessage());
            self::assertSame(0, $negEpochStore->writeCount());
        }

        $negClock = new FixedClock('@-1');
        $negClockStore = $this->customBudgetAndCooldownStore($negClock, [$key => new BudgetStateDTO(20, 0)], []);
        $negClockTracker = new BudgetTracker($negClockStore->e1Keyspace(), $negClock);
        try {
            $negClockTracker->isExceeded($key, 20);
            self::fail('Expected RateLimiterException for negative clock timestamp.');
        } catch (\Throwable $e) {
            self::assertNotInstanceOf(BackendFailureException::class, $e);
            self::assertInstanceOf(RateLimiterException::class, $e);
            self::assertSame('Budget clock timestamp must be a non-negative Unix timestamp.', $e->getMessage());
            self::assertSame(0, $negClockStore->writeCount());
        }
    }

    public function testPipelineAcquireBudgetCooldownReturnsExactIntOnCurrentAndPreviousBranches(): void
    {
        $policy = new LoginProtectionPolicy();
        $account = 'd42-pipeline-cooldown';
        $device = $this->device('d42-fp');
        $currentKey = $this->cooldownKey('login_protection', $account, 'new_secret');
        $previousKey = $this->cooldownKey('login_protection', $account, 'old_secret');

        $invoke = static function (EvaluationPipeline $pipeline, int $cooldownSeconds) use ($policy, $account, $device): array {
            $method = new \ReflectionMethod($pipeline, 'acquireBudgetCooldown');

            /** @var array{issued: bool, retryAfter: int} $result */
            $result = $method->invoke($pipeline, $policy, $account, $device, $cooldownSeconds, null);

            return $result;
        };

        // 1. Current marker at native boundary: updatedAt + 3600 overflows int to float without fix.
        $clock = new FixedClock('@' . PHP_INT_MAX);
        $currentStore = $this->customBudgetAndCooldownStore($clock, [], [$currentKey => new RateLimitStateDTO(1, PHP_INT_MAX)]);
        $currentPipeline = $this->pipelineWithStore($currentStore, $clock, 'old_secret', 'new_secret');
        $currentResult = $invoke($currentPipeline, 3600);
        self::assertFalse($currentResult['issued']);
        self::assertSame(3600, $currentResult['retryAfter']);
        self::assertSame(0, $currentStore->writeCount());

        // 2. Previous marker at native boundary when Current is absent.
        $previousStore = $this->customBudgetAndCooldownStore($clock, [], [$previousKey => new RateLimitStateDTO(1, PHP_INT_MAX)]);
        $previousPipeline = $this->pipelineWithStore($previousStore, $clock, 'old_secret', 'new_secret');
        $previousResult = $invoke($previousPipeline, 3600);
        self::assertFalse($previousResult['issued']);
        self::assertSame(3600, $previousResult['retryAfter']);
        self::assertSame(0, $previousStore->writeCount());

        // 3. Exact expiry equality, future marker positive remainder / representable upper bound / clamp / overflow refusal.
        $expiryStore = $this->customBudgetAndCooldownStore($clock, [], [$currentKey => new RateLimitStateDTO(1, PHP_INT_MAX - 3600)]);
        $expiryResult = $invoke($this->pipelineWithStore($expiryStore, $clock, 'old_secret', 'new_secret'), 3600);
        self::assertSame(['issued' => false, 'retryAfter' => 0], $expiryResult);
        self::assertSame(0, $expiryStore->writeCount());

        $skewClock = new FixedClock('@1000');
        $skewStore = $this->customBudgetAndCooldownStore($skewClock, [], [$currentKey => new RateLimitStateDTO(1, 1005)]);
        $clampedResult = $invoke($this->pipelineWithStore($skewStore, $skewClock, 'old_secret', 'new_secret'), -10);
        self::assertSame(['issued' => false, 'retryAfter' => 0], $clampedResult);
        self::assertSame(0, $skewStore->writeCount());

        $positiveSkewStore = $this->customBudgetAndCooldownStore($skewClock, [], [$currentKey => new RateLimitStateDTO(1, 1015)]);
        $positiveSkewResult = $invoke($this->pipelineWithStore($positiveSkewStore, $skewClock, 'old_secret', 'new_secret'), -10);
        self::assertSame(['issued' => false, 'retryAfter' => 5], $positiveSkewResult);
        self::assertSame(0, $positiveSkewStore->writeCount());

        $upperBoundClock = new FixedClock('@3600');
        $upperBoundStore = $this->customBudgetAndCooldownStore($upperBoundClock, [], [$currentKey => new RateLimitStateDTO(1, PHP_INT_MAX)]);
        $upperBoundResult = $invoke($this->pipelineWithStore($upperBoundStore, $upperBoundClock, 'old_secret', 'new_secret'), 3600);
        self::assertSame(['issued' => false, 'retryAfter' => PHP_INT_MAX], $upperBoundResult);
        self::assertSame(0, $upperBoundStore->writeCount());

        $overflowStore = $this->customBudgetAndCooldownStore($skewClock, [], [$currentKey => new RateLimitStateDTO(1, PHP_INT_MAX)]);
        try {
            $invoke($this->pipelineWithStore($overflowStore, $skewClock, 'old_secret', 'new_secret'), 3600);
            self::fail('Expected RateLimiterException when pipeline cooldown remaining exceeds native int.');
        } catch (\Throwable $e) {
            self::assertNotInstanceOf(BackendFailureException::class, $e);
            self::assertInstanceOf(RateLimiterException::class, $e);
            self::assertSame('Score arithmetic overflow: cooldown remaining is not representable as a PHP integer.', $e->getMessage());
            self::assertSame(0, $overflowStore->writeCount());
        }

        // 4. DEC-017: negative updatedAt and negative clock timestamp fail explicitly with zero writes.
        $negStore = $this->customBudgetAndCooldownStore($skewClock, [], [$currentKey => new RateLimitStateDTO(1, -1)]);
        try {
            $invoke($this->pipelineWithStore($negStore, $skewClock, 'old_secret', 'new_secret'), 3600);
            self::fail('Expected RateLimiterException for negative cooldown updatedAt.');
        } catch (\Throwable $e) {
            self::assertNotInstanceOf(BackendFailureException::class, $e);
            self::assertInstanceOf(RateLimiterException::class, $e);
            self::assertSame('Cooldown updatedAt timestamp must be a non-negative Unix timestamp.', $e->getMessage());
            self::assertSame(0, $negStore->writeCount());
        }

        $negClock = new FixedClock('@-1');
        $negClockStore = $this->customBudgetAndCooldownStore($negClock, [], [$currentKey => new RateLimitStateDTO(1, 0)]);
        try {
            $invoke($this->pipelineWithStore($negClockStore, $negClock, 'old_secret', 'new_secret'), 3600);
            self::fail('Expected RateLimiterException for negative cooldown clock timestamp.');
        } catch (\Throwable $e) {
            self::assertNotInstanceOf(BackendFailureException::class, $e);
            self::assertInstanceOf(RateLimiterException::class, $e);
            self::assertSame('Cooldown clock timestamp must be a non-negative Unix timestamp.', $e->getMessage());
            self::assertSame(0, $negClockStore->writeCount());
        }
    }

    public function testPublicProcessSurfacesNonBackendCooldownRangeRefusalWithRepresentableControl(): void
    {
        $policy = new LoginProtectionPolicy(); // threshold = 20, cooldown_seconds = 3600, precheck_enforcement = true
        $account = 'd42-process-range-refusal';
        $device = $this->device('d42-process-fp');
        $k4Key = $this->key('login_protection', 'k4', $account, 'new_secret');
        $currentCooldownKey = $this->cooldownKey('login_protection', $account, 'new_secret');

        // 1. Public process() refusal: active account budget + existing future marker whose exact remaining > PHP_INT_MAX.
        $refusalClock = new FixedClock('@1000');
        $refusalStore = $this->customBudgetAndCooldownStore(
            $refusalClock,
            [$k4Key => new BudgetStateDTO(20, 1000)],
            [$currentCooldownKey => new RateLimitStateDTO(1, PHP_INT_MAX)],
        );
        $refusalPipeline = $this->pipelineWithStore($refusalStore, $refusalClock, 'old_secret', 'new_secret');
        try {
            $refusalPipeline->process($policy, $this->context($account), RateLimitCommand::checkOnly('login_protection'), $device);
            self::fail('Expected RateLimiterException from public EvaluationPipeline::process() on unrepresentable cooldown remaining.');
        } catch (\Throwable $e) {
            self::assertNotInstanceOf(BackendFailureException::class, $e);
            self::assertInstanceOf(RateLimiterException::class, $e);
            self::assertSame('Score arithmetic overflow: cooldown remaining is not representable as a PHP integer.', $e->getMessage());
            // No new cooldown issued on this checkOnly path.
            self::assertSame(0, $refusalStore->writeCount());
        }

        // 2. Paired representable control: same budget/marker/command at now = 3600 -> exact remaining = PHP_INT_MAX (fits native int).
        // Proves the path reached cooldown eligibility & existing marker rather than failing earlier.
        $controlClock = new FixedClock('@3600');
        $controlStore = $this->customBudgetAndCooldownStore(
            $controlClock,
            [$k4Key => new BudgetStateDTO(20, 3600)],
            [$currentCooldownKey => new RateLimitStateDTO(1, PHP_INT_MAX)],
        );
        $controlPipeline = $this->pipelineWithStore($controlStore, $controlClock, 'old_secret', 'new_secret');
        $result = $controlPipeline->process($policy, $this->context($account), RateLimitCommand::checkOnly('login_protection'), $device);
        self::assertSame(RateLimitResultDTO::DECISION_ALLOW, $result->decision);
        self::assertSame(0, $controlStore->writeCount());
    }

    private function pipelineWithStore(
        InMemoryRateLimitStore $store,
        FixedClock $clock,
        ?string $previousSecret = null,
        string $currentSecret = 'test_secret',
        string $env = 'prod',
    ): EvaluationPipeline {
        return new EvaluationPipeline(
            $store,
            new StatefulInMemoryCorrelationStore($clock),
            new DecayCalculator($clock),
            $currentSecret,
            $env,
            $clock,
            $clock,
            null,
            null,
            $previousSecret,
        );
    }

    /**
     * @param array<string, BudgetStateDTO> $e1Budgets
     * @param array<string, RateLimitStateDTO> $e1Scores
     */
    private function customBudgetAndCooldownStore(FixedClock $clock, array $e1Budgets, array $e1Scores): InMemoryRateLimitStore
    {
        return new class ($clock, $e1Budgets, $e1Scores) extends InMemoryRateLimitStore {
            private bool $isFixtureAccountView = false;

            /**
             * @param array<string, BudgetStateDTO> $e1Budgets
             * @param array<string, RateLimitStateDTO> $e1Scores
             */
            public function __construct(
                FixedClock $clock,
                private readonly array $e1Budgets,
                private readonly array $e1Scores,
            ) {
                parent::__construct($clock);
            }

            protected function initializeAccountView(object $view): void
            {
                parent::initializeAccountView($view);
                if ($view instanceof self) {
                    $view->isFixtureAccountView = true;
                }
            }

            public function get(string $key): ?RateLimitStateDTO
            {
                if ($this->isFixtureAccountView && array_key_exists($key, $this->e1Scores)) {
                    return $this->e1Scores[$key];
                }

                return parent::get($key);
            }

            public function getBudget(string $key): ?BudgetStateDTO
            {
                if ($this->isFixtureAccountView) {
                    return $this->e1Budgets[$key] ?? null;
                }

                return parent::getBudget($key);
            }

            public function getBudgetAt(string $key, int $now): ?BudgetStateDTO
            {
                return $this->getBudget($key);
            }

            public function peekBudget(string $key): ?BudgetStateDTO
            {
                return $this->getBudget($key);
            }

            public function peekBudgetAt(string $key, int $now): ?BudgetStateDTO
            {
                return $this->getBudget($key);
            }
        };
    }

    private function pipeline(?string $previousSecret = null, string $currentSecret = 'test_secret', string $env = 'prod'): EvaluationPipeline
    {
        return new EvaluationPipeline(
            $this->store,
            $this->correlationStore,
            new DecayCalculator($this->clock),
            $currentSecret,
            $env,
            $this->clock,
            $this->clock,
            null,
            null,
            $previousSecret,
        );
    }

    private function customBudgetPolicy(?int $knownDeviceMicroCap): BlockPolicyInterface
    {
        return new class ($knownDeviceMicroCap) implements BlockPolicyInterface {
            public function __construct(private readonly ?int $knownDeviceMicroCap) {}

            public function getName(): string
            {
                return 'custom_authentication_flow';
            }

            public function getScoreThresholds(): PolicyThresholdsDTO
            {
                return new PolicyThresholdsDTO(k4: new ScoreThresholdsDTO(100, 200, 300));
            }

            public function getScoreDeltas(): ScoreDeltasDTO
            {
                return new ScoreDeltasDTO(
                    k2_missing_fp: 4,
                    k4_failure: 3,
                    k4_repeated_missing_fp: 6,
                    k5_failure: 2,
                );
            }

            public function getFailureMode(): string
            {
                return 'FAIL_CLOSED';
            }

            public function getBudgetConfig(): BudgetConfigDTO
            {
                return new BudgetConfigDTO(
                    threshold: 3,
                    block_level: 4,
                    cooldown_seconds: 3600,
                    trusted_session_floor_level: 2,
                    precheck_enforcement: false,
                    known_device_micro_cap: $this->knownDeviceMicroCap,
                    recovery_collision_guard_enabled: false,
                );
            }
        };
    }

    private function context(string $account, string $ip = '198.51.100.40'): RateLimitContextDTO
    {
        return new RateLimitContextDTO($ip, 'Chrome/123', $account, ['device' => 'stable']);
    }

    private function device(string $fingerprint = 'fp', string $confidence = 'MEDIUM', bool $trusted = false, bool $previouslyVerified = false): DeviceIdentityDTO
    {
        return new DeviceIdentityDTO($fingerprint, $confidence, $trusted, false, 'chrome/123', $previouslyVerified);
    }

    private function key(string $policy, string $type, string $scope, string $secret = 'test_secret'): string
    {
        return \Maatify\RateLimiter\Tests\Support\FixtureKeys::scope(($type), ($policy), 'prod', ($scope), $secret);
    }

    private function microCapKey(string $policy, string $account, string $fingerprint, string $secret = 'test_secret', string $env = 'prod'): string
    {
        return (new \Maatify\RateLimiter\Service\E1AccountScopeKeyDeriver(($env)))->derive('microcap.k5', ($policy), ($account), $secret, ($fingerprint));
    }

    private function cooldownKey(string $policy, string $account, string $secret = 'test_secret'): string
    {
        return (new \Maatify\RateLimiter\Service\E1AccountScopeKeyDeriver('prod'))->derive('budget_cooldown', ($policy), ($account), $secret);
    }

    private function auxiliaryKey(
        string $policy,
        string $purpose,
        string $account,
        string $secret = 'test_secret',
    ): string {
        return (new \Maatify\RateLimiter\Service\E1AccountScopeKeyDeriver('prod'))->derive('aux.' . ($purpose), ($policy), ($account), $secret);
    }

    private function correlationK2Key(string $policy, string $ip = '198.51.100.40', string $secret = 'test_secret'): string
    {
        return \Maatify\RateLimiter\Tests\Support\NonAccountKeyOracle::k2($policy, 'prod', $ip, 'chrome/123', $secret);
    }
}
