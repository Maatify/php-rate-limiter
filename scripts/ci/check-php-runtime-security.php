<?php

declare(strict_types=1);

/**
 * Fail-closed PHP runtime security patch floor guard (CI_WORKFLOW_STANDARD.md §7.1,
 * PHP_RUNTIME_SECURITY_STANDARD.md §§2 & 4).
 *
 * Parses canonical per-minor floors directly from the pinned PHP_RUNTIME_SECURITY_STANDARD.md
 * without duplicating a floor table, and verifies floorless admitted Stable minors against
 * pinned official branch-specific security evidence.
 */

$repoRoot = dirname(__DIR__, 2);
$standardPath = $repoRoot . '/docs/php-engineering-standards/standards/php/PHP_RUNTIME_SECURITY_STANDARD.md';
$evidencePath = $repoRoot . '/scripts/ci/php-branch-security-evidence.json';
$phpVersion = PHP_VERSION;

foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--php-version=')) {
        $phpVersion = substr($arg, strlen('--php-version='));
    } elseif (str_starts_with($arg, '--evidence-file=')) {
        $evidencePath = substr($arg, strlen('--evidence-file='));
    } elseif (str_starts_with($arg, '--standard-file=')) {
        $standardPath = substr($arg, strlen('--standard-file='));
    } else {
        fwrite(STDERR, "Unknown argument: {$arg}\n");
        exit(2);
    }
}

$standardText = @file_get_contents($standardPath);
if ($standardText === false) {
    fwrite(STDERR, "FAIL: Unable to read canonical security standard at {$standardPath}\n");
    exit(1);
}

$standardVersion = 'unknown';
if (preg_match('/Standard Version:\*?\*?\s*`?([0-9]+\.[0-9]+\.[0-9]+)`?/i', $standardText, $verMatch) === 1) {
    $standardVersion = $verMatch[1];
}

if (preg_match('/## 2\. Canonical PHP Security Patch Floors(.*?)(?=\n## |\z)/s', $standardText, $sectionMatch) !== 1) {
    fwrite(STDERR, "FAIL: Section 2 not found in {$standardPath}\n");
    exit(1);
}

preg_match_all('/^\|\s*(\d+\.\d+)\s*\|\s*(\d+\.\d+\.\d+)\s*\|/m', $sectionMatch[1], $rows, PREG_SET_ORDER);
$floors = [];
foreach ($rows as $row) {
    $floors[$row[1]] = $row[2];
}
if ($floors === []) {
    fwrite(STDERR, "FAIL: No canonical floors parsed from {$standardPath}\n");
    exit(1);
}

if (preg_match('/^(\d+\.\d+)\.(\d+)$/', $phpVersion, $vMatch) !== 1) {
    fwrite(STDERR, "FAIL: Non-stable or prerelease PHP version '{$phpVersion}' is ineligible for qualification.\n");
    exit(1);
}

$minor = $vMatch[1];

if (isset($floors[$minor])) {
    $floor = $floors[$minor];
    if (version_compare($phpVersion, $floor, '<')) {
        fwrite(STDERR, "FAIL: PHP {$phpVersion} is below canonical security floor {$floor} (std-php-runtime-security@{$standardVersion}).\n");
        exit(1);
    }
    echo "PHP Runtime Security Guard PASS: interpreter={$phpVersion} minor={$minor} canonical_floor={$floor} standard=std-php-runtime-security@{$standardVersion}\n";
    exit(0);
}

$evidenceRaw = @file_get_contents($evidencePath);
if ($evidenceRaw === false) {
    fwrite(STDERR, "FAIL: PHP minor {$minor} ({$phpVersion}) has no canonical floor and branch evidence file is missing: {$evidencePath}\n");
    exit(1);
}

try {
    /** @var array<string, mixed> $evidence */
    $evidence = json_decode($evidenceRaw, true, 512, JSON_THROW_ON_ERROR);
} catch (JsonException $e) {
    fwrite(STDERR, "FAIL: Invalid branch security evidence JSON: {$e->getMessage()}\n");
    exit(1);
}

$branches = is_array($evidence['branches'] ?? null) ? $evidence['branches'] : [];
$branch = is_array($branches[$minor] ?? null) ? $branches[$minor] : null;
if ($branch === null) {
    fwrite(STDERR, "FAIL: PHP minor {$minor} ({$phpVersion}) is neither in the canonical floor table nor covered by pinned branch-specific official evidence.\n");
    exit(1);
}

if (($branch['active_support'] ?? false) !== true) {
    fwrite(STDERR, "FAIL: PHP minor {$minor} ({$phpVersion}) is marked without active official security support.\n");
    exit(1);
}

$minPatch = $branch['minimum_stable_patch'] ?? null;
if (! is_string($minPatch) || preg_match('/^\d+\.\d+\.\d+$/', $minPatch) !== 1) {
    fwrite(STDERR, "FAIL: Invalid minimum_stable_patch for minor {$minor} in {$evidencePath}\n");
    exit(1);
}

if (version_compare($phpVersion, $minPatch, '<')) {
    fwrite(STDERR, "FAIL: PHP {$phpVersion} is below branch-specific minimum Stable patch {$minPatch} for {$minor}.\n");
    exit(1);
}

echo "PHP Runtime Security Guard PASS: interpreter={$phpVersion} minor={$minor} branch_min_stable={$minPatch} basis=official_php_net_branch_evidence standard=std-php-runtime-security@{$standardVersion}\n";
exit(0);
