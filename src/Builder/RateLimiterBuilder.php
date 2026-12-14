<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Builder;

use Maatify\RateLimiter\Contract\ExecutionContextProviderInterface;
use Maatify\RateLimiter\Service\OwnershipRegistry;
use DateTimeZone;
use Maatify\RateLimiter\Config\ApiHeavyProtectionPolicy;
use Maatify\RateLimiter\Config\BlockPolicyInterface;
use Maatify\RateLimiter\Config\LoginProtectionPolicy;
use Maatify\RateLimiter\Config\OtpProtectionPolicy;
use Maatify\RateLimiter\Config\PolicyCapabilityProviderInterface;
use Maatify\RateLimiter\Config\PostPunishmentReentryPolicyInterface;
use Maatify\RateLimiter\Config\RateLimiterConfig;
use Maatify\RateLimiter\Config\SimpleThrottlePolicyInterface;
use Maatify\RateLimiter\Contract\FailureSignalEmitterInterface;
use Maatify\RateLimiter\DTO\AdmissionBudgetsDTO;
use Maatify\RateLimiter\Enum\PolicyCapabilityEnum;
use Maatify\RateLimiter\Repository\BoundedCorrelationRotationStoreInterface;
use Maatify\RateLimiter\Repository\BoundedCorrelationSnapshotRotationStoreInterface;
use Maatify\RateLimiter\Repository\BoundedCorrelationSnapshotStoreInterface;
use Maatify\RateLimiter\Repository\BoundedCorrelationStoreInterface;
use Maatify\RateLimiter\Repository\BudgetSeedStoreInterface;
use Maatify\RateLimiter\Repository\CircuitBreakerProbeStoreInterface;
use Maatify\RateLimiter\Repository\CircuitBreakerStoreInterface;
use Maatify\RateLimiter\Repository\CorrelationStoreInterface;
use Maatify\RateLimiter\Repository\FullCapabilityStoreInterface;
use Maatify\RateLimiter\Repository\HardBlockCycleStoreInterface;
use Maatify\RateLimiter\Repository\AdmissionReservationStoreInterface;
use Maatify\RateLimiter\Repository\AtomicAdmissionPermitStoreInterface;
use Maatify\RateLimiter\Repository\SharedAdmissionConfigStoreInterface;
use Maatify\RateLimiter\Exception\AdmissionConfigurationException;
use Maatify\RateLimiter\Repository\PunishmentLifecycleStoreInterface;
use Maatify\RateLimiter\Repository\RateLimitStoreInterface;
use Maatify\RateLimiter\Repository\SnapshotFencedScoreStoreInterface;
use Maatify\RateLimiter\Repository\CircuitBreakerStateCasStoreInterface;
use Maatify\RateLimiter\Repository\ScoreReplaceStoreInterface;
use Maatify\RateLimiter\Repository\OperationalReadOnlyStoreInterface;
use Maatify\RateLimiter\Service\AdmissionCredentialCodec;
use Maatify\RateLimiter\Service\AdmissionRuntime;
use Maatify\RateLimiter\Service\CircuitBreaker;
use Maatify\RateLimiter\Service\CompositeRateLimitOperationalReader;
use Maatify\RateLimiter\Service\CompositeRateLimitOperationalReaderInterface;
use Maatify\RateLimiter\Service\CompositeRateLimiterRuntime;
use Maatify\RateLimiter\Service\CompositeRateLimiterRuntimeInterface;
use Maatify\RateLimiter\Service\DecayCalculator;
use Maatify\RateLimiter\Service\DeviceIdentityResolver;
use Maatify\RateLimiter\Service\DeviceIdentityResolverInterface;
use Maatify\RateLimiter\Service\EvaluationPipeline;
use Maatify\RateLimiter\Service\E1StoreBinding;
use Maatify\RateLimiter\Service\FailureModeResolver;
use Maatify\RateLimiter\Service\FingerprintHasher;
use Maatify\RateLimiter\Service\FixedWindowSimpleRateLimiter;
use Maatify\RateLimiter\Service\RateLimitOperationalReader;
use Maatify\RateLimiter\Service\RateLimiterEngine;
use Maatify\RateLimiter\Service\RequestScopedClock;
use Maatify\RateLimiter\Service\SimpleRateLimitOperationalReader;
use Maatify\RateLimiter\Exception\RateLimiterException;
use Maatify\SharedCommon\Contracts\ClockInterface;
use Maatify\SharedCommon\Infrastructure\SystemClock;

/**
 * Builds the package-owned default enforcement/runtime graph around
 * RateLimiterEngine and the package-owned default Operational Read graph.
 *
 * Host stores and the failure signal emitter are always supplied explicitly.
 * The builder owns only package orchestration defaults and exposes targeted
 * overrides for the clock, identity resolver, and policy registry.
 */
