<?php

declare(strict_types=1);

use Maatify\RateLimiter\Command\RateLimitCommand;
use Maatify\RateLimiter\Builder\RateLimiterBuilder;
use Maatify\RateLimiter\Config\RateLimiterConfig;
use Maatify\RateLimiter\Repository\CircuitBreakerProbeStoreInterface;
use Maatify\RateLimiter\DTO\BoundedDistinctResultDTO;
use Maatify\RateLimiter\DTO\BoundedDistinctSnapshotDTO;
use Maatify\RateLimiter\DTO\DecayPauseStateDTO;
use Maatify\RateLimiter\DTO\GenerationBoundScoreMutationDTO;
use Maatify\RateLimiter\DTO\GenerationBoundScoreStateDTO;
use Maatify\RateLimiter\DTO\HardBlockCycleResultDTO;
use Maatify\RateLimiter\DTO\PostPunishmentReentryStateDTO;
use Maatify\RateLimiter\DTO\PunishmentLifecycleTransitionDTO;
use Maatify\RateLimiter\Repository\BoundedCorrelationSnapshotStoreInterface;
use Maatify\RateLimiter\Contract\FailureSignalEmitterInterface;
use Maatify\RateLimiter\Repository\RateLimitStoreInterface;
use Maatify\RateLimiter\Repository\PunishmentLifecycleStoreInterface;
use Maatify\RateLimiter\Repository\SnapshotFencedScoreStoreInterface;
use Maatify\RateLimiter\Repository\CircuitBreakerStateCasStoreInterface;
use Maatify\RateLimiter\Repository\ScoreReplaceStoreInterface;
use Maatify\RateLimiter\Repository\OperationalReadOnlyStoreInterface;
use Maatify\RateLimiter\DTO\FailureSignalDTO;
use Maatify\RateLimiter\DTO\BlockStateDTO;
use Maatify\RateLimiter\DTO\BudgetStateDTO;
use Maatify\RateLimiter\DTO\CircuitBreakerStateDTO;
use Maatify\RateLimiter\DTO\RateLimitStateDTO;
use Maatify\RateLimiter\DTO\RateLimitContextDTO;
use Maatify\RateLimiter\Exception\RateLimiterException;
use Maatify\SharedCommon\Contracts\ClockInterface;

require dirname(__DIR__) . '/vendor/autoload.php';

/**
 * Provides deterministic time for the runnable lifecycle demonstration.
 */
final class ExampleDeterministicClock implements ClockInterface
{
    private DateTimeImmutable $current;

    public function __construct()
    {
        $this->current = new DateTimeImmutable('2026-01-01T00:00:00+00:00');
    }

    public function now(): DateTimeImmutable
    {
        return $this->current;
    }

    public function getTimezone(): DateTimeZone
    {
        return $this->current->getTimezone();
    }

    public function advance(int $seconds): void
    {
        $this->current = $this->current->modify("+{$seconds} seconds");
    }
}

/**
 * Synthetic offline illustration fixture only — NOT a production custom adapter
 * or E1 conformance reference (its in-memory `e1Keyspace()` clone isolates
 * arrays instead of sharing a real backing store/transaction). In production,
 * use the official `RedisFullCapabilityStore` via
 * `RateLimiterBuilder::fromFullCapabilityStore()` or a fully conformant atomic
 * Host storage adapter.
 */
final class ExampleRateLimitStore implements PunishmentLifecycleStoreInterface, SnapshotFencedScoreStoreInterface, ScoreReplaceStoreInterface, OperationalReadOnlyStoreInterface, \Maatify\RateLimiter\Repository\E1KeyspaceStoreInterface
{
    private bool $accountLayout = false;
    private ?self $accountView = null;

    /** Example-local isolated in-memory account layout; production Redis shares a transaction through its official view. */
    public function e1Keyspace(): static
    {
        if ($this->accountLayout) {
            return $this;
        }
        if ($this->accountView === null) {
            $view = clone $this;
            $view->accountLayout = true;
            $view->accountView = null;
            $this->accountView = $view;
        }
        return $this->accountView;
    }

