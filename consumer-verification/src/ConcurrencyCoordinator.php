<?php

declare(strict_types=1);

namespace ConsumerVerification;

use RuntimeException;

/**
 * Consumer-owned multi-process coordinator for shared-state concurrency verification.
 *
 * Enforces a two-phase barrier over stdio pipes with bounded monotonic deadlines:
 * 1. Every worker must emit `READY\n` before any worker receives `GO\n`.
 * 2. Every worker must emit `IN_FLIGHT\n` (inside its host-boundary Redis call)
 *    before any worker receives `RELEASE\n`.
 */
final class ConcurrencyCoordinator
{
    private const float READY_TIMEOUT_SECONDS = 30.0;
    private const float IN_FLIGHT_TIMEOUT_SECONDS = 30.0;
    private const float RESULT_TIMEOUT_SECONDS = 30.0;

    /**
     * @param list<array<string, mixed>> $workerSpecs
     * @return array{
     *     overlapVerified: bool,
     *     workers: list<array<string, mixed>>
     * }
     */
    public static function run(
        string $workerScript,
        array $workerSpecs,
        float $readyTimeout = self::READY_TIMEOUT_SECONDS,
        float $inFlightTimeout = self::IN_FLIGHT_TIMEOUT_SECONDS,
        float $resultTimeout = self::RESULT_TIMEOUT_SECONDS,
    ): array {
        if ($workerSpecs === []) {
            throw new RuntimeException('ConcurrencyCoordinator requires at least one worker specification.');
        }

        $workers = [];
        $primaryFailure = null;

        try {
            foreach ($workerSpecs as $index => $spec) {
                $encoded = base64_encode(json_encode($spec, JSON_THROW_ON_ERROR));
                $pipes = [];
                $process = proc_open(
                    [PHP_BINARY, $workerScript, (string) $index, $encoded],
                    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                    $pipes,
                );
                if (! is_resource($process)) {
                    throw new RuntimeException("Unable to spawn concurrency worker {$index}.");
                }
                if (! isset($pipes[0], $pipes[1], $pipes[2]) || ! is_resource($pipes[0]) || ! is_resource($pipes[1]) || ! is_resource($pipes[2])) {
                    proc_terminate($process, 9);
                    proc_close($process);
                    throw new RuntimeException("Concurrency worker {$index} pipes were not created.");
                }
                stream_set_blocking($pipes[1], false);
                stream_set_blocking($pipes[2], false);
                $workers[$index] = [
                    'index' => $index,
                    'process' => $process,
                    'stdin' => $pipes[0],
                    'stdout' => $pipes[1],
                    'stderr' => $pipes[2],
                    'out' => '',
                    'err' => '',
                    'ready' => false,
                    'inFlight' => false,
                    'exited' => false,
                    'exit' => null,
                ];
            }

            // Phase 1: wait for READY\n from every worker.
            $readyStart = hrtime(true);
            while (true) {
                $pending = array_filter($workers, static fn(array $w): bool => ! $w['ready']);
                if ($pending === []) {
                    break;
                }
                self::pump($workers, min(0.1, max(0.0, $readyTimeout - self::elapsed($readyStart))));
                foreach ($workers as $i => &$w) {
                    if (! $w['ready'] && str_starts_with($w['out'], "READY\n")) {
                        $w['ready'] = true;
                        $w['out'] = substr($w['out'], strlen("READY\n"));
                    }
                    if (! $w['ready'] && $w['exited']) {
                        self::pump($workers, 0.05);
                        throw new RuntimeException("Concurrency worker {$i} exited before READY (exit=" . var_export($w['exit'], true) . '): ' . trim($w['err']));
                    }
                }
                unset($w);
                if (self::elapsed($readyStart) >= $readyTimeout) {
                    throw new RuntimeException("Concurrency workers did not become READY within {$readyTimeout}s.");
                }
            }

            // Phase 2: send GO\n to all workers and wait for IN_FLIGHT\n from ALL workers before releasing ANY.
            foreach ($workers as $i => &$w) {
                if (@fwrite($w['stdin'], "GO\n") === false) {
                    throw new RuntimeException("Failed to send GO to concurrency worker {$i}.");
                }
                fflush($w['stdin']);
            }
            unset($w);

            $inFlightStart = hrtime(true);
            while (true) {
                $pending = array_filter($workers, static fn(array $w): bool => ! $w['inFlight']);
                if ($pending === []) {
                    break;
                }
                self::pump($workers, min(0.1, max(0.0, $inFlightTimeout - self::elapsed($inFlightStart))));
                foreach ($workers as $i => &$w) {
                    if (! $w['inFlight'] && str_starts_with($w['out'], "IN_FLIGHT\n")) {
                        $w['inFlight'] = true;
                        $w['out'] = substr($w['out'], strlen("IN_FLIGHT\n"));
                    }
                    if (! $w['inFlight'] && $w['exited']) {
                        self::pump($workers, 0.05);
                        throw new RuntimeException("Missing in-flight overlap: concurrency worker {$i} exited before reaching IN_FLIGHT (exit=" . var_export($w['exit'], true) . '): ' . trim($w['err']));
                    }
                }
                unset($w);
                if (self::elapsed($inFlightStart) >= $inFlightTimeout) {
                    throw new RuntimeException("Missing in-flight overlap: concurrency workers did not all reach IN_FLIGHT within {$inFlightTimeout}s.");
                }
            }

            // Phase 3: release all workers simultaneously now that all are verified in-flight.
            foreach ($workers as $i => &$w) {
                if (@fwrite($w['stdin'], "RELEASE\n") === false) {
                    throw new RuntimeException("Failed to send RELEASE to concurrency worker {$i}.");
                }
                fclose($w['stdin']);
                $w['stdin'] = null;
            }
            unset($w);

            // Phase 4: wait for all workers to exit cleanly and parse JSON outputs.
            $resultStart = hrtime(true);
            while (true) {
                self::pump($workers, min(0.1, max(0.0, $resultTimeout - self::elapsed($resultStart))));
                $alive = array_filter($workers, static fn(array $w): bool => ! $w['exited']);
                if ($alive === []) {
                    self::pump($workers, 0.05);
                    break;
                }
                if (self::elapsed($resultStart) >= $resultTimeout) {
                    throw new RuntimeException("Concurrency workers did not exit within {$resultTimeout}s.");
                }
            }

            $results = [];
            foreach ($workers as $i => $w) {
                if ($w['exit'] !== 0 || trim($w['out']) === '') {
                    throw new RuntimeException("Concurrency worker {$i} failed (exit=" . var_export($w['exit'], true) . '): ' . trim($w['err']));
                }
                $decoded = json_decode(trim($w['out']), true, 32, JSON_THROW_ON_ERROR);
                if (! is_array($decoded)) {
                    throw new RuntimeException("Concurrency worker {$i} returned non-array JSON.");
                }
                $results[] = $decoded;
            }

            return [
                'overlapVerified' => true,
                'workers' => $results,
            ];
        } catch (\Throwable $e) {
            $primaryFailure = $e;
            throw $e;
        } finally {
            $cleanupError = null;
            foreach ($workers as $i => $w) {
                try {
                    if (is_resource($w['stdin'])) {
                        @fclose($w['stdin']);
                    }
                    if (is_resource($w['stdout'])) {
                        @fclose($w['stdout']);
                    }
                    if (is_resource($w['stderr'])) {
                        @fclose($w['stderr']);
                    }
                    if (is_resource($w['process'])) {
                        $status = proc_get_status($w['process']);
                        if ($status['running']) {
                            @proc_terminate($w['process'], 9);
                        }
                        @proc_close($w['process']);
                    }
                } catch (\Throwable $ce) {
                    $cleanupError ??= $ce;
                }
            }
            if ($primaryFailure === null && $cleanupError !== null) {
                throw new RuntimeException('Concurrency worker cleanup failed: ' . $cleanupError->getMessage(), 0, $cleanupError);
            }
        }
    }

