<?php

declare(strict_types=1);

namespace ConsumerVerification;

use Closure;
use JsonException;
use Throwable;

/**
 * Consumer-owned multi-process coordinator for shared-state concurrency verification (G5-F05).
 *
 * Enforces a two-phase barrier over stdio pipes with bounded monotonic deadlines:
 * 1. Every worker must emit exactly `READY\n` before any worker receives `GO\n`.
 * 2. Every worker must emit exactly `IN_FLIGHT\n` (inside its first public
 *    RedisCommandExecutorInterface call) before any worker receives `RELEASE\n`.
 *
 * Output other than the expected token before RELEASE, an exit before IN_FLIGHT, a
 * timeout, an I/O error, a nonzero exit, stderr output, or a result that is not one
 * well-formed line for that worker fails with a classified ConcurrencyVerificationException.
 * On every path each spawned process is terminated if still running and reaped within a
 * bounded wait, and each pipe is closed; every cleanup step runs independently and its
 * result is checked. A cleanup failure alone never returns success, an earlier failure
 * stays primary with the cleanup diagnostics attached, and a child the OS did not let us
 * reap in time is handed back instead of blocking on it.
 */
final class ConcurrencyCoordinator
{
    public const string PROTOCOL = 'f05-worker/2';

    private const float READY_TIMEOUT_SECONDS = 30.0;
    private const float IN_FLIGHT_TIMEOUT_SECONDS = 30.0;
    private const float RESULT_TIMEOUT_SECONDS = 30.0;
    private const float WRITE_TIMEOUT_SECONDS = 5.0;
    private const float REAP_TIMEOUT_SECONDS = 5.0;
    private const int MAX_STREAM_BYTES = 65536;

    /** Required worker result fields and their types; no other field is accepted. */
    private const array RESULT_FIELDS = [
        'protocol' => 'string',
        'workerIndex' => 'int',
        'pid' => 'int',
        'inFlightSignaled' => 'bool',
        'decision' => 'string',
        'blockLevel' => 'int',
        'failureMode' => 'string',
        'cause' => '?string',
        'scope' => '?string',
        'failureSignals' => 'int',
    ];

