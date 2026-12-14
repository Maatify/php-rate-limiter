<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Exception;

use Maatify\Exceptions\Exception\Validation\InvalidArgumentMaatifyException;

/**
 * Base package exception for explicit non-backend contract, validation, and structural failures.
 *
 * Used for invalid commands, policies, or configuration inputs, missing required store capabilities,
 * malformed persisted state, numeric/representability/framing refusals, and related contract errors.
 * Distinct from operational backend outages (`BackendFailureException`), and never silently mapped
 * to degraded fallback or a normal rate-limiter decision.
 */
class RateLimiterException extends InvalidArgumentMaatifyException implements RateLimiterExceptionInterface {}
