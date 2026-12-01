<?php

declare(strict_types=1);

/**
 * Deterministic positive and negative controls for the PHP runtime security floor guard
 * and Composer technical boundary check (U-05).
 */

$repoRoot = dirname(__DIR__, 2);
$guard = $repoRoot . '/scripts/ci/check-php-runtime-security.php';
$boundary = $repoRoot . '/scripts/ci/check-composer-php-boundary.php';

$cases = [
    ['ver' => '8.4.28', 'expect' => 0, 'label' => 'accept canonical 8.4.28 floor'],
    ['ver' => '8.5.13', 'expect' => 0, 'label' => 'accept canonical 8.5.13 floor'],
    ['ver' => '8.6.0', 'expect' => 0, 'label' => 'accept branch-evidenced 8.6.0'],
    ['ver' => '8.4.27', 'expect' => 1, 'label' => 'reject below-floor 8.4.27 (old PHP32)'],
    ['ver' => '8.5.12', 'expect' => 1, 'label' => 'reject below-floor 8.5.12'],
    ['ver' => '8.6.0-rc.1', 'expect' => 1, 'label' => 'reject prerelease 8.6.0-rc.1'],
    ['ver' => '8.3.30', 'expect' => 1, 'label' => 'reject EOL/unadmitted 8.3.30'],
    ['ver' => '8.7.0', 'expect' => 1, 'label' => 'reject unverified floorless 8.7.0'],
];

$failed = false;
foreach ($cases as $case) {
    $cmd = sprintf(
        '%s %s --php-version=%s 2>&1',
        escapeshellarg(PHP_BINARY),
        escapeshellarg($guard),
        escapeshellarg($case['ver']),
    );
    exec($cmd, $out, $code);
    $ok = ($code === $case['expect']);
    echo ($ok ? 'PASS ' : 'FAIL ') . $case['label'] . " (exit={$code})\n";
    if (! $ok) {
        $failed = true;
        fwrite(STDERR, implode(PHP_EOL, $out) . PHP_EOL);
    }
    $out = [];
}

exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($boundary) . ' 2>&1', $bOut, $bCode);
echo implode(PHP_EOL, $bOut) . PHP_EOL;
if ($bCode !== 0) {
    $failed = true;
}

exit($failed ? 1 : 0);