final class RateLimiterBuilder
{
    private ?ClockInterface $clock = null;

    private ?DeviceIdentityResolverInterface $deviceIdentityResolver = null;

    private ?int $provenPendingPermitLimit = null;

    private ?ExecutionContextProviderInterface $contextProvider = null;

    /** @var array<string, BlockPolicyInterface> */
    private array $policies;

    /** @var array<string, SimpleThrottlePolicyInterface> */
    private array $simpleThrottlePolicies = [];

    /**
     * Create a builder with explicit host-owned integration boundaries.
     *
     * The supplied stores and emitter are used directly; this builder never
     * creates production substitutes for them.
     */
    public function __construct(
        private readonly RateLimiterConfig $config,
        private readonly RateLimitStoreInterface $rateLimitStore,
        private readonly CorrelationStoreInterface $correlationStore,
        private readonly CircuitBreakerStoreInterface $circuitBreakerStore,
        private readonly FailureSignalEmitterInterface $failureSignalEmitter,
    ) {
        $this->policies = [
            'login_protection' => new LoginProtectionPolicy(),
            'otp_protection' => new OtpProtectionPolicy(),
            'api_heavy_protection' => new ApiHeavyProtectionPolicy(),
        ];
    }

    /**
     * Create a builder that uses one aggregate store for every storage boundary.
     *
     * The aggregate object is passed unchanged to the rate-limit, correlation,
     * and circuit-breaker boundaries; the failure signal emitter remains separate.
     */
    public static function fromFullCapabilityStore(
        RateLimiterConfig $config,
        FullCapabilityStoreInterface $store,
        FailureSignalEmitterInterface $failureSignalEmitter,
    ): self {
        return new self(
            $config,
            $store,
            $store,
            $store,
            $failureSignalEmitter,
        );
    }

    /**
     * Use an explicit Host execution-context provider (DEC-041). Optional: PHP Fibers are recognised without one. Only a scheduler
     * whose contexts are not Fibers needs it. Share ONE provider instance among every graph and every directly used package store
     * of that scheduler: a store, package-owned clock or breaker is bound to one context domain. When no provider is configured on
     * the builder, `bindGraph()` inherits a non-default provider already bound to a graph resource (else binds to the default Fiber
     * domain); a vacated binding whose previous provider has been collected and holds no active ownership state may be replaced.
     * Any provider callback failure is translated into `RateLimiterException` (with the original throwable as previous, never
     * `BackendFailureException`). During composition, pre-bind capability preflight (in `build()`) and E1 account-view capture
     * (`E1KeyspaceStoreInterface` yielding a distinct, stable, idempotent view preserving root interfaces, with no backend I/O by
     * a conforming view) run before `bindGraph()` — on both the rate-limit and correlation roots in `build()` and on the rate-limit
     * root in `buildOperationalReader()` — while `build()`'s conditional `SharedAdmissionConfigStoreInterface` check (when a proven
     * pending permit limit is set on an active admission policy, DEC-049) runs in `admissionRuntime()` after `bindGraph()` and
     * before returning the composite, rolling back this build's adoptions and binding ledger on failure. Binding validation itself
     * is failure-atomic, so building a graph over a resource already bound to another provider (or to the default domain, or with
     * an active vacated ownership state) fails with a `RateLimiterException` without binding any resource or running any protected
     * operation.
     */
    public function withExecutionContextProvider(ExecutionContextProviderInterface $provider): self
    {
        $this->contextProvider = $provider;

        return $this;
    }

    /**
     * Override the clock shared by the Builder's clock-dependent runtime and
     * operational-read components.
     */
    public function withClock(ClockInterface $clock): self
    {
        $this->clock = $clock;

        return $this;
    }

    /**
     * Override the package default device identity resolver.
     */
    public function withDeviceIdentityResolver(
        DeviceIdentityResolverInterface $deviceIdentityResolver,
    ): self {
        $this->deviceIdentityResolver = $deviceIdentityResolver;

        return $this;
    }

