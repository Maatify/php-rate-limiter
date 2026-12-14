<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Service;

use Maatify\RateLimiter\Config\AdmissionReservationPolicyInterface;
use Maatify\RateLimiter\Config\BlockPolicyInterface;
use Maatify\RateLimiter\Enum\AdmissionLaneEnum;
use Maatify\RateLimiter\Enum\PolicyCapabilityEnum;
use Maatify\RateLimiter\Config\PolicyCapabilityProviderInterface;
use Maatify\RateLimiter\Config\FailureFallbackConfigurationProviderInterface;
use Maatify\RateLimiter\Enum\FailureFallbackDimensionEnum;
use Maatify\RateLimiter\DTO\FailureFallbackConfigurationDTO;
use Maatify\RateLimiter\Service\DeviceIdentityResolverInterface;
use Maatify\RateLimiter\Contract\FailureSignalEmitterInterface;
use Maatify\RateLimiter\Service\RateLimiterInterface;
use Maatify\RateLimiter\Service\RateLimiterRuntimeInterface;
use Maatify\RateLimiter\Config\KnownDeviceAccountAllowancePolicyInterface;
use Maatify\RateLimiter\Config\PostPunishmentReentryPolicyInterface;
use Maatify\RateLimiter\Exception\RateLimitConcurrencyException;
use Maatify\RateLimiter\DTO\RateLimitContextDTO;
use Maatify\RateLimiter\Command\RateLimitCommand;
use Maatify\RateLimiter\DTO\RateLimitContextMetadataDTO;
use Maatify\RateLimiter\DTO\RateLimitMetadataDTO;
use Maatify\RateLimiter\DTO\RateLimitResultDTO;
use Maatify\RateLimiter\Exception\RateLimiterException;
use Maatify\RateLimiter\Repository\RequestAtomicStoreInterface;
use Maatify\RateLimiter\Exception\BackendFailureException;
use Maatify\SharedCommon\Contracts\ClockInterface;

/**
 * Implements the composite RateLimiterRuntimeInterface.
 *
 * Coordinates policy registration, public evaluation, circuit breaking,
 * failure-mode fallback, and the circuit-boundary orchestration of the public
 * one-shot post-punishment lifecycle claim.
 */
class RateLimiterEngine implements RateLimiterRuntimeInterface, AdmissionBindingControlInterface, AdmissionBindingEpochInterface, AdmissionFenceControlInterface, AdmissionSharedConfigControlInterface, OwnedResources
{
    /**
     * DEC-041: the resources every independent call of this engine owns, and the context domain they are bound to (and its provider, held for
     * the engine's lifetime).
     *
     * @var list<object>
     */
    private readonly array $resources;

    private readonly ContextDomain $domain;

    /** @var array<string, BlockPolicyInterface> */
    private array $policies = [];

    /**
     * @param DeviceIdentityResolverInterface $deviceResolver Request identity resolver.
     * @param EvaluationPipeline $pipeline Normal evaluation pipeline.
     * @param CircuitBreaker $circuitBreaker Backend failure state machine.
     * @param FailureModeResolver $failureResolver Failure-mode selector.
     * @param FailureSignalEmitterInterface $emitter Failure transition sink.
     * @param ClockInterface $clock Source of fallback timestamps.
     * @param BlockPolicyInterface[] $policies Policies available by name.
     * @param ?AdmissionRuntime $admission Optional internal admission runtime. Constructed by
     *                                     `RateLimiterBuilder::build()` when a registered policy declares
     *                                     `PolicyCapabilityEnum::ADMISSION_RESERVATION` (and `null` otherwise);
     *                                     a non-null collaborator is required (alongside policy and
     *                                     admission-capability validation at registration) for any policy
     *                                     declaring the admission capability.
     */
    public function __construct(
        private readonly DeviceIdentityResolverInterface $deviceResolver,
        private readonly EvaluationPipeline $pipeline,
        private readonly CircuitBreaker $circuitBreaker,
        private readonly FailureModeResolver $failureResolver,
        FailureSignalEmitterInterface $emitter,
        private ClockInterface $clock,
        array $policies,
        private readonly ?AdmissionRuntime $admission = null,
    ) {
        $this->clock = HostClock::of($this->clock);
        // Retain the historical constructor boundary; transition signals are
        // emitted by CircuitBreaker at the actual state transition.
        unset($emitter);

        foreach ($policies as $policy) {
            $this->registerPolicy($policy);
        }
        $this->resources = OwnershipRegistry::collect([$this->pipeline, $this->circuitBreaker, $this->admission], [$this], [$this->clock]);
        $this->domain = OwnershipRegistry::adopt($this->resources, $this);
    }

    /** @return list<object> */
    public function ownedResources(): array
    {
        return $this->resources;
    }

    /**
     * DEC-041: one independent call. The whole resource set is acquired all-or-none before the clock, the breaker, any Host call or any
     * state is touched; the slots are released last, after the call's signals and clock reading.
     *
     * @template T
     * @param callable(): T $call
     * @return T
     */
    private function exclusive(string $entry, callable $call): mixed
    {
        $scope = OwnershipRegistry::acquire($this->resources, $entry, $this->domain);
        try {
            return $call();
        } finally {
            $scope->release();
        }
    }

