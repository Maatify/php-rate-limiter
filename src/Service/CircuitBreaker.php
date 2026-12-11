<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Service;

use Maatify\RateLimiter\Contract\FailureSignalEmitterInterface;
use Maatify\RateLimiter\DTO\CircuitBreakerStateDTO;
use Maatify\RateLimiter\DTO\FailureSignalDTO;
use Maatify\RateLimiter\DTO\FailureStateDTO;
use Maatify\RateLimiter\Exception\RateLimiterException;
use Maatify\RateLimiter\Exception\BackendFailureException;
use Maatify\RateLimiter\Repository\CircuitBreakerProbeStoreInterface;
use Maatify\RateLimiter\Repository\CircuitBreakerStateCasStoreInterface;
use Maatify\RateLimiter\Repository\CircuitBreakerStoreInterface;
use Maatify\SharedCommon\Contracts\ClockInterface;

/**
 * Maintains the per-policy circuit-breaker state machine and transition signals.
 *
 * Normal typed backend failures are accepted only while CLOSED. Emergency
 * state is process-local. A tripped OPEN/HALF_OPEN episode remains
 * authoritative through genuine local recovery to CLOSED, while a pre-trip
 * CLOSED episode remains authoritative only while its rolling failure evidence
 * or another local protection is active. Quiescent pre-trip CLOSED state is
 * released by loadState() so persistent ownership can resume. Recovery is
 * driven by read-only health probes guarded by the store-owned atomic probe
 * lease during normal operation or a bounded process-local lease during an
 * emergency episode; emergency state is never reconciled or written back.
 */
class CircuitBreaker implements OwnedResources
{
    private const TRIP_THRESHOLD = 3;
    private const TRIP_WINDOW = 10;
    private const MIN_DEGRADED_DURATION = 300;
    private const MIN_HEALTHY_INTERVAL = 120;
    private const PROBE_LEASE = 120;
    private const RE_ENTRY_LIMIT = 2;
    private const RE_ENTRY_WINDOW = 1800;
    private const FAIL_CLOSED_DURATION = 600;

    /** @var array<string, CircuitBreakerStateDTO> */
    private array $emergencyStates = [];

    /** @var array<string, int> */
    private array $emergencyProbeLeases = [];

    /** @var bool T-5: while set, a recovery step keeps its lease and state in this process only (nothing is written to the store). */
    private bool $memoryOnly = false;

    /** @var list<FailureSignalDTO>|null Signals held back while a recovery step is not yet saved (T-5), null when emitting at once. */
    private ?array $heldSignals = null;

    /**
     * @param CircuitBreakerStoreInterface $store State persistence boundary.
     * @param FailureSignalEmitterInterface $emitter Transition notification sink.
     * @param ClockInterface $clock Source of timestamps used by the state machine.
     */
    public function __construct(
        private readonly CircuitBreakerStoreInterface $store,
        private readonly FailureSignalEmitterInterface $emitter,
        private ClockInterface $clock,
    ) {
        $this->clock = HostClock::of($this->clock);
    }

    /** #185 F-185-18 (DEC-031): fenced attempts of one failure report before it is dropped. */
    private const FAILURE_REPORT_ATTEMPTS = 3;