    /**
     * Bound the permits one source holds at once on the proven admission lane (#206).
     *
     * A permit is pending from its reservation until its outcome is claimed (success or failure) or its deadline passes; each
     * pending permit holds one slot of the source. A request that would take a slot beyond `$limit` is refused with the cause
     * `source_pending_permits`. The bound is independent of the recorded-failure caps: it counts permits, not outcomes.
     *
     * When this method is not called there is no bound: the proven lane behaves as it did before the option existed. The
     * package supplies no default value; the choice is the Host's and trades legitimate concurrency behind one source
     * (an office or carrier-grade NAT) against the number of simultaneous attempts one source may hold open.
     * Applies only when a registered policy declares the admission capability.
     * When enabled alongside an active admission policy, `build()` additionally requires the rate-limit store to
     * implement `SharedAdmissionConfigStoreInterface` (DEC-049); that conditional check runs inside
     * `admissionRuntime()` after `bindGraph()` and before returning the composite, rejecting the build with
     * `AdmissionConfigurationException` (a `RateLimiterException`) and rolling back this build's adoptions and
     * binding ledger. When this limit is not configured (or no admission policy is registered),
     * `SharedAdmissionConfigStoreInterface` is not required.
     *
     * The supported range is 1 to 9007199254740991 (`AdmissionBudgetsDTO::PROVEN_PENDING_PERMIT_LIMIT_MAX_DECIMAL`, the largest
     * integer Lua and Redis represent exactly). On 32-bit PHP the largest value an `int` can carry is `PHP_INT_MAX`, so the range
     * this method can accept there is 1 to `PHP_INT_MAX`; the shared configuration still accepts the full decimal range. A value
     * outside the range is rejected here, before `build()` and before any Redis access.
     *
     * @throws RateLimiterException when `$limit` is outside the supported range.
     */
    public function withProvenPendingPermitLimit(int $limit): self
    {
        if (! AdmissionBudgetsDTO::isSupportedPendingPermitLimit($limit)) {
            throw new RateLimiterException('Proven pending permit limit must be an integer from 1 to ' . AdmissionBudgetsDTO::PROVEN_PENDING_PERMIT_LIMIT_MAX_DECIMAL . '.');
        }
        $this->provenPendingPermitLimit = $limit;

        return $this;
    }

    /**
     * Replace a policy with the same name or append a policy with a new name.
     */
    public function withPolicy(BlockPolicyInterface $policy): self
    {
        $this->policies[$policy->getName()] = $policy;

        return $this;
    }

    /**
     * Replace a simple throttle policy with the same name or append a policy
     * with a new name (DEC-010). The simple-policy registry starts empty:
     * there are no package-default simple policies.
     */
    public function withSimpleThrottlePolicy(SimpleThrottlePolicyInterface $policy): self
    {
        $this->simpleThrottlePolicies[$policy->getName()] = $policy;

        return $this;
    }

    /**
     * Build one coherent runtime graph and return its composite public API.
     *
     * Pre-bind capability preflight (`assertCapabilitiesSatisfied()`, DEC-010)
     * runs before `EvaluationPipeline`/`CircuitBreaker` creation and
     * `bindGraph()`. Score composition then captures E1 account views
     * (`E1KeyspaceStoreInterface`, requiring a distinct, stable, idempotent
     * view preserving root interfaces with no backend I/O by a conforming
     * view) on both the rate-limit and correlation roots before `bindGraph()`
     * (DEC-046). After `bindGraph()` and before returning the composite,
     * `admissionRuntime()` enforces the conditional
     * `SharedAdmissionConfigStoreInterface` requirement when both an admission
     * policy is active and a proven pending permit limit is configured
     * (DEC-049; not required when off), rejecting the build with
     * `AdmissionConfigurationException` and rolling back this build's
     * adoptions and binding ledger. Domain binding (DEC-041) is
     * failure-atomic: any incomplete unwind (including destruction of a
     * suspended Fiber) releases only this build's constructed entry adoptions
     * and rolls back only its own binding ledger.
     *
     * @throws RateLimiterException when pre-bind capability preflight fails,
     *     when E1 account-view capture fails, when any graph resource is
     *     already bound to an incompatible context domain or an active vacated
     *     binding (DEC-041), or when an active admission policy with a
     *     configured proven pending permit limit lacks
     *     `SharedAdmissionConfigStoreInterface` (`AdmissionConfigurationException`,
     *     DEC-049).
     */
    public function build(): CompositeRateLimiterRuntimeInterface
    {
        return $this->composeRuntime();
    }

