<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Config;

use Maatify\RateLimiter\Config\BlockPolicyInterface;
use Maatify\RateLimiter\DTO\BudgetConfigDTO;
use Maatify\RateLimiter\DTO\FailureFallbackConfigurationDTO;
use Maatify\RateLimiter\DTO\PolicyThresholdsDTO;
use Maatify\RateLimiter\DTO\ScoreDeltasDTO;
use Maatify\RateLimiter\DTO\ScoreThresholdsDTO;
use Maatify\RateLimiter\Enum\FailureFallbackProfileEnum;
use Maatify\RateLimiter\Enum\PolicyCapabilityEnum;

/**
 * Policy for high-volume API traffic using IP prefix (K1), IP/user-agent (K2),
 * and IP/device-fingerprint (K3) scopes.
 *
 * Its bounded backend-failure fallback resolves the package-owned
 * `API_OVERUSE` preset; no Host configuration is required.
 */
class ApiHeavyProtectionPolicy implements BlockPolicyInterface, PolicyCapabilityProviderInterface, FailureFallbackConfigurationProviderInterface
{
    public function getFailureFallbackConfiguration(): FailureFallbackConfigurationDTO
    {
        return FailureFallbackProfileEnum::API_OVERUSE->configuration();
    }

    /**
     * Declare the `API_OVERUSE` runtime capability for this official API preset.
     *
     * Opts the policy into API-overuse scope filtering on early active-block checks and
     * score updates, LOW-confidence K3→K2 L2 persistence remapping, and `FAIL_OPEN`
     * bounded-fallback eligibility; does not declare authentication or admission capabilities.
     *
     * @return list<PolicyCapabilityEnum>
     */
    public function getCapabilities(): array
    {
        return [PolicyCapabilityEnum::API_OVERUSE];
    }

    private const DISABLED_THRESHOLD = PHP_INT_MAX;

    /** @var array<string, int> */
    private array $limits;

    /**
     * Configure optional per-scope score threshold overrides for the official API Heavy preset.
     *
     * Consumed keys and defaults:
     * - `'k1'` (IP prefix, L3 hard block): default `600`
     * - `'k2'` (IP + normalized user-agent, L1 soft block): default `120`
     * - `'k3'` (IP + device fingerprint, L2 hard block): default `300`
     *
     * Partial overrides replace only the supplied keys via `array_merge`; unrecognized keys are
     * ignored by {@see getScoreThresholds()}. Values are positive score thresholds in the native
     * integer domain (not a guaranteed raw request count, since decay, request cost, active
     * blocks, and WATCH flags affect crossing, and not backend-failure fallback settings, which
     * are provided separately by {@see getFailureFallbackConfiguration()}). Threshold validity
     * (positive, monotonic per-scope values) is enforced when the policy is registered with
     * `RateLimiterEngine`, not in this constructor.
     *
     * @param array<string, int> $limits
     */
    public function __construct(array $limits = [])
    {
        $this->limits = array_merge([
            'k2' => 120,
            'k3' => 300,
            'k1' => 600,
        ], $limits);
    }

    /**
     * Return the policy identifier consumed by the engine.
     */
    public function getName(): string
    {
        return 'api_heavy_protection';
    }

    /**
     * Return the configured K1, K2, and K3 score thresholds for the official preset.
     *
     * Scope score/WATCH candidate ceiling contract across the full legal native-integer score
     * domain (including `PHP_INT_MAX`):
     * - `k1`: L1/L2/L3 all use the configured `k1` threshold (crossing selects L3).
     * - `k2`: L1 uses `k2`; L2 and L3 are disabled (represented by `PHP_INT_MAX` sentinels
     *   that the pipeline excludes from official-preset level selection and WATCH escalation,
     *   so a K2 score/WATCH-derived candidate never exceeds L1 even at `score === PHP_INT_MAX`;
     *   this does not restrict remapped LOW-confidence K3→K2 L2 persistence).
     * - `k3`: L1 and L2 use `k3` (crossing selects L2, or K2 L2 persistence under LOW
     *   confidence when `API_OVERUSE` is active); L3 is disabled (represented by `PHP_INT_MAX`
     *   and excluded from official-preset level selection and WATCH escalation, so a K3
     *   score/WATCH-derived candidate never exceeds L2 even at `score === PHP_INT_MAX`).
     *
     * Subclasses that override this method define their own threshold contract and do not
     * inherit the official preset's disabled-level sentinel suppression.
     */
    public function getScoreThresholds(): PolicyThresholdsDTO
    {
        return new PolicyThresholdsDTO(
            k1: new ScoreThresholdsDTO($this->limits['k1'], $this->limits['k1'], $this->limits['k1']),
            k2: new ScoreThresholdsDTO($this->limits['k2'], self::DISABLED_THRESHOLD, self::DISABLED_THRESHOLD),
            k3: new ScoreThresholdsDTO($this->limits['k3'], $this->limits['k3'], self::DISABLED_THRESHOLD),
        );
    }

    /**
     * Return the per-access score increment for API traffic.
     */
    public function getScoreDeltas(): ScoreDeltasDTO
    {
        return new ScoreDeltasDTO(access: 1);
    }

    /**
     * Return the fail-open policy used when the backing store is unavailable.
     */
    public function getFailureMode(): string
    {
        return 'FAIL_OPEN';
    }

    /**
     * API protection does not use an account budget.
     */
    public function getBudgetConfig(): ?BudgetConfigDTO
    {
        return null;
    }
}
