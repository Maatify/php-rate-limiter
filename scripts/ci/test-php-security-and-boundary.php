<?php

declare(strict_types=1);

/**
 * Deterministic positive and negative controls for:
 *  - F335-01: PHP runtime security floor & branch evidence provenance guard
 *  - F335-02: Offline Composer PHP ^8.4 technical boundary & mutation controls
 *  - F335-03: Masking & effective platform mismatch detection control
 */

require __DIR__ . '/lib-php-runtime-security.php';
require __DIR__ . '/lib-composer-php-boundary.php';

$repoRoot = dirname(__DIR__, 2);
$standardPath = $repoRoot . '/docs/php-engineering-standards/standards/php/PHP_RUNTIME_SECURITY_STANDARD.md';
$manifestPath = $repoRoot . '/docs/php-engineering-standards/STANDARDS_MANIFEST.md';
$evidencePath = $repoRoot . '/scripts/ci/php-branch-security-evidence.json';

$tmpDir = sys_get_temp_dir() . '/sec-boundary-controls-' . bin2hex(random_bytes(5));
mkdir($tmpDir, 0o700, true);
$failures = [];

$assert = static function (bool $cond, string $label) use (&$failures): void {
    if (!$cond) {
        $failures[] = "FAIL: {$label}";
        return;
    }
    echo "PASS: {$label}\n";
};