    /**
     * Record a normal backend failure while CLOSED and trip after the locked
     * three-failures-in-ten-seconds threshold.
     *
     * Requests short-circuited by OPEN or HALF_OPEN are never sent here and are
     * deliberately ignored if a caller invokes this method directly.
     *
     * When tripping `CLOSED → OPEN`, `openTransition()` checks whether the
     * pruned rolling re-entry history within `RE_ENTRY_WINDOW` exceeds
     * `RE_ENTRY_LIMIT` while `$failClosedUntil <= $now` and activates the
     * fail-closed guard if so. On the fenced path (`CircuitBreakerStateCasStoreInterface`
     * when no local emergency entry is present for the policy at branch selection,
     * `!isset($this->emergencyStates[$policyName])` — checked before `loadState()`,
     * so a quiescent retained local entry still takes the non-fenced path without
     * re-entering CAS even if `loadState()` subsequently clears it), `reportFailure()`
     * catches any `BackendFailureException` thrown inside `reportFailureFenced()`
     * (whether from store I/O or from post-`saveIfVersion()` `emit()`) and falls
     * through to the non-fenced path, which re-reads via `loadState()` and acts on
     * the observed state; other throwables escape unchanged.
     *
     * @throws RateLimiterException When tripping activates the fail-closed guard
     *                              and `$now + self::FAIL_CLOSED_DURATION` is not
     *                              representable as a native integer (refused before
     *                              constructing/saving invalid transition state or
     *                              emitting/holding transition signals).
     */
    public function reportFailure(string $policyName): void
    {
        if ($this->store instanceof CircuitBreakerStateCasStoreInterface && ! isset($this->emergencyStates[$policyName])) {
            try {
                $this->reportFailureFenced($this->store, $policyName);

                return;
            } catch (BackendFailureException) {
                // Any BackendFailureException from reportFailureFenced() (store I/O or post-saveIfVersion() emit())
                // falls through to the non-fenced path below, which re-reads via loadState() and acts on the observed state.
            }
        }

        $state = $this->loadState($policyName);
        if ($state->status !== FailureStateDTO::STATE_CLOSED) {
            return;
        }

        $now = $this->clock->now()->getTimestamp();
        $failures = array_values(array_filter(
            [...$state->failures, $now],
            static fn(int $timestamp): bool => $timestamp >= $now - self::TRIP_WINDOW,
        ));

        $status = FailureStateDTO::STATE_CLOSED;
        $openSince = $state->openSince;
        $lastSuccess = $state->lastSuccess;
        $reEntries = $state->reEntries;
        $failClosedUntil = $state->failClosedUntil;

        if (count($failures) >= self::TRIP_THRESHOLD) {
            $status = FailureStateDTO::STATE_OPEN;
            $openSince = $now;
            $lastSuccess = 0;
            [$reEntries, $failClosedUntil] = $this->enterOpen($policyName, $reEntries, $failClosedUntil, $now, false);
        }

        $this->saveState($policyName, new CircuitBreakerStateDTO(
            $status,
            $failures,
            $now,
            $openSince,
            $lastSuccess,
            array_values($reEntries),
            $failClosedUntil,
        ));
    }

    /**
     * #185 F-185-18 (DEC-031): fenced failure-report path. Appends this failure to the rolling window and saves only
     * while the stored version still matches what was read, preventing stale overwrites on applied saves rather than
     * guaranteeing every concurrent failure report is persisted. Makes at most FAILURE_REPORT_ATTEMPTS (3) total
     * attempts (re-reading on a miss if another attempt remains and returning if no longer CLOSED), computing an OPEN
     * transition when TRIP_THRESHOLD is reached within TRIP_WINDOW. If that trip activates the fail-closed guard and
     * `$now + self::FAIL_CLOSED_DURATION` exceeds native integer range, `openTransition()` throws non-backend
     * `RateLimiterException` before constructing state, calling `saveIfVersion()`, or emitting signals. After 3 misses
     * this report is dropped without an exception or transition signal. Transition signals for this fenced transition
     * are emitted only after `saveIfVersion()` returns `true` (note that `reportFailure()` wraps this whole method in
     * `catch (BackendFailureException)`, including post-`saveIfVersion()` `emit()`, falling through to the non-fenced
     * `loadState()` path on `BackendFailureException` while other throwables escape).
     */
    private function reportFailureFenced(CircuitBreakerStateCasStoreInterface $store, string $policyName): void
    {
        for ($attempt = 0; $attempt < self::FAILURE_REPORT_ATTEMPTS; $attempt++) {
            [$persisted, $version] = $store->loadWithVersion($policyName);
            // As loadState() does after a successful persistent read.
            unset($this->emergencyProbeLeases[$policyName]);
            $state = $persisted ?? $this->closedState();
            if ($state->status !== FailureStateDTO::STATE_CLOSED) {
                return;
            }

            $now = $this->clock->now()->getTimestamp();
            $failures = array_values(array_filter(
                [...$state->failures, $now],
                static fn(int $timestamp): bool => $timestamp >= $now - self::TRIP_WINDOW,
            ));
            $status = FailureStateDTO::STATE_CLOSED;
            $openSince = $state->openSince;
            $lastSuccess = $state->lastSuccess;
            $reEntries = $state->reEntries;
            $failClosedUntil = $state->failClosedUntil;
            $signals = [];
            if (count($failures) >= self::TRIP_THRESHOLD) {
                $status = FailureStateDTO::STATE_OPEN;
                $openSince = $now;
                $lastSuccess = 0;
                [$reEntries, $failClosedUntil, $signals] = $this->openTransition($reEntries, $failClosedUntil, $now, false);
            }

            $next = new CircuitBreakerStateDTO($status, $failures, $now, $openSince, $lastSuccess, array_values($reEntries), $failClosedUntil);
            if ($store->saveIfVersion($policyName, $version, $next)) {
                foreach ($signals as $type) {
                    $this->emit(new FailureSignalDTO($type, $policyName));
                }

                return;
            }
        }
    }

