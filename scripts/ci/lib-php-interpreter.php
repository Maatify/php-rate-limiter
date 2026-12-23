<?php

declare(strict_types=1);

/**
 * Evaluates the PHP interpreter of a package-qualifying lane (CI_WORKFLOW_STANDARD.md §7.1).
 *
 * The version must be determinable and must be a Stable release. The recorded patch identifies
 * the tested interpreter; it is compatibility evidence, not a security condition.
 *
 * @return array{ok: bool, message: string}
 */
function evaluatePhpInterpreter(string $phpVersion): array
{
    if (preg_match('/^\d+\.\d+\.\d+(.*)$/D', $phpVersion, $match) !== 1) {
        return ['ok' => false, 'message' => "FAIL: Unable to determine the PHP interpreter version (found: '{$phpVersion}')."];
    }

    // Distribution suffixes such as "-1ubuntu1" are Stable builds; only prerelease markers are rejected.
    if (preg_match('/^[-.+]?(?:dev|alpha|beta|rc)/i', $match[1]) === 1) {
        return ['ok' => false, 'message' => "FAIL: PHP {$phpVersion} is a prerelease and cannot qualify the package."];
    }

    return ['ok' => true, 'message' => "PHP interpreter PASS: version={$phpVersion}"];
}