    private function registerPolicy(BlockPolicyInterface $policy): void
    {
        $capabilities = $this->capabilities($policy);
        $hasApi = in_array(PolicyCapabilityEnum::API_OVERUSE, $capabilities, true);
        $hasAuth = $this->isAuthRelated($policy, $capabilities);
        $configuration = $policy instanceof FailureFallbackConfigurationProviderInterface
            ? $policy->getFailureFallbackConfiguration()
            : null;

        if ($hasAuth && $hasApi) {
            throw new RateLimiterException("Policy {$policy->getName()} invalid: Authentication and API_OVERUSE capabilities cannot be combined.");
        }

        if ($configuration !== null) {
            $this->validateFallbackConfiguration($policy, $configuration);
        }

        if ($hasAuth) {
            $thresholds = $policy->getScoreThresholds();
            if ($thresholds->k4 === null
                || $thresholds->k4->l1 <= 0
                || $thresholds->k4->l1 > $thresholds->k4->l2
                || $thresholds->k4->l2 > $thresholds->k4->l3) {
                throw new RateLimiterException("Policy {$policy->getName()} invalid: Must enforce Account (K4) thresholds; authentication K4 thresholds must be positive and monotonic.");
            }
            $deltas = $policy->getScoreDeltas();
            if ($deltas->k4_failure <= 0) {
                throw new RateLimiterException("Policy {$policy->getName()} invalid: Authentication policies require a positive K4 failure delta.");
            }
            if ($policy->getBudgetConfig() === null) {
                throw new RateLimiterException("Policy {$policy->getName()} invalid: Authentication policies require BudgetConfig.");
            }
            if ($deltas->k2_missing_fp <= 0
                && $deltas->k4_repeated_missing_fp <= 0
                && $deltas->k5_failure <= 0) {
                throw new RateLimiterException("Policy {$policy->getName()} invalid: Authentication policies require a device-aware positive signal.");
            }
            if ($policy->getFailureMode() !== 'FAIL_CLOSED') {
                throw new RateLimiterException("Policy {$policy->getName()} invalid: FAIL_OPEN is not allowed; authentication policies must use FAIL_CLOSED.");
            }
            if ($configuration === null
                || ! $configuration->hasDimension(FailureFallbackDimensionEnum::ACCOUNT)
                || ! $configuration->hasDimension(FailureFallbackDimensionEnum::IP_PREFIX)) {
                throw new RateLimiterException("Policy {$policy->getName()} invalid: Authentication policies require a bounded fallback configuration with ACCOUNT and IP_PREFIX dimensions.");
            }
        }

        if ($hasApi) {
            if ($configuration === null
                || ! $configuration->hasDimension(FailureFallbackDimensionEnum::IP_PREFIX)
                || ! $configuration->hasDimension(FailureFallbackDimensionEnum::IP_PREFIX_NORMALIZED_USER_AGENT)) {
                throw new RateLimiterException("Policy {$policy->getName()} invalid: API_OVERUSE requires a bounded fallback configuration with IP_PREFIX and IP_PREFIX_NORMALIZED_USER_AGENT dimensions.");
            }
            if ($configuration->hasDimension(FailureFallbackDimensionEnum::ACCOUNT)) {
                throw new RateLimiterException("Policy {$policy->getName()} invalid: API_OVERUSE fallback configuration must not include an ACCOUNT dimension; account-level enforcement in degraded API mode is forbidden.");
            }
        }
        if ($policy->getFailureMode() === 'FAIL_OPEN' && ! $hasApi) {
            throw new RateLimiterException("Policy {$policy->getName()} invalid: FAIL_OPEN requires API_OVERUSE capability and a bounded fallback configuration.");
        }

        if ($policy instanceof PostPunishmentReentryPolicyInterface) {
            $thresholds = $policy->getScoreThresholds();
            if ($thresholds->k4 === null) {
                throw new RateLimiterException("Policy {$policy->getName()} invalid: Must enforce Account (K4) thresholds.");
            }
            if ($thresholds->k4->l1 <= 0 || $thresholds->k4->l1 > $thresholds->k4->l2 || $thresholds->k4->l2 > $thresholds->k4->l3) {
                throw new RateLimiterException("Policy {$policy->getName()} invalid: K4 thresholds must be positive and monotonic.");
            }
            if ($policy->getBudgetConfig() === null) {
                throw new RateLimiterException("Policy {$policy->getName()} invalid: Missing required BudgetConfig.");
            }
        }

        $mode = $policy->getFailureMode();
        if (!in_array($mode, ['FAIL_CLOSED', 'FAIL_OPEN'])) {
            throw new RateLimiterException("Policy {$policy->getName()} invalid: Unknown failure mode '$mode'.");
        }
        if ($policy instanceof PostPunishmentReentryPolicyInterface && $mode === 'FAIL_OPEN') {
            throw new RateLimiterException("Policy {$policy->getName()} invalid: post-punishment re-entry cannot use FAIL_OPEN.");
        }

        if ($hasApi) {
            $thresholds = $policy->getScoreThresholds();
            if ($thresholds->k1 === null || $thresholds->k2 === null || $thresholds->k3 === null) {
                throw new RateLimiterException("Policy {$policy->getName()} invalid: Must enforce K1, K2, and K3.");
            }
            foreach (['k1' => $thresholds->k1, 'k2' => $thresholds->k2, 'k3' => $thresholds->k3] as $scope => $scopeThresholds) {
                if ($scopeThresholds->l1 <= 0
                    || $scopeThresholds->l2 <= 0
                    || $scopeThresholds->l3 <= 0
                    || $scopeThresholds->l1 > $scopeThresholds->l2
                    || $scopeThresholds->l2 > $scopeThresholds->l3) {
                    throw new RateLimiterException("Policy {$policy->getName()} invalid: API_OVERUSE {$scope} thresholds must be positive and monotonic.");
                }
            }
            if ($policy->getScoreDeltas()->access <= 0) {
                throw new RateLimiterException("Policy {$policy->getName()} invalid: API_OVERUSE requires a positive access delta.");
            }
        }

        // The allowance is an authentication capability (isAuthRelated), so
        // every authentication prerequisite above already applies and API_OVERUSE
        // is rejected. Its own promise is per-device K5 enforcement.
        if ($policy instanceof KnownDeviceAccountAllowancePolicyInterface
            && ($allowance = $policy->getKnownDeviceAccountAllowance()) !== null) {
            $k5 = $policy->getScoreThresholds()->k5;
            if ($allowance < 1) {
                throw new RateLimiterException("Policy {$policy->getName()} invalid: Known-device account allowance must be a positive integer.");
            }
            if ($policy->getScoreDeltas()->k5_failure <= 0) {
                throw new RateLimiterException("Policy {$policy->getName()} invalid: Known-device account allowance requires a positive K5 failure delta.");
            }
            if ($k5 === null || $k5->l1 <= 0 || $k5->l1 > $k5->l2 || $k5->l2 > $k5->l3) {
                throw new RateLimiterException("Policy {$policy->getName()} invalid: Known-device account allowance requires positive, monotonic K5 thresholds.");
            }
        }

        if (in_array(PolicyCapabilityEnum::DISTRIBUTED_ACCOUNT, $capabilities, true)
            && ($policy->getScoreDeltas()->k4_failure <= 0 || $policy->getScoreThresholds()->k4 === null)) {
            throw new RateLimiterException("Policy {$policy->getName()} invalid: Distributed-account behavior requires a positive K4 failure delta and K4 thresholds.");
        }
        $this->assertAdmissionCapability($policy, $capabilities);
        $this->policies[$policy->getName()] = $policy;
    }