    private const PAUSE_HISTORY_RETENTION_SECONDS = 86400;

    /** @var array<string, array{value: int, updatedAt: int, expiresAt: int}> */
    private array $counters = [];

    /** @var array<string, array{level: int, expiresAt: int}> */
    private array $blocks = [];

    /** @var array<string, array{cycles: list<int>, pauses: list<array{startedAt: int, until: int}>}> */
    private array $hardBlockCycles = [];

    /** @var array<string, array{count: int, epochStart: int, epochDuration: int}> */
    private array $budgets = [];

    /** @var array<string, array{generation: int, lifecycle: ?PostPunishmentReentryStateDTO}> */
    private array $generations = [];

    /** @var array<string, string> */
    private array $claimMarkers = [];

    public function __construct(private readonly ClockInterface $clock) {}

    public function increment(string $key, int $ttlSeconds, int $amount = 1): int
    {
        $now = $this->clock->now()->getTimestamp();
        $current = $this->counters[$key] ?? null;

        if ($current === null || $current['expiresAt'] <= $now) {
            $this->counters[$key] = [
                'value' => $amount,
                'updatedAt' => $now,
                'expiresAt' => $now + $ttlSeconds,
            ];

            return $amount;
        }

        // The contract of `RateLimitStoreInterface::increment()`: a result outside the caller's native `int` range is refused with `RateLimiterException`
        // before anything is changed. The bound is compared first (no sum is formed), so no float is ever produced and nothing is clamped or wrapped.
        if (($amount > 0 && $current['value'] > PHP_INT_MAX - $amount) || ($amount < 0 && $current['value'] < PHP_INT_MIN - $amount)) {
            throw new RateLimiterException('Score integer overflow.');
        }
        $current['value'] += $amount;
        $current['updatedAt'] = $now;
        $this->counters[$key] = $current;

        return $current['value'];
    }

    /**
     * The score write fenced by its snapshot (DEC-030): set the score only while
     * its stored value and updatedAt equal the snapshot (null: the score is
     * absent), atomically in a real store. A miss returns null and writes nothing.
     */
    public function incrementIfSnapshot(string $key, int $ttlSeconds, ?int $expectedValue, ?int $expectedUpdatedAt, int $newValue): ?int
    {
        $current = $this->get($key);
        $matches = $expectedValue === null
            ? $current === null
            : $current !== null && $current->value === $expectedValue && $current->updatedAt === $expectedUpdatedAt;
        if (! $matches) {
            return null;
        }
        $now = $this->clock->now()->getTimestamp();
        $this->counters[$key] = [
            'value' => $newValue,
            'updatedAt' => $now,
            'expiresAt' => $current === null ? $now + $ttlSeconds : $this->counters[$key]['expiresAt'],
        ];

        return $newValue;
    }

    public function get(string $key): ?RateLimitStateDTO
    {
        $now = $this->clock->now()->getTimestamp();
        $current = $this->counters[$key] ?? null;

        if ($current === null || $current['expiresAt'] <= $now) {
            return null;
        }

        return new RateLimitStateDTO($current['value'], $current['updatedAt']);
    }

    /**
     * Write a score and return the one it replaced, in one atomic step in a
     * real store, with a fresh TTL (DEC-031).
     */
    public function replaceScore(string $key, int $value, int $ttlSeconds): ?RateLimitStateDTO
    {
        $previous = $this->get($key);
        $this->set($key, $value, $ttlSeconds);

        return $previous;
    }

    public function set(string $key, int $value, int $ttlSeconds): void
    {
        $now = $this->clock->now()->getTimestamp();
        $this->counters[$key] = [
            'value' => $value,
            'updatedAt' => $now,
            'expiresAt' => $now + $ttlSeconds,
        ];
    }

    public function block(string $key, int $level, int $durationSeconds): void
    {
        $this->blocks[$key] = [
            'level' => $level,
            'expiresAt' => $this->clock->now()->getTimestamp() + $durationSeconds,
        ];
    }

