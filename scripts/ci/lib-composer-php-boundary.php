<?php

declare(strict_types=1);

/**
 * Deterministic, offline, non-executing Composer PHP technical boundary verifier.
 * Distinguishes actual Composer solver rejection of root require.php against virtual
 * config.platform.php from operational/command failures.
 *
 * @return array{ok: bool, results: list<string>, errors: list<string>}
 */
function runComposerPhpBoundaryCheck(
    string $composerJsonPath,
    string $composerBin = 'composer',
    bool $forceInvalidProbeJson = false,
): array {
    $results = [];
    $errors = [];

    $raw = @file_get_contents($composerJsonPath);
    if ($raw === false) {
        return ['ok' => false, 'results' => [], 'errors' => ["Unable to read {$composerJsonPath}"]];
    }

    try {
        /** @var array<string, mixed> $composer */
        $composer = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        return ['ok' => false, 'results' => [], 'errors' => ["Invalid JSON in {$composerJsonPath}: {$e->getMessage()}"]];
    }

    $require = is_array($composer['require'] ?? null) ? $composer['require'] : [];
    $phpConstraint = $require['php'] ?? null;
    if (!is_string($phpConstraint) || $phpConstraint !== '^8.4') {
        $errors[] = 'Root composer.json require.php must be "^8.4" (found: ' . var_export($phpConstraint, true) . ')';
        return ['ok' => false, 'results' => $results, 'errors' => $errors];
    }

    $config = is_array($composer['config'] ?? null) ? $composer['config'] : [];
    $platform = is_array($config['platform'] ?? null) ? $config['platform'] : [];
    $platformPhp = $platform['php'] ?? null;
    if (!is_string($platformPhp) || $platformPhp !== '8.4.0') {
        $errors[] = 'Root composer.json config.platform.php must be "8.4.0" (found: ' . var_export($platformPhp, true) . ')';
        return ['ok' => false, 'results' => $results, 'errors' => $errors];
    }

    $cases = [
        // Below technical minimum (must be rejected by solver for root require.php)
        '7.4.33' => false,
        '8.3.0' => false,
        '8.3.99' => false,
        // Admitted range & forward 8.x minors (must be accepted by solver)
        '8.4.0' => true,
        '8.4.28' => true,
        '8.5.0' => true,
        '8.5.13' => true,
        '8.6.0' => true,
        '8.7.0' => true,
        '8.99.0' => true,
        // Next major (must be rejected by solver for root require.php)
        '9.0.0' => false,
        '9.1.0' => false,
    ];

    $baseTemp = sys_get_temp_dir() . '/composer-boundary-' . bin2hex(random_bytes(6));
    if (!@mkdir($baseTemp, 0o700, true)) {
        return ['ok' => false, 'results' => [], 'errors' => ["Unable to create temp directory {$baseTemp}"]];
    }

    $isolatedHome = $baseTemp . '/composer-home';
    $isolatedCache = $baseTemp . '/composer-cache';
    if (!@mkdir($isolatedHome, 0o700, true) || !@mkdir($isolatedCache, 0o700, true)) {
        return ['ok' => false, 'results' => [], 'errors' => ['Unable to create isolated Composer home/cache directories']];
    }

    try {
        foreach ($cases as $virtualPhp => $expectedAccepted) {
            $caseDir = $baseTemp . '/' . str_replace('.', '_', $virtualPhp);
            if (!@mkdir($caseDir, 0o700, true)) {
                $errors[] = "Unable to create case dir for {$virtualPhp}";
                continue;
            }

            if ($forceInvalidProbeJson && !$expectedAccepted) {
                file_put_contents($caseDir . '/composer.json', '{invalid-json');
            } else {
                $probeManifest = [
                    'name' => 'maatify/boundary-probe',
                    'type' => 'library',
                    'repositories' => [
                        ['packagist.org' => false],
                    ],
                    'require' => ['php' => $phpConstraint],
                    'config' => ['platform' => ['php' => $virtualPhp]],
                ];
                file_put_contents(
                    $caseDir . '/composer.json',
                    json_encode($probeManifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                );
            }

            $envPrefix = 'COMPOSER_HOME=' . escapeshellarg($isolatedHome)
                . ' COMPOSER_CACHE_DIR=' . escapeshellarg($isolatedCache)
                . ' COMPOSER_DISABLE_NETWORK=1'
                . ' COMPOSER_NO_INTERACTION=1'
                . ' COMPOSER_NO_AUDIT=1'
                . ' COMPOSER_HTACCESS_PROTECT=0';
            $cmd = $envPrefix . ' ' . escapeshellarg($composerBin)
                . ' update --no-interaction --no-plugins --no-scripts --dry-run --working-dir='
                . escapeshellarg($caseDir)
                . ' 2>&1';
            $output = [];
            $exitCode = 0;
            exec($cmd, $output, $exitCode);
            $joined = implode("\n", $output);

            if ($expectedAccepted) {
                $hasErrorText = stripos($joined, 'could not be resolved') !== false
                    || stripos($joined, 'does not satisfy') !== false;
                if ($exitCode !== 0 || $hasErrorText) {
                    $errors[] = "FAIL: Virtual PHP {$virtualPhp} was NOT accepted (exit={$exitCode}): {$joined}";
                    continue;
                }
                $results[] = "PASS: Virtual PHP {$virtualPhp} accepted by Composer solver (exit=0, require.php={$phpConstraint})";
                continue;
            }

            // Negative case: MUST be Composer solver exit 2 AND explicit php requirement mismatch
            $isSolverPhpRejection = $exitCode === 2
                && stripos($joined, 'Your requirements could not be resolved') !== false
                && preg_match('/requires php .* does not satisfy that requirement/i', $joined) === 1;

            if (!$isSolverPhpRejection) {
                $errors[] = "FAIL: Virtual PHP {$virtualPhp} did not fail cleanly as a root PHP requirement rejection (exit={$exitCode}): {$joined}";
                continue;
            }

            $results[] = "PASS: Virtual PHP {$virtualPhp} rejected by Composer solver (exit=2, reason=root php requirement unsatisfied)";
        }
    } finally {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($baseTemp, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($baseTemp);
    }

    return [
        'ok' => $errors === [],
        'results' => $results,
        'errors' => $errors,
    ];
}
