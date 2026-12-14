<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Exception;

/**
 * Signals that bounded optimistic-concurrency retries were exhausted.
 *
 * This is distinct from an ordinary stale storage snapshot, which is returned
 * as an unapplied mutation or transition so the caller may recompute safely.
 * On a held `RequestAtomicStoreInterface::transactRequest()` path (DEC-051) or
 * before any K4/K5 commit (DEC-029), exhaustion leaves that attempt's held
 * writes unsaved; on direct or non-atomic paths, this exception does not promise
 * blanket rollback of prior committed steps, and callers must not assume that
 * retrying an arbitrary exception or unknown-outcome failure is safe.
 */
final class RateLimitConcurrencyException extends RateLimiterException {}