    public function blockWithCycleTracking(
        string $currentKey,
        ?string $previousKey,
        int $level,
        int $durationSeconds,
        int $now,
        int $cycleWindowSeconds,
        int $cycleThreshold,
        int $pauseSeconds,
        int $pauseHistoryRetentionSeconds,
    ): HardBlockCycleResultDTO {
        $previousKey = $previousKey === $currentKey ? null : $previousKey;
        $state = $this->mergeHardBlockCycleStates(
            $this->hardBlockCycles[$currentKey] ?? null,
            $previousKey !== null ? ($this->hardBlockCycles[$previousKey] ?? null) : null,
            $now,
            $cycleWindowSeconds,
            $pauseHistoryRetentionSeconds,
        );
        $hadActiveHardBlock = false;
        foreach (array_unique(array_filter([$currentKey, $previousKey])) as $key) {
            $block = $this->blocks[$key] ?? null;
            $hadActiveHardBlock = $hadActiveHardBlock || ($block !== null && $block['level'] >= 2 && $block['expiresAt'] > $now);
        }

        $this->blocks[$currentKey] = ['level' => $level, 'expiresAt' => $now + $durationSeconds];
        $newCycle = ! $hadActiveHardBlock;
        if ($newCycle) {
            $state['cycles'][] = $now;
        }
        $pauseUntil = $this->activePauseUntil($state['pauses'], $now);
        $pauseActivated = false;
        if ($newCycle && count($state['cycles']) >= $cycleThreshold && $pauseUntil === 0) {
            $pauseUntil = $now + $pauseSeconds;
            $state['pauses'][] = ['startedAt' => $now, 'until' => $pauseUntil];
            $pauseActivated = true;
        }
        $this->hardBlockCycles[$currentKey] = $state;

        return new HardBlockCycleResultDTO($newCycle, count($state['cycles']), $pauseActivated, $pauseUntil);
    }

    public function readGenerationBoundScoreState(string $currentKey, ?string $previousKey): ?GenerationBoundScoreStateDTO
    {
        $now = $this->clock->now()->getTimestamp();
        $source = isset($this->counters[$currentKey]) && $this->counters[$currentKey]['expiresAt'] > $now
            ? GenerationBoundScoreStateDTO::SOURCE_CURRENT : GenerationBoundScoreStateDTO::SOURCE_PREVIOUS;
        $key = $source === GenerationBoundScoreStateDTO::SOURCE_CURRENT ? $currentKey : $previousKey;
        if ($key === null || ! isset($this->counters[$key]) || $this->counters[$key]['expiresAt'] <= $now) {
            return null;
        }
        $generation = $this->generations[$key]['generation'] ?? null;
        $activeBlock = $this->checkBlock($currentKey);
        if ($activeBlock === null && $previousKey !== null) {
            $activeBlock = $this->checkBlock($previousKey);
        }
        $lifecycle = $activeBlock === null && $generation !== null ? $this->generations[$key]['lifecycle'] : null;

        return new GenerationBoundScoreStateDTO(
            $source,
            $this->counters[$key]['value'],
            $this->counters[$key]['updatedAt'],
            $this->counters[$key]['expiresAt'],
            $generation,
            $lifecycle,
        );
    }

    public function mutateGenerationBoundScore(
        string $currentKey,
        ?string $previousKey,
        ?GenerationBoundScoreStateDTO $expectedState,
        int $ttlSeconds,
        int $newValue,
    ): GenerationBoundScoreMutationDTO {
        $observed = $this->readGenerationBoundScoreState($currentKey, $previousKey);
        if (($expectedState === null && $observed !== null)
            || ($expectedState !== null && ($observed === null
                || $observed->source !== $expectedState->source
                || $observed->generation !== $expectedState->generation
                || $observed->value !== $expectedState->value
                || $observed->updatedAt !== $expectedState->updatedAt
                || $observed->expiresAt !== $expectedState->expiresAt))) {
            return new GenerationBoundScoreMutationDTO(false, null);
        }

        $now = $this->clock->now()->getTimestamp();
        $generation = $observed === null ? 1 : ($observed->generation ?? 0) + 1;
        $expiresAt = $observed === null ? $now + $ttlSeconds : $observed->expiresAt;
        $this->counters[$currentKey] = ['value' => $newValue, 'updatedAt' => $now, 'expiresAt' => $expiresAt];
        $this->generations[$currentKey] = ['generation' => $generation, 'lifecycle' => null];
        unset($this->claimMarkers[$currentKey]);

        return new GenerationBoundScoreMutationDTO(
            true,
            new GenerationBoundScoreStateDTO(
                GenerationBoundScoreStateDTO::SOURCE_CURRENT,
                $newValue,
                $now,
                $expiresAt,
                $generation,
            ),
        );
    }