    /**
     * Compose the runtime graph with failure-atomic domain binding (DEC-041).
     *
     * Binds the runtime resource union before constructing entry classes and marks completion only after
     * `CompositeRateLimiterRuntime` is constructed. On any incomplete unwind — including a thrown `Throwable`
     * or destruction of a suspended `Fiber` — the `finally` block releases only the adoptions held by entry
     * classes constructed by this call and then rolls back only this call's binding ledger. Pre-existing
     * bindings and other live holders remain intact, and rollback for an active direct call is deferred until
     * its last release.
     */
    private function composeRuntime(): CompositeRateLimiterRuntimeInterface
    {
        $this->assertCapabilitiesSatisfied();

        // One reading of the Host clock per runtime call, shared by every
        // component of the graph (#153 phase 2, LT-P2-05).
        $clock = new RequestScopedClock($this->clock ?? new SystemClock(new DateTimeZone('UTC')));
        $deviceIdentityResolver = $this->deviceIdentityResolver ?? $this->defaultDeviceIdentityResolver();

        $decayCalculator = new DecayCalculator($clock);
        $evaluationPipeline = new EvaluationPipeline(
            $this->rateLimitStore,
            $this->correlationStore,
            $decayCalculator,
            $this->config->keySecret(),
            $this->config->environmentScope(),
            $clock,
            $clock,
            $clock,
            $clock,
            $this->config->previousKeySecret(),
        );
        $circuitBreaker = new CircuitBreaker(
            $this->circuitBreakerStore,
            $this->failureSignalEmitter,
            $clock,
        );
        // DEC-041: the whole resource set of the graph is bound to one context domain, or the build fails without binding anything.
        $binding = OwnershipRegistry::bindGraph(
            OwnershipRegistry::collect([$evaluationPipeline, $this->circuitBreakerStore, $circuitBreaker], [], [$clock]),
            $this->contextProvider,
        );

        // The entry classes this build constructed itself: when it fails or unwinds without completing (including
        // destruction of a suspended Fiber), it releases what they adopted and only that, then rolls back its binding.
        /** @var list<object> $built filled as each entry class is constructed */
        $built = [];
        $completed = false;
        try {
            $scoreRuntime = new RateLimiterEngine(
                $deviceIdentityResolver,
                $evaluationPipeline,
                $circuitBreaker,
                new FailureModeResolver(),
                $this->failureSignalEmitter,
                $clock,
                array_values($this->policies),
                $this->admissionRuntime($clock),
            );
            $built[] = $scoreRuntime;

            $simpleRuntime = new FixedWindowSimpleRateLimiter(
                array_values($this->simpleThrottlePolicies),
                $this->rateLimitStore,
                $clock,
                $this->config->keySecret(),
                $this->config->environmentScope(),
                $this->config->previousKeySecret(),
            );
            $built[] = $simpleRuntime;

            $runtime = new CompositeRateLimiterRuntime($scoreRuntime, $simpleRuntime);
            $completed = true;

            return $runtime;
        } finally {
            if (! $completed) {
                // A build that does not complete after its resources were bound leaves no binding of its own behind: the
                // holds of its own entry classes are released first, then its own binding is rolled back (undone only
                // when nobody else stands on it).
                foreach ($built as $entry) {
                    OwnershipRegistry::releaseAdoptions($entry);
                }
                OwnershipRegistry::rollback($binding);
            }
        }
    }

    /**
     * Build the package-owned default Operational Read composition from this
     * builder's current registered state (DEC-012): the same effective
     * clock, device identity resolver, key configuration, environment scope,
     * rate-limit store, circuit-breaker store, score-policy registry, and
     * simple-policy registry used by build().
     *
     * This is a read-only composition method. It intentionally does not run
     * build()'s mutation-only capability preflight (assertCapabilitiesSatisfied()):
     * Operational Read never calls a mutation-only primitive — bounded
     * correlation, snapshot mutation, circuit probe acquisition, or
     * punishment mutation — so construction must not fail on capabilities it
     * never uses. It also does not weaken or change build() or any of its
     * fail-fast behavior.
     *
     * It requires `E1KeyspaceStoreInterface` on the rate-limit root (yielding a
     * distinct, stable, idempotent E1 account view preserving root interfaces,
     * with no backend I/O by a conforming view; DEC-046) and the read-only
     * block and budget reads of `OperationalReadOnlyStoreInterface` on both the
     * rate-limit root and its captured E1 account view, which leave an expired
     * key where it is (#185, F-185-26, DEC-032). Invalid E1 capture or a root
     * or captured view lacking `OperationalReadOnlyStoreInterface` fails here;
     * there is no fallback to checkBlock()/getBudget(), which delete an expired
     * key as they read it. Domain binding (DEC-041) is failure-atomic: any
     * incomplete unwind (including destruction of a suspended Fiber) releases
     * only this build's constructed reader adoptions and rolls back only its
     * own binding ledger.
     *
     * @throws RateLimiterException When the rate-limit store or its captured
     *     E1 account view fails E1 capture (`E1KeyspaceStoreInterface`) or does
     *     not implement `OperationalReadOnlyStoreInterface`, or when any reader
     *     graph resource (including the decay calculator's reported
     *     package-owned clock resource) is already bound to an incompatible
     *     context domain or an active vacated binding (DEC-041).
     */
    public function buildOperationalReader(): CompositeRateLimitOperationalReaderInterface
    {
        return $this->composeReader();
    }

