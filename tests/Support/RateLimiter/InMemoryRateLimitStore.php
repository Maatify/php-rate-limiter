<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Tests\Support\RateLimiter;

use Maatify\RateLimiter\Repository\CallerTimeDecimalMillisecondsPunishmentLifecycleStoreInterface;
use Maatify\RateLimiter\Repository\CallerTimeMilliseconds;
use Maatify\RateLimiter\DTO\DecayPauseStateDTO;
use Maatify\RateLimiter\DTO\HardBlockCycleResultDTO;
use Maatify\RateLimiter\Repository\BudgetSeedStoreInterface;
use Maatify\RateLimiter\Repository\PunishmentLifecycleStoreInterface;
use Maatify\RateLimiter\DTO\GenerationBoundScoreMutationDTO;
use Maatify\RateLimiter\DTO\GenerationBoundScoreStateDTO;
use Maatify\RateLimiter\DTO\PostPunishmentReentryStateDTO;
use Maatify\RateLimiter\DTO\PunishmentLifecycleTransitionDTO;
use Maatify\RateLimiter\DTO\BlockStateDTO;
use Maatify\RateLimiter\DTO\BudgetStateDTO;
use Maatify\RateLimiter\DTO\RateLimitStateDTO;
use Maatify\RateLimiter\Exception\BackendFailureException;
use Maatify\RateLimiter\Exception\RateLimiterException;
use Maatify\SharedCommon\Contracts\ClockInterface;
use Maatify\RateLimiter\Repository\CallerTimeBudgetSeedStoreInterface;
use Maatify\RateLimiter\Repository\CallerTimePunishmentLifecycleStoreInterface;
use Maatify\RateLimiter\Repository\CallerTimeSnapshotFencedScoreStoreInterface;
use Maatify\RateLimiter\Repository\CallerTimeScoreReplaceStoreInterface;
use Maatify\RateLimiter\Repository\CallerTimeOperationalReadOnlyStoreInterface;

class InMemoryRateLimitStore implements \Maatify\RateLimiter\Repository\E1KeyspaceStoreInterface, BudgetSeedStoreInterface, PunishmentLifecycleStoreInterface, CallerTimeBudgetSeedStoreInterface, CallerTimePunishmentLifecycleStoreInterface, CallerTimeDecimalMillisecondsPunishmentLifecycleStoreInterface, CallerTimeSnapshotFencedScoreStoreInterface, CallerTimeScoreReplaceStoreInterface, CallerTimeOperationalReadOnlyStoreInterface
{
    use \Maatify\RateLimiter\Tests\Support\E1View;
    public bool $available = true;
    private const PAUSE_HISTORY_RETENTION_SECONDS = 86400;

    /** @var array<string, array{value: int, updatedAt: int, expiresAt: int}> */
    private array $data = [];

    /** @var array<string, array{level: int, expiresAt: int}> */
    private array $blocks = [];

    /** @var array<string, array{cycles: list<int>, pauses: list<array{startedAt: int, until: int}>}> */
    private array $hardBlockCycles = [];

    /** @var array<string, array{count: int, epochStart: int, epochDuration: int}> */
    private array $budgets = [];

    private int $writes = 0;

    /** @var array<string, array{generation: int, lifecycle: ?PostPunishmentReentryStateDTO}> */
    private array $generation = [];

    /** @var array<string, string> */
    private array $claimMarkers = [];

    /**
     * The caller's time held by a caller-time call, per store instance. It is
     * static (a WeakMap) so it is not part of the store's serialized state.
     *
     * @var \WeakMap<self, int>|null
     */
    private static ?\WeakMap $callerTimes = null;

    public function __construct(private readonly ClockInterface $clock) {}

    protected function initializeAccountView(object $view): void
    {
        if ($view instanceof self) {
            $view->writes = & $this->writes;
        }
    }