    public function blockWithPunishmentLifecycleTracking(
        string $currentKey,
        ?string $previousKey,
        int $expectedGeneration,
        string $proposedLifecycleId,
        int $level,
        int $durationSeconds,
        int $cycleWindowSeconds,
        int $cycleThreshold,
        int $pauseSeconds,
        int $pauseHistoryRetentionSeconds,
    ): PunishmentLifecycleTransitionDTO {
        if ($expectedGeneration <= 0 || $level < 2 || $durationSeconds <= 0 || $cycleWindowSeconds <= 0 || $cycleThreshold <= 0 || $pauseSeconds <= 0 || $pauseHistoryRetentionSeconds <= 0) {
            throw new InvalidArgumentException('Invalid lifecycle publication parameters.');
        }
        $state = $this->readGenerationBoundScoreState($currentKey, $previousKey);
        if ($state === null || $state->source !== GenerationBoundScoreStateDTO::SOURCE_CURRENT || $state->generation !== $expectedGeneration) {
            // No Current generated score is a publishable source: an absent
            // source, a stale Current, or a structurally valid but merely
            // historical Previous are all ordinary optimistic conflicts.
            return new PunishmentLifecycleTransitionDTO(false, null, null, null);
        }

        $cycle = $this->blockWithCycleTracking(
            $currentKey,
            $previousKey,
            $level,
            $durationSeconds,
            $this->clock->now()->getTimestamp(),
            $cycleWindowSeconds,
            $cycleThreshold,
            $pauseSeconds,
            $pauseHistoryRetentionSeconds,
        );
        $now = $this->clock->now()->getTimestamp();
        $existingLifecycle = $this->generations[$currentKey]['lifecycle'] ?? null;
        if ($existingLifecycle !== null && $existingLifecycle->validUntil === $state->expiresAt) {
            // Same generation, same authoritative expiry: preserve the
            // already-published identity instead of adopting a new one.
            $lifecycleId = $existingLifecycle->id;
        } else {
            $lifecycleId = preg_match('/\A[a-f0-9]{32}\z/D', $proposedLifecycleId) === 1
                ? $proposedLifecycleId : bin2hex(random_bytes(16));
        }
        $lifecycle = new PostPunishmentReentryStateDTO($lifecycleId, $state->expiresAt);
        $this->generations[$currentKey]['lifecycle'] = $lifecycle;

        return new PunishmentLifecycleTransitionDTO(
            true,
            $cycle,
            new BlockStateDTO($level, $now + $durationSeconds),
            $lifecycle,
        );
    }

    public function claimPostPunishmentReentry(string $currentKey, ?string $previousKey, string $lifecycleId): bool
    {
        $now = $this->clock->now()->getTimestamp();
        $currentBlock = $this->checkBlock($currentKey);
        $previousBlock = $previousKey === null ? null : $this->checkBlock($previousKey);
        if (($currentBlock === null ? 0 : $currentBlock->expiresAt) > $now
            || ($previousBlock === null ? 0 : $previousBlock->expiresAt) > $now) {
            return false;
        }
        $state = $this->readGenerationBoundScoreState($currentKey, $previousKey);
        if ($state?->postPunishmentReentry?->id !== $lifecycleId
            || $state->postPunishmentReentry->validUntil <= $now
            || isset($this->claimMarkers[$currentKey])) {
            return false;
        }
        $this->claimMarkers[$currentKey] = $lifecycleId;

        return true;
    }