    /**
     * Compose the Operational Read graph with failure-atomic domain binding and owned decay-clock resources (DEC-041).
     *
     * Creates one `DecayCalculator` before `OwnershipRegistry::bindGraph()` so its reported package-owned clock
     * resource(s) (such as the `HostClock` wrapper for a raw Host clock, or an already package-owned clock resource)
     * are bound in the same resource union as the root store, E1 account view, and circuit-breaker store — while a
     * raw Host observation clock is not added merely by being passed in the clock role (by clock role alone; an
     * object also supplied as a store or otherwise reported as an owned resource remains protected in that role, and
     * an already package-owned clock is included) — and passes that same `DecayCalculator` instance into
     * `composeOperationalReader()`. Completion is marked only after
     * `CompositeRateLimitOperationalReader` is constructed. On any incomplete unwind — including a thrown `Throwable`
     * or destruction of a suspended `Fiber` — the `finally` block releases only the adoptions held by readers
     * constructed by this call and then rolls back only this call's binding ledger. Pre-existing bindings and other
     * live holders remain intact, and rollback for an active direct call is deferred until its last release.
     */
    private function composeReader(): CompositeRateLimitOperationalReaderInterface
    {
        if (! $this->rateLimitStore instanceof OperationalReadOnlyStoreInterface) {
            throw new RateLimiterException('Operational Read requires a store implementing OperationalReadOnlyStoreInterface (#185, DEC-032).');
        }

        $clock = $this->clock ?? new SystemClock(new DateTimeZone('UTC'));
        $deviceIdentityResolver = $this->deviceIdentityResolver ?? $this->defaultDeviceIdentityResolver();
        // DEC-041: the readers' resources are the rate-limit store, its account view, the circuit-breaker store, and
        // the decay calculator's reported package-owned clock resource(s); a raw Host clock is not added by clock role alone.
        $accountBinding = E1StoreBinding::capture($this->rateLimitStore);
        if (! $accountBinding->view instanceof OperationalReadOnlyStoreInterface) {
            throw new RateLimiterException('Operational Read requires an account view implementing OperationalReadOnlyStoreInterface.');
        }
        $decayCalculator = new DecayCalculator($clock);
        $binding = OwnershipRegistry::bindGraph(
            OwnershipRegistry::collect([$this->rateLimitStore, $accountBinding->view, $this->circuitBreakerStore, $decayCalculator], [], [$clock]),
            $this->contextProvider,
        );

        /** @var list<object> $built filled as each entry class is constructed */
        $built = [];
        $completed = false;
        try {
            $reader = $this->composeOperationalReader($deviceIdentityResolver, $clock, $decayCalculator, $built, $accountBinding);
            $completed = true;

            return $reader;
        } finally {
            if (! $completed) {
                // A reader build that does not complete after its resources were bound leaves no binding of its own
                // behind (a binding that existed stays): the holds of the readers it constructed itself are released first.
                foreach ($built as $entry) {
                    OwnershipRegistry::releaseAdoptions($entry);
                }
                OwnershipRegistry::rollback($binding);
            }
        }
    }

    /**
     * Assemble the score and simple operational readers over the pre-bound graph resources.
     *
     * Reuses the `$decayCalculator` instance created by `composeReader()` so `RateLimitOperationalReader` adopts and
     * acquires the exact same package-owned clock resource(s) reported by that calculator and bound in the graph union.
     *
     * @param DecayCalculator $decayCalculator Calculator instance whose reported clock resource(s) were included in `bindGraph()`.
     * @param list<object> $built Readers constructed by this build, appended as each entry is instantiated so an
     *     incomplete unwind releases only this call's adoptions.
     */
    private function composeOperationalReader(DeviceIdentityResolverInterface $deviceIdentityResolver, ClockInterface $clock, DecayCalculator $decayCalculator, array &$built, E1StoreBinding $accountBinding): CompositeRateLimitOperationalReaderInterface
    {
        $scoreReader = new RateLimitOperationalReader(
            $deviceIdentityResolver,
            $this->rateLimitStore,
            $this->circuitBreakerStore,
            $decayCalculator,
            $clock,
            $this->config->keySecret(),
            $this->config->environmentScope(),
            $this->config->previousKeySecret(),
            $accountBinding,
        );
        $built[] = $scoreReader;

        $simpleReader = new SimpleRateLimitOperationalReader(
            array_values($this->simpleThrottlePolicies),
            $this->rateLimitStore,
            $clock,
            $this->config->keySecret(),
            $this->config->environmentScope(),
            $this->config->previousKeySecret(),
        );
        $built[] = $simpleReader;

        return new CompositeRateLimitOperationalReader(
            $scoreReader,
            array_values($this->policies),
            $simpleReader,
        );
    }