    /**
     * Normal CLOSED success is intentionally not a recovery mechanism.
     *
     * OPEN and HALF_OPEN can only recover through attemptRecoveryProbe().
     */
    public function reportSuccess(string $policyName): void
    {
        $state = $this->loadState($policyName);
        if ($state->status !== FailureStateDTO::STATE_CLOSED) {
            return;
        }
    }

    /**
     * Evaluate whether the caller may proceed with normal backend traffic, running
     * the next eligible read-only recovery probe when the circuit is degraded.
     *
     * Return value semantics: `true` grants permission to proceed with normal
     * backend evaluation (it is NOT proof that `$probe` ran or that a lease was
     * acquired). Specifically:
     * - `loadState()` runs first (which may release quiescent pre-trip local
     *   emergency state/lease or clear a stale local lease after a successful
     *   persistent load). When an active fail-closed guard (`failClosedUntil > now`)
     *   is then in effect, returns `false` immediately without acquiring a lease,
     *   invoking `$probe`, or performing a state transition — regardless of
     *   whether the observed state is `CLOSED`, `OPEN`, or `HALF_OPEN`.
     * - When the circuit is `CLOSED` with no active guard, takes the fast path
     *   and returns `true` without acquiring a lease or invoking `$probe`.
     * - When `OPEN` or `HALF_OPEN` and ineligible (minimum degraded/healthy
     *   interval not elapsed) or probe-lease acquisition is refused, returns
     *   `false` without invoking `$probe`.
     * - When eligible, requires `CircuitBreakerProbeStoreInterface` and acquires
     *   a 120-second probe lease — persistent via the shared store when healthy,
     *   or instance-local during emergency/memory-only recovery or a typed
     *   `BackendFailureException` on lease acquisition — then invokes `$probe`.
     * - An explicit `false` result or typed `BackendFailureException` from
     *   `$probe` is an unhealthy probe (`false`); unknown exceptions, programming
     *   errors, `TypeError`, or a throwing `FailureSignalEmitterInterface::emit()`
     *   are not caught by `attemptRecoveryProbe()` or `releaseSignals()` and
     *   propagate out of those methods. (Separately, in `reportFailure()`, the
     *   fenced `reportFailureFenced()` call — including its post-`saveIfVersion()`
     *   `emit()` — is wrapped in `catch (BackendFailureException)`, while other
     *   throwables escape.) In `RateLimiterEngine`, `releaseSignals()` on the
     *   atomic-recovery path runs inside `try` guarded by
     *   `RateLimitConcurrencyException` and `BackendFailureException` handlers
     *   (other throwables propagate), whereas sequential `recoverAllOrNothing()`,
     *   direct non-atomic recovery, and `reportFailure()` inside the
     *   `BackendFailureException` handler add no extra catch around emitter
     *   throwables.
     * - A healthy probe from `OPEN` transitions to `HALF_OPEN` and returns
     *   `false` (the request stays degraded and no `CB_RECOVERED` is signaled).
     *   A healthy probe from `HALF_OPEN` closes the circuit, clears any remaining
     *   local emergency state/lease for the policy when emergency state is still
     *   present after `saveState()`, signals `CB_RECOVERED` (held until
     *   `releaseSignals()` when `holdSignals()` is active, or emitted directly
     *   otherwise), and returns `true`.
     *
     * @param callable():bool $probe Read-only backend health probe.
     * @throws RateLimiterException When an eligible probe lacks `CircuitBreakerProbeStoreInterface`;
     *                              when a required local probe-lease expiry (`now + 120`) is not
     *                              representable as a native integer (refused before recording an
     *                              invalid lease or invoking `$probe`); or when activating the
     *                              fail-closed guard (`transitionAt + 600`) after an unhealthy
     *                              `HALF_OPEN` probe is not representable as a native integer
     *                              (refused after the earlier lease acquisition and `$probe` call,
     *                              before constructing/saving invalid transition state or
     *                              emitting/holding transition signals; on a direct/local path
     *                              the earlier acquired lease is not rolled back, while on a
     *                              held `transactRequest()` path that attempt's deferred overlay
     *                              writes remain unsaved without rolling back prior direct effects).
     */
    public function attemptRecoveryProbe(string $policyName, callable $probe): bool
    {
        $state = $this->loadState($policyName);
        $probeStartedAt = $this->clock->now()->getTimestamp();

        // The guard is authoritative inside the state machine too.
        // Check it before every recovery fast path and before the additive
        // capability/lease boundaries so a guarded policy cannot acquire a
        // lease, run a probe, or perform a state transition even when the
        // caller bypasses Engine preflight (note that loadState() above may
        // have already cleared quiescent pre-trip local state or a stale local
        // lease on a successful persistent load).
        if ($state->failClosedUntil > $probeStartedAt) {
            return false;
        }

        if ($state->status === FailureStateDTO::STATE_CLOSED) {
            return true;
        }

        $eligible = match ($state->status) {
            FailureStateDTO::STATE_OPEN => $probeStartedAt - $state->openSince >= self::MIN_DEGRADED_DURATION,
            FailureStateDTO::STATE_HALF_OPEN => $probeStartedAt - $state->lastSuccess >= self::MIN_HEALTHY_INTERVAL,
            default => false,
        };

        if (! $eligible) {
            return false;
        }

        if (! $this->store instanceof CircuitBreakerProbeStoreInterface) {
            throw new RateLimiterException(
                'Circuit-breaker recovery requires CircuitBreakerProbeStoreInterface when a probe is eligible.',
            );
        }

        if (! $this->acquireProbeLease($policyName, $probeStartedAt)) {
            return false;
        }

        try {
            $healthy = $probe();
        } catch (BackendFailureException) {
            $healthy = false;
        }
        $transitionAt = $this->clock->now()->getTimestamp();

        if (! $healthy) {
            $this->recordProbeFailure($policyName, $state, $transitionAt);
            return false;
        }

        if ($state->status === FailureStateDTO::STATE_OPEN) {
            $this->saveState($policyName, new CircuitBreakerStateDTO(
                FailureStateDTO::STATE_HALF_OPEN,
                $state->failures,
                $state->lastFailure,
                $state->openSince,
                $transitionAt,
                $state->reEntries,
                $state->failClosedUntil,
            ));

            return false;
        }

        $this->saveState($policyName, new CircuitBreakerStateDTO(
            FailureStateDTO::STATE_CLOSED,
            [],
            0,
            0,
            $transitionAt,
            $state->reEntries,
            $state->failClosedUntil,
        ));
        if (isset($this->emergencyStates[$policyName])) {
            unset($this->emergencyStates[$policyName], $this->emergencyProbeLeases[$policyName]);
        }
        $this->signal(new FailureSignalDTO(FailureSignalDTO::TYPE_CB_RECOVERED, $policyName));

        return true;
    }

