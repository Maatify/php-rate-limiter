<?php

declare(strict_types=1);

/**
 * Pure fail-closed PHP runtime security evaluator (CI_WORKFLOW_STANDARD.md §7.1,
 * PHP_RUNTIME_SECURITY_STANDARD.md §§2 & 4).
 *
 * @return array{ok: bool, message: string}
 */
function evaluatePhpRuntimeSecurity(
    string $phpVersion,
    string $standardPath,
    string $manifestPath,
    string $evidencePath,
    ?string $asOfDateUtc = null,
): array {
    $effectiveDateUtc = $asOfDateUtc ?? gmdate('Y-m-d');
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $effectiveDateUtc) !== 1) {
        return ['ok' => false, 'message' => "FAIL: Invalid UTC date '{$effectiveDateUtc}'."];
    }

    $manifestText = @file_get_contents($manifestPath);
    if ($manifestText === false) {
        return ['ok' => false, 'message' => "FAIL: Unable to read adoption manifest at {$manifestPath}"];
    }

    if (preg_match('/## Adoption Commit\s+`([0-9a-f]{40})`/i', $manifestText, $commitMatch) !== 1) {
        return ['ok' => false, 'message' => "FAIL: Missing or malformed Adoption Commit in {$manifestPath}"];
    }
    $adoptionCommit = strtolower($commitMatch[1]);

    if (preg_match('/PHP_RUNTIME_SECURITY_STANDARD\.md\s+version\s+([0-9]+\.[0-9]+\.[0-9]+)/i', $manifestText, $manifestVerMatch) !== 1) {
        return ['ok' => false, 'message' => "FAIL: Missing PHP_RUNTIME_SECURITY_STANDARD.md version in {$manifestPath}"];
    }
    $manifestStdVersion = $manifestVerMatch[1];

    $standardText = @file_get_contents($standardPath);
    if ($standardText === false) {
        return ['ok' => false, 'message' => "FAIL: Unable to read canonical security standard at {$standardPath}"];
    }

    if (preg_match('/Standard ID:\*?\*?\s*`?([a-z0-9-]+)`?/i', $standardText, $idMatch) !== 1 || $idMatch[1] !== 'std-php-runtime-security') {
        return ['ok' => false, 'message' => "FAIL: Standard ID mismatch in {$standardPath}"];
    }

    if (preg_match('/Standard Version:\*?\*?\s*`?([0-9]+\.[0-9]+\.[0-9]+)`?/i', $standardText, $verMatch) !== 1) {
        return ['ok' => false, 'message' => "FAIL: Missing Standard Version in {$standardPath}"];
    }
    $standardVersion = $verMatch[1];

    if ($standardVersion !== $manifestStdVersion) {
        return [
            'ok' => false,
            'message' => "FAIL: Standard version mismatch (manifest={$manifestStdVersion}, standard={$standardVersion}).",
        ];
    }

    if (preg_match('/## 2\. Canonical PHP Security Patch Floors(.*?)(?=\n## |\z)/s', $standardText, $sectionMatch) !== 1) {
        return ['ok' => false, 'message' => "FAIL: Section 2 not found in {$standardPath}"];
    }

    $floors = [];
    $lines = preg_split('/\R/', $sectionMatch[1]) ?: [];
    foreach ($lines as $line) {
        $trimmed = trim($line);
        if (!str_starts_with($trimmed, '|')) {
            continue;
        }
        if (preg_match('/^\|\s*-+/', $trimmed) === 1 || stripos($trimmed, 'PHP Minor') !== false) {
            continue;
        }
        if (preg_match('/^\|\s*(\d+\.\d+)\s*\|\s*(\d+\.\d+\.\d+)\s*\|/', $trimmed, $row) !== 1) {
            return ['ok' => false, 'message' => "FAIL: Malformed canonical floor row in {$standardPath}: {$trimmed}"];
        }
        $rowMinor = $row[1];
        $rowPatch = $row[2];
        if (!str_starts_with($rowPatch, $rowMinor . '.')) {
            return ['ok' => false, 'message' => "FAIL: Floor patch {$rowPatch} does not match minor {$rowMinor}."];
        }
        if (isset($floors[$rowMinor])) {
            return ['ok' => false, 'message' => "FAIL: Duplicate canonical floor row for minor {$rowMinor} in {$standardPath}."];
        }
        $floors[$rowMinor] = $rowPatch;
    }

    if ($floors === []) {
        return ['ok' => false, 'message' => "FAIL: No canonical floors parsed from {$standardPath}"];
    }

    if (preg_match('/^(\d+\.\d+)\.(\d+)$/', $phpVersion, $vMatch) !== 1) {
        return ['ok' => false, 'message' => "FAIL: Non-stable or prerelease PHP version '{$phpVersion}' is ineligible for qualification."];
    }
    $minor = $vMatch[1];

    $evidenceRaw = @file_get_contents($evidencePath);
    if ($evidenceRaw === false) {
        return [
            'ok' => false,
            'message' => "FAIL: Branch security lifecycle evidence file is missing: {$evidencePath}",
        ];
    }

    try {
        /** @var array<string, mixed> $evidence */
        $evidence = json_decode($evidenceRaw, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        return ['ok' => false, 'message' => "FAIL: Invalid branch security evidence JSON: {$e->getMessage()}"];
    }

    if (
        ($evidence['standard_id'] ?? null) !== 'std-php-runtime-security'
        || ($evidence['standard_version'] ?? null) !== $standardVersion
        || strtolower((string) ($evidence['adoption_commit'] ?? '')) !== $adoptionCommit
    ) {
        return [
            'ok' => false,
            'message' => 'FAIL: Branch security evidence policy identity does not match pinned adoption commit/standard.',
        ];
    }

    $capturedAt = $evidence['captured_at'] ?? null;
    if (!is_string($capturedAt) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $capturedAt) !== 1) {
        return ['ok' => false, 'message' => 'FAIL: Branch security evidence missing valid UTC captured_at timestamp.'];
    }

    $branches = is_array($evidence['branches'] ?? null) ? $evidence['branches'] : [];
    $branch = is_array($branches[$minor] ?? null) ? $branches[$minor] : null;
    if ($branch === null) {
        return [
            'ok' => false,
            'message' => "FAIL: PHP minor {$minor} ({$phpVersion}) has no pinned branch security lifecycle evidence (unadmitted/uncovered).",
        ];
    }

    if (($branch['minor'] ?? null) !== $minor) {
        return ['ok' => false, 'message' => "FAIL: Branch evidence minor mismatch for {$minor}."];
    }

    if (($branch['active_security_support'] ?? false) !== true) {
        return ['ok' => false, 'message' => "FAIL: PHP minor {$minor} ({$phpVersion}) is marked without active official security support."];
    }

    $securitySupportUntil = $branch['security_support_until'] ?? null;
    if (!is_string($securitySupportUntil) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $securitySupportUntil) !== 1) {
        return ['ok' => false, 'message' => "FAIL: Branch evidence for {$minor} missing valid security_support_until date."];
    }

    if ($effectiveDateUtc > $securitySupportUntil) {
        return [
            'ok' => false,
            'message' => "FAIL: PHP minor {$minor} ({$phpVersion}) is EOL as of {$effectiveDateUtc} (security_support_until={$securitySupportUntil}).",
        ];
    }

    $advisoryConclusion = $branch['branch_advisory_conclusion'] ?? null;
    if (!is_string($advisoryConclusion) || trim($advisoryConclusion) === '') {
        return ['ok' => false, 'message' => "FAIL: Branch evidence for {$minor} missing branch_advisory_conclusion."];
    }

    $sources = $branch['official_sources'] ?? null;
    if (!is_array($sources) || $sources === []) {
        return ['ok' => false, 'message' => "FAIL: Branch evidence for {$minor} missing official_sources."];
    }
    foreach ($sources as $src) {
        if (!is_string($src) || !str_starts_with($src, 'https://www.php.net/')) {
            return ['ok' => false, 'message' => "FAIL: Branch evidence for {$minor} contains non-official source URL."];
        }
    }

    if (isset($floors[$minor])) {
        $floor = $floors[$minor];
        if (version_compare($phpVersion, $floor, '<')) {
            return [
                'ok' => false,
                'message' => "FAIL: PHP {$phpVersion} is below canonical security floor {$floor} (policy_commit={$adoptionCommit} std-php-runtime-security@{$standardVersion}).",
            ];
        }

        return [
            'ok' => true,
            'message' => "PHP Runtime Security Guard PASS: interpreter={$phpVersion} minor={$minor} policy_commit={$adoptionCommit} standard=std-php-runtime-security@{$standardVersion} canonical_floor={$floor} security_support_until={$securitySupportUntil} as_of_utc={$effectiveDateUtc} outcome=PASS",
        ];
    }

    $releasedAt = $branch['released_at'] ?? null;
    if (!is_string($releasedAt) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $releasedAt) !== 1) {
        return ['ok' => false, 'message' => "FAIL: Branch evidence for {$minor} missing valid released_at date."];
    }

    $tarSha = $branch['source_tar_gz_sha256'] ?? null;
    if (!is_string($tarSha) || preg_match('/^[0-9a-f]{64}$/', $tarSha) !== 1) {
        return ['ok' => false, 'message' => "FAIL: Branch evidence for {$minor} missing valid source_tar_gz_sha256."];
    }

    $minPatch = $branch['minimum_stable_patch'] ?? null;
    if (!is_string($minPatch) || preg_match('/^(\d+\.\d+)\.(\d+)$/', $minPatch, $minMatch) !== 1 || $minMatch[1] !== $minor) {
        return ['ok' => false, 'message' => "FAIL: Invalid minimum_stable_patch in branch evidence for {$minor}."];
    }

    $coveredPatches = $branch['covered_patches'] ?? null;
    if (!is_array($coveredPatches) || $coveredPatches === []) {
        return ['ok' => false, 'message' => "FAIL: Branch evidence for {$minor} missing covered_patches list."];
    }
    foreach ($coveredPatches as $patch) {
        if (!is_string($patch) || preg_match('/^(\d+\.\d+)\.(\d+)$/', $patch, $pMatch) !== 1 || $pMatch[1] !== $minor) {
            return ['ok' => false, 'message' => "FAIL: Invalid covered_patches entry in branch evidence for {$minor}."];
        }
    }

    if (version_compare($phpVersion, $minPatch, '<')) {
        return [
            'ok' => false,
            'message' => "FAIL: PHP {$phpVersion} is below branch-verified minimum stable patch {$minPatch} (evidence_commit={$adoptionCommit}).",
        ];
    }

    if (!in_array($phpVersion, $coveredPatches, true)) {
        return [
            'ok' => false,
            'message' => "FAIL: PHP {$phpVersion} is not covered by pinned branch security evidence for {$minor} (covered=" . implode(',', $coveredPatches) . ").",
        ];
    }

    return [
        'ok' => true,
        'message' => "PHP Runtime Security Guard PASS: interpreter={$phpVersion} minor={$minor} policy_commit={$adoptionCommit} standard=std-php-runtime-security@{$standardVersion} branch_min_stable={$minPatch} security_support_until={$securitySupportUntil} as_of_utc={$effectiveDateUtc} basis=official_php_net_branch_evidence captured_at={$capturedAt} sha256={$tarSha} outcome=PASS",
    ];
}