    private function defaultDeviceIdentityResolver(): DeviceIdentityResolver
    {
        $previousSecret = $this->config->previousFingerprintSecret();

        return new DeviceIdentityResolver(
            new FingerprintHasher($this->config->fingerprintSecret()),
            $previousSecret === null ? null : new FingerprintHasher($previousSecret),
        );
    }

    /**
     * Run pre-bind capability preflight before `EvaluationPipeline`/`CircuitBreaker`
     * construction and `bindGraph()` (DEC-010). Each check is a semantic
     * requirement derived from the registered policies and configured
     * generations, never from a preset name or backend identity. The
     * conditional `SharedAdmissionConfigStoreInterface` check for an active
     * proven pending permit limit (DEC-049) runs later in `admissionRuntime()`
     * before returning the composite, with rollback on failure.
     *
     * @throws RateLimiterException when a required pre-bind typed capability is absent.
     */
    private function assertCapabilitiesSatisfied(): void
    {
        $this->assertPunishmentLifecycleCapability();
        $this->assertBoundedCorrelationCapability();
        $this->assertDistributedAccountCapability();
        $this->assertHardBlockCycleCapability();
        $this->assertBudgetSeedCapability();
        $this->assertCircuitBreakerProbeCapability();
        $this->assertAdmissionReservationCapability();
        $this->assertSnapshotFencedScoreCapability();
        $this->assertFencedAuxiliaryWriteCapabilities();
    }

    /**
     * #185 F-185-17 / F-185-18 (DEC-031): the circuit-breaker store fences its state save (it is always used), and a
     * policy with a repeated-missing-fingerprint delta needs the atomic marker replace. A store without either fails
     * here, before the runtime exists, with a message that names the capability.
     */
    private function assertFencedAuxiliaryWriteCapabilities(): void
    {
        if (! $this->circuitBreakerStore instanceof CircuitBreakerStateCasStoreInterface) {
            throw new RateLimiterException('The circuit-breaker store requires CircuitBreakerStateCasStoreInterface (#185, DEC-031).');
        }
        if ($this->rateLimitStore instanceof ScoreReplaceStoreInterface) {
            return;
        }
        foreach ($this->policies as $policy) {
            if ($policy->getScoreDeltas()->k4_repeated_missing_fp > 0) {
                throw new RateLimiterException(
                    'Policy ' . $policy->getName() . ' records repeated missing fingerprints and requires ScoreReplaceStoreInterface (#185, DEC-031).',
                );
            }
        }
    }

    /**
     * A policy declaring PolicyCapabilityEnum::ADMISSION_RESERVATION needs a store with both admission
     * capabilities (reservation and permit) and a configured binding key. This runs before the runtime is
     * composed; the admission runtime is then constructed with the package constants.
     */
    private function assertAdmissionReservationCapability(): void
    {
        foreach ($this->policies as $policy) {
            if (! $policy instanceof PolicyCapabilityProviderInterface
                || ! in_array(PolicyCapabilityEnum::ADMISSION_RESERVATION, $policy->getCapabilities(), true)) {
                continue;
            }

            if (! $this->rateLimitStore instanceof AdmissionReservationStoreInterface) {
                throw new RateLimiterException(
                    'Policy ' . $policy->getName() . ' requires AdmissionReservationStoreInterface.',
                );
            }

            if (! $this->rateLimitStore instanceof AtomicAdmissionPermitStoreInterface) {
                throw new RateLimiterException(
                    'Policy ' . $policy->getName() . ' requires AtomicAdmissionPermitStoreInterface.',
                );
            }

            if ($this->config->bindingKeySecret() === null) {
                throw new RateLimiterException(
                    'Policy ' . $policy->getName() . ' requires a binding key secret.',
                );
            }

            if ($this->config->admissionTrustDomain() === null || $this->config->admissionStateSecret() === null) {
                throw new RateLimiterException(
                    'Policy ' . $policy->getName() . ' requires both admissionTrustDomain and admissionStateSecret on RateLimiterConfig (DEC-048).',
                );
            }
        }
    }