    /**
     * Admission-capability rules. The authentication prerequisites above already apply because the capability is
     * authentication-related (so `API_OVERUSE`, `FAIL_OPEN` and a missing BudgetConfig are rejected there). The
     * dormancy check is last: a policy that is invalid for another reason reports that reason first.
     *
     * @param list<PolicyCapabilityEnum> $capabilities
     */
    private function assertAdmissionCapability(BlockPolicyInterface $policy, array $capabilities): void
    {
        $declares = in_array(PolicyCapabilityEnum::ADMISSION_RESERVATION, $capabilities, true);
        $implements = $policy instanceof AdmissionReservationPolicyInterface;

        if ($implements && ! $declares) {
            throw new RateLimiterException("Policy {$policy->getName()} invalid: AdmissionReservationPolicyInterface requires the ADMISSION_RESERVATION capability.");
        }
        if (! $declares) {
            return;
        }
        if (! $policy instanceof AdmissionReservationPolicyInterface) {
            throw new RateLimiterException("Policy {$policy->getName()} invalid: ADMISSION_RESERVATION requires AdmissionReservationPolicyInterface.");
        }
        if (trim($policy->getAdmissionBudgetGroup()) === '') {
            throw new RateLimiterException("Policy {$policy->getName()} invalid: the admission budget group must not be empty.");
        }
        if ($this->admission === null) {
            throw new RateLimiterException("Policy {$policy->getName()} invalid: ADMISSION_RESERVATION is not available: no admission runtime is configured.");
        }
    }

    /**
     * Reject a fallback configuration with a duplicate, non-positive, or
     * non-bounded rule. This is the sole generic validation for the
     * effective configuration; official presets and direct custom policies
     * are checked identically.
     */
    private function validateFallbackConfiguration(BlockPolicyInterface $policy, FailureFallbackConfigurationDTO $configuration): void
    {
        $seenDimensions = [];
        foreach ($configuration->rules as $rule) {
            if (isset($seenDimensions[$rule->dimension->value])) {
                throw new RateLimiterException("Policy {$policy->getName()} invalid: Fallback configuration declares a duplicate {$rule->dimension->value} dimension.");
            }
            $seenDimensions[$rule->dimension->value] = true;

            if ($rule->limit <= 0) {
                throw new RateLimiterException("Policy {$policy->getName()} invalid: Fallback configuration {$rule->dimension->value} limit must be positive.");
            }
            if ($rule->windowSeconds <= 0) {
                throw new RateLimiterException("Policy {$policy->getName()} invalid: Fallback configuration {$rule->dimension->value} window must be positive.");
            }
        }
    }

