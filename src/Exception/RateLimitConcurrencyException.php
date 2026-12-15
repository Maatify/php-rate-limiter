<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Exception;

/**
 * Signals that bounded optimistic-concurrency retries were exhausted.
 *
 * This is distinct from an ordinary stale storage snapshot, which is returned
 * as an unapplied mutation or transition so the caller may recompute safely.
 * Distinguish the two exhaustion boundaries: (1) pre-commit K4 mutation
 * exhaustion (DEC-029) occurs before any K4 or K5 write of the request; and
 * (2) held `RequestAtomicStoreInterface::transactRequest()` exhaustion
 * (DEC-050) leaves that attempt's held overlay writes unsaved (while any
 * independent admission outcome settlement remains separate). Neither promises
 * blanket rollback of prior committed direct writes, and callers must not
 * assume that retrying an arbitrary exception or unknown-outcome failure is safe.
 */
final class RateLimitConcurrencyException extends RateLimiterException {}