    /**
     * Return the summarized state observed via `loadState()` for failure-mode resolution.
     *
     * Because `loadState()` returns retained instance-local emergency state first,
     * and otherwise falls back to a fresh `CLOSED` default when persistent state
     * is absent or a typed `BackendFailureException` occurs on persistent load,
     * a `CLOSED` result from `getState()` alone is neither proof of backend health
     * nor a cluster-wide snapshot across workers.
     */
    public function getState(string $policyName): FailureStateDTO
    {
        $data = $this->loadState($policyName);
        $now = $this->clock->now()->getTimestamp();
        $isGuarded = $data->failClosedUntil > $now;

        return new FailureStateDTO(
            $data->status,
            count(array_filter(
                $data->failures,
                static fn(int $timestamp): bool => $timestamp >= $now - self::TRIP_WINDOW,
            )),
            $data->lastFailure,
            $isGuarded
                || $data->status === FailureStateDTO::STATE_OPEN
                || $data->status === FailureStateDTO::STATE_HALF_OPEN,
        );
    }

    /**
     * Return whether the policy is inside the authoritative fail-closed guard.
     */
    public function isReEntryGuardViolated(string $policyName): bool
    {
        return $this->loadState($policyName)->failClosedUntil > $this->clock->now()->getTimestamp();
    }

