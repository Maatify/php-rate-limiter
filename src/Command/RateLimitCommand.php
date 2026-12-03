<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Command;

use Maatify\RateLimiter\Exception\RateLimiterException;

/**
 * Immutable command representing one rate-limiter operation for a named policy.
 *
 * Explicit execution-intent modes are mutually exclusive. When none of the
 * intent flags is enabled, the command represents the normal evaluation and
 * access-update path. The policy name must be non-blank and the cost must be
 * a positive integer; both are validated at construction. The cost has no
 * other cap: the policy's access delta times the cost, and every score it
 * produces, must be representable as a PHP int, or the limiter raises
 * RateLimiterException before the write (#185, F-185-11).
 */
final readonly class RateLimitCommand
{
    /**
     * Create a rate-limit command and validate its execution intent, policy
     * name, and cost.
     *
     * @throws RateLimiterException When more than one intent flag is enabled,
     *                               the policy name is empty or whitespace-only,
     *                               the cost is not a positive integer, or a permit
     *                               is blank or supplied without an outcome intent.
     */
    public function __construct(
        public string $policyName,
        public int $cost = 1,
        public bool $isPreCheck = false,
        public bool $isFailure = false,
        public bool $isSuccess = false,
        public ?string $permit = null,
    ) {
        $trueCount = ($this->isPreCheck ? 1 : 0) + ($this->isFailure ? 1 : 0) + ($this->isSuccess ? 1 : 0);
        if ($trueCount > 1) {
            throw new RateLimiterException('Invalid command state: contradictory execution intent modes.');
        }

        if (trim($this->policyName) === '') {
            throw new RateLimiterException('Rate-limit policy name must not be empty or whitespace-only.');
        }

        if ($this->cost < 1) {
            throw new RateLimiterException('Rate-limit command cost must be a positive integer.');
        }

        if ($this->permit !== null && (trim($this->permit) === '' || (!$this->isFailure && !$this->isSuccess))) {
            throw new RateLimiterException('A command permit must be non-blank and may accompany only a recorded outcome.');
        }
    }

    /**
     * Create a pre-check command that does not record scoring success/failure.
     *
     * Bounded correlation state may be observed or updated during this pre-check.
     * For an opted-in admission policy whose fleet fence is open, an allowed
     * pre-check also reserves admission capacity and issues a permit.
     *
     * @throws RateLimiterException When the policy name is empty or whitespace-only,
     *                               or the cost is not a positive integer.
     */
    public static function checkOnly(string $policyName, int $cost = 1): self
    {
        return new self($policyName, $cost, true, false, false);
    }

    /**
     * Create a command that records a failed operation without an admission permit.
     *
     * For an opted-in admission policy when the fence is open (or when settling a
     * permit-bearing outcome under a closed fence), construct `RateLimitCommand`
     * directly with `isFailure: true` and the issued `permit`.
     *
     * @throws RateLimiterException When the policy name is empty or whitespace-only,
     *                               or the cost is not a positive integer.
     */
    public static function recordFailure(string $policyName, int $cost = 1): self
    {
        return new self($policyName, $cost, false, true, false);
    }

    /**
     * Create a command that records a successful operation without an admission permit.
     *
     * For an opted-in admission policy when the fence is open (or when settling a
     * permit-bearing outcome under a closed fence), construct `RateLimitCommand`
     * directly with `isSuccess: true` and the issued `permit`.
     *
     * @throws RateLimiterException When the policy name is empty or whitespace-only,
     *                               or the cost is not a positive integer.
     */
    public static function recordSuccess(string $policyName, int $cost = 1): self
    {
        return new self($policyName, $cost, false, false, true);
    }
}
