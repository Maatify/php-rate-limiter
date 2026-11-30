<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Repository;

/**
 * A store that can make the evaluation writes of a request a single atomic save (DEC-051, successor of DEC-037).
 *
 * The contract has two parts: what every implementation owes the engine (below), and the attempt and
 * time limits, which an implementation chooses for itself. `RedisFullCapabilityStore` documents the limits it
 * applies at `transactRequest()`.
 *
 * Guarantees of every implementation:
 *
 * - `$evaluate` runs with every evaluation store write held back—except the single independent operation below where
 *   that capability is used: each step sees the results of the earlier held writes as if they were already stored, and
 *   none of the held writes reach the backend until `$evaluate` has returned. The sole exception is admission permit
 *   claim and outcome settlement (`AtomicAdmissionPermitStoreInterface::claimAdmissionPermitWithOutcome()`, DEC-036 /
 *   DEC-051 item 9), which executes directly against the backend as its own atomic operation, may already be committed
 *   during evaluation, is not rolled back by a later rejection, exception, conflict, or retry exhaustion, and is not
 *   repeated by engine re-evaluation.
 * - The held changes are saved together, all or none, only when every read required by the evaluation can be
 *   proved and is still unchanged. A caught step failure that leaves its reads unprovable does not permit saving.
 *   An implementation with a trustworthy read set need not use the bundled Redis store's internal failure marker.
 *   Held request changes are never saved in part.
 * - With a complete, trustworthy read set, a changed state saves none of the held writes and `$evaluate` runs again
 *   from a fresh read, so it may run more than once: it must be repeatable and must not emit signals (and any
 *   independent admission claim and settlement is not repeated on re-evaluation).
 * - The recalculation is bounded. When the implementation stops, it saves none of the held writes and throws
 *   `RateLimitConcurrencyException`, which the engine answers with its concurrency block (DEC-029). A call never
 *   retries without a limit.
 * - When `$evaluate` throws, its held changes are never saved (an independent admission claim and settlement already
 *   committed before the throw remains committed). The error is classified by the state it was raised over. An
 *   error with no proven conflict is thrown unchanged. A verified change in a trustworthy held read set may
 *   identify a combination of reads that no single moment held, so the implementation may recalculate within its
 *   bound. Unknown reads alone do not establish a conflict; a partial verification cannot prove them current.
 *   In the bundled Redis store, observed backend failure followed by normal return throws the first backend
 *   failure; otherwise an incomplete step's first unchanged Throwable is thrown. With an observed backend failure,
 *   a later Throwable ending the callback is thrown unchanged, without verify or retry. Explicit backend and overlap
 *   exceptions also retain their identities without verify or retry. Only otherwise may trusted held state be
 *   verified: 0/'0' proves conflict, 1/'1' means unchanged, and any other reply throws a non-backend
 *   `RateLimiterException('Malformed request verify response.')` without retry. When verification is actually reached,
 *   its failure takes precedence over the callback error, and an executor's Throwable propagates unchanged.
 * - A `BackendFailureException` is not retried; it is thrown so that the engine's failure handling applies (DEC-015).
 *   What it says about the held save depends on when it was raised. A failure while `$evaluate` runs, or a save the
 *   backend never received, leaves none of the held writes saved. A failure while the implementation waits for the reply to the save
 *   can follow a held save the backend did apply: the held save is atomic, so it is then complete and never partial, but the
 *   caller cannot know which. Treat the outcome of that failure as unknown, not as "nothing saved".
 * - Called while one of its own requests is already being evaluated, it runs `$evaluate` inside that request and
 *   does not start another save, **if the call comes from the execution context of the call that owns the request while no
 *   Host crossing (executor, emitter, clock, resolver, provider) of that call is open** (DEC-041). Any other call, from another
 *   execution context or from inside a Host crossing, is an independent call: the implementation refuses it with
 *   `OverlappingRequestException` before it can alter or observe the request in flight, and it never joins that request. The
 *   refusal is not retried and is neither a backend failure nor a concurrency conflict.
 */
interface RequestAtomicStoreInterface
{
    /**
     * Run `$evaluate` as one request, holding every evaluation write except independent admission settlement and saving
     * those held writes atomically.
     *
     * Returns what `$evaluate` returned on the evaluation that was saved. That evaluation is the last one that ran:
     * the results of an earlier, discarded evaluation are never returned.
     *
     * Failure: when the state kept changing until the implementation's recalculation bound was reached, it throws
     * `RateLimitConcurrencyException` with none of the held writes saved. An error that `$evaluate` throws over state that was still
     * current is thrown unchanged, with none of the held writes saved, and is not retried. Where used, independent
     * admission permit claim and outcome settlement (`AtomicAdmissionPermitStoreInterface::claimAdmissionPermitWithOutcome()`,
     * DEC-036 / DEC-051 item 9) executes directly as its own atomic operation: if already committed during evaluation,
     * it is neither rolled back on rejection, conflict, or exhaustion nor repeated on engine re-evaluation. Unknown reads from a failed step do not
     * authorize saving or prove a conflict. In the bundled Redis store, observed backend plus normal return throws
     * the first backend failure; otherwise an incomplete step's first native/decoding/validation error is thrown.
     * Observed backend plus a later callback Throwable throws that same later error without verify/retry; explicit
     * backend/overlap errors also bypass verification. Only when verify is reached does its own failure take
     * precedence: malformed replies are refused without retry, and executor errors propagate unchanged.
     * A `BackendFailureException` is not retried
     * either: raised before the save was applied it leaves none of the held writes saved, but raised while awaiting the reply to the
     * save it leaves the held save's outcome unknown, because the save may have been applied completely (never in part).
     *
     * @template T
     * @param callable(): T $evaluate repeatable evaluation of the whole request; it may run several times and must
     *                                not emit signals or change anything outside the store
     * @return T
     */
    public function transactRequest(callable $evaluate): mixed;
}