    /**
     * Return the current guard TTL without replacing it with a fresh duration.
     */
    public function getReEntryGuardRemaining(string $policyName): int
    {
        $remaining = $this->loadState($policyName)->failClosedUntil - $this->clock->now()->getTimestamp();

        return max(0, $remaining);
    }

    private function recordProbeFailure(
        string $policyName,
        CircuitBreakerStateDTO $state,
        int $now,
    ): void {
        if ($state->status === FailureStateDTO::STATE_OPEN) {
            $this->saveState($policyName, new CircuitBreakerStateDTO(
                FailureStateDTO::STATE_OPEN,
                $state->failures,
                $state->lastFailure,
                $now,
                0,
                $state->reEntries,
                $state->failClosedUntil,
            ));

            return;
        }

        [$reEntries, $failClosedUntil] = $this->enterOpen(
            $policyName,
            $state->reEntries,
            $state->failClosedUntil,
            $now,
            true,
        );

        $this->saveState($policyName, new CircuitBreakerStateDTO(
            FailureStateDTO::STATE_OPEN,
            $state->failures,
            $state->lastFailure,
            $now,
            0,
            $reEntries,
            $failClosedUntil,
        ));
    }

    /**
     * Enter OPEN for the current transition and activate the fail-closed guard
     * whenever the pruned rolling re-entry history within `RE_ENTRY_WINDOW`
     * exceeds `RE_ENTRY_LIMIT` while no guard is currently active (`$failClosedUntil <= $now`).
     *
     * @param array<int, int> $reEntries
     * @return array{array<int, int>, int}
     */
    private function enterOpen(
        string $policyName,
        array $reEntries,
        int $failClosedUntil,
        int $now,
        bool $isReEntry,
    ): array {
        [$reEntries, $failClosedUntil, $signals] = $this->openTransition($reEntries, $failClosedUntil, $now, $isReEntry);
        foreach ($signals as $type) {
            $this->signal(new FailureSignalDTO($type, $policyName));
        }

        return [$reEntries, $failClosedUntil];
    }

    /**
     * The open transition without its side effects: the re-entry history, the fail-closed guard, and the signal types
     * to emit, in order (#185, F-185-18).
     *
     * Whenever the pruned rolling re-entry history within `RE_ENTRY_WINDOW` exceeds `RE_ENTRY_LIMIT` while no guard is
     * currently active (`$failClosedUntil <= $now`), checks that `$now + self::FAIL_CLOSED_DURATION` fits a native PHP
     * integer before returning transition state or signals.
     *
     * @param array<int, int> $reEntries
     *
     * @return array{0: list<int>, 1: int, 2: list<string>}
     * @throws RateLimiterException When activating the fail-closed guard would exceed native integer range.
     */
    private function openTransition(array $reEntries, int $failClosedUntil, int $now, bool $isReEntry): array
    {
        $reEntries = array_values(array_filter(
            $reEntries,
            static fn(int $timestamp): bool => $timestamp >= $now - self::RE_ENTRY_WINDOW,
        ));
        if ($isReEntry) {
            $reEntries[] = $now;
        }

        $signals = [FailureSignalDTO::TYPE_CB_OPENED];
        if (count($reEntries) > self::RE_ENTRY_LIMIT && $failClosedUntil <= $now) {
            $failClosedUntil = $this->checkedFutureTimestamp(
                $now,
                self::FAIL_CLOSED_DURATION,
                'Circuit-breaker fail-closed guard expiry is not representable as a native integer.',
            );
            $signals[] = FailureSignalDTO::TYPE_CB_RE_ENTRY_VIOLATION;
        }

        return [$reEntries, $failClosedUntil, $signals];
    }