    /**
     * The admission runtime (DEC-024 point 4, DEC-026, DEC-035, DEC-036, DEC-048, DEC-049): constructed inside
     * `composeRuntime()`'s rollback-guarded `try`/`finally` (after `bindGraph()` and before returning the composite)
     * only when a registered policy declares `PolicyCapabilityEnum::ADMISSION_RESERVATION`, with the package constants,
     * the configured outer key secret, binding key secret, and explicit trust domain + state secret. Any other
     * composition has no admission runtime and behaves exactly as before. Pre-bind capability preflight has already
     * required the permit store and admission config; when `$this->provenPendingPermitLimit !== null`, this method
     * enforces `SharedAdmissionConfigStoreInterface` (not required when the limit is off) and throws
     * `AdmissionConfigurationException` on failure so `composeRuntime()` rolls back this build's adoptions and
     * binding ledger before returning.
     *
     * @throws AdmissionConfigurationException when an active admission policy has a configured proven pending permit
     *     limit and the rate-limit store does not implement `SharedAdmissionConfigStoreInterface` (DEC-049).
     */
    private function admissionRuntime(ClockInterface $clock): ?AdmissionRuntime
    {
        $bindingKey = $this->config->bindingKeySecret();
        $trustDomain = $this->config->admissionTrustDomain();
        $stateSecret = $this->config->admissionStateSecret();
        if (! $this->hasAdmissionPolicy()
            || ! $this->rateLimitStore instanceof AtomicAdmissionPermitStoreInterface
            || $bindingKey === null
            || $trustDomain === null
            || $stateSecret === null) {
            return null;
        }

        if ($this->provenPendingPermitLimit !== null && ! $this->rateLimitStore instanceof SharedAdmissionConfigStoreInterface) {
            throw new AdmissionConfigurationException('A proven pending permit limit needs a store that holds the shared admission configuration (SharedAdmissionConfigStoreInterface), so that workers on one store can be proven to agree (DEC-049).');
        }

        return new AdmissionRuntime(
            $this->rateLimitStore,
            AdmissionCredentialCodec::fromConfig($this->config),
            AdmissionBudgetsDTO::packageDefaults()->withProvenPendingPermitCap($this->provenPendingPermitLimit),
            $clock,
            $this->config->keySecret(),
            $this->config->environmentScope(),
            $trustDomain,
            $stateSecret,
            $this->config->previousKeySecret(),
        );
    }

