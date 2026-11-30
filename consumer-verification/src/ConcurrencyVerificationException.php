<?php

declare(strict_types=1);

namespace ConsumerVerification;

use RuntimeException;
use Throwable;

/**
 * Classified failure of the consumer-owned concurrency verification (G5-F05).
 *
 * The reason names the exact detection branch, so a detector control can prove it
 * was rejected for the intended cause rather than for an unrelated error. When the
 * coordinator could not reap a child within its bounded cleanup, the still-open
 * process handle is handed to the caller in $unreapedProcesses rather than blocking.
 */
final class ConcurrencyVerificationException extends RuntimeException
{
    public const string SPAWN_FAILURE = 'SPAWN_FAILURE';
    public const string PROTOCOL_VIOLATION = 'PROTOCOL_VIOLATION';
    public const string MISSING_OVERLAP = 'MISSING_OVERLAP';
    public const string PROCESS_FAILURE = 'PROCESS_FAILURE';
    public const string MALFORMED_OUTPUT = 'MALFORMED_OUTPUT';
    public const string TIMEOUT = 'TIMEOUT';
    public const string IO_FAILURE = 'IO_FAILURE';
    public const string CLEANUP_FAILURE = 'CLEANUP_FAILURE';
    public const string INTERNAL = 'INTERNAL';

    /**
     * @param list<string> $cleanupDiagnostics
     * @param list<array<string, mixed>> $cleanupEvidence
     * @param array<int, resource> $unreapedProcesses
     */
    public function __construct(
        public readonly string $reason,
        string $message,
        public readonly ?int $workerIndex = null,
        public readonly ?int $exitCode = null,
        public readonly array $cleanupDiagnostics = [],
        ?Throwable $previous = null,
        public readonly array $cleanupEvidence = [],
        public readonly array $unreapedProcesses = [],
    ) {
        parent::__construct("[{$reason}] {$message}", 0, $previous);
    }

    /**
     * Keep this failure as primary and attach what the cleanup found afterwards.
     *
     * @param list<string> $cleanupDiagnostics
     * @param list<array<string, mixed>> $cleanupEvidence
     * @param array<int, resource> $unreapedProcesses
     */
    public function withCleanup(array $cleanupDiagnostics, array $cleanupEvidence, array $unreapedProcesses): self
    {
        $message = substr($this->getMessage(), strlen("[{$this->reason}] "));
        if ($cleanupDiagnostics !== []) {
            $message .= ' | cleanup diagnostics: ' . implode('; ', $cleanupDiagnostics);
        }

        return new self(
            $this->reason,
            $message,
            $this->workerIndex,
            $this->exitCode,
            [...$this->cleanupDiagnostics, ...$cleanupDiagnostics],
            $this,
            $cleanupEvidence,
            $unreapedProcesses,
        );
    }
}