    /**
     * @param array<int, array<string, mixed>> $workers
     */
    private static function pump(array &$workers, float $timeoutSeconds): void
    {
        $read = [];
        foreach ($workers as $w) {
            if (is_resource($w['stdout']) && ! feof($w['stdout'])) {
                $read[] = $w['stdout'];
            }
            if (is_resource($w['stderr']) && ! feof($w['stderr'])) {
                $read[] = $w['stderr'];
            }
        }
        if ($read !== []) {
            $write = null;
            $except = null;
            $sec = (int) floor(max(0.0, $timeoutSeconds));
            $usec = (int) (($timeoutSeconds - $sec) * 1_000_000);
            @stream_select($read, $write, $except, $sec, max(0, $usec));
        }

        foreach ($workers as &$w) {
            if (is_resource($w['stdout'])) {
                $chunk = @fread($w['stdout'], 65536);
                if (is_string($chunk) && $chunk !== '') {
                    $w['out'] .= $chunk;
                }
            }
            if (is_resource($w['stderr'])) {
                $chunk = @fread($w['stderr'], 65536);
                if (is_string($chunk) && $chunk !== '') {
                    $w['err'] .= $chunk;
                }
            }
            if (! $w['exited'] && is_resource($w['process'])) {
                $status = proc_get_status($w['process']);
                if (! $status['running']) {
                    $w['exited'] = true;
                    $w['exit'] = $status['exitcode'];
                }
            }
        }
        unset($w);
    }

    private static function elapsed(int $startNs): float
    {
        return (hrtime(true) - $startNs) / 1_000_000_000.0;
    }
}