    public function increment(string $key, int $ttlSeconds, int $amount = 1): int
    {
        $this->assertAvailable();
        $this->writes++;
        $now = $this->currentTime();

        if (!isset($this->data[$key]) || $this->data[$key]['expiresAt'] < $now) {
            $this->data[$key] = [
                'value' => $amount,
                'updatedAt' => $now,
                'expiresAt' => $now + $ttlSeconds,
            ];
            return $amount;
        }

        $this->data[$key]['value'] += $amount;
        $this->data[$key]['updatedAt'] = $now;
        return $this->data[$key]['value'];
    }

    /** #185 F-185-08 (DEC-030): the snapshot-fenced score write. */
    public function incrementIfSnapshot(string $key, int $ttlSeconds, ?int $expectedValue, ?int $expectedUpdatedAt, int $newValue): ?int
    {
        $current = $this->get($key);
        if ($expectedValue === null
            ? $current !== null
            : ($current === null || $current->value !== $expectedValue || $current->updatedAt !== $expectedUpdatedAt)) {
            return null;
        }
        $this->writes++;
        $now = $this->currentTime();
        if ($current === null) {
            $this->data[$key] = ['value' => $newValue, 'updatedAt' => $now, 'expiresAt' => $now + $ttlSeconds];

            return $newValue;
        }
        $this->data[$key] = ['value' => $newValue, 'updatedAt' => $now, 'expiresAt' => $this->data[$key]['expiresAt']];

        return $newValue;
    }

    /** #185 F-185-17 (DEC-031): write a score and return the one it replaced. */
    public function replaceScore(string $key, int $value, int $ttlSeconds): ?RateLimitStateDTO
    {
        $previous = $this->get($key);
        $this->set($key, $value, $ttlSeconds);

        return $previous;
    }

    public function replaceScoreAt(string $key, int $value, int $ttlSeconds, int $now): ?RateLimitStateDTO
    {
        return $this->atCallerTime($now, fn(): ?RateLimitStateDTO => $this->replaceScore($key, $value, $ttlSeconds));
    }

    public function incrementIfSnapshotAt(string $key, int $ttlSeconds, ?int $expectedValue, ?int $expectedUpdatedAt, int $newValue, int $now): ?int
    {
        return $this->atCallerTime($now, fn(): ?int => $this->incrementIfSnapshot($key, $ttlSeconds, $expectedValue, $expectedUpdatedAt, $newValue));
    }

    public function get(string $key): ?RateLimitStateDTO
    {
        $this->assertAvailable();
        $now = $this->currentTime();
        if (!isset($this->data[$key]) || $this->data[$key]['expiresAt'] < $now) {
            return null;
        }

        return new RateLimitStateDTO(
            $this->data[$key]['value'],
            $this->data[$key]['updatedAt'],
        );
    }

    public function expiresAt(string $key): ?int
    {
        return $this->data[$key]['expiresAt'] ?? null;
    }

    public function set(string $key, int $value, int $ttlSeconds): void
    {
        $this->assertAvailable();
        $this->writes++;
        $now = $this->currentTime();
        $this->data[$key] = [
            'value' => $value,
            'updatedAt' => $now,
            'expiresAt' => $now + $ttlSeconds,
        ];
    }