    /**
     * Load local emergency ownership before touching persistent state.
     *
     * Tripped emergency state stays local until genuine recovery to CLOSED.
     * Pre-trip CLOSED state stays local while its inclusive rolling failure
     * evidence or active local protection remains; once quiescent, this same
     * load operation releases it and resumes the persistent path. No
     * reconciliation or writeback occurs. When no retained emergency state is
     * active, absent persistent state or a typed `BackendFailureException` on
     * persistent load returns a fresh `CLOSED` default (not proof of backend
     * health).
     */
    private function loadState(string $policyName): CircuitBreakerStateDTO
    {
        if (isset($this->emergencyStates[$policyName])) {
            $emergency = $this->emergencyStates[$policyName];
            $now = $this->clock->now()->getTimestamp();

            if ($this->retainsEmergencyState($emergency, $now)) {
                return $emergency;
            }

            unset($this->emergencyStates[$policyName], $this->emergencyProbeLeases[$policyName]);
        }

        try {
            $persistent = $this->store->load($policyName);
            unset($this->emergencyProbeLeases[$policyName]);

            return $persistent ?? $this->closedState();
        } catch (BackendFailureException) {
            return $this->closedState();
        }
    }

    /**
     * Keep pre-trip local ownership while its rolling failure evidence or
     * another local protection is still authoritative.
     *
     * The inclusive boundary is intentional: a failure at now - 10 remains
     * eligible for the locked three-failures-in-ten-seconds trip threshold.
     */
    private function retainsEmergencyState(CircuitBreakerStateDTO $state, int $now): bool
    {
        if ($state->status !== FailureStateDTO::STATE_CLOSED
            || $state->failClosedUntil > $now) {
            return true;
        }

        foreach ($state->failures as $failureAt) {
            if ($failureAt >= $now - self::TRIP_WINDOW) {
                return true;
            }
        }

        return false;
    }

    private function saveState(string $policyName, CircuitBreakerStateDTO $state): void
    {
        if ($this->memoryOnly || isset($this->emergencyStates[$policyName])) {
            $this->emergencyStates[$policyName] = $state;

            return;
        }

        try {
            $this->store->save($policyName, $state);
            unset($this->emergencyStates[$policyName]);
        } catch (BackendFailureException) {
            $this->emergencyStates[$policyName] = $state;
        }
    }

    /**
     * Acquire the per-policy recovery probe lease.
     *
     * Uses the shared store's atomic lease when healthy and not in emergency or
     * memory-only mode; otherwise falls back to an instance-local in-memory
     * lease. Refuses explicitly with `RateLimiterException` if computing a new
     * local lease expiry (`$now + self::PROBE_LEASE`) exceeds native integer
     * range, without recording an invalid lease or invoking the probe callback.
     *
     * @throws RateLimiterException When a required local probe-lease expiry exceeds native integer range.
     */
    private function acquireProbeLease(string $policyName, int $now): bool
    {
        if ($this->memoryOnly || isset($this->emergencyStates[$policyName])) {
            $expiresAt = $this->emergencyProbeLeases[$policyName] ?? 0;
            if ($expiresAt > $now) {
                return false;
            }

            $this->emergencyProbeLeases[$policyName] = $this->checkedFutureTimestamp(
                $now,
                self::PROBE_LEASE,
                'Circuit-breaker local probe lease expiry is not representable as a native integer.',
            );

            return true;
        }

        try {
            $acquired = $this->store instanceof CircuitBreakerProbeStoreInterface
                && $this->store->acquireProbeLease($policyName, $now, self::PROBE_LEASE);
            unset($this->emergencyProbeLeases[$policyName]);

            return $acquired;
        } catch (BackendFailureException) {
            $expiresAt = $this->emergencyProbeLeases[$policyName] ?? 0;
            if ($expiresAt > $now) {
                return false;
            }

            $this->emergencyProbeLeases[$policyName] = $this->checkedFutureTimestamp(
                $now,
                self::PROBE_LEASE,
                'Circuit-breaker local probe lease expiry is not representable as a native integer.',
            );

            return true;
        }
    }