    private function hasAdmissionPolicy(): bool
    {
        foreach ($this->policies as $policy) {
            if ($policy instanceof PolicyCapabilityProviderInterface
                && in_array(PolicyCapabilityEnum::ADMISSION_RESERVATION, $policy->getCapabilities(), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * #185 F-185-08 (DEC-030): a policy that writes a score (any positive score delta) needs the snapshot-fenced score
     * write, so a decay credit is applied once per snapshot. A store without it fails here, before the runtime exists.
     */
    private function assertSnapshotFencedScoreCapability(): void
    {
        if ($this->rateLimitStore instanceof SnapshotFencedScoreStoreInterface) {
            return;
        }
        foreach ($this->policies as $policy) {
            $deltas = $policy->getScoreDeltas();
            if (max($deltas->access, $deltas->k1_spray, $deltas->k2_missing_fp, $deltas->k4_failure, $deltas->k4_repeated_missing_fp, $deltas->k5_failure) > 0) {
                throw new RateLimiterException(
                    'Policy ' . $policy->getName() . ' writes scores and requires SnapshotFencedScoreStoreInterface (#185, DEC-030).',
                );
            }
        }
    }

    private function assertPunishmentLifecycleCapability(): void
    {
        foreach ($this->policies as $policy) {
            if ($policy instanceof PostPunishmentReentryPolicyInterface
                && ! $this->rateLimitStore instanceof PunishmentLifecycleStoreInterface) {
                throw new RateLimiterException(
                    'Policy ' . $policy->getName() . ' requires PunishmentLifecycleStoreInterface.',
                );
            }
        }
    }

    /**
     * The score runtime always evaluates bounded device-cap/churn/dilution
     * semantics, independently of which policies are registered, so the
     * correlation store must support BoundedCorrelationStoreInterface
     * unconditionally; a configured previous generation additionally
     * requires BoundedCorrelationRotationStoreInterface.
     */
    private function assertBoundedCorrelationCapability(): void
    {
        if (! $this->correlationStore instanceof BoundedCorrelationStoreInterface) {
            throw new RateLimiterException(
                'The correlation store requires BoundedCorrelationStoreInterface.',
            );
        }

        if ($this->hasReachablePreviousGeneration()
            && ! $this->correlationStore instanceof BoundedCorrelationRotationStoreInterface) {
            throw new RateLimiterException(
                'The correlation store requires BoundedCorrelationRotationStoreInterface '
                . 'because a previous generation is configured.',
            );
        }
    }

    /**
     * A policy declaring PolicyCapabilityEnum::DISTRIBUTED_ACCOUNT needs a
     * correlation store that can produce a bounded snapshot; this is driven
     * by the declared capability, never by an official preset name.
     */
    private function assertDistributedAccountCapability(): void
    {
        foreach ($this->policies as $policy) {
            if (! $policy instanceof PolicyCapabilityProviderInterface
                || ! in_array(PolicyCapabilityEnum::DISTRIBUTED_ACCOUNT, $policy->getCapabilities(), true)) {
                continue;
            }

            if ($this->hasReachablePreviousGeneration()) {
                if (! $this->correlationStore instanceof BoundedCorrelationSnapshotRotationStoreInterface) {
                    throw new RateLimiterException(
                        'Policy ' . $policy->getName() . ' declares DISTRIBUTED_ACCOUNT and requires '
                        . 'BoundedCorrelationSnapshotRotationStoreInterface because a previous '
                        . 'generation is configured.',
                    );
                }

                continue;
            }

            if (! $this->correlationStore instanceof BoundedCorrelationSnapshotStoreInterface) {
                throw new RateLimiterException(
                    'Policy ' . $policy->getName() . ' declares DISTRIBUTED_ACCOUNT and requires '
                    . 'BoundedCorrelationSnapshotStoreInterface.',
                );
            }
        }
    }

    /**
     * DEC-003: a persisted L2+ block must never fall back to
     * RateLimitStoreInterface::block(). EvaluationPipeline's generic bounded
     * correlation enforcement (churn, dilution, and related
     * checkCorrelationRules() paths) can produce a persisted L2+ candidate
     * independently of any policy's own score thresholds or budget
     * configuration, so this is a Production Default Path requirement for
     * the score runtime, not something derivable from the registered policy
     * graph. PunishmentLifecycleStoreInterface already satisfies this
     * transitively.
     */
    private function assertHardBlockCycleCapability(): void
    {
        if (! $this->rateLimitStore instanceof HardBlockCycleStoreInterface) {
            throw new RateLimiterException(
                'The rate-limit store requires HardBlockCycleStoreInterface.',
            );
        }
    }

    /**
     * KEY_STRATEGY.md §4.3.2 / DEC-013: BudgetSeedStoreInterface is only
     * genuinely required when the configured graph can produce a real
     * previous-generation budget (K4 account budget, K5 known-device
     * micro-cap) or simple-window migration; a previous generation that
     * cannot reach any of those is not a false-positive trigger.
     */
    private function assertBudgetSeedCapability(): void
    {
        $hasAccountBudgetPolicy = false;
        $hasKnownDeviceMicroCapPolicy = false;

        foreach ($this->policies as $policy) {
            $budget = $policy->getBudgetConfig();

            if ($budget === null) {
                continue;
            }

            $hasAccountBudgetPolicy = true;

            if ($budget->known_device_micro_cap !== null) {
                $hasKnownDeviceMicroCapPolicy = true;
            }
        }

        $needsBudgetSeed
            = ($this->hasReachablePreviousOuterGeneration() && $hasAccountBudgetPolicy)
            || ($this->hasReachablePreviousFingerprintGeneration() && $hasKnownDeviceMicroCapPolicy)
            || ($this->hasReachablePreviousOuterGeneration() && $this->simpleThrottlePolicies !== []);

        if ($needsBudgetSeed && ! $this->rateLimitStore instanceof BudgetSeedStoreInterface) {
            throw new RateLimiterException(
                'The configured graph requires a previous-generation budget migration and '
                . 'requires BudgetSeedStoreInterface.',
            );
        }
    }

    /**
     * The package runtime owns recovery probing with an atomic per-policy
     * probe lease; discovering the absence of that capability must not wait
     * until the circuit has already entered recovery.
     */
    private function assertCircuitBreakerProbeCapability(): void
    {
        if (! $this->circuitBreakerStore instanceof CircuitBreakerProbeStoreInterface) {
            throw new RateLimiterException(
                'The circuit-breaker store requires CircuitBreakerProbeStoreInterface.',
            );
        }
    }

    /**
     * A previous outer key-generation secret is always reachable when
     * configured. A previous fingerprint generation is reachable when
     * RateLimiterConfig::previousFingerprintSecret() is configured (consumed
     * by the package default resolver), OR when a Host-supplied custom
     * DeviceIdentityResolverInterface is configured: DeviceIdentityDTO
     * publicly permits a non-null previousFingerprintHash, and the runtime
     * already treats that as an active previous generation regardless of
     * which resolver produced it. The Builder cannot prove a custom resolver
     * will never do so, so the Production Default Path conservatively
     * treats a custom resolver as capable of producing one.
     */
    private function hasReachablePreviousOuterGeneration(): bool
    {
        return $this->config->previousKeySecret() !== null;
    }

    private function hasReachablePreviousFingerprintGeneration(): bool
    {
        return $this->deviceIdentityResolver !== null
            || $this->config->previousFingerprintSecret() !== null;
    }

    private function hasReachablePreviousGeneration(): bool
    {
        return $this->hasReachablePreviousOuterGeneration()
            || $this->hasReachablePreviousFingerprintGeneration();
    }
}