    /** @return list<PolicyCapabilityEnum> */
    private function capabilities(BlockPolicyInterface $policy): array
    {
        if (! $policy instanceof PolicyCapabilityProviderInterface) {
            return [];
        }

        $capabilities = $this->hostPolicy(fn() => $policy->getCapabilities());
        foreach ($capabilities as $capability) {
            // Runtime validation intentionally protects the public boundary
            // even when a deliberately invalid fixture lies to static analysis.
            // @phpstan-ignore-next-line instanceof.alwaysTrue
            if (! $capability instanceof PolicyCapabilityEnum) {
                throw new RateLimiterException("Policy {$policy->getName()} invalid: Capabilities must be PolicyCapabilityEnum values.");
            }
        }

        return $capabilities;
    }

    /** @param list<PolicyCapabilityEnum> $capabilities */
    private function isAuthRelated(BlockPolicyInterface $policy, array $capabilities): bool
    {
        return $policy instanceof PostPunishmentReentryPolicyInterface
            || $policy instanceof KnownDeviceAccountAllowancePolicyInterface
            || in_array(PolicyCapabilityEnum::ADMISSION_RESERVATION, $capabilities, true)
            || in_array(PolicyCapabilityEnum::CREDENTIAL_SPRAY, $capabilities, true)
            || in_array(PolicyCapabilityEnum::DISTRIBUTED_ACCOUNT, $capabilities, true)
            || in_array(PolicyCapabilityEnum::TRUSTED_AUTHENTICATION, $capabilities, true);
    }

    /**
     * Evaluate a request using the policy named by its command.
     *
     * Explicitly typed operational backend failures are converted to the
     * policy's configured failure mode and may use the bounded local fallback
     * limiter. Unknown throwables, TypeError, invalid input, and malformed
     * state preserve their original exception contracts.
     */
    public function limit(RateLimitContextDTO $context, RateLimitCommand $request): RateLimitResultDTO
    {
        // One reading of the Host clock for the whole call (#153 phase 2, LT-P2-05).
        return $this->exclusive('limit', fn(): RateLimitResultDTO => $this->clock instanceof RequestScopedClock
            ? $this->clock->holding(fn(): RateLimitResultDTO => $this->evaluate($context, $request))
            : $this->evaluate($context, $request));
    }

    /**
     * T-5: run one recovery step in its own conditional held save (`transactRequest()`, DEC-051) on the shared
     * `RequestAtomicStoreInterface` so its held lease and state writes are committed together under the store's
     * pre-write validation and conflict checks (a pre-write rejection, callback abort, or conflict exhaustion leaves
     * held writes unsaved; no rollback is promised for Redis runtime errors after writes begin). If `transactRequest()`
     * throws a typed `BackendFailureException`, the step reruns with its lease and state kept in this process only,
     * the way an outage keeps them.
     *
     * A `BackendFailureException` does not establish that nothing was stored (`RequestAtomicStoreInterface`, DEC-051):
     * raised before the save was applied, it leaves nothing saved; raised while awaiting the reply to the save, it
     * leaves the outcome unknown (the save may have applied in full). This method neither rolls the save back nor
     * learns whether it was applied.
     *
     * @param callable(bool): ?RateLimitResultDTO $recover
     */
    private function recoverAllOrNothing(RequestAtomicStoreInterface $store, callable $recover): ?RateLimitResultDTO
    {
        $saved = false;
        try {
            $this->circuitBreaker->holdSignals();
            try {
                $result = $store->transactRequest(function () use ($recover): ?RateLimitResultDTO {
                    $this->circuitBreaker->holdSignals();

                    return $recover(false);
                });
            } catch (BackendFailureException $unsaved) {
                // Outcome unknown: possibly applied in full before a lost reply, never in part; reruns in memory only.
                $this->circuitBreaker->holdSignals();
                $result = $recover(true);
            }
            $saved = true;

            return $result;
        } finally {
            $this->circuitBreaker->releaseSignals($saved);
        }
    }

    /** T-5: set while an outage during a saved-with-the-request recovery step is repeated with the sequential writes. */
    private bool $sequentialRecovery = false;