    public function readDecayPauseState(string $currentKey, ?string $previousKey, int $fromTimestamp, int $now): DecayPauseStateDTO
    {
        $state = $this->mergeHardBlockCycleStates(
            $this->hardBlockCycles[$currentKey] ?? null,
            $previousKey !== null && $previousKey !== $currentKey
                ? ($this->hardBlockCycles[$previousKey] ?? null)
                : null,
            $now,
            null,
            self::PAUSE_HISTORY_RETENTION_SECONDS,
        );
        if ($state['pauses'] === []) {
            return new DecayPauseStateDTO(0, 0);
        }

        $activePauseUntil = $this->activePauseUntil($state['pauses'], $now);
        if ($fromTimestamp >= $now) {
            return new DecayPauseStateDTO(0, $activePauseUntil);
        }

        $intervals = [];
        foreach ($state['pauses'] as $pause) {
            $start = max($fromTimestamp, $pause['startedAt']);
            $end = min($now, $pause['until']);
            if ($start < $end) {
                $intervals[] = [$start, $end];
            }
        }
        usort($intervals, static fn(array $left, array $right): int => $left[0] <=> $right[0]);
        $elapsed = 0;
        $start = null;
        $end = null;
        foreach ($intervals as [$intervalStart, $intervalEnd]) {
            if ($start === null) {
                $start = $intervalStart;
                $end = $intervalEnd;
            } elseif ($intervalStart <= $end) {
                $end = max($end, $intervalEnd);
            } else {
                $elapsed += $end - $start;
                $start = $intervalStart;
                $end = $intervalEnd;
            }
        }
        if ($start !== null) {
            $elapsed += $end - $start;
        }

        return new DecayPauseStateDTO($elapsed, $activePauseUntil);
    }

    /**
     * #185 F-185-26 (DEC-032): Operational Read's block and budget reads. This store never deletes on read, so they
     * are its reads; a store that removes an expired key as it reads it must leave it in place here.
     */
    public function peekBlock(string $key): ?BlockStateDTO
    {
        return $this->checkBlock($key);
    }

    public function peekBudget(string $key): ?BudgetStateDTO
    {
        return $this->getBudget($key);
    }

    public function checkBlock(string $key): ?BlockStateDTO
    {
        $current = $this->blocks[$key] ?? null;
        $now = $this->clock->now()->getTimestamp();

        if ($current === null || $current['expiresAt'] <= $now) {
            return null;
        }

        return new BlockStateDTO($current['level'], $current['expiresAt']);
    }

    public function getBudget(string $key): ?BudgetStateDTO
    {
        $current = $this->budgets[$key] ?? null;
        $now = $this->clock->now()->getTimestamp();

        if ($current === null || $now >= $current['epochStart'] + $current['epochDuration']) {
            return null;
        }

        return new BudgetStateDTO($current['count'], $current['epochStart']);
    }

    public function incrementBudget(string $key, int $epochDurationSeconds, int $amount = 1): BudgetStateDTO
    {
        $now = $this->clock->now()->getTimestamp();
        $current = $this->budgets[$key] ?? null;

        if ($current === null || $now >= $current['epochStart'] + $current['epochDuration']) {
            $current = [
                'count' => $amount,
                'epochStart' => $now,
                'epochDuration' => $epochDurationSeconds,
            ];
        } else {
            $current['count'] += $amount;
        }

        $this->budgets[$key] = $current;

        return new BudgetStateDTO($current['count'], $current['epochStart']);
    }

    public function isHealthy(): bool
    {
        return true;
    }

    /** @param list<array{startedAt: int, until: int}> $pauses */
    private function activePauseUntil(array $pauses, int $now): int
    {
        $active = 0;
        foreach ($pauses as $pause) {
            if ($pause['until'] > $now) {
                $active = max($active, $pause['until']);
            }
        }

        return $active;
    }