    public function block(string $key, int $level, int $durationSeconds): void
    {
        $this->assertAvailable();
        $this->writes++;
        $now = $this->currentTime();
        $this->blocks[$key] = [
            'level' => $level,
            'expiresAt' => $now + $durationSeconds,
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
        if ($level < 2 || $durationSeconds <= 0 || $cycleWindowSeconds <= 0 || $cycleThreshold <= 0
            || $pauseSeconds <= 0 || $pauseHistoryRetentionSeconds <= 0) {
            throw new \InvalidArgumentException('Hard-block cycle parameters must be positive and use level 2 or higher.');
        }

        $previousKey = $previousKey === $currentKey ? null : $previousKey;
        $state = $this->mergeHardBlockCycleStates(
            $this->hardBlockCycles[$currentKey] ?? null,
            $previousKey !== null ? ($this->hardBlockCycles[$previousKey] ?? null) : null,
            $now,
            $cycleWindowSeconds,
            $pauseHistoryRetentionSeconds,
        );

        $hadActiveHardBlock = $this->hasActiveHardBlock($currentKey, $previousKey, $now);
        $this->writes++;
        $this->blocks[$currentKey] = [
            'level' => $level,
            'expiresAt' => $now + $durationSeconds,
        ];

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

        return new HardBlockCycleResultDTO(
            $newCycle,
            count($state['cycles']),
            $pauseActivated,
            $pauseUntil,
        );
    }

    public function readGenerationBoundScoreState(string $currentKey, ?string $previousKey): ?GenerationBoundScoreStateDTO
    {
        $now = $this->currentTime();
        $source = isset($this->data[$currentKey]) && $this->data[$currentKey]['expiresAt'] > $now
            ? GenerationBoundScoreStateDTO::SOURCE_CURRENT : GenerationBoundScoreStateDTO::SOURCE_PREVIOUS;
        $key = $source === GenerationBoundScoreStateDTO::SOURCE_CURRENT ? $currentKey : $previousKey;
        if ($key === null || ! isset($this->data[$key]) || $this->data[$key]['expiresAt'] <= $now) {
            return null;
        }
        $generation = $this->generation[$key]['generation'] ?? null;
        $activeBlock = $this->checkBlock($currentKey);
        if ($activeBlock === null && $previousKey !== null) {
            $activeBlock = $this->checkBlock($previousKey);
        }
        $lifecycle = $activeBlock === null && $generation !== null ? $this->generation[$key]['lifecycle'] : null;
        return new GenerationBoundScoreStateDTO($source, $this->data[$key]['value'], $this->data[$key]['updatedAt'], $this->data[$key]['expiresAt'], $generation, $lifecycle);
    }

    public function mutateGenerationBoundScore(string $currentKey, ?string $previousKey, ?GenerationBoundScoreStateDTO $expectedState, int $ttlSeconds, int $newValue): GenerationBoundScoreMutationDTO
    {
        $observed = $this->readGenerationBoundScoreState($currentKey, $previousKey);
        if ($expectedState === null && $observed !== null) {
            return new GenerationBoundScoreMutationDTO(false, null);
        }
        if ($expectedState !== null && ($observed === null || $observed->source !== $expectedState->source || $observed->generation !== $expectedState->generation || $observed->value !== $expectedState->value || $observed->updatedAt !== $expectedState->updatedAt || $observed->expiresAt !== $expectedState->expiresAt)) {
            return new GenerationBoundScoreMutationDTO(false, null);
        }
        $now = $this->currentTime();
        $generation = $observed === null ? 1 : ($observed->generation ?? 0) + 1;
        $expires = $observed === null ? $now + $ttlSeconds : $observed->expiresAt;
        $this->data[$currentKey] = ['value' => $newValue, 'updatedAt' => $now, 'expiresAt' => $expires];
        $this->generation[$currentKey] = ['generation' => $generation, 'lifecycle' => null];
        unset($this->claimMarkers[$currentKey]);
        return new GenerationBoundScoreMutationDTO(true, new GenerationBoundScoreStateDTO(GenerationBoundScoreStateDTO::SOURCE_CURRENT, $newValue, $now, $expires, $generation));
    }

    public function blockWithPunishmentLifecycleTracking(string $currentKey, ?string $previousKey, int $expectedGeneration, string $proposedLifecycleId, int $level, int $durationSeconds, int $cycleWindowSeconds, int $cycleThreshold, int $pauseSeconds, int $pauseHistoryRetentionSeconds): PunishmentLifecycleTransitionDTO
    {
        $this->validatePunishmentLifecycleParameters($expectedGeneration, $level, $durationSeconds, $cycleWindowSeconds, $cycleThreshold, $pauseSeconds, $pauseHistoryRetentionSeconds);
        $state = $this->readGenerationBoundScoreState($currentKey, $previousKey);
        if ($state === null || $state->source !== GenerationBoundScoreStateDTO::SOURCE_CURRENT || $state->generation !== $expectedGeneration) {
            // No Current generated score is a publishable source: an absent
            // source, a stale Current, or a structurally valid but merely
            // historical Previous are all ordinary optimistic conflicts.
            return new PunishmentLifecycleTransitionDTO(false, null, null, null);
        }
        $cycle = $this->blockWithCycleTracking($currentKey, $previousKey, $level, $durationSeconds, $this->currentTime(), $cycleWindowSeconds, $cycleThreshold, $pauseSeconds, $pauseHistoryRetentionSeconds);
        $now = $this->currentTime();
        $existingLifecycle = $this->generation[$currentKey]['lifecycle'] ?? null;
        if ($existingLifecycle !== null && $existingLifecycle->validUntil === $state->expiresAt) {
            // Same generation, same authoritative expiry: preserve the
            // already-published identity instead of adopting a new one.
            $id = $existingLifecycle->id;
        } else {
            $id = preg_match('/\A[a-f0-9]{32}\z/D', $proposedLifecycleId) === 1 ? $proposedLifecycleId : bin2hex(random_bytes(16));
        }
        $lifecycle = new PostPunishmentReentryStateDTO($id, $state->expiresAt);
        $this->generation[$currentKey]['lifecycle'] = $lifecycle;
        return new PunishmentLifecycleTransitionDTO(true, $cycle, new BlockStateDTO($level, $now + $durationSeconds), $lifecycle);
    }

    private function validatePunishmentLifecycleParameters(int $expectedGeneration, int $level, int $durationSeconds, int $cycleWindowSeconds, int $cycleThreshold, int $pauseSeconds, int $pauseHistoryRetentionSeconds): void
    {
        if ($expectedGeneration <= 0 || $level < 2 || $durationSeconds <= 0 || $cycleWindowSeconds <= 0 || $cycleThreshold <= 0 || $pauseSeconds <= 0 || $pauseHistoryRetentionSeconds <= 0) {
            throw new \InvalidArgumentException('Invalid lifecycle publication parameters.');
        }
    }

    public function claimPostPunishmentReentry(string $currentKey, ?string $previousKey, string $lifecycleId): bool
    {
        $currentBlock = $this->checkBlock($currentKey);
        $previousBlock = $previousKey === null ? null : $this->checkBlock($previousKey);
        if (($currentBlock === null ? 0 : $currentBlock->expiresAt) > $this->currentTime()
            || ($previousBlock !== null && $previousBlock->expiresAt > $this->currentTime())) {
            return false;
        }
        $state = $this->readGenerationBoundScoreState($currentKey, $previousKey);
        if ($state?->postPunishmentReentry?->id !== $lifecycleId || $state->postPunishmentReentry->validUntil <= $this->currentTime()) {
            return false;
        }
        if (
            $state->source === GenerationBoundScoreStateDTO::SOURCE_PREVIOUS
            && $previousKey !== null
            && $previousKey !== $currentKey
            && ($this->claimMarkers[$previousKey] ?? null) === $lifecycleId
        ) {
            return false;
        }
        if (isset($this->claimMarkers[$currentKey])) {
            return false;
        }
        $this->claimMarkers[$currentKey] = $lifecycleId;
        return true;
    }

    public function readDecayPauseState(
        string $currentKey,
        ?string $previousKey,
        int $fromTimestamp,
        int $now,
    ): DecayPauseStateDTO {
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

        $elapsedPausedSeconds = 0;
        $mergedStart = null;
        $mergedEnd = null;
        foreach ($intervals as [$start, $end]) {
            if ($mergedStart === null) {
                $mergedStart = $start;
                $mergedEnd = $end;
                continue;
            }
            if ($start <= $mergedEnd) {
                $mergedEnd = max($mergedEnd, $end);
                continue;
            }
            $elapsedPausedSeconds += $mergedEnd - $mergedStart;
            $mergedStart = $start;
            $mergedEnd = $end;
        }
        if ($mergedStart !== null) {
            $elapsedPausedSeconds += $mergedEnd - $mergedStart;
        }

        return new DecayPauseStateDTO(
            $elapsedPausedSeconds,
            $activePauseUntil,
        );
    }

    public function checkBlock(string $key): ?BlockStateDTO
    {
        $this->assertAvailable();
        $now = $this->currentTime();
        if (!isset($this->blocks[$key]) || $this->blocks[$key]['expiresAt'] <= $now) {
            return null;
        }

        return new BlockStateDTO(
            $this->blocks[$key]['level'],
            $this->blocks[$key]['expiresAt'],
        );
    }

    public function getBudget(string $key): ?BudgetStateDTO
    {
        $this->assertAvailable();
        $now = $this->currentTime();
        if (!isset($this->budgets[$key])) {
            return null;
        }

        $epochStart = $this->budgets[$key]['epochStart'];
        $epochDuration = $this->budgets[$key]['epochDuration'];

        if ($now >= $epochStart + $epochDuration) {
            return null;
        }

        return new BudgetStateDTO(
            $this->budgets[$key]['count'],
            $this->budgets[$key]['epochStart'],
        );
    }

    public function incrementBudget(string $key, int $epochDurationSeconds, int $amount = 1): BudgetStateDTO
    {
        $this->assertAvailable();
        if ($amount < 1) {
            throw new RateLimiterException('Budget amount must be positive.');
        }
        $now = $this->currentTime();

        if (!isset($this->budgets[$key]) || $now >= $this->budgets[$key]['epochStart'] + $this->budgets[$key]['epochDuration']) {
            $next = [
                'count' => $amount,
                'epochStart' => $now,
                'epochDuration' => $epochDurationSeconds,
            ];
        } else {
            if ($amount > PHP_INT_MAX - $this->budgets[$key]['count']) {
                throw new RateLimiterException('Budget count overflow.');
            }
            $next = $this->budgets[$key];
            $next['count'] += $amount;
        }

        $this->writes++;
        $this->budgets[$key] = $next;

        return new BudgetStateDTO(
            $next['count'],
            $next['epochStart'],
        );
    }

    public function incrementBudgetWithSeed(
        string $key,
        int $epochDurationSeconds,
        BudgetStateDTO $seed,
        int $amount = 1,
    ): BudgetStateDTO {
        if ($amount < 1) {
            throw new RateLimiterException('Budget amount must be positive.');
        }
        $now = $this->currentTime();
        $current = $this->budgets[$key] ?? null;

        if ($current !== null && $now < $current['epochStart'] + $current['epochDuration']) {
            if ($amount > PHP_INT_MAX - $current['count']) {
                throw new RateLimiterException('Budget count overflow.');
            }
            $current['count'] += $amount;
        } elseif ($now < $seed->epochStart + $epochDurationSeconds) {
            if ($seed->count < 0) {
                throw new RateLimiterException('Malformed budget seed count.');
            }
            if ($amount > PHP_INT_MAX - $seed->count) {
                throw new RateLimiterException('Seeded budget count overflow.');
            }
            $current = [
                'count' => $seed->count + $amount,
                'epochStart' => $seed->epochStart,
                'epochDuration' => $epochDurationSeconds,
            ];
        } else {
            $current = [
                'count' => $amount,
                'epochStart' => $now,
                'epochDuration' => $epochDurationSeconds,
            ];
        }

        $this->writes++;
        $this->budgets[$key] = $current;

        return new BudgetStateDTO(
            $current['count'],
            $current['epochStart'],
        );
    }

    public function isHealthy(): bool
    {
        return $this->available;
    }

    public function writeCount(): int
    {
        return $this->writes;
    }

    private function assertAvailable(): void
    {
        if (! $this->available) {
            throw new BackendFailureException('Rate-limit store unavailable');
        }
    }

    private function hasActiveHardBlock(string $currentKey, ?string $previousKey, int $now): bool
    {
        foreach (array_unique(array_filter([$currentKey, $previousKey])) as $key) {
            $block = $this->blocks[$key] ?? null;
            if ($block !== null && $block['level'] >= 2 && $block['expiresAt'] > $now) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<array{startedAt: int, until: int}> $pauses
     */
    private function activePauseUntil(array $pauses, int $now): int
    {
        $activePauseUntil = 0;
        foreach ($pauses as $pause) {
            if ($pause['until'] > $now) {
                $activePauseUntil = max($activePauseUntil, $pause['until']);
            }
        }

        return $activePauseUntil;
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

    public function incrementAt(string $key, int $ttlSeconds, int $amount, int $now): int
    {
        return $this->atCallerTime($now, fn(): int => $this->increment($key, $ttlSeconds, $amount));
    }

    public function setAt(string $key, int $value, int $ttlSeconds, int $now): void
    {
        $this->atCallerTime($now, function () use ($key, $value, $ttlSeconds): void {
            $this->set($key, $value, $ttlSeconds);
        });
    }

    public function blockAt(string $key, int $level, int $durationSeconds, int $now): void
    {
        $this->atCallerTime($now, function () use ($key, $level, $durationSeconds): void {
            $this->block($key, $level, $durationSeconds);
        });
    }

    public function checkBlockAt(string $key, int $now): ?BlockStateDTO
    {
        return $this->atCallerTime($now, fn(): ?BlockStateDTO => $this->checkBlock($key));
    }

    public function getBudgetAt(string $key, int $now): ?BudgetStateDTO
    {
        return $this->atCallerTime($now, fn(): ?BudgetStateDTO => $this->getBudget($key));
    }

    /** #185 F-185-26 (DEC-032): this store never deletes on read, so the read-only reads are its reads. */
    public function peekBlock(string $key): ?BlockStateDTO
    {
        return $this->checkBlock($key);
    }

    public function peekBudget(string $key): ?BudgetStateDTO
    {
        return $this->getBudget($key);
    }

    public function peekBlockAt(string $key, int $now): ?BlockStateDTO
    {
        return $this->atCallerTime($now, fn(): ?BlockStateDTO => $this->peekBlock($key));
    }

    public function peekBudgetAt(string $key, int $now): ?BudgetStateDTO
    {
        return $this->atCallerTime($now, fn(): ?BudgetStateDTO => $this->peekBudget($key));
    }

    public function incrementBudgetAt(string $key, int $epochDurationSeconds, int $amount, int $now): BudgetStateDTO
    {
        return $this->atCallerTime($now, fn(): BudgetStateDTO => $this->incrementBudget($key, $epochDurationSeconds, $amount));
    }

    public function incrementBudgetWithSeedAt(string $key, int $epochDurationSeconds, BudgetStateDTO $seed, int $amount, int $now): BudgetStateDTO
    {
        return $this->atCallerTime($now, fn(): BudgetStateDTO => $this->incrementBudgetWithSeed($key, $epochDurationSeconds, $seed, $amount));
    }

    public function readGenerationBoundScoreStateAt(string $currentKey, ?string $previousKey, int $nowMilliseconds): ?GenerationBoundScoreStateDTO
    {
        return $this->atCallerTime(intdiv($nowMilliseconds, 1000), fn(): ?GenerationBoundScoreStateDTO => $this->readGenerationBoundScoreState($currentKey, $previousKey));
    }

    public function mutateGenerationBoundScoreAt(string $currentKey, ?string $previousKey, ?GenerationBoundScoreStateDTO $expectedState, int $ttlSeconds, int $newValue, int $nowMilliseconds): GenerationBoundScoreMutationDTO
    {
        return $this->atCallerTime(intdiv($nowMilliseconds, 1000), fn(): GenerationBoundScoreMutationDTO => $this->mutateGenerationBoundScore($currentKey, $previousKey, $expectedState, $ttlSeconds, $newValue));
    }

    public function blockWithPunishmentLifecycleTrackingAt(string $currentKey, ?string $previousKey, int $expectedGeneration, string $proposedLifecycleId, int $level, int $durationSeconds, int $cycleWindowSeconds, int $cycleThreshold, int $pauseSeconds, int $pauseHistoryRetentionSeconds, int $now): PunishmentLifecycleTransitionDTO
    {
        return $this->atCallerTime($now, fn(): PunishmentLifecycleTransitionDTO => $this->blockWithPunishmentLifecycleTracking($currentKey, $previousKey, $expectedGeneration, $proposedLifecycleId, $level, $durationSeconds, $cycleWindowSeconds, $cycleThreshold, $pauseSeconds, $pauseHistoryRetentionSeconds));
    }

    public function claimPostPunishmentReentryAt(string $currentKey, ?string $previousKey, string $lifecycleId, int $nowMilliseconds): bool
    {
        return $this->atCallerTime(intdiv($nowMilliseconds, 1000), fn(): bool => $this->claimPostPunishmentReentry($currentKey, $previousKey, $lifecycleId));
    }

    public function readGenerationBoundScoreStateAtMilliseconds(string $currentKey, ?string $previousKey, string $nowMilliseconds): ?GenerationBoundScoreStateDTO
    {
        return $this->atCallerTime((int) CallerTimeMilliseconds::seconds(CallerTimeMilliseconds::validate($nowMilliseconds)), fn(): ?GenerationBoundScoreStateDTO => $this->readGenerationBoundScoreState($currentKey, $previousKey));
    }

    public function mutateGenerationBoundScoreAtMilliseconds(string $currentKey, ?string $previousKey, ?GenerationBoundScoreStateDTO $expectedState, int $ttlSeconds, int $newValue, string $nowMilliseconds): GenerationBoundScoreMutationDTO
    {
        return $this->atCallerTime((int) CallerTimeMilliseconds::seconds(CallerTimeMilliseconds::validate($nowMilliseconds)), fn(): GenerationBoundScoreMutationDTO => $this->mutateGenerationBoundScore($currentKey, $previousKey, $expectedState, $ttlSeconds, $newValue));
    }

    public function claimPostPunishmentReentryAtMilliseconds(string $currentKey, ?string $previousKey, string $lifecycleId, string $nowMilliseconds): bool
    {
        return $this->atCallerTime((int) CallerTimeMilliseconds::seconds(CallerTimeMilliseconds::validate($nowMilliseconds)), fn(): bool => $this->claimPostPunishmentReentry($currentKey, $previousKey, $lifecycleId));
    }

    /**
     * #153 phase 2: run an existing method with the caller's time held, so a
     * caller-time call and its existing counterpart share one implementation
     * (and every subclass override). Outside it, the injected clock applies.
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    private function atCallerTime(int $now, callable $operation): mixed
    {
        $callerTimes = self::callerTimes();
        $previous = $callerTimes[$this] ?? null;
        $callerTimes[$this] = $now;
        try {
            return $operation();
        } finally {
            if ($previous === null) {
                unset($callerTimes[$this]);
            } else {
                $callerTimes[$this] = $previous;
            }
        }
    }

    /** @return \WeakMap<self, int> */
    private static function callerTimes(): \WeakMap
    {
        if (self::$callerTimes === null) {
            /** @var \WeakMap<self, int> $callerTimes */
            $callerTimes = new \WeakMap();
            self::$callerTimes = $callerTimes;
        }

        return self::$callerTimes;
    }

    private function currentTime(): int
    {
        return self::callerTimes()[$this] ?? $this->clock->now()->getTimestamp();
    }
}