    private function evaluate(RateLimitContextDTO $context, RateLimitCommand $request): RateLimitResultDTO
    {
        $policy = $this->policies[$request->policyName] ?? null;
        if (!$policy) {
            throw new RateLimiterException("Policy not found: {$request->policyName}");
        }

        $policyName = $this->hostPolicy(fn() => $policy->getName());

        // #185 F-185-11: the access charge must be a PHP int; checked before any I/O.
        ScoreArithmetic::product($this->hostPolicy(fn() => $policy->getScoreDeltas())->access, $request->cost, 'access delta × command cost');

        // Circuit-breaker preflight happens before identity resolution and
        // normal evaluation: an active guard denies with FAIL_CLOSED (without
        // consuming local fallback allowance, retryAfter floored at 1s). When
        // getState() observes OPEN/HALF_OPEN, recovery preflight runs
        // attemptRecoveryProbe() (reading circuit state and, when eligible and
        // leased, running the read-only health probe), then re-checks the guard
        // before testing the boolean permission return: an active guard returns
        // guardResult() (FAIL_CLOSED, no fallback charge); true grants breaker
        // permission to proceed to normal evaluation (either unguarded CLOSED
        // on loadState() fast path or a leased HALF_OPEN probe closing the
        // circuit — not a guarantee the request itself will complete); false
        // routes to degradedResult() (where FAIL_OPEN/DEGRADED_MODE charge
        // local fallback once on the final answer). An eligible probe without
        // the additive lease capability, or an unrepresentable local
        // lease/guard expiry, raises RateLimiterException and escapes generic
        // fallback logic.
        if ($this->circuitBreaker->isReEntryGuardViolated($policyName)) {
            return $this->guardResult($policyName);
        }

        $state = $this->circuitBreaker->getState($policyName);
        $recovering = $state->state !== \Maatify\RateLimiter\DTO\FailureStateDTO::STATE_CLOSED;
        // T-5 (DEC-051, superseding DEC-037): a recovery step's held writes (lease, state change) join the request's overlay so a pre-write
        // rejection, callback abort, or conflict exhaustion leaves held writes unsaved (distinct from a normal returned denial, which may still
        // commit); a lost commit reply remains an unknown outcome, and no rollback is promised for Redis runtime errors after writes begin.
        // Stores that cannot hold a request back keep sequential writes.
        $requestStore = $recovering ? $this->pipeline->requestStore() : null;
        $atomicRecovery = !$this->sequentialRecovery && $requestStore !== null && $this->circuitBreaker->usesStore($requestStore);
        $phase = 'before';
        $answered = false;
        // #258: the lane of an outcome claim this request has already made. The claim is a command of its own (DEC-036, DEC-037
        // item 7), so a recalculated evaluation of the same request must not claim again (the permit would answer `duplicate`).
        $settled = null;

        // #259: the process-local fallback allowance is memory, not Redis state: no overlay holds it back and no conflict undoes it. A
        // recovery step may be evaluated again (a conflict, a failed save), so it never charges; it only reports that its answer is the
        // degraded one, and the final answer of the public call is charged once, after the evaluation has ended.
        $degraded = false;

        $recover = function (bool $inMemory = false) use ($policy, $context, $policyName, &$phase, &$degraded): ?RateLimitResultDTO {
            $phase = 'probe';
            $degraded = false;
            $health = fn(): bool => $this->pipeline->isBackendHealthy();
            $mayProcessNormally = $inMemory
                ? $this->circuitBreaker->attemptRecoveryProbeInMemory($policyName, $health)
                : $this->circuitBreaker->attemptRecoveryProbe($policyName, $health);

            if ($this->circuitBreaker->getReEntryGuardRemaining($policyName) > 0) {
                return $this->guardResult($policyName);
            }

            if ($mayProcessNormally) {
                return null;
            }
            $degraded = true;

            return $this->degradedResult($policy, $context);
        };

        if ($recovering && !$atomicRecovery) {
            // On the repeated recovery path over the same RequestAtomicStoreInterface, run the recovery step in its own
            // conditional held save (DEC-051: pre-write rejection, callback abort, or conflict exhaustion leaves held
            // writes unsaved; a lost commit reply remains an unknown outcome and no rollback is promised for runtime
            // errors after writes begin). Otherwise run the direct sequential recovery path.
            $early = $this->sequentialRecovery && $requestStore !== null && $this->circuitBreaker->usesStore($requestStore)
                ? $this->recoverAllOrNothing($requestStore, $recover)
                : $recover();
            if ($early !== null) {
                return $degraded ? $this->chargeFallback($policy, $context, $early) : $early;
            }
        }

        try {
            $process = function () use ($policy, $context, $request, &$settled): RateLimitResultDTO {
                $device = OwnershipRegistry::crossing($this, fn() => $this->deviceResolver->resolve($context));
                $group = $this->admissionGroup($policy);

                if ($group !== null && $this->admission !== null) {
                    if (($request->isFailure || $request->isSuccess) && $request->permit !== null) {
                        return $this->settleAdmissionOutcome($this->admission, $policy, $group, $context, $request, $device, $settled);
                    }
                    if ($this->admission->fenceOpen($group)) {
                        return $this->limitWithAdmission($this->admission, $policy, $group, $context, $request, $device, $settled);
                    }
                }

                return $this->pipeline->process($policy, $context, $request, $device);
            };

            if ($atomicRecovery) {
                $this->circuitBreaker->holdSignals();
                $saved = false;
                try {
                    $result = $requestStore->transactRequest(function () use ($recover, $process, &$phase, &$answered): RateLimitResultDTO {
                        // A repeated evaluation discards the previous attempt's held state and held signals; an already-committed independent admission claim ($settled) is kept.
                        $this->circuitBreaker->holdSignals();
                        $phase = 'before';
                        $answered = false;
                        $early = $recover();
                        if ($early !== null) {
                            $answered = true;

                            return $early;
                        }
                        $phase = 'process';

                        return $process();
                    });
                    $saved = true;
                } finally {
                    $this->circuitBreaker->releaseSignals($saved);
                }
                if ($answered) {
                    return $degraded ? $this->chargeFallback($policy, $context, $result) : $result;
                }
            } else {
                $result = $process();
            }

            $this->circuitBreaker->reportSuccess($policyName);

            return $result;
        } catch (RateLimitConcurrencyException) {
            return new RateLimitResultDTO(
                RateLimitResultDTO::DECISION_HARD_BLOCK,
                2,
                1,
                'NORMAL',
                new RateLimitMetadataDTO(
                    null,
                    'k4_concurrency_conflict',
                    new RateLimitContextMetadataDTO('k4_concurrency_conflict', 'k4'),
                ),
            );
        } catch (BackendFailureException) {
            if ($atomicRecovery && ($phase === 'probe' || $answered)) {
                // The backend failed while recovering: the step runs as before, with its failures kept in the process.
                $this->sequentialRecovery = true;
                try {
                    return $this->evaluate($context, $request);
                } finally {
                    $this->sequentialRecovery = false;
                }
            }
            $this->circuitBreaker->reportFailure($policyName);

            $mode = $this->failureResolver->resolve($policy, $this->circuitBreaker);

            $signal = null;
            $contextMeta = null;

            // Local Fallback Check
            if ($mode !== 'FAIL_CLOSED') {
                $fallbackRetryAfter = LocalFallbackLimiter::evaluate($this->clock, $policy, $mode, $context->ip, $context->accountId, $context->ua);
                if ($fallbackRetryAfter !== null) {
                    $contextMeta = new RateLimitContextMetadataDTO('fallback_limit_exceeded');
                    $meta = new RateLimitMetadataDTO($signal, 'fallback_limit_exceeded', $contextMeta);
                    return new RateLimitResultDTO(RateLimitResultDTO::DECISION_HARD_BLOCK, 2, $fallbackRetryAfter, $mode, $meta);
                }
            }

            $meta = new RateLimitMetadataDTO($signal, null, $contextMeta);

            if ($mode === 'FAIL_OPEN') {
                return new RateLimitResultDTO(RateLimitResultDTO::DECISION_ALLOW, 0, 0, $mode, $meta);
            }

            if ($mode === 'DEGRADED_MODE') {
                return new RateLimitResultDTO(RateLimitResultDTO::DECISION_ALLOW, 0, 0, $mode, $meta);
            }

            // FAIL_CLOSED
            $guardActive = $this->circuitBreaker->isReEntryGuardViolated($policyName);
            $retryAfter = $guardActive
                ? max(1, $this->circuitBreaker->getReEntryGuardRemaining($policyName))
                : 600;

            if ($guardActive) {
                $signal = 'CRITICAL_RE_ENTRY_VIOLATION';
                $contextMeta = new RateLimitContextMetadataDTO('re_entry_violation');
                $meta = new RateLimitMetadataDTO($signal, 're_entry_violation', $contextMeta);
            }

            return new RateLimitResultDTO(RateLimitResultDTO::DECISION_HARD_BLOCK, 2, $retryAfter, $mode, $meta);
        }
    }