    /**
     * @param array{cycles: list<int>, pauses: list<array{startedAt: int, until: int}>}|null $current
     * @param array{cycles: list<int>, pauses: list<array{startedAt: int, until: int}>}|null $previous
     * @return array{cycles: list<int>, pauses: list<array{startedAt: int, until: int}>}
     */
    private function mergeHardBlockCycleStates(
        ?array $current,
        ?array $previous,
        int $now,
        ?int $cycleWindowSeconds,
        int $pauseHistoryRetentionSeconds,
    ): array {
        /** @var array<int, int> $cyclesByTimestamp */
        $cyclesByTimestamp = [];
        $pauses = [];
        $cycleCutoff = $cycleWindowSeconds === null ? null : $now - $cycleWindowSeconds;
        $pauseCutoff = $now - $pauseHistoryRetentionSeconds;

        foreach ([$current, $previous] as $candidate) {
            if ($candidate === null) {
                continue;
            }

            foreach ($candidate['cycles'] as $transitionAt) {
                if ($cycleCutoff === null || $transitionAt >= $cycleCutoff) {
                    $cyclesByTimestamp[$transitionAt] = $transitionAt;
                }
            }

            foreach ($candidate['pauses'] as $pause) {
                if ($pause['until'] > $pauseCutoff) {
                    $pauses[] = $pause;
                }
            }
        }

        $cycles = array_values($cyclesByTimestamp);
        sort($cycles, SORT_NUMERIC);
        usort($pauses, static function (array $left, array $right): int {
            return ($left['startedAt'] <=> $right['startedAt'])
                ?: ($left['until'] <=> $right['until']);
        });

        /** @var array<int, array{startedAt: int, until: int}> $mergedPauses */
        $mergedPauses = [];
        foreach ($pauses as $pause) {
            $lastIndex = count($mergedPauses) - 1;
            if ($lastIndex >= 0 && $pause['startedAt'] <= $mergedPauses[$lastIndex]['until']) {
                $mergedPauses[$lastIndex]['until'] = max(
                    $mergedPauses[$lastIndex]['until'],
                    $pause['until'],
                );
                continue;
            }

            $mergedPauses[] = $pause;
        }

        return [
            'cycles' => $cycles,
            'pauses' => array_values($mergedPauses),
        ];
    }
}

final class ExampleCorrelationStore implements BoundedCorrelationSnapshotStoreInterface, \Maatify\RateLimiter\Repository\E1KeyspaceStoreInterface
{
    private bool $accountLayout = false;
    private ?self $accountView = null;

    /** Example-local isolated in-memory account layout; production Redis shares a transaction through its official view. */
    public function e1Keyspace(): static
    {
        if ($this->accountLayout) {
            return $this;
        }
        if ($this->accountView === null) {
            $view = clone $this;
            $view->accountLayout = true;
            $view->accountView = null;
            $this->accountView = $view;
        }
        return $this->accountView;
    }

    /** @var array<string, array{items: array<string, true>, expiresAt: int}> */
    private array $sets = [];

    /** @var array<string, array{count: int, expiresAt: int}> */
    private array $flags = [];

    public function __construct(private readonly ClockInterface $clock) {}

    public function addDistinct(string $key, string $item, int $ttlSeconds): int
    {
        $now = $this->clock->now()->getTimestamp();
        $current = $this->sets[$key] ?? null;

        if ($current === null || $current['expiresAt'] <= $now) {
            $current = ['items' => [], 'expiresAt' => $now + $ttlSeconds];
        }

        $current['items'][$item] = true;
        $this->sets[$key] = $current;

        return count($current['items']);
    }

    public function addDistinctBounded(
        string $key,
        string $item,
        int $ttlSeconds,
        int $maxDistinct,
    ): BoundedDistinctResultDTO {
        if ($ttlSeconds <= 0 || $maxDistinct <= 0) {
            throw new InvalidArgumentException('Bounded correlation TTL and cap must be positive.');
        }

        $now = $this->clock->now()->getTimestamp();
        $current = $this->sets[$key] ?? null;
        if ($current === null || $current['expiresAt'] <= $now) {
            $current = ['items' => [], 'expiresAt' => $now + $ttlSeconds];
        }

        if (isset($current['items'][$item])) {
            return new BoundedDistinctResultDTO(count($current['items']), true);
        }

        if (count($current['items']) >= $maxDistinct) {
            return new BoundedDistinctResultDTO(count($current['items']), false);
        }

        $current['items'][$item] = true;
        $this->sets[$key] = $current;

        return new BoundedDistinctResultDTO(count($current['items']), true);
    }

