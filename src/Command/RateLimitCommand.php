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
     * A pre-check is not globally read-only: authentication pre-checks may
     * observe or update bounded correlation state, and for an opted
     * `ADMISSION_RESERVATION` policy that is healthy with its fleet fence open,
     * an allowed pre-check also takes an all-or-nothing admission reservation
     * and returns an opaque v2 permit on `RateLimitMetadataDTO::$permit`
     * (DEC-024, DEC-048, DEC-050). For non-enforcing inspection without
     * admission or correlation writes, use Operational Read
     * (`RateLimiterBuilder::buildOperationalReader()`, DEC-012 / DEC-032).
     *
     * @throws RateLimiterException When the policy name is empty or whitespace-only,
     *                               or the cost is not a positive integer.
     */
    public static function checkOnly(string $policyName, int $cost = 1): self
    {
        return new self($policyName, $cost, true, false, false);
    }

    /**
     * Create a permit-less command that records a failed operation.
     *
     * For an opted `ADMISSION_RESERVATION` policy's permit-bearing outcome
     * (required while the fleet fence is open, and routed directly to permit
     * settlement even after the fence closes per DEC-050), construct
     * `new RateLimitCommand(policyName: ..., isFailure: true, permit: $permit)`
     * directly.
     *
     * @throws RateLimiterException When the policy name is empty or whitespace-only,
     *                               or the cost is not a positive integer.
     */
    public static function recordFailure(string $policyName, int $cost = 1): self
    {
        return new self($policyName, $cost, false, true, false);
    }

    /**
     * Create a permit-less command that records a successful operation.
     *
     * For an opted `ADMISSION_RESERVATION` policy's permit-bearing outcome
     * (required while the fleet fence is open, and routed directly to permit
     * settlement even after the fence closes per DEC-050), construct
     * `new RateLimitCommand(policyName: ..., isSuccess: true, permit: $permit)`
     * directly.
     *
     * @throws RateLimiterException When the policy name is empty or whitespace-only,
     *                               or the cost is not a positive integer.
     */
    public static function recordSuccess(string $policyName, int $cost = 1): self
    {
        return new self($policyName, $cost, false, false, true);
    }
}