    /**
     * Atomically attempt at-most-once claim marker acceptance for a valid
     * post-punishment re-entry lifecycle identity under DEC-007.
     *
     * An account-less context returns false. An ineligible policy, active
     * re-entry guard, or non-closed circuit is rejected. For a retained valid
     * lifecycle identity, the package accepts the claim marker at most once
     * (`true`), leaving any downstream Host application handoff effect
     * Host-owned (not atomic with the package and not guaranteed exactly-once).
     * Stale, expired, generation-mismatched, absent, active-block-suppressed,
     * or already-claimed evidence returns `false`, which does not confirm that
     * a Host-side effect completed. Only an explicitly typed operational
     * backend failure is reported to the circuit breaker and propagated;
     * corruption and other non-backend contract failures remain their original
     * explicit exceptions. A failure raised after the store marker may have
     * committed (such as a lost command reply or a failure during post-claim
     * `reportSuccess()`) does not prove that no marker was consumed. The claim
     * does not mutate punishment satisfaction, evidence, or score lifecycle
     * state.
     *
     * @throws RateLimiterException when the policy or circuit state disallows
     *     the claim.
     */
    public function claimPostPunishmentReentry(
        RateLimitContextDTO $context,
        string $policyName,
        string $reentryId,
    ): bool {
        // One reading of the Host clock for the whole call (#153 phase 2, LT-P2-05).
        return $this->exclusive('claimPostPunishmentReentry', fn(): bool => $this->clock instanceof RequestScopedClock
            ? $this->clock->holding(fn(): bool => $this->claim($context, $policyName, $reentryId))
            : $this->claim($context, $policyName, $reentryId));
    }

    private function claim(RateLimitContextDTO $context, string $policyName, string $reentryId): bool
    {
        $policy = $this->policies[$policyName] ?? null;
        if (! $policy || ! $policy instanceof PostPunishmentReentryPolicyInterface) {
            throw new RateLimiterException("Policy is not eligible for post-punishment re-entry: {$policyName}");
        }
        if (! IdentityPresence::account($context)) {
            return false;
        }
        if ($this->circuitBreaker->isReEntryGuardViolated($policyName)) {
            throw new RateLimiterException('Post-punishment re-entry claim is unavailable while the circuit guard is active.');
        }
        $state = $this->circuitBreaker->getState($policyName);
        if ($state->state !== \Maatify\RateLimiter\DTO\FailureStateDTO::STATE_CLOSED) {
            throw new RateLimiterException('Post-punishment re-entry claim is unavailable while the circuit is not closed.');
        }
        $device = OwnershipRegistry::crossing($this, fn() => $this->deviceResolver->resolve($context));
        try {
            // The lane is passed only after the opt-in is verified (5-b3a constraint): a policy that did not opt in, or an
            // engine whose fence is closed, claims exactly as before.
            $group = $this->admissionGroup($policy);
            $lane = $group !== null && $this->admission !== null && $this->admission->fenceOpen($group)
                ? $this->admission->resolveLane($group, $context)->lane
                : null;
            $claimed = $this->pipeline->claimPostPunishmentReentry($context, $device, $policyName, $reentryId, $lane);
            $this->circuitBreaker->reportSuccess($policyName);
            return $claimed;
        } catch (BackendFailureException $exception) {
            $this->circuitBreaker->reportFailure($policyName);
            throw $exception;
        }
    }