    public function addDistinctBoundedWithSnapshot(
        string $key,
        string $item,
        int $ttlSeconds,
        int $maxDistinct,
    ): BoundedDistinctSnapshotDTO {
        if ($ttlSeconds <= 0 || $maxDistinct <= 0) {
            throw new InvalidArgumentException('Bounded correlation TTL and cap must be positive.');
        }

        $now = $this->clock->now()->getTimestamp();
        $current = $this->sets[$key] ?? null;
        if ($current === null || $current['expiresAt'] <= $now) {
            $current = ['items' => [], 'expiresAt' => $now + $ttlSeconds];
        }

        if (isset($current['items'][$item])) {
            return new BoundedDistinctSnapshotDTO(
                count($current['items']),
                true,
                false,
                array_keys($current['items']),
                $current['expiresAt'],
            );
        }

        if (count($current['items']) >= $maxDistinct) {
            return new BoundedDistinctSnapshotDTO(
                count($current['items']),
                false,
                false,
                array_keys($current['items']),
                $current['expiresAt'],
            );
        }

        $current['items'][$item] = true;
        $this->sets[$key] = $current;

        return new BoundedDistinctSnapshotDTO(
            count($current['items']),
            true,
            true,
            array_keys($current['items']),
            $current['expiresAt'],
        );
    }

    public function incrementWatchFlag(string $key, int $ttlSeconds): int
    {
        $now = $this->clock->now()->getTimestamp();
        $current = $this->flags[$key] ?? null;

        if ($current === null || $current['expiresAt'] <= $now) {
            $current = ['count' => 0, 'expiresAt' => $now + $ttlSeconds];
        }

        $current['count']++;
        $this->flags[$key] = $current;

        return $current['count'];
    }

    public function getWatchFlag(string $key): int
    {
        $current = $this->flags[$key] ?? null;
        $now = $this->clock->now()->getTimestamp();

        if ($current === null || $current['expiresAt'] <= $now) {
            return 0;
        }

        return $current['count'];
    }
}

final class ExampleCircuitBreakerStore implements CircuitBreakerProbeStoreInterface, CircuitBreakerStateCasStoreInterface
{
    /** @var array<string, CircuitBreakerStateDTO> */
    private array $states = [];

    /** @var array<string, int> */
    private array $probeLeases = [];

    public function load(string $policyName): ?CircuitBreakerStateDTO
    {
        return $this->states[$policyName] ?? null;
    }

    public function save(string $policyName, CircuitBreakerStateDTO $state): void
    {
        $this->states[$policyName] = $state;
        $this->versions[$policyName] = ($this->versions[$policyName] ?? 0) + 1;
    }

    /** @var array<string, int> A write counter per policy is the version (DEC-031). */
    private array $versions = [];

    /**
     * The state with an opaque version of what is stored ('' for nothing), so
     * a save can be fenced by it (DEC-031).
     *
     * @return array{0: ?CircuitBreakerStateDTO, 1: string}
     */
    public function loadWithVersion(string $policyName): array
    {
        $state = $this->load($policyName);

        return [$state, $state === null ? '' : (string) ($this->versions[$policyName] ?? 0)];
    }

    /** Save only while the stored version is still the expected one, atomically in a real store. */
    public function saveIfVersion(string $policyName, string $expectedVersion, CircuitBreakerStateDTO $state): bool
    {
        $current = isset($this->states[$policyName]) ? (string) ($this->versions[$policyName] ?? 0) : '';
        if ($current !== $expectedVersion) {
            return false;
        }
        $this->save($policyName, $state);

        return true;
    }

    public function acquireProbeLease(string $policyName, int $now, int $leaseSeconds): bool
    {
        $expiresAt = $this->probeLeases[$policyName] ?? 0;
        if ($expiresAt > $now) {
            return false;
        }

        $this->probeLeases[$policyName] = $now + $leaseSeconds;

        return true;
    }
}

