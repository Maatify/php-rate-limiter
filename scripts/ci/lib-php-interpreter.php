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
    if (preg_match('/^\d+\.\d+\.\d+.*(?<![a-z])(?:dev|alpha|beta|rc|pre|preview|snapshot)(?![a-z])/i', $phpVersion) === 1) {
        return ['ok' => false, 'message' => "FAIL: PHP {$phpVersion} is a prerelease and cannot qualify the package."];
    }

    // A Stable version is MAJOR.MINOR.PATCH, optionally followed by a distribution package
    // revision, which starts with "-<digit>" (for example "-1ubuntu2.14" or "-0+deb12u1").
    // Any other form is not proven to be Stable and fails.
    if (preg_match('/^(?:0|[1-9]\d*)(?:\.(?:0|[1-9]\d*)){2}(?:-\d[0-9A-Za-z.+~]*)?$/D', $phpVersion) !== 1) {
        return ['ok' => false, 'message' => "FAIL: Unable to determine a Stable PHP interpreter version (found: '{$phpVersion}')."];
    }

    return ['ok' => true, 'message' => "PHP interpreter PASS: version={$phpVersion}"];
}