    /**
     * Revoke prior admission credentials for `$accountId` by bumping its durable binding epoch (DEC-048).
     *
     * `RateLimiterEngine` always implements `AdmissionBindingControlInterface`; interface presence does not
     * imply an admission runtime is configured. Runs under exclusive request ownership (DEC-041). Backend
     * outages (`BackendFailureException`) and native or explicit non-backend store/executor failures propagate
     * according to the store/executor contract.
     *
     * @throws RateLimiterException when no admission runtime is configured (or on ownership overlap / key-framing overflow).
     */
    public function revokeAccountBinding(string $accountId): void
    {
        $this->exclusive('revokeAccountBinding', function () use ($accountId): void {
            $this->requireAdmission()->revokeAccountBinding($accountId);
        });
    }

    /**
     * Read the current durable binding epoch for `$accountId` (0 when never revoked; DEC-048).
     *
     * `RateLimiterEngine` always implements `AdmissionBindingEpochInterface`; interface presence does not
     * imply an admission runtime is configured. Runs under exclusive request ownership (DEC-041). Backend
     * outages (`BackendFailureException`) and native or explicit non-backend store/executor failures propagate
     * according to the store/executor contract.
     *
     * @throws RateLimiterException when no admission runtime is configured (or on ownership overlap / key-framing overflow).
     */
    public function bindingEpoch(string $accountId): int
    {
        return $this->exclusive('bindingEpoch', fn(): int => $this->requireAdmission()->bindingEpoch($accountId));
    }

    /**
     * Open the fleet fence for `$budgetGroup` (bump by one) and return the new fence value.
     *
     * `RateLimiterEngine` always implements `AdmissionFenceControlInterface`; interface presence does not
     * imply an admission runtime is configured or that `$budgetGroup` is opted in. Runs under exclusive
     * request ownership (DEC-041). Backend outages (`BackendFailureException`) and native or explicit
     * non-backend store/executor failures propagate according to the store/executor contract.
     *
     * @throws RateLimiterException when no admission runtime is configured (or on ownership overlap / key-framing overflow).
     */
    public function openAdmissionFence(string $budgetGroup): int
    {
        return $this->exclusive('openAdmissionFence', fn(): int => $this->requireAdmission()->openFence($budgetGroup));
    }

    /**
     * Rebind the durable shared admission configuration for `$budgetGroup` to this worker's effective value (DEC-049).
     *
     * `RateLimiterEngine` always implements `AdmissionSharedConfigControlInterface`; interface presence does
     * not imply an admission runtime is configured or that the store implements
     * `SharedAdmissionConfigStoreInterface`. Runs under exclusive request ownership (DEC-041). Backend
     * outages (`BackendFailureException`) and native or explicit non-backend store/executor failures propagate
     * according to the store/executor contract.
     *
     * @throws RateLimiterException when no admission runtime is configured (or on ownership overlap / key-framing overflow),
     *                              or `AdmissionConfigurationException` (a `RateLimiterException` subclass) when the store
     *                              does not implement `SharedAdmissionConfigStoreInterface`.
     */
    public function rebindAdmissionSharedConfig(string $budgetGroup): void
    {
        $this->exclusive('rebindAdmissionSharedConfig', function () use ($budgetGroup): void {
            $this->requireAdmission()->rebindSharedConfig($budgetGroup);
        });
    }

    private function requireAdmission(): AdmissionRuntime
    {
        return $this->admission ?? throw new RateLimiterException('No admission runtime is configured.');
    }

    /** The budget group of a policy that declared the admission capability (registration guarantees the interface). */
    private function admissionGroup(BlockPolicyInterface $policy): ?string
    {
        return $policy instanceof AdmissionReservationPolicyInterface
            && in_array(PolicyCapabilityEnum::ADMISSION_RESERVATION, $this->capabilities($policy), true)
            ? $this->hostPolicy(fn() => $policy->getAdmissionBudgetGroup())
            : null;
    }

    /**
     * Settle an explicit permit-bearing outcome of a healthy opted policy (DEC-048 D6, DEC-050 D7): always routed
     * through permit verification and atomic claim even if the fleet fence has since closed, so a valid outstanding
     * permit settles once before its deadline `D` (30 s), while `G` (600 s) retains the record for late/duplicate/conflict
     * classification (not settlement), and an old, invalid, or foreign permit never scores in S0.
     */
    private function settleAdmissionOutcome(
        AdmissionRuntime $admission,
        BlockPolicyInterface $policy,
        string $group,
        RateLimitContextDTO $context,
        RateLimitCommand $request,
        \Maatify\RateLimiter\DTO\DeviceIdentityDTO $device,
        ?AdmissionLaneEnum &$settled = null,
    ): RateLimitResultDTO {
        $permit = $request->permit;
        if ($permit === null) {
            throw new RateLimiterException("Policy {$this->hostPolicy(fn() => $policy->getName())} invalid use: an outcome of an admission policy requires the permit issued with its admission.");
        }
        $applied = $settled ?? $admission->applyOutcome($this->hostPolicy(fn() => $policy->getName()), $group, $context, $permit, $request->isSuccess);
        if ($applied instanceof RateLimitResultDTO) {
            return $applied;
        }
        $settled = $applied;

        return $this->pipeline->process($policy, $context, $request, $device, $applied);
    }