    /**
     * Compute `$now + $durationSeconds` within native PHP integer bounds.
     *
     * @throws RateLimiterException When the absolute expiry cannot be represented as a native integer.
     */
    private function checkedFutureTimestamp(int $now, int $durationSeconds, string $message): int
    {
        if ($now > PHP_INT_MAX - $durationSeconds) {
            throw new RateLimiterException($message);
        }

        return $now + $durationSeconds;
    }

    /**
     * T-5: run the recovery step under the same `attemptRecoveryProbe()` contract
     * with its lease and state kept in this process only (nothing is written to
     * the store). Used when the all-or-nothing save of a recovery step failed
     * with a typed backend failure so a persistent lease is not stored without
     * its state change.
     *
     * @param callable():bool $probe Read-only backend health probe.
     * @throws RateLimiterException When an eligible probe lacks `CircuitBreakerProbeStoreInterface`
     *                              or when a required local lease or fail-closed guard expiry is not
     *                              representable as a native integer.
     */
    public function attemptRecoveryProbeInMemory(string $policyName, callable $probe): bool
    {
        $this->memoryOnly = true;
        try {
            return $this->attemptRecoveryProbe($policyName, $probe);
        } finally {
            $this->memoryOnly = false;
        }
    }

    /** T-5 (DEC-051, superseding DEC-037): whether state is saved through this exact store object, so a request save can include the recovery step. */
    public function usesStore(object $store): bool
    {
        return $this->store === $store;
    }

    /**
     * T-5: start holding transition signals of a recovery step until `releaseSignals()`
     * is called (drops earlier held ones). Used both for request-atomic persistent
     * recovery steps and for `RateLimiterEngine::recoverAllOrNothing()`'s in-memory
     * rerun; non-held direct and emergency calls emit immediately via `signal()`
     * (note: in `enterOpen()`, non-held signals are emitted before `saveState()`).
     */
    public function holdSignals(): void
    {
        $this->heldSignals = [];
    }

    /**
     * T-5: release held transition signals when `$saved` is true (after a
     * confirmed successful return from `transactRequest()` or after a completed
     * in-memory recovery rerun), or drop them when `$saved` is false (on
     * pre-write rejection, callback abort, conflict exhaustion, lost commit
     * reply, or post-write Redis runtime error — per DEC-051, dropping a held
     * batch does not prove no persistent save occurred and no rollback is
     * promised for runtime errors after writes begin). Clears the held buffer
     * before iterating, so a throw from `FailureSignalEmitterInterface::emit()`
     * stops emission of any remaining held signals in that batch; does not
     * guarantee cluster-wide exactly-once delivery.
     */
    public function releaseSignals(bool $saved): void
    {
        $held = $this->heldSignals ?? [];
        $this->heldSignals = null;
        if ($saved) {
            foreach ($held as $signal) {
                $this->emit($signal);
            }
        }
    }

    private function signal(FailureSignalDTO $signal): void
    {
        if ($this->heldSignals !== null) {
            $this->heldSignals[] = $signal;

            return;
        }
        $this->emit($signal);
    }

    /** DEC-041: the emitter is Host code, a crossing of the call that owns this breaker. */
    private function emit(FailureSignalDTO $signal): void
    {
        OwnershipRegistry::crossing($this, fn() => $this->emitter->emit($signal));
    }

    /** @return list<object> */
    public function ownedResources(): array
    {
        return OwnershipRegistry::collect([$this->store], [$this], [$this->clock]);
    }

    private function closedState(): CircuitBreakerStateDTO
    {
        return new CircuitBreakerStateDTO(
            FailureStateDTO::STATE_CLOSED,
            [],
            0,
            0,
            0,
            [],
            0,
        );
    }

}