try {
    // --- F335-01: Runtime security guard controls ---
    $assert(evaluatePhpRuntimeSecurity('8.4.28', $standardPath, $manifestPath, $evidencePath, '2026-12-01')['ok'], 'F335-01 positive: 8.4.28 accepted');
    $assert(evaluatePhpRuntimeSecurity('8.5.13', $standardPath, $manifestPath, $evidencePath, '2026-12-01')['ok'], 'F335-01 positive: 8.5.13 accepted');
    $assert(evaluatePhpRuntimeSecurity('8.6.1', $standardPath, $manifestPath, $evidencePath, '2026-12-01')['ok'], 'F335-01 positive: 8.6.1 accepted via pinned evidence');

    $assert(!evaluatePhpRuntimeSecurity('8.4.27', $standardPath, $manifestPath, $evidencePath, '2026-12-01')['ok'], 'F335-01 negative: 8.4.27 below floor rejected');
    $assert(!evaluatePhpRuntimeSecurity('8.5.12', $standardPath, $manifestPath, $evidencePath, '2026-12-01')['ok'], 'F335-01 negative: 8.5.12 below floor rejected');
    $assert(!evaluatePhpRuntimeSecurity('8.6.0', $standardPath, $manifestPath, $evidencePath, '2026-12-01')['ok'], 'F335-01 negative: 8.6.0 below branch-verified minimum rejected');
    $assert(!evaluatePhpRuntimeSecurity('8.6.0-rc.1', $standardPath, $manifestPath, $evidencePath, '2026-12-01')['ok'], 'F335-01 negative: 8.6.0-rc.1 prerelease rejected');
    $assert(!evaluatePhpRuntimeSecurity('8.3.30', $standardPath, $manifestPath, $evidencePath, '2026-12-01')['ok'], 'F335-01 negative: 8.3.30 unadmitted/uncovered minor rejected');
    $assert(!evaluatePhpRuntimeSecurity('8.7.0', $standardPath, $manifestPath, $evidencePath, '2026-12-01')['ok'], 'F335-01 negative: 8.7.0 uncovered minor rejected');
    $assert(!evaluatePhpRuntimeSecurity('8.6.99', $standardPath, $manifestPath, $evidencePath, '2026-12-01')['ok'], 'F335-01 negative: 8.6.99 unverified future patch rejected');
    $assert(!evaluatePhpRuntimeSecurity('8.4.28', $standardPath, $manifestPath, $evidencePath, '2029-01-01')['ok'], 'F335-01 negative: 8.4.28 canonical-floor EOL rejected after 2028-12-31');
    $assert(!evaluatePhpRuntimeSecurity('8.6.1', $standardPath, $manifestPath, $evidencePath, '2031-01-01')['ok'], 'F335-01 negative: 8.6.1 floorless EOL rejected after 2030-12-31');

    // Evidence identity mismatch control
    $badCommitEvidence = $tmpDir . '/bad-commit.json';
    $evData = json_decode((string) file_get_contents($evidencePath), true, 512, JSON_THROW_ON_ERROR);
    $evData['adoption_commit'] = str_repeat('0', 40);
    file_put_contents($badCommitEvidence, json_encode($evData, JSON_THROW_ON_ERROR));
    $assert(!evaluatePhpRuntimeSecurity('8.6.1', $standardPath, $manifestPath, $badCommitEvidence, '2026-12-01')['ok'], 'F335-01 negative: mismatched adoption_commit rejected');

    // Wrong minor in branch evidence control
    $wrongMinorEvidence = $tmpDir . '/wrong-minor.json';
    $evData2 = json_decode((string) file_get_contents($evidencePath), true, 512, JSON_THROW_ON_ERROR);
    $evData2['branches']['8.6']['minimum_stable_patch'] = '8.4.0';
    file_put_contents($wrongMinorEvidence, json_encode($evData2, JSON_THROW_ON_ERROR));
    $assert(!evaluatePhpRuntimeSecurity('8.6.1', $standardPath, $manifestPath, $wrongMinorEvidence, '2026-12-01')['ok'], 'F335-01 negative: wrong-minor minimum_stable_patch rejected');

    // EOL branch control (active_security_support=false)
    $eolEvidence = $tmpDir . '/eol-branch.json';
    $evData3 = json_decode((string) file_get_contents($evidencePath), true, 512, JSON_THROW_ON_ERROR);
    $evData3['branches']['8.6']['active_security_support'] = false;
    file_put_contents($eolEvidence, json_encode($evData3, JSON_THROW_ON_ERROR));
    $assert(!evaluatePhpRuntimeSecurity('8.6.1', $standardPath, $manifestPath, $eolEvidence, '2026-12-01')['ok'], 'F335-01 negative: active_security_support=false rejected');

    // Duplicate floor row control
    $dupStandard = $tmpDir . '/dup-standard.md';
    $stdText = (string) file_get_contents($standardPath);
    $stdText = str_replace('| 8.5 | 8.5.13 |', "| 8.5 | 8.5.13 |\n| 8.5 | 8.5.12 |", $stdText);
    file_put_contents($dupStandard, $stdText);
    $assert(!evaluatePhpRuntimeSecurity('8.5.13', $dupStandard, $manifestPath, $evidencePath)['ok'], 'F335-01 negative: duplicate canonical floor row rejected');

    // CLI override rejection control
    $cliOut = [];
    $cliRc = 0;
    exec('php ' . escapeshellarg($repoRoot . '/scripts/ci/check-php-runtime-security.php') . ' --php-version=8.6.1 2>&1', $cliOut, $cliRc);
    $assert($cliRc === 2, 'F335-01 negative: qualifying CLI rejects override arguments (exit=2)');

    // --- F335-02: Composer boundary & mutation controls ---
    $realBoundary = runComposerPhpBoundaryCheck($repoRoot . '/composer.json');
    $assert($realBoundary['ok'], 'F335-02 positive: root composer.json ^8.4 boundary passes across 7.4..9.1');

    foreach (['>=8.4.28' => 'narrowed policy floor', '^8.3' => 'widened', '^8.5' => 'narrowed'] as $mut => $desc) {
        $mutJson = json_decode((string) file_get_contents($repoRoot . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        $mutJson['require']['php'] = $mut;
        $mutPath = $tmpDir . '/composer-' . md5($mut) . '.json';
        file_put_contents($mutPath, json_encode($mutJson, JSON_THROW_ON_ERROR));
        $assert(!runComposerPhpBoundaryCheck($mutPath)['ok'], "F335-02 negative: mutated require.php={$mut} ({$desc}) detected and rejected");
    }

    // Operational failure injection on negative case must FAIL (not misclassify as solver rejection)
    $opFail = runComposerPhpBoundaryCheck($repoRoot . '/composer.json', 'composer', true);
    $assert(!$opFail['ok'], 'F335-02 negative: injected operational JSON failure on negative case fails loudly');

    // --- F335-03: Discriminating masking control ---
    $maskRoot = $tmpDir . '/mask-control';
    mkdir($maskRoot . '/repo', 0o700, true);
    mkdir($maskRoot . '/consumer', 0o700, true);

    file_put_contents($maskRoot . '/repo/packages.json', json_encode([
        'packages' => [
            'maatify/mask-fixture' => [
                '1.0.0' => [
                    'name' => 'maatify/mask-fixture',
                    'version' => '1.0.0',
                    'require' => ['php' => '>=8.4.0'],
                    'dist' => ['type' => 'zip', 'url' => $maskRoot . '/repo/v1.zip'],
                ],
                '2.0.0' => [
                    'name' => 'maatify/mask-fixture',
                    'version' => '2.0.0',
                    'require' => ['php' => '>=8.4.28'],
                    'dist' => ['type' => 'zip', 'url' => $maskRoot . '/repo/v2.zip'],
                ],
            ],
        ],
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

    $consumerManifest = [
        'name' => 'maatify/mask-consumer',
        'repositories' => [
            ['packagist.org' => false],
            ['type' => 'composer', 'url' => 'file://' . $maskRoot . '/repo'],
        ],
        'require' => ['maatify/mask-fixture' => '^1.0 || ^2.0'],
        'config' => ['platform' => ['php' => '8.4.0']],
    ];
    file_put_contents($maskRoot . '/consumer/composer.json', json_encode($consumerManifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

    exec('composer update --no-install --no-interaction --no-plugins --no-scripts --working-dir=' . escapeshellarg($maskRoot . '/consumer') . ' 2>&1', $mOut1, $mRc1);
    $lock1 = json_decode((string) file_get_contents($maskRoot . '/consumer/composer.lock'), true, 512, JSON_THROW_ON_ERROR);
    $verMasked = $lock1['packages'][0]['version'] ?? null;
    $assert($mRc1 === 0 && $verMasked === '1.0.0', 'F335-03 masking control: platform.php=8.4.0 masks selection to 1.0.0');

    // Unset platform.php -> actual PHP (>=8.4.28) selects 2.0.0
    exec('composer config --unset platform.php --working-dir=' . escapeshellarg($maskRoot . '/consumer') . ' 2>&1');
    exec('composer update --no-install --no-interaction --no-plugins --no-scripts --working-dir=' . escapeshellarg($maskRoot . '/consumer') . ' 2>&1', $mOut2, $mRc2);
    $lock2 = json_decode((string) file_get_contents($maskRoot . '/consumer/composer.lock'), true, 512, JSON_THROW_ON_ERROR);
    $verActual = $lock2['packages'][0]['version'] ?? null;
    $assert($mRc2 === 0 && $verActual === '2.0.0', 'F335-03 unmasked control: actual PHP (' . PHP_VERSION . ') selects 2.0.0');

    // --- F335-03: Effective config inspection & override rejection controls ---
    $assertScript = $repoRoot . '/scripts/ci/assert-effective-platform-unset.sh';
    $effCleanDir = $tmpDir . '/eff-clean';
    $effOverrideDir = $tmpDir . '/eff-override';
    $effBrokenDir = $tmpDir . '/eff-broken';
    mkdir($effCleanDir, 0o700, true);
    mkdir($effOverrideDir, 0o700, true);
    mkdir($effBrokenDir, 0o700, true);

    file_put_contents($effCleanDir . '/composer.json', json_encode(['name' => 'maatify/eff-clean'], JSON_THROW_ON_ERROR));
    file_put_contents($effOverrideDir . '/composer.json', json_encode(['name' => 'maatify/eff-override', 'config' => ['platform' => ['php' => '8.4.0']]], JSON_THROW_ON_ERROR));
    file_put_contents($effBrokenDir . '/composer.json', '{broken-json');

    exec('bash ' . escapeshellarg($assertScript) . ' ' . escapeshellarg($effCleanDir) . ' 2>&1', $ecOut, $ecRc);
    $assert($ecRc === 0, 'F335-03 positive: assert-effective-platform-unset passes on clean unset manifest');

    exec('bash ' . escapeshellarg($assertScript) . ' ' . escapeshellarg($effOverrideDir) . ' 2>&1', $eoOut, $eoRc);
    $assert($eoRc !== 0, 'F335-03 negative: assert-effective-platform-unset rejects effective platform.php override');

    exec('bash ' . escapeshellarg($assertScript) . ' ' . escapeshellarg($effBrokenDir) . ' 2>&1', $ebOut, $ebRc);
    $assert($ebRc !== 0, 'F335-03 negative: assert-effective-platform-unset fails loudly on config inspection error');
} finally {
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($tmpDir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($it as $item) {
        if ($item->isDir()) {
            @rmdir($item->getPathname());
        } else {
            @unlink($item->getPathname());
        }
    }
    @rmdir($tmpDir);
}

if ($failures !== []) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}

echo "All F335-01, F335-02, and F335-03 controls passed.\n";
exit(0);
