<?php

declare(strict_types=1);

/**
 * Deterministic positive and negative controls for:
 *  - PHP interpreter guard (CI Workflow Standard §7.1)
 *  - F335-02: Offline Composer PHP ^8.4 technical boundary & mutation controls
 *  - F335-03: Masking & effective platform mismatch detection control
 */

require __DIR__ . '/lib-php-interpreter.php';
require __DIR__ . '/lib-composer-php-boundary.php';

$repoRoot = dirname(__DIR__, 2);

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
    // --- Interpreter guard controls (CI Workflow Standard §7.1) ---
    foreach (['8.4.0', '8.4.27', '8.5.13', '8.6.1', '8.6.1-1ubuntu2.14', '8.6.1-0+deb12u1', '8.6.1-1+ubuntu24.04.1+deb.sury.org+1'] as $stable) {
        $result = evaluatePhpInterpreter($stable);
        $assert($result['ok'] && str_contains($result['message'], $stable), "interpreter positive: Stable {$stable} accepted and recorded");
    }
    foreach (['8.6.0-dev', '8.6.0alpha1', '8.6.0beta2', '8.6.0RC1', '8.6.0-rc.1', '8.6.1~rc1', '8.6.1-1~rc1', '8.6.1-preview1'] as $prerelease) {
        $assert(!evaluatePhpInterpreter($prerelease)['ok'], "interpreter negative: prerelease {$prerelease} rejected");
    }
    foreach (['', '8.4', 'unknown', '8.6.1.2', '8.6.1garbage', '8.6.1-', '8.6.1-foo', '8.6.1 1', '08.6.1', "8.6.1\n"] as $undetermined) {
        $assert(!evaluatePhpInterpreter($undetermined)['ok'], "interpreter negative: undetermined '" . addcslashes($undetermined, "\n") . "' rejected");
    }

    // CLI records the actual interpreter and rejects override arguments
    $cli = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($repoRoot . '/scripts/ci/check-php-interpreter.php');
    exec($cli . ' 2>&1', $okOut, $okRc);
    $assert($okRc === 0 && str_contains(implode("\n", $okOut), PHP_VERSION), 'interpreter positive: CLI records the actual PHP_VERSION');
    exec($cli . ' --php-version=8.6.1 2>&1', $cliOut, $cliRc);
    $assert($cliRc === 2, 'interpreter negative: CLI rejects override arguments (exit=2)');

    // --- F335-02: Composer boundary & mutation controls ---
    $realBoundary = runComposerPhpBoundaryCheck($repoRoot . '/composer.json');
    $assert($realBoundary['ok'], 'F335-02 positive: root composer.json ^8.4 boundary passes across 7.4..9.1');

    foreach (['>=8.4.28' => 'narrowed to a patch bound', '^8.3' => 'widened', '^8.5' => 'narrowed'] as $mut => $desc) {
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
    // The isolated fixture emulates 8.3.0, below the package's technical minimum, so the control
    // discriminates on every admitted interpreter, 8.4.0 included, and requires no specific patch.
    $maskRoot = $tmpDir . '/mask-control';
    mkdir($maskRoot . '/repo', 0o700, true);
    mkdir($maskRoot . '/consumer', 0o700, true);

    file_put_contents($maskRoot . '/repo/packages.json', json_encode([
        'packages' => [
            'maatify/mask-fixture' => [
                '1.0.0' => [
                    'name' => 'maatify/mask-fixture',
                    'version' => '1.0.0',
                    'require' => ['php' => '>=8.3.0'],
                    'dist' => ['type' => 'zip', 'url' => $maskRoot . '/repo/v1.zip'],
                ],
                '2.0.0' => [
                    'name' => 'maatify/mask-fixture',
                    'version' => '2.0.0',
                    'require' => ['php' => '>=8.4.0'],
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
        'config' => ['platform' => ['php' => '8.3.0']],
    ];
    file_put_contents($maskRoot . '/consumer/composer.json', json_encode($consumerManifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

    exec('composer update --no-install --no-interaction --no-plugins --no-scripts --working-dir=' . escapeshellarg($maskRoot . '/consumer') . ' 2>&1', $mOut1, $mRc1);
    $lock1 = json_decode((string) file_get_contents($maskRoot . '/consumer/composer.lock'), true, 512, JSON_THROW_ON_ERROR);
    $verMasked = $lock1['packages'][0]['version'] ?? null;
    $assert($mRc1 === 0 && $verMasked === '1.0.0', 'F335-03 masking control: platform.php=8.3.0 masks selection to 1.0.0');

    // Unset platform.php in this same fixture -> actual PHP (>=8.4.0) selects 2.0.0.
    // The override stays at 8.3.0 until here, so a missing or failed unset still selects 1.0.0.
    exec('composer config --unset platform.php --working-dir=' . escapeshellarg($maskRoot . '/consumer') . ' 2>&1', $unsetOut, $unsetRc);
    $assert($unsetRc === 0, 'F335-03 unmasked control: platform.php unset succeeds');
    $assertScript = $repoRoot . '/scripts/ci/assert-effective-platform-unset.sh';
    exec('bash ' . escapeshellarg($assertScript) . ' ' . escapeshellarg($maskRoot . '/consumer') . ' 2>&1', $euOut, $euRc);
    $assert($euRc === 0, 'F335-03 unmasked control: no effective platform.php remains in the fixture');
    exec('composer update --no-install --no-interaction --no-plugins --no-scripts --working-dir=' . escapeshellarg($maskRoot . '/consumer') . ' 2>&1', $mOut2, $mRc2);
    $lock2 = json_decode((string) file_get_contents($maskRoot . '/consumer/composer.lock'), true, 512, JSON_THROW_ON_ERROR);
    $verActual = $lock2['packages'][0]['version'] ?? null;
    $assert($mRc2 === 0 && $verActual === '2.0.0', 'F335-03 unmasked control: actual PHP (' . PHP_VERSION . ') selects 2.0.0');

    // Technical minimum, in its own fixture: an 8.4.0 interpreter must also select 2.0.0
    $minimumDir = $maskRoot . '/consumer-minimum';
    mkdir($minimumDir, 0o700, true);
    $consumerManifest['config']['platform']['php'] = '8.4.0';
    file_put_contents($minimumDir . '/composer.json', json_encode($consumerManifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    exec('composer update --no-install --no-interaction --no-plugins --no-scripts --working-dir=' . escapeshellarg($minimumDir) . ' 2>&1', $mOutMin, $mRcMin);
    $lockMin = json_decode((string) file_get_contents($minimumDir . '/composer.lock'), true, 512, JSON_THROW_ON_ERROR);
    $assert($mRcMin === 0 && ($lockMin['packages'][0]['version'] ?? null) === '2.0.0', 'F335-03 technical-minimum control: PHP 8.4.0 selects 2.0.0');

    // --- F335-03: Effective config inspection & override rejection controls ---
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

echo "All interpreter, F335-02, and F335-03 controls passed.\n";
exit(0);
