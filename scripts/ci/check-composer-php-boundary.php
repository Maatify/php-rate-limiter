<?php

declare(strict_types=1);

/**
 * Deterministic, non-executing Composer technical PHP boundary check (CI_WORKFLOW_STANDARD.md §7.1).
 *
 * Uses Composer's own platform-requirement solver in a disposable directory to prove that
 * composer.json's require.php accepts the declared technical minimum and eligible minors
 * while rejecting versions below the technical minimum or outside the range, without
 * executing or provisioning vulnerable PHP interpreters.
 */

$repoRoot = dirname(__DIR__, 2);
$composerJsonPath = $repoRoot . '/composer.json';
$raw = @file_get_contents($composerJsonPath);
if ($raw === false) {
    fwrite(STDERR, "FAIL: Unable to read {$composerJsonPath}\n");
    exit(1);
}

/** @var array<string, mixed> $composer */
$composer = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
$require = is_array($composer['require'] ?? null) ? $composer['require'] : [];
$phpConstraint = $require['php'] ?? null;
if (! is_string($phpConstraint) || $phpConstraint === '') {
    fwrite(STDERR, "FAIL: Missing require.php in composer.json\n");
    exit(1);
}

$composerBin = trim((string) shell_exec('command -v composer 2>/dev/null'));
if ($composerBin === '') {
    fwrite(STDERR, "FAIL: composer binary not found in PATH\n");
    exit(1);
}

$tmp = sys_get_temp_dir() . '/maatify-php-boundary-' . bin2hex(random_bytes(4));
mkdir($tmp . '/home', 0777, true);
register_shutdown_function(static function () use ($tmp): void {
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($it as $item) {
        $item->isDir() && ! $item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($tmp);
});

$cases = [
    ['version' => '8.4.0', 'expect' => true, 'label' => 'technical minimum 8.4.0 accepted'],
    ['version' => '8.5.0', 'expect' => true, 'label' => 'admitted minor 8.5.0 accepted'],
    ['version' => '8.6.0', 'expect' => true, 'label' => 'forward-eligible minor 8.6.0 accepted'],
    ['version' => '8.3.99', 'expect' => false, 'label' => 'below technical minimum 8.3.99 rejected'],
    ['version' => '9.0.0', 'expect' => false, 'label' => 'next major 9.0.0 rejected'],
];

$failed = false;
foreach ($cases as $case) {
    $caseDir = $tmp . '/case-' . str_replace('.', '_', $case['version']);
    mkdir($caseDir, 0777, true);
    $manifest = [
        'name' => 'maatify/php-boundary-probe',
        'version' => '1.0.0',
        'description' => 'Non-executing Composer PHP boundary check.',
        'type' => 'library',
        'require' => ['php' => $phpConstraint],
        'config' => ['platform' => ['php' => $case['version']]],
    ];
    file_put_contents($caseDir . '/composer.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

    $cmd = sprintf(
        'cd %s && COMPOSER_HOME=%s COMPOSER_NO_INTERACTION=1 %s update --no-interaction --no-install --no-progress --no-ansi 2>&1 && COMPOSER_HOME=%s COMPOSER_NO_INTERACTION=1 %s check-platform-reqs --no-ansi 2>&1',
        escapeshellarg($caseDir),
        escapeshellarg($tmp . '/home'),
        escapeshellarg($composerBin),
        escapeshellarg($tmp . '/home'),
        escapeshellarg($composerBin),
    );
    exec($cmd, $out, $exitCode);
    $passed = ($exitCode === 0) === $case['expect'];
    echo ($passed ? 'PASS ' : 'FAIL ') . $case['label'] . " (require.php={$phpConstraint}, exit={$exitCode})\n";
    if (! $passed) {
        $failed = true;
        fwrite(STDERR, implode(PHP_EOL, $out) . PHP_EOL);
    }
    $out = [];
}

exit($failed ? 1 : 0);