    /**
     * @param list<array<string, mixed>> $workerSpecs
     * @param array{fclose?: Closure, proc_terminate?: Closure, proc_close?: Closure} $processOperations
     *     Consumer-owned seam for the cleanup detector controls only; normal callers
     *     pass nothing and get the real PHP functions.
     * @param float $reapTimeout Bound on waiting for a terminated child to exit. A child still
     *     running after it is not reaped with a blocking proc_close(); its handle is returned in
     *     ConcurrencyVerificationException::$unreapedProcesses and the run fails closed.
     * @return array{
     *     overlapVerified: true,
     *     protocol: string,
     *     workers: list<array<string, mixed>>,
     *     evidence: list<array<string, mixed>>
     * }
     */
    public static function run(
        string $workerScript,
        array $workerSpecs,
        float $readyTimeout = self::READY_TIMEOUT_SECONDS,
        float $inFlightTimeout = self::IN_FLIGHT_TIMEOUT_SECONDS,
        float $resultTimeout = self::RESULT_TIMEOUT_SECONDS,
        array $processOperations = [],
        float $reapTimeout = self::REAP_TIMEOUT_SECONDS,
    ): array {
        if ($workerSpecs === [] || ! array_is_list($workerSpecs)) {
            throw new ConcurrencyVerificationException(ConcurrencyVerificationException::INTERNAL, 'ConcurrencyCoordinator requires a non-empty list of worker specifications.');
        }

        $ops = [
            'fclose' => $processOperations['fclose'] ?? static fn($stream): bool => fclose($stream),
            'proc_terminate' => $processOperations['proc_terminate'] ?? static fn($process, int $signal): bool => proc_terminate($process, $signal),
            'proc_close' => $processOperations['proc_close'] ?? static fn($process): int => proc_close($process),
        ];

        $origin = hrtime(true);
        $workers = [];
        $primary = null;
        $results = [];

        try {
            foreach ($workerSpecs as $index => $spec) {
                self::spawn($workers, $index, $workerScript, $spec, $origin);
            }

            self::awaitToken($workers, "READY\n", 'ready', $readyTimeout, $origin);
            foreach (array_keys($workers) as $i) {
                self::writeAll($workers[$i], "GO\n");
                $workers[$i]['events']['goSentMs'] = self::offsetMs($origin);
            }

            self::awaitToken($workers, "IN_FLIGHT\n", 'inFlight', $inFlightTimeout, $origin);
            foreach (array_keys($workers) as $i) {
                self::writeAll($workers[$i], "RELEASE\n");
                $workers[$i]['events']['releaseSentMs'] = self::offsetMs($origin);
                // The handle stays registered until it is actually closed, so cleanup can retry it.
                if (($ops['fclose'])($workers[$i]['stdin']) !== true) {
                    throw new ConcurrencyVerificationException(ConcurrencyVerificationException::IO_FAILURE, "Closing stdin of concurrency worker {$i} failed.", $i);
                }
                $workers[$i]['stdin'] = null;
            }

            $resultStart = hrtime(true);
            while (array_filter($workers, static fn(array $w): bool => ! $w['exited']) !== []) {
                if (self::elapsed($resultStart) >= $resultTimeout) {
                    $alive = implode(',', array_keys(array_filter($workers, static fn(array $w): bool => ! $w['exited'])));
                    throw new ConcurrencyVerificationException(ConcurrencyVerificationException::TIMEOUT, "Concurrency workers [{$alive}] did not exit within {$resultTimeout}s after RELEASE.");
                }
                self::pump($workers, min(0.1, max(0.0, $resultTimeout - self::elapsed($resultStart))), $origin);
            }
            self::drain($workers, $origin);

            foreach ($workers as $w) {
                $results[] = self::validateResult($w);
            }
        } catch (Throwable $failure) {
            $primary = $failure instanceof ConcurrencyVerificationException
                ? $failure
                : new ConcurrencyVerificationException(ConcurrencyVerificationException::INTERNAL, get_class($failure) . ': ' . $failure->getMessage(), previous: $failure);
        }

        [$diagnostics, $unreaped] = self::cleanup($workers, $ops, $reapTimeout);
        $cleanupEvidence = array_values(array_map(static fn(array $w): array => ['index' => $w['index'], 'pid' => $w['pid']] + $w['cleanup'], $workers));

        if ($primary !== null) {
            throw $primary->withCleanup($diagnostics, $cleanupEvidence, $unreaped);
        }
        if ($diagnostics !== []) {
            throw new ConcurrencyVerificationException(ConcurrencyVerificationException::CLEANUP_FAILURE, implode('; ', $diagnostics), cleanupDiagnostics: $diagnostics, cleanupEvidence: $cleanupEvidence, unreapedProcesses: $unreaped);
        }

        return [
            'overlapVerified' => true,
            'protocol' => self::PROTOCOL,
            'workers' => $results,
            'evidence' => array_values(array_map(static fn(array $w): array => [
                'index' => $w['index'],
                'pid' => $w['pid'],
                'events' => $w['events'],
                'exit' => $w['exit'],
                'cleanup' => $w['cleanup'],
            ], $workers)),
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $workers
     * @param array<string, mixed> $spec
     */
    private static function spawn(array &$workers, int $index, string $workerScript, array $spec, int $origin): void
    {
        $encoded = base64_encode(json_encode($spec, JSON_THROW_ON_ERROR));
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, $workerScript, (string) $index, $encoded],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        // Register before checking, so whatever was acquired is cleaned up when a check below fails.
        $workers[$index] = [
            'index' => $index,
            'process' => is_resource($process) ? $process : null,
            'pid' => null,
            'stdin' => isset($pipes[0]) && is_resource($pipes[0]) ? $pipes[0] : null,
            'stdout' => isset($pipes[1]) && is_resource($pipes[1]) ? $pipes[1] : null,
            'stderr' => isset($pipes[2]) && is_resource($pipes[2]) ? $pipes[2] : null,
            'stdoutEof' => false,
            'stderrEof' => false,
            'out' => '',
            'err' => '',
            'ready' => false,
            'inFlight' => false,
            'exited' => false,
            'exit' => null,
            'signaled' => false,
            'events' => ['spawnedMs' => self::offsetMs($origin)],
            'cleanup' => null,
        ];
        if (! is_resource($process)) {
            throw new ConcurrencyVerificationException(ConcurrencyVerificationException::SPAWN_FAILURE, "Unable to spawn concurrency worker {$index}.", $index);
        }
        if ($workers[$index]['stdin'] === null || $workers[$index]['stdout'] === null || $workers[$index]['stderr'] === null) {
            throw new ConcurrencyVerificationException(ConcurrencyVerificationException::SPAWN_FAILURE, "Concurrency worker {$index} pipes were not created.", $index);
        }
        $workers[$index]['pid'] = proc_get_status($process)['pid'];
        if (! stream_set_blocking($workers[$index]['stdout'], false) || ! stream_set_blocking($workers[$index]['stderr'], false)) {
            throw new ConcurrencyVerificationException(ConcurrencyVerificationException::IO_FAILURE, "Unable to make concurrency worker {$index} output non-blocking.", $index);
        }
    }

    /**
     * Wait until every worker emitted exactly $token as its next output, and nothing else.
     *
     * In the IN_FLIGHT phase, output other than the token or a successful exit means the
     * worker completed its public call without waiting at the shared gate: missing overlap.
     *
     * @param array<int, array<string, mixed>> $workers
     */
    private static function awaitToken(array &$workers, string $token, string $flag, float $timeout, int $origin): void
    {
        $start = hrtime(true);
        $label = trim($token);
        $bypass = $flag === 'inFlight' ? ConcurrencyVerificationException::MISSING_OVERLAP : ConcurrencyVerificationException::PROTOCOL_VIOLATION;
        while (true) {
            self::pump($workers, 0.0, $origin);
            foreach ($workers as $i => &$w) {
                if (! $w[$flag] && str_starts_with($w['out'], $token)) {
                    $w[$flag] = true;
                    $w['out'] = substr($w['out'], strlen($token));
                    $w['events'][$flag . 'Ms'] = self::offsetMs($origin);
                }
                if ($w[$flag]) {
                    if ($w['out'] !== '') {
                        throw new ConcurrencyVerificationException(ConcurrencyVerificationException::PROTOCOL_VIOLATION, "Concurrency worker {$i} produced output after {$label} before it was permitted: " . self::excerpt($w['out']), $i);
                    }
                    if ($w['exited']) {
                        throw new ConcurrencyVerificationException(ConcurrencyVerificationException::PROCESS_FAILURE, "Concurrency worker {$i} exited after {$label} before it was permitted (exit=" . var_export($w['exit'], true) . '): ' . self::excerpt($w['err']), $i, $w['exit']);
                    }
                    continue;
                }
                if (! str_starts_with($token, $w['out'])) {
                    throw new ConcurrencyVerificationException($bypass, "Concurrency worker {$i} emitted unexpected output while {$label} was required: " . self::excerpt($w['out']), $i);
                }
                if ($w['exited']) {
                    self::drain($workers, $origin);
                    if ($w['exit'] !== 0 || $w['signaled']) {
                        throw new ConcurrencyVerificationException(ConcurrencyVerificationException::PROCESS_FAILURE, "Concurrency worker {$i} exited before {$label} (exit=" . var_export($w['exit'], true) . ', signaled=' . var_export($w['signaled'], true) . '): ' . self::excerpt($w['err']), $i, $w['exit']);
                    }
                    throw new ConcurrencyVerificationException($bypass, "Concurrency worker {$i} exited successfully before {$label}.", $i, $w['exit']);
                }
            }
            unset($w);

            if (array_filter($workers, static fn(array $w): bool => ! $w[$flag]) === []) {
                return;
            }
            if (self::elapsed($start) >= $timeout) {
                $pending = implode(',', array_keys(array_filter($workers, static fn(array $w): bool => ! $w[$flag])));
                throw new ConcurrencyVerificationException(ConcurrencyVerificationException::TIMEOUT, "Concurrency workers [{$pending}] did not emit {$label} within {$timeout}s.");
            }
            self::pump($workers, min(0.1, max(0.0, $timeout - self::elapsed($start))), $origin);
        }
    }

    /**
     * @param array<string, mixed> $worker
     */
    private static function writeAll(array &$worker, string $data): void
    {
        $stream = $worker['stdin'];
        $index = $worker['index'];
        if (! is_resource($stream)) {
            throw new ConcurrencyVerificationException(ConcurrencyVerificationException::IO_FAILURE, "Concurrency worker {$index} stdin is not open.", $index);
        }
        $start = hrtime(true);
        $remaining = $data;
        while ($remaining !== '') {
            $written = @fwrite($stream, $remaining);
            if ($written === false) {
                throw new ConcurrencyVerificationException(ConcurrencyVerificationException::IO_FAILURE, "Writing to concurrency worker {$index} failed.", $index);
            }
            $remaining = substr($remaining, $written);
            if ($remaining !== '' && self::elapsed($start) >= self::WRITE_TIMEOUT_SECONDS) {
                throw new ConcurrencyVerificationException(ConcurrencyVerificationException::TIMEOUT, "Short write to concurrency worker {$index} did not complete.", $index);
            }
        }
        if (@fflush($stream) !== true) {
            throw new ConcurrencyVerificationException(ConcurrencyVerificationException::IO_FAILURE, "Flushing concurrency worker {$index} stdin failed.", $index);
        }
    }

    /**
     * @param array<int, array<string, mixed>> $workers
     */
    private static function pump(array &$workers, float $timeoutSeconds, int $origin): void
    {
        $read = [];
        foreach ($workers as $w) {
            foreach (['stdout', 'stderr'] as $stream) {
                if (is_resource($w[$stream]) && ! $w[$stream . 'Eof']) {
                    $read[] = $w[$stream];
                }
            }
        }
        if ($read !== [] && $timeoutSeconds > 0.0) {
            $write = null;
            $except = null;
            $sec = (int) floor($timeoutSeconds);
            $usec = (int) (($timeoutSeconds - $sec) * 1_000_000);
            if (@stream_select($read, $write, $except, $sec, $usec) === false) {
                throw new ConcurrencyVerificationException(ConcurrencyVerificationException::IO_FAILURE, 'stream_select over concurrency worker output failed.');
            }
        } elseif ($timeoutSeconds > 0.0) {
            // Every pipe reached EOF but a process is not reaped yet: wait without spinning.
            usleep((int) ($timeoutSeconds * 1_000_000));
        }

        foreach ($workers as $i => &$w) {
            foreach (['stdout' => 'out', 'stderr' => 'err'] as $stream => $buffer) {
                if (! is_resource($w[$stream]) || $w[$stream . 'Eof']) {
                    continue;
                }
                $chunk = @fread($w[$stream], self::MAX_STREAM_BYTES + 1);
                if ($chunk === false) {
                    throw new ConcurrencyVerificationException(ConcurrencyVerificationException::IO_FAILURE, "Reading {$stream} of concurrency worker {$i} failed.", $i);
                }
                $w[$buffer] .= $chunk;
                if (strlen($w[$buffer]) > self::MAX_STREAM_BYTES) {
                    throw new ConcurrencyVerificationException(ConcurrencyVerificationException::MALFORMED_OUTPUT, "Concurrency worker {$i} {$stream} exceeded " . self::MAX_STREAM_BYTES . ' bytes.', $i);
                }
                if ($chunk === '' && feof($w[$stream])) {
                    $w[$stream . 'Eof'] = true;
                }
            }
            if (! $w['exited'] && is_resource($w['process'])) {
                $status = proc_get_status($w['process']);
                if (! $status['running']) {
                    $w['exited'] = true;
                    $w['exit'] = $status['exitcode'];
                    $w['signaled'] = $status['signaled'];
                    $w['events']['exitedMs'] = self::offsetMs($origin);
                }
            }
        }
        unset($w);
    }

    /**
     * Read what exited workers still left in their pipes, up to EOF (bounded).
     *
     * @param array<int, array<string, mixed>> $workers
     */
    private static function drain(array &$workers, int $origin): void
    {
        $start = hrtime(true);
        while (true) {
            self::pump($workers, 0.0, $origin);
            $open = array_filter($workers, static fn(array $w): bool => $w['exited'] && (
                (is_resource($w['stdout']) && ! $w['stdoutEof']) || (is_resource($w['stderr']) && ! $w['stderrEof'])
            ));
            if ($open === []) {
                return;
            }
            if (self::elapsed($start) >= self::REAP_TIMEOUT_SECONDS) {
                throw new ConcurrencyVerificationException(ConcurrencyVerificationException::TIMEOUT, 'Exited concurrency worker output did not reach EOF.');
            }
            self::pump($workers, 0.01, $origin);
        }
    }

    /**
     * @param array<string, mixed> $w
     * @return array<string, mixed>
     */
    private static function validateResult(array $w): array
    {
        $i = $w['index'];
        if ($w['signaled'] || $w['exit'] !== 0) {
            throw new ConcurrencyVerificationException(ConcurrencyVerificationException::PROCESS_FAILURE, "Concurrency worker {$i} failed after RELEASE (exit=" . var_export($w['exit'], true) . ', signaled=' . var_export($w['signaled'], true) . '): ' . self::excerpt($w['err']), $i, $w['exit']);
        }
        if ($w['err'] !== '') {
            throw new ConcurrencyVerificationException(ConcurrencyVerificationException::PROCESS_FAILURE, "Concurrency worker {$i} wrote to stderr: " . self::excerpt($w['err']), $i, $w['exit']);
        }
        $out = $w['out'];
        if (! str_ends_with($out, "\n") || substr_count($out, "\n") !== 1) {
            throw new ConcurrencyVerificationException(ConcurrencyVerificationException::MALFORMED_OUTPUT, "Concurrency worker {$i} result is not exactly one line: " . self::excerpt($out), $i);
        }
        try {
            $decoded = json_decode(substr($out, 0, -1), true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new ConcurrencyVerificationException(ConcurrencyVerificationException::MALFORMED_OUTPUT, "Concurrency worker {$i} result is not valid JSON: " . self::excerpt($out), $i, previous: $e);
        }
        if (! is_array($decoded) || array_is_list($decoded)) {
            throw new ConcurrencyVerificationException(ConcurrencyVerificationException::MALFORMED_OUTPUT, "Concurrency worker {$i} result is not a JSON object.", $i);
        }
        $missing = array_diff(array_keys(self::RESULT_FIELDS), array_keys($decoded));
        $extra = array_diff(array_keys($decoded), array_keys(self::RESULT_FIELDS));
        if ($missing !== [] || $extra !== []) {
            throw new ConcurrencyVerificationException(ConcurrencyVerificationException::MALFORMED_OUTPUT, "Concurrency worker {$i} result fields mismatch (missing: " . implode(',', $missing) . '; unexpected: ' . implode(',', $extra) . ').', $i);
        }
        foreach (self::RESULT_FIELDS as $field => $type) {
            $value = $decoded[$field];
            $valid = match ($type) {
                'string' => is_string($value) && $value !== '',
                '?string' => $value === null || (is_string($value) && $value !== ''),
                'int' => is_int($value),
                'bool' => is_bool($value),
            };
            if (! $valid) {
                throw new ConcurrencyVerificationException(ConcurrencyVerificationException::MALFORMED_OUTPUT, "Concurrency worker {$i} result field {$field} is not {$type}.", $i);
            }
        }
        if ($decoded['protocol'] !== self::PROTOCOL || $decoded['workerIndex'] !== $i || $decoded['pid'] !== $w['pid'] || $decoded['inFlightSignaled'] !== true) {
            throw new ConcurrencyVerificationException(ConcurrencyVerificationException::MALFORMED_OUTPUT, "Concurrency worker {$i} result identity mismatch: " . self::excerpt($out), $i);
        }

        return $decoded;
    }

    /**
     * Terminate, reap and close every acquired resource. Never throws.
     *
     * Each step runs on its own, so a failing or throwing step never skips the remaining
     * ones; every failure becomes a diagnostic. A handle is released only once it was
     * actually closed. A child that is still running after the bounded reap wait is not
     * passed to the blocking proc_close(): it is reported and handed back to the caller.
     * The OS can still refuse termination; then the run fails closed, it does not hang.
     *
     * @param array<int, array<string, mixed>> $workers
     * @param array{fclose: Closure, proc_terminate: Closure, proc_close: Closure} $ops
     * @return array{0: list<string>, 1: array<int, resource>} diagnostics and unreaped process handles
     */
    private static function cleanup(array &$workers, array $ops, float $reapTimeout): array
    {
        $diagnostics = [];
        $unreaped = [];
        foreach ($workers as $i => &$w) {
            $w['cleanup'] = ['terminated' => false, 'reaped' => false, 'signaled' => $w['signaled'], 'procClose' => null, 'pipesClosed' => 0];
            $step = static function (string $label, Closure $action) use (&$diagnostics, $i): void {
                try {
                    $action();
                } catch (Throwable $e) {
                    $diagnostics[] = "worker {$i}: {$label} threw " . get_class($e) . ': ' . $e->getMessage();
                }
            };

            $step('termination', static function () use (&$w, &$diagnostics, $i, $ops, $reapTimeout): void {
                if (! is_resource($w['process']) || $w['exited']) {
                    return;
                }
                $status = proc_get_status($w['process']);
                if ($status['running']) {
                    $w['cleanup']['terminated'] = true;
                    try {
                        if (($ops['proc_terminate'])($w['process'], 9) !== true) {
                            $diagnostics[] = "worker {$i}: proc_terminate failed";
                        }
                    } catch (Throwable $e) {
                        $diagnostics[] = "worker {$i}: proc_terminate threw " . get_class($e) . ': ' . $e->getMessage();
                    }
                    $start = hrtime(true);
                    while ($status['running'] && self::elapsed($start) < $reapTimeout) {
                        usleep(10_000);
                        $status = proc_get_status($w['process']);
                    }
                }
                if (! $status['running']) {
                    $w['exited'] = true;
                    $w['exit'] = $status['exitcode'];
                    $w['signaled'] = $status['signaled'];
                    $w['cleanup']['signaled'] = $status['signaled'];
                }
            });

            foreach (['stdin', 'stdout', 'stderr'] as $stream) {
                $step("closing {$stream}", static function () use (&$w, &$diagnostics, $i, $ops, $stream): void {
                    if (! is_resource($w[$stream])) {
                        return;
                    }
                    if (($ops['fclose'])($w[$stream]) !== true) {
                        $diagnostics[] = "worker {$i}: closing {$stream} failed";

                        return;
                    }
                    $w[$stream] = null;
                    $w['cleanup']['pipesClosed']++;
                });
            }

            if (is_resource($w['process']) && ! $w['exited']) {
                $diagnostics[] = "worker {$i}: still running after {$reapTimeout}s; not reaped (blocking proc_close skipped)";
                $unreaped[$i] = $w['process'];
            } else {
                $step('proc_close', static function () use (&$w, &$diagnostics, $i, $ops): void {
                    if (! is_resource($w['process'])) {
                        return;
                    }
                    $rc = ($ops['proc_close'])($w['process']);
                    $w['process'] = null;
                    $w['cleanup']['procClose'] = $rc;
                    // PHP >= 8.3 keeps the exit status proc_get_status() observed; a signaled child reports -1.
                    $expected = $w['signaled'] ? -1 : $w['exit'];
                    if ($rc !== $expected) {
                        $diagnostics[] = "worker {$i}: proc_close returned " . var_export($rc, true) . ' (expected ' . var_export($expected, true) . ')';
                    } else {
                        $w['cleanup']['reaped'] = true;
                    }
                });
            }
        }
        unset($w);

        return [$diagnostics, $unreaped];
    }

    private static function excerpt(string $text): string
    {
        $text = trim($text);

        return strlen($text) > 300 ? substr($text, 0, 300) . '...' : $text;
    }

    private static function elapsed(int $startNs): float
    {
        return (hrtime(true) - $startNs) / 1_000_000_000.0;
    }

    private static function offsetMs(int $origin): float
    {
        return round((hrtime(true) - $origin) / 1_000_000.0, 3);
    }
}