    /**
     * Evaluate a request of an opted policy while the fleet fence is open (contract §2.1): lane, pipeline with the lane as a
     * parameter, the reservation after an allowed pre-check, and the permit-bound outcome hooks.
     */
    private function limitWithAdmission(
        AdmissionRuntime $admission,
        BlockPolicyInterface $policy,
        string $group,
        RateLimitContextDTO $context,
        RateLimitCommand $request,
        \Maatify\RateLimiter\DTO\DeviceIdentityDTO $device,
        ?AdmissionLaneEnum &$settled = null,
    ): RateLimitResultDTO {
        if ($request->isFailure || $request->isSuccess) {
            return $this->settleAdmissionOutcome($admission, $policy, $group, $context, $request, $device, $settled);
        }

        // When the admission store implements RequestAtomicStoreInterface, lane resolution, evaluation on that same
        // store, and an allowed pre-check's reservation share that store's held save (DEC-051, superseding DEC-037);
        // independent outcome settlement is handled separately above, and there is no cross-store atomicity across
        // separately composed stores (each separate store uses its own write/save semantics).
        return $admission->atomically(function () use ($admission, $policy, $group, $context, $request, $device): RateLimitResultDTO {
            $lane = $admission->resolveLane($group, $context);
            $result = $this->pipeline->process($policy, $context, $request, $device, $lane->lane);
            if ($request->isPreCheck && $result->decision === RateLimitResultDTO::DECISION_ALLOW) {
                return $admission->reserve($this->hostPolicy(fn() => $policy->getName()), $group, $context, $device, $lane, $result);
            }

            return $result;
        });
    }

    /**
     * Return the authoritative active-guard denial without probing or fallback.
     */
    private function guardResult(string $policyName): RateLimitResultDTO
    {
        $contextMeta = new RateLimitContextMetadataDTO('re_entry_violation');
        $meta = new RateLimitMetadataDTO('CRITICAL_RE_ENTRY_VIOLATION', 're_entry_violation', $contextMeta);

        return new RateLimitResultDTO(
            RateLimitResultDTO::DECISION_HARD_BLOCK,
            2,
            max(1, $this->circuitBreaker->getReEntryGuardRemaining($policyName)),
            'FAIL_CLOSED',
            $meta,
        );
    }

    /**
     * The degraded answer of a call that met an open or half-open circuit, chosen without consuming the local fallback allowance (the
     * evaluation that builds it may be repeated). {@see self::chargeFallback()} consumes the allowance for the answer finally chosen.
     */
    private function degradedResult(BlockPolicyInterface $policy, RateLimitContextDTO $context): RateLimitResultDTO
    {
        $mode = $this->failureResolver->resolve($policy, $this->circuitBreaker);
        if ($mode === 'FAIL_CLOSED' && $this->circuitBreaker->isReEntryGuardViolated($this->hostPolicy(fn() => $policy->getName()))) {
            return $this->guardResult($this->hostPolicy(fn() => $policy->getName()));
        }

        if ($mode === 'FAIL_OPEN' || $mode === 'DEGRADED_MODE') {
            return new RateLimitResultDTO(RateLimitResultDTO::DECISION_ALLOW, 0, 0, $mode);
        }

        return new RateLimitResultDTO(RateLimitResultDTO::DECISION_HARD_BLOCK, 2, 600, $mode);
    }

    /**
     * Consume the local fallback allowance once for a public call whose final answer is the degraded answer `$chosen`, and refuse the
     * call when the allowance is spent. The mode is the one the chosen answer already carries: nothing is resolved or read again after
     * the recovery evaluation (and its save) has ended (#259). A guard or `FAIL_CLOSED` answer never consumes the allowance.
     */
    private function chargeFallback(BlockPolicyInterface $policy, RateLimitContextDTO $context, RateLimitResultDTO $chosen): RateLimitResultDTO
    {
        $mode = $chosen->failureMode;
        if ($mode !== 'DEGRADED_MODE' && $mode !== 'FAIL_OPEN') {
            return $chosen;
        }
        $fallbackRetryAfter = LocalFallbackLimiter::evaluate($this->clock, $policy, $mode, $context->ip, $context->accountId, $context->ua);
        if ($fallbackRetryAfter === null) {
            return $chosen;
        }
        $contextMeta = new RateLimitContextMetadataDTO('fallback_limit_exceeded');
        $meta = new RateLimitMetadataDTO(null, 'fallback_limit_exceeded', $contextMeta);

        return new RateLimitResultDTO(RateLimitResultDTO::DECISION_HARD_BLOCK, 2, $fallbackRetryAfter, $mode, $meta);
    }

    /**
     * DEC-041: a policy getter is Host code: a call it makes into the library from this stack is a re-entry, not a nested operation.
     *
     * @template T
     * @param callable(): T $call
     * @return T
     */
    private function hostPolicy(callable $call): mixed
    {
        return OwnershipRegistry::crossing($this, $call);
    }
}