final class ExampleFailureSignalEmitter implements FailureSignalEmitterInterface
{
    public function emit(FailureSignalDTO $signal): void
    {
        // A production host would forward this signal to its observability boundary.
    }
}

$clock = new ExampleDeterministicClock();
$rateLimitStore = new ExampleRateLimitStore($clock);
$correlationStore = new ExampleCorrelationStore($clock);
$signalEmitter = new ExampleFailureSignalEmitter();

$limiter = new RateLimiterBuilder(
    new RateLimiterConfig(
        keySecret: 'example-key-secret',
        fingerprintSecret: 'example-fingerprint-secret',
        environmentScope: 'example',
    ),
    $rateLimitStore,
    $correlationStore,
    new ExampleCircuitBreakerStore(),
    $signalEmitter,
)
    ->withClock($clock)
    ->build();

$context = new RateLimitContextDTO(
    ip: '203.0.113.10',
    ua: 'Mozilla/5.0 Chrome/123',
    accountId: 'account-123',
    clientFingerprint: ['platform' => 'web'],
    headers: ['Accept' => 'application/json'],
);

/**
 * Explicit Host-side diagnostic projection (USAGE_GUIDE.md §Host-Owned Diagnostic Logging):
 * never log raw `json_encode($result)` or opaque `metadata` (`permit` / `postPunishmentReentry`).
 *
 * @return array{decision: string, blockLevel: ?int, retryAfter: ?int, failureMode: string}
 */
$diagnosticSummary = static fn(\Maatify\RateLimiter\DTO\RateLimitResultDTO $r): array => [
    'decision' => $r->decision,
    'blockLevel' => $r->blockLevel,
    'retryAfter' => $r->retryAfter,
    'failureMode' => $r->failureMode,
];

$results = [
    'pre_check' => $limiter->limit($context, RateLimitCommand::checkOnly('login_protection')),
    'first_failure' => $limiter->limit($context, RateLimitCommand::recordFailure('login_protection')),
    'second_failure' => $limiter->limit($context, RateLimitCommand::recordFailure('login_protection')),
    'success' => $limiter->limit($context, RateLimitCommand::recordSuccess('login_protection')),
    'api_heavy_check' => $limiter->limit($context, RateLimitCommand::checkOnly('api_heavy_protection')),
];

foreach ($results as $name => $result) {
    echo $name . ': ' . json_encode($diagnosticSummary($result), JSON_THROW_ON_ERROR) . PHP_EOL;
}

$limiter->limit($context, RateLimitCommand::recordFailure('otp_protection'));
$punishment = $limiter->limit($context, RateLimitCommand::recordFailure('otp_protection'));
$clock->advance(301);
$reentry = $limiter->limit($context, RateLimitCommand::checkOnly('otp_protection'));
$reentryId = $reentry->metadata?->postPunishmentReentry?->id;
if ($reentryId === null) {
    throw new RuntimeException('Expected post-punishment re-entry metadata after the served punishment.');
}

$firstClaim = $limiter->claimPostPunishmentReentry($context, 'otp_protection', $reentryId);
$replayClaim = $limiter->claimPostPunishmentReentry($context, 'otp_protection', $reentryId);
if ($firstClaim !== true || $replayClaim !== false) {
    throw new RuntimeException('Expected one-shot post-punishment claim to return true once and false on replay.');
}

echo 'punishment: ' . json_encode($diagnosticSummary($punishment), JSON_THROW_ON_ERROR) . PHP_EOL;
echo 're_entry_check: ' . json_encode($diagnosticSummary($reentry) + ['hasReentryMetadata' => true], JSON_THROW_ON_ERROR) . PHP_EOL;
echo 'first_claim: ' . json_encode($firstClaim, JSON_THROW_ON_ERROR) . PHP_EOL;
echo 'replay_claim: ' . json_encode($replayClaim, JSON_THROW_ON_ERROR) . PHP_EOL;
